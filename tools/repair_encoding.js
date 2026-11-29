/**
 * tools/repair_encoding.js — এই রান-এ PowerShell-এর লেখা ফাইলে BOM ও double-encoded
 * UTF-8 (Bengali mojibake) ঢুকে গিয়েছিল। সঠিক পদ্ধতি:
 *   ১) git থেকে মূল কনটেন্ট নাও (UTF-8 পরিষ্কার)
 *   ২) এই রানে করা কার্যকরী পরিবর্তনগুলো ফের লাগাও (regex-ভিত্তিক, idempotent)
 * তাতে এনকোডিং ঠিক থাকে আর ফিক্সও থাকে।
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const base = process.argv[2] || 'HEAD';

const files = execFileSync('git', ['diff', '--name-only', base, '--', '*.php'], { cwd: ROOT, encoding: 'utf8' })
  .split('\n').map((s) => s.trim()).filter((s) => s.endsWith('.php'));

/* ✅ এনকোডিং-নিরপেক্ষ (ASCII-anchored) প্রতিস্থাপন — শুধু কোড, কোনো বাংলা স্ট্রিং নয় */
const rules = [
  // trim($_GET['q'] ?? '') → trim(qs('q'))
  [/trim\(\$_GET\['q'\]\s*\?\?\s*''\)/g, "trim(qs('q'))"],

  // trim($_POST['k'] ?? '…') → trim(ps('k'[, '…']))
  [/trim\(\$_POST\['([A-Za-z_]+)'\]\s*\?\?\s*''\)/g, "trim(ps('$1'))"],
  [/trim\(\$_POST\['([A-Za-z_]+)'\]\s*\?\?\s*'([^']*)'\)/g, "trim(ps('$1', '$2'))"],

  // (string)($_POST['k'] ?? '') → ps('k')
  [/\(string\)\(\$_POST\['([A-Za-z_]+)'\]\s*\?\?\s*''\)/g, "ps('$1')"],
  [/trim\(ps\('([A-Za-z_]+)'\)\)\)/g, "trim(ps('$1'))"],

  // (int|float)($_POST|GET['k'] ?? <numeric>) → safe_int/safe_float(..., <numeric>)
  [/\((int|float)\)\(\$_(POST|GET|REQUEST)\['([A-Za-z_]+)'\]\s*\?\?\s*(-?\d+(?:\.\d+)?|\((?:int|float)\)\s*-?\d+(?:\.\d+)?)\)/g,
    (m, cast, sg, key, def) => `${cast === 'int' ? 'safe_int' : 'safe_float'}($_${sg}['${key}'], ${def})`],
];

let fixed = 0;
for (const rel of files) {
  const abs = path.join(ROOT, rel);
  const orig = execFileSync('git', ['show', `${base}:${rel}`], { cwd: ROOT, encoding: 'buffer' });
  let src = orig.toString('utf8');
  const before = src;
  for (const [re, rep] of rules) src = src.replace(re, rep);
  // strip accidental BOM
  src = src.replace(/^\uFEFF/, '');
  if (src === before && !fs.readFileSync(abs).equals(orig)) {
    // no rule applied but file differs (encoding only) → just restore
    fs.writeFileSync(abs, orig);
    console.log('  ⟲ restored ' + rel + ' (encoding only)');
    fixed++; continue;
  }
  fs.writeFileSync(abs, src, 'utf8');
  try {
    execFileSync('php', ['-l', abs], { stdio: 'pipe' });
    if (src !== before) { console.log('  ✓ ' + rel); fixed++; }
  } catch (e) {
    console.log('  ✗ ' + rel + ' LINT FAIL — restored original');
    fs.writeFileSync(abs, orig);
  }
}
console.log(`\n${fixed} file(s) repaired`);
