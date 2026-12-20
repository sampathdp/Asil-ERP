# Stage 2.8: Accounts receivable, customer collections and settlement

Module: `backend/app/Modules/AccountsReceivable`. Frontend: `/accounts-receivable`. Flow: issued invoice, posting to the receivable ledger, customer payment, verification or clearance, allocation to invoices, statement.

## 1. Decisions

| Topic | Decision |
|---|---|
| Ledger | `customer_receivable_entries` is an append-only subledger, one account per customer and currency. Rows are never updated or deleted (model guard plus database triggers). A correction is an opposite `reversal` row that points at the original (ADR-059). |
| Invoice posting | An issued invoice reaches the ledger only through an explicit post action. Posting is idempotent: a second post is refused by a unique source key. Reversal of a posted invoice is refused while any allocation is applied or planned. |
| Credit notes | Posting a credit note is a separate action and must be done by someone other than the user who issued the note. The credit becomes an unallocated credit on the account and can be allocated to open invoices. |
| Cash | Cash reduces the receivable when the cashier verifies it, not when the representative reports it. |
| Bank transfer | A transfer stays `submitted` and is not counted as received until `bank_transfers.verify` confirms it against the bank. Duplicate transfer references are blocked. |
| Cheque | A cheque reduces the receivable only when it clears (ADR-060). Receipt, acceptance and deposit change nothing in the ledger. A dishonoured cheque never reduces it, and a cheque dishonoured after clearing is reversed through the ledger. |
| Collections | A representative records a collection. A cashier verifies it and enters the amount actually received. A difference creates a discrepancy that needs `customer_collections.approve_discrepancy`. A representative cannot verify their own collection. |
| Allocation | `planned` (reserves invoice balance) then `applied` (settled) then `released`. Strategies `oldest_due_first` and `oldest_invoice_first`, or explicit lines. Over-allocation of a payment or an invoice is refused. Partial and multi-invoice allocation are supported (ADR-061). |
| Adjustments | Debit and credit adjustments need a reason and approval by someone other than the creator. |
| General ledger | There is no general ledger. `Contracts\ReceivablesJournal` is bound to a null implementation and every ledger row carries `gl_status = pending`. No account codes or mappings are invented (ADR-062). |
| Credit control | `Shared\Contracts\CustomerReceivables` is now bound to the real balance (ledger balance, never below zero). Sales order submission therefore refuses an order that would exceed the credit limit when the balance is included (ADR-063). |
| Currency | Each account keeps the invoice currency. A posting in another currency is refused. No exchange rate is invented. |
| Money | Decimal strings and BigDecimal. No float arithmetic. |
| Lock order | payment, cheque, receivable account, then invoice receivables in ascending id. Used by every action that touches more than one of them. |

## 2. Lifecycles

Payment: `draft` to `submitted` to `verified` or `rejected`. A cheque payment goes `submitted` to `pending_clearance` (accepted by the cashier) to `verified` (cleared). `verified` to `reversed` with a reason.

Cheque: `received`, `deposited`, `cleared` or `dishonoured`; `cancelled` and `reversed` are terminal.

Invoice receivable: `open`, `partially_paid`, `paid`, `overdue` (derived from due date), `reversed`.

## 3. API

`/api/v1/accounts-receivable/...` (48 routes): `dashboard`, `customers`, `customers/{id}/{transactions,entries,invoices,statement,ageing}`, `pending-invoices`, `invoices/{id}/{post,reverse}`, `credit-notes`, `credit-postings`, `adjustments`, `payments` with `submit`, `verify`, `reject`, `reverse`, `allocations`, `eligible-invoices`, `receipt`, `bank-transfers`, `collections`, `discrepancies`, `cheques` with `deposit`, `clear`, `dishonour`, and `reports/{name}`. Mutating posts that move money take an `Idempotency-Key`. The generated contract is [api/openapi.json](api/openapi.json).

## 4. Permissions

About 37 permissions in ten groups: `receivables`, `customer_payments`, `bank_transfers`, `payment_allocations`, `customer_cheques`, `customer_credit_postings`, `customer_adjustments`, `customer_collections`, `customer_statements`, `receivable_reports`. They are registered and granted to Admin only. Proposed role assignment, for the owner to decide:

| Role | Proposed |
|---|---|
| Admin | All (automatic). |
| Manager | `receivables.view*`, `receivables.post_invoices`, `customer_credit_postings.*` except reverse, `payment_allocations.*`, `customer_adjustments.approve`, `customer_collections.approve_discrepancy`, `customer_statements.*`, `receivable_reports.*`. |
| Cashier | `customer_payments.view/create/submit/verify_cash`, `bank_transfers.view/verify`, `customer_cheques.*` except dishonour approval, `payment_allocations.allocate`, `customer_collections.verify`, `customer_statements.view`. |
| Sales Representative | `customer_payments.view/create/submit` and `customer_collections.view/submit`, limited to their own customers by scope. |

Nothing is assigned automatically.

## 5. Database

Migration `2026_12_26_000100_create_accounts_receivable_tables`: `customer_receivable_accounts`, `customer_receivable_entries` (append-only triggers), `customer_invoice_receivables`, `customer_payments`, `customer_payment_events`, `customer_cheques`, `customer_credit_postings`, `customer_allocations`, `customer_adjustments`, `customer_collection_discrepancies`, `customer_receipt_prints`. Check constraints keep amounts non-negative and allocated within total. Virtual unique keys block a duplicate transfer reference and a second active cheque with the same number and bank. Applied to the test database only.

## 6. Frontend

`/accounts-receivable`: dashboard, customer accounts and detail, payments (create, detail with verify, reject, reverse, allocate, reverse allocation), bank transfers, collections, cheques (deposit, clear, dishonour), statement (browser print), printable receipt (print is logged, void for reversed payments), and the report viewer for all named reports.

## 7. Reports

24 named reports through `reports/{name}`: receivables summary, outstanding invoices, ageing, overdue balances, credit-limit utilisation, payments by date, customer, representative and method, cash, bank transfer and cheque collections, pending cheque clearance, dishonoured cheques, pending bank verification, unallocated payments, customer advances, allocation history, credit-note summary, unallocated credits, collection performance, daily collection summary, collection discrepancies, customer adjustments. All follow organisation, branch and representative scope.

## 8. Phase B: financial design proposal (needs accounting approval)

These are proposals only. Nothing below is implemented.

- Journal on invoice posting: debit receivables control, credit sales and tax. On verified receipt: debit cash or bank, credit receivables control. Cheques: a cheques-in-hand account until clearance. Account codes must come from the chart of accounts once it exists.
- Write-off and bad debt: needs a write-off account, an approval limit and tax treatment.
- Advance refund and credit-note refund: needs a bank or cash account master and a payout approval flow.
- Exchange gain and loss on multi-currency settlement: needs rates and accounts.
- Tax on credit notes: not recalculated here.

## 9. Limitations and deferred

- No general ledger postings (`gl_status` stays `pending`).
- No write-off, bad-debt provision, advance refund, or bank and cash account master.
- No server-side PDF; statements and receipts use browser printing.
- Foreign-currency revaluation is not done.
- Aged ageing "other balance" is the ledger balance minus invoice outstanding (advances, credits and adjustments).
- Not run on the development database. Migrations are pending there and need the owner's authorisation.

## 10. Verification

See the final report of the stage. Backend tests are in `backend/tests/Feature/AccountsReceivable` (posting, payment flow, collections and reports, real-process concurrency). Frontend: `frontend/tests/unit/accounts-receivable.test.ts`.
