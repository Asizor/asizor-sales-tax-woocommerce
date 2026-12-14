import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import {
  fixture,
  taxByName,
  fillCart,
  placeClassicOrder,
  orderTaxLines,
  freshStart,
  resetMock,
  mockCalls,
  SHIPPING,
  cents,
  DENVER,
} from "./helpers";

// Classic (shortcode) checkout shows Asizor's tax per jurisdiction and saves one tax item per jurisdiction.
test.describe("classic checkout", () => {
  test.beforeEach(async ({ requestUtils }) => freshStart(requestUtils));

  test("shows the mock API's tax per jurisdiction and saves it on the order", async ({ page, requestUtils }) => {
    const answer = fixture("cart-denver");
    const expected = taxByName(answer);

    await fillCart(page, requestUtils);
    const id = await placeClassicOrder(page, DENVER, async (review) => {
      // Order review (itemized tax display): every jurisdiction label with its amount.
      const table = review.locator(".woocommerce-checkout-review-order-table");
      for (const [name, amount] of Object.entries(expected)) {
        const row = table.locator("tr.tax-rate", { hasText: name });
        await expect(row).toContainText((amount / 100).toFixed(2));
      }
      await expect(table.locator("tr.order-total")).toContainText((150 + SHIPPING + Number(answer.totals.tax)).toFixed(2));
    });

    const calls = (await mockCalls()).filter((c) => c.path === "/v1/tax/sales/cart");
    expect(calls.length).toBeGreaterThan(0);
    expect(calls.at(-1)!.body.address.postal_code).toBe("80202");

    // The saved order: one tax item per jurisdiction, totals from the fixture.
    expect(await orderTaxLines(requestUtils, id)).toEqual(expected);
    const order = await requestUtils.rest({ path: `/wc/v3/orders/${id}` });
    expect(cents(order.total_tax)).toBe(cents(answer.totals.tax));
    expect(cents(order.total)).toBe(15_000 + SHIPPING * 100 + cents(answer.totals.tax));
  });
});
