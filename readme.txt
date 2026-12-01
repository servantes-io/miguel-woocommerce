=== Miguel for WooCommerce ===
Contributors: servantesczech
Tags: ebooks, audiobooks, watermarked, social-drm, woocommerce
Requires at least: 6.5
Tested up to: 7.1
Stable tag: 1.13.0
Requires PHP: 8.1
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.en.html
WC requires at least: 7.9
WC tested up to: 11.2

Sell watermarked e-books and audiobooks directly from your WooCommerce e-shop.

== Description ==

Miguel is a system that allows you to sell **secured** e-books and audiobooks directly to your e-shop customers. It's a simple and effective way to increase your overall sales of e-books and audiobooks. You won't lose sales elsewhere, and you'll save tens of percent in commission. You'll also increase your customers' loyalty by providing everything in one place.

- Three formats are available - **EPUB**, **PDF** and even **MOBI**
- Every e-book is protected by complex social DRM
- **Increase your overall sales** of e-books. You won't lose sales elsewhere (verified)
- You'll **save** tens of percent in commission
- Increase your customers' **loyalty** by providing **everything in one place**
- Allows distribution of **audiobooks**

Processing is done on our servers, so you don't have to worry about it. You can focus on what you do best - selling books.

## Usage ##

Create products using WooCommerce UI, set it to _Downloadable_ and in _Downloadable files_ use shortcode `[miguel id="<book id>" format="<book format>"]` to set _File URL_. For example `[miguel id="book-id" format="epub"]`. Create multiple downloadable files for each format that you want to provide. ID is the ID of the book in Miguel system.

Currently supported formats are: `epub`, `mobi`, `pdf` and `audio`.

You can find more details on [our docs](https://docs.miguel.servantes.cz/en/docs/platforms/woocommerce/usage/).

## Pricing ##

Miguel is a paid service. You can find more details on [our page](https://servantes.io/miguel_woocommerce), look for Price.
By using this plugin (and therefore Miguel) you agree to the [terms of service](https://miguel.servantes.cz/assets/license-agreement-en.pdf).

## Usage of external services ##

We use only our servers for processing data and keeping it secure. We don't use any external services.
All servers are located in the EU and under our domain servantes.io and servantes.cz.


== Installation ==

## Minimum Requirements ##

- WooCommerce 6.0 or greater
- WordPress 4.9 or greater

## Automatic installation ##

1. Log in to your WordPress dashboard.
2. Navigate to the Plugins menu, and click “Add New”.
3. Search and locate ‘Miguel for WooCommerce’ plugin.
4. Click ‘Install Now’, and WordPress will take it from there.

## Manual installation ##

Manual installation method requires downloading the [Miguel for WooCommerce](https://github.com/servantes-io/miguel-woocommerce/releases/latest/download/miguel.zip) plugin and uploading it to your web server via your FTP application. The WordPress codex contains [instructions on how to do this here](https://wordpress.org/support/article/managing-plugins/#manual-plugin-installation).

## Configuration after installation ##

To setup Miguel plugin go to Wordpress Admin > WooCommerce > Settings > Miguel (usually located on path `/wp-admin/admin.php?page=wc-settings&tab=miguel`). Then you need to paste API key from [App Servantes > Miguel Settings > API keys](https://app.servantes.cz/miguel/settings).

You can find more details on [our docs](https://docs.miguel.servantes.cz/en/docs/platforms/woocommerce/install/).


== Frequently Asked Questions ==

= How does the delivery of audiobooks work? =

Miguel also allows you to send out audiobooks to the customers. The zipped MP3 leave from a secure link, so there is no mass distribution of a public link, which could result in illegal downloads. Audio files are also protected by watermark embedded in audio itself.

= What formats can be used? =

The MOBI and PDF formats are automatically converted from the supplied ePUB. The system also automatically checks the validity of the ePUB. Miguel supports the most commonly used MP3 format for audiobooks.

= How do we transfer our e-books and audiobooks to Miguel? =

Uploading e-book files to Miguel is similar to what you're used to with other sellers. The latest uploaded version of the e-book is always the current version.

= What does the "customizable" PDF mean? =

The interactive wizard allows you to set the screen size for which the resulting PDF is generated. Then you can set the font size, font type and you are able to turn on margins for notes.


== Changelog ==

= 1.3.0 =
* Removed support for async watermarking (not needed anymore and we don't have to rewrite the whole plugin to push this plugin to WordPress Plugin Directory)

= 1.4.0 =
* Automatically create orders on Miguel to allow users read and listen all audiobooks in our [Miguel Book Reader app](https://servantes.cz/en/ella)

= 1.6.0 =
* Added support for connecting to the Miguel API using an access token (API key)
* Implemented API endpoint for retrieving all products including prices and stock information

= 1.6.4 =
* Upgraded communication to Miguel API v2
* Implemented API endpoint for creating orders from Miguel (future feature)

= 1.7.0 =
* Add option to enable sending emails from Miguel (instead of WooCommerce)

= 1.8.0 =
* Added an API endpoint for retrieving a single order including its line items, totals and addresses
* Added currency to delivery methods and now read their title and description from the method settings
* Orders created from Miguel are no longer reported back as new orders
* Fixed duplicate line items for products offered in multiple formats
* Now requires WooCommerce 6.0 or newer

= 1.9.0 =

* Added support for selling printed books through Miguel: a non-downloadable product's Miguel product code is derived from its SKU plus a configurable suffix, keeping it distinct from the e-book edition that shares the same slug
* Added the "Printed-book code suffix" setting (WooCommerce → Settings → Miguel); leave empty to disable printed-book pairing
* Added optional per-product `_miguel_code` meta to override a product's Miguel code

= 1.9.1 =

* Delivery methods endpoint now reports a cost for carriers that keep their pricing in their own plugin settings instead of WooCommerce (e.g. Toret Balíkovna)

= 1.10.0 =

* Raised the minimum supported versions to WooCommerce 7.9, WordPress 6.5 and PHP 8.1
* Orders are marked paid on shops whose payment gateway keeps orders in its own status. Judging that by status instead made the shop report a failure while the payment had in fact completed, and Miguel then retried it every minute, re-sending the gateway's payment mail each time
* A shop that declines to complete a payment says so in its reply instead of reporting an error, so Miguel records it and stops retrying
* Added the "Statuses that remove the order from Miguel" setting (WooCommerce → Settings → Miguel), defaulting to Refunded, Cancelled and Failed as before
* Fixed orders that had been removed from Miguel coming back on the next sync, which gave the customer access again
* Added automatic order status change when Miguel finishes an order: choose a target status for orders holding only Miguel books and another for orders that also hold other products, in WooCommerce → Settings → Miguel. Both default to "Do not change status", so nothing changes until an admin opts in
* Added `POST /orders/{id}/finished`, the callback Miguel calls when an order settles
* Orders created from the Miguel app can carry a private note, visible to the shop only, saying which app they were placed in
* Orders created by Miguel show "Miguel" as their payment method instead of "Other". The new Miguel payment gateway is never offered at checkout
* Orders from Miguel holding only digital formats no longer need a shipping address or shipping lines, and show no placeholder shipping
* Fixed the plugin's translations staying in English when another plugin loads payment gateways early
* A partial refund takes the refunded products out of the order in Miguel, so the customer loses access to what they were refunded for. Compensation short of a whole unit's price keeps the product in the order Miguel holds. Deleting a partial refund puts the product back on the next sync; deleting a full refund does not, since WooCommerce leaves the order in the "refunded" status. Applies to refunds made before this version too, the next time such an order syncs

= 1.10.1 =

* Fixed e-book downloads, which all failed with an error in 1.10.0

= 1.10.2 =

* Fixed e-book downloads from paid orders with no payment date recorded, such as older or free orders, which stopped with "Invalid request."
* Tested up to WordPress 7.1 and WooCommerce 11.2

= 1.10.3 =

* Fixed e-book downloads from orders that no longer exist (typically old orders deleted outside WooCommerce), which stopped with "Invalid order." while WooCommerce still offered the download link

= 1.11.0 =

* Discount coupons work in the Miguel app: the app asks the shop what a coupon code does to the cart, with the prices WooCommerce and its coupon plugins give, and orders placed with a coupon show it in the shop with the discounted prices the customer paid
* Orders and coupon checks from the Miguel app are faster on shops with a large catalogue
* The plugin reports the errors it catches, such as a failed connection to Miguel or a failed e-book download, to Miguel for Servantes' error tracking. Reports are sent in the background and carry no customer data
* Orders Miguel creates with a pickup point pass it to the shop's carrier plugin (Zásilkovna, Balíkovna, GLS), so Shipmall exports the order with its branch
* Fixed repeated order requests from Miguel: a retried request returns the order it already created instead of creating another one
* Fixed the totals of orders created by Miguel: its prices are taken as including tax, so the order total matches Miguel

= 1.11.1 =

* The plugin package is smaller: it no longer contains files used only for development

= 1.11.2 =

* Fixed orders from the Miguel app with a Balíkovna pickup point, which Shipmall exported with a wrong branch id
* Fixed Balíkovna delivery methods by Toret, which the Miguel app offered as free

= 1.12.0 =

* A "read in the app" button can open the Melvil app with the shop's signed-in customer signed in. Switch it on in the new "Open the app" settings section

= 1.13.0 =

* Orders and status changes from Miguel answer faster on a large shop: WooCommerce's e-mails go out right after the answer, and saving a product no longer makes the next order reload the whole catalogue
* Each order and coupon check from Miguel writes its timing to the WooCommerce log (source miguel)

[Full changelog](https://github.com/servantes-io/miguel-woocommerce/blob/main/CHANGELOG.md)
