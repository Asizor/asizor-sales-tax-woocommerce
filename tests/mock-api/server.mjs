#!/usr/bin/env node
// Static Asizor API stub for the end-to-end and compatibility suites. No dependencies.
//
//   node tests/mock-api/server.mjs            # listens on 0.0.0.0:8787 (MOCK_PORT overrides)
//
// Responses are the recorded fixtures in ./fixtures, which a contract test in the service repository
// generates from the real endpoints and validates against the published OpenAPI document.
//
// POST /v1/tax/sales/cart   fixture by destination ZIP: 80202 -> cart-denver, 80904 -> cart-range.
//                           ZIP 99999 sleeps 3 s (the plugin's checkout timeout is 2 s).
//                           Header X-Mock-Mode (or the mode set with POST /__mode): timeout | 500 | 429-quota.
//                           Request line ids are written onto the fixture lines matched by amount.
// POST /v1/transactions, POST /v1/transactions/:id/refunds   201, echoes the body
// PATCH /v1/transactions/:id                                200, echoes the body
// GET /v1/store/status      fixture store-status
// PUT /v1/store/settings    200, echoes the body
// DELETE /v1/store/connection  204
// GET /__calls              every call received so far (method, path, body); DELETE /__calls clears it
// POST /__mode {"mode": "timeout"|"500"|"429-quota"|null}   sticky failure mode for browser-driven tests
import { createServer } from "node:http";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const dir = join(dirname(fileURLToPath(import.meta.url)), "fixtures");
const fixture = (name) => JSON.parse(readFileSync(join(dir, `${name}.json`), "utf8"));
const byZip = { "80202": "cart-denver", "80904": "cart-range" };
const TIMEOUT_ZIP = "99999";

let calls = [];
let stickyMode = null;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function send(res, status, body, headers = {}) {
  const payload = body === undefined ? "" : JSON.stringify(body);
  res.writeHead(status, { "Content-Type": "application/json", "Asizor-Environment": "production", ...headers });
  res.end(payload);
}

function error(res, status, code, message, extra = {}) {
  send(res, status, { error: { code, message, ...extra } });
}

const cents = (n) => Math.round(Number(n) * 100);

// The fixture with the request's line ids. Lines are matched by amount, so the cart must hold lines with
// the fixture's amounts (a subset is fine: the totals are re-summed); anything else is a test setup error
// and answers 422 loudly.
export function cartAnswer(name, request) {
  const answer = fixture(name);
  const pool = [...answer.lines];
  const lines = [];
  for (const line of request.lines || []) {
    const at = pool.findIndex((l) => cents(l.amount) === cents(line.amount));
    if (at < 0) return null;
    lines.push({ ...pool.splice(at, 1)[0], id: line.id });
  }
  if (lines.length === 0) return null;
  answer.lines = lines;
  if (request.shipping_amount === undefined || request.shipping_amount === null) {
    answer.shipping = null;
  } else if (!answer.shipping || cents(answer.shipping.amount) !== cents(request.shipping_amount)) {
    return null;
  }
  const parts = answer.shipping ? [...lines, answer.shipping] : lines;
  const sum = (pick) => parts.reduce((total, p) => total + cents(pick(p)), 0) / 100;
  answer.totals.taxable_amount = sum((p) => p.taxable_amount);
  answer.totals.tax = sum((p) => p.tax);
  if (answer.totals.tax_range) {
    answer.totals.tax_range = {
      min: sum((p) => (p.tax_range ? p.tax_range.min : p.tax)),
      max: sum((p) => (p.tax_range ? p.tax_range.max : p.tax)),
    };
  }
  return answer;
}

async function cart(req, res, body) {
  const mode = req.headers["x-mock-mode"] || stickyMode;
  const zip = String(body?.address?.postal_code || "").slice(0, 5);
  if (mode === "timeout" || zip === TIMEOUT_ZIP) {
    await sleep(3000);
  }
  if (mode === "500") return error(res, 500, "internal_error", "Mock server error.");
  if (mode === "429-quota") {
    return error(res, 429, "quota_reached", "Monthly order quota reached.", {
      upgrade_url: "https://app.asizor.com/billing",
    });
  }
  const name = byZip[zip] || (zip === TIMEOUT_ZIP ? "cart-denver" : null);
  if (!name) return error(res, 400, "invalid_parameter", `The mock has no fixture for ZIP ${zip}.`);
  const answer = cartAnswer(name, body);
  if (!answer) {
    return error(res, 422, "mock_cart_mismatch", "Cart lines or shipping do not match the fixture amounts.");
  }
  return send(res, 200, answer);
}

async function route(req, res, body) {
  const { pathname } = new URL(req.url, "http://mock");
  const m = req.method;

  if (pathname === "/__calls") {
    if (m === "DELETE") {
      calls = [];
      return send(res, 204);
    }
    return send(res, 200, calls);
  }
  if (pathname === "/__mode" && m === "POST") {
    stickyMode = body?.mode || null;
    return send(res, 200, { mode: stickyMode });
  }

  calls.push({ method: m, path: pathname, body, at: new Date().toISOString() });

  if (pathname === "/v1/tax/sales/cart" && m === "POST") return cart(req, res, body);
  if (pathname === "/v1/transactions" && m === "POST") return send(res, 201, body);
  if (/^\/v1\/transactions\/[^/]+\/refunds$/.test(pathname) && m === "POST") return send(res, 201, body);
  if (/^\/v1\/transactions\/[^/]+$/.test(pathname) && m === "PATCH") return send(res, 200, body);
  if (pathname === "/v1/store/status" && m === "GET") return send(res, 200, fixture("store-status"));
  if (pathname === "/v1/store/settings" && m === "PUT") return send(res, 200, body);
  if (pathname === "/v1/store/connection" && m === "DELETE") return send(res, 204);
  return error(res, 404, "not_found", `The mock does not serve ${m} ${pathname}.`);
}

export function start(port = Number(process.env.MOCK_PORT || 8787), host = process.env.MOCK_HOST || "0.0.0.0") {
  const server = createServer((req, res) => {
    let raw = "";
    req.on("data", (chunk) => (raw += chunk));
    req.on("end", () => {
      let body = null;
      try {
        body = raw ? JSON.parse(raw) : null;
      } catch {
        return error(res, 400, "invalid_json", "Body is not JSON.");
      }
      route(req, res, body).catch((e) => error(res, 500, "mock_crashed", String(e)));
    });
  });
  return new Promise((resolve) => server.listen(port, host, () => resolve(server)));
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const server = await start();
  const { address, port } = server.address();
  console.log(`asizor mock api on http://${address}:${port}`);
}
