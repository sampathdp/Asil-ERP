# Stage 2.6: Sales orders and sales processing

Module: `backend/app/Modules/Sales`. Frontend: `/sales`. Flow: quotation, sales order, approval, reservation, picking, dispatch, invoice. Customer returns and credit notes are Stage 2.7 ([STAGE2_CUSTOMER_RETURNS.md](STAGE2_CUSTOMER_RETURNS.md)). Receivables and collections are Stage 2.8 ([STAGE2_ACCOUNTS_RECEIVABLE.md](STAGE2_ACCOUNTS_RECEIVABLE.md)).

## 1. Decisions

| Topic | Decision |
|---|---|
| Stock writes | Only `StockLedger::post()` writes balances, cost pools and movements. A dispatch posts one `sales_dispatch` movement per line at the moving-average cost. Nothing else in Sales touches stock tables. |
| Reservation | A reservation is a separate ledger row (`stock_reservations`), not a balance field. Available = on hand − active reservations, counted in saleable locations only. Reserving locks the balance rows, so concurrent orders cannot over-reserve (ADR-052). |
| Price type | From channel and terms: wholesale + credit = `wholesale_credit`, wholesale + cash = `wholesale_cash`, retail = `retail_cash` (retail is cash only). Prices come from the existing Pricing module. |
| Price override | Needs `sales_orders.override_price` and a mandatory reason. No percentage limits are invented. |
| Credit control | Enforces only what is verifiable now: customer active, credit limit above zero, order total within the limit. Outstanding balance, overdue invoices and credit period are not enforceable until Stage 2.8. The order records `credit_check`: `not_required`, `limit_only`, `verified` or `override` (needs `sales_orders.override_credit` and a reason). |
| Tax | `tax_snapshot` is nullable and never calculated. Tax totals are 0 until the business supplies rules. |
| Maker-checker | The approver cannot be the creator or submitter. |
| Walk-in customers | Deferred. Every order needs a registered customer. |

## 2. Lifecycle

- Quotation: draft, submitted, approved, sent, accepted, converted, rejected, expired, cancelled. Conversion copies lines and prices to a draft order.
- Order: draft, submitted, approved, partially_reserved, reserved, picking, partially_dispatched, dispatched, partially_invoiced, invoiced, completed, rejected, cancelled. An approved order that is in fulfilment can be revised (quantities cannot go below what was dispatched or invoiced); each revision increments the revision number and re-checks credit and reservations.
- Pick list: open, completed, cancelled. Picking moves no stock; it records picked and short quantities and confirms locations.
- Dispatch: draft, posted, cancelled, reversed. Posting is the stock event. A posted dispatch with returns cannot be reversed.
- Invoice: draft, issued, cancelled. Only posted dispatch quantities that are not yet invoiced can be billed. An invoice with returns cannot be cancelled (`INVOICE_HAS_RETURNS`).

Over-reserve, over-dispatch and over-invoice are refused at every step, by application checks and by CHECK constraints on the quantity columns.

## 3. Locations

`warehouse_locations.is_saleable` (default true). Non-saleable locations hold quarantine, damaged and scrap stock. They are excluded from availability, from automatic dispatch picking, and an explicit dispatch from one is refused (`NON_SALEABLE_LOCATION`). The flag cannot change while the location holds stock (`LOCATION_HAS_STOCK`).

## 4. Financial boundary

An issued invoice carries `financial_posting_status = pending_ar_integration` and is reported as awaiting Accounts Receivable (ADR-055). No receivable, payment, receipt or ledger entry is created. Stage 2.8 binds `Shared\Contracts\CustomerReceivables`; until then `NoCustomerReceivables` is bound.

## 5. API

Under `/api/v1/sales`: `quotations`, `orders`, `picks`, `dispatches`, `invoices` (CRUD, workflow actions, `approvals` history), lookups (`customers`, `availability`) and `reports/*`. Money fields are decimal strings. Prices need `sales_orders.view_prices`; costs need `inventory.view_costs`. Reports: 18 plus a dashboard. Money columns are removed without `sales_reports.view_financials`. Full contract: `docs/api/openapi.json`.

## 6. Permissions and scope

Per-document permissions follow `sales_<kind>.<action>`. `sales_orders.view_all` sees every order in the organisation; otherwise a user sees only documents for customers assigned to the sales representative record linked to their login (none if they are not a representative), and only in warehouses they may access. Out-of-scope documents return 404, not 403.

## 7. Database

Tables: `stock_reservations`, `sales_orders`, `sales_order_items`, `sales_quotations`, `sales_quotation_items`, `sales_picks`, `sales_pick_items`, `sales_dispatches`, `sales_dispatch_items`, `sales_invoices`, `sales_invoice_items`, `sales_status_history`. Quantities are DECIMAL(19,4), money DECIMAL(19,4), with CHECK constraints (for example `quantity_dispatched <= quantity_approved`). Lock order inside transactions: order, return, invoice items, dispatch items, order items, each by ascending id.

## 8. Frontend

`/sales` dashboard (counts only), list, detail and create screens for each kind, workflow buttons gated by permission and state, a credit-override dialog on order submit, printable invoice, fulfilment creation from an order (`?order=`), and 18 reports.

## 9. Limitations and open decisions

- No outstanding-balance, overdue or credit-period enforcement (Stage 2.8).
- Tax is not calculated. Discount rules beyond price override are not invented.
- Walk-in customers are deferred.
- No UI to revise an approved order or to edit a draft order after creation (the API supports revision).
- A scheduled command to expire quotations is not included; expiry is checked when a quotation is sent, accepted or converted, and an authorised user can expire one manually.
- Roles other than Admin do not receive the new permissions automatically; assign them in role management.

## 10. Verification

Tests: `SalesOrderTest`, `SalesQuotationTest`, `SalesFulfilmentTest`, `SalesReportTest`, `SalesConcurrencyTest` (real processes: competing reservations, one dispatch posted by many processes, competing invoices). Frontend: `tests/unit/sales.test.tsx`. See the completion report for the exact results.
