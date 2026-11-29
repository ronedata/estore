/**
 * tools/fix_safe_casts.js — `(int)($_POST['x'] ?? d)` / `(float)(...)` কে safe_int()/safe_float()-এ বদলায়
 * (অ্যারে পাঠালে PHP চুপচাপ 1 ধরে ভুল ডেটা সেভ করত)
 * php -l ছাড়া কিছু বদলায় না; একবার চালালেই যথেষ্ট (idempotent)।
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const files = process.argv.slice(2);
if (!files.length) { console.error('usage: node tools/fix_safe_casts.js <files…>'); process.exit(1); }

let changed = 0;
for (const rel of files) {
  const f = path.resolve(ROOT, rel);
  let src = fs.readFileSync(f, 'utf8');
  const before = src;

  // (int)($_POST['k'] ?? D)  →  safe_int($_POST['k'], (int)D)
  src = src.replace(/\((int|float)\)\(\$_((?:POST|GET|REQUEST))\[(['"])([A-Za-z0-9_]+)\3\]\s*\?\?\s*([^)]+)\)/g,
    (m, cast, sg, q, key, def) => {
      const fn = cast === 'int' ? 'safe_int' : 'safe_float';
      const d = def.trim();
      const isNumericLiteral = /^-?\d+(\.\d+)?$/.test(d);
      const isCastLiteral = /^\((int|float)\)\s*-?\d+(\.\d+)?$/.test(d);
      if (!isNumericLiteral && !isCastLiteral) return m; // জটিল default — হাত দিই না
      return `${fn}($_${sg}['${key}'], ${d})`;
    });

  if (src !== before) {
    fs.writeFileSync(f, src, 'utf8');
    try {
      execFileSync('php', ['-l', f], { stdio: 'pipe' });
      console.log('  ✓ ' + rel);
      changed++;
    } catch (e) {
      fs.writeFileSync(f, before, 'utf8');
      console.log('  ✗ ' + rel + ' — lint failed, reverted');
    }
  }
}
console.log(`\n${changed} file(s) updated`);
