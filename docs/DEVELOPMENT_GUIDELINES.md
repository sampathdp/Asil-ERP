# Development guidelines

Read [ARCHITECTURE.md](ARCHITECTURE.md) first. These rules keep the codebase consistent as modules are added.

## Non-negotiables

- No business logic in controllers. Controllers authorise, call one action, return a resource.
- No floating-point money. Use `Brick\Money\Money`, `MoneyCast` and `DECIMAL(19,4)`.
- No internal ids in the API. Use the ULID (`HasPublicUlid`).
- No authorisation decisions in the frontend that the API does not repeat.
- No tokens in browser storage. No secrets or generated credentials in git.
- No default production passwords; demo data only for `local`/`testing`.
- Never disable a test, a lint rule or a static-analysis rule to make a build pass. Fix the cause, or document a narrowly scoped exception in [DECISIONS.md](DECISIONS.md).
- Never claim something works without running it. Report test results as they are.
- No new package without a reason written in the pull request (and in DECISIONS.md if it is architectural).
- No placeholder modules or empty screens for future features.

## Adding a backend module

1. Create `app/Modules/<Name>/` with the standard folders (`Actions`, `Enums`, `Http/{Controllers,Requests,Resources}`, `Models`, `Policies`).
2. Add `<Name>Permissions` with constants and `definitions()` and register them from `<Name>ServiceProvider::boot()` via `PermissionRegistry`.
3. Register the provider in `bootstrap/providers.php` and require `Http/routes.php` from `routes/api_v1.php`.
4. Add the morph alias of every model that is audited or polymorphic in `AppServiceProvider` (the morph map is enforced).
5. Migrations: one file per module change, explicit FK/index names, `down()` that works.
6. Run `php artisan erp:sync-permissions` and update default role assignments in `RolesAndPermissionsSeeder` if needed.
7. Respect the dependency direction. Depend on `Shared\Contracts` instead of another module's models where possible.

## Writing an action

```php
final class ApproveQuotation
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Quotation $quotation, OrganizationMember $actor): Quotation   // illustrative: no Sales module yet
    {
        return DB::transaction(function () use ($quotation, $actor) {
            $quotation = Quotation::query()->lockForUpdate()->findOrFail($quotation->id);
            $quotation->status->assertCanTransitionTo(QuotationStatus::Approved); // throws InvalidStateTransition
            $quotation->status = QuotationStatus::Approved;
            $quotation->approved_by = $actor->getAuthIdentifier();
            $quotation->save();

            $this->audit->recordUpdate('quotation.approved', 'sales', $quotation);

            return $quotation;
        });
    }
}
```

- Lock the rows whose invariants you protect, re-read them inside the transaction.
- Business rule failures: `throw new BusinessRuleViolation($message, 'UPPER_SNAKE_CODE', $fieldErrors)`.
- Audit inside the transaction. Event names are `<entity>.<past_tense_verb>`.
- Status enums implement `TransitionsState` and use `EnforcesTransitions`; call `assertCanTransitionTo()` before changing status.
- Document numbers: `DocumentNumberGenerator::next($organization, DocumentType::X)` inside the same transaction.
- Dispatch jobs inside the transaction only with `afterCommit` (the default here).

## HTTP layer

- One FormRequest per write endpoint. Rules are explicit; use `Rule::enum`, `Rule::unique(...)->where('organization_id', ...)`.
- Authorise with route `can:` middleware for plain permission checks and `Gate::authorize('ability', $model)` when the policy needs the record.
- Lists use `ListQuery` with explicit `searchable`, `filters` and `sorts` allow-lists.
- Return `XResource::make()` or `XResource::collection()`; add `->withMessage()` on mutations. Annotate resources with PHPDoc where Scramble cannot infer the type.
- Do not return Eloquent models or arrays of models directly.

## Testing

- Feature tests hit the HTTP API against MySQL (`auto_diag_erp_test`), with the foundation seeded. Use `TestCase` helpers: `userWithRole()`, `userWithPermissions()`, `organization()`.
- Every endpoint gets: success, validation failure, unauthenticated (`401`), missing permission (`403`), other-organisation record (`404`), and each business rule.
- Concurrency-sensitive code gets a multi-process test (see `DocumentNumberConcurrencyTest`).
- Unit tests for pure logic (casts, enums, state machines, formatters).
- Frontend: Vitest + Testing Library for logic and components (`tests/unit`), Playwright for user journeys against a running API (`tests/e2e`). Query elements by role and label, as a user would.
- Gates before every push: `scripts/dev-check.sh`.

## Code style

- PHP: Laravel Pint (`composer lint` / `composer format`), Larastan level 6 (`composer analyse`). `declare(strict_types=1)` is not used (Laravel convention); types are declared on every parameter, property and return.
- TypeScript: `strict`, ESLint (Next.js + React Compiler rules). No `any`; prefer generated API types.
- Names say what things are: `ManageUsers`, `SaveBranch`, `DocumentNumberGenerator`. Comments explain why, not what.
- Line endings LF (`.gitattributes`, `.editorconfig`).

## Frontend conventions

- A route's `page.tsx` is a server component exporting `metadata`; the interactive view is a client component next to it.
- Data fetching with TanStack Query; query keys start with the resource (`["users", "list", params]`) so mutations can invalidate by prefix.
- Forms with react-hook-form + Zod; call `applyApiErrors` in `catch` to show API validation messages on fields.
- Create forms pass a per-dialog `Idempotency-Key`.
- Wrap pages in `RequirePermission` and hide actions the user cannot perform; never rely on that for security.
- Use the design-system components and theme tokens (`bg-surface`, `text-muted`, `bg-primary`...), not raw colours.
- Accessibility: every control has a label (`Field`), dialogs use the native `<dialog>`, icon-only buttons have `aria-label`, status changes are announced (`role="alert"`/`role="status"`).

## Git workflow

- `main` is always releasable. Work on short-lived branches, merge by pull request with review.
- Conventional commit subjects (`feat(identity): ...`, `fix(files): ...`).
- A pull request that changes the API includes the regenerated `docs/api/openapi.json` and `frontend/src/lib/api/schema.ts`.
- A pull request that changes the schema includes the migration and an update to [DATABASE_DESIGN.md](DATABASE_DESIGN.md).
