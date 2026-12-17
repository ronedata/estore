# Cart, checkout, delivery, orders, payments, courier

## Cart and checkout
Files: `cart.php`, `cart_add.php`, `cart_update.php`, `cart_remove.php`, `cart_count.php`, `checkout.php`, `place_order.php`, `success.php`
- "কার্ট খালি করুন" posts `all=1` + CSRF to `cart_remove.php` after a confirm; GET never empties the cart.
- `+` / `−` / input changes auto-save via `cart_update.php` after 350 ms (fetch, `redirect:'manual'`).
- "চেকআউট করুন" must stay a submit button (`name=next value=checkout.php`); a plain link loses unsaved quantities.
- Cart badge (`#cartCount`, `#bnCartCount`) = number of distinct products, not the sum of quantities. Same rule in `cart_count.php`, header/footer partials and cart JS.
- Each cart row shows unit price (`.cr-price` + "প্রতিটি") and a separate line total (`.cr-line`); totals and badges update without reload.
- All money, quantities, phones and dates use English digits (see `docs/frontend.md`). JS cart requests must send the CSRF token from `meta[name=csrf-token]`.
- `place_order.php` writes `customer_id` only after validating the logged-in customer.
- After the order insert, cost snapshot runs as a separate step (`cs_snapshot_order()`), so a missing column never blocks an order.

## Delivery charge
Files: `admin/delivery.php`, `includes/delivery.php` (`dl_quote()` is the only calculation), `assets/js/district-picker.js` · Permission: `manage_delivery`
- `fee` NULL (blank) = global (`settings.delivery_global`); 0 = free. Never convert `''` to 0.
- If every product has the `free` tag the fee is 0. Computed on the server; client fee/flags are ignored.
- `orders.shipping_area` ENUM stays unchanged; `shipping_district` (Bangla name) is separate; area is filled automatically (Dhaka → `dhaka`, else `nationwide`).
- Old cached checkout forms without `district_id`: `shipping_area=dhaka` → Dhaka district, else global. An invalid `district_id` rejects the order.
- Empty/missing district table: hide the field and use the global fee.
- District picker is a searchable combobox (Bangla, English and old spellings via `dl_aliases()`): dropdown on desktop, full-screen sheet at ≤640px (16px input font). The real `<select name=district_id>` stays as the submitted field and works without JS. The panel is appended to `<body>` with `position:fixed`. Shared by checkout and `admin/order_edit.php`.
- Future sub-districts: new `delivery_upazilas` table keyed on `delivery_districts.id`.

## Discount
Files: `admin/order_edit.php`, `includes/order_discount.php` (`od_resolve()`) · Permission: `manage_orders`
- total = subtotal − discount + delivery. `orders.total` is the net value.
- Admin enters ৳ or %; the money amount is stored. Later item changes keep the amount, capped at subtotal (with a message).
- Server recalculates; reject negative, text, array, >100% or >1 crore.
- `discount_by` = admin who set/changed the amount; note ≤160 chars; discount 0 → both NULL.
- Customer pages show only the amount; note and author are admin-only.
- "Update Price" also saves the shipping fee.

## Order privacy and tracking
Files: `includes/order_access.php` (`oa_*`), `track_orders.php`, `single_order_details.php`, `success.php`
- An order id (`?id=`) must never reveal name/mobile/address to a guest or another customer.
- `track_orders.php` is public: a mobile number lists the last 7 days, then "আরও দেখুন" loads 10 more (`?more=1&before=ID`). The list has no customer name.
- Wrong order-code attempts are rate limited per IP (10 per 10 minutes, `tracking_attempts`).
- Order details require customer login and ownership (`customer_id` or same mobile); a token does not open them. The secret token `?t=<32 hex>` (`orders.public_token`) is only for `success.php`.
- Accepted formats: mobile `01…`, `+8801…`, `8801…`; code `ORD0000034`, `ord34`, `#34`.

## Admin order list and printing
- Default date range is the last 30 days; invalid/array dates fall back; `from > to` is swapped.
- Query by range (`created_at >= from 00:00:00 AND created_at < to+1 day`), not `DATE(created_at)`, so the index is used.
- Invoice (`admin/order_print.php`): use `col-12 col-sm-6` and `@media print` rules; never rely on Bootstrap `lg`/`xl` in print (page width ≈794px). `@page{size:A4;margin:12mm}`. Shows the store logo, or only the store name when there is no logo file.

## Status history and payment collection
Files: `includes/ledger.php` (`lg_status_log`, `lg_pay_sync`), `admin/order_payment.php` · Permission: `manage_orders`
- `order_status_history` records who changed what and when.
- `order_payments` rows are the source; `lg_pay_sync()` derives `paid_amount` and `payment_status` (`unpaid`/`partial`/`paid`).
- No overpayment, no future date. POST + CSRF.
- Receivable report `rp_receivable()` covers delivered orders. Revenue is not payment-based. Orders older than v19 have no payment records.

## Coupons
Files: `includes/coupons.php` (`cp_*`), `admin/coupons.php`, `coupon_check.php` (AJAX), coupon box in `checkout.php`, applied in `place_order.php` · Permission: `manage_orders` (no separate permission)
- A coupon is `percent` (optional max discount) or `fixed`, with min order, start/end date (inclusive), total usage limit and per-mobile limit (all optional). Codes are stored upper-case, 3–40 chars `A-Z 0-9 _ -`.
- The discount applies to the subtotal only (never delivery, never above the subtotal) and is written into `orders.discount` with `discount_note='কুপন: CODE'`, `discount_by='coupon'` and `orders.coupon_code`. So totals, returns, reports and the invoice need nothing extra.
- `coupon_check.php` only previews: it recomputes from the session cart, ignores any client amount, needs CSRF and is rate limited (`th_hit('coupon', 30, 10)`). `place_order.php` validates again inside the order transaction with the coupon row locked (`cp_evaluate(..., lock)`), then `cp_redeem()` writes `coupon_redemptions` (unique per order). A failed coupon aborts the order with a reason.
- Usage counts ignore cancelled orders, so cancelling frees the use. A coupon that was ever used cannot be deleted (deactivate it instead).
- An admin can still edit the order discount later in `order_edit.php`; `coupon_code` stays for tracking.

## Customer returns and refunds
Files: `includes/returns.php` (`cr_*`), `admin/order_return.php` (POST handler), "Customer Returns" card in `admin/order_view.php`, list page `admin/returns.php` · Permission: `manage_orders`
- Only `delivered` orders can have returns. A reason (≥2 chars) is required (form field `required` + server check in `cr_create()`); the form suggests common reasons. Per line: qty up to what is left (sold − already returned) and a "Back to Stock" flag (good condition → stock +qty and ledger reason `return_customer`; damaged → no stock change, the cost stays a loss).
- `orders.total` never changes. `orders.returned_amount` (value of returned goods) and `orders.refunded_amount` (money given back) are derived sums of `customer_returns` (`cr_resync()`).
- Returned value per line = qty × price × (1 − order discount ÷ subtotal), so the order discount is shared proportionally. Delivery charge is never part of a return.
- Net total = total − returned; net paid = received − refunded; due = net total − net paid (`lg_order_money()`). `payment_status` can be `refunded` (everything returned and settled).
- Refund cap = money received beyond the net total after the return (`net_paid − net_total`); a refund can also be added later to the latest return ("Add Refund"). Methods: `cr_methods()`.
- Status display: `cr_return_state()` gives `null|'partial'|'full'`. Customer order page shows a badge `#odReturnState` plus a last stepper step `#odReturnStep`; admin shows `#ovReturnState` (order view) and `.ret-badge` ("Returned" / "Partly returned") in the orders list.
- Deleting a return (`cr_delete()`) takes restocked goods out of stock again (never below 0, ledger reason `return_customer_undo`) and recomputes the order.
- An order with returns cannot be cancelled (guard in `sync_order_stock_status()` and `order_edit.php`) and its items/quantities are locked in `order_edit.php`; address and notes stay editable.
- Reports: revenue, net sales, COGS, receivable, category/product profit and per-order profit subtract returns (`rp_ret_parts()`); restocked returned goods reverse their cost, damaged ones do not. Customer pages: `single_order_details.php` shows a "ফেরত" card (date, product × qty, returned value, refund amount and method) and "ফেরতের পর মোট"; reason, notes, damaged flag and the admin name are never shown. `success.php` shows the discount row, labelled "কুপন (CODE)" only when `coupon_code` is set and `discount_by='coupon'` (an admin-edited discount is labelled "ডিসকাউন্ট").

## Customer return requests
Files: `includes/return_requests.php` (`rq_*`), `return_request.php` (customer POST), card in `single_order_details.php`; admin: approve/reject in `admin/order_return.php`, cards in `admin/order_view.php` and `admin/returns.php`.
- Allowed for a `delivered` order within `settings.return_request_days` (default 7, 0 = off, edited on `admin/returns.php`), counted from the latest `delivered` status history row, else the order date.
- The customer order list (`account_dashboard.php`) shows a "ফেরত দিন" link (`.ac-ordret`, below the order row, linking to `single_order_details` `#odRequest`) only when `rq_eligible()` is true for a delivered order. The row also shows a `.ac-retpill` badge ("Returned" / "Partly returned", from `cr_return_state()`) because the order status itself stays `delivered` after a return. Each row is wrapped in `.ac-ordw` (the filter/show-more JS works on the wrapper, so the link is never nested inside the row link).
- One open (`pending`/`approved`) request per order, 3 requests at most. The customer may cancel only a pending one.
- Approve changes no stock or money. The admin records the real return with the normal return form (pre-filled from the approved request); saving it marks the open request `completed` (even if fewer items), deleting that return sets it back to `approved`.
- The admin can switch between approved and rejected (`completed` and `cancelled` are final). Re-approving needs a delivered order and no other open request, and drops the old rejection note.
- Reject needs a note. `admin_note` is shown to the customer; the admin can edit or clear it later (not for cancelled requests; a rejected one cannot be left empty). Approving with an empty box keeps the saved message.

## Courier (Steadfast) — built, off by default
Files: `includes/steadfast.php` (`sf_*`), `admin/courier.php`, `admin/courier_action.php`, courier card in `admin/order_view.php`, lock in `admin/order_edit.php` · Permission: `manage_courier`
- When disabled, keyless or columns missing (`sf_ready()` false), make no outbound call.
- WARNING: all API details (base URL, headers, endpoints, field and status names, tracking URL) live in `sf_profile()` and are NOT verified against official documentation. Before enabling: run the connection test and one small real order; fix only `sf_profile()` if they differ.
- Base URL must be https (http only for 127.0.0.1/localhost mocks). Keys live in `settings`, are masked in the UI, removed from logs; saving a blank key keeps the old one.
- Double send is prevented by claiming `courier_status='sending'` (stale after 5 minutes).
- COD orders send `cod_amount` = total; online payment sends 0.
- Status sync is button-based (no webhook). With `steadfast_auto_status=1` status only moves forward; cancelled restores stock.
- After sending, name, mobile, address, delivery fee, discount and items are locked; status and notes stay editable.
- Not built yet: tracking code on the customer order page, courier column in the order list.
- InfinityFree may block inbound webhooks; verify outbound cURL works on live before enabling.
