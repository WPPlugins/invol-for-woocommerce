=== Invol for WooCommerce ===
Contributors: teokouris
Tags: mydata, aade, invoices, receipts, greece
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
WC requires at least: 8.0
Stable tag: 1.3.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Greek receipts and invoices for every WooCommerce order, transmitted to AADE myDATA through Invol.

== Description ==

Invol for WooCommerce connects your shop to [Invol](https://invol.gr), a Greek e-invoicing service, so that every order gets a legal receipt or invoice with a MARK from AADE myDATA.

* Issues a retail receipt (11.1), or a sales invoice (1.1) when the customer asks for one with a VAT number. EU companies get 1.2 (article 28) and non-EU 1.3 (article 24).
* Issuing runs in the background (Action Scheduler) and never slows down checkout. If the connection drops, it retries.
* Every order is sent with a stable Idempotency-Key, so a retry never creates a second document.
* “I want an invoice”, VAT number and tax office fields at checkout (classic and block checkout).
* MARK, series/number and PDF on the order, in the order completed email and in the customer account.
* Credit notes on refunds: 11.4 for receipts, correlated 5.1 for invoices.
* HMAC-signed webhook, so the order updates when a document gets its MARK later or is rejected.
* Compatible with HPOS (custom order tables) and the block checkout.

You need an Invol account. The plugin does nothing until you add an Invol API key.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. In Invol → Bridges & API, create an API key with the “Issue documents” and “Read documents” permissions.
3. In WooCommerce → Settings → Invol (myDATA), enter the Invol URL and the API key.
4. In Invol, add a webhook with the URL shown on the settings page (…/wp-json/invol/v1/webhook) and the events document.issued, document.pending, document.rejected. Paste the webhook secret into the plugin settings.
5. Map your payment methods to myDATA codes (for example cod=3, bacs=1, stripe=7).

== Frequently Asked Questions ==

= When is the document issued? =

When the order reaches the status you choose in the settings (Completed by default), or manually with the “Issue now” button on the order.

= How is the VAT rate found? =

From the order amounts (24, 13, 6, 17, 9 or 4%). For items with 0% VAT, set the exemption reason in the settings.

= What happens if Invol or AADE is unavailable? =

The order is marked “Retrying soon” and the plugin tries again automatically. The same order never produces two documents.

== External services ==

This plugin connects to the Invol API (https://app.invol.gr, or the Invol URL you set) to issue tax documents and transmit them to AADE myDATA. It is required for the plugin to work.

* **When:** when an order reaches the configured status, when you press “Issue now”, when an order is refunded (credit note), and when the shop or a customer downloads a document PDF.
* **What is sent for every document:** the order number, the items (description, SKU, quantity, amounts, VAT), shipping and fees, the payment method and the customer note (first 200 characters). Your Invol API key is sent in the Authorization header.
* **Additionally, only when the customer asks for an invoice:** company or full name, VAT number, tax office, address, postcode, city, country, email and phone.
* **Product & stock sync (only when enabled in the settings):** product name, SKU, price, VAT rate, barcode (GTIN), category and stock quantity are sent to Invol when products change, and read back from Invol (webhooks and a daily check).
* **On-credit collection (only when enabled):** when an on-credit invoice's order is completed, the amount, the payment method and the order number are sent to Invol as a collection.
* **Incoming:** Invol sends signed webhooks to your shop (…/wp-json/invol/v1/webhook) with the document status and stock changes.

Invol terms of use: https://invol.gr/oroi-chrisis/
Invol privacy policy: https://invol.gr/politiki-aporritou-cookies/

**Skroutz Marketplace API** (https://api.skroutz.gr) — optional, used only if you enter a Skroutz API token in the settings.

* **When:** after a document is issued for an order that came from Skroutz (the Skroutz order code is read from the order meta key you set), and after a credit note for such an order.
* **What is sent:** the document PDF and the Skroutz order code. Your Skroutz token is sent in the Authorization header. No other customer data is sent.

Skroutz terms of use: https://www.skroutz.gr/terms
Skroutz privacy policy: https://www.skroutz.gr/privacy

== Changelog ==

= 1.3.0 =
* Products & stock sync with Invol: send the shop products to Invol or bring them from Invol (matched by SKU), then orders reduce stock in Invol and the shop follows the Invol stock (webhooks and a daily check).
* Orders appear in the Invol “Orders” tab and can be issued from there.
* Stock changes in the product page are sent to Invol as adjustments. Refund lines carry the SKU so credit notes return items to stock.
* VAT rate, barcode (GTIN) and category sync both ways with Invol.
* Works with invoice fields of another plugin (order meta keys in settings).
* Virtual products are classified as services in myDATA.
* Shipping data (invoice/receipt as delivery note) with the loading place from the settings and the delivery place from the order.
* On-credit (e.g. cash on delivery) invoices: the collection is recorded in Invol when the order is completed.
* Bilingual PDF (Greek / English) for customers abroad.
* Skroutz Marketplace: the document PDF is uploaded to the Skroutz order (credit notes too).
* Payment methods limited to the ones Invol accepts (cheque and web banking removed).
* Variations without their own SKU are not synced (they used to inherit the parent SKU).

= 1.2.0 =
* Orders list: Invol column (document, MARK, PDF, credit notes), filter, and bulk "Issue document" / "Issue full credit note".
* Order screen: choose goods or services before issuing (11.2 / 2.1), one-click full credit note, resend the document to the customer.
* Settings filled from Invol: series as dropdowns, one payment-method mapping per enabled gateway, automatic webhook, connection status.
* Checkout: invoice fields in Contact information, shown and required only when "I want an invoice" is ticked; company and tax office filled from the VAT number.
* VAT number checked with its check digit and the billing country.
* Amount-only refunds are split over the order's VAT rates.

= 1.1.0 =
* Translatable interface (English source, translations through translate.wordpress.org).
* Stricter input sanitization.

= 1.0.0 =
* First release.
