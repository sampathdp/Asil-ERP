# Stage 2.4: Import management and landed cost

Module: `backend/app/Modules/Imports`. Frontend: `/imports` (`frontend/src/components/imports`). It builds on Inventory (2.1), Suppliers (2.2) and Purchasing (2.3). It adds no inventory engine, no payment system and no general ledger.

## 1. Decisions

| # | Decision |
|---|----------|
| 1 | A shipment stores an approved exchange-rate snapshot per linked order and invoice. Goods received notes linked to the shipment are valued with it (ADR-049). |
| 2 | Landed cost reaches the cost pool through value-only ledger movements (ADR-048). |
| 3 | Only the share belonging to stock still on hand is posted; the rest is recorded as unabsorbed (ADR-051). |
| 4 | FX differences, recoverable tax and gains/losses are recorded and reported, never posted. |
| 5 | The category treatment defaults are editable and need review (ADR-050). |

## 2. Module layout

`Enums/` (statuses, rate types, cost groups, allocation methods), `Models/`, `Policies/`, `Services/` (`AllocationEngine`, `LandedCostCalculator`, `ShipmentReceiving`, `ShipmentExchangeRates`, `ImportCategories`, `ShipmentHistory`), `Actions/` (`ManageShipments`, `ManageImportCosts`, `ManageExchangeRates`, `ManageLandedCosts`, `ManageImportDocuments`), `Http/` (controllers, resources, `routes.php`). Shared contract: `Shared\Contracts\ReceiptExchangeRates`.

## 3. Shipment lifecycle

`draft -> pending_approval -> approved -> booked -> in_transit -> arrived -> customs_processing -> customs_cleared -> partially_received -> fully_received -> closed`, plus `cancelled`. Status cannot be overwritten; every move goes through `transition` and is written to `import_shipment_status_history` and the audit log. Creator or submitter cannot approve (`SELF_APPROVAL`). Receiving states follow posted goods received notes: `partially_received` needs at least one posted linked receipt, `fully_received` needs every shipped quantity received (`QUANTITIES_OUTSTANDING`). A shipment with posted receipts or an approved or posted landed cost cannot be cancelled.

Items link to purchase order lines. Partial shipments are allowed; a line cannot be on the same shipment twice (`DUPLICATE_ITEM`) and the total shipped on all open shipments cannot exceed the ordered quantity (`QUANTITY_EXCEEDS_ORDER`). Received, rejected, damaged, outstanding and excess quantities are derived from posted linked receipts.

## 4. Exchange rates

`import_exchange_rates`: currency, rate (8 decimals), effective date, type (purchase order, invoice, customs, freight, payment, general), source, reference. A rate is pending until a different user approves it, and approved rates cannot be edited or deleted. Linking an order or invoice copies the rate onto the link (a snapshot), so later rates never change history. Charges in a foreign currency use an approved rate the same way. Base-currency amounts are `round4(amount x rate)`.

## 5. Charges and classification

Categories are configurable (20 defaults per organisation, created on first use): freight, insurance, handling, clearance as capitalized; customs duty and levies as non-recoverable tax (entered into inventory cost); VAT as recoverable tax; bank charges as financial; demurrage, storage and miscellaneous as expense. A charge records vendor, optional supplier invoice, currency, rate, base amount, treatment, allocation method and an `is_estimate` flag. Estimated customs charges are shown as estimates and produce a calculation warning; they are not blocked. Treatment must be reviewed by a user with `import_costs.review` (the reviewer may change it, with a note). No customs rate is built in.

## 6. Landed-cost calculation

Per item the purchase cost is `extend(quantity_shipped, round4(unit_price x rate))`, matching how the receipt was valued. Each capitalized charge is shared by its method: value, quantity, weight, volume, equal or manual. `AllocationEngine` uses the largest-remainder method at 4 decimals: shares are rounded down, the leftover 0.0001 steps go to the largest discarded fractions (ties to the lower line), so shares always add up to the charge exactly. Missing weight or volume gives `ALLOCATION_BASIS_MISSING`; manual shares that do not add up give `MANUAL_ALLOCATION_MISMATCH`.

Worked example (from the tests): freight 40,000 by weight (100 kg and 300 kg) gives 10,000 and 30,000; duty 50,000 by value gives 25,000 each; insurance 1,001 equally gives 500.50 each; VAT 20,000 is excluded. Product A's pool value goes from 150,000 to 185,500.50 and 100 units stay 100 units.

Workflow: `draft -> pending_review -> approved -> posted -> reversed` (or `cancelled`). Another user must approve (`SELF_APPROVAL`). One open calculation per shipment; a charge belongs to one active calculation, and charges in an active calculation are locked (`COST_LOCKED`). Each calculation stores a JSON snapshot of the rates, methods and charges it used. Posting requires the shipment to be `partially_received` or `fully_received`.

## 7. Inventory integration

Posting calls `StockLedger::post()` with `landed_cost_in` lines, one per product. Absorption and reversal follow ADR-051. The posting is idempotent: duplicate posts return `LANDED_COST_ALREADY_POSTED`, enforced by `uq_stock_postings_source` and a unique (calculation, kind) row. Reversal posts `landed_cost_out` and releases the charges.

## 8. Financial behaviour

No supplier ledger entry, payment or accounting entry is created. Unabsorbed value, FX differences, recoverable tax and expenses are reported for the accountant. Money is shown only to users with `import_shipments.view_financials` or `import_reports.view_financials`.

## 9. API

Prefix `/api/v1/imports`: `dashboard`, `reports/{report}` (18 reports), `exchange-rates` (+approve, reject), `cost-categories`, `landed-costs`, `shipments` (CRUD, submit, approve, reject, transition, history, audit), `shipments/{id}/purchase-orders|invoices|receipts` (link, unlink), `items`, `costs` (+cancel, review), `documents` (+remove, download) and `landed-costs` (+recalculate, submit, approve, reject, cancel, post, reverse). Create, approve, post and reverse endpoints use the `idempotent` middleware.

## 10. Permissions

`import_shipments.{view,create,update,submit,approve,manage_items,manage_status,manage_documents,view_financials}`, `import_costs.{view,manage,review,manage_categories}`, `import_exchange_rates.{view,manage,approve}`, `landed_costs.{view,create,submit,approve,post,reverse}`, `import_reports.{view,view_financials}`. Only the Admin role receives them on sync.

## 11. Database

Migrations `2026_12_23_000100` to `000300`: 14 tables (rates, categories, shipments, order/invoice/receipt links, items, calculations, charges, lines, allocations, postings, status history, attachments), three document sequences (IMP, LCC, LCA) and a relaxed `stock_movements` direction constraint. Money is `decimal(19,4)`, rates `decimal(19,8)`; CHECK constraints keep rates, quantities and charges positive.

## 12. Frontend

Routes: `/imports`, `/imports/shipments` (+ `create`, `[id]`, `[id]/edit`, `[id]/costs`, `[id]/costs/create`, `[id]/landed-cost`, `[id]/landed-cost/review`), `/imports/landed-costs`, `/imports/exchange-rates`, `/imports/reports`. The shipment page has ten tabs: Overview, Products, Purchase documents, Shipping info, Customs, Import expenses, Landed cost, Documents, Timeline, Audit history.

## 13. Limitations and open decisions

- The migrations have not been run on the development database; they run on the test database.
- Landed cost posts only after receipt. Late receipts after posting need a reversal and a new calculation.
- Unabsorbed value has no accounting entry; the accountant must decide how to treat it.
- Estimated customs charges are flagged, not blocked.
- Document attachments reuse Files; document types are fixed in code.
- Stage 2.3 purchasing documents still have no attachments.
- Decision for accounting: how FX differences and recoverable VAT are booked once a ledger exists.

## 14. Verification

Backend: `LandedCostFlowTest` (8), `ShipmentTest` (7), `ImportsConcurrencyTest` (real processes: one receipt link, one posting, distinct numbers), `AllocationEngineTest` (11); full suite, Pint and Larastan. Frontend: `imports.test.tsx`, lint, typecheck, build. See the final report for the numbers from the last run.

## 15. Stage 2.5

Supplier returns can start: they use the receipt cost and the supplier ledger, and can read posted landed cost per product from `import_landed_cost_lines`.
