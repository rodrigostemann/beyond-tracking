<?php
/**
 * Settings page (Settings → Beyond Tracking).
 *
 * One form for every tab, saved through the Settings API (options.php). The open tab survives
 * the save: the script adds it to the return address.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Admin {

	/** Kept from earlier versions so existing links and bookmarks keep working. */
	const PAGE_SLUG = 'ctm-settings';
	const NONCE     = 'beyond_tracking_admin';

	/** @var Beyond_Tracking_Options */
	private $options;

	/** @var array Current settings while rendering. */
	private $v = array();

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_beyond_tracking_test', array( $this, 'ajax_test' ) );
		add_action( 'wp_ajax_beyond_tracking_scan', array( $this, 'ajax_scan' ) );
		add_action( 'wp_ajax_beyond_tracking_clear_log', array( $this, 'ajax_clear_log' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BEYOND_TRACKING_FILE ), array( $this, 'action_links' ) );
	}

	public function add_menu() {
		add_options_page( 'Beyond Tracking', 'Beyond Tracking', 'manage_options', self::PAGE_SLUG, array( $this, 'render' ) );
	}

	public function register_setting() {
		register_setting(
			Beyond_Tracking_Options::OPTION_GROUP,
			Beyond_Tracking_Options::OPTION_NAME,
			array( 'sanitize_callback' => array( $this->options, 'sanitize' ) )
		);
	}

	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'beyond-tracking' ) . '</a>' );
		return $links;
	}

	public function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'beyond-tracking-admin', BEYOND_TRACKING_URL . 'assets/css/admin.css', array(), BEYOND_TRACKING_VERSION );
		wp_enqueue_script( 'beyond-tracking-admin', BEYOND_TRACKING_URL . 'assets/js/admin.js', array(), BEYOND_TRACKING_VERSION, true );
		wp_localize_script(
			'beyond-tracking-admin',
			'BeyondTracking',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'strings' => array(
					'saving'      => __( 'Saving…', 'beyond-tracking' ),
					'testing'     => __( 'Testing…', 'beyond-tracking' ),
					'scanning'    => __( 'Opening the homepage…', 'beyond-tracking' ),
					'unsaved'     => __( 'Save your changes first: the test uses the saved settings.', 'beyond-tracking' ),
					'error'       => __( 'Unexpected response. Try again in a moment.', 'beyond-tracking' ),
					'clear_soon'  => __( 'It will be deleted when you save.', 'beyond-tracking' ),
					'confirm_log' => __( 'Clear the log?', 'beyond-tracking' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	private function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'beyond-tracking' ) ), 403 );
		}
	}

	public function ajax_test() {
		$this->guard();
		$which  = isset( $_POST['which'] ) ? sanitize_key( wp_unslash( $_POST['which'] ) ) : '';
		$server = new Beyond_Tracking_Server( $this->options );
		if ( 'ga4' === $which ) {
			$result = $server->test_ga4();
		} elseif ( 'openai' === $which ) {
			$result = $server->test_openai();
		} else {
			$result = $server->test_meta();
		}
		wp_send_json_success( $result );
	}

	public function ajax_scan() {
		$this->guard();
		wp_send_json_success( ( new Beyond_Tracking_Diagnostics( $this->options ) )->scan_home() );
	}

	public function ajax_clear_log() {
		$this->guard();
		delete_option( Beyond_Tracking_Server::LOG_OPTION );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$v       = $this->options->all();
		$this->v = $v;
		$o       = $this->options;
		$woo     = class_exists( 'WooCommerce' );
		$checks  = ( new Beyond_Tracking_Diagnostics( $o ) )->checks();
		$score   = Beyond_Tracking_Diagnostics::score( $checks );
		$day     = Beyond_Tracking_Server::last_day();

		$conversions = 0;
		foreach ( array( 'whatsapp', 'call', 'email', 'form', 'purchase' ) as $key ) {
			$conversions += '' !== trim( $v[ $key . '_send_to' ] ) ? 1 : 0;
		}
		?>
		<div class="wrap beyondtrack">
			<h1 class="screen-reader-text">Beyond Tracking</h1>
			<section class="bt-hero">
				<div class="bt-hero-top">
					<div class="bt-brand">
						<img class="bt-wordmark" src="<?php echo esc_url( plugins_url( 'assets/img/beyond-logo.svg', BEYOND_TRACKING_FILE ) ); ?>" alt="Beyond" width="124" height="32">
						<h2>Tracking</h2>
						<span class="bt-chip">v<?php echo esc_html( BEYOND_TRACKING_VERSION ); ?></span>
					</div>
				</div>

				<div class="bt-hero-grid">
					<div class="bt-glass bt-main-card">
						<div class="bt-ring" style="--p:<?php echo (int) $score['pct']; ?>"><span><?php echo (int) $score['pct']; ?>%</span></div>
						<div class="bt-main-body">
							<p class="bt-big">
								<?php
								/* translators: 1: checks passed, 2: total checks. */
								echo wp_kses( sprintf( __( '<strong>%1$d</strong> of %2$d checks in order', 'beyond-tracking' ), $score['ok'], $score['total'] ), array( 'strong' => array() ) );
								?>
							</p>
							<p class="bt-sub">
								<?php
								echo $score['problems']
									/* translators: %d: number of things to review. */
									? esc_html( sprintf( _n( '%d thing to review in Diagnostics.', '%d things to review in Diagnostics.', $score['problems'], 'beyond-tracking' ), $score['problems'] ) )
									: esc_html__( 'Everything is set up. Nice work.', 'beyond-tracking' );
								?>
							</p>
							<div class="bt-actions">
								<button type="button" class="bt-btn bt-btn-primary" data-goto="health"><?php esc_html_e( 'Open Diagnostics', 'beyond-tracking' ); ?></button>
							</div>
						</div>
					</div>

					<div class="bt-tiles">
						<?php
						$this->tile( 'chart', 'GA4', '' !== $v['ga4_id'] ? $v['ga4_id'] : __( 'Not set up', 'beyond-tracking' ), $o->is_on( 'debug' ) ? __( 'debug mode on', 'beyond-tracking' ) : __( 'Analytics', 'beyond-tracking' ) );
						/* translators: %d: number of Google Ads conversions. */
						$this->tile( 'megaphone', 'Google Ads', '' !== $v['ads_id'] ? sprintf( _n( '%d conversion', '%d conversions', $conversions, 'beyond-tracking' ), $conversions ) : __( 'Not set up', 'beyond-tracking' ), '' !== $v['ads_id'] ? $v['ads_id'] : __( 'optional', 'beyond-tracking' ) );
						$this->tile( 'users', 'Meta', '' !== $v['fb_pixel_id'] ? __( 'Pixel on', 'beyond-tracking' ) : __( 'No Pixel', 'beyond-tracking' ), $o->is_capi_ready() ? __( '+ Conversions API', 'beyond-tracking' ) : __( 'browser only', 'beyond-tracking' ) );
						/* translators: %d: number of failed events. */
						$this->tile( 'server', __( 'Server events', 'beyond-tracking' ), number_format_i18n( $day['sent'] ), $day['errors'] ? sprintf( _n( '%d error · 24 h', '%d errors · 24 h', $day['errors'], 'beyond-tracking' ), $day['errors'] ) : __( 'last 24 h', 'beyond-tracking' ) );
						?>
					</div>
				</div>
			</section>

			<nav class="bt-tabs" role="tablist">
				<?php
				$tabs = array(
					'general' => array( 'sliders', __( 'General', 'beyond-tracking' ) ),
					'events'  => array( 'zap', __( 'Conversions', 'beyond-tracking' ) ),
				);
				if ( $woo ) {
					$tabs['shop'] = array( 'cart', __( 'Store', 'beyond-tracking' ) );
				}
				$tabs['apis']    = array( 'plug', __( 'APIs', 'beyond-tracking' ) );
				$tabs['privacy'] = array( 'shield', __( 'Privacy & source', 'beyond-tracking' ) );
				$tabs['health']  = array( 'activity', __( 'Diagnostics', 'beyond-tracking' ) );
				foreach ( $tabs as $id => $tab ) :
					?>
					<button type="button" class="bt-tab" role="tab" id="bt-tab-<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>" aria-controls="bt-panel-<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo 'general' === $id ? 'true' : 'false'; ?>">
						<?php echo self::icon( $tab[0] ); // phpcs:ignore WordPress.Security.EscapeOutput ?><span><?php echo esc_html( $tab[1] ); ?></span>
						<?php if ( 'health' === $id && $score['problems'] ) : ?><em class="bt-count"><?php echo (int) $score['problems']; ?></em><?php endif; ?>
					</button>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php" id="bt-form">
				<?php settings_fields( Beyond_Tracking_Options::OPTION_GROUP ); ?>
				<input type="hidden" name="<?php echo esc_attr( $this->name( '_form' ) ); ?>" value="1">

				<?php $this->panel_general(); ?>
				<?php $this->panel_events(); ?>
				<?php if ( $woo ) { $this->panel_shop(); } ?>
				<?php $this->panel_apis(); ?>
				<?php $this->panel_privacy(); ?>

				<div class="bt-savebar" id="bt-savebar">
					<span class="bt-savebar-text"><?php esc_html_e( 'Changes apply to the site when you save.', 'beyond-tracking' ); ?></span>
					<button type="submit" class="bt-btn bt-btn-primary" id="bt-save"><?php esc_html_e( 'Save changes', 'beyond-tracking' ); ?></button>
				</div>
			</form>

			<?php $this->panel_health( $checks ); ?>
			<?php Beyond_Tracking_Credit::render(); ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Panels
	 * ------------------------------------------------------------------ */

	private function panel_general() {
		$v = $this->v;
		?>
		<section class="bt-panel" id="bt-panel-general" role="tabpanel" aria-labelledby="bt-tab-general">
			<p class="bt-panel-intro"><?php esc_html_e( 'The accounts this site sends data to. GA4 is the only one required.', 'beyond-tracking' ); ?></p>
			<div class="bt-grid">
				<?php
				$this->field_card( 'ga4_id', 'chart', __( 'GA4 Measurement ID', 'beyond-tracking' ), 'G-XXXXXXXXXX', __( 'GA4 → Admin → Data streams → your website.', 'beyond-tracking' ), '/^G-[A-Z0-9]{6,}$/', true );
				$this->field_card( 'ads_id', 'megaphone', __( 'Google Ads ID', 'beyond-tracking' ), 'AW-123456789', __( 'Google Ads → Goals → Conversions → a conversion → Tag setup. The part before the slash.', 'beyond-tracking' ), '/^AW-\d{6,}$/' );
				$this->field_card( 'fb_pixel_id', 'users', __( 'Meta Pixel ID', 'beyond-tracking' ), '123456789012345', __( 'Events Manager → Data sources → your Pixel (dataset).', 'beyond-tracking' ), '/^\d{14,17}$/' );
				$this->field_card( 'oai_pixel_id', 'sparkle', __( 'ChatGPT Ads Pixel ID (OpenAI)', 'beyond-tracking' ), '', __( 'ads.openai.com → Conversions → Data sources → your web Pixel. Leads, store steps and purchases are sent to it.', 'beyond-tracking' ), '/^[A-Za-z0-9_-]{4,64}$/' );
				$this->toggle_card(
					'debug',
					'bug',
					__( 'Debug mode', 'beyond-tracking' ),
					__( 'Only for logged-in administrators: every event is printed in the browser console and their visits appear in GA4 DebugView. Visitors never see it.', 'beyond-tracking' ),
					true
				);
				?>
			</div>
		</section>
		<?php
	}

	private function panel_events() {
		$v = $this->v;
		list( $form_plugin, $form_selector ) = Beyond_Tracking_Diagnostics::form_suggestion();
		?>
		<section class="bt-panel" id="bt-panel-events" role="tabpanel" aria-labelledby="bt-tab-events" hidden>
			<p class="bt-panel-intro"><?php esc_html_e( 'Each interaction goes to GA4 with its event name and, with a label, counts as a Google Ads conversion. The Meta Pixel and the ChatGPT Ads pixel get the matching event.', 'beyond-tracking' ); ?></p>
			<div class="bt-stack">
				<?php
				$this->fold_open( 'whatsapp', 'message', __( 'WhatsApp', 'beyond-tracking' ), __( 'Counts only when WhatsApp actually opens: wa.me links, Joinchat opening the chat or your own selectors.', 'beyond-tracking' ), $this->pills( 'whatsapp', 'Lead', 'lead_created' ) );
				$this->event_fields( 'whatsapp' );
				$this->text_field( 'whatsapp_selector', __( 'Extra selectors', 'beyond-tracking' ), '#my-chat-button, .other-button', __( 'Chatbots or buttons that open WhatsApp without a wa.me link. Separate with commas.', 'beyond-tracking' ), true );
				$this->fold_close();

				$this->fold_open( 'call', 'phone', __( 'Phone call', 'beyond-tracking' ), __( 'Any tel: link, including floating call buttons.', 'beyond-tracking' ), $this->pills( 'call', $v['call_event'], Beyond_Tracking_OpenAI::custom_name( $v['call_event'] ) ) );
				$this->event_fields( 'call' );
				$this->fold_close();

				$this->fold_open( 'email', 'mail', __( 'Email', 'beyond-tracking' ), __( 'Any mailto: link. Contact forms are counted separately.', 'beyond-tracking' ), $this->pills( 'email', $v['email_event'], Beyond_Tracking_OpenAI::custom_name( $v['email_event'] ) ) );
				$this->event_fields( 'email' );
				$this->fold_close();

				$this->fold_open( 'form', 'file', __( 'Contact form', 'beyond-tracking' ), __( 'Counted once the form is sent. With Contact Form 7, only when the message really went out.', 'beyond-tracking' ), $this->pills( 'form', 'Contact', 'lead_created' ), '' === trim( $v['form_selector'] ) );
				$this->event_fields( 'form' );
				$suggest = '';
				if ( $form_selector && '' === trim( $v['form_selector'] ) ) {
					/* translators: 1: form plugin name, 2: CSS selector. */
					$suggest = '<button type="button" class="bt-link" data-fill="bt-form_selector" data-value="' . esc_attr( $form_selector ) . '">' . esc_html( sprintf( __( 'Use %2$s (%1$s detected)', 'beyond-tracking' ), $form_plugin, $form_selector ) ) . '</button>';
				}
				$this->text_field( 'form_selector', __( 'Form CSS selector', 'beyond-tracking' ), '.wpcf7-form, #contact-form', __( 'Which forms count as leads. With Contact Form 7 use a selector that contains "wpcf7".', 'beyond-tracking' ), true, $suggest );
				$this->fold_close();

				$this->fold_open( 'metaform', 'briefcase', __( 'Meta-only forms', 'beyond-tracking' ), __( 'Forms that are not sales leads but feed a Meta campaign, such as job applications. Never a Google Ads conversion.', 'beyond-tracking' ), '' !== trim( $v['form_meta_selector'] ) ? array( 'Pixel' ) : array() );
				?>
				<div class="bt-fields">
					<?php
					$this->text_field( 'form_meta_selector', __( 'CSS selector', 'beyond-tracking' ), '#joinForm, form.application', __( 'Do not repeat a form from the contact form selector: it would count twice.', 'beyond-tracking' ) );
					$this->text_field( 'form_meta_event', __( 'Pixel event', 'beyond-tracking' ), 'SubmitApplication', __( 'Standard events: SubmitApplication, Contact, Lead, CompleteRegistration. Others go as custom events. Several separated by commas.', 'beyond-tracking' ) );
					$this->text_field( 'form_meta_ga4', __( 'GA4 event (informational)', 'beyond-tracking' ), 'postulacion', __( 'Leave empty to send nothing to GA4. Do not mark it as a key event.', 'beyond-tracking' ) );
					?>
				</div>
				<?php
				$this->fold_close();
				?>
			</div>
		</section>
		<?php
	}

	private function panel_shop() {
		?>
		<section class="bt-panel" id="bt-panel-shop" role="tabpanel" aria-labelledby="bt-tab-shop" hidden>
			<p class="bt-panel-intro"><?php esc_html_e( 'WooCommerce: the purchase with its value and products, and the steps before it.', 'beyond-tracking' ); ?></p>
			<div class="bt-stack">
				<?php
				$this->fold_open( 'purchase', 'cart', __( 'Purchase', 'beyond-tracking' ), __( 'On the thank-you page, once per order, with the order value and the products. With enhanced conversions on, also the customer data for Google Ads.', 'beyond-tracking' ), $this->pills( 'purchase', 'Purchase', 'order_created' ), false );
				?>
				<div class="bt-fields">
					<?php
					$this->text_field( 'purchase_event', __( 'GA4 event name', 'beyond-tracking' ), 'purchase', __( 'Empty = purchase (recommended).', 'beyond-tracking' ) );
					$this->text_field( 'purchase_send_to', __( 'Google Ads label (send_to)', 'beyond-tracking' ), 'AW-123456789/AbCdEfGh', __( 'Empty = no Google Ads conversion.', 'beyond-tracking' ) );
					?>
				</div>
				<?php
				$this->fold_close();
				?>
			</div>
			<div class="bt-grid bt-mt">
				<?php
				$this->toggle_card(
					'ecommerce',
					'funnel',
					__( 'Sales funnel', 'beyond-tracking' ),
					__( 'Product view, add to cart and checkout: view_item, add_to_cart and begin_checkout in GA4; ViewContent, AddToCart and InitiateCheckout in the Pixel; contents_viewed, items_added and checkout_started in the ChatGPT Ads pixel.', 'beyond-tracking' ),
					true
				);
				?>
			</div>
		</section>
		<?php
	}

	private function panel_apis() {
		$v = $this->v;
		?>
		<section class="bt-panel" id="bt-panel-apis" role="tabpanel" aria-labelledby="bt-tab-apis" hidden>
			<p class="bt-panel-intro"><?php esc_html_e( 'Server-side connections. They recover the conversions that browsers block (Safari, ad blockers) and give the ad platforms better data. Each one works on its own.', 'beyond-tracking' ); ?></p>
			<div class="bt-stack">
				<?php
				// Meta Conversions API.
				$this->fold_open( 'capi', 'send', __( 'Meta Conversions API', 'beyond-tracking' ), __( 'Sends the Pixel events from the server too: WhatsApp, calls, email, forms and purchases. Meta keeps one of each pair, so nothing counts twice.', 'beyond-tracking' ), array(), false, 'capi', $this->options->is_capi_ready() );
				?>
				<div class="bt-fields">
					<?php
					$this->secret_field( 'capi_token', __( 'Access token', 'beyond-tracking' ), __( 'Events Manager → your Pixel → Settings → Conversions API → Generate access token.', 'beyond-tracking' ) );
					$this->text_field( 'capi_test_code', __( 'Test event code (optional)', 'beyond-tracking' ), 'TEST12345', __( 'From Events Manager → Test events. While it is here, events only go to that tab: remove it when you finish.', 'beyond-tracking' ) );
					?>
				</div>
				<ul class="bt-points">
					<li><?php esc_html_e( 'Email and phone from the form are hashed (SHA-256) before leaving the site.', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'Purchases are sent when the order is paid, even if the customer never returns to the thank-you page.', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'Requires the Meta Pixel ID in General.', 'beyond-tracking' ); ?></li>
				</ul>
				<?php
				$this->test_row( 'meta' );
				$this->fold_close();

				// Google Ads enhanced conversions.
				$this->fold_open( 'enhanced', 'megaphone', __( 'Google Ads enhanced conversions', 'beyond-tracking' ), __( 'Adds the email and phone from the contact form, and the customer data of WooCommerce purchases, to the conversion. Google receives them hashed and matches them with signed-in users: more conversions attributed to your ads.', 'beyond-tracking' ), array(), false, 'enhanced', $this->options->is_enhanced_ready() );
				?>
				<div class="bt-fields">
					<?php $this->text_field( 'phone_country', __( 'Default country code', 'beyond-tracking' ), '56', __( 'For phones typed without a country code. Chile 56, Peru 51, Mexico 52, Spain 34.', 'beyond-tracking' ) ); ?>
				</div>
				<ul class="bt-points">
					<li><?php esc_html_e( 'In Google Ads: Goals → Settings → Enhanced conversions for leads → turn it on and choose "Google tag".', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'WooCommerce purchases send the customer data only while this is on.', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'Requires the Google Ads ID in General. No token needed.', 'beyond-tracking' ); ?></li>
				</ul>
				<?php
				$this->fold_close();

				// OpenAI Conversions API (ChatGPT Ads).
				$this->fold_open( 'oai_capi', 'sparkle', __( 'ChatGPT Ads Conversions API (OpenAI)', 'beyond-tracking' ), __( 'Sends WooCommerce purchases (order_created) from the server too, when the order is paid. OpenAI keeps one of each pair with the pixel, so nothing counts twice.', 'beyond-tracking' ), array(), false, 'oai_capi', $this->options->is_oai_capi_ready() );
				?>
				<div class="bt-fields">
					<?php $this->secret_field( 'oai_capi_key', __( 'Conversions API key', 'beyond-tracking' ), __( 'ads.openai.com → Conversions → Data sources → your web Pixel → Conversions API key. It is not the Ads API key.', 'beyond-tracking' ) ); ?>
				</div>
				<ul class="bt-points">
					<li><?php esc_html_e( 'Sends the ad click reference (oppref) and the browser reference (obref) the pixel stored, plus email, phone and name hashed (SHA-256).', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'Only WooCommerce purchases. Requires the ChatGPT Ads Pixel ID in General.', 'beyond-tracking' ); ?></li>
				</ul>
				<?php
				$this->test_row( 'openai' );
				$this->fold_close();

				// GA4 Measurement Protocol.
				$this->fold_open( 'ga4_mp', 'chart', __( 'GA4 Measurement Protocol', 'beyond-tracking' ), __( 'WooCommerce purchases that the browser could not send (closed tab, payment page that never came back) reach GA4 from the server 20 minutes later.', 'beyond-tracking' ), array(), false, 'ga4_mp', $this->options->is_mp_ready() );
				?>
				<div class="bt-fields">
					<?php $this->secret_field( 'ga4_api_secret', __( 'API secret', 'beyond-tracking' ), __( 'GA4 → Admin → Data streams → your website → Measurement Protocol API secrets → Create.', 'beyond-tracking' ) ); ?>
				</div>
				<ul class="bt-points">
					<li><?php esc_html_e( 'Purchases the thank-you page already sent are skipped, so GA4 never counts one twice.', 'beyond-tracking' ); ?></li>
					<li><?php esc_html_e( 'Only WooCommerce purchases. Requires the GA4 Measurement ID in General.', 'beyond-tracking' ); ?></li>
				</ul>
				<?php
				$this->test_row( 'ga4' );
				$this->fold_close();
				?>
			</div>
		</section>
		<?php
	}

	private function panel_privacy() {
		$banner = Beyond_Tracking_Diagnostics::active_consent_plugin();
		$badge  = $banner
			/* translators: %s: cookie banner plugin name. */
			? '<span class="bt-badge bt-badge-ok"><i></i>' . esc_html( sprintf( __( '%s detected', 'beyond-tracking' ), $banner ) ) . '</span>'
			: '<span class="bt-badge bt-badge-idle"><i></i>' . esc_html__( 'No known cookie banner active', 'beyond-tracking' ) . '</span>';

		$example = '<div class="bt-example"><strong>' . esc_html__( 'Lead source', 'beyond-tracking' ) . '</strong>';
		foreach ( Beyond_Tracking_Source::lines(
			array(
				'source'   => 'google',
				'medium'   => 'cpc',
				'campaign' => 'search-brand',
				'gclid'    => 'Cj0KCQ…',
				'landing'  => '/services/',
			)
		) as $label => $value ) {
			$example .= '<span><em>' . esc_html( $label ) . '</em>' . esc_html( $value ) . '</span>';
		}
		$example .= '</div>';
		?>
		<section class="bt-panel" id="bt-panel-privacy" role="tabpanel" aria-labelledby="bt-tab-privacy" hidden>
			<div class="bt-grid">
				<?php
				$this->toggle_card(
					'consent',
					'cookie',
					__( 'Wait for cookie consent', 'beyond-tracking' ),
					__( 'GA4, Google Ads, the Pixel and the ChatGPT Ads pixel start without cookies (Google Consent Mode v2) and switch on when the visitor accepts in the cookie banner. Google models the conversions of those who decline. Works with Complianz, CookieYes, Cookiebot and GDPR Cookie Compliance.', 'beyond-tracking' ),
					false,
					$badge
				);
				$this->toggle_card(
					'lead_source',
					'compass',
					__( 'Lead source in form emails', 'beyond-tracking' ),
					__( 'Remembers where each visitor came from: the campaign (UTM tags), the Google Ads click ID (gclid, gbraid or wbraid), the Meta ad click ID (fbclid), a search or another site. It adds this at the end of the email every contact form sends. The auto-reply to the visitor is left alone.', 'beyond-tracking' ),
					false,
					'',
					$example
				);
				?>
			</div>
		</section>
		<?php
	}

	private function panel_health( array $checks ) {
		$log = Beyond_Tracking_Server::get_log();
		$map = array(
			'ok'   => __( 'OK', 'beyond-tracking' ),
			'warn' => __( 'Review', 'beyond-tracking' ),
			'bad'  => __( 'Fix', 'beyond-tracking' ),
			'idle' => __( 'Note', 'beyond-tracking' ),
		);
		$order = array( 'bad' => 0, 'warn' => 1, 'idle' => 2, 'ok' => 3 );
		usort(
			$checks,
			function ( $a, $b ) use ( $order ) {
				return $order[ $a['status'] ] - $order[ $b['status'] ];
			}
		);
		?>
		<section class="bt-panel" id="bt-panel-health" role="tabpanel" aria-labelledby="bt-tab-health" hidden>
			<div class="bt-card">
				<div class="bt-card-head">
					<span class="bt-icon"><?php echo self::icon( 'activity' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="bt-card-title"><?php esc_html_e( 'Setup checks', 'beyond-tracking' ); ?></span>
				</div>
				<ul class="bt-checks">
					<?php foreach ( $checks as $check ) : ?>
						<li class="is-<?php echo esc_attr( $check['status'] ); ?>">
							<span class="bt-dot" aria-hidden="true"></span>
							<span class="bt-check-main">
								<strong><?php echo esc_html( $check['title'] ); ?></strong>
								<small><?php echo esc_html( $check['text'] ); ?></small>
							</span>
							<span class="bt-pill bt-pill-<?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( $map[ $check['status'] ] ); ?></span>
							<?php if ( 'ok' !== $check['status'] && 'health' !== $check['tab'] ) : ?>
								<button type="button" class="bt-link" data-goto="<?php echo esc_attr( $check['tab'] ); ?>"><?php esc_html_e( 'Go', 'beyond-tracking' ); ?></button>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>

			<div class="bt-card">
				<div class="bt-card-head">
					<span class="bt-icon"><?php echo self::icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="bt-card-title"><?php esc_html_e( 'Homepage check', 'beyond-tracking' ); ?></span>
					<button type="button" class="bt-btn bt-btn-ghost" id="bt-scan"><?php esc_html_e( 'Check now', 'beyond-tracking' ); ?></button>
				</div>
				<p class="bt-help"><?php esc_html_e( 'Opens the homepage as a visitor and counts the tags in it: the same GA4, Ads or Pixel ID loaded twice, tags added by other plugins or the theme, Google Tag Manager.', 'beyond-tracking' ); ?></p>
				<p class="bt-status" id="bt-scan-status" aria-live="polite"></p>
				<ul class="bt-checks" id="bt-scan-rows"></ul>
			</div>

			<div class="bt-card">
				<div class="bt-card-head">
					<span class="bt-icon"><?php echo self::icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="bt-card-title"><?php esc_html_e( 'Server events log', 'beyond-tracking' ); ?></span>
					<?php if ( $log ) : ?>
						<button type="button" class="bt-btn bt-btn-ghost" id="bt-clear-log"><?php esc_html_e( 'Clear', 'beyond-tracking' ); ?></button>
					<?php endif; ?>
				</div>
				<p class="bt-help"><?php esc_html_e( 'The last 50 requests to the Meta Conversions API and the GA4 Measurement Protocol, with Meta\'s or Google\'s answer.', 'beyond-tracking' ); ?></p>
				<?php if ( $log ) : ?>
					<div class="bt-table-wrap">
						<table class="bt-log">
							<thead>
								<tr>
									<th><?php esc_html_e( 'When', 'beyond-tracking' ); ?></th>
									<th><?php esc_html_e( 'Where', 'beyond-tracking' ); ?></th>
									<th><?php esc_html_e( 'Event', 'beyond-tracking' ); ?></th>
									<th><?php esc_html_e( 'Result', 'beyond-tracking' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $log as $row ) : ?>
									<tr>
										<td><?php echo esc_html( wp_date( 'j M · H:i', (int) $row['t'] ) ); ?></td>
										<td><?php echo esc_html( 'ga4' === $row['c'] ? 'GA4' : ( 'openai' === $row['c'] ? 'OpenAI' : 'Meta' ) ); ?></td>
										<td><code><?php echo esc_html( $row['e'] ); ?></code></td>
										<td><span class="bt-pill bt-pill-<?php echo $row['ok'] ? 'ok' : 'bad'; ?>"><?php echo $row['ok'] ? esc_html__( 'Sent', 'beyond-tracking' ) : esc_html__( 'Error', 'beyond-tracking' ); ?></span> <small><?php echo esc_html( $row['m'] ); ?></small></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php else : ?>
					<p class="bt-empty"><?php esc_html_e( 'Nothing yet. Events appear here once an API is on and someone interacts with the site.', 'beyond-tracking' ); ?></p>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Building blocks
	 * ------------------------------------------------------------------ */

	private function name( $key ) {
		return Beyond_Tracking_Options::OPTION_NAME . '[' . $key . ']';
	}

	/**
	 * Stat tile in the header.
	 */
	private function tile( $icon, $label, $value, $foot ) {
		?>
		<div class="bt-glass bt-tile">
			<span class="bt-tile-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
			<span class="bt-tile-label"><?php echo esc_html( $label ); ?></span>
			<strong class="bt-tile-value"><?php echo esc_html( $value ); ?></strong>
			<?php if ( '' !== $foot ) : ?><span class="bt-tile-foot"><?php echo esc_html( $foot ); ?></span><?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Card with one ID field and a status badge.
	 */
	private function field_card( $key, $icon, $label, $placeholder, $help, $pattern, $required = false ) {
		$value = trim( (string) $this->v[ $key ] );
		$valid = '' !== $value && preg_match( $pattern, $value );
		?>
		<div class="bt-card bt-card-field<?php echo $valid ? ' is-on' : ''; ?>">
			<div class="bt-card-head">
				<span class="bt-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<label class="bt-card-title" for="bt-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?><?php if ( $required ) : ?> <span class="bt-req" aria-hidden="true">*</span><?php endif; ?></label>
				<?php if ( $valid ) : ?>
					<span class="bt-pill bt-pill-ok"><?php esc_html_e( 'Connected', 'beyond-tracking' ); ?></span>
				<?php elseif ( '' !== $value ) : ?>
					<span class="bt-pill bt-pill-bad"><?php esc_html_e( 'Check format', 'beyond-tracking' ); ?></span>
				<?php endif; ?>
			</div>
			<input type="text" class="bt-input bt-mono" id="bt-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $this->name( $key ) ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off" spellcheck="false">
			<p class="bt-help"><?php echo esc_html( $help ); ?></p>
		</div>
		<?php
	}

	/**
	 * Setting card with a switch.
	 */
	private function toggle_card( $key, $icon, $label, $help, $wide = false, $badge = '', $extra = '' ) {
		$on = '1' === (string) $this->v[ $key ];
		?>
		<div class="bt-card bt-setting<?php echo $on ? ' is-on' : ''; ?><?php echo $wide ? ' bt-span-2' : ''; ?>">
			<label class="bt-card-head bt-toggle">
				<span class="bt-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="bt-card-title"><?php echo esc_html( $label ); ?></span>
				<input type="checkbox" name="<?php echo esc_attr( $this->name( $key ) ); ?>" value="1" <?php checked( $on ); ?>>
				<span class="bt-switch" aria-hidden="true"></span>
			</label>
			<p class="bt-help"><?php echo esc_html( $help ); ?></p>
			<?php echo $badge; // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_html. ?>
			<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_html. ?>
		</div>
		<?php
	}

	/**
	 * Opens a collapsible card. With $switch, the card has its own on/off switch, and turning it
	 * on opens the card. Closed by default unless $open.
	 *
	 * @param string   $id     Card ID.
	 * @param string   $icon   Icon name.
	 * @param string   $title  Title.
	 * @param string   $sub    One-line description.
	 * @param string[] $pills  Destination labels (GA4, Ads, Meta).
	 * @param bool     $open   Open on load.
	 * @param string   $switch Setting key of the card's switch.
	 * @param bool     $ready  The switch is on and the setup complete.
	 */
	private function fold_open( $id, $icon, $title, $sub, array $pills = array(), $open = false, $switch = '', $ready = false ) {
		$on = '' !== $switch && '1' === (string) $this->v[ $switch ];
		if ( $on && ! $ready ) {
			$open = true; // On but incomplete: show what is missing.
		}
		$active = '' === $switch ? ! empty( $pills ) : $on;
		?>
		<div class="bt-card bt-fold<?php echo $active ? ' is-on' : ''; ?><?php echo $open ? ' is-open' : ''; ?>" id="bt-fold-<?php echo esc_attr( $id ); ?>">
			<div class="bt-fold-head">
				<button type="button" class="bt-fold-toggle" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="bt-fold-body-<?php echo esc_attr( $id ); ?>">
					<span class="bt-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					<span class="bt-fold-text">
						<span class="bt-card-title"><?php echo esc_html( $title ); ?></span>
						<span class="bt-fold-sub"><?php echo esc_html( $sub ); ?></span>
					</span>
				</button>
				<?php if ( $pills ) : ?>
					<span class="bt-pills"><?php foreach ( $pills as $pill ) : ?><span class="bt-tag"><?php echo esc_html( $pill ); ?></span><?php endforeach; ?></span>
				<?php endif; ?>
				<?php if ( '' !== $switch ) : ?>
					<?php if ( $on && ! $ready ) : ?>
						<span class="bt-pill bt-pill-warn"><?php esc_html_e( 'Incomplete', 'beyond-tracking' ); ?></span>
					<?php elseif ( $ready ) : ?>
						<span class="bt-pill bt-pill-ok"><?php esc_html_e( 'Active', 'beyond-tracking' ); ?></span>
					<?php endif; ?>
					<label class="bt-toggle" title="<?php esc_attr_e( 'On / off', 'beyond-tracking' ); ?>">
						<input type="checkbox" name="<?php echo esc_attr( $this->name( $switch ) ); ?>" value="1" <?php checked( $on ); ?> aria-label="<?php echo esc_attr( $title ); ?>">
						<span class="bt-switch" aria-hidden="true"></span>
					</label>
				<?php endif; ?>
				<button type="button" class="bt-chevron" tabindex="-1" aria-hidden="true"><?php echo self::icon( 'chevron' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></button>
			</div>
			<div class="bt-fold-body" id="bt-fold-body-<?php echo esc_attr( $id ); ?>">
		<?php
	}

	private function fold_close() {
		?>
			</div>
		</div>
		<?php
	}

	/**
	 * Where an event goes: GA4 always, Ads with a label, Meta and ChatGPT Ads with their pixels.
	 *
	 * @return string[]
	 */
	private function pills( $key, $meta_event, $openai_event = '' ) {
		$pills = array();
		if ( '' !== trim( $this->v['ga4_id'] ) ) {
			$pills[] = 'GA4';
		}
		if ( '' !== trim( (string) $this->v[ $key . '_send_to' ] ) ) {
			$pills[] = 'Ads';
		}
		if ( '' !== trim( $this->v['fb_pixel_id'] ) ) {
			$pills[] = 'Meta · ' . $meta_event;
		}
		if ( '' !== trim( $this->v['oai_pixel_id'] ) && '' !== $openai_event ) {
			$pills[] = 'ChatGPT · ' . $openai_event;
		}
		return $pills;
	}

	/**
	 * GA4 event name + Google Ads label of a click/form event.
	 */
	private function event_fields( $key ) {
		?>
		<div class="bt-fields">
			<?php
			$this->text_field( $key . '_event', __( 'GA4 event name', 'beyond-tracking' ), $this->options->defaults()[ $key . '_event' ], '' );
			$this->text_field( $key . '_send_to', __( 'Google Ads label (send_to)', 'beyond-tracking' ), 'AW-123456789/AbCdEfGh', __( 'Empty = no Google Ads conversion.', 'beyond-tracking' ) );
			?>
		</div>
		<?php
	}

	private function text_field( $key, $label, $placeholder, $help, $wide = false, $after = '' ) {
		?>
		<div class="bt-field<?php echo $wide ? ' bt-field-wide' : ''; ?>">
			<label for="bt-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="text" class="bt-input" id="bt-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $this->name( $key ) ); ?>" value="<?php echo esc_attr( (string) $this->v[ $key ] ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off" spellcheck="false">
			<?php if ( '' !== $help ) : ?><small><?php echo esc_html( $help ); ?></small><?php endif; ?>
			<?php echo $after; // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_html/esc_attr. ?>
		</div>
		<?php
	}

	/**
	 * Secret field: the saved value is never printed. Shows its last 4 characters.
	 */
	private function secret_field( $key, $label, $help ) {
		$saved = trim( (string) $this->v[ $key ] );
		?>
		<div class="bt-field bt-field-wide">
			<label for="bt-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="password" class="bt-input bt-mono" id="bt-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $this->name( $key ) ); ?>" value="" placeholder="<?php echo $saved ? esc_attr__( 'Saved. Type a new one to replace it.', 'beyond-tracking' ) : ''; ?>" autocomplete="new-password" spellcheck="false">
			<input type="hidden" name="<?php echo esc_attr( $this->name( '_clear_' . $key ) ); ?>" value="" class="bt-clear-flag">
			<small>
				<?php if ( $saved ) : ?>
					<span class="bt-saved">
						<?php
						/* translators: %s: last four characters of the saved secret. */
						echo esc_html( sprintf( __( 'Saved, ends in %s.', 'beyond-tracking' ), substr( $saved, -4 ) ) );
						?>
					</span>
					<button type="button" class="bt-link bt-clear-secret"><?php esc_html_e( 'Delete', 'beyond-tracking' ); ?></button>
				<?php endif; ?>
				<?php echo esc_html( $help ); ?>
			</small>
		</div>
		<?php
	}

	private function test_row( $which ) {
		?>
		<div class="bt-test">
			<button type="button" class="bt-btn bt-btn-ghost bt-test-btn" data-which="<?php echo esc_attr( $which ); ?>"><?php echo self::icon( 'zap' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'Test connection', 'beyond-tracking' ); ?></button>
			<span class="bt-test-result" aria-live="polite"></span>
		</div>
		<?php
	}

	/**
	 * Inline SVG icons (24×24, stroke). Returns HTML.
	 */
	public static function icon( $name ) {
		$paths = array(
			'target'    => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
			'chart'     => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
			'megaphone' => '<path d="M3 11v2a1 1 0 0 0 1 1h3l6 4V6L7 10H4a1 1 0 0 0-1 1z"/><path d="M16.5 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12"/>',
			'users'     => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/>',
			'server'    => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
			'sliders'   => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
			'zap'       => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
			'cart'      => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 12.4a1 1 0 0 0 1 .8h9.6a1 1 0 0 0 1-.8L21 7H6"/>',
			'plug'      => '<path d="M9 2v5M15 2v5M6 7h12v4a6 6 0 0 1-12 0zM12 17v5"/>',
			'shield'    => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
			'activity'  => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
			'bug'       => '<rect x="7" y="7" width="10" height="13" rx="5"/><path d="M9 7a3 3 0 0 1 6 0M3 13h4M17 13h4M4 8l3 2M20 8l-3 2M4 19l3-2M20 19l-3-2M12 11v9"/>',
			'message'   => '<path d="M4 20l1.4-4.2A8 8 0 1 1 8.6 19z"/><path d="M9 10h.01M12 10h.01M15 10h.01"/>',
			'phone'     => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
			'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
			'file'      => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
			'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 13h18"/>',
			'funnel'    => '<path d="M3 4h18l-7 9v6l-4 2v-8z"/>',
			'send'      => '<path d="M22 2 11 13M22 2l-7 20-4-9-9-4z"/>',
			'cookie'    => '<path d="M21 12.5A9 9 0 1 1 11.5 3a3 3 0 0 0 3.5 3.5 3 3 0 0 0 3.5 3.5 3 3 0 0 0 2.5 2.5z"/><path d="M8.5 9.5h.01M15.5 15.5h.01M10 15h.01M12 12h.01"/>',
			'compass'   => '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5z"/>',
			'search'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
			'list'      => '<path d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
			'chevron'   => '<path d="m6 9 6 6 6-6"/>',
			'sparkle'   => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
		);
		$path = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['target'];
		return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg>';
	}
}
