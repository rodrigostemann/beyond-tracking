# Beyond Tracking

A lightweight WordPress plugin that installs GA4, Google Ads and the Meta Pixel, tracks the interactions that matter for lead generation and e-commerce, and sends them from the server too (Meta Conversions API, GA4 Measurement Protocol). It does not need Google Tag Manager.

Built and maintained by Rodrigo Stemann at [Beyond Agency](https://www.beyondagency.cl), where it runs on client sites in production.

## What it tracks

GA4 (gtag.js), an optional Google Ads account and the Meta Pixel are configured from a single settings page.

On every page it listens for WhatsApp, `tel:` and `mailto:` clicks, and for lead forms. Each event goes to GA4, optionally as a Google Ads conversion (`send_to`), and to the Pixel. WhatsApp counts only when WhatsApp actually opens: `wa.me` and `api.whatsapp.com` links, Joinchat's own open event (never its greeting bubble) and any custom selectors you add. With Contact Form 7, only successful submissions (`wpcf7mailsent`) count, so forms that fail validation or are stopped by the spam filter don't.

Some forms feed a Meta campaign but are not sales leads, job applications for example. Those can be marked as Meta-only: they send a Pixel event and an informational GA4 event, and never a Google Ads conversion.

With WooCommerce it tracks `view_item`, `add_to_cart` (AJAX and regular forms), `begin_checkout` and `purchase`, plus the matching Pixel events (`ViewContent`, `AddToCart`, `InitiateCheckout`, `Purchase`). Item IDs match product feeds, so the events line up with Merchant Center and the Meta catalog. Each purchase is flagged on the order, so reloading the thank-you page never counts it twice. With enhanced conversions on, the purchase also carries the customer data for Google Ads, and the Pixel gets an `eventID` for deduplication. Orders work with HPOS (WooCommerce High-Performance Order Storage).

## Server-side events

Three optional connections, each with its own switch. They are off by default.

- **Meta Conversions API.** Every Pixel event (WhatsApp, calls, email, forms) is also sent from the server, with the same `event_id` the Pixel used, so Meta keeps one of each pair. The browser hands the event to a small REST endpoint on the site itself, which ad blockers usually leave alone. Purchases are sent when the order is paid, from the order data, so they count even if the customer never returns to the thank-you page. Email, phone and the buyer's details are hashed with SHA-256 before leaving the site.
- **Google Ads enhanced conversions.** The email and phone typed in the contact form, and the customer data of WooCommerce purchases, are attached to the conversion with `gtag('set', 'user_data')`. Google hashes them in the browser. Phones are normalized to international format with a default country code.
- **GA4 Measurement Protocol.** A purchase the thank-you page did not send (closed tab, a payment gateway that never came back) reaches GA4 from the server 20 minutes later. Purchases the browser already sent are skipped, so GA4 never counts one twice.

The REST endpoint is public, because visitors are not logged in, and guarded: same-site Origin or Referer only, 30 events per IP every 10 minutes, a site-wide hourly ceiling (filter `beyond_tracking_hourly_limit`), each event ID accepted once, and only the event names the plugin itself sends. `CF-Connecting-IP` is trusted only when the request really comes from a Cloudflare network. Each request to Meta or Google is a single call with a 5-second timeout and no retries, and the last 50 results are kept in a log.

## Privacy and lead source

- **Cookie consent (off by default).** GA4, Ads and the Pixel start without cookies (Google Consent Mode v2, `fbq('consent', 'revoke')`) and switch on when the visitor accepts. The choice is read from Complianz, CookieYes, Cookiebot, GDPR Cookie Consent and GDPR Cookie Compliance; any other banner can call `window.beyondTrackingConsent(adsGranted, statsGranted)`. When a visitor declines, nothing is sent through the Conversions API either: the server-side path never works around a refusal.
- **Lead source.** The campaign, click IDs, referrer and landing page are kept in a first-party cookie for 90 days and appended to the email every contact form sends (any form plugin that uses `wp_mail`). The auto-reply to the visitor is left alone. The data is also available to code through `Beyond_Tracking_Source::get()` and the `beyond_tracking_lead_source` filter.

## Diagnostics

The Diagnostics tab checks the ID formats, Google Ads labels that point to another account, the form selector (with a suggestion for the active form plugin), plugins that load the same tags, the state of each API and the cookie banner. A homepage check opens the site as a visitor and counts every GA4, Ads, Pixel and Tag Manager tag, to catch double counting. Each API has a "Test connection" button.

In debug mode, which only applies to logged-in admins, each event is logged to the console and shows up in GA4 DebugView. Regular visitors never send `debug_mode`.

The settings page is in English, with a bundled Spanish (`es_ES`) translation that is also used on other Spanish locales (`es_CL`, `es_MX`, …).

## Requirements

- WordPress 5.8+
- PHP 7.4+
- WooCommerce 6.0+ (optional, for the e-commerce funnel)

## Installation

1. Download this repository as a ZIP, or clone it into `wp-content/plugins/beyond-tracking`.
2. Activate Beyond Tracking in *Plugins*.
3. Go to *Settings → Beyond Tracking* and enter at least your GA4 Measurement ID.

Remove any other installation of gtag.js or the Pixel (theme options, header-script plugins, Site Kit) to avoid duplicated data. The homepage check in *Diagnostics* shows whether anything else is still loading them.

## Structure

```
beyond-tracking.php                         Plugin header and bootstrap
includes/
  class-beyond-tracking.php                 Wires the components, loads translations
  class-beyond-tracking-options.php         Settings defaults, access and sanitization
  class-beyond-tracking-admin.php           Settings page
  class-beyond-tracking-frontend.php        gtag, Pixel and event script
  class-beyond-tracking-woocommerce.php     E-commerce funnel and purchase
  class-beyond-tracking-server.php          Conversions API, Measurement Protocol, REST endpoint, log
  class-beyond-tracking-source.php          Lead source in form emails
  class-beyond-tracking-credit.php          "Made by Beyond Agency" line and plugins-list link
  class-beyond-tracking-diagnostics.php     Setup checks and homepage check
assets/js/events.js                         Click and form listeners (delegated), lead source cookie
assets/js/admin.js                          Settings screen
assets/css/admin.css                        Settings screen styles
languages/                                  .pot template and es_ES translation
```

## Translations

The `.pot` template lives in `languages/`. To add a language, create `beyond-tracking-<locale>.po` from it (Poedit or `msginit`) and compile the `.mo` with `msgfmt`.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
