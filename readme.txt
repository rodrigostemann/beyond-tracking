=== Beyond Tracking ===
Contributors: rodrigostemann
Tags: google analytics, ga4, google ads, meta pixel, woocommerce
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 6.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

GA4, Google Ads and Meta Pixel with click, form and WooCommerce funnel tracking. No Tag Manager needed.

== Description ==

Beyond Tracking installs GA4, an optional Google Ads account and the Meta Pixel, and tracks:

* WhatsApp clicks (Joinchat, wa.me links and custom selectors)
* Phone (tel:) and email (mailto:) clicks
* Lead form submissions (Contact Form 7 counts successful submissions only)
* Meta-only forms, such as job applications (Pixel + informational GA4 event, no Google Ads conversion)
* The full WooCommerce funnel: view_item, add_to_cart, begin_checkout and purchase

Every event can also be sent as a Google Ads conversion (send_to).

Built by Rodrigo Stemann at Beyond Agency.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/ or install the ZIP from Plugins → Add New.
2. Activate the plugin.
3. Go to Settings → Beyond Tracking and enter your GA4 Measurement ID.

== Changelog ==

= 6.0.0 =
* Rewritten with classes (options, admin, front-end, WooCommerce). Settings are stored exactly as before, so updating keeps the configuration.
* English base strings with a bundled es_ES translation, also used for other Spanish locales.
* Click and form listeners moved to assets/js/events.js and delegated, so they also catch links and forms added after page load (popups, AJAX content).
* "Settings" link in the plugins list.
* WhatsApp is counted only when WhatsApp actually opens. With Joinchat, opening the greeting bubble no longer counts: the conversion is sent on Joinchat's own "joinchat:open" event, when it opens WhatsApp. whatsapp: and web.whatsapp.com links are detected too.

= 5.9.2 =
* Extra WhatsApp selectors for chatbots and custom buttons.

= 5.9.1 =
* Meta-only forms accept several Pixel events separated by commas. Default event: SubmitApplication.

= 5.9 =
* Meta-only forms: Pixel event + informational GA4 event, never a Google Ads conversion.

= 5.8.2 =
* Contact Form 7: only successful submissions (wpcf7mailsent) are counted.

= 5.8.1 =
* add_to_cart is delivered reliably on themes that add via AJAX and redirect to checkout.

= 5.8 =
* WooCommerce funnel (view_item, add_to_cart, begin_checkout) and HPOS compatibility.
