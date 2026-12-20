import { test, expect } from "@wordpress/e2e-test-utils-playwright";
import {
  fixture,
  taxByName,
  fillCart,
  placeClassicOrder,
  openOrderAdmin,
  orderTaxLines,
  freshStart,
  resetMock,
  waitForCall,
  cents,
} from "./helpers";

// Admin order screen: a partial refund returns the right tax, and the admin Recalculate re-applies Asizor
// (WooCommerce's native recalculation never matches the plugin's rate rows and would zero the tax).
test.describe("admin order", () => {
  test.beforeEach(async ({ requestUtils }) => freshStart(requestUtils));

  test("a partial refund of one line refunds that line's tax and reaches the ledger", async ({ page, requestUtils }) => {
    const widget = fixture("cart-denver").lines.find((l: any) => cents(l.amount) === 10_000);

    await fillCart(page, requestUtils);
    const id = await placeClassicOrder(page);
    await openOrderAdmin(page, id);

    page.on("dialog", (dialog) => dialog.accept());
    await page.locator("button.refund-items").click();
    const row = page.locator("#order_line_items tr.item", { hasText: "Widget" });
    await row.locator("input.refund_order_item_qty").fill("1");
    await row.locator("input.refund_order_item_qty").dispatchEvent("change");
    // Wait for WooCommerce's refund AJAX call itself: networkidle can settle before it starts on a slow host.
    const refunded = page.waitForResponse(
      (r) => r.url().includes("admin-ajax.php") && (r.request().postData() ?? "").includes("woocommerce_refund_line_items"),
    );
    await page.locator("button.do-manual-refund").click();
    expect((await refunded).ok()).toBe(true);

    const refunds = await requestUtils.rest({ path: `/wc/v3/orders/${id}/refunds` });
    expect(refunds).toHaveLength(1);
    const refund = await requestUtils.rest({ path: `/wc/v3/orders/${id}/refunds/${refunds[0].id}` });
    const refundedTax = refund.line_items
      .flatMap((item: any) => item.taxes)
      .reduce((sum: number, t: any) => sum + Math.abs(cents(t.total)), 0);
    expect(refundedTax).toBe(cents(widget.tax));

    // Action Scheduler posts the sale, then the refund under it.
    const call = await waitForCall(page, (c) => c.method === "POST" && c.path === `/v1/transactions/${id}/refunds`);
    expect(cents((call as any).body.tax_amount)).toBe(cents(widget.tax));
  });

  test("Recalculate re-applies Asizor's tax per jurisdiction", async ({ page, requestUtils }) => {
    const expected = taxByName(fixture("cart-denver"));

    await fillCart(page, requestUtils);
    const id = await placeClassicOrder(page);
    // Line items (and the Recalculate button) are editable only on pending or on-hold orders.
    await requestUtils.rest({ method: "PUT", path: `/wc/v3/orders/${id}`, data: { status: "on-hold" } });
    await resetMock();
    await openOrderAdmin(page, id);

    page.on("dialog", (dialog) => dialog.accept());
    await page.locator("button.calculate-action").click();
    await page.waitForLoadState("networkidle");
    await expect(page.locator("#woocommerce-order-items .blockUI")).toHaveCount(0);

    const calls = await waitForCall(page, (c) => c.path === "/v1/tax/sales/cart", 15_000);
    expect(calls).toBeTruthy();
    expect(await orderTaxLines(requestUtils, id)).toEqual(expected);
  });
});
