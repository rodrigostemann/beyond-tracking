<?php
/**
 * Settings page (Settings → Beyond Tracking).
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Admin {

	/** Kept from earlier versions so existing links and bookmarks keep working. */
	const PAGE_SLUG = 'ctm-settings';

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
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

	/* ------------------------------------------------------------------
	 * Rendering helpers
	 * ------------------------------------------------------------------ */

	private function field_name( $key ) {
		return Beyond_Tracking_Options::OPTION_NAME . '[' . $key . ']';
	}

	private function checkmark( $has_value ) {
		return $has_value
			? '<span class="dashicons dashicons-yes" style="color:#46b450;margin-left:4px;vertical-align:middle" aria-hidden="true"></span>'
			: '';
	}

	/**
	 * Renders a text input row.
	 *
	 * @param array  $values      Current settings.
	 * @param string $key         Setting key.
	 * @param string $label       Row label.
	 * @param string $placeholder Input placeholder.
	 * @param string $description Optional help text (may contain basic HTML).
	 * @param bool   $required    Shows a required marker.
	 */
	private function text_row( $values, $key, $label, $placeholder = '', $description = '', $required = false ) {
		$value = isset( $values[ $key ] ) ? $values[ $key ] : '';
		?>
		<tr>
			<th scope="row">
				<label for="bt-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
				<?php if ( $required ) : ?><span style="color:#d63638">*</span><?php endif; ?>
			</th>
			<td>
				<input type="text" class="regular-text" id="bt-<?php echo esc_attr( $key ); ?>"
					name="<?php echo esc_attr( $this->field_name( $key ) ); ?>"
					placeholder="<?php echo esc_attr( $placeholder ); ?>"
					value="<?php echo esc_attr( $value ); ?>" />
				<?php echo $this->checkmark( '' !== trim( $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup. ?>
				<?php if ( $description ) : ?>
					<p class="description"><?php echo wp_kses_post( $description ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private function section_row( $title, $description = '' ) {
		?>
		<tr>
			<th colspan="2">
				<h2><?php echo esc_html( $title ); ?></h2>
				<?php if ( $description ) : ?>
					<p class="description" style="font-weight:normal"><?php echo wp_kses_post( $description ); ?></p>
				<?php endif; ?>
			</th>
		</tr>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$values = $this->options->all();

		$click_sections = array(
			'whatsapp' => __( 'WhatsApp click', 'beyond-tracking' ),
			'call'     => __( 'Phone call click', 'beyond-tracking' ),
			'email'    => __( 'Email click', 'beyond-tracking' ),
			'form'     => __( 'Form submission', 'beyond-tracking' ),
		);
		?>
		<div class="wrap">
			<h1>Beyond Tracking</h1>
			<form method="post" action="options.php">
				<?php settings_fields( Beyond_Tracking_Options::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">

					<?php
					$this->section_row( __( 'Base IDs', 'beyond-tracking' ) );
					$this->text_row( $values, 'ga4_id', __( 'GA4 Measurement ID', 'beyond-tracking' ), 'G-XXXXXXX', '', true );
					$this->text_row( $values, 'ads_id', __( 'Google Ads global ID', 'beyond-tracking' ), 'AW-XXXXXXXX' );
					$this->text_row( $values, 'fb_pixel_id', __( 'Meta (Facebook) Pixel ID', 'beyond-tracking' ), '123456789012345' );
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Debug mode (admins only)', 'beyond-tracking' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'debug' ) ); ?>" value="1" <?php checked( $values['debug'], '1' ); ?> />
								<?php
								/* translators: %s: console.log() */
								printf( esc_html__( 'Print %s for every event', 'beyond-tracking' ), '<code>console.log()</code>' );
								?>
							</label>
						</td>
					</tr>

					<?php
					foreach ( $click_sections as $key => $title ) {
						$this->section_row( $title );
						$this->text_row( $values, $key . '_event', __( 'GA4 event name', 'beyond-tracking' ), $values[ $key . '_event' ] );
						$this->text_row( $values, $key . '_send_to', __( 'Google Ads "send_to"', 'beyond-tracking' ), 'AW-XXXXXXX/XXXXXXX' );
					}

					$this->section_row( __( 'Selectors', 'beyond-tracking' ) );
					$this->text_row(
						$values,
						'whatsapp_selector',
						__( 'Extra WhatsApp selectors', 'beyond-tracking' ),
						'#my-chatbot-button, .other-button',
						__( 'For chatbots or custom WhatsApp buttons that are not a wa.me link or Joinchat. Separate with commas.', 'beyond-tracking' )
					);
					$this->text_row(
						$values,
						'form_selector',
						__( 'Form CSS selector', 'beyond-tracking' ),
						'.form_class, #form_id, form',
						__( 'With Contact Form 7 (a selector containing "wpcf7") only successful submissions are counted.', 'beyond-tracking' )
					);

					$this->section_row(
						__( 'Meta-only forms', 'beyond-tracking' ),
						__( 'For forms that are not sales leads but feed a Meta campaign, such as a job application. They send the event to the Pixel and an informational event to GA4. <strong>They never send a Google Ads conversion.</strong> Do not mark the GA4 event as a key event.', 'beyond-tracking' )
					);
					$this->text_row(
						$values,
						'form_meta_selector',
						__( 'CSS selector', 'beyond-tracking' ),
						'#joinForm, form.application',
						__( 'Do not repeat a form that is already in the form selector above: it would be counted twice.', 'beyond-tracking' )
					);
					$this->text_row(
						$values,
						'form_meta_event',
						__( 'Pixel event', 'beyond-tracking' ),
						'SubmitApplication',
						__( 'The event the Meta campaign optimizes for. Standard events: <code>SubmitApplication</code>, <code>Contact</code>, <code>Lead</code>, <code>CompleteRegistration</code>. Any other name is sent as a custom event. Several events can be separated by commas, e.g. during a transition: <code>SubmitApplication, Contact</code>. Note: the main form already sends <code>Contact</code> and WhatsApp sends <code>Lead</code>; repeating them here mixes the counts in Meta.', 'beyond-tracking' )
					);
					$this->text_row(
						$values,
						'form_meta_ga4',
						__( 'GA4 event (informational)', 'beyond-tracking' ),
						'postulacion',
						__( 'Leave empty to send nothing to GA4.', 'beyond-tracking' )
					);

					$this->section_row( __( 'WooCommerce purchase', 'beyond-tracking' ) );
					if ( class_exists( 'WooCommerce' ) ) :
						$this->text_row( $values, 'purchase_event', __( 'GA4 event name', 'beyond-tracking' ), 'purchase' );
						$this->text_row( $values, 'purchase_send_to', __( 'Google Ads "send_to"', 'beyond-tracking' ), 'AW-XXXXXXX/XXXXXXX' );
						?>
						<tr>
							<th scope="row"><?php esc_html_e( 'E-commerce funnel', 'beyond-tracking' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $this->field_name( 'ecommerce' ) ); ?>" value="1" <?php checked( $values['ecommerce'], '1' ); ?> />
									<?php
									echo wp_kses_post( __( 'Send <code>view_item</code>, <code>add_to_cart</code> and <code>begin_checkout</code> to GA4/Ads, and <code>ViewContent</code>, <code>AddToCart</code> and <code>InitiateCheckout</code> to the Pixel', 'beyond-tracking' ) );
									?>
								</label>
							</td>
						</tr>
					<?php else : ?>
						<tr>
							<td colspan="2"><?php esc_html_e( 'WooCommerce is not active. Activate it to enable sales tracking.', 'beyond-tracking' ); ?></td>
						</tr>
					<?php endif; ?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
