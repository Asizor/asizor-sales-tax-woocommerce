=== Asizor Sales Tax for WooCommerce ===
Contributors: asizor
Tags: sales tax, woocommerce, tax, nexus, checkout
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Real-time US sales tax at checkout for every state, worked out from the customer's address, with order recording and nexus tracking.

== Description ==

Asizor Sales Tax for WooCommerce charges the right US sales tax at checkout. It sends the cart and the customer's ship-to address to the Asizor service, which works out the tax for each jurisdiction at that address (state, county, city and special districts) and returns it to your checkout.

* **Every state and DC.** Rates come from official state sources and are kept current by Asizor.
* **Address-level jurisdictions.** Tax is worked out for the exact address, not the ZIP code, and each order shows its jurisdiction lines.
* **Classic and block checkout.** Works with both WooCommerce checkouts and with High-Performance Order Storage.
* **Order recording.** Paid orders, refunds and cancellations are recorded with Asizor, so your sales history stays complete. When you first connect, your recent past orders are recorded too.
* **Free nexus tracking.** Your Asizor dashboard shows where your recorded sales may create an obligation to confirm, and how close you are to each state's threshold. Totals cover only the orders Asizor recorded (including past orders recorded at connect); marketplace-facilitated sales are not counted unless you record them. Informational only; verify with your tax professional.
* **Per-state exports.** Download your recorded sales for any state as a CSV from your Asizor dashboard.
* **Filing help.** Asizor calculates tax; it does not file returns. The dashboard widget links to filing options, with a disclosure about referral fees next to the link.

Checkout never blocks. If Asizor can't answer, checkout keeps working with the last answer Asizor gave for the same cart or your own WooCommerce tax rates, and the order gets a note saying so.

= Plans and the Asizor service =

The plugin is free and fully functional on every plan: the code is the same whichever plan you choose. The plugin needs an Asizor account to calculate tax. The Asizor service has a free plan of 100 orders a month, and paid plans for busier stores are listed at [asizor.com/pricing](https://asizor.com/pricing).

When your plan's limit is reached, checkout keeps working using your WooCommerce tax rates, and the plugin tells you in the WordPress admin.

== External services ==

This plugin connects to the Asizor service (https://asizor.com), run by Asizor, to calculate sales tax and to record your orders. Data is sent only after you click Connect and approve on asizor.com.

**When you connect:** your site address and the plugin's return address, so Asizor can register this store and send you back.

**At checkout** (cart and checkout pages, for US addresses): the ship-to address, each cart line's amount, quantity, taxable status and tax category, any fees, the shipping amount, and the customer's exemption code if you set one. Sent to `/v1/tax/sales/cart`.

**When orders change:** the order ID, date, state, order total, taxable amount, tax charged and the jurisdiction lines Asizor returned; for refunds, the refund ID, date, amount and tax; cancellations mark the order voided. Sent to `/v1/transactions`. When you first connect, your recent past orders are sent the same way.

**In the admin:** your store's ship-from address and the states where you collect tax are sent to `/v1/store/settings`; your plan status and nexus summary are read from `/v1/store/status`; your tax categories are read from `/v1/tax/categories`; disconnecting calls `/v1/store/connection`.

No customer names, email addresses, phone numbers or payment details are sent.

**Where data is processed:** Asizor's application and database are hosted on Google Cloud, United States (us-central1). Addresses are geocoded by Geocodio, on its Self-Serve platform in Europe, with the U.S. Census Bureau Geocoder as a backup only when Geocodio can't answer. The full list of subprocessors and their locations is on the [Asizor trust page](https://asizor.com/trust).

* Terms of Service: https://asizor.com/legal/terms
* Privacy Policy: https://asizor.com/legal/privacy

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to WooCommerce > Settings > Tax > Asizor.
3. Click Connect to Asizor, sign in or create a free account, and approve. You're sent back to the settings page.
4. Choose the states where you collect tax and check your ship-from address, then save.
5. Optional: under Product types, match your tax classes to Asizor's product types (clothing, food, digital goods). Most stores only need the default.
6. Use "Try a test order" on the same page to see the tax for a sample address. Nothing is recorded.

== Frequently Asked Questions ==

= Does Asizor file my sales tax returns? =

No. Asizor calculates tax and records your orders; it does not file returns. Your dashboard links to filing options if you want help.

= What happens if Asizor is down? =

Checkout keeps working. The plugin uses the last answer Asizor gave for the same cart or your WooCommerce tax rates, adds a note to the order, and shows a notice in the admin until Asizor answers again.

= What about copies of my site? =

A test copy or cloned site notices that its address differs from the connected store and pauses calculation and recording there, so your live records stay clean. Connect the copy to Development instead; it keeps its data separate from your live store.

= Are tax-inclusive prices supported? =

Not yet. If your store enters prices including tax, the plugin leaves tax to WooCommerce and shows a notice.

= What about orders shipped outside the US? =

Asizor calculates US sales tax only. Orders to addresses outside the US are taxed by WooCommerce as usual.

= Do I have to pay to use the plugin? =

No. The plugin is free, and the Asizor service has a free plan of 100 orders a month. Paid plans add more orders.

== Screenshots ==

1. The Asizor section under WooCommerce > Settings > Tax, connected to a store (example data).
2. The Asizor dashboard widget with a state getting close to its threshold (example data).
3. A test order on the settings page, with the tax for each jurisdiction at the address (example data).

== Changelog ==

= 0.1.2 =
* Test and release tooling only; no change to the plugin's behaviour.

= 0.1.1 =
* The `wp asizor latency` diagnostic takes `--api-url` (it clashed with WP-CLI's global `--url`).

= 0.1.0 =
* First release: real-time sales tax at checkout, order and refund recording, nexus tracking, dashboard widget.
