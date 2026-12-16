=== Okuricart – Japanese Checkout for WooCommerce ===
Contributors: tshuto
Tags: woocommerce, japan, checkout, furigana, postal-code
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.7.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 8.9
WC tested up to: 11.3

Japanese-style WooCommerce checkout: furigana, postal code autofill, input memory, free-shipping bar, noshi gift labels and delivery date/time.

== Description ==

Okuricart extends WooCommerce for Japanese online stores (especially gift and food shops) with Japan-specific checkout features, including orders for seasonal gifts such as oseibo (year-end gifts, お歳暮) and ochugen (summer gifts, お中元). The free version provides a reliable, well-designed "Japanese-style checkout".

Try it first: click "Live Preview" on this page to open a sample Japanese store in your browser and try the checkout with furigana, noshi and delivery date fields. No installation needed.

* Furigana (kana reading) fields, placed right after the name, auto-generated from the kanji as the customer types and fully editable
* Postal code to address autofill (uses the postal code data stored on your site, with an optional external API fallback)
* One-click import of Japan Post's nationwide postal code data from the settings screen, with an optional monthly automatic update
* Remember input for next time (stored on this device only, no account required, opt-in, off by default)
* Free-shipping bar ("¥X more for free shipping") on the cart and checkout, using the free shipping threshold already set in your WooCommerce shipping zones
* Noshi request at checkout for a gift wrapping label (noshi / 熨斗): a "Request noshi" checkbox with two fields, the inscription (upper noshi) and the name (lower noshi), shown on the order screen, emails and order details
* Delivery date and time slot request at checkout: the customer picks from dates built from your settings (lead time, selectable window, closed weekdays and specific closed dates, for example year-end and New Year holidays), so holidays never appear as options
* Legal notice helper for Japan: build a "Specified Commercial Transactions Act (特定商取引法に基づく表記)" page from your details via the [okuricart_tokushoho] shortcode, and show the required pre-order confirmation notice (returns/cancellation) at checkout
* Block checkout (Cart & Checkout Blocks) and classic (shortcode) checkout support, HPOS compatible

The premium version (sold separately) will add a shipping rate engine (carrier rates and estimated delivery dates), full noshi support (wording/mizuhiki rules, vertical preview, per-line labels), multiple shipping destinations, invoice documents, and repeat ordering.

== Installation ==

1. Install and activate the plugin (WooCommerce is required).
2. The Japanese-style fields work on both the block (Cart & Checkout Blocks) and the classic (shortcode) checkout.
3. Configure postal code autofill (including the nationwide data import), input memory, furigana, the free-shipping bar, noshi requests, delivery date/time, the Specified Commercial Transactions Act notice, and data removal under WooCommerce > Settings > Okuricart.

== Frequently Asked Questions ==

= Is WooCommerce required? =
Yes. This plugin extends WooCommerce.

= Does the input memory feature send personal data anywhere? =
No. Input memory is stored only in the customer's browser (localStorage) and is never sent to the server or saved to the order. It is opt-in and off by default, the consent checkbox is always unchecked, and payment details and email address are never stored. Saved data is removed after the retention period you set (30 to 90 days).

= Does it work with both block and classic checkout? =
Yes. The Japanese-style fields (furigana, postal code autofill, input memory, free-shipping bar, noshi request) work on both the Cart & Checkout Blocks and the classic shortcode checkout.

= How is the furigana (kana reading) generated? =
As the customer types their name in kanji, the reading typed before IME conversion is captured on the device and filled into the furigana fields as katakana. No dictionary or external service is used, and the customer can edit the furigana. This can be turned off under WooCommerce > Settings > Okuricart.

= Can I use it together with Japanized for WooCommerce? =
Yes. If both plugins have furigana (Japanized's "Name (yomigana)") or the preferred delivery date turned on, the checkout shows two sets of those fields. Turn the feature on in only one of the plugins. When both are on, the Okuricart settings screen shows a notice telling you which feature overlaps.

= What happens to my data when I uninstall the plugin? =
By default nothing is deleted, so your data is kept if you reinstall. If you enable "delete data on uninstall" under WooCommerce > Settings > Okuricart, the plugin's tables and settings are removed when the plugin is deleted.

= Where does the free-shipping bar get its threshold? =
From WooCommerce itself. Add a "Free shipping" method to your shipping zone with a minimum order amount, and the bar shows how much more the customer needs to spend, matching WooCommerce's own free-shipping decision (including coupons and tax display). If no such method exists in the zone, nothing is shown. The bar can be turned off under WooCommerce > Settings > Okuricart.

= What does the noshi request do? =
It adds a "Request noshi" (request a noshi gift label) checkbox and two fields to the checkout: "Inscription (upper noshi)" for the wording above the ribbon, and "Name (lower noshi)" for the name below it (up to 200 characters each). The request is saved with the order and shown on the order screen, in order emails and in the customer's order details. It can be turned off for non-gift stores under WooCommerce > Settings > Okuricart. Automatic wording/mizuhiki rules, vertical preview and per-line labels are part of the premium version.

= Can I use it for oseibo (お歳暮) and ochugen (お中元) seasonal gift orders? =
Yes. With the noshi request turned on, customers can ask for a noshi with an inscription (for example 御歳暮 for oseibo) and a name. In the delivery date settings you can exclude closed days such as the year-end and New Year holidays, so they never appear as options. The noshi request and the preferred delivery date and time are shown on the order screen, in order emails and in the customer's order details.

= How do I close delivery dates over the year-end and New Year holidays? =
Go to WooCommerce > Settings > Okuricart and find "Closed dates" under "Preferred delivery date and time". Enter one date per line in YYYY-MM-DD format, for example 2026-12-30, 2026-12-31, 2027-01-01, 2027-01-02 and 2027-01-03. Those days are removed from the delivery date choices at checkout. Weekly closed days are set separately with the weekday checkboxes. "Lead days" counts calendar days, so if you stop shipping before the holidays, raise it for that period and set it back afterwards.

= How do I load the nationwide postal code data? =
The plugin ships with only a small sample of postal codes (16 entries) for testing. Until the full data is loaded, any postal code not found on your site is looked up via the zipcloud external API (see "External services" below).

The easiest way is the built-in importer: go to WooCommerce > Settings > Okuricart and click "Import nationwide data". It downloads Japan Post's data and imports it in the background (about 120,000 entries), so lookups keep working while it runs. A once-a-month automatic update is on by default and can be turned off there.

Alternatively, with WP-CLI:

1. Download "utf_ken_all.zip" from Japan Post (https://www.post.japanpost.jp/zipcode/download.html) and unzip it to get "utf_ken_all.csv".
2. Place the CSV on your server (for example under the plugin's data/private/ directory).
3. Run: `wp okuricart postal-code import path/to/utf_ken_all.csv` (add `--no-truncate` to append instead of replacing existing data).

After importing, you can turn off the external API fallback under WooCommerce > Settings > Okuricart ("External API fallback").

== Screenshots ==

1. Japanese-style block checkout: furigana fields placed right after the name, with the postal code automatically filling prefecture, city, and town.
2. The opt-in "remember input on this device" checkbox at checkout (off by default).
3. Furigana carried through to the order confirmation page after checkout.
4. The Okuricart settings screen under WooCommerce > Settings.
5. The free-shipping bar ("¥3,000 more for free shipping") in the order summary and the noshi (gift label) request fields under "Additional order information" on the block checkout.

== External services ==

This plugin can connect to the zipcloud postal code API (https://zipcloud.ibsnet.co.jp/) to look up an address when the entered postal code is not found in the postal code data stored on your site.

* What is sent: only the 7-digit postal code the customer entered at checkout (no name, address, or other personal data).
* When: only when the postal code is not found in the site's own postal code data. This can be turned off under WooCommerce > Settings > Okuricart ("External API fallback").
* zipcloud terms of use: https://zipcloud.ibsnet.co.jp/rule/api

This plugin can download the nationwide postal code data file from Japan Post (https://www.post.japanpost.jp/) to fill the on-site postal code database.

* What is sent: a plain HTTP GET request for the public data file (utf_ken_all.zip). No personal data or site information is sent.
* When: only when you click "Import nationwide data" under WooCommerce > Settings > Okuricart, and (if "Monthly auto-update" is on) once a month in the background. Japan Post's site terms: https://www.post.japanpost.jp/zipcode/dl/readme.html

== Changelog ==

= 0.7.7 =
* Improved: postal code autofill on the block checkout now sends one lookup instead of two when the shipping and billing addresses share the same postal code.
* Added: an FAQ entry on closing delivery dates over the year-end and New Year holidays.

= 0.7.6 =
* Tested with WordPress 7.2 and PHP 8.6. No changes to features, settings or data.

= 0.7.5 =
* Fixed: on the block order confirmation page ("Thank you" page), the "Additional information" table that lists the noshi request and the preferred delivery date and time was squeezed onto single lines on phones (widths up to 768px), with the row border drawn across the value like a strikethrough and no padding. This comes from a WooCommerce stylesheet rule (confirmed in 11.3); the plugin now adds a small style override on that page only. Desktop layout is unchanged.
* Changed: the plugin description now mentions oseibo and ochugen in Japanese (お歳暮 / お中元) so stores searching in Japanese can find it.

= 0.7.4 =
* Fixed: on the block checkout, an error ("Could not get a valid response from the server.") could appear every time the postal code field was left, in environments such as WordPress Playground (Live Preview). The free-shipping bar read a cart property that WooCommerce has deprecated since 4.4; it now uses the current method. Normal stores were not affected beyond a deprecation entry in the PHP error log.
* Changed: the free-shipping bar now calculates the qualifying amount exactly like WooCommerce's own free shipping method (coupon tax is subtracted only when prices are shown including tax).
* Tested with WooCommerce 11.3.

= 0.7.3 =
* New: if Japanized for WooCommerce is also active and its "Name (yomigana)" or delivery date feature is on while the same Okuricart feature is on, the Okuricart settings screen now shows a notice that two sets of fields appear at checkout, and which setting to turn off. Okuricart never changes your settings on its own.
* Fixed: when a translation from translate.wordpress.org is installed, strings it does not cover yet (for example ones added in a new version) now fall back to the bundled Japanese translation instead of showing in English. Approved translations from translate.wordpress.org still take priority.

= 0.7.2 =
* Changed: the plugin's display name is now "Okuricart – Japanese Checkout for WooCommerce" so it is easier to find. The plugin slug, settings and data are unchanged.

= 0.7.1 =
* Fixed: the bundled Japanese translation now follows the WordPress Japanese translation style guide: no spaces around half-width numbers (for example "約12万件"), no middle dots or slashes for lists, no full-width symbols, and consistent long-vowel and wording rules.
* Changed: the readme now refers to settings and checkout labels by their English names.

= 0.7.0 =
* Changed: the plugin's source strings are now in English, so the admin screens and checkout display in English on English-language sites.
* New: a Japanese translation (languages/okuricart-ja.po / .mo) is bundled and loaded automatically on Japanese sites. It follows the WordPress Japanese translation style guide, so a few labels now use half-width parentheses and spacing (for example "Last name (furigana)" is "セイ (フリガナ)").
* Changed: the delivery date label now uses the site language's weekday name (for example "Wed, 1/7" in English, "1月7日 (水)" in Japanese).

= 0.6.0 =
* Improved: the noshi request now has separate "Inscription (upper noshi)" and "Name (lower noshi)" fields, instead of a single free-text field. Orders placed before this update keep showing their combined text.
* Improved: the delivery date and time-slot selectors now show "No preference" as the default option on both block and classic checkout.

= 0.5.0 =
* New: Specified Commercial Transactions Act (特定商取引法に基づく表記) helper. Enter your business details under WooCommerce > Settings > Okuricart and the [okuricart_tokushoho] shortcode renders them as a table (a one-click button also creates a page containing it). The page always reflects your current settings.
* New: pre-order confirmation notice at checkout (block and classic), for the 2022 amended Act. Before placing the order it shows the returns/cancellation terms and a link to the notice page. It is off by default and only appears once your details are filled in.
* Note: this feature is not legal advice and does not auto-generate the body of a return policy or privacy policy — it presents the details you enter, which you should confirm yourself.

= 0.4.0 =
* New: delivery date and time slot request at checkout (block and classic). Selectable dates are built from your settings — lead time, selectable window, closed weekdays and specific closed dates (holidays) — so closed days never appear as options. Shown on the admin order screen, order emails, order details and the Analytics order export.
* Improved: the noshi request now appears as columns in the Analytics > Orders export, and noshi in order emails is rendered through WooCommerce's own order-meta styling.
* Developers: public hooks for the premium add-on (okuricart_loaded, okuricart_settings_sections, okuricart_settings_tabs, okuricart_checkout_field_registered) and a jpcart_shipping_group row created per order. The free version stays fully functional on its own.
* Note: the Freemius SDK is not bundled in the free version.

= 0.2.0 =
* New: import Japan Post's nationwide postal code data from WooCommerce > Settings > Okuricart (background job, atomic table swap), with an optional monthly automatic update.
* New: free-shipping bar ("¥X more for free shipping") on the cart and checkout (block and classic), driven by the free shipping threshold of the matching WooCommerce shipping zone.
* New: noshi (gift label) request at checkout (block and classic): checkbox plus free-text wording, shown on the admin order screen, order emails and order details.
* Note: the Freemius SDK is not bundled in the free version.

= 0.1.0 =
* Initial release: Japanese-style checkout (furigana with auto-generation, postal code to address autofill, input memory), for both block and classic checkout.

== Upgrade Notice ==

= 0.7.7 =
Postal code autofill sends fewer requests on the block checkout. No settings or data changes are needed.

= 0.7.6 =
Confirms compatibility with WordPress 7.2. No settings or data changes are needed.

= 0.7.5 =
Fixes the squeezed "Additional information" table (noshi, delivery date) on the order confirmation page on phones. No settings or data changes are needed.

= 0.7.4 =
Fixes an error message that could appear after entering a postal code on the block checkout (seen in Live Preview). No settings or data changes are needed.

= 0.7.3 =
Adds a notice on the settings screen when Japanized for WooCommerce shows the same furigana or delivery date fields. No settings or data changes are needed.

= 0.7.2 =
Display name change only. No settings or data changes are needed.

= 0.7.1 =
Japanese translation style fixes only. No settings or data changes are needed.

= 0.7.0 =
Switches the source strings to English and bundles a Japanese translation. Japanese sites keep a Japanese UI; no settings or data changes are needed.

= 0.6.0 =
Splits the noshi request into separate title/name fields and shows "No preference" as the default for the delivery date/time selectors. No data migration is needed; older orders keep their existing values.

= 0.5.0 =
Adds a Specified Commercial Transactions Act (特定商取引法に基づく表記) page helper and an optional pre-order confirmation notice at checkout. No data migration is needed; the checkout notice is off by default.

= 0.4.0 =
Adds a delivery date/time request at checkout with holiday (closed-day) settings. No data migration is needed; the feature is on by default and can be turned off under WooCommerce > Settings > Okuricart.

= 0.2.0 =
Adds the nationwide postal code importer, the free-shipping bar and noshi requests. No data migration is needed; new features are on by default and can be turned off under WooCommerce > Settings > Okuricart.

= 0.1.0 =
Initial release.
