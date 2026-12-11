<?php
/**
 * Front-end output: gtag (GA4 + Google Ads), Meta Pixel and the click/form listeners.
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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_events_script' ) );
	}

	/**
	 * Global site tag for GA4 and, optionally, the Google Ads account.
	 */
	public function print_gtag() {
		$ga4_id = $this->options->get( 'ga4_id' );
		if ( '' === $ga4_id ) {
			return;
		}
		$ads_id = $this->options->get( 'ads_id' );
		?>
		<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr( $ga4_id ); ?>"></script>
		<script>
			window.dataLayer = window.dataLayer || [];
			function gtag(){ dataLayer.push(arguments); }
			gtag('js', new Date());
			gtag('config', '<?php echo esc_js( $ga4_id ); ?>'<?php echo $this->options->is_debug() ? ', { debug_mode: true }' : ''; ?>);
			<?php if ( '' !== $ads_id ) : ?>
			gtag('config', '<?php echo esc_js( $ads_id ); ?>');
			<?php endif; ?>
		</script>
		<?php
	}

	/**
	 * Standard Meta Pixel base code.
	 */
	public function print_meta_pixel() {
		$pixel_id = $this->options->get( 'fb_pixel_id' );
		if ( '' === $pixel_id ) {
			return;
		}
		?>
		<!-- Meta Pixel (Beyond Tracking) -->
		<script>
			!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
			n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
			n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
			t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}
			(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');
			fbq('init', '<?php echo esc_js( $pixel_id ); ?>');
			fbq('track', 'PageView');
		</script>
		<noscript><img height="1" width="1" style="display:none" alt="" src="https://www.facebook.com/tr?id=<?php echo esc_attr( $pixel_id ); ?>&ev=PageView&noscript=1" /></noscript>
		<?php
	}

	/**
	 * Click and form listeners. Configuration is passed as an inline object before the script.
	 */
	public function enqueue_events_script() {
		wp_enqueue_script( 'jquery' );

		$o = $this->options->all();
		if ( '' === trim( $o['ga4_id'] ) ) {
			return;
		}

		$config = array(
			'events' => array(
				'whatsapp' => $o['whatsapp_event'],
				'call'     => $o['call_event'],
				'email'    => $o['email_event'],
				'form'     => $o['form_event'],
			),
			'sendTo' => array(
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
			'debug'  => $this->options->is_debug(),
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			BEYOND_TRACKING_URL . 'assets/js/events.js',
			array( 'jquery' ),
			BEYOND_TRACKING_VERSION,
			true
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'var beyondTrackingConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
