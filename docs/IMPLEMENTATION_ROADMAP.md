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

- Suppliers, purchase orders, goods received notes, supplier invoices.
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
