# Database design

MySQL 8.4 LTS, InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci`, connection time zone `+00:00`. The schema is defined only by Laravel migrations in `backend/database/migrations`; nobody changes a production schema by hand.

## Conventions

| Rule | Detail |
| --- | --- |
| Primary keys | `BIGINT UNSIGNED` auto-increment `id`, internal only. |
| Public identifiers | `ulid CHAR(26)` unique, on every table whose rows appear in the API. URLs and JSON use the ULID (`id` in JSON is the ULID). Sequential ids are never exposed. |
| Names | Tables plural `snake_case`; foreign keys `fk_<table>_<column>`, unique keys `uq_<table>_<columns>`, indexes `idx_<table>_<columns>`. Explicit names keep migrations and error messages readable. |
| Foreign keys | Always declared. Default `RESTRICT`: business history must not disappear because a parent row was deleted. `CASCADE` only for rows that are meaningless without the parent (role-permission links, a user's idempotency keys, sessions). `SET NULL` for optional "who did it" references. |
| Time | `TIMESTAMP` stored in UTC. Business dates (document periods, "today" for reports) are computed in the organisation time zone (`Asia/Colombo`). The UI formats for display only. |
| Money | `DECIMAL(19,4)` plus an ISO 4217 currency column. Never `FLOAT`/`DOUBLE`. In PHP, amounts are `Brick\Money\Money` objects (`MoneyCast`), rounding `HALF_UP`. Functional currency LKR. Business modules add amount columns; the foundation provides the cast and the rules. |
| Quantities | `DECIMAL(19,4)` (future inventory). |
| Status fields | `VARCHAR` holding a backed PHP enum value; allowed transitions live on the enum (`TransitionsState`). No MySQL `ENUM` (altering it locks the table). |
| JSON | Only for genuinely schemaless data (audit before/after values, setting values, metadata). Never for data that is filtered or joined on. |
| Soft deletes | Only where restoring is a real use case (`file_records`). Business documents will be cancelled or reversed, not deleted. |
| Destructive commands | `DB::prohibitDestructiveCommands()` in production (`migrate:fresh`, `db:wipe` refuse to run). |

## Entity overview

```
organizations 1──* branches
organizations 1──* users *──1 branches (optional: null = all branches)
organizations 1──* organization_settings
organizations 1──* document_sequences 1──* document_sequence_counters
organizations 1──* file_records *──1 users (uploaded_by)
users *──* roles          (model_has_roles)
roles *──* permissions    (role_has_permissions)
users *──* permissions    (model_has_permissions: direct grants, not used by the UI)
users 1──* sessions, authentication_events, idempotency_keys, notification_preferences
users 1──* audit_logs (actor), activity_events (actor)

Stage 1 master data
organizations 1──* sales_representatives *──1 users (optional login link), *──1 file_records (NIC copy)
organizations 1──* customers *──1 sales_representatives (optional), *──1 file_records (BR copy, owner NIC copy)
customers 1──* customer_representative_assignments (append-only)
organizations 1──* product_categories (self-referencing tree), units_of_measure
organizations 1──* products *──1 product_categories (optional), *──1 units_of_measure
products 1──* product_prices (append-only, effective-dated)
branches 1──* warehouses 1──* warehouse_locations (self-referencing tree)
warehouses 1──* opening_stock_batches 1──* opening_stock_lines *──1 products, *──1 warehouse_locations (optional)
```

## Tables

### Organization module

**organizations**: `id`, `ulid`, `code` (unique), `name`, `legal_name`, `registration_number`, `tax_identification_number`, `base_currency CHAR(3)` (LKR), `timezone` (Asia/Colombo), contact and address columns, `country_code CHAR(2)`, `is_active`, timestamps. `base_currency` and `timezone` are fixed after setup because financial data depends on them.

**branches**: `id`, `ulid`, `organization_id` → organizations (restrict), `code` (unique per organisation, `uq_branches_org_code`), `name`, `type` (`head_office`, `warehouse`, `showroom`, `outlet`), contact/address, `district`, `is_active`, timestamps. Index `idx_branches_org_active_name`. Rule enforced in `SaveBranch` under a lock on the organisation row: exactly one head office, and it cannot be deactivated.

**organization_settings**: `organization_id` → organizations (cascade), `key`, `value JSON`, `updated_by` → users (set null), unique `(organization_id, key)`. Keys and types are defined by the `OrganizationSettingKey` enum; unknown keys are rejected.

### Identity module

**users**: `id`, `ulid`, `organization_id` → organizations (restrict), `branch_id` → branches (restrict, nullable), `name`, `email` (unique, login identifier), `phone`, `password` (Argon2id hash), `status` (`active`/`inactive`), `must_change_password`, `password_changed_at`, `email_verified_at`, `last_login_at`, `last_login_ip`, `deactivated_at`, `created_by` → users (set null), `remember_token` (unused: no "remember me"), timestamps. Index `idx_users_org_status_name` serves the user list.

**password_reset_tokens**: Laravel's broker table (hashed tokens, 60-minute expiry, pruned every 15 minutes).

**sessions**: database session store; `user_id` → users (cascade). Lets the API list and revoke a user's sessions and sign a deactivated user out everywhere.

**authentication_events**: `user_id` (set null), `event` (login succeeded/failed/locked out, logout, password changed/reset, sessions revoked...), `email` (as typed, for failed attempts), `ip_address`, `user_agent`, `correlation_id`, `metadata`, `created_at`. Indexed by user, event and IP with time.

**personal_access_tokens**: Sanctum tokens, reserved for future mobile/API clients. Revoked together with sessions.

### AccessControl module (spatie/laravel-permission tables)

**roles**: `id`, `ulid`, `name` (machine name), `display_name`, `description`, `is_system`, `guard_name` (`web`), unique `(name, guard_name)`.
**permissions**: `name` such as `users.create`, unique `(name, guard_name)`. Rows are synchronised from the code registry by `php artisan erp:sync-permissions`.
**role_has_permissions**, **model_has_roles** (role FK `RESTRICT`: a role in use cannot be deleted), **model_has_permissions**.

The specification's `role_permissions`, `user_roles` and `permission_overrides` map to these three tables (see ADR-005 in [DECISIONS.md](DECISIONS.md)).

### Audit module

**audit_logs**: `id`, `ulid`, `actor_id` → users (restrict), `event`, `module`, `auditable_type` (morph alias), `auditable_id`, `auditable_ulid`, `old_values JSON`, `new_values JSON`, `metadata JSON`, `ip_address`, `user_agent`, `correlation_id`, `created_at`. Indexes on time, actor+time, module+time, event+time, subject+time and correlation id.

**activity_events**: same idea for non-mutating sensitive activity (file downloads): `actor_id`, `event`, `subject_type`, `subject_id`, `metadata`, request details, `created_at`.

Both tables are append-only: the models refuse updates and deletes, and MySQL triggers `trg_audit_logs_no_update`, `trg_audit_logs_no_delete`, `trg_activity_events_no_update`, `trg_activity_events_no_delete` reject them at the database level. Secrets (passwords, tokens) are redacted before writing.

### System module

**document_sequences**: one row per `(organization_id, document_type)`; `prefix`, `format` (tokens `{PREFIX}` `{YYYY}` `{YY}` `{MM}` `{SEQ}`), `padding`, `reset_period` (`never`/`yearly`/`monthly`), `is_active`.

**document_sequence_counters**: `(document_sequence_id, period_key)` unique, `last_number BIGINT`. Period key is `all`, `YYYY` or `YYYY-MM` in the organisation time zone.

Allocation (`DocumentNumberGenerator::next`) must run inside the caller's transaction (it throws otherwise): it locks the sequence row `FOR UPDATE`, creates or locks the counter row for the period, increments it and formats the number. If the business transaction rolls back, the number rolls back too, so numbers are gap-free and never duplicated. `MAX(id) + 1` is never used. Tested with six concurrent OS processes allocating 150 numbers.

**idempotency_keys**: `(user_id, idempotency_key)` unique, `request_method`, `request_path`, `request_hash` (SHA-256 of method, path and body), `status` (`processing`/`completed`), stored response status/body, `expires_at` (24 h, pruned daily).

**system_settings**: global key/value (JSON) with `updated_by`. **notification_preferences**: `(user_id, notification_type, channel)` unique; structure only, used by the notifications phase.

### Files module

**file_records**: `ulid`, `organization_id`, `category` (`general`, `identity_document`, `business_registration`, `payment_slip`, `financial_document`), `is_sensitive`, `disk`, `path` (unique, generated: `{category}/{YYYY}/{MM}/{ulid}.{ext}`), `original_name` (sanitised, display only), `mime_type` (sniffed from content), `extension`, `size_bytes`, `checksum_sha256`, `uploaded_by`, timestamps, `deleted_at`. `disk` and `path` never leave the API.

### Stage 1 master data modules

Full column lists, keys and business rules are in [STAGE1_MASTER_DATA.md](STAGE1_MASTER_DATA.md). Summary:

**sales_representatives**: `code` (`REP-001`, document sequence `sales_rep_reference`, unique per organisation), profile columns, `nic_number` (unique per organisation), `nic_document_file_id` → file_records, `user_id` → users (optional, unique), `status` (`ApprovalStatus`), `status_reason`, `approved_by`, `approved_at`.

**customers**: `code` (`SHP-00001`, sequence `shop_reference`), shop/owner/contact/address columns, `latitude`/`longitude DECIMAL(10,7)`, `br_number` (unique per organisation when present), `owner_nic_number`, document links, `sales_representative_id` (optional), `credit_limit DECIMAL(19,4)` + `currency_code`, `credit_period_days`, approval columns.

**customer_representative_assignments**: append-only (`created_at` only; the model refuses updates/deletes): `customer_id`, `from_representative_id`, `to_representative_id`, `reason`, `assigned_by`.

**product_categories** (`code` unique per organisation, `parent_id` self-reference, cycles refused under an organisation lock), **units_of_measure** (`code` unique per organisation, `allows_decimal`), **products** (`part_number` as entered, `part_number_normalized` upper-case letters and digits only with `uq_products_org_part_number`, `barcode` unique per organisation when present, `is_active`).

**product_prices**: append-only: `product_id`, `price_type` (`wholesale_credit`, `wholesale_cash`, `retail_cash`), `price DECIMAL(19,4)` + `currency_code`, `effective_from DATE` (organisation business date; never earlier than today), `reason`, `created_by`. The price in force on a date is the row with the latest `effective_from <= date` (latest `id` wins on the same date).

**warehouses** (`code` unique per organisation, `branch_id` → branches), **warehouse_locations** (`code` unique per warehouse, `type` zone/aisle/rack/shelf/bin, `parent_id` in the same warehouse), **opening_stock_batches** (`warehouse_id`, `as_of_date`, `status` draft/submitted, preparer/submitter), **opening_stock_lines** (`product_id`, optional `location_id`, `quantity DECIMAL(19,4)` > 0, optional `unit_cost`; the same product and location twice in one batch is refused by `PrepareOpeningStock` under a batch lock, because a unique key cannot cover the nullable location). Stage 2.1 adds posting columns to `opening_stock_batches` (`reference_number`, `posted_by/at`, `stock_posting_id`, `reversed_by/at`, `reversal_reason`, `reversal_posting_id`) and the statuses `posted` and `reversed`.

### Stage 2.1 inventory module

Full design in [STAGE2_INVENTORY.md](STAGE2_INVENTORY.md). Summary:

**stock_postings** (append-only; model guard + triggers `trg_stock_postings_no_update/no_delete`): one row per posting event: `posting_type`, `source_type`/`source_id`/`source_ulid`, `reference_number`, `transaction_date`, `warehouse_id`, `branch_id`, `posted_by`, `posted_at TIMESTAMP(6)`, `reverses_posting_id`. Unique `uq_stock_postings_source (organization_id, source_type, source_id, posting_type)` and `uq_stock_postings_reverses`.

**stock_movements** (append-only; triggers `trg_stock_movements_no_update/no_delete`): `stock_posting_id`, `movement_type`, `product_id`, `warehouse_id`, `warehouse_location_id`, `quantity_in`/`quantity_out` (`chk_stock_movements_direction`: exactly one > 0), `unit_cost`, `total_value` (`chk_stock_movements_value` ≥ 0), `currency_code`, `balance_quantity_after`, `pool_quantity_after`, `pool_value_after`, `reverses_movement_id`, `source_line_ulid`, denormalised `reference_number`, `transaction_date`, `posted_by`, `posted_at`.

**stock_balances**: `(warehouse_id, location_key, product_id)` unique, `location_key` stored generated `IFNULL(warehouse_location_id, 0)`, `quantity_on_hand` (`chk_stock_balances_non_negative`), `last_movement_id`.

**product_cost_pools**: one per product (`uq_cost_pools_product`): `quantity` (on hand plus in transit), `total_value` (`chk_cost_pools_non_negative`), `currency_code`, `last_movement_id`.

**stock_adjustments** / **stock_adjustment_lines**, **stock_transfers** / **stock_transfer_lines**, **stock_transfer_receipts** / **stock_transfer_receipt_lines**: documents with `number` (document sequences `stock_adjustment` ADJ, `stock_transfer` TRF), status, actor/time columns per transition and links to their postings. Lines hold quantities as `DECIMAL(19,4)`.

### Stage 2.2 suppliers module

Full design in [STAGE2_SUPPLIERS.md](STAGE2_SUPPLIERS.md). Summary:

**suppliers** (`code` unique per organisation; unique `(organization_id, country_code, business_registration_number)`), **supplier_status_history** (append-only, triggers `trg_supplier_status_history_no_update/no_delete`), **supplier_contacts** (virtual `active_primary_supplier_id`, unique: one active primary), **supplier_documents** (virtual `active_file_record_id`, unique; soft removal), **supplier_terms** (append-only, effective-dated, `credit_limit DECIMAL(19,4)` CHECK >= 0, ISO 4217 `currency_code`), **supplier_bank_accounts** (`account_number` and `iban` encrypted, `account_number_last4`, virtual `active_default_supplier_id`, unique), **supplier_accounts** (one per supplier, no balance column), **supplier_ledger_entries** (append-only, `chk` amount > 0 and direction debit/credit, unique `(organization_id, source_type, source_id, entry_type)` and unique `reverses_entry_id`). Document sequence `supplier_reference` (SUP, 5 digits, never resets) is backfilled for existing organisations.

### Framework tables

`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`.

## Transactions and locking

- Every action that changes more than one row runs in `DB::transaction()`.
- Invariants that span rows are protected with `lockForUpdate()` on a parent row: the organisation row for "one head office", the Super Admin role row for "at least one active Super Admin", the sequence row for numbering.
- Lock order, when several locks are needed: organisation, then role, then user, then sequence. Future modules follow the same "parent before child" order to avoid deadlocks.
- Stock postings lock in this order: source document → document sequence (when a number is allocated at posting) → products (ascending id) → product cost pools → stock balances (warehouse, location key, product). Pool and balance rows are created if missing only after the product row is locked, so concurrent first postings of a product cannot race. Posting transactions retry on deadlock (`attempts: 3`).
- Queue jobs dispatched inside a transaction are delayed until commit (`after_commit = true`).

## Indexing guidelines

- Every foreign key is indexed (MySQL requires it; names are explicit).
- List screens get a composite index that starts with `organization_id` and matches the default filter and sort.
- Audit/event tables are indexed by `(dimension, created_at)` for time-range queries.
- Search uses `LIKE 'term%'` or `%term%` on short lists only. Product search matches the normalised part number by prefix (indexed), the description with `%term%` and the barcode exactly. A FULLTEXT index or search engine can be added when the catalogue grows beyond what `%term%` on descriptions handles.

## Migrations policy

- Additive changes in production; destructive changes in two releases (stop using, then drop).
- Every migration has a working `down()` for development (verified with `migrate:reset`).
- Large-table changes are tested against a production-sized copy for lock time before release.

## Purchasing tables (Stage 2.3)

`purchase_orders`, `purchase_order_lines`, `purchase_order_revisions`, `purchasing_status_history`, `goods_received_notes`, `goods_received_note_lines`, `supplier_invoices`, `supplier_invoice_lines`, `supplier_invoice_receipts`, `supplier_invoice_matches`, `supplier_payments`, `supplier_payment_allocations`, `supplier_credit_notes`, `supplier_credit_note_lines`. Money is `decimal(19,4)`, ids are ULIDs, numbers are unique per organisation. Invoice and credit-note numbers are unique per supplier among active documents through a generated column. CHECK constraints bound `amount_settled` and `allocated_amount`. Bank and cheque numbers are encrypted text. Column details: [STAGE2_PURCHASING.md](STAGE2_PURCHASING.md) section 6.

## Import tables (Stage 2.4)

`import_exchange_rates`, `import_cost_categories`, `import_shipments`, `import_shipment_purchase_orders` and `import_shipment_invoices` (rate snapshots), `import_shipment_items`, `import_shipment_grn_links` (unique per goods received note), `import_shipment_costs`, `import_landed_cost_calculations` (JSON `snapshot` and `warnings`), `import_landed_cost_lines`, `import_cost_allocations`, `import_landed_cost_postings` (unique per calculation and kind, append-only), `import_shipment_status_history` (append-only), `import_attachments`. `stock_movements` allows a zero-quantity row only for `landed_cost_in` and `landed_cost_out`. Document sequences: IMP, LCC, LCA. Details in [STAGE2_IMPORTS.md](STAGE2_IMPORTS.md) section 11.

## Sales tables (Stage 2.6)

`stock_reservations`, `sales_orders`, `sales_order_items`, `sales_quotations`, `sales_quotation_items`, `sales_picks`, `sales_pick_items`, `sales_dispatches`, `sales_dispatch_items`, `sales_invoices`, `sales_invoice_items`, `sales_status_history`. CHECK constraints bound every progress quantity (reserved, dispatched, invoiced, returned) by the quantity before it. `warehouse_locations.is_saleable` is added.

## Customer return tables (Stage 2.7)

`customer_return_reasons`, `customer_returns`, `customer_return_items`, `customer_return_dispositions`, `customer_credit_notes`, `customer_credit_note_items`. Returned and credited quantities are bounded by CHECK constraints. A stock posting id on the return and a unique posting key make a double post impossible.

## Accounts receivable tables (Stage 2.8)

`customer_receivable_accounts`, `customer_receivable_entries` (append-only by trigger), `customer_invoice_receivables`, `customer_payments`, `customer_payment_events`, `customer_cheques`, `customer_credit_postings`, `customer_allocations`, `customer_adjustments`, `customer_collection_discrepancies`, `customer_receipt_prints`. Money is DECIMAL(19,4). Lock order: payment, cheque, account, invoice receivables by ascending id.
