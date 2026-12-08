/**
 * tools/run_suite.js — one test suite at a time against the shared local DB.
 * node tools/run_suite.js <suite file> [args...]   (e.g. node tools/run_suite.js verify_step1.js http://estore.test)
 * Waits while another run holds logs/test.lock; the lock is released on exit even when the suite fails.
 */
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const lock = require('./lib/testlock');

const [, , suite, ...args] = process.argv;
if (!suite) { console.error('usage: node tools/run_suite.js <suite file> [args...]'); process.exit(2); }
const file = fs.existsSync(suite) ? path.resolve(suite) : path.join(__dirname, path.basename(suite));
if (!fs.existsSync(file)) { console.error('suite not found: ' + suite); process.exit(2); }

lock.acquire(path.basename(file));
const cmd = file.endsWith('.php') ? 'php' : 'node';
const r = spawnSync(cmd, [file, ...args], { cwd: path.join(__dirname, '..'), stdio: 'inherit', env: process.env });
process.exit(r.status === null ? 1 : r.status);
