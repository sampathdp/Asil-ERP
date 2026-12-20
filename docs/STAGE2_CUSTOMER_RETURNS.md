# Stage 2.7: Customer returns and credit notes

Module: `backend/app/Modules/CustomerReturns`. Frontend: `/customer-returns`. Flow: issued invoice, return request, approval, receipt, inspection, disposition, posting to stock, credit note.

## 1. Decisions

| Topic | Decision |
|---|---|
| Source | A return is raised against one issued invoice. Returns without an invoice are deferred. |
| Quantity holds | A return holds quantity on the invoice, dispatch and order lines from creation. Held amount: requested before receipt, received after receipt, received minus rejected once inspected, zero when rejected or cancelled. Holding past the invoiced quantity is refused (`OVER_RETURN`, 409). |
| Restock cost | Restocked units re-enter at the original dispatch movement cost, passed as `totalValue` on a `customer_return` movement. The moving average is not used for returns (ADR-053). |
| Dispositions | restock (saleable), quarantine and damaged (non-saleable location required), scrap (draft stock adjustment). |
| Segregation | The user who posts the return cannot be the inspector (`SELF_DISPOSAL`). The approver cannot be the creator or submitter. |
| Scrap | Posting creates a DRAFT stock adjustment (reason Damaged, decrease lines). It needs its own approval in the Inventory module; this stage does not write it off (ADR-054). |
| Credit note | Created only from a completed return, for accepted quantity not yet credited. Price is the invoice price, tax 0. Over-credit and duplicate credit are refused (`OVER_CREDIT`). Cancelling releases the credited quantity. |
| Financial boundary | Credit notes carry `pending_ar_integration`. No refund, settlement or receivable is created (ADR-055). |
| Warranty and supplier | A line can be flagged as a warranty claim and carry a supplier return reference as text. No supplier return is created (Stage 2.5 does not exist). |

## 2. Lifecycle

Return: draft, submitted, approved, received, inspected, completed, rejected, cancelled. `inspected` may be inspected again until it is posted. Credit note: draft, issued, cancelled.

1. Create: lines reference invoice lines and a reason. Holds are taken.
2. Submit, approve (maker-checker), or reject, return to draft, cancel (reason required).
3. Receive: the quantity that arrived (not above requested). The shortfall is released.
4. Inspect: rejected quantity per line, and dispositions that sum exactly to received minus rejected (`DISPOSITION_MISMATCH`). Rejected units never enter stock. No stock moves.
5. Dispose (post): one `StockLedger` posting for the restock, quarantine and damaged dispositions; a second post is refused (`RETURN_ALREADY_POSTED`). Missing cost basis refuses the post (`COST_BASIS_MISSING`) and leaves the return inspected.
6. Credit note: create, issue, cancel.

## 3. Reasons

`customer_return_reasons` are seeded lazily per organisation (7 defaults) and managed with `customer_return_reasons.manage`. Deactivate rather than delete.

## 4. API

Under `/api/v1/customer-returns`: `reasons`, `invoices` (issued invoices the user may return against), `eligible-lines`, the return CRUD and actions (`submit`, `approve`, `reject`, `return-to-draft`, `cancel`, `receive`, `inspect`, `dispose`, `approvals`, `history`), `credit-notes` (CRUD, `issue`, `cancel`), and `reports/*` (18 plus a dashboard). Costs need `customer_returns.view_costs`; prices need `sales_orders.view_prices`; report money needs `customer_return_reports.view_financials`.

## 5. Permissions

`customer_returns.{view,view_all,create,update,submit,approve,reject,cancel,receive,inspect,dispose,view_costs}`, `customer_return_reasons.manage`, `customer_credit_notes.{view,create,issue,cancel}`, `customer_return_reports.{view,view_financials}`. Scope follows Sales: a representative sees returns on their own customers and warehouses; others return 404.

## 6. Database

Migrations `2026_12_25_000100_add_saleable_flag_to_warehouse_locations` and `2026_12_25_000200_create_customer_return_tables`: `customer_return_reasons`, `customer_returns`, `customer_return_items`, `customer_return_dispositions`, `customer_credit_notes`, `customer_credit_note_items`, with CHECK constraints on quantities (`chk_cri_quantities`, `chk_crd_quantity`, `chk_ccni_quantity`). New document types `RET` and `CCN`. Stock posting type `customer_return`.

## 7. Frontend

`/customer-returns` dashboard, return and credit-note lists, create from an invoice (eligible quantities only), detail with receive, inspect (location choices limited to non-saleable locations) and post actions, credit note creation from a completed return, reasons, and 18 reports. Locations in the warehouse screen have a Saleable flag.

## 8. Limitations and open decisions

- Reversal of a posted return is not implemented. A wrong post needs a stock adjustment.
- Returns without an original invoice, walk-in customers and supplier returns are deferred.
- Credit notes are operational records. Receivable application, refunds and tax credit treatment belong to Stage 2.8 and need accounting decisions: whether to refund or offset, how to treat tax, and the write-off account for scrap.
- Restocking at the original cost is a policy choice; the business may prefer current average cost.
- Roles other than Admin do not receive the new permissions automatically.

## 9. Verification

Tests: `CustomerReturnTest` (flow, over-return, invoice rules, rejection, scrap and credit rules, quarantine availability, permissions, scope, failed posting), `CustomerReturnReportTest`, `CustomerReturnConcurrencyTest` (competing returns; one return posted by many processes). Frontend: `tests/unit/customer-returns.test.tsx`.
