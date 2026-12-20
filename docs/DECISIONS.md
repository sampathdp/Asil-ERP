# Architecture decision records

Each record states the context, the decision and its consequences. Add new records at the end; supersede rather than edit accepted ones.

## ADR-001: Modular monolith

**Context.** A small team builds an ERP whose processes (sale, stock movement, ledger posting) must commit atomically.
**Decision.** One Laravel application, one MySQL database, modules under `app/Modules` with a one-way dependency graph, contracts in `Shared`, and permission registration per module.
**Consequences.** Simple transactions and deployment. Discipline is needed to keep boundaries; violations are caught in review and by the rule that only `DashboardController` composes several modules.

## ADR-002: No Docker

**Context.** The owner asked not to use Docker.
**Decision.** Development uses locally installed PHP, Composer, Node/pnpm and MySQL. Production uses nginx, php-fpm, supervisor and cron, with configuration in `deploy/` and scripts in `scripts/`.
**Consequences.** Versions must be kept aligned by documentation (README prerequisites) instead of images. Deploys use release directories and an atomic symlink switch.

## ADR-003: Sanctum SPA cookie authentication

**Context.** The first client is a first-party browser app. Tokens in browser storage are exposed to XSS.
**Decision.** Session cookie (`HttpOnly`, encrypted, `SameSite=Lax`, `Secure` in production) with CSRF tokens, via Sanctum's stateful API. The web app and API share a registrable domain. Personal access tokens are reserved for future machine/mobile clients and expire after 30 days.
**Consequences.** No token handling in the frontend. CORS and stateful domains must be configured exactly per environment. Sessions live in the database so they can be listed and revoked.

## ADR-004: BIGINT primary keys with ULID public ids

**Decision.** Internal `BIGINT` auto-increment keys for joins and index locality; a unique `ulid` column is the only identifier exposed (route key, JSON `id`).
**Consequences.** Record counts and creation order are not leaked; ULIDs are sortable and URL-safe. Every API-visible table needs the extra column and index.

## ADR-005: spatie/laravel-permission for RBAC

**Context.** The specification lists `role_permissions`, `user_roles` and `permission_overrides` tables.
**Decision.** Use spatie/laravel-permission: `role_has_permissions` = role permissions, `model_has_roles` = user roles, `model_has_permissions` = direct per-user overrides (supported by the model, not exposed in the UI yet). Roles gain `ulid`, `display_name`, `description`, `is_system`. Permissions are defined in code and synchronised (`erp:sync-permissions`). The guard is pinned to `web` (`Role::GUARD`) because `auth:sanctum` switches the default guard at runtime.
**Consequences.** A mature, cached permission check. Custom rules (escalation guard, last Super Admin) are implemented in our own services.

## ADR-006: Super Admin through `Gate::before`, limited to registered permissions

**Decision.** Super Admin passes any check whose ability is a registered permission name. Policy abilities (`view`, `update` with a model) still run, so organisation scoping applies to everyone.
**Consequences.** A Super Admin cannot accidentally act on another organisation's data.

## ADR-007: Explicit audit calls inside transactions

**Context.** Model observers miss query-builder updates and cannot express business meaning ("user.deactivated" vs "user.updated").
**Decision.** Actions call `AuditLogger` explicitly inside their transaction. Audit tables are append-only, enforced by model guards and MySQL triggers.
**Consequences.** Each new action must remember to audit (checked in review and tests). The change and its audit record are atomic.

## ADR-008: Audit triggers and the `SUPER` privilege

**Context.** With binary logging on, MySQL requires `SUPER` or `log_bin_trust_function_creators=1` to create triggers.
**Decision.** Triggers are created by the migration when `AUDIT_DB_TRIGGERS=true` (default). For production, the migration window enables `log_bin_trust_function_creators`, or the DBA installs `database/sql/audit_immutability.sql` with `AUDIT_DB_TRIGGERS=false`. The local development user in this workspace was granted `SUPER` (local only).
**Consequences.** No silent weakening: disabling triggers is an explicit configuration with a documented replacement.

## ADR-009: Money with brick/money and DECIMAL(19,4)

**Decision.** Money is `Brick\Money\Money` in PHP (`MoneyCast`, context of 4 decimals, rounding `HALF_UP`), `DECIMAL(19,4)` with a currency column in MySQL, and decimal strings in JSON. LKR is the functional currency; base currency is fixed per organisation.
**Consequences.** No floating-point errors. Display rounding (2 decimals) happens only at presentation.

## ADR-010: UTC storage, organisation time zone for business dates

**Decision.** Timestamps are stored in UTC (connection time zone `+00:00`). Business-period logic (document number periods, "today", reports) uses the organisation time zone (`Asia/Colombo`).
**Consequences.** Correct ordering and comparisons; period boundaries match local business days.

## ADR-011: Gap-free document numbering by row locking

**Decision.** Lock the sequence row and the period counter row inside the business transaction; increment; format. Never `MAX(id)+1`, never a separate auto-increment.
**Consequences.** No duplicates and no gaps (a rollback returns the number). Allocation serialises per document type, which is acceptable for the expected volume (tested with concurrent processes).

## ADR-012: Idempotency keys stored per user, abandoned keys reclaimable

**Decision.** `Idempotency-Key` header on create endpoints; key unique per user; the response is stored for 24 hours; a different payload with the same key is rejected; a key stuck in `processing` for 10 minutes can be reclaimed atomically by one retry; failures (5xx/exceptions) release the key.
**Consequences.** Safe retries. Trade-off: a request that really runs longer than 10 minutes could be executed twice; endpoints are designed to finish far faster, and financial endpoints add their own uniqueness constraints.

## ADR-013: File metadata in `file_records`, access log in `activity_events`

**Context.** The specification mentions file access metadata.
**Decision.** File metadata (category, sensitivity, checksum, uploader) lives in `file_records`; each download is an `activity_events` row instead of a separate access table.
**Consequences.** One place to query sensitive-data access. Business modules link to `file_records` by foreign key.

## ADR-014: `OrganizationMember` contract and permission registry

**Decision.** Modules other than Identity depend on `Shared\Contracts\OrganizationMember`, not on the `User` model. Each module registers `PermissionDefinition`s in `PermissionRegistry`.
**Consequences.** No dependency cycles; AccessControl manages permissions without knowing the modules.

## ADR-015: Database cache and queue locally

**Context.** Redis is not installed on the development machine.
**Decision.** `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`. Redis is a configuration change later.
**Consequences.** Fewer moving parts; acceptable throughput for the foundation. Session revocation depends on the database session driver.

## ADR-016: No "remember me"

**Decision.** Sessions expire after 120 minutes of inactivity; no long-lived remember cookie.
**Consequences.** Shared counter PCs are safer; users sign in daily.

## ADR-017: Client-side data fetching in the web app

**Context.** Authentication is a cookie set on the API host; the Next.js server cannot forward it safely without becoming a proxy.
**Decision.** Pages render a shell on the server; data is fetched in the browser with TanStack Query directly from the API. `proxy.ts` only redirects visitors without a session cookie to the sign-in page.
**Consequences.** No server-side secrets in Next.js and no double authentication logic. Trade-off: authenticated screens show loading states instead of server-rendered data, which is fine for an internal tool.

## ADR-018: OpenAPI generated from code (Scramble) and TypeScript types generated from OpenAPI

**Decision.** `dedoc/scramble` exports `docs/api/openapi.json`; `openapi-typescript` generates `frontend/src/lib/api/schema.ts`.
**Consequences.** One source of truth; the contract changes in the same pull request as the code.

## ADR-019: Packages kept to a minimum

**Decision.** Backend additions: `laravel/sanctum`, `spatie/laravel-permission`, `brick/money`, `dedoc/scramble`, `larastan/larastan` (dev). Frontend additions: TanStack Query, react-hook-form, Zod, sonner, lucide-react, clsx, tailwind-merge; dev: Vitest, Testing Library, Playwright, openapi-typescript. `laravel/boost` (suggested by the Laravel installer's AGENTS.md/CLAUDE.md) was not installed because it is a development-assistant tool, not needed by the application. The Laravel scaffold's Vite/Tailwind setup was removed from `backend/` because the API serves no HTML.
**Consequences.** Smaller attack surface and upgrade burden. The backend `AGENTS.md`/`CLAUDE.md` files generated by the installer still mention Boost tools that are not present.

## ADR-020: Trusted proxies from configuration

**Decision.** `TRUSTED_PROXIES` is read in `config/erp.php` and applied in `AppServiceProvider`, not with `env()` in `bootstrap/app.php`, so it keeps working when the configuration is cached.

## ADR-021: Stage 1 business modules (master data)

**Decision.** Five modules (SalesRepresentatives, Customers, Products, Pricing, Warehouses) built on the foundation conventions. Business-rule questions that the specification does not answer are recorded as decisions D1–D13 in [STAGE1_MASTER_DATA.md](STAGE1_MASTER_DATA.md) with the conservative default that was implemented, awaiting business approval.
**Consequences.** Defaults can be changed without schema changes in most cases; each is listed with its impact.

## ADR-022: Foreign-organisation records return 404 in business modules

**Decision.** Policies in Stage 1 modules use `ScopesToOrganization::scoped()`, which returns `Response::denyAsNotFound()` for a record of another organisation. `ApiExceptionRenderer` renders every HTTP 404 as `NOT_FOUND`.
**Consequences.** Record ids cannot be probed across organisations. Foundation endpoints keep their existing behaviour.

## ADR-023: Authorisation inside FormRequest for update endpoints

**Context.** Laravel validates a FormRequest before the controller body runs, so a user without permission could learn validation details (for example "NIC already registered") about a record they may not change.
**Decision.** Stage 1 FormRequests call `Gate::authorize()` in `authorize()`; controllers still authorise endpoints without a FormRequest.
**Consequences.** Unauthorised requests get 403/404 before any validation message.

## ADR-024: Shared approval workflow status

**Decision.** `Shared\Domain\Approval\ApprovalStatus` (`pending_approval` → `active` | `rejected`; `rejected` → `pending_approval`; `active` ↔ `inactive`) is used by representatives and customers. Reject and deactivate require a reason, stored on the record and in the audit metadata.
**Consequences.** One workflow, one set of UI components (`ApprovalActions`). Maker-checker (approver ≠ registrar) is not enforced yet (decision D4).

## ADR-025: Append-only, effective-dated price history

**Decision.** Prices are never updated: each change inserts a `product_prices` row with `effective_from` (organisation business date, today or later). The price in force is resolved by date. Back-dating is refused (`PRICE_BACKDATED`).
**Consequences.** Full history for audits and for future invoices to reference the price that applied. Correcting a wrong future price means inserting another row for the same date (latest row wins).

## ADR-026: Part-number uniqueness on a normalised value

**Decision.** `products.part_number_normalized` keeps only upper-case letters and digits; the unique key is on `(organization_id, part_number_normalized)`. The part number is displayed as entered.
**Consequences.** `ABC-123`, `abc 123` and `ABC.123` are the same part, which prevents near-duplicate catalogue entries and makes search tolerant of punctuation. Two genuinely different parts whose numbers differ only by punctuation cannot both exist (decision D1).

## ADR-027: Stage 2.1 inventory engine as a separate module with one ledger writer

**Decision.** A new Inventory module (depends on Products, Warehouses, Organization, System, Audit). `Inventory\Services\StockLedger::post()` is the only code that writes `stock_postings`, `stock_movements`, `stock_balances` and `product_cost_pools`; opening stock, adjustments, transfers, reversals and future purchasing/sales modules post through it. Business decisions B1–B16 (approved) are recorded in [STAGE2_INVENTORY.md](STAGE2_INVENTORY.md).
**Consequences.** One place enforces locking, validation, costing and the no-negative-stock rule. Future modules add movement types, not new writers.

## ADR-028: Append-only stock ledger with database-level duplicate protection

**Decision.** `stock_postings` and `stock_movements` are append-only (model guards plus MySQL triggers, same `AUDIT_DB_TRIGGERS` switch as the audit log). Corrections are reversals: a new posting with opposite movements that references the original (`reverses_posting_id` unique, so once only). `uq_stock_postings_source (organization_id, source_type, source_id, posting_type)` makes posting a document twice impossible even with different idempotency keys; CHECK constraints keep balances and cost pools non-negative and every movement one-directional.
**Consequences.** History cannot be rewritten; operational mistakes stay visible in the ledger. Tests that commit ledger rows cannot delete them and rebuild the test database instead.

## ADR-029: Moving weighted average cost per product per organisation

**Decision (B1).** One cost pool per product across all warehouses (`product_cost_pools`: quantity on hand plus in transit, total value). Outbound movements leave at `qty × value / qty` (HALF_UP, 4 decimals; the last unit takes the remaining value). Transfers move quantities between balances without touching the pool. Costing follows posting order; back-dated documents do not recalculate earlier costs (B13). Values are stored per movement and never recalculated.
**Consequences.** Simple, stable valuation; warehouse value = quantity × the organisation-wide average. Per-warehouse costing or landed cost would need a change of the pool model.

## ADR-030: Transactionally maintained balances with a fixed lock order

**Decision.** Balances and pools are updated in the same transaction as the movements. Lock order: document → document sequence → products (id ascending) → cost pools → balances (warehouse, location, product). Transactions retry on deadlock (`attempts: 3`). `erp:inventory-reconcile` (daily) compares balances and pools with the ledger and exits non-zero on any difference.
**Consequences.** Reads are cheap and exact; concurrency is proven by multi-process tests. Locking the product row serialises postings per product, which suits the expected volume.

## ADR-031: Negative stock refused; no reservations yet

**Decision (B2, B3).** Every posting that would take a balance below zero fails with `INSUFFICIENT_STOCK` and nothing is written. The `inventory.allow_negative_stock` setting cannot be switched on (validation error). Available quantity equals quantity on hand until sales orders exist.
**Consequences.** Stock must be received before it is issued; reservations will add a column and a rule later.

## ADR-032: Branch-scoped inventory access

**Decision (B9).** Inventory introduces branch scoping: a user with `branch_id` works only with warehouses of that branch; records outside the scope return 404 like foreign-organisation records (ADR-022). Transfers are visible to both sides; the source side prepares, approves and dispatches, the destination side receives. `OrganizationMember` gains `branchId()`.
**Consequences.** Stage 1 modules remain organisation-scoped; other modules can adopt the same scoping later.

## ADR-033: Maker-checker approval for stock adjustments, approval for every transfer

**Decision (B8, B10, B11).** Adjustments post only when approved, and never by their creator (`SELF_APPROVAL`, 403). Transfers are always approved before dispatch, dispatched in full, received in one or more receipts and may be closed short (shortage posted as `transfer_loss` at the dispatch cost) by someone with `stock_transfers.approve`.
**Consequences.** Two people are needed to change stock by adjustment; small teams need at least two users holding the adjustment permissions.

## ADR-034: Stock guards on master data

**Decision (B4, B16).** Through the guard contracts (see ARCHITECTURE): a product's unit and a unit's decimal rule cannot change once stock movements exist (`UNIT_LOCKED_BY_STOCK`); a warehouse's branch cannot change once it has stock movements (`WAREHOUSE_BRANCH_LOCKED_BY_STOCK`); a warehouse holding stock or with an approved/in-transit transfer, or a location holding stock, cannot be deactivated (`WAREHOUSE_HAS_STOCK`, `LOCATION_HAS_STOCK`). Increases need active master data; decreases are allowed for inactive products.
**Consequences.** Historical quantities keep their meaning; discontinued stock can still be cleared.

## ADR-035: `ListQuery::constrainedQuery()` for report totals

**Decision.** `ListQuery` exposes the query with search and filters applied (no sorting or paging), so reports compute `meta.totals` over every matching row with the same allow-listed filters as the page.
**Consequences.** Totals and rows can never disagree about which records match.

## ADR-036: Supplier lifecycle has six states and its own enum

**Decision.** Suppliers move draft, pending_approval, approved, rejected, active, inactive (`SupplierStatus`). Approval does not make a supplier usable: activation is a separate step, and only `active` suppliers may be used on new purchasing documents (`SupplierDirectory`). Reject and deactivate require a reason; every transition is recorded in the append-only `supplier_status_history` and the audit log. Suppliers are never deleted. The Stage 1 `ApprovalStatus` is unchanged.
**Consequences.** Purchasing cannot pick up a supplier that has only been approved on paper. Activation needs `suppliers.change_status`.

## ADR-037: Supplier codes from the document sequence, series created outside the transaction

**Decision.** Codes `SUP-00001` come from a new `supplier_reference` document type (no reset). The series row is created with `insertOrIgnore` before the creating transaction; the generator then locks it inside the transaction. A migration backfills the series for existing organisations.
**Consequences.** Found by the multi-process test: creating the row inside the transaction deadlocked on first concurrent use. Codes are gap-free and unique per organisation.

## ADR-038: Effective-dated, append-only commercial terms

**Decision.** Terms are never updated. A change inserts a new `supplier_terms` row with `effective_from` (not in the past); the row in force on a date is the latest one on or before it. Credit limits are `decimal(19,4)`, currency is an ISO 4217 code, and no exchange rates are stored. Changes to an approved supplier need a reason; terms are locked while the supplier is pending approval.
**Consequences.** A purchasing document can reference the exact terms it used. Future-dated terms can be scheduled; back-dating is refused.

## ADR-039: Supplier account is a payables foundation with no posting path yet

**Decision.** A `supplier_accounts` row is created at approval. `supplier_ledger_entries` is append-only (model guard, triggers, CHECK amount > 0) and written only by `SupplierLedger`, which refuses every entry type not listed in `erp.suppliers.ledger.enabled_entry_types` (empty by default). Balances are calculated from entries, never stored or typed in. While nothing can be posted the API and screens say "not available" instead of showing zero. Opening balances are not implemented until an accounting design exists.
**Consequences.** Stage 2.3/2.4 enable entry types by configuration plus a posting call; no schema change is needed. No manual balance can exist.

## ADR-040: Protected bank details and sensitive supplier documents

**Decision.** Bank account numbers and IBANs are encrypted at rest and shown masked unless the caller has `suppliers.view_bank_details`; audit records carry masked values only. Documents use the sensitive `supplier_document` file category, are attached by file id and downloaded through an authorised, logged endpoint (no public URLs). Removal is soft and needs a reason.
**Consequences.** A database dump does not expose account numbers; bank confirmation documents follow the bank permission.

## ADR-041: Granular supplier permissions, explicit role assignment

**Decision.** 21 `suppliers.*` permissions separate viewing, editing (draft vs approved), workflow, contacts, documents, terms, bank details, account, balances, transactions and reports. Admin is synced to all; other existing roles receive nothing automatically, and the seeder's Manager defaults apply only to newly created roles.
**Consequences.** Administrators must assign supplier permissions deliberately; sensitive data stays hidden by default.

## ADR-042: Receipts post stock only; invoices post the liability

**Decision.** A goods received note posts stock through `StockLedger::post()` at the order line's net unit cost (discount applied, tax excluded) and creates no supplier liability. The supplier invoice posts the `purchase_invoice` ledger entry. Invoice price differences are matching variances and are not revalued into stock.
**Consequences.** Stock value and the payable can differ until landed cost / price-variance accounting is designed (Stage 2.4+). No goods-received-not-invoiced accrual exists.

## ADR-043: Documents in the supplier's currency; receipts blocked on foreign currency

**Decision.** Documents use the supplier terms currency. Posting a receipt whose order currency differs from the organisation base currency fails with `FX_NOT_SUPPORTED`, because stock cost is base-currency and no rate is stored.
**Consequences.** Foreign-currency suppliers can be ordered from and invoiced, but not received, until exchange rates are introduced.

## ADR-044: Maker-checker without override, one generic status history

**Decision.** The user who created or submitted a purchasing document cannot approve it; there is no override permission. All state changes go to one `purchasing_status_history` table (document type + id) and the audit log. Order revisions are immutable JSON documents approved by a different user.
**Consequences.** Small organisations need two people with approval rights. One history table keeps the schema small; per-document history is a filter.

## ADR-045: Three-way matching with basis-point tolerances

**Decision.** Invoices are matched to order and posted receipts on submit. Tolerances are organisation settings in basis points (default 0). Variances are stored as findings; approval with variances needs an `exception_reason`. Matching never changes stock or the order.
**Consequences.** Default behaviour is strict. Changing a tolerance affects only invoices matched afterwards (use `rematch`).

## ADR-046: Payment allocations are never deleted; cheques post at clearance

**Decision.** Allocations are `planned`, `applied` or `released` and are kept for audit. `InvoiceSettlement` is the only code that changes `invoice.amount_settled`, guarded by CHECK constraints. Cheques reserve allocations but post to the ledger only on clearance; a later bounce reverses the entry. Advance payments keep the unallocated remainder on the payment.
**Consequences.** The ledger shows money that has actually left (or cleared); the payment shows what is still unallocated. A bounced cheque restores the invoice balance.

## ADR-047: Duplicate protection through generated unique keys

**Decision.** A virtual column makes (supplier, normalised invoice number) and (supplier, normalised credit note number) unique among active documents only (not cancelled, rejected or reversed), so a corrected resubmission is possible but a concurrent duplicate is not.
**Consequences.** The application also checks first and returns a friendly `DUPLICATE_SUPPLIER_INVOICE` (409); the database is the final arbiter.

## ADR-048: Landed cost enters the pool through value-only ledger movements

**Decision.** `MovementType` gains `landed_cost_in` and `landed_cost_out` (posting type `landed_cost_adjustment`). They carry zero quantity, change only `product_cost_pools.total_value` and leave warehouse balances alone. `StockLedger::post()` remains the only writer; it rejects a value-only line that has a quantity or a non-positive value, refuses `landed_cost_in` when the pool holds no stock (`NO_STOCK_TO_ABSORB`) and `landed_cost_out` above the pool value (`POOL_VALUE_TOO_LOW`). A migration relaxes the direction CHECK constraint for these two types only, and `InventoryReconciler` counts them in pool value but not in balances.
**Consequences.** Moving-average cost rises or falls without a fake quantity movement, history stays append-only, and a reversal is a second movement, never an edit.

## ADR-049: Foreign-currency receipts are valued through a Shared contract

**Decision.** Purchasing depends on `Shared\Contracts\ReceiptExchangeRates`; the default `NoReceiptExchangeRates` returns nothing, and Imports binds `ShipmentExchangeRates`, which finds the approved rate snapshot of the shipment a goods received note is linked to. `ManageGoodsReceipts::post` multiplies the line cost by that rate (4 decimals, half-up) for the stock movement and keeps the stored line cost in the order currency. Without a linked shipment rate the receipt is still refused with `FX_NOT_SUPPORTED`.
**Consequences.** Stage 2.3 behaviour is unchanged unless a shipment holds a rate. Purchasing never imports the Imports module. Rates are approved, dated and immutable once used; an exchange-rate table is the only place rates live, and each link stores a snapshot.

## ADR-050: Cost classification is a reviewable default, not an accounting ruling

**Decision.** Each charge category carries an editable default treatment (capitalized, non-recoverable tax, recoverable tax, financial, expense) and allocation method. Only capitalized and non-recoverable-tax charges change inventory cost. A charge's treatment must be confirmed by a user with `import_costs.review` before a calculation can be submitted. No tax rates are hard-coded; customs amounts come from the entered assessment, and an estimate is labelled as an estimate.
**Consequences.** The seeded defaults are a starting point the business and its accountant can change. FX differences, recoverable tax and expenses are recorded and reported, never posted anywhere.

## ADR-051: Landed cost is absorbed only into stock still on hand

**Decision.** A calculation posts only after goods are received. Per line, the part of the allocated cost that reaches the pool is `allocated x min(received, shipped) x min(poolQty, receivedForProduct) / (shipped x receivedForProduct)`, rounded half-up; the remainder is stored as "unabsorbed" on the calculation, flagged for accounting, with no accounting entry. Reversal removes the same share, capped at the pool value.
**Consequences.** Cost of goods already sold is not rewritten. Receipts that arrive after posting need a reversal and a new calculation. One calculation can be open per shipment, and a charge belongs to at most one active calculation.

## ADR-052: Reservations are ledger rows with locking reads

**Decision.** A sales reservation is a row in `stock_reservations` (active, consumed, released). Availability is on hand in saleable locations minus active reservations. Reserving takes `lockForUpdate` on the balance and reservation aggregates inside a transaction.
**Consequences.** Concurrent orders cannot over-reserve, even under MySQL REPEATABLE READ. A reservation is not a stock movement and never changes a balance.

## ADR-053: Returned goods re-enter at the original dispatch cost

**Decision.** A restocked unit is posted as a `customer_return` movement with `totalValue` equal to the original dispatch cost times quantity. Quarantine and damaged units carry the same value.
**Consequences.** Returning goods does not distort the moving average with today's cost. If the cost is unknown the post is refused. The business may later choose current average cost instead.

## ADR-054: Scrap raises a draft stock adjustment

**Decision.** Scrapped goods are not written off by the return. Posting creates a draft stock adjustment (reason Damaged) that needs its own approval.
**Consequences.** Write-off authority stays with the Inventory approval flow. The returned units wait in a non-saleable location until then.

## ADR-055: Sales and returns stop at the financial boundary

**Decision.** Issued invoices and credit notes carry `financial_posting_status = pending_ar_integration`. Sales depends on `Shared\Contracts\CustomerReceivables`, bound to `NoCustomerReceivables` until Stage 2.8.
**Consequences.** No receivable, refund, settlement or ledger entry is created. Credit control checks only the credit limit; outstanding and overdue balances need Stage 2.8.

## ADR-056: Non-saleable locations

**Decision.** `warehouse_locations.is_saleable` marks quarantine, damaged and scrap areas. Availability, automatic dispatch picking and explicit dispatches ignore or refuse them. The flag cannot change while the location holds stock.
**Consequences.** Stock held for inspection is on hand but never sold. Moving it back to saleable stock uses a normal transfer.

## ADR-057: Return quantities are held from creation

**Decision.** A return holds quantity on the invoice, dispatch and order lines from the moment it is created, adjusted at receipt and inspection. Locks are taken in a fixed order.
**Consequences.** Two returns cannot claim the same units, and a document with returns cannot be cancelled or reversed. Releasing happens on cancel, reject, shortfall and rejection.

## ADR-058: Credit is limited to accepted, posted quantity

**Decision.** A credit note is created only from a completed return and only for received minus rejected minus already credited quantity, at the invoice price. Cancelling releases the credited quantity.
**Consequences.** A unit can be credited once. Tax is not recalculated.

## ADR-059: Append-only receivable subledger

**Decision.** Customer balances come from `customer_receivable_entries`, which is never updated or deleted. Corrections are opposite reversal rows. A unique source key makes posting idempotent.
**Consequences.** History is complete and balances can be rebuilt and reconciled. Corrections need a reason and a permission.

## ADR-060: A cheque reduces the receivable only when it clears

**Decision.** Receiving, accepting or depositing a cheque does not touch the ledger. Clearance posts the payment. Dishonour never reduces the balance. Bank transfers likewise count only after verification.
**Consequences.** Balances are never overstated by money that may bounce. Customers see pending items separately.

## ADR-061: Allocation reserves before it settles

**Decision.** Allocations are `planned`, `applied` or `released`. Invoice rows are locked in ascending id order after the payment, cheque and account.
**Consequences.** Concurrent payments cannot over-settle an invoice. Reversal releases the allocation and restores the invoice balance.

## ADR-062: General ledger through a contract only

**Decision.** `ReceivablesJournal` is the only outbound accounting seam, bound to a null implementation. Ledger rows record `gl_status = pending`. No account codes or mappings are defined.
**Consequences.** Accounting integration can be added without touching AR. Until then nothing claims to be in the general ledger.

## ADR-063: Credit control uses the receivable ledger

**Decision.** `CustomerReceivables` is bound to the real outstanding balance (never below zero). Sales credit checks include it.
**Consequences.** Orders are refused when balance plus order exceeds the limit unless the override permission and reason are used.
