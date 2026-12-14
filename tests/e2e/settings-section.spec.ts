import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import { fixture, freshStart, resetMock, mockCalls, DENVER, cents } from "./helpers";

const SECTION = "/wp-admin/admin.php?page=wc-settings&tab=tax&section=asizor";

// WooCommerce > Settings > Tax > Asizor: opens, saves, runs a test order and disconnects, and WooCommerce
// never raises its "changes you made may not be saved" prompt on the way.
test.describe("Asizor Tax settings section", () => {
  test.beforeEach(async ({ requestUtils }) => freshStart(requestUtils));

  test.afterAll(async ({ requestUtils }) => {
    // Re-seed the test connection for any later run against the same site.
    await requestUtils.request.get("/?asizor_test_reset=1");
  });

  test("open, save, test order, disconnect: no unsaved-changes prompt", async ({ page }) => {
    const prompts: string[] = [];
    // WooCommerce's prompt is a beforeunload dialog; Playwright surfaces it (the clicks give the page the
    // user activation Chromium requires). Accept it so the run continues, then fail on the record.
    page.on("dialog", async (dialog) => {
      prompts.push(`${dialog.type()}: ${dialog.message()}`);
      await dialog.accept();
    });

    await page.goto(SECTION);
    await expect(page.locator("ul.subsubsub")).toContainText("Asizor");
    await expect(page.locator(".asizor-settings")).toBeVisible();

    // Save: collecting states and ship-from go to PUT /v1/store/settings.
    await page.locator("#asizor_collecting_states").selectOption(["CO"], { force: true });
    await page.locator("#asizor_ship_from_line1").fill(DENVER.address);
    await page.locator("#asizor_ship_from_city").fill(DENVER.city);
    await page.locator("#asizor_ship_from_state").selectOption(DENVER.state);
    await page.locator("#asizor_ship_from_postal_code").fill(DENVER.zip);
    await page.getByRole("button", { name: "Save changes" }).click();
    await page.waitForURL(/asizor_notice=saved/);
    await expect(page.locator(".asizor-settings")).toContainText("Settings saved.");
    const put = (await mockCalls()).find((c) => c.method === "PUT" && c.path === "/v1/store/settings");
    expect(put?.body.collecting_states).toEqual(["CO"]);

    // Test order: one 100.00 item to Denver, shown line by line.
    await page.locator("#asizor_test_line1").fill(DENVER.address);
    await page.locator("#asizor_test_city").fill(DENVER.city);
    await page.locator("#asizor_test_state").selectOption(DENVER.state);
    await page.locator("#asizor_test_postal_code").fill(DENVER.zip);
    await page.locator("#asizor_test_amount").fill("100.00");
    await page.getByRole("button", { name: "Calculate" }).click();
    await page.waitForLoadState("networkidle");
    const line = fixture("cart-denver").lines.find((l: any) => cents(l.amount) === 10_000);
    const result = page.locator(".asizor-test-result");
    for (const c of line.components) await expect(result).toContainText(c.name);

    // Disconnect.
    await page.getByRole("button", { name: "Disconnect" }).click();
    await page.waitForURL(/asizor_notice=disconnected/);
    await expect(page.locator(".asizor-settings")).toContainText("Disconnected.");
    expect((await mockCalls()).some((c) => c.method === "DELETE" && c.path === "/v1/store/connection")).toBe(true);

    expect(prompts).toEqual([]);
  });
});
