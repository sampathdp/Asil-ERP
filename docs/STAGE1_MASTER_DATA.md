# Stage 1: Master Data Management

Scope: sales representatives, customers (shops), products, product pricing and warehouses. Inventory movements, sales, invoicing, accounting, payroll and partner management are **out of scope** and are not started here.

This document is the implementation plan, the database proposal and the list of business rules. Rules marked **[Assumption]** were not stated in the requirements; they were chosen as the most conservative option and are listed again under [Decisions requiring business approval](#decisions-requiring-business-approval). Each one is isolated in a single action or request class so it can be changed without touching the rest.

## 1. Repository findings that shape the design

| Finding | Consequence |
| --- | --- |
| Seven foundation modules, one-way dependencies, `OrganizationMember` contract instead of the `User` model outside Identity. | New modules sit to the right of the foundation and reference users only through `users.id` foreign keys and `config('auth.providers.users.model')`. |
| `DocumentType::SalesRepReference` (`REP-001`) and `DocumentType::ShopReference` (`SHP-00001`) already exist with seeded sequences. | Representative and customer codes are generated with `DocumentNumberGenerator` inside the create transaction (gap-free, never duplicated). |
| `FileCategory::IdentityDocument` and `BusinessRegistration` exist and are sensitive. | NIC and BR copies are uploaded through `POST /files` and linked by foreign key; downloads stay behind `files.view_sensitive` and are logged. |
| `MoneyCast` + `DECIMAL(19,4)` + currency column; JSON money is `{amount: "…", currency: "LKR"}`. | Credit limits, prices and opening-stock unit costs use the same cast. No floats anywhere. |
| `organization_settings.finance.default_credit_days` exists. | Default credit period for new customers. |
| `ListQuery` searches the same term on every column. | Small extension: `searchUsing()` so product search can match normalised part numbers. |
| Branch policy denies foreign-organisation records with 403; the guidelines ask for 404. | New policies use `Response::denyAsNotFound()` (404) so record existence is not leaked. Branch behaviour unchanged. |
| `FoundationSeeder` is idempotent reference data. | Units of measure are seeded there. Deployments must run `php artisan db:seed --class=FoundationSeeder --force` once after this release (also needed for document sequences on a fresh database). |

## 2. Modules

```
Shared <- Audit <- Organization, AccessControl <- Identity
                         ^
       System, Files ----┘
       SalesRepresentatives (Files, System, Organization)
         <- Customers (SalesRepresentatives, Files, System, Organization)
       Products (Organization)
         <- Pricing (Products)
         <- Warehouses (Products, Organization)
```

Each module follows the foundation layout: `Actions/`, `Data/`, `Enums/`, `Http/{Controllers,Requests,Resources}/`, `Models/`, `Policies/`, `<Module>Permissions.php`, `<Module>ServiceProvider.php`, `Http/routes.php`.

## 3. Database changes

All tables: `BIGINT` internal id, `ulid CHAR(26)` unique where exposed, `organization_id` FK `RESTRICT`, explicit `fk_/uq_/idx_` names, `TIMESTAMP` UTC, status as `VARCHAR` backed by a PHP enum.

### sales_representatives

| Column | Type | Notes |
| --- | --- | --- |
| code | VARCHAR(30) | generated (`REP-001`); `uq_sales_reps_org_code` |
| user_id | FK users, nullable, `SET NULL` | optional login account; `uq_sales_reps_user` (one rep per user) |
| name | VARCHAR(150) | |
| nic_number | VARCHAR(12) | Sri Lankan NIC, upper-case; `uq_sales_reps_org_nic` |
| phone, email | VARCHAR(30), VARCHAR(191) null | |
| address_line1, address_line2, city, district | | address_line1 required |
| nic_document_file_id | FK file_records, null, `RESTRICT` | category `identity_document` |
| status | VARCHAR(30) | `pending_approval`, `active`, `inactive`, `rejected` |
| status_reason | VARCHAR(500) null | rejection / deactivation reason |
| approved_by, approved_at | FK users `SET NULL`, TIMESTAMP | |
| created_by | FK users `SET NULL` | |
| Indexes | | `idx_sales_reps_org_status_name` |

### customers

| Column | Type | Notes |
| --- | --- | --- |
| code | VARCHAR(30) | generated (`SHP-00001`); `uq_customers_org_code` |
| shop_name, owner_name | VARCHAR(150) | |
| br_number | VARCHAR(50) null | upper-case; `uq_customers_org_br` |
| br_document_file_id | FK file_records null | category `business_registration` |
| owner_nic_number | VARCHAR(12) null | Sri Lankan NIC |
| owner_nic_file_id | FK file_records null | category `identity_document` |
| address_line1/2, city, district | | |
| latitude, longitude | DECIMAL(10,7) null | both or neither |
| phone, email, whatsapp_number | | phone required |
| sales_representative_id | FK sales_representatives null, `RESTRICT` | changed only through reassignment |
| credit_limit + currency_code | DECIMAL(19,4) + CHAR(3) | `MoneyCast`, organisation base currency |
| credit_period_days | SMALLINT UNSIGNED | default `finance.default_credit_days` |
| status, status_reason, approved_by, approved_at, created_by | | as for representatives |
| Indexes | | `idx_customers_org_status_name`, `idx_customers_org_rep`, `idx_customers_org_district` |

### customer_representative_assignments (append-only history)

`customer_id` FK `RESTRICT`, `from_sales_representative_id` / `to_sales_representative_id` FK null, `reason VARCHAR(500)`, `assigned_by` FK users `SET NULL`, `created_at`. Index `idx_cust_rep_assign_customer_time`. The initial assignment is recorded too, so the table holds the full chain.

### product_categories, units_of_measure, products

- **product_categories**: `code VARCHAR(20)` (`uq_product_categories_org_code`), `name`, `description`, `parent_id` self-FK `RESTRICT` (tree, cycles refused), `is_active`.
- **units_of_measure**: `code VARCHAR(10)` (`uq_units_org_code`), `name`, `allows_decimal` (quantities in that unit may have decimals), `is_active`. Seeded: PCS, SET, PAIR, BOX, KG, L, M.
- **products**: `part_number VARCHAR(60)`, `part_number_normalized VARCHAR(60)` (upper-case letters and digits only; `uq_products_org_part_number`), `description VARCHAR(255)`, `details TEXT`, `category_id` FK null, `unit_of_measure_id` FK, `barcode VARCHAR(64)` null (`uq_products_org_barcode`), `is_active`, `created_by`. Index `idx_products_org_active_desc`.

### product_prices (append-only history)

`product_id` FK `RESTRICT`, `price_type` (`wholesale_credit`, `wholesale_cash`, `retail_cash`), `amount DECIMAL(19,4)` + `currency_code`, `effective_from DATE`, `reason`, `created_by`, `created_at`. Index `idx_product_prices_lookup (product_id, price_type, effective_from, id)`. Rows are never updated or deleted (model guard); the current price is the latest row with `effective_from <= today` (organisation time zone), ties broken by the latest row.

### warehouses, warehouse_locations, opening stock

- **warehouses**: `branch_id` FK `RESTRICT` (the site the warehouse belongs to), `code VARCHAR(20)` (`uq_warehouses_org_code`), `name`, `phone`, address columns, `notes`, `is_active`.
- **warehouse_locations**: `warehouse_id` FK `RESTRICT`, `parent_id` self-FK, `code VARCHAR(30)` (`uq_wh_locations_wh_code`), `name`, `type` (`zone`, `aisle`, `rack`, `shelf`, `bin`), `is_active`.
- **opening_stock_batches**: `warehouse_id`, `as_of_date DATE`, `status` (`draft`, `submitted`), `notes`, `prepared_by`, `submitted_by`, `submitted_at`.
- **opening_stock_lines**: `opening_stock_batch_id` FK `CASCADE`, `product_id` FK `RESTRICT`, `warehouse_location_id` FK null, `quantity DECIMAL(19,4)`, `unit_cost DECIMAL(19,4)` null + `currency_code`, `notes`.

Opening stock is **prepared only**: no stock balance or movement is written. Posting belongs to the inventory phase.

## 4. Business rules implemented

### Sales representatives
1. Code generated from the `sales_rep_reference` sequence; unique per organisation.
2. NIC must be a valid Sri Lankan NIC (`123456789V` / `123456789X` or 12 digits) and is unique per organisation.
3. New representatives start `pending_approval`. `approve` / `reject` (reason required) need `sales_reps.approve`. A rejected record can be corrected and `resubmit`ted.
4. `deactivate` (reason required) / `activate` need `sales_reps.change_status`; only approved records can be activated or deactivated.
5. The linked user account (optional) must belong to the same organisation and can be linked to one representative only.
6. A NIC document must be an `identity_document` file of the same organisation; a newly attached file must have been uploaded by the person attaching it (prevents attaching someone else's confidential upload).

### Customers
1. Code generated from the `shop_reference` sequence.
2. BR number unique per organisation **[Assumption]**; owner NIC validated like representative NICs.
3. Registration starts `pending_approval`; approval needs `customers.approve`. Reject with reason; resubmit after correction.
4. **Approved records are protected**: while `pending_approval`/`rejected`, `customers.update` may edit; once approved (`active`/`inactive`) editing needs `customers.update_approved`.
5. **Representative assignment** is set at registration and changed only through `POST /customers/{id}/reassign` with `customers.reassign` and a mandatory reason. Every assignment (initial and later) is written to `customer_representative_assignments` and the audit log in one transaction. The target representative must be `active`.
6. **Credit terms** (limit, period) are proposed at registration and changed afterwards only through `PUT /customers/{id}/credit-terms` with `customers.manage_credit` and a mandatory reason; old/new values are audited.
7. **Credit enforcement for future transactions**: `Customers\Services\CustomerCreditPolicy::assertCanExtendCredit($customer, $outstanding, $amount)` refuses with `CUSTOMER_NOT_ACTIVE`, `CREDIT_NOT_ALLOWED` (limit 0) or `CREDIT_LIMIT_EXCEEDED`. The sales phase must call it inside its transaction while holding a lock on the customer row. There is no silent override.

### Products
1. Part numbers are unique per organisation after normalisation (upper-case, only letters and digits: `ABC-123`, `abc 123` and `ABC123` are the same part) **[Assumption]**.
2. Barcode unique per organisation when present.
3. Category and unit must belong to the organisation and be active when assigned. Categories form a tree; a category cannot become its own ancestor.
4. Activation/deactivation needs `products.change_status`.

### Pricing
1. Three price types: wholesale credit, wholesale cash, retail cash, in the organisation base currency.
2. Amounts are positive decimal strings with at most 4 decimals **[Assumption: > 0]**.
3. `effective_from` defaults to today and cannot be in the past (organisation time zone) **[Assumption]**; future prices are scheduled.
4. Prices are append-only history; nothing is overwritten. Needs `prices.update`; viewing needs `prices.view`.
5. `Pricing\Services\PriceResolver::current($product, $type, $date)` is the single lookup for future sales.

### Warehouses
1. Warehouse code unique per organisation; the branch must be active and in the same organisation.
2. Locations form a tree inside one warehouse; parent must be in the same warehouse; no cycles; code unique per warehouse.
3. Opening stock: draft batches are editable with `opening_stock.prepare`; quantity > 0 and whole numbers for units that do not allow decimals; product must be active; location must belong to the batch warehouse; a product appears once per location in a batch. `submit` locks the batch (needs at least one line); `reopen` needs `opening_stock.review`.

## 5. Permissions

| Module | Permissions |
| --- | --- |
| Sales reps | `sales_reps.view`, `sales_reps.create`, `sales_reps.update`, `sales_reps.approve`, `sales_reps.change_status` |
| Customers | `customers.view`, `customers.create`, `customers.update`, `customers.update_approved`, `customers.approve`, `customers.change_status`, `customers.reassign`, `customers.manage_credit` |
| Products | `products.view`, `products.create`, `products.update`, `products.change_status`, `products.manage_catalog` (categories, units) |
| Pricing | `prices.view`, `prices.update` |
| Warehouses | `warehouses.view`, `warehouses.create`, `warehouses.update`, `warehouses.change_status`, `warehouses.manage_locations`, `opening_stock.prepare`, `opening_stock.review` |

Default role grants (applied when a role is first created; Admin always receives everything): Manager gets every `*.view` permission; Cashier gets `customers.view`, `products.view`, `prices.view`; Sales Representative gets `products.view`, `prices.view` **[Assumption]**. Existing installations keep their role permissions; administrators grant the new ones in *Roles & permissions*.

## 6. API endpoints

See `docs/API_STANDARDS.md` (endpoint catalogue) and the generated `docs/api/openapi.json`.

## 7. Implementation order

1. Shared/Audit support: `ListQuery::searchUsing`, `AuditTrail` (history of one record), 404 policies.
2. Sales representatives: migration, model, enum, actions, policy, requests, resources, routes, tests.
3. Customers: same, plus assignments, credit terms, `CustomerCreditPolicy`.
4. Products: categories, units, products.
5. Pricing.
6. Warehouses, locations, opening stock.
7. OpenAPI export, TypeScript generation, frontend screens and tests, documentation.

Each module is tested (`php artisan test`) before the next starts.

## 8. Frontend screens

| Route | Contents | Shown to |
| --- | --- | --- |
| `/sales-representatives` | List (search, status filter), register dialog with NIC copy upload | `sales_reps.view`; register needs `sales_reps.create` |
| `/sales-representatives/[id]` | Details, NIC copy, approve/reject/resubmit/deactivate/activate, edit, record history | `sales_reps.view` |
| `/customers` | List (search, status, representative incl. "Unassigned"), register dialog (profile, location, documents, representative, proposed credit terms) | `customers.view`; register needs `customers.create` |
| `/customers/[id]` | Details with map link, documents (warning when missing before approval), credit terms + change dialog (reason), representative + reassign dialog (reason) + assignment history, approval actions, edit (locked to `customers.update_approved` once approved), record history | `customers.view` |
| `/products` | List (search part number/description/barcode, category, status), create dialog | `products.view` |
| `/products/[id]` | Details, activate/deactivate, current and scheduled prices, set prices dialog (effective date, reason), price history, record history | `products.view`; price cards need `prices.view` |
| `/product-catalog` | Categories (tree via parent) and units of measure with create/edit dialogs | `products.view`; editing needs `products.manage_catalog` |
| `/price-list` | Prices in force today for all products, three price types | `prices.view` |
| `/warehouses` | List (search, branch, status), create dialog | `warehouses.view` |
| `/warehouses/[id]` | Details, activate/deactivate, location tree with create/edit dialog, record history | `warehouses.view` |
| `/opening-stock` | Batches (warehouse, status filters), new batch dialog | `warehouses.view`; new batch needs `opening_stock.prepare` |
| `/opening-stock/[id]` | Batch details, lines with product search picker, location, quantity (whole numbers for whole units), optional unit cost; submit; reopen with reason; record history | `warehouses.view` |

Shared building blocks live in `frontend/src/components/master-data`. Every action button is hidden without the permission, and the API checks it again.

## 9. Known limitations

- No stock movements: opening stock batches are prepared and submitted for review only. Posting them to a stock ledger, and one-batch-per-warehouse enforcement, belong to the inventory phase.
- Credit enforcement exists as a service (`CustomerCreditPolicy`) but nothing calls it yet; sales will. Overdue-invoice checks need invoices.
- QR codes and label printing are not implemented; the barcode/QR value is stored and searchable.
- Representatives cannot yet be restricted to their own customers (D7).
- Product search uses `LIKE`; a FULLTEXT index or search engine may be needed for a very large catalogue.
- No bulk import (CSV) for products, prices, customers or opening stock.
- End-to-end (Playwright) tests were not extended for Stage 1 screens; coverage is backend feature tests plus frontend unit/component tests.

## Decisions requiring business approval

| # | Question | Implemented default |
| --- | --- | --- |
| D1 | Part number uniqueness: per organisation after normalisation, or per brand/manufacturer (OEM and aftermarket numbers can coincide)? | Unique per organisation after normalisation. Brands and cross-references are not modelled yet. |
| D2 | Is the BR number unique per customer, or may several shops of one business share it? | Unique. |
| D3 | Are BR and NIC documents mandatory before a customer can be approved? | Optional; the UI warns when missing. |
| D4 | Must the approver differ from the person who registered the record (maker-checker)? | Not enforced; permission-based only. |
| D5 | Must every customer have a representative (walk-in / head-office customers)? | Optional. |
| D6 | May a representative with assigned customers be deactivated? What happens to the customers? | Allowed; customers keep the assignment until reassigned. |
| D7 | Should sales representatives see only their own customers? (Role description says so.) | Not implemented: representatives get no customer permission by default. Record-level scoping needs the user link (already modelled). |
| D8 | Price rules: may a price be zero? Must retail ≥ wholesale cash, credit ≥ cash? Back-dated prices? | Price > 0, no cross-type rules, no back-dating. |
| D9 | Credit period enforcement (block sales when an invoice is overdue) and credit-limit overrides. | Limit check service only; overdue rule needs invoices (sales phase). No overrides. |
| D10 | Opening stock valuation: is unit cost required, and which costing method (weighted average recommended in the roadmap)? | Unit cost optional; no costing. **Resolved in Stage 2.1:** unit cost required (> 0) at posting, moving weighted average per product (B1, B5 in [STAGE2_INVENTORY.md](STAGE2_INVENTORY.md)). |
| D11 | Should only one opening-stock batch per warehouse be allowed? | Not enforced at preparation; must be enforced at posting (next phase). **Resolved in Stage 2.1:** several batches allowed, but a product + location receives posted opening stock once per warehouse (`OPENING_STOCK_DUPLICATE`, B6). |
| D12 | Is an email address mandatory for representatives? | Optional. |
| D13 | QR code format and printed labels. | Barcode value stored and shown; QR/label printing not implemented (needs a rendering library, see Limitations). |
