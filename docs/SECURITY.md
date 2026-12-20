# Security

This document describes the controls in the foundation and the rules every module must follow. Report a suspected vulnerability privately to the system owner; do not open a public issue.

## Principles

1. **The API decides.** The web app hides what a user cannot do, but every request is authenticated, authorised and validated again by the API.
2. **Least privilege.** Users get roles; roles get only the permissions they need. Nobody can grant a permission they do not hold.
3. **No secrets in the repository or the browser.** `.env` files are ignored by git; tokens are never stored in `localStorage`/`sessionStorage`.
4. **Everything important leaves a trace.** Changes are written to an append-only audit log in the same transaction as the change.
5. **Private by default.** Uploaded documents are never publicly reachable.

## Authentication

| Control | Implementation |
| --- | --- |
| Mechanism | Laravel Sanctum SPA authentication: an encrypted, `HttpOnly`, `SameSite=Lax` session cookie (`Secure` in production) plus CSRF protection (`XSRF-TOKEN` cookie echoed in `X-XSRF-TOKEN`). Only origins in `SANCTUM_STATEFUL_DOMAINS` get stateful sessions; CORS allows only `CORS_ALLOWED_ORIGINS` with credentials. |
| Password hashing | Argon2id (`memory 64 MB, time 4, threads 1`). Hashes are rehashed on login when parameters change. |
| Password policy | 12–128 characters, upper and lower case letters, a number; in production also checked against known breaches (`uncompromised()`, k-anonymity API). The same rules are mirrored in the UI for feedback only. |
| Brute force | Per account+IP lockout after 5 failures for 15 minutes (`AUTH_MAX_LOGIN_ATTEMPTS`, `AUTH_LOCKOUT_SECONDS`), plus 10 requests/minute per IP on all public auth endpoints. |
| Account enumeration | Login returns the same message and timing for unknown email and wrong password (a dummy hash is checked for unknown emails). A deactivated account is reported (`403 ACCOUNT_INACTIVE`) only after the correct password. Forgot-password always returns the same message. |
| Session fixation | The session id is regenerated on login; logout invalidates the session and rotates the CSRF token. |
| Session invalidation | Password change and reset sign out all other sessions and revoke API tokens. Deactivating a user deletes their sessions and tokens; the `active` middleware also rejects any request from an inactive user. Users can list their sessions and sign out individual devices. Session handles shown to users are HMACs, never raw session ids. |
| Temporary passwords | Users created by an administrator must change the password at first sign-in; until then the `password.changed` middleware allows only `me`, `logout` and the password change. |
| Password reset | Laravel broker tokens (hashed, single use, 60-minute expiry, one request per minute per account). The link points to the web app (`FRONTEND_URL/reset-password`). |
| Remember me | Not offered (shared counter computers). Session lifetime 120 minutes of inactivity. |
| API tokens | Reserved for future mobile/integration clients; expire after 30 days (`SANCTUM_TOKEN_EXPIRATION_MINUTES`), pruned daily. |
| Event log | `authentication_events` records successful and failed logins, lockouts, blocked inactive accounts, logout, reset requests/completions, password changes and session revocations with IP, user agent and correlation id. |

There are no default production passwords. The first Super Admin is created with `php artisan erp:create-super-admin`, which prompts for the password. Demo users are seeded only when `APP_ENV` is `local` or `testing`.

## Authorisation

- Permissions are declared in code per module (`IdentityPermissions`, `OrganizationPermissions`, ...) and synchronised into the database with `php artisan erp:sync-permissions`.
- Routes use `can:<permission>` middleware or `Gate::authorize()` with a policy. Policies also enforce **organisation scope**: a user can never read or change a record of another organisation, even with the right permission.
- **Super Admin / Owner** passes permission checks through `Gate::before`, but only for registered permission names, so policy scope checks still apply.
- **Privilege escalation guard** (`PrivilegeGuard`):
  - a user can grant only permissions they hold, and assign only roles whose permissions they hold;
  - only a Super Admin can assign the Super Admin role or edit/deactivate a Super Admin;
  - the last active Super Admin cannot be deactivated or lose the role (checked under a row lock);
  - users cannot deactivate themselves or remove their own administrative access.
- System roles cannot be deleted; the Super Admin role cannot be edited. A role assigned to users cannot be deleted.

Default roles: Super Admin / Owner (everything), Admin (all permissions except managing Super Admins), Manager (read access to users, roles, organisation, settings and audit, files incl. sensitive), Cashier, Sales Representative and Business Partner (dashboard and limited file access, ready for their business modules).

## Input validation and output

- Every write goes through a FormRequest with explicit rules; unknown list filters/sorts are rejected (`422`), not ignored.
- Mass assignment: models list `#[Fillable]` attributes; security-relevant columns (`status`, `password`, `organization_id`, `must_change_password`) are set explicitly by actions.
- Eloquent strict mode in non-production catches lazy loading and silently dropped attributes.
- API resources whitelist output fields. Internal ids, file paths, password hashes and tokens never appear in responses.
- Errors never include stack traces unless `APP_DEBUG=true` (never in production). Every error carries a `correlation_id` that matches the server log line.

## Files

- Stored on the private disk (`storage/app/private`, not web-served); the generated path contains no user input.
- Type is detected from the file **content** (finfo), not the name or the browser's claim. Allowed: PDF, JPEG, PNG, WebP. Maximum 10 MB (`FILES_MAX_SIZE_KB`). The stored extension comes from the detected type.
- Original names are sanitised and used only for display and the download name.
- SHA-256 checksum stored for integrity checks.
- Categories `identity_document` (NIC), `business_registration`, `payment_slip` and `financial_document` are **sensitive**: downloading needs `files.view_sensitive` in addition to `files.view`, and the uploader's organisation.
- Downloads go through the API (`GET /api/v1/files/{id}/download`) with `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, a sandboxing CSP, and `Content-Disposition: attachment`. Every download is recorded in `activity_events`.
- Uploads are rate limited (20/minute) and idempotent.
- Recommended for production: malware scanning before a file becomes downloadable (ClamAV via a queued job) - see the roadmap.

## Stock ledger integrity

- `stock_postings` and `stock_movements` are append-only: the models refuse updates and deletes, and MySQL triggers (`trg_stock_postings_no_update/no_delete`, `trg_stock_movements_no_update/no_delete`, same `AUDIT_DB_TRIGGERS` switch and fallback SQL as the audit log) refuse them in the database. Corrections are reversal postings.
- CHECK constraints refuse negative balances, negative cost pools, negative movement values and movements that are both in and out.
- A document can be posted once (`uq_stock_postings_source`) and reversed once (`uq_stock_postings_reverses`), independently of idempotency keys.
- Stock adjustments use maker-checker: the creator cannot approve (`SELF_APPROVAL`).
- Inventory authorisation is enforced by policies on every endpoint, including branch scoping for branch-bound users (out-of-scope records return 404) and cost hiding without `inventory.view_costs`.
- `erp:inventory-reconcile` runs daily and logs an error when balances or cost pools differ from the ledger.

## Supplier data protection

- Bank account numbers and IBANs are encrypted at rest (Laravel `encrypted` cast) and hidden from serialisation; responses carry a masked value unless the caller has `suppliers.view_bank_details`. Audit records and logs contain masked values only.
- Supplier documents use the sensitive `supplier_document` category: private storage, authorised and logged downloads, no public URLs. Bank confirmation documents follow the bank-details permission.
- `supplier_status_history`, `supplier_terms` and `supplier_ledger_entries` are append-only (model guards, MySQL triggers under the same `AUDIT_DB_TRIGGERS` switch). There is no endpoint that writes a balance or a ledger entry; the ledger writer refuses every entry type until purchasing enables it by configuration.
- Credit limits, credit filters and credit counts need `suppliers.view_terms`; balances need `suppliers.view_balances`. New supplier permissions are not granted to existing roles automatically.

## Audit log immutability

- Actions write `audit_logs` explicitly inside their transaction, so a change and its audit record commit or roll back together. Old/new values contain only the changed attributes; password and token fields are redacted.
- The `AuditLog` and `ActivityEvent` models throw on update and delete.
- MySQL triggers reject `UPDATE` and `DELETE` on both tables for every database user, including raw SQL. Tests verify this.
- With binary logging enabled, creating triggers requires `SUPER` or `log_bin_trust_function_creators=1` during the migration. The local development user in this workspace was granted `SUPER` for that reason; **do not grant `SUPER` to the production application user**. In production either enable `log_bin_trust_function_creators` for the migration window, or set `AUDIT_DB_TRIGGERS=false` and have a DBA install `backend/database/sql/audit_immutability.sql`. Turning triggers off without installing them is an explicit, documented choice, never a silent fallback.
- The production application database user should have only `SELECT, INSERT, UPDATE, DELETE` (see `deploy/mysql/create-database.sql`).

## Transport and headers

- HTTPS only in production (nginx redirect, HSTS one year with subdomains, `Secure` cookies).
- API responses: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera, microphone, geolocation, payment off), `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'`, no `X-Powered-By` (also set `expose_php = Off`).
- Web app: CSP limiting scripts to self, `connect-src` to the API origin, `frame-ancestors 'none'`, plus the same header set; `poweredByHeader: false`.
- Trusted proxies come from `TRUSTED_PROXIES` so client IPs in logs and rate limits are correct behind nginx/load balancers.

## Abuse protection and idempotency

- Rate limits: 120 requests/minute per user (or IP) on the API, 10/minute per IP on auth endpoints, 20/minute uploads, 60/minute health readiness.
- Create requests accept `Idempotency-Key`; a retry with the same key and body returns the stored response, a different body with the same key is rejected. Prevents double-created users, and later double invoices/payments.

## Logging and monitoring

- Every request has a correlation id (`X-Request-Id`), included in logs, audit records, authentication events and error responses.
- Production logs as JSON lines (`LOG_STACK=json`) for shipping to a log platform. Sensitive request fields (`password`, `current_password`, `password_confirmation`) are never flashed or logged.
- Health: `/up` (framework), `/api/v1/health/live` (process), `/api/v1/health/ready` (database and cache; reports only up/down).
- Monitor: 5xx rate, `login_failed`/`login_locked_out` spikes in `authentication_events`, queue failures (`failed_jobs`), backup job output.

## Secrets management

- Development: `.env` files only on the developer's machine. Generated local credentials (DB password, demo password, `APP_KEY`) live only in `backend/.env`.
- Production: environment provided by the server (file with mode `600` owned by the deploy user, or a secret manager). Rotate `APP_KEY` only with a plan: it encrypts sessions.
- Never paste production data or secrets into tickets, logs or chat.

## Data protection

- Personal data (names, phone numbers, NIC images, salary documents later) is visible only to roles that need it; sensitive files need an extra permission and every access is logged.
- Backups are encrypted at rest on the backup target and restricted to administrators (`scripts/backup-database.sh` writes with `umask 077`).
- Retention periods for logs, authentication events and documents must be agreed with the business and implemented as scheduled pruning before go-live.

## Dependency hygiene

- Run `composer audit` and `pnpm audit --prod` in CI and before every release.
- Add packages only with a clear need; record significant additions in [DECISIONS.md](DECISIONS.md).

## Purchasing (Stage 2.3)

Maker-checker applies to every purchasing approval, with no override. Posting, reversing, allocating and viewing bank details are separate permissions. Payment bank account and cheque numbers are encrypted at rest and masked without `supplier_payments.view_bank_details`; audit records carry masked values. Prices and financial reports need `purchasing.view_prices` and `purchasing_reports.view_financials`. Purchasing permissions are granted to Admin only; other roles must be assigned explicitly.

## Imports (Stage 2.4)

Shipments are scoped by organisation and by the user's warehouses (destination warehouse). Prices, charges and landed-cost figures need the financial permissions; reports hide money columns without `import_reports.view_financials`. Exchange rates, shipments and landed-cost calculations use maker-checker with no override. Approved exchange rates, postings and history rows cannot be edited or deleted (model guards; postings and history are append-only). Documents use private storage with audited downloads and keep removed documents in the history.

## Sales and customer returns (Stages 2.6 and 2.7)

- Documents outside the user's organisation, warehouses or representative scope return 404.
- Maker-checker: approval by someone other than the creator or submitter; posting a return by someone other than the inspector.
- Prices, costs and report money are removed from responses without the matching permission.
- Price and credit overrides need their own permission and a stored reason; both are audited.
- Stock is written only through `StockLedger`; double posting is blocked by unique posting keys and row locks.
- New permissions are granted to Admin only. Other roles must be assigned them deliberately.

## Accounts receivable (Stage 2.8)

- The ledger is append-only (model guard and database triggers); corrections are reversals.
- Maker-checker: credit notes are posted by someone other than the issuer; adjustments are approved by someone other than the creator; a representative cannot verify their own collection.
- Unverified bank transfers and uncleared cheques are never treated as cash.
- Cash and transfers need separate verify permissions. Discrepancies need their own approval permission.
- Every state change stores a reason where required and is audited. Account numbers are shown masked.
- Reports and records follow organisation, branch and representative scope; out-of-scope records return 404.
- New permissions are granted to Admin only.
