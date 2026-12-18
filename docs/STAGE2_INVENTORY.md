# Stage 2.1: Inventory Engine

**Status: IMPLEMENTED.** The business decisions in section 3 were approved as proposed (all of B1–B16, recommended options). They are recorded as ADR-027 to ADR-034 in [DECISIONS.md](DECISIONS.md).

Scope: the stock ledger, stock balances, costing, opening stock posting, stock adjustments, warehouse transfers, inventory permissions, screens and reports. Suppliers, purchasing, imports, landed cost, sales, invoicing, payroll and commissions are out of scope; the ledger is built so those modules can post to it later. No transactions are created for those future modules.

## 1. Repository findings that shaped the design

| Finding (verified in code) | Consequence |
| --- | --- |
| Modular monolith; Warehouses depends on Products and Organization; nothing depended on Warehouses. | New **Inventory** module to the right of Warehouses (depends on Products, Warehouses, Organization, System, Audit). Warehouses and Products never import Inventory. |
| `opening_stock_batches` had draft/submitted only, no posted state. | Additive migration: `reference_number`, `posted_by/at`, `stock_posting_id`, `reversed_by/at`, `reversal_reason`, `reversal_posting_id`; `OpeningStockStatus` gains `posted` (terminal except reversal) and `reversed` (final). A posted batch can never be reopened or edited. |
| `PrepareOpeningStock` validates lines while drafting. | Posting re-validates everything under lock (master data may have changed since submission). |
| Products have one unit of measure; no conversions. | Stock is kept in the product's unit. The unit (and its decimal rule) cannot change once the product has stock movements. |
| `SaveProduct`, `SaveUnitOfMeasure`, `SaveWarehouse`, `SaveWarehouseLocation` allowed changes that would corrupt stock history. | Products and Warehouses declare guard contracts (`ProductStockGuard`, `WarehouseStockGuard`, default no-op); Inventory binds `InventoryStockGuard`. Dependency direction preserved. |
| `inventory.allow_negative_stock` setting existed, unused. | Setting it to `true` is refused with a validation error (B2). |
| `users.branch_id` existed; no Stage 1 module scoped by branch. | Branch scoping introduced for inventory only (B9) through `OrganizationMember::branchId()`. |
| `DocumentNumberGenerator` (gap-free, row-locked). | New types `opening_stock` (OPS), `stock_adjustment` (ADJ), `stock_transfer` (TRF), `stock_reversal` (REV), format `{PREFIX}-{YYYY}-{SEQ}`, 5 digits, yearly reset. |
| `EnforceIdempotency` per user + key. | Posting endpoints use it **and** a database unique key on the posting source. |
| Audit tables append-only (model guards + MySQL triggers). | Same mechanism for `stock_postings` and `stock_movements`. |
| `DocumentNumberConcurrencyTest` spawns OS processes. | Same pattern in `InventoryConcurrencyTest`. |

## 2. Module layout

```
app/Modules/Inventory/
  Actions/      PostOpeningStock, ManageStockAdjustments, ManageStockTransfers
  Services/     StockLedger (the only writer of movements, balances and cost pools),
                CostCalculator, PostingReverser, InventoryReconciler, InventoryScope,
                BusinessDates, InventoryStockGuard
  Data/         PostingInstruction, MovementInstruction
  Enums/        PostingType, MovementType, AdjustmentReason, AdjustmentDirection,
                StockAdjustmentStatus, StockTransferStatus
  Models/       StockPosting, StockMovement (append-only), StockBalance, ProductCostPool,
                StockAdjustment(+Line), StockTransfer(+Line), StockTransferReceipt(+Line)
  Policies/     StockLedgerPolicy, StockAdjustmentPolicy, StockTransferPolicy,
                OpeningStockPostingPolicy (all through ScopesToWarehouses)
  Console/      ReconcileInventory (erp:inventory-reconcile, scheduled daily 02:30)
  Http/         controllers, requests, resources, routes
  InventoryPermissions.php, InventoryServiceProvider.php
```

`StockLedger::post(PostingInstruction)` is the single entry point. Future modules (purchasing, sales, returns) post through it; the movement types they will use already exist in `MovementType` but nothing creates them yet.

## 3. Approved decisions

| # | Decision | Approved rule |
| --- | --- | --- |
| B1 | Costing method | Perpetual **moving weighted average per product per organisation** (one cost pool per product across all warehouses). Transfers never change value. |
| B2 | Negative stock | **Refused always** (`INSUFFICIENT_STOCK`); `inventory.allow_negative_stock = true` is rejected by the settings API. |
| B3 | Reservations | None in 2.1. `available = on hand`. |
| B4 | Quantity precision | `DECIMAL(19,4)`, at most 4 decimals; whole numbers for units with `allows_decimal = false`; every line > 0. |
| B5 | Opening stock unit cost | **Required at posting, > 0** (`OPENING_STOCK_COST_REQUIRED`); optional while drafting. |
| B6 | Duplicate opening stock | Several batches per warehouse allowed, but a product + location (or product with no location) can hold only one posted, unreversed opening stock line per warehouse (`OPENING_STOCK_DUPLICATE`). |
| B7 | Cost of adjustment increases | **Current average cost**; the line's unit cost is used only when the product has no stock anywhere (`ADJUSTMENT_COST_REQUIRED` if missing then). |
| B8 | Adjustment approval | `draft → submitted → posted` (approval posts in the same transaction), `submitted → rejected → submitted`, `cancelled` from draft/submitted/rejected. **Approver ≠ creator** (`SELF_APPROVAL`, 403). |
| B9 | Branch isolation | Users with a `branch_id` see and act only on warehouses of that branch (others: 404). Transfers: source side prepares, approves and dispatches; destination side receives; both view; close-short from either side with `stock_transfers.approve`. Users without a branch see all. |
| B10 | Transfer workflow | `draft → submitted → approved → dispatched → partially_received → received`; `rejected → submitted`; `cancelled` before dispatch; approval always; full dispatch only; same warehouse allowed between different locations (`TRANSFER_SAME_LOCATION`). |
| B11 | Partial receipt and shortage | Several receipts, received ≤ outstanding (`TRANSFER_OVER_RECEIPT`). Close short (`stock_transfers.approve` + reason) posts the outstanding quantity as `transfer_loss`, leaving the cost pool at the dispatch cost. |
| B12 | Reversals | Whole document, once (`ALREADY_REVERSED`), only opening stock and adjustments. Inbound reversal leaves at the current average; outbound reversal re-enters at the original value. Refused if the stock is no longer there (`REVERSAL_INSUFFICIENT_STOCK`). Reversal date = today. |
| B13 | Transaction date | ≤ today in the organisation's time zone (`TRANSACTION_DATE_IN_FUTURE`); back-dating allowed; costing follows posting order. |
| B14 | Adjustment reasons | `count_variance`, `damaged`, `expired`, `lost_or_stolen`, `found`, `data_correction`, `other` (notes required). |
| B15 | Cost visibility | `inventory.view_costs`: without it every cost and value is `null` in every response. |
| B16 | Inactive master data | Increases need an active product, warehouse and location (`MASTER_DATA_INACTIVE`); decreases allowed for inactive products. A warehouse or location holding stock (or a warehouse with an approved/in-transit transfer) cannot be deactivated (`WAREHOUSE_HAS_STOCK`, `LOCATION_HAS_STOCK`). |

## 4. Data model

Migrations `2026_12_20_000100_create_inventory_tables` and `2026_12_20_000200_add_posting_to_opening_stock_batches`. All tables: `BIGINT id`, `ulid` where API-visible, `organization_id` FK `RESTRICT`, explicit key names, UTC timestamps, statuses as `VARCHAR` + PHP enum, quantities and money `DECIMAL(19,4)`.

| Table | Purpose / notable columns |
| --- | --- |
| `stock_postings` (append-only) | One row per posting event. `posting_type`, `source_type/source_id/source_ulid` (morph alias), `reference_number`, `transaction_date`, `warehouse_id`, `branch_id`, `posted_by`, `posted_at TIMESTAMP(6)`, `reverses_posting_id`. **`uq_stock_postings_source (organization_id, source_type, source_id, posting_type)`** makes a double post impossible; **`uq_stock_postings_reverses`** makes a second reversal impossible. |
| `stock_movements` (append-only) | The ledger. `movement_type`, product, warehouse, location (null = whole warehouse), `quantity_in`/`quantity_out` (CHECK: exactly one > 0), `unit_cost`, `total_value` (CHECK ≥ 0), `currency_code`, `balance_quantity_after` (null for `transfer_loss`), `pool_quantity_after`, `pool_value_after`, `reverses_movement_id`, `source_line_ulid`, denormalised `reference_number`, `transaction_date`, `posted_by/at`. |
| `stock_balances` | Quantity on hand per (warehouse, location_key, product); `location_key` stored generated `IFNULL(location, 0)`; CHECK `quantity_on_hand >= 0`; `last_movement_id`. |
| `product_cost_pools` | One per product: `quantity` (on hand everywhere **plus in transit**), `total_value`; CHECK both ≥ 0. Average = value / quantity, computed, never stored. |
| `stock_adjustments` / `_lines` | Document with `number`, `warehouse_id`, `transaction_date`, `reason`, status and actor/time columns per transition, `stock_posting_id`, `reversal_posting_id`. Lines: product, location, `direction`, `quantity`, optional `unit_cost`. |
| `stock_transfers` / `_lines` | Document with source/destination warehouse, status, actor/time columns, `dispatch_posting_id`, `loss_posting_id`. Lines: product, source/destination location, `quantity`, `dispatched_quantity`, `received_quantity`, `lost_quantity`, `dispatch_unit_cost`. |
| `stock_transfer_receipts` / `_lines` | One per receipt confirmation: `sequence`, `reference_number` (`TRF-…-R1`), `received_by/at`, `stock_posting_id`. |

Immutability of the ledger: model guards (`AppendOnly`) throw on update/delete; MySQL `BEFORE UPDATE/DELETE` triggers on both ledger tables (`AUDIT_DB_TRIGGERS`, fallback SQL in `database/sql/audit_immutability.sql`).

## 5. Posting engine

```
DB::transaction(attempts: 3) {
  1. lock the source document FOR UPDATE; assert its state
  2. allocate the document number if the posting needs one (locks the sequence row)
  3. lock products FOR UPDATE in ascending id order       <- serialises postings per product
  4. create-if-missing, then lock product_cost_pools (same order)
  5. create-if-missing, then lock stock_balances ordered by (warehouse, location_key, product)
  6. validate: quantity > 0, unit decimals, active master data, sufficient stock, costs
  7. insert stock_postings (unique source key)
  8. per line: value, insert stock_movements, update balance and pool
  9. update the document; audit record in the same transaction
}
```

- **Lock order**: document → document sequence → products (id asc) → cost pools → balances. Deadlocks that still occur are retried.
- **Outbound value** = `qty × pool_value / pool_qty`, HALF_UP to 4 decimals; taking the whole pool takes the whole value (no residue).
- **Inbound value** = `qty × unit_cost` (opening stock, adjustment increase without stock, outbound reversal re-entering at the original value) or `qty × current average`.
- **Transfers**: `transfer_out` / `transfer_in` move balances only (pool untouched; dispatch cost recorded on the line). `transfer_loss` leaves the pool, not a balance.
- **Invariants** (tests and `php artisan erp:inventory-reconcile [--organization=]`, exit 1 and an error log on any difference): balance = Σ in − Σ out of its movements (excluding `transfer_loss`); pool quantity/value = Σ of movements that affect the pool; pool quantity = Σ balances + in-transit quantity.

## 6. API

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/inventory/summary` | `inventory.view` |
| GET | `/stock-balances` (search; filters `product_id`, `part_number`, `barcode`, `warehouse_id`, `location_id`, `branch_id`, `category_id`, `include_empty`) | `inventory.view` |
| GET | `/stock-movements`, `/stock-movements/{id}` (filters `product_id`, `part_number`, `barcode`, `warehouse_id`, `location_id`, `branch_id`, `movement_type`, `reference`, `date_from`, `date_to`) | `inventory.view_ledger` |
| GET | `/stock-postings`, `/stock-postings/{id}` (filters `posting_type`, `warehouse_id`, `reference`, `source_type`, `source_id`, dates) | `inventory.view_ledger` |
| GET | `/opening-stock-batches/{id}/posting-review` | `opening_stock.post` |
| POST | `/opening-stock-batches/{id}/post` (idempotent) | `opening_stock.post` |
| POST | `/opening-stock-batches/{id}/reverse` (reason, idempotent) | `inventory.reverse` |
| GET/POST/PUT/DELETE | `/stock-adjustments`, `/{id}`, `/{id}/lines[/{line}]`, `/{id}/history` | `stock_adjustments.view` / `.create` |
| POST | `/stock-adjustments/{id}/submit`, `/cancel` | `stock_adjustments.create` |
| POST | `/stock-adjustments/{id}/approve` (posts, idempotent), `/reject` (reason) | `stock_adjustments.approve` |
| POST | `/stock-adjustments/{id}/reverse` (reason, idempotent) | `inventory.reverse` |
| GET/POST/PUT/DELETE | `/stock-transfers`, `/{id}`, `/{id}/lines[/{line}]`, `/{id}/history` | `stock_transfers.view` / `.create` |
| POST | `/stock-transfers/{id}/submit`, `/cancel` | `stock_transfers.create` |
| POST | `/stock-transfers/{id}/approve`, `/reject`, `/close-short` (idempotent) | `stock_transfers.approve` |
| POST | `/stock-transfers/{id}/dispatch` (idempotent) | `stock_transfers.dispatch` |
| POST | `/stock-transfers/{id}/receipts` (idempotent; returns the transfer) | `stock_transfers.receive` |
| GET | `/inventory-reports/current-stock`, `/warehouse-stock`, `/location-stock`, `/movements`, `/adjustments`, `/opening-stock`, `/transfers` | `inventory.view_reports` |
| GET | `/inventory-reports/valuation` (`filter[as_of]` = value as posted by the end of that day; organisation-wide users only) | `inventory.view_reports` + `inventory.view_costs` |

Reports return `meta.totals` over every matching row (not only the page). Error codes are listed in [API_STANDARDS.md](API_STANDARDS.md).

## 7. Permissions

`inventory.view`, `inventory.view_ledger`, `inventory.view_costs`, `inventory.view_reports`, `inventory.reverse`, `opening_stock.post`, `stock_adjustments.view|create|approve`, `stock_transfers.view|create|approve|dispatch|receive`.

Seeded defaults for newly created roles: Admin all (via super admin / all permissions); Manager all `*.view*`, `inventory.view_costs`, `inventory.view_reports`; Cashier and Sales Representative `inventory.view` (quantities only). Existing roles are not changed automatically; run `php artisan erp:sync-permissions` after deploying, then grant permissions in Roles & permissions.

## 8. Frontend

| Route | Contents |
| --- | --- |
| `/inventory` | Overview: products in stock, value (cost permission), work waiting (adjustments to approve, transfers to approve/dispatch/receive), per-warehouse table, recent postings. |
| `/inventory/balances` | Stock on hand with search, warehouse, location, part number, barcode, zero-balance filters; server pagination and sorting. |
| `/inventory/ledger` | Stock ledger with every filter (product, part number, barcode, warehouse, location, movement type, reference, date range). |
| `/inventory/postings/[id]` | Transaction detail: header, source document link, movements, reversal links. |
| `/opening-stock/[id]` | Existing screen gains the posting review (totals and blocking issues), **Post to stock** and **Reverse**, posting details. |
| `/stock-adjustments`, `/stock-adjustments/[id]` | List with filters; create; lines; submit, approve & post, reject, cancel, reverse; history. |
| `/stock-transfers`, `/stock-transfers/[id]` | List with filters; create; lines; submit, approve, reject, cancel, dispatch, receive (partial, per line), close short; receipts; history. |
| `/inventory/reports` | The eight reports with filters and totals. |

The allow-negative-stock checkbox in Company settings is disabled with an explanation. All quantities and amounts stay decimal strings in the browser (no floating point).

## 9. Tests

Backend (`tests/Feature/Inventory`, `tests/Unit/InventoryCostingTest.php`): opening stock posting/review/duplicates/idempotent replay/reversal/permissions/isolation; adjustments (average cost, cost required, rollback of a multi-line posting, validation, workflow, reversals, inactive products, branch and organisation isolation, cost hiding, audit); transfers (dispatch, partial and multiple receipts, over-receipt, insufficient stock rollback, close short, same-warehouse moves, branch roles); ledger (immutability through models and raw SQL, filters, scoping, decimals, master-data guards, negative stock setting, reconciliation command, dashboard); reports (all eight, totals, cost hiding, branch scope, past-date valuation); **real concurrency** with OS processes against MySQL (`InventoryConcurrencyTest`, group `concurrency`: concurrent decreases from limited stock, one document approved by many processes, mixed postings over shared cost pools). Frontend: `tests/unit/inventory.test.ts`.

## 10. Deployment notes

1. `php artisan migrate` (adds tables, triggers, CHECK constraints).
2. `php artisan db:seed --class=FoundationSeeder` to create the OPS/ADJ/TRF/REV document sequences for the seeded organisation (it creates only missing sequences). Without them, posting fails with `SEQUENCE_NOT_CONFIGURED`.
3. `php artisan erp:sync-permissions`, then grant inventory permissions to existing roles.
4. Make sure the scheduler runs (`erp:inventory-reconcile` daily at 02:30).
