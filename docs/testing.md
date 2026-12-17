# Testing

## Rules
- Run suites one at a time: they share the local DB, and most delete every `[T]` fixture at start. Two runs at once (also from another assistant session or terminal) make random checks fail.
- Start every DB-touching suite through the lock: `node tools/run_suite.js <suite file> [args]` (e.g. `node tools/run_suite.js verify_step1.js http://estore.test`). It waits while another run holds `logs/test.lock`, and frees the lock on exit; stale locks (dead pid, >45 min) are ignored. `run_all_tests.js` takes the same lock. Lock logic is tested by `node tools/test_testlock.js` (no DB).
- If a suite fails with a random, different check each time, first suspect a concurrent run, not the code. Re-run it alone.
- Prefer only the suites for the area you changed; run everything before a live release.
- Tests must snapshot settings and real data first and restore them; delete `[T]` fixtures. Never assume default values: the owner changes local settings.
- JS suites: `node tools/<name> http://estore.test`. PHP suites: `php tools/<name>`.
- Admin suites that need `ADMIN_COOKIE="PHPSESSID=..."`: create one with `php tools/make_admin_session.php create <sid>`, then `destroy <sid>`.
- Browser suites use headless Chrome; some need the `mysql` CLI.
- `node tools/run_all_tests.js` runs many suites, but newer ones may be missing from its lists (check the file).
- Local data note: the Dhaka delivery fee may be 0.

## Map
| Area | Suites |
|---|---|
| security, CSRF, sessions | `security_audit.js`, `test_csrf.js`, `fuzz_pages.js`, `test_session_security.php` |
| admin login protection | `test_login_security.php`, `verify_login_security.js` |
| customer accounts | `test_guards.php`, `verify_reset_flow.js` |
| SKU, clear cart, password change, message badge, asset `?v=` | `verify_step1.js` |
| cart, wishlist | `test_cart_wishlist.js`, `test_wishlist_ui.php`, `verify_cart_qty.js` |
| delivery | `test_delivery.php`, `verify_delivery.js` |
| discount, order edit, print | `test_order_discount.php`, `verify_discount.js`, `verify_order_edit_ui.js`, `verify_order_print.js`, `verify_order_font.js`, `verify_invoice_logo.js` (logo) |
| tracking, privacy | `test_order_access.php`, `verify_order_tracking.js` |
| courier (uses `mock_steadfast.php`; run in background) | `test_steadfast.php`, `verify_steadfast.js` |
| stock, payments, ledger | `test_stock_flow.php`, `test_payments.php`, `test_receivable.php`, `verify_ledger.js` |
| customer returns, refunds | `test_returns.php` (logic + report numbers), `verify_returns.js` (admin pages, guards, mobile; `KEEP_DEMO=1` keeps the data) |
| customer return requests | `verify_return_requests.js` |
| coupons | `test_coupons.php` (rules, limits, dates), `verify_coupons.js` (admin, checkout, order, limits, mobile UI) |
| new order alerts | `test_order_alerts.php` (logic), `verify_order_alerts.js` (endpoint, bell, badges, toast, sound, mark seen, mobile) |
| customer pages: coupon label, returns | `verify_customer_returns.js` |
| cost, purchases, expenses, reports | `test_costs.php`, `test_purchases.php`, `test_reports.php`, `test_finance.php`, `verify_costs.js`, `verify_purchases.js`, `verify_reports.js`, `verify_finance.js` |
| products, images | `verify_products_page.js`, `verify_product_images.js`, `verify_product_add_mobile.js`, `verify_image_notes.js`, `test_image_processor.php`, `test_all_image_sizes.php` |
| home page | `test_home_sections.php`, `verify_hero_button.js`, `verify_home_categories.js`, `verify_home_sections.js`, `verify_hero.js`, `check_hero.js`, `verify_see_all.js`, `verify_slider_form.js`, `verify_slider_edit.js` (needs id, user, pass) |
| announcements | `test_announcements.php`, `verify_announcements.js` |
| SEO, share preview, sitemap | `verify_seo.js` |
| search, reviews, page views | `verify_search_suggest.js`, `verify_header_search.js`, `verify_review_flow.js` (`CUSTOMER_COOKIE`), `verify_review_moderation.js`, `test_reviews.php`, `verify_reviews.js`, `verify_page_views.js` |
| admin UI | `verify_dashboard.js`, `verify_admin_nav.js`, `verify_admin_sidebar.js`, `verify_admin_brand.js`, `verify_permissions_ui.js`, `verify_admin_mobile.js`, `check_admin_tables.js`, `deep_mobile_check.js`, `shot_admin.js` |
| unused files cleanup | `verify_unused_files.js` |
| product thumbnails | `verify_thumbs.js` |
| Media Manager (overview, folders, filters) | `verify_media.js` |
| DB credentials file (`private/db.php`) | `verify_db_config.js` |
| slider, side-card and announcement image optimization | `verify_slider_opt.js` |
| backup | `verify_backup.js`, `verify_backup_ui.js` (zip needs `php -S 127.0.0.1:8123 -t .`) |
| public layout | `verify_bottom_nav.js`, `audit_gutters.js`, `measure_mobile_margins.js`, `measure_payment_section.js`, `check_info_align.js` |
| whole business flow | `verify_full_journey.js` |

Seeds and diagnostics: `seed_pages.php`, `seed_products.php [--dry-run]`, `seed_sliders.php [--dry-run]`, `diagnose_images.php` (open in browser).
