# Live deploy and Git

## Upload to live (InfinityFree) — wrong order causes 500
1. Back up the live DB (phpMyAdmin → Export) and keep a copy of the live `config.php`.
   First time only (moving DB credentials out of `config.php`): upload the `private/` folder (`.htaccess`, `index.html`) and upload `private/live.db.php` renamed to `private/db.php`; open `/private/db.php` in a browser and confirm 403; only then upload the new `config.php`.
2. Upload new files first (including new `includes/schema_vN.php`), then changed files.
3. Last: upload `includes/config.php` (the same file as local; it has no DB values). Never upload the local `private/db.php` (it holds local values and would break live); only `live.db.php`, renamed to `db.php`.
4. Never upload `database/ docs/ tools/`.
5. Open the home page once (migrations run); check `settings.schema_vN_at` and new tables.
6. Log out and in to the admin (permissions are cached in the session); hard refresh.
7. On 503 "সাময়িক সমস্যা" right after a config upload: `private/db.php` is missing or incomplete on live. On 500: check missing `includes/*.php`, and the last lines of live `logs/php_error.log`.

## Checks after upload (use a real browser: a JS bot challenge blocks curl)
| URL | Expect |
|---|---|
| `/index.php`, `/admin/login.php` | 200 |
| `/uploads/default.jpg`, `/assets/css/theme.css` | 200 |
| `/includes/config.php`, `/private/`, `/database/`, `/tools/` | 403 |

## Git
- Public repo: https://github.com/ronedata/estore (branch `main`). Commit or push only when the owner asks.
- Never commit `private/db.php`, `includes/live.config.php`, `database/*.sql` (except `estore_schema_demo.sql`), `logs/`.
- Before push: `git diff --cached --name-only | grep -E "private/db.php|live.config|database/.*\.sql|logs/"` — only the demo dump is acceptable. Check the dump for personal data (see `docs/database.md`).
- `uploads/products_image/default.jpg` belongs in the repo.
