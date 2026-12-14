// Renders the wordpress.org directory images into .wordpress-org/.
//
//   node tests/screenshots/capture.mjs              # screenshots 1-3 (WordPress Playground + WooCommerce)
//   node tests/screenshots/capture.mjs assets <dir> # icons and banners from the logo SVGs in <dir>
//
// Needs `npm ci` (Playwright and the Playground CLI are dev dependencies) and
// `npx playwright install chromium`. Screenshots need network access to download WordPress and WooCommerce.
//
// Screenshots run against a mock of the Asizor API: an mu-plugin answers every request to the API host
// from the canned responses below, and a blueprint step stores a fake connection. Nothing leaves the
// machine for Asizor, and every figure on screen is an example.
import { spawn } from "node:child_process";
import { mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "@playwright/test";

const PLUGIN = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const OUT = join(PLUGIN, ".wordpress-org");
const PORT = 9417;
const BASE = `http://127.0.0.1:${PORT}`;

// ---- icons and banners ------------------------------------------------------------------------

const INK_DARK = "#0B0D14";
const INK_ON_DARK = "#ECEEF5";

async function renderAssets(logoDir) {
  if (!logoDir) throw new Error("usage: capture.mjs assets <dir with asizor-mark-on-dark.svg and sora .woff2>");
  const mark = readFileSync(join(logoDir, "asizor-mark-on-dark.svg"), "utf8");
  const sora = readFileSync(join(logoDir, "../fonts/sora-latin-700-normal.woff2")).toString("base64");
  const inter = readFileSync(join(logoDir, "../fonts/inter-latin-wght-normal.woff2")).toString("base64");
  const fonts = `@font-face{font-family:Sora;font-weight:700;src:url(data:font/woff2;base64,${sora}) format("woff2")}
    @font-face{font-family:Inter;font-weight:100 900;src:url(data:font/woff2;base64,${inter}) format("woff2")}`;
  // The lockup per the brand rules: mark height 0.79 x font size, gap 0.53 x font size, centred on the text.
  const lockup = (size) =>
    `<div style="display:inline-flex;align-items:center;gap:${0.53 * size}px;font:700 ${size}px/1 Sora;letter-spacing:-0.04em;color:${INK_ON_DARK}">
       <div style="width:${0.79 * size}px;height:${0.79 * size}px">${sized(mark)}</div>asizor</div>`;
  const banner = (w, h, size) =>
    `<div style="width:${w}px;height:${h}px;background:${INK_DARK};display:flex;flex-direction:column;justify-content:center;padding-left:${0.08 * w}px;box-sizing:border-box">
       ${lockup(size)}
       <p style="margin:${0.35 * size}px 0 0;font:500 ${0.34 * size}px/1.3 Inter;color:#A9AEC2">Real-time US sales tax at checkout, worked out from the address.</p></div>`;
  const icon = (px) =>
    `<div style="width:${px}px;height:${px}px;background:${INK_DARK};display:flex;align-items:center;justify-content:center">
       <div style="width:${0.62 * px}px;height:${0.62 * px}px">${sized(mark)}</div></div>`;

  const jobs = [
    ["icon-256x256.png", 256, 256, icon(256)],
    ["icon-128x128.png", 128, 128, icon(128)],
    ["banner-1544x500.png", 1544, 500, banner(1544, 500, 120)],
    ["banner-772x250.png", 772, 250, banner(772, 250, 60)],
  ];
  const browser = await chromium.launch();
  try {
    for (const [file, w, h, body] of jobs) {
      const page = await browser.newPage({ viewport: { width: w, height: h }, deviceScaleFactor: 1 });
      await page.setContent(`<!doctype html><style>${fonts} body{margin:0}</style>${body}`);
      await page.evaluate(() => document.fonts.ready);
      await page.screenshot({ path: join(OUT, file) });
      await page.close();
      console.log(`wrote .wordpress-org/${file}`);
    }
  } finally {
    await browser.close();
  }
}

// The SVG at 100% of its box (the source file carries fixed width/height).
const sized = (svg) => svg.replace(/width="\d+" height="\d+"/, 'width="100%" height="100%"');

// ---- screenshots ------------------------------------------------------------------------------

const STATUS = {
  calculation: { state: "ok", upgrade_url: null },
  collecting_states: ["CO"],
  nexus: {
    as_of: "2026-12-12",
    data_from: "2024-12-14",
    states: [
      verdict("TX", "approaching", 88.4, { measured: "442000.00", threshold: "500000.00" }, "rolling_12_months", "https://comptroller.texas.gov/taxes/permit/remote-sellers.php", "2019-10-01"),
      verdict("CA", "below", 21.0, { measured: "105000.00", threshold: "500000.00" }, "current_or_prior_calendar_year", "https://www.cdtfa.ca.gov/industry/wayfair.htm", "2019-04-25"),
    ],
  },
  filing_url: "https://asizor.com/filing",
  filing_disclosure: "Asizor may earn a referral fee if you sign up through some links on this page.",
  disclaimer: "Informational only; verify with your tax professional",
};

function verdict(state, status, percent, sales, period, url, effective_from) {
  return {
    state,
    status,
    reason: null,
    percent,
    sales: { ...sales, percent },
    transactions: null,
    notify: true,
    window: { from: "2025-12-13", to: "2026-12-12" },
    local_only: false,
    rule: { period, effective_from, source: { url, quote: "Example", fetched_at: "2026-12-01T00:00:00Z" } },
  };
}

const CATEGORIES = {
  data: [
    { id: "clothing", name: "Clothing & Apparel" },
    { id: "grocery", name: "Grocery & Food" },
    { id: "digital_goods", name: "Digital Goods" },
    { id: "saas", name: "Software as a Service (SaaS)" },
  ],
  has_more: false,
};

// An example Denver answer (illustrative figures, not a quote of current rates).
const component = (jurisdiction_id, name, type, rate, tax) => ({ jurisdiction_id, name, type, rate, taxable_amount: "100.00", tax });
const CART = {
  collecting: true,
  lines: [
    {
      id: "test_1",
      components: [
        component("ex-co", "Colorado", "state", "0.029", "2.90"),
        component("ex-denver", "Denver", "city", "0.0481", "4.81"),
        component("ex-rtd", "Regional Transportation District", "special", "0.01", "1.00"),
        component("ex-scfd", "Scientific and Cultural Facilities District", "special", "0.001", "0.10"),
      ],
    },
  ],
  totals: { tax: "8.81" },
  provenance: [{ jurisdiction_id: "ex-co", source: { url: "https://tax.colorado.gov/sales-use-tax-rates-lookup" } }],
  disclaimer: "Example figures. Informational only; verify with your tax professional",
};

// Answers every request to the Asizor API host from the canned bodies; nothing reaches the network.
const MOCK_MU_PLUGIN = `<?php
/* Screenshot mock of the Asizor API (example data only). */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( 0 !== strpos( $url, 'https://api.asizor.com/' ) ) {
		return $pre;
	}
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$bodies = array(
		'/v1/store/status'    => ${phpString(STATUS)},
		'/v1/tax/categories'  => ${phpString(CATEGORIES)},
		'/v1/tax/sales/cart'  => ${phpString(CART)},
	);
	$body = isset( $bodies[ $path ] ) ? $bodies[ $path ] : '{}';
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );
`;

function phpString(value) {
  return `'${JSON.stringify(value).replace(/\\/g, "\\\\").replace(/'/g, "\\'")}'`;
}

const SEED = `<?php
require '/wordpress/wp-load.php';
update_option( 'woocommerce_default_country', 'US:CO' );
update_option( 'woocommerce_store_address', '1550 Wewatta St' );
update_option( 'woocommerce_store_city', 'Denver' );
update_option( 'woocommerce_store_postcode', '80202' );
update_option( 'woocommerce_currency', 'USD' );
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_onboarding_profile', array( 'skipped' => true ) );
update_option( 'woocommerce_task_list_hidden', 'yes' );
update_user_meta( 1, 'show_welcome_panel', 0 );
add_option( 'asizor_connection', array(
	'access_token'  => 'example',
	'refresh_token' => 'example',
	'expires_at'    => time() + YEAR_IN_SECONDS,
	'environment'   => 'production',
	'site_host'     => '127.0.0.1:${PORT}',
	'site_id'       => 'example',
	'connected_at'  => time(),
), '', 'no' );
add_option( 'asizor_settings', array(
	'collecting_states' => array( 'CO' ),
	'ship_from'         => array( 'line1' => '1550 Wewatta St', 'city' => 'Denver', 'state' => 'CO', 'postal_code' => '80202', 'country' => 'US' ),
	'setup'             => array( 'products' => true ),
), '', 'no' );
`;

async function waitForServer(proc) {
  return new Promise((ok, fail) => {
    const timer = setTimeout(() => fail(new Error("Playground did not start within 5 minutes")), 300_000);
    const watch = (chunk) => {
      process.stdout.write(chunk);
      if (String(chunk).includes(`127.0.0.1:${PORT}`) && /ready|running|listening/i.test(String(chunk))) {
        clearTimeout(timer);
        ok();
      }
    };
    proc.stdout.on("data", watch);
    proc.stderr.on("data", (c) => process.stderr.write(c));
    proc.on("exit", (code) => fail(new Error(`Playground exited (${code})`)));
  });
}

async function captureScreenshots() {
  const tmp = mkdtempSync(join(tmpdir(), "asizor-shots-"));
  const mu = join(tmp, "mu-plugins");
  mkdirSync(mu);
  writeFileSync(join(mu, "asizor-screenshot-mock.php"), MOCK_MU_PLUGIN);
  writeFileSync(join(tmp, "seed.php"), SEED);
  writeFileSync(
    join(tmp, "blueprint.json"),
    JSON.stringify({
      preferredVersions: { php: "8.3", wp: "latest" },
      steps: [
        { step: "installPlugin", pluginData: { resource: "wordpress.org/plugins", slug: "woocommerce" }, options: { activate: true } },
        { step: "activatePlugin", pluginPath: "asizor-sales-tax/asizor-sales-tax.php" },
        { step: "runPHP", code: "<?php require '/tmp/seed/seed.php';" },
      ],
    }),
  );

  const server = spawn(
    "npx",
    [
      "wp-playground-cli",
      "server",
      `--port=${PORT}`,
      "--login",
      `--blueprint=${join(tmp, "blueprint.json")}`,
      `--mount=${PLUGIN}:/wordpress/wp-content/plugins/asizor-sales-tax`,
      `--mount=${mu}:/wordpress/wp-content/mu-plugins`,
      `--mount=${tmp}:/tmp/seed`,
    ],
    { cwd: PLUGIN, stdio: ["ignore", "pipe", "pipe"] },
  );
  const browser = await chromium.launch();
  try {
    await waitForServer(server);
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.goto(`${BASE}/wp-admin/`, { waitUntil: "networkidle" });

    // 3: run the test order on the settings page (the mock answers), then capture its result.
    const settings = `${BASE}/wp-admin/admin.php?page=wc-settings&tab=tax&section=asizor`;
    await page.goto(settings, { waitUntil: "networkidle" });
    await page.getByRole("button", { name: "Calculate" }).click();
    await page.waitForSelector(".asizor-test-result");
    await page.locator("#asizor-test-order").scrollIntoViewIfNeeded();
    await page.evaluate(() => window.scrollBy(0, -40));
    await page.screenshot({ path: join(OUT, "screenshot-3.png") });

    // 1: the connected settings section, from the top.
    await page.goto(settings, { waitUntil: "networkidle" });
    await page.screenshot({ path: join(OUT, "screenshot-1.png") });

    // 2: the dashboard widget with the Getting close callout.
    await page.goto(`${BASE}/wp-admin/index.php`, { waitUntil: "networkidle" });
    await page.locator("#asizor_dashboard_widget").screenshot({ path: join(OUT, "screenshot-2.png") });
    console.log("wrote .wordpress-org/screenshot-1.png .. screenshot-3.png");
  } finally {
    await browser.close();
    server.kill();
    rmSync(tmp, { recursive: true, force: true });
  }
}

if (process.argv[2] === "assets") {
  await renderAssets(process.argv[3]);
} else {
  await captureScreenshots();
}
