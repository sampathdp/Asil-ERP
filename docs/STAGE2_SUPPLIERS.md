# Stage 2.2: Supplier Management

**Status: IMPLEMENTED (code), pending the migration run on the development database** (see section 13). Business decisions are recorded as ADR-036 to ADR-041 in [DECISIONS.md](DECISIONS.md); the open questions are in section 12.

Scope: supplier registration and lifecycle, contacts, documents, effective-dated commercial terms, protected bank details, the supplier account and payables sub-ledger foundation, listing and reports, permissions, audit, screens and tests. Purchase orders, goods received notes, supplier invoices and payments, imports, customs, freight and landed cost, supplier returns, sales, payroll, partner investments and a general ledger are out of scope. The inventory ledger, its triggers and the costing method are untouched; `StockLedger::post()` is not called from this module.

## 1. Repository findings that shaped the design

| Finding (verified in code) | Consequence |
| --- | --- |
| Modular monolith with Actions / Data / Enums / Http / Models / Policies / Services per module, public ULIDs, `ListQuery`, `ApiResource`, `AuditLogger`. | New **Suppliers** module follows the same layout. Nothing existing depends on it. |
| `DocumentNumberGenerator` is gap-free and needs a transaction. | Supplier codes use a new document type `supplier_reference` (`SUP-00001`, no reset). The series row is created before the transaction (see ADR-037 and section 11). |
| Customers use a four-state `ApprovalStatus`. | Suppliers need six states, so they get their own `SupplierStatus`; the Stage 1 enum and behaviour are unchanged. |
| `FileAttachments::resolve` checks the uploader and category. | New file category `supplier_document` (sensitive). Documents are linked by file id; there are no public URLs. |
| `MoneyCast` / `Amounts` give `decimal(19,4)` strings. | Credit limits and ledger amounts use them. No floats, no stored exchange rates. |
| Audit and stock tables are append-only through model guards plus MySQL triggers. | `supplier_status_history`, `supplier_terms` and `supplier_ledger_entries` use the same mechanism. |
| `EnforceIdempotency` middleware exists. | Create endpoints (supplier, contact, document, terms, bank account) are idempotent. |
| `PermissionRegistry` and `erp:sync-permissions`. | 21 `suppliers.*` permissions are registered by the module; Admin gets them on sync, other roles only by explicit assignment (section 8). |

## 2. Module layout

```
app/Modules/Suppliers/
  Actions/    SaveSupplier, ChangeSupplierStatus, ChangeSupplierTerms, ManageSupplierContacts,
              ManageSupplierDocuments, ManageSupplierBankAccounts, UpdateSupplierAccount
  Services/   SupplierCodeAllocator, SupplierTermsResolver, SupplierDirectory, SupplierAccounts,
              SupplierLedger (the only writer of ledger entries), SupplierBalances, SupplierStatusLog,
              SupplierListing, SupplierReports
  Data/       SupplierData, SupplierTermsData
  Enums/      SupplierStatus, SupplierType, PaymentTermsType, PaymentMethod, SupplierDocumentType,
              SupplierAccountStatus, LedgerEntryType, LedgerDirection
  Models/     Supplier, SupplierStatusHistory*, SupplierContact, SupplierDocument, SupplierTerms*,
              SupplierBankAccount, SupplierAccount, SupplierLedgerEntry*      (* append-only)
  Policies/   SupplierPolicy
  Http/       controllers, requests, resources, rules, routes.php
  SupplierPermissions.php, SuppliersServiceProvider.php
```

Dependencies: Suppliers uses Organization, System (numbering), Files, Audit and Shared. No other module imports Suppliers. Stage 2.3 will call `SupplierDirectory::findUsable()` and `SupplierLedger::post()`.

## 3. Supplier lifecycle

```
draft -> pending_approval -> approved -> active <-> inactive
              |   ^
              v   |
           rejected (resubmit)
```

| Action | From | To | Permission | Notes |
| --- | --- | --- | --- | --- |
| submit | draft | pending_approval | `suppliers.submit` | Completeness check (below). |
| resubmit | rejected | pending_approval | `suppliers.submit` | Same check. |
| approve | pending_approval | approved | `suppliers.approve` | Creates the supplier account from the current terms currency. |
| reject | pending_approval | rejected | `suppliers.reject` | `reason` mandatory. |
| activate | approved, inactive | active | `suppliers.change_status` | Syncs the account status to open. |
| deactivate | active | inactive | `suppliers.change_status` | `reason` mandatory; account becomes suspended. |

Invalid transitions return `INVALID_STATE_TRANSITION` (422). Suppliers are never deleted. Every transition writes a `supplier_status_history` row (from, to, reason, actor) and an audit log entry in the same transaction.

**Completeness check at submit:** address line 1, at least one active contact with an email or phone, and current commercial terms. Failures return 422 with the missing items.

**Purchasing rule.** Only an `active` supplier is usable for new purchasing documents: `Supplier::isUsableForPurchasing()` and `SupplierDirectory::usable()/findUsable()` (error `SUPPLIER_NOT_USABLE`). Approved-but-not-yet-activated, inactive, rejected, draft and pending suppliers are refused.

**Editing.** Draft and rejected suppliers need `suppliers.update`. A pending supplier is locked for review (`SUPPLIER_LOCKED_FOR_REVIEW`). Approved, active and inactive suppliers need `suppliers.update_approved`. Code, status and approver are never editable through the profile endpoint.

## 4. Data

All tables carry `organization_id`, a public `ulid`, timestamps, and `created_by`/`updated_by` where relevant.

- **suppliers**: `code` unique per organisation; `(organization_id, country_code, business_registration_number)` unique (null allowed; foreign numbers are not forced into a national format); type, contact and address columns, `country_code` (ISO 3166 alpha-2), status columns (`status`, `status_reason`, `submitted_at/by`, `approved_at/by`).
- **supplier_status_history** (append-only): the approval history.
- **supplier_contacts**: name, designation, department, email, mobile, office phone, WhatsApp, `is_primary`, `is_active`. A generated column `active_primary_supplier_id` with a unique index allows exactly one active primary contact per supplier; changing the primary contact runs in one transaction under a supplier lock.
- **supplier_documents**: links a `file_record` to a supplier with a type, title, optional expiry date. A generated `active_file_record_id` with a unique index stops one file being attached twice. Removal is soft (`removed_at/by/reason`, reason mandatory); the file is kept.
- **supplier_terms** (append-only, effective-dated): payment terms type, `currency_code` (ISO 4217, validated with `brick/money`), credit period, `credit_limit decimal(19,4)` (CHECK >= 0), payment due days, default payment method, instructions, delivery terms, conditions, internal remarks, `change_reason`, `effective_from`. The terms in force on a date are the row with the latest `effective_from` on or before that date (`SupplierTermsResolver`). Past dates are refused (`TERMS_BACKDATED`). Future-dated rows are shown as scheduled. A later purchasing document should store the `supplier_terms` id it used, so history never rewrites a past order.
- **supplier_bank_accounts**: account name, bank, branch, SWIFT, currency, notes; `account_number` and `iban` are encrypted at rest (Laravel `encrypted` cast); `account_number_last4` supports masked display. A generated `active_default_supplier_id` with a unique index allows one default account.
- **supplier_accounts**: one per supplier; `account_reference` (the supplier code), `currency_code`, status pending / open / suspended, `internal_notes`. No balance column exists.
- **supplier_ledger_entries** (append-only, triggers): `entry_type`, `direction` (debit/credit), `amount decimal(19,4)` with CHECK > 0, `currency_code`, `entry_date`, source type/id/reference, `reverses_entry_id`. Unique `(organization_id, source_type, source_id, entry_type)` stops a source being posted twice; `reverses_entry_id` is unique, so an entry is reversed at most once.

## 5. Contacts, documents, terms, bank details

- Contacts: add, edit, make primary, deactivate and reactivate. An inactive contact cannot be primary (`CONTACT_INACTIVE`); deactivating the primary contact clears the primary flag, so the supplier then has no primary until another contact is chosen. The first active contact becomes primary automatically.
- Documents: types business registration, tax registration, agreement, bank confirmation, product catalogue, price list, other. Upload through `POST /files` with category `supplier_document`, then attach by file id. Downloads stream through the API, check `suppliers.view_documents`, and write an `activity_events` row. `bank_confirmation` documents and removed documents return 404 to callers without `suppliers.view_bank_details` / manage rights.
- Terms: see section 4. Changing terms of an approved supplier needs a reason. Terms are locked while the supplier is pending approval. The account currency follows the terms currency until the account has entries, then it is locked (`SupplierAccounts::changeCurrency`).
- Bank details: viewing needs `suppliers.view_bank_details`, changing needs `suppliers.manage_bank_details`. The full account number is returned only to holders of the view permission; everyone else, and every audit record, sees the masked value (`••••1234`). Bank numbers are never written to logs.

## 6. Supplier account and payables foundation

The account exists so Stage 2.3 can post to it. Nothing posts yet.

- `SupplierLedger` is the only class that writes `supplier_ledger_entries`. `post()` and `reverse()` refuse an entry type that is not listed in `config('erp.suppliers.ledger.enabled_entry_types')` (env `SUPPLIER_LEDGER_ENTRY_TYPES`, default empty). Stage 2.3 enables `purchase_invoice`, `payment`, `credit_note` and `supplier_return` when those documents exist. There is no endpoint that creates, edits or deletes an entry or a balance.
- Rules enforced on post: source required; the same source and type cannot post twice (`LEDGER_DUPLICATE_SOURCE`, 409); currency must equal the account currency; the account must be open (`SUPPLIER_ACCOUNT_NOT_OPEN`); a suspended account refuses new liabilities (`SUPPLIER_ACCOUNT_SUSPENDED`) but still accepts payments, credit notes and reversals; a reversal posts the opposite direction once.
- The balance is calculated from entries (credits minus debits, positive = owed to the supplier). `GET /suppliers/{id}/account/balance` returns `available: false`, null amounts and an explanation while no entry type is enabled and no entry exists. The screens show "not available", never zero.
- Opening balances are deliberately **not** implemented (section 12).

## 7. Search, filters and reports

`SupplierListing` is the single definition used by the list and every report, so a report total always matches the filtered list (ADR-035).

- Search: code, name, registration numbers, contact person, email, phone, city.
- Filters: `code`, `name`, `supplier_type`, `country_code`, `city`, `status`, `is_active`, `registration_number`, `locality` (local / foreign relative to the organisation country), `created_from/to`, `updated_from/to`; with `suppliers.view_terms` also `currency`, `payment_terms` and `credit`. Using a terms filter without that permission returns 403.
- Sort: `name`, `code`, `supplier_type`, `country_code`, `status`, `created_at`, `updated_at`.
- Reports (`suppliers.view_reports`): summary, by status, type by country, and the listing with `meta.totals`. Counts only; no monetary totals exist at this stage. The credit-supplier count is `null` without `suppliers.view_terms`.

## 8. Permissions

| Permission | Allows |
| --- | --- |
| `suppliers.view` | List and open suppliers (basic profile). Required for every supplier sub-resource. |
| `suppliers.create` | Register a supplier (draft). |
| `suppliers.update` | Edit draft and rejected suppliers. |
| `suppliers.update_approved` | Edit approved, active and inactive suppliers. |
| `suppliers.submit` | Submit and resubmit for approval. |
| `suppliers.approve` / `suppliers.reject` | Approve / reject. |
| `suppliers.change_status` | Activate and deactivate. |
| `suppliers.view_contacts` / `manage_contacts` | See / change contacts. |
| `suppliers.view_documents` / `manage_documents` | See and download / attach and remove documents. |
| `suppliers.view_terms` / `manage_terms` | See terms, credit filters and credit counts / change terms. |
| `suppliers.view_bank_details` / `manage_bank_details` | See full bank details / change them. |
| `suppliers.view_accounts` / `manage_accounts` | See the account / edit its internal notes. |
| `suppliers.view_balances` | See balance and statement. |
| `suppliers.view_transactions` | See ledger entries. |
| `suppliers.view_reports` | Supplier reports and the dashboard statistics. |

**How administrators assign them.** The migration and `erp:sync-permissions` create the permissions; the Admin role is synced to the full catalogue. Existing non-admin roles receive nothing automatically. An administrator grants them in *Roles & permissions* (the new "suppliers" group). The seeder gives only `suppliers.view`, `view_contacts` and `view_reports` to the Manager role when that role is first created, which does not affect roles that already exist.

Approval is not maker-checker: the submitter and the approver may be the same person if they hold both permissions (open decision 1).

## 9. API

All endpoints are under `/api/v1/suppliers`, authenticated, with the standard envelope. Records of another organisation return 404. Full contract: [api/openapi.json](api/openapi.json) and [API_STANDARDS.md](API_STANDARDS.md).

## 10. Audit

Audited with actor, correlation id, old and new values (changed attributes only): supplier created and updated; every status transition with reason; contact created, updated, primary changed, deactivated and activated; document attached and removed; terms changed; bank account created, updated, default changed, deactivated and activated (masked numbers only); account created, status changed and notes updated. Reads of documents write `activity_events`. The history endpoint hides event groups the caller has no permission to see (for example bank events without `view_bank_details`).

## 11. Concurrency

- Supplier code allocation: `ensureSeries()` inserts the numbering row before the transaction (`insertOrIgnore`), then `DocumentNumberGenerator` locks it inside the transaction. Inserting the row inside the transaction deadlocked under concurrent first use (MySQL 1213), found by the multi-process test; `SaveSupplier::create` also retries deadlocks (`attempts: 3`).
- Primary contact and default bank account changes lock the supplier row and are protected by unique generated-column indexes.
- Status transitions lock the supplier row and re-check the state, so two approvers cannot both approve.
- `SupplierConcurrencyTest` (group `concurrency`) runs real OS processes against the test database.

## 12. Open business decisions

1. **Maker-checker.** Approver may equal submitter. Recommendation: enforce `SELF_APPROVAL` like stock adjustments once the business has two people for it.
2. **"Local" supplier** means the supplier country equals the organisation country; a local supplier must be in that country and a foreign one must not.
3. **Account creation time.** The account is created at approval (not at registration), in the terms currency.
4. **Suspended account rule.** New liabilities are blocked, payments and reversals allowed.
5. **Registration number** is optional and unique per country when present.
6. **Credit counts and filters** need `suppliers.view_terms`.
7. **Opening balances** are not implemented: they need an approved accounting design (who may enter them, against which contra account, and when). Until then an account has no opening entry type enabled.
8. **Branch scoping.** Suppliers are organisation-wide; branch-bound users see all suppliers.
9. **Malware scanning** of supplier documents is the same open hardening task as for other uploads.

## 13. Running it on an existing database

Migrations and seeders have **not** been run on the development database by this delivery. To install:

```
cd backend
php artisan migrate --pretend      # review first
php artisan migrate                # applies pending Stage 2.1 and 2.2 migrations
php artisan erp:sync-permissions   # registers suppliers.* and syncs Admin
```

`2026_12_21_000200_add_supplier_document_sequence` backfills the `supplier_reference` series for every existing organisation. It never overwrites an existing row. With `AUDIT_DB_TRIGGERS=true` the migration creates three immutability triggers; the same `SUPER` / `log_bin_trust_function_creators` note as for the audit triggers applies (see [SECURITY.md](SECURITY.md)).

## 14. Future integration

- **Stage 2.3 (purchase orders and receipts):** call `SupplierDirectory::findUsable()` when creating a document; store the `supplier_terms` id; no ledger posting yet.
- **Stage 2.4 (supplier invoices and payments):** enable the ledger entry types in config and post through `SupplierLedger::post()` with the invoice or payment as source; outstanding invoices on the balance endpoint then become available.
- **Stage 2.5 (imports and landed cost):** foreign-currency invoices post in the account currency; exchange rates belong to that stage, not here.

## 15. Screens

`/suppliers` (dashboard counts), `/suppliers/list`, `/suppliers/create`, `/suppliers/[id]` (tabs Overview, Contacts, Documents, Commercial terms, Supplier account, Transaction history, Audit history with approval history; bank accounts appear on Overview for holders of `view_bank_details`), `/suppliers/[id]/edit`, `/suppliers/[id]/account`. Tabs and buttons appear only with the matching permission; the API enforces everything again.
