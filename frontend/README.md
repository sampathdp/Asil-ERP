# Auto Diag ERP - web app (Next.js)

Admin and operations UI for the Auto Diag Solution ERP. It talks to the Laravel API with Sanctum session cookies; see the repository root [README](../README.md) for setup.

```bash
pnpm dev          # http://localhost:3000 (API on NEXT_PUBLIC_API_URL)
pnpm typecheck    # route types + tsc
pnpm lint
pnpm test         # Vitest unit/component tests
pnpm test:e2e     # Playwright; needs the API running and E2E_ADMIN_EMAIL / E2E_ADMIN_PASSWORD
pnpm gen:api      # regenerate src/lib/api/schema.ts from ../docs/api/openapi.json
pnpm build
```

Structure: `src/app/(auth)` sign-in flows, `src/app/(app)` authenticated screens, `src/components/ui` design system, `src/lib` API client, auth context, hooks and form helpers. Conventions: [../docs/DEVELOPMENT_GUIDELINES.md](../docs/DEVELOPMENT_GUIDELINES.md).
