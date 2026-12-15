<?php
/**
 * Front-end output: gtag (GA4 + Google Ads), Meta Pixel, ChatGPT Ads pixel, cookie consent and the
 * click/form listeners.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Frontend {

	const SCRIPT_HANDLE = 'beyond-tracking-events';

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_action( 'wp_head', array( $this, 'print_gtag' ), 1 );
		add_action( 'wp_head', array( $this, 'print_meta_pixel' ), 2 );
		add_action( 'wp_head', array( $this, 'print_openai_pixel' ), 2 );
		add_action( 'wp_head', array( $this, 'print_consent_bridge' ), 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_events_script' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'wp_rocket_exclusions' ) );
	}

	/**
	 * WP Rocket's "Delay JavaScript execution" would hold the tags until the visitor's first
	 * interaction, and the first click on WhatsApp or a phone number would be lost. The Google
	 * tag, the event script, its settings and the consent bridge are left out of the delay.
	 *
	 * @param array $exclusions Patterns WP Rocket does not delay.
	 * @return array
	 */
	public function wp_rocket_exclusions( $exclusions ) {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_merge(
			$exclusions,
			array(
				'googletagmanager.com/gtag/js',
				'window.dataLayer',
				'beyond-tracking/assets/js/events.js',
				'beyondTrackingConfig',
				'beyondTrackingConsent',
				'bzrcdn.openai.com',
				'oaiq',
			)
		);
	}

	/**
	 * Global site tag for GA4 and, optionally, the Google Ads account.
	 *
	 * With cookie consent on, everything starts denied (Google Consent Mode v2) and the banner
	 * grants it; Google then models the conversions of the people who said no.
	 */
	public function print_gtag() {
		$ga4_id = $this->options->get( 'ga4_id' );
		if ( '' === $ga4_id ) {
			return;
		}
		$ads_id  = $this->options->get( 'ads_id' );
		$consent = $this->options->is_on( 'consent' );
		?>
		<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr( $ga4_id ); ?>"></script>
		<script>
			window.dataLayer = window.dataLayer || [];
			function gtag(){ dataLayer.push(arguments); }
			<?php if ( $consent ) : ?>
			gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied', wait_for_update: 500 });
			gtag('set', 'ads_data_redaction', true);
			<?php endif; ?>
			gtag('js', new Date());
			gtag('config', '<?php echo esc_js( $ga4_id ); ?>'<?php echo $this->options->is_debug() ? ', { debug_mode: true }' : ''; ?>);
			<?php if ( '' !== $ads_id ) : ?>
			gtag('config', '<?php echo esc_js( $ads_id ); ?>'<?php echo $this->options->is_enhanced_ready() ? ', { allow_enhanced_conversions: true }' : ''; ?>);
			<?php endif; ?>
		</script>
		<?php
	}

	/**
	 * Standard Meta Pixel base code. With cookie consent on, the Pixel waits for the banner.
	 */
	public function print_meta_pixel() {
		$pixel_id = $this->options->get( 'fb_pixel_id' );
		if ( '' === $pixel_id ) {
			return;
		}
		$consent = $this->options->is_on( 'consent' );
		?>
		<!-- Meta Pixel (Beyond Tracking) -->
		<script>
			!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
			n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
			n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
			t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}
			(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');
			<?php if ( $consent ) : ?>
			fbq('consent', 'revoke');
			<?php endif; ?>
			fbq('init', '<?php echo esc_js( $pixel_id ); ?>');
			fbq('track', 'PageView');
		</script>
		<?php if ( ! $consent ) : ?>
		<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id=<?php echo esc_attr( $pixel_id ); ?>&ev=PageView&noscript=1" /></noscript>
		<?php endif; ?>
		<?php
	}

	/**
	 * ChatGPT Ads (OpenAI) Measurement Pixel. On load it keeps the ad click reference (oppref)
	 * in a first-party cookie; events are sent by events.js and the WooCommerce funnel. With
	 * cookie consent on, it sends nothing until the visitor accepts.
	 */
	public function print_openai_pixel() {
		if ( ! $this->options->is_oai_ready() ) {
			return;
		}
		$init = array( 'pixelId' => $this->options->get( 'oai_pixel_id' ) );
		if ( $this->options->is_debug() ) {
			$init['debug'] = true;
		}
		?>
		<!-- ChatGPT Ads pixel (Beyond Tracking) -->
		<script>
			(function(w,d,s,u){if(w.oaiq)return;var q=function(){q.q.push(arguments);};q.q=[];w.oaiq=q;
			var js=d.createElement(s);js.async=true;js.src=u;var f=d.getElementsByTagName(s)[0];f.parentNode.insertBefore(js,f);
			})(window,document,'script','https://bzrcdn.openai.com/sdk/oaiq.min.js');
			<?php if ( $this->options->is_on( 'consent' ) ) : ?>
			oaiq('consent', false);
			<?php endif; ?>
			oaiq('init', <?php echo wp_json_encode( $init ); ?>);
		</script>
		<?php
	}

	/**
	 * Reads the choice made in the cookie banner and passes it to Google (consent update),
	 * Meta (fbq consent) and the ChatGPT Ads pixel (oaiq consent). Works with Complianz, CookieYes, Cookiebot, GDPR Cookie Consent and
	 * GDPR Cookie Compliance by reading their cookies; any other banner can call
	 * window.beyondTrackingConsent(adsGranted, statsGranted).
	 *
	 * The choice is kept in the bt_consent cookie so server-side events respect it too.
	 */
	public function print_consent_bridge() {
		if ( ! $this->options->is_on( 'consent' ) ) {
			return;
		}
		?>
		<script>
		(function(w,d){
			var last = null;
			function cookie(name){
				var m = d.cookie.match('(?:^|; )' + name.replace(/[-.$]/g, '\\$&') + '=([^;]*)');
				return m ? decodeURIComponent(m[1]) : '';
			}
			function read(){
				var c, j;
				if ((c = cookie('cmplz_marketing'))) { return { ads: c === 'allow', stats: cookie('cmplz_statistics') === 'allow' }; }
				if ((c = cookie('cookieyes-consent'))) { return { ads: /advertisement:yes/.test(c), stats: /analytics:yes/.test(c) }; }
				if ((c = cookie('CookieConsent'))) { return { ads: /marketing:true/.test(c), stats: /statistics:true/.test(c) }; }
				if ((c = cookie('cookielawinfo-checkbox-advertisement'))) { return { ads: c === 'yes', stats: cookie('cookielawinfo-checkbox-analytics') === 'yes' }; }
				if ((c = cookie('moove_gdpr_popup'))) { try { j = JSON.parse(c); return { ads: String(j.advanced) === '1', stats: String(j.thirdparty) === '1' }; } catch (e) {} }
				return null;
			}
			function apply(s){
				if (!s) { return; }
				var key = (s.ads ? 1 : 0) + '' + (s.stats ? 1 : 0);
				if (key === last) { return; }
				last = key;
				var ads = s.ads ? 'granted' : 'denied';
				if (typeof w.gtag === 'function') {
					w.gtag('consent', 'update', { ad_storage: ads, ad_user_data: ads, ad_personalization: ads, analytics_storage: s.stats ? 'granted' : 'denied' });
				}
				if (typeof w.fbq === 'function') { w.fbq('consent', s.ads ? 'grant' : 'revoke'); }
				if (typeof w.oaiq === 'function') { w.oaiq('consent', !!s.ads); }
				d.cookie = 'bt_consent=' + (s.ads ? 1 : 0) + ';path=/;max-age=31536000;SameSite=Lax';
			}
			function check(){ apply(read()); }
			w.beyondTrackingConsent = function(ads, stats){ apply({ ads: !!ads, stats: stats === undefined ? !!ads : !!stats }); };
			check();
			['cmplz_fire_categories', 'cmplz_status_change', 'cookieyes_consent_update'].forEach(function(e){ d.addEventListener(e, function(){ setTimeout(check, 0); }); });
			w.addEventListener('CookiebotOnAccept', check);
			w.addEventListener('CookiebotOnDecline', check);
			// Banners that fire no event: look again right after any click.
			d.addEventListener('click', function(){ setTimeout(check, 400); }, true);
		})(window, document);
		</script>
		<?php
	}

	/**
	 * Click and form listeners, and the lead source cookie. Configuration is passed as an inline
	 * object before the script.
	 */
	public function enqueue_events_script() {
		$o           = $this->options->all();
		$has_ga4     = '' !== trim( $o['ga4_id'] );
		$lead_source = $this->options->is_on( 'lead_source' );
		if ( ! $has_ga4 && ! $lead_source ) {
			return;
		}

		$config = array(
			'track'            => $has_ga4,
			'events'           => array(
				'whatsapp' => $o['whatsapp_event'],
				'call'     => $o['call_event'],
				'email'    => $o['email_event'],
				'form'     => $o['form_event'],
			),
			'sendTo'           => array(
				'whatsapp' => $o['whatsapp_send_to'],
				'call'     => $o['call_send_to'],
				'email'    => $o['email_send_to'],
				'form'     => $o['form_send_to'],
			),
			'whatsappSelector' => $o['whatsapp_selector'],
			'formSelector'     => $o['form_selector'],
			'metaForm'         => array(
				'selector' => $o['form_meta_selector'],
				'events'   => $o['form_meta_event'],
				'ga4'      => $o['form_meta_ga4'],
			),
			'openai'           => $this->options->is_oai_ready(),
			'capi'             => $this->options->is_capi_ready() ? esc_url_raw( rest_url( Beyond_Tracking_Server::REST_NAMESPACE . '/event' ) ) : '',
			'enhanced'         => $this->options->is_enhanced_ready(),
			'phoneCountry'     => $o['phone_country'],
			'consent'          => $this->options->is_on( 'consent' ),
			'leadSource'       => $lead_source,
			'debug'            => $this->options->is_debug(),
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			BEYOND_TRACKING_URL . 'assets/js/events.js',
			array(),
			BEYOND_TRACKING_VERSION,
			true
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'var beyondTrackingConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
