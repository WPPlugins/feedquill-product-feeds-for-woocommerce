=== FeedQuill Product Feeds for WooCommerce ===
Contributors: benediclabs22
Tags: woocommerce, product feed, google merchant center, facebook catalog, instagram shopping
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps Google Merchant Center and Meta catalog product feeds in sync with WooCommerce. Stable URL per channel, refreshed automatically.

== Description ==

FeedQuill generates two product feed files inside your own WordPress site and keeps them up to date:

* **Google Merchant Center** feed in XML (RSS 2.0 with the `g:` namespace)
* **Meta catalog** feed in CSV, for Facebook and Instagram Shops and Advantage+ catalog ads

You paste each feed URL into Merchant Center or Commerce Manager once. FeedQuill regenerates the files on a schedule (hourly, twice daily or daily), shortly after products change, and whenever you click **Regenerate now**.

What goes into the feeds:

* Simple products and every variation as its own item, linked with `item_group_id`
* Regular price and sale price, with sale dates when you set them
* Stock availability, main image and up to 10 additional images
* SKU as the item id (and MPN), GTIN when your products carry one
* Brand from the product brand attribute, or a default brand you set once
* Category path as `product_type`, optional default Google product category
* Clean plain-text descriptions (shortcodes and HTML removed)

Products missing data needed for a usable feed item — hidden, draft, no price, no image, no description, duplicate or over-long SKU — are left out, and the settings screen lists each skipped product with the reason in plain language so you can fix the product instead of guessing.

Settings let you enable or disable each channel, include or exclude categories, filter to in-stock only, and set currency, default brand, default condition and refresh schedule.

**Privacy:** FeedQuill makes no external calls, collects no data and sends nothing anywhere. The feed files contain public catalog data (the same titles, prices and images shown in your store) and live in your uploads folder under a random token path. Google and Meta fetch the file only after you give them the URL. Do not share the feed URL publicly. Uninstalling the plugin deletes its settings and feed files.

**Limitations of this version, stated plainly:**

* One feed per channel, one currency, no currency conversion or translation.
* No apparel attributes (color, size, gender, age group), shipping, tax or installment data. Some countries and categories require these in Google Merchant Center; check your Merchant Center diagnostics.
* Backorder products are sent as in stock, because Google requires an availability date for backorder and WooCommerce does not store a reliable one.
* Country and language are set in Merchant Center / Commerce Manager when you add the feed; the settings fields here are for your reference.

This plugin is not affiliated with or endorsed by WooCommerce, Google or Meta.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin ZIP via Plugins > Add New > Upload Plugin, or install it from the WordPress.org directory, and activate it.
3. Go to WooCommerce > Product Feeds.
4. Set a default brand if your products have no brand attribute, then click **Regenerate now**.
5. Copy the Google feed URL into Google Merchant Center as a scheduled fetch data source, and the Meta feed URL into Commerce Manager as a scheduled data feed. Set the same country and language there.
6. Check the "Last generation" section on the settings screen and fix any skipped products it lists.

== Frequently Asked Questions ==

= Does FeedQuill send my data to a third-party service? =

No. The feeds are files generated on your own site. Nothing is sent anywhere until you give a feed URL to Google or Meta, and then they fetch public catalog data from your site.

= Why is a product missing from the feed? =

Open WooCommerce > Product Feeds and read the "Last generation" section. Every skipped product is listed with its reason: missing image, missing description, missing or zero price, duplicate SKU, or an SKU longer than 50 characters. Hidden and draft products, and products in excluded categories, are also left out.

= How often do the feeds refresh? =

On the schedule you choose (hourly, twice daily or daily), a few minutes after a product is created, updated or deleted, and immediately when you click Regenerate now. Google and Meta fetch on their own schedule after that.

= Will the feed URL change? =

No. The URL stays the same across regenerations, deactivation and reactivation, so you only paste it into Google and Meta once. Uninstalling the plugin deletes the files.

= My products have no brand. What happens? =

Set a default brand in the settings, or add a brand attribute to your products. The settings screen warns you how many products have no brand, GTIN or SKU, so you can complete the catalog data before submitting the feed to a channel.

= Does it support GTIN/barcodes? =

Yes, when present: the WooCommerce global unique ID, or common GTIN/EAN meta fields, with 8, 12, 13 or 14 digits.

== Screenshots ==

1. Feed URLs and the last generation log, with skipped products and plain-language reasons.
2. Channel, currency, category, stock and brand settings.
3. Refresh schedule and default condition settings.

== Changelog ==

= 1.0.3 =
* Fix: feed generation now streams the catalog in batches of 100 products and writes each item directly to a temporary file, instead of holding the whole catalog and both complete feeds in memory. Large stores no longer risk memory exhaustion during regeneration; the previous feed stays in place if a run fails, and overlapping runs (schedule, product change, manual) no longer generate at the same time. Feed contents and URLs are unchanged.

= 1.0.2 =
* Fix: pass Plugin Check and WordPress Coding Standards checks (direct file access protection, wp_strip_all_tags, no manual translation loading).
* Fix: CSV generation no longer uses fputcsv(), avoiding the PHP 8.4 deprecation; quoting follows RFC 4180.
* Fix: short description within the 150-character directory limit.
* Fix: display name aligned with the intended slug, folder and text domain.


= 1.0.1 =
* Fix: variation items now carry their attributes in the title (e.g. "Shirt - P" instead of the parent title repeated for every variation). Found by testing in a local WooCommerce store.

= 1.0.0 =
* First release: Google Merchant Center XML feed and Meta catalog CSV feed, scheduled and on-change regeneration, category and stock filters, skipped-product log with plain-language reasons.
