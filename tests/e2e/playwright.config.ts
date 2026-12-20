import { defineConfig, devices } from "@playwright/test";
import { join } from "node:path";

// WP_BASE_URL: the WordPress under test (the wp-env development site by default, or a Playground server).
// MOCK_API_URL: the mock Asizor API as seen from this runner (tests read its /__calls log).
const here = __dirname;
process.env.WP_BASE_URL ??= "http://localhost:8888";
process.env.MOCK_API_URL ??= "http://127.0.0.1:8787";
process.env.STORAGE_STATE_PATH ??= join(here, "..", "..", "test-results", "storage-states", "admin.json");

export default defineConfig({
  testDir: here,
  outputDir: join(here, "..", "..", "test-results", "e2e"),
  globalSetup: join(here, "global-setup.ts"),
  // One WordPress, shared orders and settings: run serially.
  workers: 1,
  fullyParallel: false,
  retries: process.env.CI ? 1 : 0,
  timeout: 90_000,
  expect: { timeout: 15_000 },
  reporter: process.env.CI ? [["github"], ["list"]] : "list",
  use: {
    baseURL: process.env.WP_BASE_URL,
    storageState: process.env.STORAGE_STATE_PATH,
    trace: "retain-on-failure",
    screenshot: "only-on-failure",
  },
  projects: [{ name: "chromium", use: { ...devices["Desktop Chrome"] } }],
});
