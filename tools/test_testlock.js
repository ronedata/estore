/**
 * tools/test_testlock.js — run_suite.js / lib/testlock.js: one suite at a time, stale locks, exit codes, release
 * node tools/test_testlock.js   (does not touch the database; uses fixture scripts in the OS temp folder)
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, spawnSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const RUN = path.join(__dirname, 'run_suite.js');
const LOCK = path.join(ROOT, 'logs', 'test.lock');
const DIR = fs.mkdtempSync(path.join(os.tmpdir(), 'estore_lock_'));
let pass = 0, fail = 0;
const check = (c, m) => { c ? pass++ : fail++; console.log((c ? '  PASS  ' : '  FAIL  ') + m); };

const fixture = (name, body) => { const f = path.join(DIR, name); fs.writeFileSync(f, body); return f; };
const log = path.join(DIR, 'events.log');
const worker = (name, ms, code) => fixture(name + '.js', `const fs=require('fs');fs.appendFileSync(${JSON.stringify(log)},'${name} start '+Date.now()+'\\n');const e=Date.now()+${ms};while(Date.now()<e){}fs.appendFileSync(${JSON.stringify(log)},'${name} end '+Date.now()+'\\n');process.exit(${code});`);
const runAsync = (file) => new Promise((res) => { const c = spawn(process.execPath, [RUN, file], { cwd: ROOT, stdio: 'ignore' }); c.on('exit', (code) => res(code)); });
const events = () => fs.readFileSync(log, 'utf8').trim().split('\n').map((l) => { const [n, k, t] = l.split(' '); return { n, k, t: Number(t) }; });
const waitFree = () => { for (let i = 0; i < 60 && fs.existsSync(LOCK); i++) Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 500); };

(async () => {
  try {
    console.log('\n=== run one suite ===');
    waitFree();
    let r = spawnSync(process.execPath, [RUN, worker('solo', 200, 0)], { cwd: ROOT, encoding: 'utf8' });
    check(r.status === 0, 'exit code 0 passes through');
    check(!fs.existsSync(LOCK), 'lock removed after a finished run');
    r = spawnSync(process.execPath, [RUN, worker('bad', 100, 3)], { cwd: ROOT, encoding: 'utf8' });
    check(r.status === 3, 'a failing suite exit code (3) passes through');
    check(!fs.existsSync(LOCK), 'lock removed after a failing run');
    r = spawnSync(process.execPath, [RUN, 'no_such_suite_file.js'], { cwd: ROOT, encoding: 'utf8' });
    check(r.status === 2 && !fs.existsSync(LOCK), 'unknown suite: exit 2, no lock left');
    r = spawnSync(process.execPath, [RUN], { cwd: ROOT, encoding: 'utf8' });
    check(r.status === 2, 'no argument: usage error (exit 2)');

    console.log('\n=== two runs at the same time must not overlap ===');
    fs.writeFileSync(log, '');
    const a = worker('A', 1500, 0), b = worker('B', 1500, 0), c = worker('C', 800, 0);
    const codes = await Promise.all([runAsync(a), runAsync(b), runAsync(c)]);
    check(codes.every((x) => x === 0), 'all three runs finished with exit 0');
    const ev = events();
    const spans = ['A', 'B', 'C'].map((n) => ({ n, s: ev.find((e) => e.n === n && e.k === 'start').t, e: ev.find((e) => e.n === n && e.k === 'end').t }));
    spans.sort((x, y) => x.s - y.s);
    const overlap = spans.some((x, i) => i > 0 && x.s < spans[i - 1].e);
    check(!overlap, 'no two suites ran at the same time (' + spans.map((x) => x.n).join(' → ') + ')');
    check(!fs.existsSync(LOCK), 'lock removed after the queue drained');

    console.log('\n=== stale locks are taken over ===');
    fs.mkdirSync(path.dirname(LOCK), { recursive: true });
    fs.writeFileSync(LOCK, JSON.stringify({ pid: 999999, label: 'dead.js', started: Date.now() }));
    let t0 = Date.now();
    r = spawnSync(process.execPath, [RUN, worker('afterdead', 100, 0)], { cwd: ROOT, encoding: 'utf8', timeout: 20000 });
    check(r.status === 0 && Date.now() - t0 < 10000, 'lock of a dead process is ignored');
    fs.writeFileSync(LOCK, JSON.stringify({ pid: process.pid, label: 'ancient.js', started: Date.now() - 3 * 3600 * 1000 }));
    t0 = Date.now();
    r = spawnSync(process.execPath, [RUN, worker('afterold', 100, 0)], { cwd: ROOT, encoding: 'utf8', timeout: 20000 });
    check(r.status === 0 && Date.now() - t0 < 10000, 'a lock older than 45 minutes is ignored even if the pid lives');
    fs.writeFileSync(LOCK, '');
    const old = new Date(Date.now() - 60000); fs.utimesSync(LOCK, old, old);
    r = spawnSync(process.execPath, [RUN, worker('afterempty', 100, 0)], { cwd: ROOT, encoding: 'utf8', timeout: 20000 });
    check(r.status === 0, 'an old empty/corrupt lock file is ignored');

    console.log('\n=== a live lock makes the next run wait, and says why ===');
    fs.writeFileSync(LOCK, JSON.stringify({ pid: process.pid, label: 'holder.js', started: Date.now() }));
    const waiter = spawn(process.execPath, [RUN, worker('waiter', 100, 0)], { cwd: ROOT });
    let err = ''; waiter.stderr.on('data', (d) => { err += d; });
    await new Promise((res) => setTimeout(res, 2500));
    check(waiter.exitCode === null, 'second run is still waiting while the lock is held');
    check(/waiting for holder\.js/.test(err), 'it tells which run it waits for');
    fs.unlinkSync(LOCK);
    const code = await new Promise((res) => waiter.on('exit', res));
    check(code === 0, 'it runs as soon as the lock is released');
    check(!fs.existsSync(LOCK), 'and removes its own lock');

    console.log('\n=== killed run releases the lock ===');
    const killer = spawn(process.execPath, [RUN, worker('long', 20000, 0)], { cwd: ROOT, stdio: 'ignore' });
    await new Promise((res) => setTimeout(res, 1200));
    check(fs.existsSync(LOCK), 'lock exists while a suite runs');
    killer.kill();
    await new Promise((res) => killer.on('exit', res));
    t0 = Date.now();
    r = spawnSync(process.execPath, [RUN, worker('afterkill', 100, 0)], { cwd: ROOT, encoding: 'utf8', timeout: 20000 });
    check(r.status === 0 && Date.now() - t0 < 10000, 'the next run is not blocked by a killed run (dead pid is reclaimed)');
    check(!fs.existsSync(LOCK), 'lock is gone afterwards');
  } catch (e) { console.error('ERROR: ' + e.stack); fail++; }
  finally { try { fs.rmSync(DIR, { recursive: true, force: true }); } catch (e) {} try { fs.unlinkSync(LOCK); } catch (e) {} }
  console.log((fail === 0 ? 'ALL PASS' : fail + ' FAILED') + ` (${pass} passed)\n`);
  process.exit(fail === 0 ? 0 : 1);
})();
