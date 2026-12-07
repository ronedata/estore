# Cost, purchases, expenses, stock, reports

The shop sells all kinds of goods bought from suppliers.

## Cost price
Files: `includes/costs.php` (`cs_*`)
- Average (weighted) cost: `(old_stock×old_avg + qty×price) / (old_stock + qty)` — `cs_weighted_avg()`.
- `order_items.cost` is a snapshot taken after order creation (`cs_snapshot_order()`; new items in `order_edit` use `cs_snapshot_items`). Existing snapshots never change.
- NULL cost = unknown. Never treat it as 0; show unknown items separately. Orders before v14 are unknown.

## Suppliers and purchases
Files: `includes/purchases.php` (`pu_*`), `admin/suppliers.php`, `supplier_view.php`, `purchases.php`, `purchase_form.php`, `purchase_view.php` · Permission: `manage_purchases`
- Saving a purchase raises stock and updates average cost in one transaction; the same product on two lines applies sequentially.
- Due = total − sum of payment rows. Never store a separate paid total.
- Payments: installments (≤ due, no future date) or one lump sum to a supplier, allocated oldest first with `FOR UPDATE`. A wrong payment row can be deleted.
- Cancel (`status='cancelled'`) only when paid = 0. Stock is reversed (not below 0); average cost is NOT reverted (fix by hand). Cancelled purchases are excluded from totals and their invoice number is reusable.
- Invoice number unique per supplier among active purchases. Quantity integer 1–100000; ≤100 lines; compare money in cents.
- Supplier can be deleted only without purchases. `purchase_items` snapshots the product name.
- Returns to supplier: `lg_return_create()` from `purchase_view.php`; lowers stock and writes the ledger. Customer returns/refunds: see `docs/orders.md`; reports subtract them (`rp_ret_parts()` in `includes/reports.php`).

## Expenses
Files: `includes/expenses.php` (`ex_*`), `admin/expenses.php` · Permission: `manage_expenses`
- Amount > 0 and ≤ 1 crore; no future date; title ≤160, category ≤60, note ≤255. POST + CSRF; CSV export.

## Stock ledger
Files: `includes/ledger.php` (`lg_stock_record*`), `admin/stock_ledger.php` · Permission: `view_stock_report`
- Every stock change (order, cancel, purchase, return, manual adjustment) is recorded with a reason. Damaged/lost stock uses the adjustment form (`do_adjust`).
- Stock report `admin/stock_report.php`: filtered table plus an inventory summary over all products (cost value, sale value, potential profit of known-cost products, unknown count).

## Reports
Files: `includes/reports.php` (`rp_*`), `includes/finance.php` (`fi_*`), `admin/report_orders.php`, `report_profit.php`, `report_purchases.php`, `report_expenses.php` · Permission: `view_reports` (stock tab needs `view_stock_report`)
- Cancelled orders are excluded from revenue, discount and delivery, but counted in total orders.
- Date range: `>= from 00:00:00 AND < to+1 day`. Invalid/array input falls back to the current month with a warning.
- CSV: all rows, UTF-8 BOM, formula-injection guard.
- P&L: revenue = sum of order totals; COGS = cost×qty of known-cost items only (warn about unknown items); net = gross − expenses. Basis `all` (non-cancelled, default) or `delivered`. Monthly table up to 36 months. Inventory purchases are not an expense.
- Order profit = total − sum(cost×qty); `null` ("অজানা") if any item cost is unknown.
- Purchase report: by purchase date, plus money paid in the period (by payment date); cancelled excluded.
- Money figures belong to reports only, never to the dashboard.
