# Database

Files: `includes/config.php` (same on local and live), `private/db.php` (per server, not in Git), `private/live.db.php` (live values, not in Git), `includes/schema_v*.php`, `database/`

## Config
- `config.php` reads host, port, name, user, pass from `private/db.php` (a PHP file returning an array). Missing or incomplete file: HTTP 503 "সাময়িক সমস্যা" page (no path or value shown), CLI exit 1, details only in `logs/php_error.log`. Port defaults to 3306, pass to empty.
- Local `private/db.php`: user `root`, no password, DB `estore`. Live credentials exist only in `private/live.db.php` (local copy, upload it to live as `private/db.php`) and the live `private/db.php`; never copy them into any other file or doc.
- `private/.htaccess` denies all web access (403, checked by `tools/verify_db_config.js`). `private/*.php` is in `.gitignore`; only `.htaccess` and `index.html` are committed.
- The old `includes/live.config.php` is no longer used; delete it (local and live copies) once the live site runs on `private/db.php`.

## Auto-migrations
Each config file ends by running a chain of idempotent migrators (v2–v24). Each runs once and records `settings.schema_vN_at`. `ensure_estore_schema_vN($pdo, true)` forces a re-run.

| Version | Adds |
|---|---|
| v2 | tables `sliders`, `customers`, `reviews`, `wishlists`, `pages` |
| v3 | `sliders.btn_size`, `btn_pos_x`, `btn_pos_y` |
| v4 | `products.is_new_arrival` |
| v5 | `contact_messages` |
| v6 | `sliders.show_text` (text overlay toggle, default 0) |
| v7 | `home_sections`, `home_section_products`, permission `manage_home_sections`, seeds sections from `is_featured` / `is_new_arrival` |
| v8 | `announcements`, permission `manage_announcements` |
| v9 | `delivery_districts` (64 districts, `fee` nullable), `orders.shipping_district`, `settings.delivery_global`, permission `manage_delivery` |
| v10 | `orders.discount`, `discount_note`, `discount_by` |
| v11 | `login_attempts`, `login_locks` |
| v12 | `orders.public_token` (backfilled), `tracking_attempts` |
| v13 | permission `view_reports` |
| v14 | `products.cost_price`, `order_items.cost`, `expenses`, permission `manage_expenses` |
| v15 | `suppliers`, `purchases`, `purchase_items`, `purchase_payments`, permission `manage_purchases` |
| v16 | `orders.courier_*` columns, `courier_logs`, permission `manage_courier`, `settings.steadfast_enabled=0`, `steadfast_auto_status=0` |
| v17 | indexes `idx_orders_created`, `idx_orders_mobile`, `idx_orders_status` |
| v18 | permission `manage_messages` |
| v19 | `customer_login_attempts`, `customer_password_resets` (hash only), `public_throttle`, `stock_movements`, `order_status_history`, `order_payments`, `orders.paid_amount/paid_at/payment_status/payment_note/payment_by`, `purchase_returns`, `purchase_return_items`, related settings defaults |
| v20 | `customer_returns`, `customer_return_items`, `orders.returned_amount`, `orders.refunded_amount` |
| v21 | `coupons`, `coupon_redemptions`, `orders.coupon_code` |
| v22 | `orders.admin_seen_at` (NULL = new order not yet seen by an admin; old orders backfilled), index `idx_orders_unseen` |
| v23 | `return_requests`, `return_request_items`, `settings.return_request_days=7` |
| v24 | `products.archived` (1 = past-order product the admin deleted: inactive, media purged, hidden from admin lists; restore sets it back to inactive) |

## Column meaning traps
- `products.cost_price` and `order_items.cost`: `NULL` means unknown, not 0.
- `delivery_districts.fee`: `NULL` means "use global fee", `0` means free.
- `products.is_featured` / `is_new_arrival` are no longer written; the source of truth is `home_section_products`.
- Old settings keys `featured_title`, `delivery_dhaka`, `delivery_nationwide` are unused.

## Dumps and backups
- Real dumps live outside the project at `C:/laragon/backups/estore/` (not under `www`, so Laragon cannot serve them). They are never in Git. Only `database/estore_schema_demo.sql` (schema + demo data) stays in the repo.
- New local dump: `mysqldump -uroot --default-character-set=utf8mb4 --single-transaction --add-drop-table estore > C:/laragon/backups/estore/database_estore_YY-MM-DD.sql`
- Live backup: phpMyAdmin → Export, before every upload.

## Rebuilding the demo dump (after a new migration)
Never modify the real local DB.
1. Copy `estore` into a temporary DB `estore_demo_build`.
2. There, truncate `customers`, `orders`, `order_items`, `contact_messages`, `product_reviews`, `page_views`, `subscribers`, `wishlists`, `admin_users`, `announcements`, and every other table holding personal or activity data (check newer tables, e.g. all v19 log/payment/reset tables). Delete `settings.store_phone` and `store_email`; set demo delivery fees (global 120, Dhaka 60, others NULL).
3. Dump with `--skip-comments --skip-add-locks --skip-disable-keys --add-drop-table`, keeping the existing header comment.
4. Import into an empty temporary DB; check table count, permissions and migration markers; re-run the migrators and confirm data is unchanged.
5. Scan the file for phone numbers (`01[3-9]\d{8}`), e-mails, the live domain, `$2y$` hashes and IP addresses.
6. Drop the temporary DBs.
