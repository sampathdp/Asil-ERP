import { defineConfig, devices } from "@playwright/test";

/**
 * End-to-end tests run the real frontend against a real API.
 * Prerequisites: the Laravel API on http://localhost:8000 with seeded demo
 * users (local/testing only) and E2E_ADMIN_EMAIL / E2E_ADMIN_PASSWORD set in
 * the environment. Credentials are never stored in the repository.
 */
export default defineConfig({
  testDir: "./tests/e2e",
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? "github" : "list",
  use: {
    baseURL: process.env.E2E_BASE_URL ?? "http://localhost:3000",
    trace: "retain-on-failure",
  },
  projects: [{ name: "chromium", use: { ...devices["Desktop Chrome"] } }],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : {
        command: "pnpm start --port 3000",
        url: "http://localhost:3000/login",
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
      },
});
