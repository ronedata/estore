# Security

## CSRF and input
- Use `csrf_verify()` for every check. Raw `hash_equals` fails two ways: `csrf[]=1` causes a fatal error with path leak, and `hash_equals('', '')` is true.
- Never use `http_response_code(419)` (Apache returns 500); use 403.
- Guard request values with `is_string()` / `is_scalar()`; `h()` returns empty for non-scalars.
- Test odd input on all pages with `node tools/fuzz_pages.js`.

## Sessions, errors, uploads, headers
- Session cookies HttpOnly/Secure/SameSite, fixation protection, id rotation after 30 minutes (do not regenerate empty sessions).
- `APP_DEBUG` is detected by host; live hides errors and logs to `logs/php_error.log`.
- Uploads are validated with `getimagesize()` and a 5 MB limit.
- Root `.htaccess` blocks `includes/ database/ tools/ docs/ logs/`, `*.sql` and `*.md`.
- `.htaccess` sends CSP (with `'unsafe-inline'` and a CDN allow-list), HSTS (HTTPS only), Permissions-Policy, X-Frame-Options, Referrer-Policy, nosniff. A new CDN or font host must be added to CSP.
- On InfinityFree, `Options` directives in `uploads/.htaccess` cause 500.

## Admin login protection
Files: `includes/login_security.php` (`ls_*`), `admin/login_security.php`, `admin/login.php`; settings `ls_*`
- Defaults: on; IP lock 5 failures / 15 min; username lock off (it would let anyone lock out a known admin); slow-down 3 s after 20 failures on a username; IP source `auto`.
- `auto`: if the direct IP is private (behind a proxy) use the LAST `X-Forwarded-For` entry, else the direct IP. Live is behind a proxy; using the first entry lets attackers spoof it.
- A successful login resets only that IP's failures (marked `failx`, rows kept).
- While locked, even a correct password is refused. Whitelisted IPs are not recorded. Fail-open on DB errors.
- Unlock: from the admin page on another IP; phpMyAdmin `DELETE FROM login_locks;`; locally `php tools/unlock_logins.php --list|--all|--ip X|--user NAME`.
- Local tip: whitelist `127.0.0.1` and `::1`.
- After uploading to live: open the page, confirm the detected IP is yours, whitelist it.

## Customer accounts
Files: `includes/customer_guard.php` (`cg_*`, `th_hit`), `account.php`, `forgot_password.php`, `admin/customers.php`
- Login failures are limited by mobile + IP (default 5 / 15 min). `th_hit()` throttles contact, review and search suggest (`public_throttle`).
- Password change (`account_dashboard.php`, `action=password`) requires the current password, shares the login failure limit, voids open reset links and rotates the session id. Other devices stay logged in.
- NEVER show or generate a password reset link on a public page: mobile numbers are not secret, so that allows account takeover.
- Only an admin with `manage_customers` creates the link (POST + CSRF): shown once, valid 30 minutes, single use, stored only as sha256, not for blocked customers. `forgot_password.php` shows contact instructions and accepts a link.

## Open item
The admin password strength is the owner's responsibility.
