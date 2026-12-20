# Architecture

## Overview

The system is a **modular monolith**: one Laravel application and one MySQL database, divided into modules with explicit boundaries. One deployable unit keeps transactions simple (a sale, its stock movement and its ledger entry commit together) while module boundaries keep the code ready to split later if it ever needs to.

```
Browser ──HTTPS──> Next.js web app (app.<domain>)
   │                  renders UI only; holds no secrets
   └──HTTPS, session cookie──> Laravel API (api.<domain>/api/v1)
                                   │
                                   ├── MySQL 8.4 (all data, sessions, cache, queue)
                                   ├── private file storage (storage/app/private)
                                   └── queue workers + scheduler (supervisor, cron)
```

The browser talks to the API directly. The Next.js server does not proxy API calls and never sees the session; it serves the UI and does an optimistic "is there a session cookie?" redirect in `src/proxy.ts`. All authentication and authorisation decisions are made by the API.

## Backend modules

Each module lives in `backend/app/Modules/<Module>` and owns its models, actions, policies, requests, resources, controllers, routes and service provider.

| Module | Responsibility |
| --- | --- |
| **Shared** | Kernel used by every module: public ULID trait, API response envelope, `ListQuery`, exception rendering, `BusinessRuleViolation`, state machine helpers, `MoneyCast`, permission registry, `OrganizationMember` contract, request context (correlation id). No business rules. |
| **Audit** | Append-only `audit_logs` (business changes) and `activity_events` (reads of sensitive data such as file downloads). `AuditLogger` service, audit log API. |
| **Organization** | Organisation profile, branches (one head office per organisation), typed organisation settings. |
| **AccessControl** | Roles, permissions, privilege-escalation guard, permission synchronisation command. |
| **Identity** | Users, authentication (login, logout, lockout, password reset, forced password change), sessions, authentication event log, profile. |
| **System** | Document numbering, idempotency keys, health checks, system settings, notification preferences (table only). |
| **Files** | Private file storage with category-based sensitivity and audited downloads. `FileAttachments` validates files that business records link to. |
| **SalesRepresentatives** | Stage 1. Representative register with approval workflow (`ApprovalStatus`), NIC document link, optional login-account link. |
| **Customers** | Stage 1. Shops with approval workflow, credit terms, append-only representative assignment history, `CustomerCreditPolicy` for future sales. |
| **Products** | Stage 1. Categories (tree), units of measure, products with normalised part-number uniqueness and barcodes. |
| **Pricing** | Stage 1. Append-only, effective-dated selling prices per product and price type; `PriceResolver` answers "price on date X". |
| **Warehouses** | Stage 1. Warehouses per branch, stock location tree, opening stock preparation (draft/submitted). Declares `WarehouseStockGuard` (default: allow). |
| **Inventory** | Stage 2.1. Append-only stock ledger (`stock_postings`, `stock_movements`), transactionally maintained balances and moving-average cost pools, opening stock posting and reversal, stock adjustments, warehouse transfers, reconciliation, inventory reports. `StockLedger` is the only writer of stock. Binds the Products/Warehouses stock guards. |
| **Suppliers** | Stage 2.2. Suppliers with a six-state lifecycle and approval history, contacts, documents, effective-dated terms, encrypted bank details, supplier account and append-only payables ledger foundation (`SupplierLedger` is the only writer; entry types are disabled until purchasing exists). `SupplierDirectory` is the only way purchasing should obtain a usable supplier. Depends on Organization, System, Files, Audit, Shared; nothing depends on it yet. |

### Dependency direction

```
Shared  <-  Audit  <-  Organization, AccessControl  <-  Identity
                 ^              ^
                 └── System, Files (depend on Shared, Audit, Organization)

Stage 1 business modules (depend on the foundation modules above):
SalesRepresentatives  <-  Customers
Products  <-  Pricing
Products, Organization (branches)  <-  Warehouses

Stage 2.1:
Products, Warehouses, Organization, System, Audit  <-  Inventory
```

Business modules never depend on each other in the other direction (Products knows nothing about Pricing or Warehouses; SalesRepresentatives knows nothing about Customers). See [STAGE1_MASTER_DATA.md](STAGE1_MASTER_DATA.md) for the full Stage 1 design and [STAGE2_INVENTORY.md](STAGE2_INVENTORY.md) for the inventory engine.

When a lower module must refuse a change that only a higher module can judge (a product's unit once it has stock movements, a warehouse's branch or active flag once it holds stock), the lower module declares a small contract with a permissive default binding (`Products\Contracts\ProductStockGuard`, `Warehouses\Contracts\WarehouseStockGuard`) and the higher module (Inventory) rebinds it. The dependency direction is unchanged.

Rules:

- A module may depend only on modules to its left. There are no cycles.
- Modules other than Identity never import the `User` model. They type against `Shared\Contracts\OrganizationMember` (organisation id, public id, super-admin flag) and resolve the user model from `config('auth.providers.users.model')` where a relation is needed (for example the audit actor).
- Each module registers its permissions with the `PermissionRegistry` from its service provider. AccessControl reads the registry; it does not know the modules.
- Composition across several modules happens in one place only: `app/Http/Controllers/Api/V1/DashboardController`.

### Inside a module

```
Modules/Identity/
  Actions/        one class per use case, owns the transaction (ManageUsers, AttemptLogin...)
  Data/           immutable input objects built from validated requests
  Enums/          backed enums with labels and allowed state transitions
  Http/
    Controllers/  thin: authorise, call an action, return a resource
    Requests/     validation (FormRequest)
    Resources/    the public JSON shape (never exposes internal ids)
    Middleware/
    routes.php
  Models/
  Policies/       record-level authorisation (organisation scoping)
  Services/
  IdentityPermissions.php
  IdentityServiceProvider.php
```

Controllers contain no business logic. An action:

1. opens a database transaction,
2. locks the rows whose invariants it protects (`lockForUpdate`),
3. checks business rules and throws `BusinessRuleViolation` when one fails,
4. writes the change,
5. writes the audit record in the same transaction.

## Request lifecycle

1. `AssignCorrelationId` accepts a valid incoming `X-Request-Id` or generates one, stores it in `RequestContext`, adds it to every log line, and returns it in the response header.
2. `SecurityHeaders` adds `nosniff`, `X-Frame-Options: DENY`, a restrictive CSP, `Referrer-Policy`, HSTS in production and removes `X-Powered-By`.
3. API group: `ForceJsonResponse`, Sanctum's `EnsureFrontendRequestsAreStateful` (session + CSRF for the SPA origin), `throttle:api`.
4. Authenticated routes use the `authenticated` group: `auth:sanctum`, `active` (deactivated users are signed out), `password.changed` (users with a temporary password can only reach `me`, `logout` and the password change), `throttle:api`.
5. Route `can:` middleware and controller `Gate::authorize()` calls check permissions; policies check organisation scope.
6. Validation via FormRequest, then the action.
7. Responses go through API resources (`{ success, message?, data, meta? }`). Exceptions are rendered by `ApiExceptionRenderer` into the error envelope with the correlation id.

## Cross-cutting concerns

| Concern | Where |
| --- | --- |
| Public identifiers | `HasPublicUlid` (ULID column, route key) |
| Error format | `Shared\Exceptions\ApiExceptionRenderer` |
| Lists (search, filter, sort, paginate) | `Shared\Http\ListQuery` with allow-lists |
| Money | `brick/money`, `MoneyCast`, `DECIMAL(19,4)` |
| State machines | `Shared\Domain\StateMachine` (`TransitionsState`, `EnforcesTransitions`) |
| Audit | `Audit\Services\AuditLogger`, explicit calls inside actions |
| Document numbers | `System\Services\DocumentNumberGenerator` |
| Idempotency | `System\Http\Middleware\EnforceIdempotency` (`idempotent` alias) |
| Rate limiting | `AppServiceProvider` (`api`, `auth`, `uploads` limiters) + login lockout in `AttemptLogin` |
| Scheduling | `routes/console.php` (pruning jobs) |
| Logging | `stack` → daily files locally, JSON lines in production (`LOG_STACK=json`) |

## Frontend

- **Routing**: App Router with two groups. `(auth)` holds sign-in, forgot/reset password and the forced password change. `(app)` wraps every authenticated screen in `AppShell` (sidebar, top bar, breadcrumbs, client-side session guard).
- **Server state**: TanStack Query. The API is the source of truth; the client never caches permissions beyond the `/auth/me` response.
- **Forms**: react-hook-form + Zod. Client rules mirror the API for fast feedback; API `422` errors are mapped back onto fields (`applyApiErrors`).
- **API client** (`src/lib/api/client.ts`): cookie credentials, CSRF bootstrap and one retry on `419`, `X-Request-Id` per request, `Idempotency-Key` for create calls, normalised `ApiError`.
- **Types**: generated from `docs/api/openapi.json` into `src/lib/api/schema.ts`; `types.ts` re-exports resource shapes. No hand-written copies of API models.
- **Master-data components** (`src/components/master-data`): approval status badges and actions, reason dialog, activate/deactivate toggle, record history, document upload field, product picker, detail list. Money is formatted from decimal strings (`src/lib/money.ts`) without floats.
- **Dynamic routes** (`/customers/[id]` etc.): the `(app)` layout wraps `AppShell` in `Suspense` because `cacheComponents` cannot prerender `usePathname()` for an unknown id.
- **Design system**: `src/components/ui` (Button, Input/Textarea/Select/Checkbox/Field, Card, Badge, PageHeader, Dialog/ConfirmDialog on native `<dialog>`, states) and `components/tables/data-table.tsx`. Colours, radii and fonts are Tailwind 4 theme tokens in `src/styles/globals.css`.
- **Permissions in the UI** decide only what is shown (`useAuth().can`, `RequirePermission`). The API enforces every permission again.

## Scaling path

- Stateless API processes: sessions, cache and queue live in MySQL (or Redis), so more php-fpm hosts can be added behind a load balancer.
- Move cache, queue and sessions to Redis when load requires it: configuration only (`CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER`).
- File storage uses Laravel's filesystem abstraction; switching `FILES_DISK` to an S3-compatible private bucket needs no code change.
- A module can be extracted into a service later because it already talks to others through contracts, the permission registry and events.

## Purchasing module (Stage 2.3)

`app/Modules/Purchasing` owns purchase orders, goods received notes, supplier invoices, payments and credit notes. It depends on Suppliers (`SupplierDirectory`, `SupplierTermsResolver`, `SupplierLedger`), Inventory (`StockLedger`, `PostingReverser`, `InventoryScope`), Products, Warehouses, System (`DocumentNumberGenerator`) and Audit. It never writes stock or supplier balances itself. See [STAGE2_PURCHASING.md](STAGE2_PURCHASING.md).

## Imports module (Stage 2.4)

`Modules/Imports` depends on Inventory (`StockLedger`, `CostCalculator`), Purchasing (orders, receipts, invoices), Suppliers, Warehouses, Files, System (sequences) and Shared. Purchasing does not depend on Imports: it reads exchange rates through `Shared\Contracts\ReceiptExchangeRates`, which Imports binds in `ImportsServiceProvider`. Landed cost never touches `product_cost_pools` directly; it posts value-only movements through `StockLedger::post()`. See [STAGE2_IMPORTS.md](STAGE2_IMPORTS.md).

## Sales and Customer Returns modules (Stages 2.6 and 2.7)

`Sales` and `CustomerReturns` depend on Inventory (`StockLedger`, `ReservationService`), Pricing, Customers, SalesRepresentatives, Warehouses and Shared. Neither writes stock tables directly. Receivables are reached only through `Shared\Contracts\CustomerReceivables` (null binding until Stage 2.8). Details: [STAGE2_SALES.md](STAGE2_SALES.md), [STAGE2_CUSTOMER_RETURNS.md](STAGE2_CUSTOMER_RETURNS.md).

## Accounts receivable (Stage 2.8)

`AccountsReceivable` owns the customer subledger. `ReceivableLedger` is the only writer of ledger rows; `InvoiceSettlement` is the only writer of invoice balances. It implements `Shared\Contracts\CustomerReceivables` for Sales credit control and exposes `ReceivablesJournal` as the future general-ledger seam (null binding today). Sales and Customer Returns remain independent of it.
