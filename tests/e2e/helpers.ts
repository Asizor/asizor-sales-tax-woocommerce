import { readFileSync } from "node:fs";
import { join } from "node:path";
import { expect, type Page } from "@playwright/test";
import type { RequestUtils } from "@wordpress/e2e-test-utils-playwright";

const here = __dirname;

export const CLASSIC_CHECKOUT_SLUG = "classic-checkout";
export const SKUS: Record<string, { name: string; price: string }> = {
  "asizor-widget": { name: "Widget", price: "100.00" },
  "asizor-gadget": { name: "Gadget", price: "50.00" },
};
export const SHIPPING = 10;
export const MOCK = () => process.env.MOCK_API_URL as string;

export const DENVER = { address: "1437 Bannock St", city: "Denver", state: "CO", zip: "80202" };
export const TIMEOUT_ZIP = "99999";

/** A recorded mock API fixture (the same file the mock server serves). */
export function fixture(name: string): any {
  return JSON.parse(readFileSync(join(here, "..", "mock-api", "fixtures", `${name}.json`), "utf8"));
}

/** Tax per jurisdiction name across lines and shipping, in cents. */
export function taxByName(answer: any): Record<string, number> {
  const out: Record<string, number> = {};
  for (const part of [...answer.lines, ...(answer.shipping ? [answer.shipping] : [])]) {
    for (const c of part.components) out[c.name] = (out[c.name] ?? 0) + Math.round(Number(c.tax) * 100);
  }
  return out;
}

export const cents = (v: string | number) => Math.round(Number(v) * 100);

/** WooCommerce REST v3 through the logged-in admin's nonce. */
export function wcRest(requestUtils: RequestUtils) {
  return (method: string, path: string, data?: unknown) =>
    requestUtils.rest({ method: method as any, path: `/wc/v3${path}`, data: data as any });
}

export async function mockCalls(): Promise<Array<{ method: string; path: string; body: any }>> {
  const res = await fetch(`${MOCK()}/__calls`);
  return res.json();
}

export async function resetMock(mode: string | null = null) {
  await fetch(`${MOCK()}/__calls`, { method: "DELETE" });
  await fetch(`${MOCK()}/__mode`, { method: "POST", body: JSON.stringify({ mode }) });
}

/** Clears the mock's log and failure mode, and the site's cached answers, incident and test connection. */
export async function freshStart(requestUtils: RequestUtils) {
  await resetMock();
  await requestUtils.request.get("/?asizor_test_reset=1"); // tests/mu-plugins/asizor-test-config.php
}

export async function productIds(requestUtils: RequestUtils): Promise<number[]> {
  const wc = wcRest(requestUtils);
  const ids: number[] = [];
  for (const sku of Object.keys(SKUS)) ids.push((await wc("GET", `/products?sku=${sku}`))[0].id);
  return ids;
}

/** Empties the cart, then adds the fixture's two products. */
export async function fillCart(page: Page, requestUtils: RequestUtils) {
  await page.goto("/?asizor_empty_cart=1"); // tests/mu-plugins/asizor-test-config.php
  for (const id of await productIds(requestUtils)) {
    await page.goto(`/?add-to-cart=${id}`);
  }
}

/** How long the last Place order click took to reach the thank-you page. */
export const timing = { placeMs: 0 };

/** Fills the classic checkout for an address and places a Cash on delivery order. Returns the order id. */
export async function placeClassicOrder(
  page: Page,
  address = DENVER,
  onReview?: (page: Page) => Promise<void>,
): Promise<number> {
  await page.goto(`/${CLASSIC_CHECKOUT_SLUG}/`);
  const set = async (field: string, value: string) => page.locator(`#billing_${field}`).fill(value);
  await set("first_name", "Test");
  await set("last_name", "Buyer");
  await set("address_1", address.address);
  await set("city", address.city);
  await page.locator("#billing_state").selectOption(address.state, { force: true });
  await set("postcode", address.zip);
  await set("phone", "3035550100");
  await set("email", "buyer@example.com");
  await page.locator("#billing_postcode").dispatchEvent("change");
  await waitForClassicReview(page);
  await page.locator("#payment_method_cod").check({ force: true });
  await waitForClassicReview(page);
  if (onReview) await onReview(page);
  const clicked = Date.now();
  await page.locator("#place_order").click();
  await page.waitForURL(/order-received\/(\d+)/, { timeout: 30_000 });
  timing.placeMs = Date.now() - clicked;
  return Number(page.url().match(/order-received\/(\d+)/)![1]);
}

/** The classic checkout's order review refresh (blockUI overlay) has finished. */
export async function waitForClassicReview(page: Page) {
  await page.waitForLoadState("networkidle");
  await expect(page.locator(".woocommerce-checkout-review-order-table .blockUI")).toHaveCount(0);
}

/** Opens an order's admin edit screen (HPOS page, else the legacy post screen). */
export async function openOrderAdmin(page: Page, id: number) {
  await page.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);
  if ((await page.locator("#order_data").count()) === 0) {
    await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
  }
  await expect(page.locator("#order_data")).toBeVisible();
}

/** Tax lines on a saved order (REST): label -> cents. */
export async function orderTaxLines(requestUtils: RequestUtils, id: number): Promise<Record<string, number>> {
  const order = await wcRest(requestUtils)("GET", `/orders/${id}`);
  const out: Record<string, number> = {};
  for (const t of order.tax_lines) out[t.label] = cents(t.tax_total) + cents(t.shipping_tax_total);
  return out;
}

/** Polls the mock until a call matches, running WP-Cron so Action Scheduler works its queue. */
export async function waitForCall(page: Page, match: (c: { method: string; path: string }) => boolean, ms = 90_000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const hit = (await mockCalls()).find(match);
    if (hit) return hit;
    await page.request.get("/wp-cron.php?doing_wp_cron");
    await page.waitForTimeout(2_000);
  }
  throw new Error("expected mock call never arrived");
}
