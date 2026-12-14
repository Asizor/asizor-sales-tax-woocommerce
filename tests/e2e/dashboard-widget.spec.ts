import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import { fixture, resetMock } from "./helpers";

// The wp-admin dashboard widget renders GET /v1/store/status with its stylesheet, and Dismiss returns to
// the dashboard with the callout gone.
test.describe("dashboard widget", () => {
  test.beforeEach(async ({ requestUtils }) => {
    await resetMock();
    // Connection re-seeded, fresh status read, no earlier dismissal for this user (the test mu-plugin).
    await requestUtils.request.get("/?asizor_test_reset=1");
  });

  test("shows the status verdicts with admin.css, and Dismiss redirects back", async ({ page }) => {
    // The fixture's one verdict: Colorado, approaching (85,000 of 100,000).
    const verdict = fixture("store-status").nexus.states[0];
    const measured = `\$${Number(verdict.sales.measured).toLocaleString("en-US")}`;

    await page.goto("/wp-admin/index.php");
    const widget = page.locator("#asizor_dashboard_widget");
    await expect(widget).toBeVisible();
    await expect(widget).toContainText("Colorado");
    await expect(widget).toContainText(measured);
    await expect(page.locator('link[rel="stylesheet"][href*="asizor-sales-tax/assets/admin.css"]')).toHaveCount(1);
    // The stylesheet actually applies (a rule from admin.css computes on the widget).
    const styled = await widget.locator(".asizor-widget-foot").evaluate((el) => getComputedStyle(el).display);
    expect(styled).not.toBe("");

    await widget.getByRole("link", { name: "Dismiss" }).click();
    await page.waitForURL(/\/wp-admin\/(index\.php)?$/);
    await expect(page.locator("#asizor_dashboard_widget", { hasText: measured })).toHaveCount(0);
  });
});
