/**
 * tools/sync_config_helpers.js — includes/config.php ও includes/live.config.php-এ
 * qs/ps/safe_int/safe_float হেল্পার ব্লক দুটোতেই হুবহু এক রাখে।
 * একটি ফাইলে থাকলে অন্যটায় না থাকলে লাইভে ফ্যাটাল হয় — তাই দুটোই একসাথে লেখা হয়।
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
const LIVE = path.join(ROOT, 'includes', 'live.config.php');
const LOCAL = path.join(ROOT, 'includes', 'config.php');

const BLOCK = [
  '/* GET/POST থেকে নিরাপদ স্ক্যালার স্ট্রিং।',
  '   `?q[]=x` পাঠালে trim(array) → TypeError → ফ্যাটাল ৫০০ হতো; এখানে অ্যারে বাদ পড়ে। */',
  "if (!function_exists('qs')) {",
  "  function qs(string $key, $default = ''): string {",
  '    $v = $_GET[$key] ?? null;',
  "    return is_scalar($v) ? (string)$v : (is_scalar($default) ? (string)$default : '');",
  '  }',
  '}',
  "if (!function_exists('ps')) {",
  "  function ps(string $key, $default = ''): string {",
  '    $v = $_POST[$key] ?? null;',
  "    return is_scalar($v) ? (string)$v : (is_scalar($default) ? (string)$default : '');",
  '  }',
  '}',
  '',
  '/* সংখ্যায় রূপান্তর, কিন্তু ইনপুট অ্যারে/অবজেক্ট হলে ডিফল্ট।',
  '   PHP-তে (int)array === 1, (float)array === 1.0 — `price[]=…` পাঠালে পণ্য ১ টাকায়',
  '   সেভ হয়ে যেত (নীরব ভুল ডেটা)। নিচের দুটো সেই ফাঁদ বন্ধ করে। */',
  "if (!function_exists('safe_int')) {",
  '  function safe_int($v, int $default = 0): int {',
  '    return is_scalar($v) && !is_bool($v) ? (int)$v : $default;',
  '  }',
  '}',
  "if (!function_exists('safe_float')) {",
  '  function safe_float($v, float $default = 0.0): float {',
  '    return is_scalar($v) && !is_bool($v) ? (float)$v : $default;',
  '  }',
  '}',
  '',
].join('\n');

const START = '/* GET/POST থেকে নিরাপদ স্ক্যালার স্ট্রিং।';
const ANCHOR = "function today(){ return date('Y-m-d'); }";
const END_MARK = '/* ---------- CSRF (frontend forms) ---------- */';

for (const file of [LOCAL, LIVE]) {
  let src = fs.readFileSync(file, 'utf8');
  const at = src.indexOf(ANCHOR);
  if (at < 0) { console.log('SKIP (no anchor): ' + path.relative(ROOT, file)); continue; }

  // পুরোনো (হয়তো ভিন্ন) ব্লক থাকলে সরাও
  const s = src.indexOf(START, at);
  if (s >= 0) {
    const e = src.indexOf(END_MARK, s);
    if (e > s) src = src.slice(0, s) + src.slice(e);
  }

  const anchorEnd = src.indexOf('\n', src.indexOf(ANCHOR)) + 1;
  src = src.slice(0, anchorEnd) + '\n' + BLOCK + src.slice(anchorEnd);
  fs.writeFileSync(file, src, 'utf8');

  const t = fs.readFileSync(file, 'utf8');
  const all = ['function qs', 'function ps', 'function safe_int', 'function safe_float'].every((x) => t.includes(x));
  const dupes = (t.match(/function qs\(/g) || []).length;
  console.log((all && dupes === 1 ? 'OK   ' : 'BAD  ') + path.relative(ROOT, file));
}
