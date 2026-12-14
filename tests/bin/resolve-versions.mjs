#!/usr/bin/env node
// Resolves the WordPress and WooCommerce versions the compatibility suite runs against, at job start,
// from api.wordpress.org (never hard-coded). Prints JSON:
//
//   {
//     "wp":  {"current": "7.2", "previous": "7.1.5", "beta": null | "7.3-RC1-66100"},
//     "woo": {"current": "11.3.2", "previous": "11.2.4", "beta": null | "11.4.0-rc.1"},
//     "zips": {"wp": {"<version>": "<zip url>"}, "woo": {"<version>": "<zip url>"}},
//     "matrix": [{"wp": "...", "woo": "...", "wp_zip": "...", "woo_zip": "...", "label": "..."}]
//   }
//
// previous = newest release of the previous minor branch. beta = the newest beta/RC newer than current
// (WordPress: the development nightly while it is a beta or RC, never an alpha), else null and the
// matrix skips it. `matrix` is every resolved WordPress x WooCommerce pair.

const WP_API = "https://api.wordpress.org/core/version-check/1.7/";
const WOO_API =
  "https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=woocommerce&request[fields][versions]=1";

async function json(url) {
  const res = await fetch(url, { headers: { Accept: "application/json" } });
  if (!res.ok) throw new Error(`${url}: HTTP ${res.status}`);
  return res.json();
}

// Numeric parts of a version's release (before any -beta/-RC suffix): "11.3.2" -> [11, 3, 2].
export const parts = (v) =>
  String(v)
    .split("-")[0]
    .split(".")
    .map((n) => Number.parseInt(n, 10) || 0);

export function compare(a, b) {
  const x = parts(a);
  const y = parts(b);
  for (let i = 0; i < Math.max(x.length, y.length); i++) {
    const d = (x[i] || 0) - (y[i] || 0);
    if (d !== 0) return d;
  }
  return 0;
}

const branch = (v) => parts(v).slice(0, 2).join(".");
const isStable = (v) => /^\d+(\.\d+)*$/.test(v);
const isPre = (v) => /-(beta|rc)[.-]?\d+/i.test(v);

// Newest stable version on the minor branch just below `current`'s.
export function previousMinor(current, versions) {
  const mine = branch(current);
  const older = versions.filter((v) => isStable(v) && compare(branch(v), mine) < 0);
  older.sort(compare);
  return older.at(-1) || null;
}

// Newest beta/RC whose release is newer than `current`.
export function newestPre(current, versions) {
  const pre = versions.filter((v) => isPre(v) && compare(v, current) > 0);
  pre.sort((a, b) => compare(a, b) || (a.toLowerCase() < b.toLowerCase() ? -1 : 1));
  return pre.at(-1) || null;
}

export async function resolve() {
  const [stable, dev, woo] = await Promise.all([json(WP_API), json(`${WP_API}?channel=development`), json(WOO_API)]);

  const wpCurrent = stable.offers.find((o) => o.response === "upgrade" || o.response === "latest").version;
  const wpVersions = stable.offers.map((o) => o.version);
  const wpZips = Object.fromEntries(
    stable.offers.map((o) => [o.version, `https://wordpress.org/wordpress-${o.version}.zip`]),
  );
  const nightly = dev.offers.find((o) => o.response === "development");
  const wpBeta = nightly && isPre(nightly.version) && compare(nightly.version, wpCurrent) > 0 ? nightly.version : null;
  if (wpBeta) wpZips[wpBeta] = nightly.download;

  const wooVersions = Object.keys(woo.versions).filter((v) => v !== "trunk");
  const wooZips = Object.fromEntries(wooVersions.map((v) => [v, woo.versions[v]]));

  const wp = { current: wpCurrent, previous: previousMinor(wpCurrent, wpVersions), beta: wpBeta };
  const wooOut = { current: woo.version, previous: previousMinor(woo.version, wooVersions), beta: newestPre(woo.version, wooVersions) };

  const matrix = [];
  for (const [wpKind, wpV] of Object.entries(wp)) {
    for (const [wooKind, wooV] of Object.entries(wooOut)) {
      if (!wpV || !wooV) continue;
      matrix.push({
        label: `wp-${wpKind}-${wpV}_woo-${wooKind}-${wooV}`,
        wp: wpV,
        woo: wooV,
        wp_zip: wpZips[wpV],
        woo_zip: wooZips[wooV],
      });
    }
  }
  const pick = (kinds, all) => Object.fromEntries(Object.values(kinds).filter(Boolean).map((v) => [v, all[v]]));
  return { wp, woo: wooOut, zips: { wp: pick(wp, wpZips), woo: pick(wooOut, wooZips) }, matrix };
}

export const PHP = ["7.4", "8.3", "8.5"];
export const HPOS = ["on", "off"];

// Job cells for compat.yml. Nightly: every WordPress x WooCommerce pair x PHP x HPOS. Pull requests,
// tags and release calls: latest WordPress + latest WooCommerce, PHP 8.3, HPOS on, plus Plugin Check.
export function cells(out, nightly) {
  if (!nightly) return [{ ...out.matrix[0], php: "8.3", hpos: "on", plugin_check: true }];
  return out.matrix.flatMap((c) => PHP.flatMap((php) => HPOS.map((hpos) => ({ ...c, php, hpos, plugin_check: false }))));
}

// --matrix prints only `matrix`; --cells nightly prints the nightly cells (any other value: the PR cell).
if (process.argv[1] && import.meta.url === new URL(`file://${process.argv[1]}`).href) {
  const out = await resolve();
  const at = process.argv.indexOf("--cells");
  if (at > 0) {
    process.stdout.write(JSON.stringify(cells(out, process.argv[at + 1] === "nightly")));
  } else if (process.argv.includes("--matrix")) {
    process.stdout.write(JSON.stringify(out.matrix));
  } else {
    process.stdout.write(`${JSON.stringify(out, null, 2)}\n`);
  }
}
