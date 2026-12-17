# Open work (ideas; confirm with the owner before starting)

## Pending from 2026-12-08 (SEO and share buttons: done locally, not committed)
- [x] Upload to live (done 2026-12-09): `includes/seo.php`, `sitemap.php`, `robots.php`, `includes/partials_header.php`, `includes/render_page.php`, `product_details.php`, `category_products.php`, `contact.php`, `deals.php`, `.htaccess` (download the live `.htaccess` first). No DB or config change.
- [ ] After upload: test a product link in the Facebook Sharing Debugger (InfinityFree may block the crawler); try the share buttons; submit `sitemap.xml` in Google Search Console.
- [x] Commit and push (e3fefa6).
- [x] Admin share buttons, share image and Search Console code: done locally (see Upload list below).
- [x] Upload also (done 2026-12-09): `admin/products.php`, `admin/settings.php`, `admin/settings_save.php`.
- [x] Upload (share channel setting, done 2026-12-09): `includes/seo.php`, `product_details.php`, `admin/products.php`, `admin/settings.php`, `admin/settings_save.php`.
- [x] Return button in the customer's order list (done locally 2026-12-17). Upload: `account_dashboard.php`, `assets/css/account.css`.
- [x] Medium finding from `security_audit.js` was a false positive (`includes/reviews.php` checks `$file['size']` against `RV_IMG_MAX`); the audit regex now accepts any `['size']` check. Audit result: 0 findings.

## Hosting limits
- WhatsApp link previews do not work on InfinityFree: its bot check (`aes.js` challenge) blocks the WhatsApp crawler and generic bots (checked on live on 2026-12-09 with curl; only the Facebook crawler gets the real page). Facebook previews work (verified in the Sharing Debugger). On paid hosting without that check the existing OG tags should work with no code change; re-test with a WhatsApp link then.
- The Facebook Debugger warning `fb:app_id` is harmless; ignore it.

## Later

- Verify the real Steadfast API once keys exist; then customer-facing tracking code and a courier column.
- Automatic password reset delivery (SMS or e-mail).
- Admin product list: orders CSV, bulk actions; customer list pagination.
- Recreate a config comparison tool (`tools/compare_configs.php` was removed).
- Manual home sections: product ordering UI (`home_section_products.sort_order` exists); drag-and-drop section order.
- Measure home page queries (one per section).
- [x] Product thumbnails (400px WebP) done locally 2026-12-17: upload list in the chat; after upload open Admin → Image Thumbs and press Build Thumbs until "বাকি" is 0.
- Later: delivery sub-districts, product variants.
