# Beyond Tracking

A lightweight WordPress plugin that installs GA4, Google Ads and the Meta Pixel, and tracks the interactions that matter for lead generation and e-commerce. It does not need Google Tag Manager.

Built and maintained by Rodrigo Stemann at [Beyond Agency](https://www.beyondagency.cl), where it runs on client sites in production.

## What it tracks

GA4 (gtag.js), an optional Google Ads account and the Meta Pixel are configured from a single settings page.

On every page it listens for WhatsApp, `tel:` and `mailto:` clicks, and for lead forms. Each event goes to GA4, optionally as a Google Ads conversion (`send_to`), and to the Pixel. WhatsApp counts only when WhatsApp actually opens: `wa.me` and `api.whatsapp.com` links, Joinchat's own open event (never its greeting bubble) and any custom selectors you add. With Contact Form 7, only successful submissions (`wpcf7mailsent`) count, so forms that fail validation or are stopped by the spam filter don't.

Some forms feed a Meta campaign but are not sales leads, job applications for example. Those can be marked as Meta-only: they send a Pixel event and an informational GA4 event, and never a Google Ads conversion.

With WooCommerce it tracks `view_item`, `add_to_cart` (AJAX and regular forms), `begin_checkout` and `purchase`, plus the matching Pixel events (`ViewContent`, `AddToCart`, `InitiateCheckout`, `Purchase`). Item IDs match product feeds, so the events line up with Merchant Center and the Meta catalog. Each purchase is flagged on the order, so reloading the thank-you page never counts it twice. The purchase also carries Google Ads enhanced conversions data, and the Pixel gets an `eventID` for deduplication. Orders work with HPOS (WooCommerce High-Performance Order Storage).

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

Remove any other installation of gtag.js or the Pixel (theme options, header-script plugins, Site Kit) to avoid duplicated data.

## Structure

```
beyond-tracking.php                         Plugin header and bootstrap
includes/
  class-beyond-tracking.php                 Wires the components, loads translations
  class-beyond-tracking-options.php         Settings defaults, access and sanitization
  class-beyond-tracking-admin.php           Settings page
  class-beyond-tracking-frontend.php        gtag, Pixel and event script
  class-beyond-tracking-woocommerce.php     E-commerce funnel and purchase
assets/js/events.js                         Click and form listeners (delegated)
languages/                                  .pot template and es_ES translation
```

## Translations

The `.pot` template lives in `languages/`. To add a language, create `beyond-tracking-<locale>.po` from it (Poedit or `msginit`) and compile the `.mo` with `msgfmt`.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
