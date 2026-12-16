=== ReleaseCart: Sell Digital Downloads and Software License Keys ===
Contributors: drplugin
Tags: digital downloads, sell digital products, software licensing, license keys, license manager
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell plugins and digital downloads with Stripe: cards, Apple Pay and Google Pay. License keys and an update server. No commission on your sales.

== Description ==

ReleaseCart is a free WordPress plugin for selling plugins, themes and other digital products from your own site. It takes payments through Stripe: cards, Apple Pay, Google Pay and the other methods you turn on in your Stripe account, such as Klarna, iDEAL, Bancontact, Alipay and Cash App Pay. It issues a license key with each sale and runs an update server, so the plugins you sell get their updates on your customers' Plugins screen.

ReleaseCart takes no commission and needs no license key of its own. Payments go to your own Stripe account.

https://youtu.be/HS7-m1rSUQo

= License keys for the software you sell =

Each pricing tier sets an activation limit and a license length, from a number of days to lifetime. When an order completes, ReleaseCart issues a key for each licensed product in it. Customers activate and deactivate their sites from their account page. Local and staging sites, such as `localhost` or `staging.example.com`, do not count toward the activation limit.

Your plugin talks to the store through a public REST API to activate, validate and deactivate a key.

= Updates for licensed sites =

Upload a release with its version number and changelog. Sites with a valid license see it on their Plugins screen, read the changelog under View details and update like any other plugin. Every download goes through a signed link that expires, and the license key never appears in it.

Add the free [update client](https://drplugin.com/docs/releasecart/licensing/update-client) to the plugin you sell to connect it to your store.

= Files for any product =

Upload the files buyers download on the product's Files tab: a PDF, an ebook, a template pack, a design file or an installer. A product sells with or without a license key. You can set a download limit and an expiry in days for each product, and a change applies to orders already placed. Buyers get their files from the receipt email, the receipt page and their account, through signed links that expire. The email's View your order link gives them fresh links.

= Store features =

* A setup wizard and a setup checklist on the ReleaseCart Dashboard
* Guided Stripe setup: paste two keys, and ReleaseCart reads the account and creates the webhook endpoint
* Products with pricing tiers, categories, tags and bundles
* Product files with a download limit and an expiry per product
* Checkout with Stripe's Payment Element: cards, Apple Pay, Google Pay, Link, and methods that send the buyer to their bank or wallet, such as Klarna, iDEAL and Cash App Pay. Full card and bank account numbers never reach your server.
* A buyer whose bank or wallet payment is cancelled or declined comes back to the checkout and can pay again on the same order
* Guest checkout
* Discount codes, percent or fixed, for all or chosen products, with a minimum order total, use limits and a date window
* Automatic sales that need no code, with the old price struck through in the catalog
* Full and partial refunds
* A receipt email with the license keys, the download links and a link to the order
* A customer account page with Purchases, Downloads and Licenses tabs
* Sales reports with gross, refunds and net by day, and CSV export
* Signed webhooks for orders, refunds, licenses and new customers

= A storefront that fits your theme =

Activation creates the Store, Product, Checkout, Account, Sign in and Reset password pages, plus Register when registration is open. You can swap any of them for your own page.

The storefront comes as 20 blocks, each with a matching shortcode, and five block patterns for pricing, product, checkout and account pages. The blocks work in block themes and classic themes. Ten Elementor widgets work with the free Elementor plugin. Set colors, corner radius and font in the settings, or override the `--releasecart-*` CSS custom properties.

= Documentation =

Guides for setup, license keys, the update client and the licensing REST API are in the [ReleaseCart documentation](https://drplugin.com/docs/releasecart).

= ReleaseCart Pro =

[ReleaseCart Pro](https://drplugin.com/plugins/releasecart-pro) is a separate plugin that adds to this one, so both stay active. It adds PayPal, Mollie, Razorpay and Authorize.net, subscriptions through each of them and Stripe, plan changes for Stripe subscribers, failed payment reminders, abandoned cart emails, EU and UK VAT, GST for sellers in India, PDF invoices and credit notes, signed license answers, offline and team licenses, release channels, an analytics dashboard, an affiliate program and imports from Easy Digital Downloads, License Manager for WooCommerce, SureCart and Lemon Squeezy.

= External services =

ReleaseCart connects to Stripe, and to webhook endpoints you add yourself. It makes no other outbound requests and sends no telemetry.

**Stripe (payments).** When you connect a Stripe account, your server calls the Stripe API at api.stripe.com. It reads the account's name, country, currency and charge status. It creates, lists, updates and deletes the webhook endpoint for your site, and sends your site's address and webhook URL, the event names, the API version and a marker that says ReleaseCart created it. It saves each buyer as a Stripe customer, and creates and refunds payments. For those it sends the buyer's name, email and billing address, the products bought, the amount, the currency and ReleaseCart's order and customer identifiers. On checkout pages the buyer's browser loads Stripe.js from js.stripe.com, so Stripe collects the payment details directly. On the page a buyer returns to after paying, Stripe.js reads the payment's status in the buyer's browser.

None of this happens until you add Stripe keys. ReleaseCart calls Stripe when you connect or save keys, when you manage or disconnect the webhook, at checkout and for a refund. When you connect keys for another Stripe account, it deletes the old account's endpoint with the old key. The setup wizard's Payments step and the Payments settings check the endpoint's status at most once every two hours per mode, and read the account's details when ReleaseCart has none for the stored keys. Check again lists the account's endpoints. When the events ReleaseCart needs change, for example after an add-on is activated, it adds them to its endpoint in the background. See the [Stripe terms of service](https://stripe.com/legal) and [privacy policy](https://stripe.com/privacy).

**Your webhook endpoints (optional).** If you add endpoints under ReleaseCart > Settings > Webhooks, ReleaseCart sends signed JSON notifications about orders, refunds, licenses and new customers to those URLs. They include customer email addresses and full license keys. Nothing is sent until you add an endpoint.

= Source code =

The JavaScript and CSS in `assets/admin/build` and the JavaScript in `assets/blocks/build` are compiled with `@wordpress/scripts`. The source and build setup are at [github.com/drplugin-projects/releasecart](https://github.com/drplugin-projects/releasecart). To rebuild, run `npm install`, then `npm run build`.

Bundled libraries: Action Scheduler 4.2.0 (GPLv3 or later), installed by Composer in `vendor/woocommerce/action-scheduler`, and TanStack Query 5.101.2 (MIT), compiled into the admin JavaScript.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin, search for "ReleaseCart", then install and activate it. The setup wizard opens. To come back to it later, open ReleaseCart > Setup or the checklist on the ReleaseCart Dashboard.
2. Set your store currency on the wizard's first step, before you add products. Prices are not converted if you change it later.
3. On the Payments step, paste your Stripe test publishable key and secret key, then click Connect. ReleaseCart reads the account and creates the webhook endpoint in Stripe. Live keys go under ReleaseCart > Settings > Payments.
4. On the Checkout step, check the storefront pages. Activation created them, and you can pick your own pages instead.
5. Add a product with at least one pricing tier, then publish it in the product editor. Turn on Licensed product if you sell software.
6. Buy it with a Stripe test card, then check that the receipt email and the license key arrive.

Stripe cannot reach a local site, so on one ReleaseCart creates no endpoint. Forward the events with the Stripe CLI and paste its signing secret under Enter keys by hand in the Payments settings. Live card payments need HTTPS. Apple Pay and Google Pay also need your domain registered in Stripe.

== Frequently Asked Questions ==

= Does ReleaseCart charge a commission on sales? =

No. You pay only Stripe's own fees.

= How do my customers get updates for the plugins I sell? =

Add the ReleaseCart update client to each plugin you sell. It asks your store for new versions, and WordPress shows them on the Plugins screen like any other update. A site with an expired or unknown license still sees the new version, but gets no download link.

= Can I sell themes, ebooks or templates? =

Yes. Upload the files on the product's Files tab, and leave Licensed product off for files that need no key. Buyers download them from the receipt email, the receipt page and their account. A theme can carry a license key, but the update client delivers plugin updates only.

= How large can a file be? =

As large as your server accepts uploads. The Files tab shows the limit, which PHP's upload_max_filesize and post_max_size settings set, and your host can raise both. On multisite, the network's Max upload file size also applies.

= Do local and staging sites count toward the activation limit? =

No. `localhost`, hosts that end in `.test`, `.local` or `.dev`, hosts that start with `staging.` or `dev.`, and private or reserved IP addresses never count. They still show in the license's activations.

= What happens to updates if my store goes down? =

The update client keeps using the last answer your store sent for up to 72 hours. After that it shows no update until your store answers again. The customer's site keeps working.

= Do I need a Stripe account? =

Yes. Stripe takes the payments and handles 3D Secure. ReleaseCart Pro adds PayPal, Mollie, Razorpay and Authorize.net as separate gateways.

= Does ReleaseCart support Apple Pay and Google Pay? =

Yes, through Stripe. Buyers can pay by card and with the methods you turn on in your Stripe Dashboard, such as Apple Pay, Google Pay and Link. Register your domain in Stripe so Apple Pay and Google Pay can show. Which methods you can offer depends on your Stripe account and its country. Stripe accounts in India cannot take Google Pay, and Stripe's payment form does not offer Link in India.

= What does a buyer see after cancelling a payment at their bank? =

The checkout page says the payment was not completed and shows Stripe's payment form again for the same order. The buyer can try again or choose another method, and no second order is made. The form stays for 24 hours after the order. After that, the page asks the buyer to add the items to the cart again.

= Can buyers check out as guests? =

Yes, it is on by default. When a guest later registers or signs in with the same email, ReleaseCart links their orders and licenses to the account.

= Can I move my store from Easy Digital Downloads, License Manager for WooCommerce, SureCart or Lemon Squeezy? =

Yes, with ReleaseCart Pro. It imports products with their pricing tiers, customers, orders, and license keys with their activations. License keys come across unchanged, up to 64 characters. A dry run shows the counts before anything is written. Pro reads four sources:

* Easy Digital Downloads 3.x on the same site, from its database tables, with EDD Software Licensing keys and the sites they are active on.
* License Manager for WooCommerce on the same site, with the WooCommerce products and orders its licenses name. Keep it active during the import, because it decrypts the keys.
* SureCart, through its API with your secret API token.
* Lemon Squeezy, through its API with your API key. Subscription variants become recurring tiers. Pro also answers Lemon Squeezy's license requests, so your software needs only a new base URL, and a daily job keeps subscription licenses in step until 1 April 2027.

Running subscriptions, discount codes and download files are not imported. A subscription's license comes across with its expiry date, and the subscriber subscribes again in your store.

= Does ReleaseCart advertise ReleaseCart Pro? =

Only on its own admin screens, and only while Pro is not active: a ReleaseCart Pro menu item and the screen it opens, a ReleaseCart Pro tab under Settings, and a one-line note you can dismiss. Nothing shows on other admin screens or on your site.

= What happens to my data when I delete ReleaseCart? =

ReleaseCart keeps it unless you turn on Delete all data on uninstall under ReleaseCart > Settings > General before you delete the plugin. That setting removes its tables, options, capabilities, package and product files and the pages it created, and data that add-ons keep under the ReleaseCart name. On multisite, each site's own setting decides.

= How does ReleaseCart handle personal data? =

Its data is in the WordPress Export Personal Data and Erase Personal Data tools. Erasing anonymizes the customer and their orders, which stay for your accounts, and disables their licenses.

= Does ReleaseCart have a REST API? =

Yes, under `releasecart/v1`. The licensing routes are public and take the license key. The management routes need a capability and accept a session, an Application Password or a ReleaseCart API key.

== Screenshots ==

1. The Products screen with search, status, category and tag filters.
2. Pricing tiers in the product editor, with price, activation limit and license length.
3. A pricing table on the storefront.
4. Checkout with a discount code and the Stripe card fields.
5. The customer account page with Purchases, Downloads and Licenses tabs.
6. The Licenses screen with masked keys and activations used.
7. The Orders screen with statuses and a partly refunded order.
8. Discount codes with uses and date windows.
9. The sales report with gross, refunds and net by day.
10. The Stripe panel, with test mode connected and its webhook endpoint.
11. The setup wizard's Store details step.
12. The Files tab in the product editor, with two files, a download limit and an expiry.

== Changelog ==

= 1.2.0 =
* A Files tab in the product editor. Upload, label, replace, remove and order the files buyers download, for products with or without a license key.
* Each product can set a download limit and an expiry in days for its files. A change applies to orders already placed. Downloads are counted from this version on.
* The receipt page and the account's Downloads tab show the downloads left and the date the files are available until. A file past its limit or expiry shows without a link.
* The receipt and license delivery emails have a View your order link, which opens the receipt with fresh download links. A theme's copy of either email template shows the link only after you add it.
* Replacing a file keeps the download links buyers already have. Download links sent before this version keep working.
* A file downloads under its own file name. Before, a label without an extension gave a file without one.
* Deleting a product deletes the files uploaded to it.
* Downloads are sent in 1 MB pieces and are not cached by the browser.
* A release upload larger than PHP's limit says so. Before, it answered "A package file is required", or saved the edit without the new package.
* A HEAD request for a release package gets its headers only and is no longer logged as a download.
* The Releases tab of a product without license keys says its buyers do not receive releases, and points to the Files tab.
* On a site with an SQLite database, such as WordPress Playground, completed orders got no license keys, and refunds and guided Stripe setup failed. They work there now.
* Developers: a filter for the file types a product file may have (`releasecart_product_file_types`), three routes that upload, replace and remove a product's files, `id`, `size` and `name` on each `files` entry of the products route, which no longer removes an upload a save leaves out, and the downloads left, the end date and the unavailable files in `/me/downloads`.

= 1.1.1 =
* On WordPress 7.2, the checkout, the receipt page and the account page lost part of their content, such as the order summary, the total and the license list. They show it in full again. If a page cache serves these pages, clear it after the update.
* Notes for visitors with JavaScript off no longer use a noscript element. A theme's copy of a component template still works, without its note.
* Tested with WordPress 7.2.

= 1.1.0 =
* A setup wizard opens once after you first activate ReleaseCart. It covers the store currency, the email sender, Stripe, checkout, the store pages and a first product. A store updated from 1.0.x is not sent to it.
* The ReleaseCart Dashboard shows a setup checklist until every task is done or you dismiss it. A Setup item stays in the ReleaseCart menu while setup is open.
* Guided Stripe setup: paste your publishable and secret keys and click Connect. ReleaseCart reads the account and creates the webhook endpoint in Stripe with the events it needs. The key fields are still there under Enter keys by hand.
* A Stripe webhook is accepted with either mode's signing secret. While the store is live, an event that only the test secret verifies is recorded and ignored.
* A guest checkout no longer changes the name on a customer record that already has one. The order keeps the name typed for it.
* The Orders list and the Dashboard's latest orders show the name typed for each order first.
* The Plugins screen shows an update's upgrade notice in ReleaseCart's row, from 1.1.0 on.
* Other plugins' admin notices line up with ReleaseCart's screens.
* A release, term or discount saved while its list was still loading now shows in the list.
* The suggested privacy text says Stripe receives the buyer's payment details, not only card details.
* After a buyer cancels a payment at their bank or wallet, or the bank declines it, the checkout page says the payment was not completed and shows Stripe's payment form again for the same order. Before, it thanked the buyer and the cart was already empty.
* A payment that takes days to confirm, such as SEPA Direct Debit, shows as processing until Stripe confirms it.
* The payment return page no longer thanks a buyer for an order it cannot find.
* Saving a Stripe key while Stripe cannot be reached keeps the account's stored country, so a store in India keeps its required checkout fields.
* Developers: a filter for what a checkout line charges today (`releasecart_checkout_line_charge`).
* Developers: discounts can carry settings an add-on registers (`releasecart_discount_fields`).
* A once-per-customer discount now also counts a subscription renewal that used it.
* A refused checkout now shows the reason, such as a missing first name, instead of "One or more parameters were invalid."
* Developers: an add-on panel on a Settings tab can register a typed value that a move to another tab would drop (`registerSettingsDraft`), so the move asks first.
* For a buyer in India, the checkout's State field is a list of the states and Union territories, and a required choice when the billing address is required.
* License keys can now be up to 64 characters long, so keys imported from other stores keep working. After importing such keys, do not go back to an earlier version.
* Developers: `LicenseRepository::recountActivations()` sets a license's activation count from its active activations, not counting local sites.
* The ReleaseCart Pro screen describes ReleaseCart Pro 1.1.0, and its links open the ReleaseCart Pro page at its new address.

= 1.0.1 =
* No IIS web.config in the packages folder. The update deletes the 1.0.0 file unless you changed it. The update server guide has IIS and NGINX rules.
* Deactivation removes the product rewrite rule.
* The orders and sales CSV exports add an apostrophe before a formula that follows a semicolon, and before a number of two or more digits that starts with 0, such as 0123.
* The order screen shows the name typed at checkout and an automatic discount used with a code. The license screen shows the product and the bundle it came with. The order and license detail REST responses add these fields.
* The personal data export adds the billing country and what an activating site reports. The suggested privacy text says what a site reports when it activates a license.
* Saving a customer no longer undoes a purchase count or total that a payment just added.
* The uninstall setting says it also removes add-on data.
* The Stripe key help says to paste the key again.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.2.0 =
Adds files with download limits to any product. Using ReleaseCart Pro? Update ReleaseCart first, then Pro. Pro 1.0.x does not show the update to Pro 1.1.1: download it from your DrPlugin account.

= 1.1.1 =
Fixes the checkout and account pages on WordPress 7.2. Using ReleaseCart Pro? Update ReleaseCart first, then Pro. Pro 1.0.x does not show the update to Pro 1.1.1: download it from your DrPlugin account.

= 1.1.0 =
Using ReleaseCart Pro? Update ReleaseCart first, then ReleaseCart Pro. Pro 1.1.0 needs ReleaseCart 1.1.0 and waits until it is installed. Pro 1.0.x does not show the update to Pro 1.1.0: download it from your DrPlugin account.
