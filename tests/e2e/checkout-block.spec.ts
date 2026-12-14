import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import type { Page } from "@playwright/test";
import { fixture, taxByName, fillCart, orderTaxLines, freshStart, resetMock, SHIPPING, cents, DENVER } from "./helpers";

async function fillState(page: Page, id: string, code: string, name: string) {
  const field = page.locator(`#${id}`);
  if ((await field.evaluate((el) => el.tagName)) === "SELECT") {
    await field.selectOption(code);
  } else {
    await field.fill(name); // older combobox
    await page.getByRole("option", { name }).first().click();
  }
}

// Checkout block (Store API). The Store API recalculates the draft order natively after copying the cart;
// the saved order must still carry Asizor's tax per jurisdiction.
test.describe("block checkout", () => {
  test.beforeEach(async ({ requestUtils }) => freshStart(requestUtils));

  test("shows the mock API's tax and the saved order keeps one tax item per jurisdiction", async ({
    page,
    requestUtils,
  }) => {
    const answer = fixture("cart-denver");
    const expected = taxByName(answer);

    await fillCart(page, requestUtils);
    await page.goto("/checkout/");
    await expect(page.locator(".wp-block-woocommerce-checkout")).toBeVisible();

    // A returning customer sees the saved address as a card: open it for editing.
    const edit = page.locator(".wc-block-components-address-card__edit").first();
    if (await edit.isVisible().catch(() => false)) await edit.click();

    const email = page.locator("#email");
    if (await email.isVisible()) await email.fill("buyer@example.com");
    await page.locator("#shipping-first_name").fill("Test");
    await page.locator("#shipping-last_name").fill("Buyer");
    await page.locator("#shipping-address_1").fill(DENVER.address);
    await page.locator("#shipping-city").fill(DENVER.city);
    await fillState(page, "shipping-state", DENVER.state, "Colorado");
    await page.locator("#shipping-postcode").fill(DENVER.zip);
    const phone = page.locator("#shipping-phone");
    if (await phone.isVisible()) await phone.fill("3035550100");
    await page.locator("#shipping-postcode").blur();

    const total = (15_000 + SHIPPING * 100 + cents(answer.totals.tax)) / 100;
    await expect(page.locator(".wc-block-components-totals-footer-item")).toContainText(total.toFixed(2), {
      timeout: 30_000,
    });
    // Itemized taxes in the order summary: every jurisdiction with its amount.
    const summary = page.locator(".wp-block-woocommerce-checkout-order-summary-block");
    for (const [name, amount] of Object.entries(expected)) {
      await expect(summary.locator(".wc-block-components-totals-item", { hasText: name })).toContainText(
        (amount / 100).toFixed(2),
      );
    }

    await page.getByLabel(/cash on delivery/i).check({ force: true });
    await page.getByRole("button", { name: /place order/i }).click();
    await page.waitForURL(/order-received\/(\d+)/, { timeout: 30_000 });
    const id = Number(page.url().match(/order-received\/(\d+)/)![1]);

    expect(await orderTaxLines(requestUtils, id)).toEqual(expected);
    const order = await requestUtils.rest({ path: `/wc/v3/orders/${id}` });
    expect(cents(order.total_tax)).toBe(cents(answer.totals.tax));
  });
});
