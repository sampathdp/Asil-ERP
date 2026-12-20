# Stage 2.3: Purchasing

**Status: IMPLEMENTED (code), pending the migration run on the development database** (see section 12). Business decisions are recorded as ADR-042 to ADR-047 in [DECISIONS.md](DECISIONS.md).

Scope: purchase orders (approval, revisions), goods received notes (stock posting), supplier invoices (three-way matching, supplier ledger posting), supplier payments (allocation, cheque lifecycle), supplier credit notes, purchasing reports and a `/purchasing` frontend.

Not in scope (unchanged from the brief): imports and landed cost, supplier returns (Stage 2.5), general ledger, bank reconciliation, sales, payroll, multi-currency revaluation.

## 1. Decisions taken with the product owner

| # | Decision |
| --- | --- |
| 1 | A document is in the supplier's terms currency. A goods received note is refused (`FX_NOT_SUPPORTED`) when the order currency differs from the organisation base currency, because stock cost is held in base currency and no exchange rate is stored. **Changed in Stage 2.4 (ADR-049):** if the receipt is linked to an import shipment holding an approved rate snapshot, it is valued with that rate; otherwise it is still refused. |
| 2 | A goods receipt posts stock only; it creates no liability. Stock cost is the order line's net unit cost (discount applied, tax excluded). An invoice price that differs from the order is a matching variance; it is not pushed back into stock cost. |
| 3 | Maker-checker everywhere: the person who creates and submits a document cannot approve it, for orders, receipts, invoices, payments and credit notes. There is no override. |
| 4 | Tolerances are organisation settings in basis points, default 0: `purchasing.price_tolerance_bps`, `purchasing.quantity_tolerance_bps`, `purchasing.over_receipt_bps`. |
| 5 | Rejected and damaged goods are recorded on the receipt line only. They never become stock and do not fulfil the order. Disposition is a free-text note. |
| 6 | A cheque posts to the supplier account when it **clears**. A bounce before clearing cancels the cheque and releases its allocations; a bounce after clearing reverses the ledger entry. |
| 7 | Advance payments are allowed: the unallocated remainder stays on the payment and shows as a supplier debit. |
| 8 | A credit note linked to an invoice reduces what is owed on that invoice when posted. A credit note without an invoice reduces the supplier balance only (it stays unapplied; there is no later "apply" step in this stage). |

## 2. Module layout

```
app/Modules/Purchasing/
  Actions/    ManagePurchaseOrders, ManageGoodsReceipts, ManageSupplierInvoices,
              ManageSupplierPayments, ManageSupplierCreditNotes
  Services/   PurchasingNumbers, StatusHistory, PurchaseOrderProgress, ThreeWayMatcher,
              InvoiceSettlement (the only code that changes amount_settled), PaymentMasking
  Support/    PurchaseAmounts (exact decimal line and total maths, half-up at 4 dp)
  Enums/      PurchaseOrderStatus, GoodsReceiptStatus, SupplierInvoiceStatus, MatchStatus,
              SupplierPaymentStatus, ChequeStatus, PaymentMethod, CreditNoteStatus, CreditNoteReason,
              DocumentKind, RevisionStatus
  Models/ Policies/ Http/{Controllers,Requests,Resources,routes.php}
  PurchasingPermissions.php, PurchasingServiceProvider.php
```

Stock is only ever written through `StockLedger::post()` (new posting type `purchase_receipt`, existing movement type `PurchaseReceipt`); the supplier account is only ever written through `SupplierLedger` (entry types `purchase_invoice`, `payment`, `credit_note`, `reversal`, enabled by default in `config/erp.php`). Purchasing never writes `stock_movements`, `stock_balances`, `product_cost_pools` or supplier balances directly.

## 3. Documents and workflows

**Purchase order** `draft -> pending_approval -> approved -> partially_received -> fully_received -> closed`, plus `rejected` and `cancelled`. An approved order is immutable; changes go through a **revision** (`POST .../revisions`), stored as JSON (`proposed`, `before`, `after`) and applied only when a different user approves it. A revision cannot reduce a line below what has been received.

**Goods received note** `draft -> submitted -> approved -> posted`, plus `cancelled` and `reversed`. Posting is one transaction: `StockLedger::post()` plus the order line `quantity_received`. It re-checks, under the order lock, the base-currency rule, the over-receipt tolerance and that no line is still pending inspection. A reversal uses `PostingReverser` and is refused while an active invoice references the receipt.

**Supplier invoice** `draft -> pending_approval -> approved -> posted -> partially_paid -> fully_paid`, plus `rejected`, `cancelled`, `reversed`. Three-way matching runs on submit (and `rematch`) and stores one finding per difference (`NO_PURCHASE_ORDER`, `PRODUCT_NOT_ON_ORDER`, `QTY_EXCEEDS_ORDERED`, `QTY_EXCEEDS_RECEIVED`, `GRN_NOT_POSTED`, `PRICE_VARIANCE`, `DISCOUNT_VARIANCE`, `TAX_VARIANCE`, `TOTAL_EXCEEDS_ORDER`, `OTHER_CHARGES`). Match status is `pending_matching`, `matched`, `matched_with_variance`, `disputed` or `approved_with_exception`; approving an invoice with variances needs an `exception_reason`. Posting writes one `purchase_invoice` ledger entry (unique per source), so a double post is impossible.

**Supplier payment** `draft -> approved -> posted`, plus `cancelled`, `reversed`. Allocations to invoices are never deleted; each is `planned` (reserved), `applied` (payment posted) or `released`. Cash/transfer payments post directly; cheques follow `pending -> deposited -> cleared` (posting) or `bounced`/`cancelled`. Bank account and cheque numbers are encrypted and shown masked without `supplier_payments.view_bank_details`.

**Supplier credit note** `draft -> pending_approval -> approved -> posted`, plus `rejected`, `cancelled`, `reversed`.

Every status change is recorded in one generic `purchasing_status_history` table and in the audit log.

## 4. API

All routes are under `/api/v1/purchasing`, authenticated, with `Idempotency-Key` honoured on create/approve/post/reverse.

| Area | Routes |
| --- | --- |
| Orders | `purchase-orders` CRUD, `submit`, `approve`, `reject`, `cancel`, `close`, `approvals`, `history`, `revisions` (+ `approve`, `reject`, `cancel`) |
| Receipts | `goods-received-notes` CRUD, `stock-impact` (preview), `submit`, `approve`, `cancel`, `post`, `reverse`, `approvals`, `history` |
| Invoices | `supplier-invoices` CRUD, `submit`, `rematch`, `approve`, `reject`, `dispute`, `cancel`, `post`, `reverse`, `approvals`, `history` |
| Payments | `supplier-payments` CRUD, `allocations` (+ `release`), `approve`, `cancel`, `post`, `reverse`, `cheque/{deposit,clear,bounce,cancel}`, `approvals`, `history` |
| Credit notes | `supplier-credit-notes` CRUD, `submit`, `approve`, `reject`, `cancel`, `post`, `reverse`, `approvals`, `history` |
| Reports | `reports/{dashboard, purchase-orders, outstanding-orders, goods-received, pending-invoices, supplier-invoices, overdue-invoices, payables-ageing, supplier-payments, cheques, payables-by-supplier, supplier-purchases, price-variances, rejected-goods, credit-notes, monthly-purchases}` |

Reports return `{ success, data, meta: { pagination, totals } }`; totals cover every matching row. The full contract is in [api/openapi.json](api/openapi.json).

## 5. Permissions

Permission names follow the registry rule (`<resource>.<action>`, one dot), so the brief's `purchasing.orders.view` form became:

`purchase_orders.{view,create,update,submit,approve,reject,cancel,amend}`, `goods_receipts.{view,create,submit,approve,post,reverse}`, `supplier_invoices.{view,create,submit,approve,post,reverse}`, `supplier_payments.{view,create,approve,post,allocate,reverse,view_bank_details}`, `supplier_credit_notes.{view,create,approve,post,reverse}`, `purchasing_reports.{view,view_costs,view_financials}`, `purchasing.view_prices`.

Admin receives them on `erp:sync-permissions`; no other role is granted any (explicit assignment, as in ADR-041). Prices are hidden without `purchasing.view_prices`; financial reports are refused without `purchasing_reports.view_financials`.

## 6. Database

Migrations `2026_12_22_000100` to `000500` add `purchase_orders`, `purchase_order_lines`, `purchase_order_revisions`, `purchasing_status_history`, `goods_received_notes`, `goods_received_note_lines`, `supplier_invoices`, `supplier_invoice_lines`, `supplier_invoice_receipts`, `supplier_invoice_matches`, `supplier_payments`, `supplier_payment_allocations`, `supplier_credit_notes`, `supplier_credit_note_lines`, and backfill five document sequences (`PO`, `GRN`, `SPI`, `SPY`, `SCN`, yearly) for every organisation. All money is `decimal(19,4)`; every uniqueness is per organisation. A generated column makes `(supplier, normalised invoice number)` unique across active invoices only (not cancelled, rejected or reversed); the same is done for credit notes. CHECK constraints keep `amount_settled` within `[0, total]` and `allocated_amount` within `[0, amount]`.

## 7. Concurrency

Lock order: document, purchase order, order lines, then (inside the ledgers) supplier account or stock rows. Payments lock the payment, then invoices by ascending id. Document series are created **before** the transaction opens (ADR-037) and numbers are taken inside it. `PurchasingConcurrencyTest` races real PHP processes against MySQL: a receipt posts stock once, a duplicate invoice number is stored once, an invoice and a payment each reach the ledger once, and competing payments cannot allocate more than an invoice's balance.

## 8. Frontend

Routes: `/purchasing` (work counts), `/purchasing/{orders,receipts,invoices,payments,credit-notes}` (list), `.../create`, `.../[id]` (detail with workflow buttons, matching findings, allocations, approval history) and `/purchasing/reports`. Buttons appear only for actions the user's permissions and the document's state allow; the API enforces both again. Form totals use exact integer arithmetic (`lib/purchasing.ts`), never floats, and are marked as estimates because the API recalculates.

## 9. Deviations from the brief (and why)

- One generic `purchasing_status_history` table replaces `purchase_order_approvals` and `supplier_payment_status_history`.
- Purchase order revisions are JSON documents (`proposed`/`before`/`after`) instead of a `purchase_order_revision_lines` table: a revision is immutable once decided and never queried line by line.
- Permission names use one dot (registry rule).
- No database triggers on the new tables: immutability of posted documents is enforced in the model/action layer and by the CHECK and unique constraints. Triggers remain on the append-only audit, stock and supplier ledger tables.
- **Attachments are not implemented.** The brief asked for document attachments through the Files module; they need a new file category and a link table and were left for a follow-up. No purchasing document currently accepts files.
- Tax is not capitalised into stock cost.

## 10. Open decisions for later stages

- Landed cost and imports (Stage 2.4): the receipt's `unit_cost` is the hook; the cost pool is untouched by invoices.
- Supplier returns (Stage 2.5) will consume `rejection_disposition` and post a `debit note` against the invoice.
- Applying an unlinked credit note to a later invoice needs an apply endpoint.
- Multi-currency: needs stored exchange rates; today non-base-currency suppliers can be ordered from and invoiced, but not received into stock.

## 11. Verification

See section 13 for what was run. Nothing is claimed beyond that list.

## 12. Running it on the development database

The development database `auto_diag_erp` has **not** received the Stage 2.1/2.2/2.3 migrations, and none were run during this work (all tests use `auto_diag_erp_test`). When ready:

```
cd backend
php artisan migrate --pretend      # review the SQL first
php artisan migrate
php artisan erp:sync-permissions   # registers the purchasing permissions and grants them to Admin
```

Then assign the purchasing permissions to the roles that need them. Regenerating the OpenAPI document needs more memory than the default: `php -d memory_limit=-1 artisan scramble:export --path=../docs/api/openapi.json`, then `pnpm gen:api` in `frontend`.

## 13. Results of the checks that were run

Run against the test database `auto_diag_erp_test` only:

- Backend suite (`php artisan test`): 280 passed, 2952 assertions. This run included the purchasing tests below; the concurrency test was run again on its own after a later fix (below) and passed (50 assertions).
- Purchasing tests: purchase orders, goods receipts, payables flow (invoices, payments, cheques, credit notes, masking, org isolation, reports) and `PurchasingConcurrencyTest` (real processes).
- The concurrency test found a real defect, now fixed: five payments created at once could each reserve the whole invoice, because the sum of planned allocations used the transaction snapshot taken before the invoice lock was granted. `InvoiceSettlement::available()` now uses a locking read.
- Pint: clean. Larastan: 0 errors.
- Frontend: `pnpm lint` 0 errors (2 existing warnings in supplier files), `pnpm typecheck` clean, `pnpm test` 95 passed, `pnpm build` succeeded.
- OpenAPI regenerated (75 purchasing paths; 174 Scramble inference warnings, not errors) and `schema.ts` regenerated.

Not verified: the migrations on the development database (not run, by instruction), a browser walk-through of the new screens, and attachments (not implemented).
