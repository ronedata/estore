/**
 * tools/find_bad_casts.js — safe_int/safe_float-এ রূপান্তরের সময় কোথাও `?? default`
 * হারিয়ে গেছে কি না খোঁজে (Undefined array key warning-এর উৎস)।
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const files = execFileSync('git', ['ls-files', '*.php'], { cwd: ROOT, encoding: 'utf8' })
  .split('\n').filter(Boolean);

let bad = 0;
for (const rel of files) {
  const abs = path.join(ROOT, rel);
  if (!fs.existsSync(abs)) continue;
  const lines = fs.readFileSync(abs, 'utf8').split('\n');
  lines.forEach((line, i) => {
    // safe_int($_GET['x'], 0)  ঠিক আছে;  safe_int($_GET['x'])  খারাপ (default নেই)
    const m = line.match(/safe_(int|float)\(\$_(GET|POST|REQUEST)\['([A-Za-z0-9_]+)'\]\)/);
    if (m) {
      console.log(`  ${rel}:${i + 1}  ${line.trim()}`);
      bad++;
    }
  });
}
console.log(`\n${bad} suspicious call(s)`);
