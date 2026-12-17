# Products, images, home page content

## Product list and form
Files: `admin/products.php`, `admin/product_form.php`, `admin/product_add_for_mobile.php`
- List: 10/20/50/100 per page (default 20, whitelist); CSV export of the filtered set (UTF-8 BOM, prefix `'` for cells starting with `= + - @`).
- "কপি" opens `product_form.php?copy=ID` in a new tab. Nothing is written until Save. With the copy-images checkbox the server copies image files under new names (`_cpN`); never share files between products. `copy_from` works only for new products.
- Forms save only when the submit field `save_product` is posted.
- Uploading a real image removes the `default.jpg` rows in `product_images` (not the file); new `sort_order` starts after the current maximum.
- Image delete is POST `rm_image` + CSRF; never delete via GET.
- Cost price is optional: blank = NULL; invalid value saves nothing; an old form without the field keeps the existing value.
- Deleting a product must also delete its `home_section_products` rows (no FK cascade).
- SKU is optional, ≤40 chars, unique (checked in the form, no DB index); blank = NULL. A duplicate or too long value saves the product but not the SKU, with a warning. Copies start with an empty SKU. The quick-add mobile form has no SKU field.
- Rejected images (too big, wrong format, invalid, failed upload) and SKU warnings go into `flash['notes']`; `products.php` shows any non-ok flash as a persistent alert (`#flashAlert`), success stays a toast.
- Variants (color/size) are not supported: each variant is a separate product.

## Images
Files: `includes/image_processor.php` (`estore_process_image`, `estore_process_product_image`), `img_url()` in config

| Type | Size | Ratio |
|---|---|---|
| Product | 700×700 | 1:1 |
| Slider hero | 1200×675 | 16:9 |
| Slider side | 600×375 | 16:10 |
| Category | 400×400 | 1:1 |

- Larger images are center-cropped, smaller ones padded white.
- HEIC/HEIF and GD failures save the raw file; files over 5 MB or non-images are rejected.
- Cropped uploads cannot be recovered with CSS; re-upload.
- Keep `object-fit:cover` with boxes matching the image ratio (see `docs/frontend.md`).
- Product thumbnails: `uploads/thumbs/<original file name>.webp` (400×400 WebP, e.g. `product_22_1_0.jpg.webp`), made by `estore_make_thumb()` on every product image save (`product_form.php`, `product_add_for_mobile.php`, copy-images) and deleted with the original (`pf_unlink_with_variants`, `product_delete.php`, Unused Files trash). `img_thumb_url()` returns the thumbnail when the file exists, else the original, so nothing breaks if a thumbnail is missing. Used in product cards, cart, checkout and search suggestions; the product page keeps the original. Needs GD with `imagewebp` (live host checked: yes); without it no thumbnails are made. Old images: Super Admin → Image Thumbs (`admin/thumbs.php`) builds up to 40 per click. `uploads/thumbs/` is in `.gitignore` and skipped by the Unused Files scan. Local check: 18 products, 1490 KB originals → 389 KB thumbnails.
- Slider (hero), side-card, announcement-popup and category images are saved as WebP (JPEG if the server has no `imagewebp`; `estore_banner_ext()`): hero 1200×675, side 600×375, announcement max 900 px wide with transparency kept, category 400×400. Animated GIF announcement images are kept as GIF. Old PNG / heavy JPG files get a lighter copy `uploads/opt/<file name>.webp` from Admin → Media Manager → Image Thumbs → "Slider, Side-card, Announcement ও Category ছবি" (`estore_make_opt()`, 20 per click; a copy is kept only if at least 10% smaller, otherwise a `.skip` marker). `img_opt_url()` shows the copy on the home page (hero and side cards) in the announcement popup, and for category icons (home page and category page header), else the original. The copy is deleted with the original (`sliders.php` delete, `ann_unlink_image`, `cat_unlink`, Unused Files trash); `uploads/opt/` is skipped by the Unused Files scan. Slider delete now really removes the file (it never did before because of a reversed `strpos`) unless another slider uses the same file.
- Use `img_url()` (absolute) for image paths. Logo deletion is guarded by `sf_delete_logo_file()`.

## Home sections
Files: `includes/home_sections.php` (`hs_*`), `admin/home_sections.php`, `admin/home_section_form.php` · Permission: `manage_home_sections`
- Min 2, max 8 sections (`HS_MIN`/`HS_MAX`), enforced inside a transaction with `SELECT COUNT(*) … FOR UPDATE`.
- Types: `manual`, `category`, `discount`, `latest`, `bestseller`; product limit 1–48.
- `new_default=1` pre-ticks the section for new products. Empty sections are hidden on the home page.
- Product forms post `section_ids[]`; `hs_set_product_sections()` filters input.
- "সব দেখুন" button sits below the grid, centered; links to `shop.php?section=ID`.
- In `shop.php` do not mix named and positional SQL parameters (`hs_query_parts($sec, true)`).

## Announcements (bar + popup)
Files: `includes/announcements.php`, `admin/announcements.php`, `admin/announcement_form.php`, `assets/js/announcements.js`, CSS `.ann-*` · Permission: `manage_announcements`
- Bar shows on all pages; popup only on `index.php`.
- Admin text is shown exactly as typed (including Bangla digits).

## Other
- COD note: `settings.cod_note`, edited in settings, shown at checkout.
- Product card: `includes/partials_product_card.php`. Static pages: `includes/render_page.php`.
- Live search box `#suggestBox` stays outside the header with `position:fixed`, positioned by `positionSuggest()`.
- Flash messages: use `flash_message()`; prefixes `ok:` and `err:` differ in length.
- Review form is hidden after the customer already reviewed.

## Reviews (`includes/reviews.php`)
- A review needs at least one of: rating, text, image. No name field: the stored name is the customer account name; the public page shows first character + `***` (`rv_mask_name`, e.g. `R***`); admin sees the full name.
- `product_reviews.rating = 0` means "no rating"; averages use `AVG(NULLIF(rating,0))`.
- Images: up to 3 per review (`RV_IMG_COUNT`), each JPG/PNG/WEBP up to 1 MB (`RV_IMG_MAX`). Form field `images[]`; the browser shrinks big photos (max 1600 px JPEG) before upload and shows removable thumbnails (`#rvDrop`, `#rvThumbs`). Stored in `product_reviews.image` as paths joined by `|` (read with `rv_images()`), files `uploads/reviews/rv_*`, deleted together with the review (`rv_delete()`). Any bad file rejects the whole review and removes files already saved. Render through `rv_image_url()` (works from `admin/` too).
- `settings.review_auto_approve` (`1`/`0`) is switched on `admin/reviews.php` ("Auto Approve"); when on, new reviews are published immediately, otherwise `pending`.
- Throttle: `th_hit('review', 5, 60)` per IP.

## SEO and share preview
- Product page share buttons (Facebook, WhatsApp, copy link) use the canonical product URL.
Files: `includes/seo.php` (`seo_head()`, called by `partials_header.php`), `sitemap.php`, `robots.php` (served as `/sitemap.xml` and `/robots.txt` by `.htaccess`).
- A page sets `$pageTitle` and optionally `$seo` (`description`, `image`, `type`, `price`, `in_stock`, `jsonld`) before including the header. Fallbacks: `settings.store_about`; image = `settings.store_share_image`, else store logo.
- Settings (admin → Settings → SEO ও শেয়ার): `store_share_image` (uploaded like the logo, into `uploads/site_logo/`) and `google_site_verification` (letters, digits, `_`, `-`, 10-100 chars; a pasted full meta tag is reduced to its `content`). The verification meta is printed on every non-private page.
- Share channels: `settings.share_channels` (comma list from `share_channels()` in `includes/seo.php`: facebook, whatsapp, telegram, x, copy). Unset = facebook, whatsapp, copy; `-` = all off (share UI hidden everywhere). Saved from admin Settings (checkboxes); the product page and the admin products list both read it. To add a channel, add one entry (label, icon, color, id, URL template with `{url}`/`{name}`) to `share_channels()`.
- Admin products list: an icon-only Share button per active product opens a modal with the enabled channels (canonical product URL).
- Pages in `seo_private_pages()` and 404s get only `noindex` (no canonical/og, so order tokens are never repeated in tags). A new private page must be added to that list. Search results are `noindex, follow`.
- InfinityFree free hosting runs a JavaScript check that can block the Facebook/WhatsApp crawler (forum reports, not verified on this site), so previews may fail on live even with correct tags.
- Deleting a product that appears in past orders only archives it (`active=0`; `order_items.product_id` is RESTRICT). `admin/product_delete.php` returns `archived: true` with a Bangla message, and `admin/products.php` shows a warning toast and reloads instead of removing the row. The archive step also deletes the product's image/gallery/file-video files (and thumbs), clears `products.image` and the `product_images`/`product_videos`/home-section rows, skipping any file another product still uses. Order pages and invoices never show product images. Pressing Delete again on an already-archived (inactive) product frees its files the same way.
- Archived state: deleting a product that is in past orders sets `products.archived=1` (and `active=0`). `admin/products.php` hides archived products from All/Active/Inactive; the "Archived" status filter lists them with a Restore button (POST + CSRF; restores as inactive, `archived=0`). Stock report, purchase form product picker, product search API and the dashboard low-stock count skip archived products; stock ledger, orders, invoices and reports keep them.
