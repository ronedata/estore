const fs = require('fs');
const path = require('path');

const LOCK = path.join(__dirname, '..', '..', 'logs', 'test.lock');
const MAX_AGE = 45 * 60 * 1000;
const MAX_WAIT = 20 * 60 * 1000;
let held = false;

const sleep = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch (e) { return e.code === 'EPERM'; } };
const read = () => { try { return JSON.parse(fs.readFileSync(LOCK, 'utf8')); } catch (e) { return null; } };
const ageOfFile = () => { try { return Date.now() - fs.statSync(LOCK).mtimeMs; } catch (e) { return Infinity; } };

function release() {
  if (!held) return;
  held = false;
  const cur = read();
  if (cur && cur.pid === process.pid) { try { fs.unlinkSync(LOCK); } catch (e) {} }
}

function acquire(label) {
  fs.mkdirSync(path.dirname(LOCK), { recursive: true });
  const start = Date.now();
  let told = false;
  for (;;) {
    try {
      const fd = fs.openSync(LOCK, 'wx');
      fs.writeSync(fd, JSON.stringify({ pid: process.pid, label, started: Date.now() }));
      fs.closeSync(fd);
      held = true;
      return;
    } catch (e) {
      if (e.code !== 'EEXIST') throw e;
    }
    const cur = read();
    const stale = cur ? (!alive(cur.pid) || Date.now() - cur.started > MAX_AGE) : ageOfFile() > 5000;
    if (stale) { try { fs.unlinkSync(LOCK); } catch (e) {} continue; }
    if (Date.now() - start > MAX_WAIT) throw new Error('test lock is still held by ' + (cur ? cur.label + ' (pid ' + cur.pid + ')' : 'another run'));
    if (!told) { console.error('waiting for ' + (cur ? cur.label + ' (pid ' + cur.pid + ')' : 'another test run') + ' to finish...'); told = true; }
    sleep(1000);
  }
}

process.on('exit', release);
for (const sig of ['SIGINT', 'SIGTERM']) process.on(sig, () => process.exit(130));

module.exports = { acquire, release, LOCK };
