<?php
/**
 * Health checks for the Diagnostics tab: ID formats, plugins that load the same tags (double
 * counting), the form plugin in use, the cookie banner and the server-side APIs.
 *
 * Everything here is local except the homepage check, which makes one request to the site's
 * own homepage when the button is pressed.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Diagnostics {

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	/**
	 * Plugins that also add GA4, Google Ads or the Meta Pixel. Active together with this one,
	 * the same visit or conversion can be counted twice.
	 *
	 * @return array<string,string> Plugin file => name.
	 */
	private static function tag_plugins() {
		return array(
			'google-site-kit/google-site-kit.php'                         => 'Site Kit by Google',
			'pixelyoursite/pixelyoursite.php'                             => 'PixelYourSite',
			'pixelyoursite-pro/pixelyoursite-pro.php'                     => 'PixelYourSite Pro',
			'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php' => 'GTM4WP',
			'facebook-for-woocommerce/facebook-for-woocommerce.php'       => 'Facebook for WooCommerce',
			'official-facebook-pixel/facebook-for-wordpress.php'          => 'Meta Pixel for WordPress',
			'google-analytics-for-wordpress/googleanalytics.php'          => 'MonsterInsights',
			'ga-google-analytics/ga-google-analytics.php'                 => 'GA Google Analytics',
			'woocommerce-google-analytics-integration/woocommerce-google-analytics-integration.php' => 'Google Analytics for WooCommerce',
			'google-listings-and-ads/google-listings-and-ads.php'         => 'Google for WooCommerce',
			'woocommerce-google-adwords-conversion-tracking-tag/wgact.php' => 'Pixel Manager for WooCommerce',
			'client-tracking-manager/client-tracking-manager.php'         => 'Gestor de Seguimiento de Clientes',
		);
	}

	/**
	 * Cookie banners whose choice this plugin reads.
	 *
	 * @return array<string,string>
	 */
	private static function consent_plugins() {
		return array(
			'complianz-gdpr/complianz-gpdr.php'                => 'Complianz',
			'complianz-gdpr-premium/complianz-gpdr-premium.php' => 'Complianz Premium',
			'cookie-law-info/cookie-law-info.php'              => 'CookieYes',
			'cookiebot/cookiebot.php'                          => 'Cookiebot',
			'gdpr-cookie-compliance/moove-gdpr.php'            => 'GDPR Cookie Compliance',
		);
	}

	/**
	 * Form plugins and the selector that fits them.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function form_plugins() {
		return array(
			'contact-form-7/wp-contact-form-7.php' => array( 'Contact Form 7', '.wpcf7-form' ),
			'elementor-pro/elementor-pro.php'      => array( 'Elementor Pro', '.elementor-form' ),
			'wpforms-lite/wpforms.php'             => array( 'WPForms', '.wpforms-form' ),
			'wpforms/wpforms.php'                  => array( 'WPForms', '.wpforms-form' ),
			'gravityforms/gravityforms.php'        => array( 'Gravity Forms', '.gform_wrapper form' ),
			'fluentform/fluentform.php'            => array( 'Fluent Forms', '.frm-fluent-form' ),
			'formidable/formidable.php'            => array( 'Formidable Forms', '.frm-show-form' ),
		);
	}

	private static function active_among( array $plugins ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found = array();
		foreach ( $plugins as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[ $file ] = $name;
			}
		}
		return $found;
	}

	public static function active_consent_plugin() {
		$found = self::active_among( self::consent_plugins() );
		return $found ? reset( $found ) : '';
	}

	/**
	 * Suggested form selector for the active form plugin, or ''.
	 *
	 * @return array{0:string,1:string} Plugin name and selector.
	 */
	public static function form_suggestion() {
		foreach ( self::form_plugins() as $file => $info ) {
			if ( self::active_among( array( $file => $info[0] ) ) ) {
				return $info;
			}
		}
		return array( '', '' );
	}

	/**
	 * All checks.
	 *
	 * @return array<int,array{status:string,title:string,text:string,tab:string}> status: ok, warn, bad, idle.
	 */
	public function checks() {
		$o      = $this->options;
		$checks = array();

		// GA4.
		$ga4 = $o->get( 'ga4_id' );
		if ( '' === $ga4 ) {
			$checks[] = $this->check( 'bad', __( 'GA4 is not set up', 'beyond-tracking' ), __( 'Without the Measurement ID nothing is tracked: add it in General.', 'beyond-tracking' ), 'general' );
		} elseif ( ! preg_match( '/^G-[A-Z0-9]{6,}$/', $ga4 ) ) {
			$checks[] = $this->check( 'bad', __( 'The GA4 ID does not look right', 'beyond-tracking' ), __( 'It starts with G- followed by letters and numbers, e.g. G-AB12CD34EF.', 'beyond-tracking' ), 'general' );
		} else {
			$checks[] = $this->check( 'ok', __( 'GA4 connected', 'beyond-tracking' ), $ga4, 'general' );
		}

		// Google Ads.
		$ads = $o->get( 'ads_id' );
		if ( '' !== $ads && ! preg_match( '/^AW-\d{6,}$/', $ads ) ) {
			$checks[] = $this->check( 'bad', __( 'The Google Ads ID does not look right', 'beyond-tracking' ), __( 'It starts with AW- followed by numbers, e.g. AW-123456789.', 'beyond-tracking' ), 'general' );
		} elseif ( '' !== $ads ) {
			$labels = 0;
			$wrong  = array();
			foreach ( array( 'whatsapp', 'call', 'email', 'form', 'purchase' ) as $key ) {
				$send_to = $o->get( $key . '_send_to' );
				if ( '' === $send_to ) {
					continue;
				}
				$labels++;
				if ( 0 !== strpos( $send_to, $ads . '/' ) ) {
					$wrong[] = $send_to;
				}
			}
			if ( $wrong ) {
				/* translators: %s: Google Ads account ID (AW-...). */
				$checks[] = $this->check( 'warn', __( 'A conversion points to another Google Ads account', 'beyond-tracking' ), sprintf( __( 'Every send_to should start with %s/. Check: ', 'beyond-tracking' ), $ads ) . implode( ', ', $wrong ), 'events' );
			} elseif ( 0 === $labels ) {
				$checks[] = $this->check( 'warn', __( 'Google Ads has no conversions', 'beyond-tracking' ), __( 'The account is connected, but no event has a send_to. Add the conversion labels in Conversions.', 'beyond-tracking' ), 'events' );
			} else {
				/* translators: %d: number of conversions with a Google Ads label. */
				$checks[] = $this->check( 'ok', __( 'Google Ads connected', 'beyond-tracking' ), sprintf( _n( '%d conversion with its label.', '%d conversions with their labels.', $labels, 'beyond-tracking' ), $labels ), 'events' );
			}
		}

		// Meta Pixel.
		$pixel = $o->get( 'fb_pixel_id' );
		if ( '' !== $pixel && ! preg_match( '/^\d{14,17}$/', $pixel ) ) {
			$checks[] = $this->check( 'bad', __( 'The Pixel ID does not look right', 'beyond-tracking' ), __( 'It is a number of 15 or 16 digits.', 'beyond-tracking' ), 'general' );
		} elseif ( '' !== $pixel ) {
			$checks[] = $this->check( 'ok', __( 'Meta Pixel connected', 'beyond-tracking' ), $pixel, 'general' );
		}

		// ChatGPT Ads pixel.
		$oai = $o->get( 'oai_pixel_id' );
		if ( '' !== $oai ) {
			$checks[] = $this->check( 'ok', __( 'ChatGPT Ads pixel connected', 'beyond-tracking' ), $oai, 'general' );
		}

		// Form selector.
		list( $form_plugin, $form_selector ) = self::form_suggestion();
		if ( '' === $o->get( 'form_selector' ) ) {
			$text = $form_plugin
				/* translators: 1: form plugin name, 2: CSS selector. */
				? sprintf( __( '%1$s is active: the selector %2$s fits it.', 'beyond-tracking' ), $form_plugin, $form_selector )
				: __( 'Add the CSS selector of the contact form in Conversions.', 'beyond-tracking' );
			$checks[] = $this->check( 'warn', __( 'Forms are not tracked', 'beyond-tracking' ), $text, 'events' );
		} elseif ( 'form_submit' === $o->get( 'form_event' ) ) {
			$checks[] = $this->check( 'idle', __( 'The form event has the default name', 'beyond-tracking' ), __( 'It is called form_submit. Rename it if your accounts use another name.', 'beyond-tracking' ), 'events' );
		}

		// Plugins that load the same tags.
		$others = self::active_among( self::tag_plugins() );
		if ( $others ) {
			$checks[] = $this->check( 'warn', __( 'Another plugin also adds tracking tags', 'beyond-tracking' ), implode( ', ', $others ) . '. ' . __( 'If it loads the same GA4, Ads or Pixel ID, visits and conversions are counted twice. Use the homepage check below to confirm.', 'beyond-tracking' ), 'health' );
		}

		// Server-side APIs.
		if ( $o->is_on( 'capi' ) && ! $o->is_capi_ready() ) {
			$checks[] = $this->check( 'bad', __( 'Conversions API is on but incomplete', 'beyond-tracking' ), __( 'It needs the Pixel ID and the access token.', 'beyond-tracking' ), 'apis' );
		} elseif ( $o->is_capi_ready() && '' !== $o->get( 'capi_test_code' ) ) {
			$checks[] = $this->check( 'warn', __( 'Conversions API is in test mode', 'beyond-tracking' ), __( 'Events go to Test events, not to your campaigns. Remove the test code when you finish.', 'beyond-tracking' ), 'apis' );
		} elseif ( $o->is_capi_ready() ) {
			$checks[] = $this->check( 'ok', __( 'Conversions API on', 'beyond-tracking' ), __( 'Pixel events are also sent from the server.', 'beyond-tracking' ), 'apis' );
		}
		if ( $o->is_on( 'oai_capi' ) && ! $o->is_oai_capi_ready() ) {
			$checks[] = $this->check( 'bad', __( 'ChatGPT Ads Conversions API is on but incomplete', 'beyond-tracking' ), __( 'It needs the ChatGPT Ads Pixel ID and the Conversions API key.', 'beyond-tracking' ), 'apis' );
		} elseif ( $o->is_oai_capi_ready() && ! class_exists( 'WooCommerce' ) ) {
			$checks[] = $this->check( 'idle', __( 'ChatGPT Ads Conversions API has nothing to send', 'beyond-tracking' ), __( 'It only sends WooCommerce purchases, and WooCommerce is not active.', 'beyond-tracking' ), 'apis' );
		}
		if ( $o->is_on( 'enhanced' ) && ! $o->is_enhanced_ready() ) {
			$checks[] = $this->check( 'bad', __( 'Enhanced conversions need Google Ads', 'beyond-tracking' ), __( 'Add the Google Ads ID in General.', 'beyond-tracking' ), 'apis' );
		}
		if ( $o->is_on( 'ga4_mp' ) && ! $o->is_mp_ready() ) {
			$checks[] = $this->check( 'bad', __( 'GA4 Measurement Protocol is on but incomplete', 'beyond-tracking' ), __( 'It needs the API secret.', 'beyond-tracking' ), 'apis' );
		} elseif ( $o->is_mp_ready() && ! class_exists( 'WooCommerce' ) ) {
			$checks[] = $this->check( 'idle', __( 'Measurement Protocol has nothing to send', 'beyond-tracking' ), __( 'It only sends WooCommerce purchases, and WooCommerce is not active.', 'beyond-tracking' ), 'apis' );
		}

		// Cookie consent.
		$banner = self::active_consent_plugin();
		if ( $o->is_on( 'consent' ) && '' === $banner ) {
			$checks[] = $this->check( 'warn', __( 'Consent is on, but no known cookie banner is active', 'beyond-tracking' ), __( 'Until someone accepts cookies, GA4 and the Pixel work without cookies and the Pixel sends nothing. Install a banner (Complianz, CookieYes, Cookiebot) or call beyondTrackingConsent() from yours.', 'beyond-tracking' ), 'privacy' );
		} elseif ( $o->is_on( 'consent' ) ) {
			/* translators: %s: cookie banner plugin name. */
			$checks[] = $this->check( 'ok', __( 'Cookie consent connected', 'beyond-tracking' ), sprintf( __( 'Reads the choice made in %s.', 'beyond-tracking' ), $banner ), 'privacy' );
		}

		// Server errors in the last 24 hours.
		$day = Beyond_Tracking_Server::last_day();
		if ( $day['errors'] > 0 ) {
			/* translators: %d: number of failed server-side events. */
			$checks[] = $this->check( 'bad', __( 'Server-side events with errors', 'beyond-tracking' ), sprintf( _n( '%d error in the last 24 hours. See the log below.', '%d errors in the last 24 hours. See the log below.', $day['errors'], 'beyond-tracking' ), $day['errors'] ), 'health' );
		}

		// Debug mode left on.
		if ( $o->is_on( 'debug' ) ) {
			$checks[] = $this->check( 'idle', __( 'Debug mode is on', 'beyond-tracking' ), __( 'It only affects administrators, but GA4 shows their visits in DebugView. Turn it off when you finish.', 'beyond-tracking' ), 'general' );
		}

		return $checks;
	}

	private function check( $status, $title, $text, $tab ) {
		return array(
			'status' => $status,
			'title'  => $title,
			'text'   => $text,
			'tab'    => $tab,
		);
	}

	/**
	 * Score for the header: share of checks that are not problems.
	 *
	 * @return array{pct:int,ok:int,total:int,problems:int}
	 */
	public static function score( array $checks ) {
		$total    = count( $checks );
		$problems = 0;
		foreach ( $checks as $check ) {
			if ( in_array( $check['status'], array( 'bad', 'warn' ), true ) ) {
				$problems++;
			}
		}
		return array(
			'pct'      => $total ? (int) round( ( $total - $problems ) * 100 / $total ) : 0,
			'ok'       => $total - $problems,
			'total'    => $total,
			'problems' => $problems,
		);
	}

	/**
	 * Looks at the public homepage, as a visitor sees it, and counts the tags in it.
	 * One request, 15 s timeout.
	 *
	 * @return array{ok:bool,message:string,rows:array}
	 */
	public function scan_home() {
		$response = wp_remote_get(
			add_query_arg( 'bt_check', time(), home_url( '/' ) ),
			array(
				'timeout'    => 15,
				'user-agent' => 'Mozilla/5.0 (compatible; BeyondTracking/' . BEYOND_TRACKING_VERSION . '; +' . home_url( '/' ) . ')',
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message(), 'rows' => array() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$html = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== $code || '' === $html ) {
			/* translators: %d: HTTP status code. */
			return array( 'ok' => false, 'message' => sprintf( __( 'The homepage answered with HTTP %d.', 'beyond-tracking' ), $code ), 'rows' => array() );
		}

		$rows = array();

		// gtag.js loaded more than once.
		$gtag_js = preg_match_all( '#googletagmanager\.com/gtag/js#i', $html );
		$gtm     = array_unique( (array) ( preg_match_all( '/GTM-[A-Z0-9]{4,}/', $html, $m ) ? $m[0] : array() ) );

		// Every config of GA4 and Ads.
		preg_match_all( '/gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"]((?:G|AW)-[A-Z0-9]+)[\'"]/i', $html, $configs );
		$counts = array_count_values( array_map( 'strtoupper', $configs[1] ) );

		// Pixel inits.
		preg_match_all( '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d+)[\'"]/', $html, $inits );
		$pixels = array_count_values( $inits[1] );

		// ChatGPT Ads pixel inits.
		preg_match_all( '/oaiq\(\s*[\'"]init[\'"]\s*,\s*\{[^}]*[\'"]?pixelId[\'"]?\s*:\s*[\'"]([A-Za-z0-9_-]+)[\'"]/', $html, $oai_inits );
		$oai_pixels = array_count_values( $oai_inits[1] );

		$own = array(
			'ga4'   => $this->options->get( 'ga4_id' ),
			'ads'   => $this->options->get( 'ads_id' ),
			'pixel' => $this->options->get( 'fb_pixel_id' ),
			'oai'   => $this->options->get( 'oai_pixel_id' ),
		);

		foreach ( $counts as $id => $n ) {
			$mine   = in_array( $id, array( $own['ga4'], $own['ads'] ), true );
			$rows[] = array(
				'status' => $n > 1 ? 'bad' : ( $mine ? 'ok' : 'warn' ),
				'label'  => $id,
				'text'   => $n > 1
					/* translators: %d: how many times the tag appears. */
					? sprintf( __( 'Configured %d times: it counts twice.', 'beyond-tracking' ), $n )
					: ( $mine ? __( 'Once, by this plugin.', 'beyond-tracking' ) : __( 'Added by another plugin or the theme. Not set up here.', 'beyond-tracking' ) ),
			);
		}
		foreach ( $pixels as $id => $n ) {
			$mine   = (string) $id === $own['pixel'];
			$rows[] = array(
				'status' => $n > 1 ? 'bad' : ( $mine ? 'ok' : 'warn' ),
				'label'  => 'Pixel ' . $id,
				'text'   => $n > 1
					/* translators: %d: how many times the Pixel is started. */
					? sprintf( __( 'Started %d times: it counts twice.', 'beyond-tracking' ), $n )
					: ( $mine ? __( 'Once, by this plugin.', 'beyond-tracking' ) : __( 'Added by another plugin or the theme. Not set up here.', 'beyond-tracking' ) ),
			);
		}
		foreach ( $oai_pixels as $id => $n ) {
			$mine   = (string) $id === $own['oai'];
			$rows[] = array(
				'status' => $n > 1 ? 'bad' : ( $mine ? 'ok' : 'warn' ),
				'label'  => 'ChatGPT Ads ' . $id,
				'text'   => $n > 1
					/* translators: %d: how many times the Pixel is started. */
					? sprintf( __( 'Started %d times: it counts twice.', 'beyond-tracking' ), $n )
					: ( $mine ? __( 'Once, by this plugin.', 'beyond-tracking' ) : __( 'Added by another plugin or the theme. Not set up here.', 'beyond-tracking' ) ),
			);
		}
		if ( $gtag_js > 1 ) {
			$rows[] = array(
				'status' => 'warn',
				'label'  => 'gtag.js',
				/* translators: %d: how many times the script is loaded. */
				'text'   => sprintf( __( 'The Google tag script is loaded %d times.', 'beyond-tracking' ), $gtag_js ),
			);
		}
		foreach ( $gtm as $container ) {
			$rows[] = array(
				'status' => 'warn',
				'label'  => $container,
				'text'   => __( 'Google Tag Manager is also on the page. Check that it does not fire the same GA4, Ads or Pixel tags.', 'beyond-tracking' ),
			);
		}
		foreach ( array( 'ga4' => 'GA4', 'pixel' => 'Pixel', 'oai' => 'ChatGPT Ads' ) as $key => $name ) {
			$id = $own[ $key ];
			if ( '' !== $id && false === strpos( $html, $id ) ) {
				$rows[] = array(
					'status' => 'bad',
					'label'  => $name . ' ' . $id,
					'text'   => __( 'Not found on the homepage. A cache may be serving an old copy: clear it and check again.', 'beyond-tracking' ),
				);
			}
		}
		if ( ! $rows ) {
			$rows[] = array( 'status' => 'idle', 'label' => __( 'Homepage', 'beyond-tracking' ), 'text' => __( 'No tags found on the homepage.', 'beyond-tracking' ) );
		}

		$problems = count( array_filter( $rows, function ( $r ) { return 'bad' === $r['status']; } ) );
		return array(
			'ok'      => true,
			'message' => $problems ? __( 'There are tags counted twice or missing.', 'beyond-tracking' ) : __( 'Every tag appears once.', 'beyond-tracking' ),
			'rows'    => $rows,
		);
	}
}
