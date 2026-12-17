# AGENTS.md — eStore project guide (for any AI assistant or developer)

Read this file first. Then open only the doc that matches your task (table below). Do not load all docs.

## Project
- eStore (Toy Shop / Toy BD): an online shop for all kinds of goods, with an admin panel.
- Stack: PHP 8.1, MySQL/MariaDB, vanilla CSS/JS, Font Awesome 6.5 (CDN). No framework.
- Local path `C:\laragon\www\estore`; URL `http://estore.test` or `http://127.0.0.1:8000`.
- Live host: InfinityFree. One `includes/config.php` for local and live; DB credentials live in `private/db.php` (not in Git; the live values are kept locally in `private/live.db.php`, uploaded to live as `private/db.php`).
- Layout: public pages in the root, admin in `admin/`, shared logic in `includes/`, tests and scripts in `tools/`.

## Owner rules
- Reply to the owner in Bangla. Site and admin UI text is Bangla (technical terms may be English). Exception: admin menu names and admin table headers are English. The customer invoice (`admin/order_print.php`) stays Bangla.
- These docs are in English. Keep them in English and update the matching doc after a change.
- Work step by step; verify each step and report results.
- New feature → add a test in `tools/` and show proof (headless Chrome + curl).
- No unnecessary code comments.
- Every time, state exactly which files must be uploaded to live.
- The owner sets admin passwords; never write passwords or credentials in code or docs.

## Must not break
1. `includes/config.php` is the same file on local and live and holds no DB values; they come from `private/db.php` (one per server, never in Git).
2. Use `csrf_verify()` for CSRF; never raw `hash_equals`. Return 403, never 419.
3. Never show a password reset link or another person's order details on a public page.
4. `NULL` cost price = unknown (not 0). Blank delivery fee `NULL` = global fee; 0 = free.
5. System numbers use English digits; admin-typed text stays as typed; no emoji in UI.
6. Tests restore the data and settings they change and delete their `[T]` fixtures (rows whose names start with `[T]`).
7. The GitHub repo is public: no live config, real DB dumps, logs or personal data. Commit/push only on request.
8. On live, `private/db.php` must exist before `config.php` is uploaded; upload `config.php` last, after a DB backup.
9. Do not set `overflow: visible` on `.main-header` or `overflow-x: hidden` on `body`.

## After editing
- `php -l` for changed PHP; check brace balance for changed CSS.
- Run the suites for the changed area through the lock: `node tools/run_suite.js <suite> [args]` (details in `docs/testing.md`). Never run two suites at once.
- For large changes keep a backup or rely on Git.

## Which doc to read
| Task touches | Read |
|---|---|
| tables, migrations, DB dumps | `docs/database.md` |
| cart, checkout, delivery, discount, tracking, invoice, payments, courier | `docs/orders.md` |
| products, images, home sections, announcements, search, reviews | `docs/catalog.md` |
| cost price, suppliers, purchases, expenses, stock ledger, reports | `docs/accounting.md` |
| admin menu, permissions, dashboard, backup | `docs/admin.md` |
| CSRF, sessions, headers, login protection, customer accounts | `docs/security.md` |
| CSS, layout, fonts, digits | `docs/frontend.md` |
| running or writing tests | `docs/testing.md` |
| live upload, Git | `docs/deploy.md` |
| what to build next | `docs/roadmap.md` |

History (read only if you need the reason behind an old change; Bangla, large): `CHANGELOG.md`, `docs/SESSION_LOG.md`.
