# Live deploy and Git

## Upload to live (InfinityFree) — wrong order causes 500
1. Back up the live DB (phpMyAdmin → Export) and keep a copy of the live `config.php`.
2. Upload new files first (including new `includes/schema_vN.php`), then changed files.
3. Last: upload `includes/live.config.php` and rename it to `includes/config.php`. Without the rename new migrations never run.
4. Never upload the local `includes/config.php`. Never upload `database/ docs/ tools/`.
5. Open the home page once (migrations run); check `settings.schema_vN_at` and new tables.
6. Log out and in to the admin (permissions are cached in the session); hard refresh.
7. On 500: check the config rename, missing `includes/*.php`, and the last lines of live `logs/php_error.log`.

## Checks after upload (use a real browser: a JS bot challenge blocks curl)
| URL | Expect |
|---|---|
| `/index.php`, `/admin/login.php` | 200 |
| `/uploads/default.jpg`, `/assets/css/theme.css` | 200 |
| `/includes/config.php`, `/database/`, `/tools/` | 403 |

## Git
- Public repo: https://github.com/ronedata/estore (branch `main`). Commit or push only when the owner asks.
- Never commit `includes/live.config.php`, `database/*.sql` (except `estore_schema_demo.sql`), `logs/`.
- Before push: `git diff --cached --name-only | grep -E "live.config|database/.*\.sql|logs/"` — only the demo dump is acceptable. Check the dump for personal data (see `docs/database.md`).
- `uploads/products_image/default.jpg` belongs in the repo.
