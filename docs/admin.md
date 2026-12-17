# Admin panel

## Login and permissions
- URL `/admin/login.php`. Users are in `admin_users`. Never write passwords in code or docs.
- `admin/auth_functions.php`: `can()`, `gate()`. Role `Super Admin` bypasses all checks. `can()` returns false for an empty permission list even for Super Admin, so test sessions need at least one permission.
- `admin/permission_labels.php` maps identifiers to Bangla label, icon and group. Group names must match sidebar groups exactly: Sales / Customers / Products & Catalog / Purchase & Accounts / Reports / Site Design / System. Menu names, table headers and `data-label` values are English. Labels must match sidebar menu names.
- Messages use `manage_messages` (not `manage_pages`).
- Sales → "Coupons" (`coupons.php`) and "Returns" (`returns.php`) use `manage_orders`; the return form lives on `order_view.php` (see `docs/orders.md`).
- Unread-message badge: `$navBadges` in `admin/header.php` (key = menu `href`). It is an `<em data-count>` shown by CSS, so menu link text stays unchanged.
- `admin/security.php`, `admin/login_security.php`, `admin/backup.php`, `admin/unused_files.php` are Super Admin only.

## Media Manager
Menu label: "Media Manager" (Super Admin only; System group). One menu item for four tabs, drawn by `mm_tabs()` in `includes/media.php`: Overview and Folders (`admin/media.php`), Unused Files (`admin/unused_files.php`), Image Thumbs (`admin/thumbs.php`). The three files all highlight the one menu item (`files` list in `admin/header.php`).
- `includes/media.php` (`mm_*`): `mm_files()` walks `uploads/` (read only), `mm_folder_stats()`, `mm_filter()` (dir, type, q, sort), `mm_url()`, `mm_preview_url()` (thumbnail when it exists), thumbnail counting (`mm_thumb_sources/state`).
- Overview: totals, folder bars, link cards with unused and thumbnail summaries, 8 biggest and 8 newest files. Folders: folder cards, name search, type (image/video), sort (name, size, new, old), 48 per page. `dir` is only accepted when it is an existing top-level folder; `type`, `sort`, `page` are whitelisted/clamped.
- By Product (`media.php?tab=products`): list of products with image/video counts, total size, and flags "ছবি নেই", "ফাইল নেই" (DB points to a missing file), "ছোট কপি নেই"; filters for each flag and "ভিডিও আছে", search by name or ID, 20 per page. `pid=N` opens a detail view: every image (role main/gallery, pixel size, file size, thumbnail size, status) and videos (file or YouTube link), with an Edit Product link. Data from `mm_products()`.
- Compare (`media.php?tab=compare`): each product image (from `mm_thumb_sources()`) with the original and the 400px thumbnail side by side, pixel size and file size of both, and the saved % badge; summary of total original vs thumbnail size; filter (all / with / without thumbnail), sort (big original, most saved, name), 12 per page. The thumbnail is a centre crop to a square, so a non-square original shows its edges cut in the thumbnail.
- "Where used": `mm_usage()` maps a file name to its DB uses (products main/gallery/video, categories, sliders, announcements, reviews, settings such as logo). Folders cards show these as chips and the "ব্যবহার" filter (all / ডাটাবেসে ব্যবহৃত / ডাটাবেসে নেই) uses it. It reads the DB only; the real unused check (DB + code) stays in Unused Files.
- Nothing is deleted or moved here; deleting stays in Unused Files (trash first, then permanent).

## Unused files
Menu label: reached through Media Manager → Unused Files.
Files: `admin/unused_files.php`, `includes/unused_files.php` (`uf_*`)
- A media file in `uploads/` is unused when its name appears in no DB text column and no project PHP/CSS/JS file. `_sm/_md/_lg` variants follow their base file.
- Never listed: `default.*`, `payment_logos/`, files younger than 24 hours. If the DB mentions no file at all, nothing can be moved.
- Flow: move to `uploads/_trash/` (same relative path), then restore or delete permanently. A trashed file that is referenced again cannot be deleted.
- A new table or place that stores file names is covered automatically as long as the file name is stored as text.

## Image thumbs
Menu label: "Image Thumbs" (Super Admin only). Files: `admin/thumbs.php`, `includes/image_processor.php` (`estore_make_thumb`, `estore_thumb_abs`, `img_thumb_url`). Second section on the same page: slider, side-card, announcement and category images with original size, optimized copy size, saved % and status; "Optimize Images" builds up to 20 per click. Lists the product images from `product_images.image` / `products.image`, shows how many already have a thumbnail and the size saved, and "Build Thumbs" makes up to 40 per click (POST + CSRF). See `docs/catalog.md` (Images).

## New order alerts
Files: `includes/order_alerts.php` (`na_*`), `admin/new_orders.php` (JSON), `assets/js/admin-alerts.js`, bell/panel/toast markup in `admin/header.php` · Permission: `manage_orders` (no bell for other admins)
- "New" = `orders.admin_seen_at IS NULL` (v22 backfills old orders as seen). Opening `order_view.php` (checked before the header renders, only with `manage_orders`) or "Mark all seen" sets it; it is shared by all admins.
- The bell (sidebar and phone top bar) shows the count; the Orders menu item and its Sales group show the same badge; the tab title gets a `(n)` prefix; `orders.php` marks unseen rows with a "New" badge.
- The page polls `new_orders.php` every 30 s while the tab is visible (also when it becomes visible). A bigger `latest_id` than the page started with means a new order: a toast (9 s) and a two-tone beep (WebAudio, no sound file; the browser needs one click/key on the page first; the user can turn it off in the panel, kept in `localStorage.naSound`).
- Test hook: `window.AdminAlerts.poll()`. Alerts are admin-only; there is no e-mail/SMS/Telegram (free hosting does not deliver mail reliably).

## Adding a menu (4 places)
1. `admin/header.php` `$NAV_GROUPS`: one item with `can` (permission or `'super'`), `files` (every page that should highlight it), `href`, `icon`, `label`.
2. `admin/permission_labels.php`.
3. `get_first_allowed_page` in `admin/auth_functions.php`.
4. A migration inserting the permission.
Then update the permission count in `tools/verify_permissions_ui.js` (currently 22).

## Sidebar
- The current page's group is open (server side); others collapsed; manual state in `localStorage.adminNavOpen`.
- A group with no allowed items has no header. Collapsing CSS applies only under `html.js`. Group headers are `<button>`, not `<a>` (tests rely on this).

## Dashboard (`admin/index.php`)
- Shows NO money values (no revenue, profit, dues or order totals) — counts only.
- Order: greeting hero → today cards (with yesterday comparison) → month cards, category donut, status bar (needs `view_reports`) → "মনোযোগ দরকার" alerts → quick actions (per permission, no settings tile) → latest 8 orders.
- No chart libraries or images; CSS only; Font Awesome, no emoji.
- Tests depend on ids: `kOrdersToday kPendingToday kLowStock dMonthOrders dMonthItems dMonthDelivered dOldPending aOutStock aLowStock aSupplierDue dashChart dashCats dashStatus dashQuick dashOrders` (check `tools/verify_dashboard.js` before renaming).

## Store name
`admin_store_name()`: `settings.store_name`, fallback `APP_NAME`, max 60 chars, escaped. Same value as the public site.

## Backup
Files: `admin/backup.php`, `includes/backup.php` (`bk_*`)
- Streams downloads from PHP (no exec/mysqldump); nothing is stored on the server.
- The demo dump keeps only structure for personal tables. The code zip excludes `uploads/ logs/ database/ tools/ docs/ private/ .git` and config files (`private/` holds the DB credentials).
- Zip needs `ZipArchive`; local Apache has `extension=zip` disabled, so test with `php -S 127.0.0.1:8123 -t .`.

## Other pages
- Settings: `admin/settings.php`, saved by `admin/settings_save.php` (includes the SEO share image and Google verification code). Product pages use the `manage_products` permission.
- Page views: `admin/page_views.php` (`view_page_views`). Security report: `admin/security.php`.
- Customers: `admin/customers.php` (`manage_customers`), includes the password reset link button (see `docs/security.md`).
- Admin pages must work on mobile; run `tools/verify_admin_mobile.js` after layout changes.
