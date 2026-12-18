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
