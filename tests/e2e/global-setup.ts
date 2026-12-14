import { request, type FullConfig } from "@playwright/test";
import { RequestUtils } from "@wordpress/e2e-test-utils-playwright";
import { SKUS, CLASSIC_CHECKOUT_SLUG, wcRest } from "./helpers";

// Store setup shared by every spec: taxes on, a US flat-rate zone (10.00), Cash on delivery, the fixture's
// two products (100.00 and 50.00) and a classic (shortcode) checkout page. Idempotent per environment.
export default async function globalSetup(config: FullConfig) {
  const { baseURL, storageState } = config.projects[0].use;
  const requestContext = await request.newContext({ baseURL });
  const requestUtils = new RequestUtils(requestContext, { storageStatePath: storageState as string, baseURL });
  await requestUtils.setupRest();

  const wc = wcRest(requestUtils);
  for (const [id, value] of Object.entries({
    woocommerce_calc_taxes: "yes",
    woocommerce_default_country: "US:CO",
    woocommerce_currency: "USD",
    woocommerce_prices_include_tax: "no",
    woocommerce_tax_total_display: "itemized",
  })) {
    const group = id.includes("tax") && id !== "woocommerce_calc_taxes" ? "tax" : "general";
    await wc("PUT", `/settings/${group}/${id}`, { value });
  }
  await wc("PUT", "/payment_gateways/cod", { enabled: true });

  const zones = await wc("GET", "/shipping/zones");
  for (const zone of zones.filter((z: any) => z.name === "Asizor e2e US")) {
    await wc("DELETE", `/shipping/zones/${zone.id}`, { force: true });
  }
  const zone = await wc("POST", "/shipping/zones", { name: "Asizor e2e US" });
  await wc("PUT", `/shipping/zones/${zone.id}/locations`, [{ code: "US", type: "country" }]);
  await wc("POST", `/shipping/zones/${zone.id}/methods`, { method_id: "flat_rate", settings: { cost: "10.00" } });

  for (const [sku, { name, price }] of Object.entries(SKUS)) {
    const found = await wc("GET", `/products?sku=${sku}`);
    if (found.length === 0) {
      await wc("POST", "/products", { name, sku, regular_price: price, type: "simple", status: "publish" });
    }
  }

  const pages = await requestUtils.rest({ path: "/wp/v2/pages", params: { slug: CLASSIC_CHECKOUT_SLUG, status: "any" } });
  if (pages.length === 0) {
    await requestUtils.rest({
      method: "POST",
      path: "/wp/v2/pages",
      data: { title: "Classic checkout", slug: CLASSIC_CHECKOUT_SLUG, status: "publish", content: "[woocommerce_checkout]" },
    });
  }
  await requestContext.dispose();
}
