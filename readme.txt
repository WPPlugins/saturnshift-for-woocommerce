=== SaturnShift - Accept Cards, ACH, USDC & USDT for WooCommerce ===
Contributors: saturnshift
Tags: usdc, usdt, stablecoin, woocommerce, payment gateway
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept cards, ACH, USDC and USDT on WooCommerce through one checkout. Connect your SaturnShift account in one click, no API keys.

== Description ==

Accept cards, bank payments (ACH), and stablecoins (USDC and USDT) on your WooCommerce store through a single checkout and a single platform.

SaturnShift for WooCommerce connects your store to your SaturnShift account in one click. There are no API keys to copy and no second system to reconcile. You choose which payment methods to offer, and they appear at your normal WooCommerce checkout.

Unlike a crypto-only gateway, SaturnShift brings cards, ACH and stablecoins together in one platform. Take a card, a bank payment, or a stablecoin on the same checkout, and manage all of it, refunds, reporting, settlements, invoices and payment links, in one place.

**What your customers can pay with**

* Credit and debit cards
* Bank payments (ACH)
* USDC and USDT stablecoins, accepted on Ethereum, Base, Polygon and Arbitrum

**How it works**

* **Connect once, no keys.** Click "Connect with SaturnShift", approve, and the plugin pulls in the payment methods you have enabled, along with your branding and surcharge rules, and registers its webhook automatically. There are no API keys or secrets to copy.
* **Same checkout.** At "Place Order" the buyer completes payment on your hosted SaturnShift checkout, then returns to your order page.
* **Orders stay in sync.** Signed webhooks move each order between Pending, Paid, Failed, Expired and Refunded.
* **On-chain receipt.** Stablecoin orders show the settlement network and a block explorer link on the order, in "My Account", and in order emails.
* **Refunds.** Refund card and stablecoin orders from WooCommerce or from your SaturnShift dashboard.

**Everything else lives in SaturnShift**

Reporting, invoices, settlements, payment links, analytics, customers, and native QuickBooks Online accounting sync all live in your SaturnShift dashboard. The plugin stays lightweight so your store stays fast.

**Works with your checkout**

Supports both the classic checkout and the WooCommerce Cart & Checkout blocks, and is compatible with High-Performance Order Storage.

**Requirements**

You need a SaturnShift account to use this plugin. You can create one for free during the connect step if you don't have one yet. Orders are settled in USD; if your store currency is not supported, the plugin shows a notice and hides itself at checkout until you switch to a supported one.

== External services ==

This plugin connects your store to SaturnShift, a third-party payment service, to
create checkouts, keep orders in sync, and process refunds. It cannot function
without this connection. The following describes what is sent and when.

**SaturnShift API (https://api.saturnshift.io)**

Used server-to-server for all payment operations.

* When a customer places an order, the plugin sends the order amount, currency,
  order id and your store's return URLs to create a hosted checkout.
* On connect, the plugin registers a webhook URL on your store and fetches your
  merchant configuration (enabled payment methods, branding, surcharge rules).
* When you issue a refund, the plugin sends the order reference and refund amount.
* SaturnShift sends signed webhooks back to your store to update order status.

No customer payment card numbers or bank details pass through your WordPress site;
those are entered directly on SaturnShift's hosted checkout.

**SaturnShift authorization (https://app.saturnshift.io)**

When you click "Connect with SaturnShift", your browser is redirected to
app.saturnshift.io to sign in and approve the connection (OAuth 2.0 with PKCE).
No credentials are entered into or stored by WordPress.

Terms of Service: https://www.saturnshift.io/terms
Privacy Policy: https://www.saturnshift.io/privacy

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` and activate it (or install it from
   the WordPress plugin directory). WooCommerce must be installed and active.
2. Go to WooCommerce > Settings > Payments > SaturnShift.
3. Click "Connect with SaturnShift". Sign in (or create a free account), choose a
   plan if prompted, and approve. You're returned to WooCommerce connected, your
   config is pulled in, and the webhook is registered automatically.
4. The gateway is enabled on connect. Adjust the title/description if you like.

== Frequently Asked Questions ==

= Do I have to accept crypto to use this plugin? =
No. You choose which methods to offer. Enable only cards and bank payments if you like, or add USDC and USDT when you are ready. Whatever you enable in SaturnShift is what appears at checkout.

= Which payment methods can my customers use? =
Credit and debit cards, bank payments (ACH), and USDC and USDT stablecoins.

= Which networks are USDC and USDT accepted on? =
Ethereum, Base, Polygon and Arbitrum. SaturnShift handles the payment flow across supported networks, so your WooCommerce integration does not need separate network-specific configuration.

= Do I need API keys? =
No. Connecting uses a one-click OAuth approval (the same pattern as "Sign in with" buttons). There are no keys or secrets to copy or store.

= Which currencies are supported? =
Orders are settled in USD. If your store currency isn't supported, the plugin shows a notice and hides itself at checkout until you switch to a supported one.

= Where do I issue refunds? =
You can click Refund on the WooCommerce order, which forwards the request to SaturnShift, or refund directly in your SaturnShift dashboard. Either way the WooCommerce order is updated to Refunded when the refund settles.

= Is customer card or bank data stored in WordPress? =
No. Payment details are entered on SaturnShift's hosted checkout, never on your WordPress site.

= Does it work with the block-based checkout? =
Yes. The plugin supports both the classic and block (Cart & Checkout blocks) checkout experiences, and is compatible with High-Performance Order Storage.

= Can it sync with QuickBooks? =
Yes. SaturnShift includes native QuickBooks Online sync, so payments and refunds can flow into your books.

== Screenshots ==

1. Connect your SaturnShift account in one click from WooCommerce payment settings. No API keys.
2. Your enabled methods, cards, ACH, USDC and USDT, pulled in from SaturnShift.
3. Stablecoin orders show the settlement network and a block explorer link.

== Changelog ==

= 1.0.4 =
* Fixed: on block themes the order confirmation page could keep showing "Please wait" after the payment was confirmed, because the status check never started. The transaction details now appear on their own, without a refresh.

= 1.0.3 =
* The order confirmation page now keeps checking for the on-chain payment details for up to five minutes, and says so plainly if they are still on the way, instead of stopping after one minute.
* The network fee added to stablecoin orders is now labelled "Network fee" (or "Processing and network fees" when processing fees are passed to the customer), instead of "Processing fee".
* Networks are shown by name (for example "USDC on Polygon" instead of "USDC on POLY") on the confirmation page, My Account, emails and order notes.
* Transaction links use the block explorer link sent by SaturnShift, so test-network payments open the matching test explorer.

= 1.0.2 =
* Listing and description update for clarity on supported payment methods (cards, ACH, USDC and USDT on WooCommerce). No functional changes.

= 1.0.1 =
* Updated the plugin name and description (supported payment methods, and QuickBooks accounting sync in the SaturnShift dashboard). No functional changes.

= 1.0.0 =
* Initial release: one-click Connect (OAuth + PKCE, no keys), hosted checkout
  redirect, order sync via signed webhooks, refunds from WooCommerce, on-chain
  receipts, block checkout and HPOS support.

== Upgrade Notice ==

= 1.0.4 =
Fixes the order confirmation page waiting indefinitely on block themes.

= 1.0.3 =
Clearer order confirmation for stablecoin payments: longer wait for on-chain details, "Network fee" label and network names.

= 1.0.2 =
Listing and description update only; no functional changes.

= 1.0.1 =
Display name update only; no functional changes.

= 1.0.0 =
Initial release.
