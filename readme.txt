=== Beyond Tracking ===
Contributors: rodrigostemann
Tags: google analytics, ga4, google ads, meta pixel, chatgpt ads
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 7.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

GA4, Google Ads, Meta Pixel and the ChatGPT Ads pixel with click, form and WooCommerce tracking, plus server-side events. No Tag Manager needed.

== Description ==

Beyond Tracking installs GA4, an optional Google Ads account, the Meta Pixel and the ChatGPT Ads (OpenAI) pixel, and tracks:

* WhatsApp clicks (Joinchat, wa.me links and custom selectors)
* Phone (tel:) and email (mailto:) clicks
* Lead form submissions (Contact Form 7 counts successful submissions only)
* Meta-only forms, such as job applications (Pixel + informational GA4 event, no Google Ads conversion)
* The full WooCommerce funnel: view_item, add_to_cart, begin_checkout and purchase

Every event can also be sent as a Google Ads conversion (send_to).

Optional, each with its own switch:

* Meta Conversions API: the same events from the server, deduplicated with the Pixel through a shared event_id. Purchases are sent when the order is paid.
* OpenAI Conversions API (ChatGPT Ads): WooCommerce purchases from the server, deduplicated with the pixel through the order ID.
* Google Ads enhanced conversions: email and phone from the contact form, and the customer data of WooCommerce purchases.
* GA4 Measurement Protocol: purchases the browser could not send.
* Cookie consent (Google Consent Mode v2 and the Pixel consent API), reading Complianz, CookieYes, Cookiebot and others. Off by default.
* Lead source (campaign, click IDs, referrer, landing page) added to form emails.
* Diagnostics: setup checks, a homepage scan for duplicated tags and a log of server-side events.

Built by Rodrigo Stemann at Beyond Agency.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/ or install the ZIP from Plugins → Add New.
2. Activate the plugin.
3. Go to Settings → Beyond Tracking and enter your GA4 Measurement ID.

== Changelog ==

= 7.1.1 =
* Enhanced conversions: the phone of a WooCommerce purchase goes in international format, the only one Google accepts, and the postcode and country are added.
* The customer data of a purchase is sent to Google only while enhanced conversions are on. Stores that relied on it with the switch off need to turn it on.

= 7.1.0 =
* ChatGPT Ads (OpenAI) pixel: add its Pixel ID in General. Contact forms and WhatsApp go as lead_created, phone and email clicks as custom events with their GA4 names, and the WooCommerce funnel as contents_viewed, items_added, checkout_started and order_created (value in the currency's minor unit, the order as event_id).
* Optional OpenAI Conversions API for paid WooCommerce purchases, with the ad click reference (oppref), the browser reference (obref) and hashed customer data. Connection test by validation only.
* Cookie consent also switches the ChatGPT Ads pixel; the homepage scan and Diagnostics check it too.

= 7.0.2 =
* Lead source: the settings and the form emails now name the click IDs it reads (gclid, gbraid, wbraid for Google Ads; fbclid for Meta).

= 7.0.1 =
* Beyond wordmark in the settings header; the server APIs counter is gone.
* Fix: the cards in the APIs tab no longer stretch past the page on narrower screens.
* "Made by Beyond Agency" line at the foot of the screen and a "Custom development" link in the plugins list.

= 7.0.0 =
* New settings screen: tabs, collapsible cards, iPhone-style switches and a frosted violet header with a setup score.
* Meta Conversions API for WhatsApp, calls, email, forms and purchases, deduplicated with the Pixel (shared event_id). Guarded REST endpoint: same-site only, rate limits per IP and per hour, one use per event ID, allow-listed event names.
* Google Ads enhanced conversions for leads (email and phone from the form).
* GA4 Measurement Protocol for purchases the thank-you page did not send.
* Cookie consent: Google Consent Mode v2 and Meta Pixel consent, reading the most common cookie banners. Off by default.
* Lead source (campaign, gclid, fbclid, referrer, landing page) appended to the emails of any form plugin that uses wp_mail.
* Diagnostics tab: ID formats, Google Ads labels from another account, form selector suggestion, plugins that load the same tags, homepage scan, connection tests and a log of the last 50 server-side events.
* Access tokens and API secrets are never printed back in the settings page.
* Only known settings are saved.
* The event script no longer needs jQuery, and WP Rocket's "Delay JavaScript execution" leaves the Google tag and the event script alone, so the first click is never lost.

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
