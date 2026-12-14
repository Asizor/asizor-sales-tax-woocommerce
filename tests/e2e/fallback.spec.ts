import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import { fillCart, placeClassicOrder, orderTaxLines, openOrderAdmin, freshStart, resetMock, wcRest, timing, TIMEOUT_ZIP, DENVER } from "./helpers";

const NOTE = "Tax not calculated by Asizor";

// When Asizor does not answer in time, checkout never blocks: it falls back (here to the store's own rate,
// else $0) and marks the order.
test.describe("fallback", () => {
  let rateId: number | null = null;

  test.beforeEach(async ({ requestUtils }) => freshStart(requestUtils));

  test.afterEach(async ({ requestUtils }) => {
    if (rateId) await wcRest(requestUtils)("DELETE", `/taxes/${rateId}?force=true`);
    rateId = null;
  });

  test("a timeout completes checkout within 10 s with $0 tax and the fallback note", async ({ page, requestUtils }) => {
    await fillCart(page, requestUtils);
    const id = await placeClassicOrder(page, { ...DENVER, zip: TIMEOUT_ZIP });
    // The checkout request waits out the 2 s timeout once, then falls back: the order completes within 10 s.
    expect(timing.placeMs).toBeLessThan(10_000);

    const order = await requestUtils.rest({ path: `/wc/v3/orders/${id}` });
    expect(Number(order.total_tax)).toBe(0);

    await openOrderAdmin(page, id);
    await expect(page.locator("#woocommerce-order-notes")).toContainText(NOTE);
  });

  test("with a store rate configured, the store rate applies", async ({ page, requestUtils }) => {
    const rate = await wcRest(requestUtils)("POST", "/taxes", {
      country: "US",
      state: "CO",
      rate: "2.9000",
      name: "Store CO",
      shipping: false,
    });
    rateId = rate.id;

    await fillCart(page, requestUtils);
    const id = await placeClassicOrder(page, { ...DENVER, zip: TIMEOUT_ZIP });
    expect(await orderTaxLines(requestUtils, id)).toEqual({ "Store CO": 435 });

    await openOrderAdmin(page, id);
    await expect(page.locator("#woocommerce-order-notes")).toContainText(NOTE);
  });
});
