# Auto Diag ERP - API (Laravel)

Versioned REST API (`/api/v1`) for the Auto Diag Solution ERP. Setup, commands and architecture are documented at the repository root:

- [../README.md](../README.md) - local setup and quality gates
- [../docs/ARCHITECTURE.md](../docs/ARCHITECTURE.md) - modules in `app/Modules`
- [../docs/API_STANDARDS.md](../docs/API_STANDARDS.md) - envelope, errors, lists, idempotency

Common commands:

```bash
composer lint        # Pint
composer analyse     # Larastan
php artisan test     # PHPUnit (MySQL test database)
php artisan erp:sync-permissions
php artisan erp:create-super-admin
php artisan scramble:export --path=../docs/api/openapi.json
```
