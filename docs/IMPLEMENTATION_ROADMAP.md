# Implementation roadmap

## Phase 0: Foundation (this delivery)

Done and verified:

- Repository structure, Laravel 13 API, Next.js 16 web app, MySQL 8.4 configuration, no Docker.
- Modular monolith with seven modules and enforced dependency direction.
- Authentication: Sanctum SPA sessions, Argon2id, lockout, rate limits, password reset, forced password change, session listing/revocation, authentication event log.
- RBAC: permission registry, six system roles, custom roles, privilege-escalation guard, last-Super-Admin protection.
- Organisation, branches (single head office rule), typed business settings.
- API standards: `/api/v1`, response envelope, error codes, list query language, correlation ids, OpenAPI export, generated TypeScript types.
- Append-only audit log and activity events with database triggers.
- Private file storage with content-type detection, sensitive categories and audited downloads.
- Concurrency-safe, gap-free document numbering.
- Idempotency for create endpoints.
- Logging (JSON in production), health checks, queue and scheduler configuration.
- Web app: design system, sign-in flows, dashboard, users, roles and permissions, branches, company settings (profile, business rules, document numbering), audit log, profile and sessions.
- Tests: 77 backend feature/unit tests, 20 frontend unit/component tests, 3 end-to-end tests.
- Deployment configuration and scripts for nginx, php-fpm, supervisor, cron, MySQL, backups.

## Stage 1: Master data management (delivered)

- Sales representatives, customers (approval workflow, credit terms, representative reassignment with reason), product catalogue (categories, units, normalised part numbers, barcodes), effective-dated pricing (three price types, history), warehouses with location trees and opening stock preparation.
- Design, tables, rules and open business decisions: [STAGE1_MASTER_DATA.md](STAGE1_MASTER_DATA.md).
- Not included (later phases): sales, invoicing, credit enforcement at sale time (the `CustomerCreditPolicy` service is ready), accounting, payroll, partner management, QR/label printing, vehicle fitment and cross-references.

## Stage 2.1: Inventory engine (delivered)

- Append-only stock ledger, transactionally maintained balances, moving weighted average costing per product, opening stock posting and reversal, stock adjustments with maker-checker approval, warehouse transfers (dispatch, partial receipts, close short), branch-scoped access, cost visibility permission, reconciliation command, eight inventory reports, real multi-process concurrency tests.
- Design and approved decisions B1–B16: [STAGE2_INVENTORY.md](STAGE2_INVENTORY.md); ADR-027 to ADR-035.
- Not included: reservations, stock counts (count sheets with variance posting), purchasing/supplier receipts, landed cost, sales dispatch and returns (movement types are reserved for them), per-warehouse costing.

## Stage 2.2: Supplier management (delivered)

- Supplier registration with a six-state lifecycle and approval history, contacts, private documents, effective-dated commercial terms, protected bank details, supplier account and payables sub-ledger foundation (no posting path yet), search, filters, reports and screens.
- Design, permissions and open decisions: [STAGE2_SUPPLIERS.md](STAGE2_SUPPLIERS.md); ADR-036 to ADR-041.
- Not included: purchase orders, goods received notes, supplier invoices and payments, imports, landed cost, supplier returns, opening balances, a general ledger. Stage 2.3 can start: it uses `SupplierDirectory` and the stored terms id.

## Before go-live (hardening tasks, any phase)

1. CI pipeline (GitHub Actions or similar) running `scripts/dev-check.sh`, `composer audit`, `pnpm audit --prod`, with a MySQL 8.4 service.
2. Malware scanning of uploads (ClamAV daemon + queued scan; files stay unavailable until clean).
3. Transactional email templates (password reset, account created) with the company's branding; SMTP provider with SPF/DKIM.
4. Error tracking (Sentry or similar) and log shipping; dashboards and alerts listed in DEPLOYMENT.md.
5. Data retention rules for authentication events, activity events and files, implemented as scheduled pruning.
6. Optional two-factor authentication (TOTP) for Super Admin and Admin roles.
7. Load test of the main lists and login with realistic data volumes.

## Phase 1: Product catalogue and inventory

- Product master (base delivered in Stage 1): add OEM/aftermarket cross-references, brands, vehicle fitment (make/model/year/engine), categories, units, barcodes.
- Search tuned for part numbers (normalised codes, FULLTEXT or a search engine).
- Stock per branch/warehouse, stock movements ledger, adjustments with approval, transfers: delivered in Stage 2.1 (costing method: ADR-029).
- Remaining: stock counts (count sheets, variance review, posting as adjustments), reservations with sales orders, bin-level replenishment reports.

## Phase 2: Customers, partners and pricing

- Customers (shops, garages, walk-in), credit limits and terms (`finance.default_credit_days`), NIC/BR documents through the Files module (sensitive categories already exist).
- Business partners and sales representatives linked to users (roles already exist), territories, commissions.
- Price lists, customer-specific prices, discounts with limits per role.

## Phase 3: Sales

- Quotations (`sales.quotation_validity_days`), sales orders, invoices, returns, refunds, using the existing `DocumentType` sequences.
- State machines on each document (`TransitionsState`), approvals for discounts above limits.
- Point-of-sale screen for cashiers (fast part lookup, receipt printing).
- Money in LKR with `brick/money`; tax rules (VAT/SSCL) configurable and versioned.

## Phase 4: Payments and finance

- Payment receipts (cash, cheque, bank transfer, card), payment slip uploads (sensitive category), allocation to invoices, customer statements, ageing.
- Cash drawer sessions per cashier.
- Chart of accounts and double-entry journal generated from business events; period close; export for the external accountant.
- Idempotency mode `required` on payment endpoints.

## Phase 5: Purchasing and imports

- Suppliers (delivered in Stage 2.2), purchase orders, goods received notes, supplier invoices.
- Import records (`import_record` sequence): shipments, landed cost allocation (freight, duty, clearing) into stock cost, foreign currency with exchange rates.

## Phase 6: Reporting and operations

- Sales, margin, stock valuation, slow-moving stock, receivables reports; scheduled exports.
- Notifications using `notification_preferences` (low stock, overdue invoices, approvals).
- Partner portal for Business Partner users (their orders, statements).

## Phase 7: Scale and integrations

- Redis for cache/queue, read replica for reports.
- API tokens for mobile app / integrations (Sanctum tokens are already supported and revocable).
- Accounting software or e-invoicing integrations as required by regulation.

Each phase follows the same definition of done: migrations with explicit keys, actions with transactions and audit, policies with organisation scope, FormRequests, resources, OpenAPI regenerated, feature tests for permissions and business rules, UI screens with permission-aware actions, docs updated.

## Stage 2.3: Purchasing

Implemented: purchase orders with revisions, goods received notes posting stock, supplier invoices with three-way matching, supplier payments with allocation and cheque lifecycle, supplier credit notes, 15 reports, `/purchasing` frontend. Not implemented: document attachments through the Files module. Not run on the development database yet (see [STAGE2_PURCHASING.md](STAGE2_PURCHASING.md) section 12). Stage 2.4 (imports, landed cost) and 2.5 (supplier returns) build on the receipt cost and the invoice ledger entry.

## Stage 2.4: Imports and landed cost

Implemented: import shipments with lifecycle, items and receipt links, approved exchange-rate snapshots, configurable charges with reviewed classification, landed-cost calculation with exact rounding, maker-checker workflow, value-only posting to the cost pool and reversal, document attachments, 18 reports and the `/imports` frontend. Not run on the development database yet. See [STAGE2_IMPORTS.md](STAGE2_IMPORTS.md). Stage 2.5 (supplier returns) can start.

## Stage 2.6: Sales orders and sales processing

Implemented: quotations, sales orders with approval and revision, stock reservations, pick lists, dispatches posting stock through the ledger, sales invoices, 18 reports, `/sales` frontend, non-saleable locations. Not implemented: tax calculation, outstanding-balance credit control (Stage 2.8), walk-in customers. Not run on the development database yet. See [STAGE2_SALES.md](STAGE2_SALES.md).

## Stage 2.7: Customer returns and credit notes

Implemented: returns against issued invoices with approval, receipt, inspection, dispositions (restock, quarantine, damaged, scrap), posting at original cost, credit notes, 18 reports, `/customer-returns` frontend. Not implemented: reversal of a posted return, returns without an invoice, supplier returns, refunds and receivable application (Stage 2.8). Not run on the development database yet. See [STAGE2_CUSTOMER_RETURNS.md](STAGE2_CUSTOMER_RETURNS.md). Stage 2.8 (Accounts Receivable and collections) can start.

## Stage 2.8: Accounts receivable and collections

Implemented: append-only customer receivable ledger, invoice and credit-note posting, payments by cash, bank transfer, cheque and advance, verification and clearance, allocation with reversal, representative collections with discrepancies, adjustments, statements, receipts, 24 reports, credit control on the real balance, `/accounts-receivable` frontend. Not implemented: general ledger postings, write-off, advance refund, bank and cash account master, server-side PDF. Not run on the development database yet. See [STAGE2_ACCOUNTS_RECEIVABLE.md](STAGE2_ACCOUNTS_RECEIVABLE.md).
