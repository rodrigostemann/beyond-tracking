<?php
/**
 * Server-side events: Meta Conversions API, OpenAI Conversions API (ChatGPT Ads) and the GA4
 * Measurement Protocol.
 *
 * Browser events (WhatsApp, phone, email, forms) reach the server through a small REST
 * endpoint and are forwarded to Meta with the same event_id the Pixel used, so Meta counts
 * each one once. WooCommerce purchases are sent from the order itself when it is paid, which
 * also covers customers who never return to the thank-you page. ChatGPT Ads gets the paid
 * purchase the same way, with the ID its pixel used on the thank-you page.
 *
 * Every request to Meta, OpenAI or Google is written to a short log (last 50) shown in the
 * Diagnostics tab. Nothing here ever runs in a loop: one request per event, 5 s timeout,
 * no retries.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Server {

	const REST_NAMESPACE = 'beyond-tracking/v1';
	const LOG_OPTION     = 'beyond_tracking_log';
	const LOG_MAX        = 50;
	const ORDER_CONTEXT  = '_bt_context';
	const ORDER_CAPI     = '_bt_capi_purchase';
	const ORDER_MP       = '_bt_mp_purchase';
	const ORDER_OAI      = '_bt_oai_purchase';
	const OPENAI_EVENTS  = 'https://bzr.openai.com/v1/events';
	const MP_CHECK_HOOK  = 'beyond_tracking_mp_check';
	const MP_DELAY       = 1200; // 20 minutes: time for the thank-you page to send the purchase first.
	const RATE_LIMIT     = 30;   // Browser events per IP every 10 minutes.
	const RATE_LIMIT_ALL = 500;  // Browser events per hour for the whole site (filter beyond_tracking_hourly_limit).

	/** Cloudflare networks (cloudflare.com/ips). Only from these is CF-Connecting-IP trusted. */
	const CLOUDFLARE = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
		'2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/** Meta standard events. Anything else goes as a custom event. */
	const META_STANDARD = array( 'Contact', 'SubmitApplication', 'Lead', 'CompleteRegistration', 'Schedule', 'FindLocation', 'Subscribe', 'StartTrial', 'Donate', 'CustomizeProduct', 'Purchase', 'PageView' );

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'plugins_loaded', array( $this, 'maybe_hook_woocommerce' ) );
		add_action( self::MP_CHECK_HOOK, array( $this, 'mp_check' ) );
	}

	/**
	 * Meta Graph API version. Meta keeps each version for about two years and serves calls to
	 * an expired one with the oldest version still available.
	 */
	public static function graph_version() {
		return (string) apply_filters( 'beyond_tracking_graph_version', 'v23.0' );
	}

	/* ------------------------------------------------------------------
	 * Browser events
	 * ------------------------------------------------------------------ */

	public function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/event',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_event' ),
				'permission_callback' => '__return_true', // Public on purpose: visitors are not logged in. Guarded below.
			)
		);
	}

	/**
	 * Receives an event from the browser and forwards it to the Conversions API.
	 *
	 * Guards: the feature must be on, the request must come from this site, an IP may send at
	 * most RATE_LIMIT events every 10 minutes, every event_id is accepted once and only the
	 * event names configured in the plugin are forwarded.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function rest_event( $request ) {
		if ( ! $this->options->is_capi_ready() ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}
		if ( ! $this->same_site( $request ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		// Per visitor, and a ceiling for the whole site so a flood from many addresses cannot
		// fill the Pixel with fake events.
		$rate = 'bt_rate_' . md5( self::client_ip() );
		$hits = (int) get_transient( $rate );
		$all  = 'bt_rate_all_' . gmdate( 'YmdH' );
		$sum  = (int) get_transient( $all );
		if ( $hits >= self::RATE_LIMIT || $sum >= (int) apply_filters( 'beyond_tracking_hourly_limit', self::RATE_LIMIT_ALL ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 429 );
		}
		set_transient( $rate, $hits + 1, 10 * MINUTE_IN_SECONDS );
		set_transient( $all, $sum + 1, HOUR_IN_SECONDS );

		$body     = $request->get_json_params();
		$body     = is_array( $body ) ? $body : array();
		$event_id = preg_replace( '/[^A-Za-z0-9_.-]/', '', self::scalar( $body, 'id' ) );
		$names    = isset( $body['events'] ) && is_array( $body['events'] ) ? array_slice( array_values( $body['events'] ), 0, 3 ) : array();
		$url      = esc_url_raw( substr( self::scalar( $body, 'url' ), 0, 2000 ) );

		if ( '' === $event_id || strlen( $event_id ) > 64 || ! $names ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		if ( $this->options->is_on( 'consent' ) && empty( $body['consent'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'reason' => 'consent' ), 200 );
		}

		$allowed = $this->allowed_event_names();
		$events  = array();
		foreach ( $names as $i => $name ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) ) {
				continue;
			}
			$events[] = array(
				'event_name'       => $name,
				'event_time'       => time(),
				'event_id'         => 0 === $i ? $event_id : $event_id . '_' . $i,
				'event_source_url' => $url,
				'action_source'    => 'website',
				'user_data'        => $this->browser_user_data( $body, $url ),
			);
		}
		if ( ! $events ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}

		// Each event ID is forwarded once.
		$seen = 'bt_evt_' . md5( $event_id );
		if ( get_transient( $seen ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
		}
		set_transient( $seen, 1, DAY_IN_SECONDS );

		$ok = $this->send_meta( $events );
		return new WP_REST_Response( array( 'ok' => $ok ), 200 );
	}

	/**
	 * The request must come from a page of this site (Origin, or Referer when there is no Origin).
	 */
	private function same_site( $request ) {
		$home   = wp_parse_url( home_url(), PHP_URL_HOST );
		$origin = $request->get_header( 'origin' );
		$origin = $origin ? $origin : $request->get_header( 'referer' );
		$host   = $origin ? wp_parse_url( $origin, PHP_URL_HOST ) : '';
		return $host && $home && strtolower( preg_replace( '/^www\./', '', $host ) ) === strtolower( preg_replace( '/^www\./', '', $home ) );
	}

	/**
	 * Event names the browser may ask for: the ones the plugin itself sends to the Pixel.
	 *
	 * @return string[]
	 */
	private function allowed_event_names() {
		$names = array( 'Lead', 'Contact', $this->options->get( 'call_event' ), $this->options->get( 'email_event' ) );
		foreach ( explode( ',', $this->options->get( 'form_meta_event' ) ) as $name ) {
			$names[] = trim( $name );
		}
		return array_values( array_filter( $names ) );
	}

	/**
	 * Customer information for an event sent by the browser. Email and phone come from the
	 * form (only when the person typed them) and are hashed here; Meta never receives them
	 * in plain text.
	 */
	private function browser_user_data( array $body, $url ) {
		$data = $this->context_user_data( self::request_context( $url ) );

		$email = substr( trim( self::scalar( $body, 'email' ) ), 0, 254 );
		if ( '' !== $email && is_email( $email ) ) {
			$data['em'] = array( self::hash( strtolower( $email ) ) );
		}
		$phone = substr( self::scalar( $body, 'phone' ), 0, 40 );
		if ( '' !== $phone ) {
			$phone = self::normalize_phone( $phone, $this->options->get( 'phone_country' ) );
			if ( '' !== $phone ) {
				$data['ph'] = array( self::hash( $phone ) );
			}
		}
		return $data;
	}

	/**
	 * Browser context of the current request: IP, user agent and the Meta and GA cookies.
	 * Stored with each WooCommerce order, because the order is paid in a later request.
	 *
	 * @param string $url Page URL, used to rebuild the Meta click ID (fbclid) when the cookie is missing.
	 * @return array<string,string>
	 */
	public static function request_context( $url = '' ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$fbc = isset( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '';
		if ( '' === $fbc && $url ) {
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			parse_str( (string) $query, $params );
			if ( ! empty( $params['fbclid'] ) ) {
				$fbc = 'fb.1.' . (int) ( microtime( true ) * 1000 ) . '.' . sanitize_text_field( $params['fbclid'] );
			}
		}
		$context = array(
			'ip'      => self::client_ip(),
			'ua'      => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 400 ) : '',
			'fbp'     => isset( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '',
			'fbc'     => $fbc,
			'ga'      => isset( $_COOKIE['_ga'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) ) : '',
			// ChatGPT Ads: ad click reference and browser reference, both set by the OpenAI pixel.
			'oppref'  => isset( $_COOKIE['__oppref'] ) ? substr( sanitize_text_field( wp_unslash( $_COOKIE['__oppref'] ) ), 0, 500 ) : '',
			'obref'   => isset( $_COOKIE['__obref'] ) ? substr( sanitize_text_field( wp_unslash( $_COOKIE['__obref'] ) ), 0, 200 ) : '',
			'consent' => isset( $_COOKIE['bt_consent'] ) ? sanitize_key( wp_unslash( $_COOKIE['bt_consent'] ) ) : '',
		);
		// phpcs:enable
		return $context;
	}

	private function context_user_data( array $context ) {
		$data = array();
		if ( ! empty( $context['ip'] ) ) {
			$data['client_ip_address'] = $context['ip'];
		}
		if ( ! empty( $context['ua'] ) ) {
			$data['client_user_agent'] = $context['ua'];
		}
		if ( ! empty( $context['fbp'] ) ) {
			$data['fbp'] = $context['fbp'];
		}
		if ( ! empty( $context['fbc'] ) ) {
			$data['fbc'] = $context['fbc'];
		}
		return $data;
	}

	/* ------------------------------------------------------------------
	 * WooCommerce purchases
	 * ------------------------------------------------------------------ */

	public function maybe_hook_woocommerce() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		// Classic checkout and the block checkout.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'store_context' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'store_context' ) );
		// Paid orders.
		add_action( 'woocommerce_order_status_processing', array( $this, 'order_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'order_paid' ) );
	}

	/**
	 * Keeps the buyer's browser context with the order (IP, user agent, cookies).
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function store_context( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$url = wp_get_referer();
		$order->update_meta_data( self::ORDER_CONTEXT, wp_json_encode( self::request_context( $url ? $url : '' ) ) );
	}

	/**
	 * A paid order: Purchase to the Conversions API right away (Meta removes the duplicate of
	 * the Pixel through the shared event_id), and a check in 20 minutes for GA4.
	 *
	 * @param int $order_id Order ID.
	 */
	public function order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		// Only orders placed on the site after this version was installed (they carry the
		// browser context) and paid in the last 48 hours: Meta matches duplicates within 48 hours,
		// so an old order changing status never counts twice. Orders created in the admin are skipped.
		if ( ! $order || '' === (string) $order->get_meta( self::ORDER_CONTEXT ) || 'admin' === $order->get_created_via() ) {
			return;
		}
		$paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		if ( ! $paid || $paid->getTimestamp() < time() - 2 * DAY_IN_SECONDS ) {
			return;
		}
		$context = $this->order_context( $order );
		$denied  = $this->options->is_on( 'consent' ) && '1' !== $context['consent'];

		if ( $this->options->is_capi_ready() && ! $order->get_meta( self::ORDER_CAPI ) && ! $denied ) {
			$order->update_meta_data( self::ORDER_CAPI, time() );
			$order->save_meta_data();
			$this->send_meta( array( $this->purchase_event( $order, $context ) ) );
		}

		if ( $this->options->is_oai_capi_ready() && ! $order->get_meta( self::ORDER_OAI ) && ! $denied ) {
			$order->update_meta_data( self::ORDER_OAI, time() );
			$order->save_meta_data();
			$this->send_openai( array( $this->openai_purchase_event( $order, $context ) ) );
		}

		if ( $this->options->is_mp_ready() && ! $order->get_meta( self::ORDER_MP ) && ! $denied
			&& ! wp_next_scheduled( self::MP_CHECK_HOOK, array( (int) $order_id ) ) ) {
			wp_schedule_single_event( time() + self::MP_DELAY, self::MP_CHECK_HOOK, array( (int) $order_id ) );
		}
	}

	/**
	 * GA4 backup: when the thank-you page did not send the purchase (closed tab, payment page
	 * that never comes back), it is sent through the Measurement Protocol. Purchases the
	 * browser already sent are left alone, so GA4 never counts one twice.
	 *
	 * @param int $order_id Order ID.
	 */
	public function mp_check( $order_id ) {
		if ( ! class_exists( 'WooCommerce' ) || ! $this->options->is_mp_ready() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::ORDER_MP ) || $order->get_meta( Beyond_Tracking_WooCommerce::ORDER_META ) ) {
			return;
		}
		$order->update_meta_data( self::ORDER_MP, time() );
		$order->save_meta_data();

		$context = $this->order_context( $order );
		$items   = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'item_id'   => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
				'item_name' => $item->get_name(),
				'quantity'  => (int) $item->get_quantity(),
				'price'     => (float) wc_format_decimal( $order->get_item_total( $item, true, false ) ),
			);
		}
		$name = $this->options->get( 'purchase_event' );

		$this->send_ga4(
			self::ga_client_id( $context['ga'] ),
			array(
				'name'   => '' !== $name ? $name : 'purchase',
				'params' => array(
					'transaction_id'       => $order->get_order_number(),
					'currency'             => $order->get_currency(),
					'value'                => (float) $order->get_total(),
					'items'                => $items,
					'engagement_time_msec' => 1,
				),
			)
		);
	}

	private function order_context( $order ) {
		$context = json_decode( (string) $order->get_meta( self::ORDER_CONTEXT ), true );
		return wp_parse_args( is_array( $context ) ? $context : array(), array( 'ip' => '', 'ua' => '', 'fbp' => '', 'fbc' => '', 'ga' => '', 'oppref' => '', 'obref' => '', 'consent' => '' ) );
	}

	/**
	 * Purchase event with the buyer's data hashed (email, phone, name, city, region, postcode, country).
	 */
	private function purchase_event( $order, array $context ) {
		$data = $this->context_user_data( $context );

		$fields = array(
			'em'      => strtolower( trim( $order->get_billing_email() ) ),
			'ph'      => self::normalize_phone( $order->get_billing_phone(), $this->options->get( 'phone_country' ) ),
			'fn'      => self::lower( $order->get_billing_first_name() ),
			'ln'      => self::lower( $order->get_billing_last_name() ),
			'ct'      => preg_replace( '/[^a-z]/', '', self::lower( remove_accents( $order->get_billing_city() ) ) ),
			'st'      => preg_replace( '/[^a-z]/', '', self::lower( remove_accents( $order->get_billing_state() ) ) ),
			'zp'      => preg_replace( '/\s+/', '', self::lower( $order->get_billing_postcode() ) ),
			'country' => self::lower( $order->get_billing_country() ),
		);
		foreach ( $fields as $key => $value ) {
			if ( '' !== $value ) {
				$data[ $key ] = array( self::hash( $value ) );
			}
		}
		if ( $order->get_customer_id() ) {
			$data['external_id'] = array( self::hash( (string) $order->get_customer_id() ) );
		}

		$contents = array();
		foreach ( $order->get_items() as $item ) {
			$contents[] = array(
				'id'       => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
				'quantity' => (int) $item->get_quantity(),
			);
		}

		return array(
			'event_name'       => 'Purchase',
			'event_time'       => $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time(),
			// Same ID the Pixel uses on the thank-you page (Beyond_Tracking_WooCommerce::print_purchase).
			'event_id'         => 'wc_order_' . $order->get_id(),
			'event_source_url' => $order->get_checkout_order_received_url(),
			'action_source'    => 'website',
			'user_data'        => $data,
			'custom_data'      => array(
				'currency'     => $order->get_currency(),
				'value'        => (float) $order->get_total(),
				'content_type' => 'product',
				'content_ids'  => wp_list_pluck( $contents, 'id' ),
				'contents'     => $contents,
				'order_id'     => (string) $order->get_order_number(),
			),
		);
	}

	/**
	 * Purchase for the OpenAI Conversions API (order_created). Same ID as the pixel on the
	 * thank-you page, so OpenAI counts it once. Email, phone, names and customer ID are hashed;
	 * city, region, postcode and country go as plain text, as OpenAI asks.
	 */
	private function openai_purchase_event( $order, array $context ) {
		$user = array();
		if ( '' !== $context['obref'] ) {
			$user['obref'] = $context['obref'];
		}
		$email = strtolower( trim( $order->get_billing_email() ) );
		if ( '' !== $email ) {
			$user['emails_sha256'] = array( self::hash( $email ) );
		}
		$phone = ltrim( self::normalize_phone( $order->get_billing_phone(), $this->options->get( 'phone_country' ) ), '0' );
		if ( '' !== $phone ) {
			$user['phone_numbers_sha256'] = array( self::hash( $phone ) );
		}
		if ( $order->get_customer_id() ) {
			$user['external_ids_sha256'] = array( self::hash( (string) $order->get_customer_id() ) );
		}
		// Names: lowercase, no spaces or ASCII punctuation, accents kept (José -> josé).
		foreach ( array( 'first_names_sha256' => $order->get_billing_first_name(), 'last_names_sha256' => $order->get_billing_last_name() ) as $key => $name ) {
			$name = preg_replace( '/[\s\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]+/u', '', self::lower( $name ) );
			if ( '' !== (string) $name ) {
				$user[ $key ] = array( self::hash( $name ) );
			}
		}
		$country = strtoupper( (string) $order->get_billing_country() );
		$state   = (string) $order->get_billing_state();
		if ( '' !== $state && '' !== $country && function_exists( 'WC' ) && WC()->countries ) {
			$states = WC()->countries->get_states( $country );
			$state  = is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( $states[ $state ] ) : $state;
		}
		$plain = array(
			'cities'       => trim( (string) $order->get_billing_city() ),
			'regions'      => trim( $state ),
			'postal_codes' => trim( (string) $order->get_billing_postcode() ),
			'countries'    => $country,
		);
		foreach ( $plain as $key => $value ) {
			if ( '' !== $value ) {
				$user[ $key ] = array( substr( $value, 0, 128 ) );
			}
		}
		if ( '' !== $context['ip'] ) {
			$user['ip_address'] = $context['ip'];
		}
		if ( '' !== $context['ua'] ) {
			$user['user_agent'] = $context['ua'];
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'item_id'   => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
				'item_name' => $item->get_name(),
				'quantity'  => (int) $item->get_quantity(),
				'price'     => (float) wc_format_decimal( $order->get_item_total( $item, true, false ) ),
			);
		}
		$paid  = $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : time();
		$event = array(
			'id'            => 'wc_order_' . $order->get_id(),
			'type'          => 'order_created',
			'timestamp_ms'  => min( $paid, time() ) * 1000,
			'source_url'    => $order->get_checkout_order_received_url(),
			'action_source' => 'web',
			'data'          => Beyond_Tracking_OpenAI::contents_data( $items, (float) $order->get_total(), $order->get_currency() ),
		);
		if ( '' !== $context['oppref'] ) {
			$event['oppref'] = $context['oppref'];
		}
		if ( $user ) {
			$event['user'] = $user;
		}
		return $event;
	}

	/* ------------------------------------------------------------------
	 * Senders
	 * ------------------------------------------------------------------ */

	/**
	 * Sends events to the Meta Conversions API. One request, no retries.
	 *
	 * @param array $events Events in the Conversions API format.
	 * @param bool  $log    Write the result to the log.
	 * @return bool
	 */
	public function send_meta( array $events, $log = true ) {
		$body = array(
			'data'         => wp_json_encode( array_values( $events ) ),
			'access_token' => $this->options->get( 'capi_token' ),
		);
		$test = $this->options->get( 'capi_test_code' );
		if ( '' !== $test ) {
			$body['test_event_code'] = $test;
		}

		$response = wp_remote_post(
			'https://graph.facebook.com/' . self::graph_version() . '/' . rawurlencode( $this->options->get( 'fb_pixel_id' ) ) . '/events',
			array(
				'timeout' => 5,
				'body'    => $body,
			)
		);

		list( $ok, $message ) = self::meta_result( $response );
		if ( $log ) {
			foreach ( $events as $event ) {
				self::log( 'meta', $event['event_name'], $ok, $message . ( '' !== $test ? ' · test' : '' ) );
			}
		}
		return $ok;
	}

	/**
	 * @return array{0:bool,1:string}
	 */
	private static function meta_result( $response ) {
		if ( is_wp_error( $response ) ) {
			return array( false, $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code ) {
			return array( true, isset( $json['events_received'] ) ? sprintf( 'events_received: %d', (int) $json['events_received'] ) : 'OK' );
		}
		$error = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : 'HTTP ' . $code;
		return array( false, $error );
	}

	/**
	 * Sends events to the OpenAI Conversions API. One request, no retries.
	 *
	 * @param array $events        Events in the OpenAI format.
	 * @param bool  $validate_only Only validate (nothing is saved).
	 * @param bool  $log           Write the result to the log.
	 * @return array{0:bool,1:string}
	 */
	public function send_openai( array $events, $validate_only = false, $log = true ) {
		$response = wp_remote_post(
			add_query_arg( 'pid', rawurlencode( $this->options->get( 'oai_pixel_id' ) ), self::OPENAI_EVENTS ),
			array(
				'timeout' => 5,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->options->get( 'oai_capi_key' ),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'validate_only' => (bool) $validate_only,
						'events'        => array_values( $events ),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			$result = array( false, $response->get_error_message() );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( $code >= 200 && $code < 300 ) {
				$result = array( true, 'HTTP ' . $code . ( $validate_only ? ' · validate_only' : '' ) );
			} else {
				$error  = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : ( isset( $json['message'] ) && is_string( $json['message'] ) ? $json['message'] : '' );
				$result = array( false, 'HTTP ' . $code . ( '' !== $error ? ': ' . $error : '' ) );
			}
		}
		if ( $log ) {
			foreach ( $events as $event ) {
				self::log( 'openai', $validate_only ? 'test' : $event['type'], $result[0], $result[1] );
			}
		}
		return $result;
	}

	/**
	 * Sends one event to GA4 through the Measurement Protocol. Google answers 204 to any
	 * request, valid or not, so a sent event is only confirmed in GA4 (Realtime).
	 */
	public function send_ga4( $client_id, array $event, $log = true ) {
		$url = add_query_arg(
			array(
				'measurement_id' => rawurlencode( $this->options->get( 'ga4_id' ) ),
				'api_secret'     => rawurlencode( $this->options->get( 'ga4_api_secret' ) ),
			),
			'https://www.google-analytics.com/mp/collect'
		);
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 5,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'client_id' => $client_id,
						'events'    => array( $event ),
					)
				),
			)
		);
		$ok      = ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) < 300;
		$message = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
		if ( $log ) {
			self::log( 'ga4', $event['name'], $ok, $message );
		}
		return $ok;
	}

	/* ------------------------------------------------------------------
	 * Connection tests (Diagnostics and APIs tabs)
	 * ------------------------------------------------------------------ */

	/**
	 * Checks the access token against the Pixel. With a test event code it also sends a
	 * PageView that shows up in Events Manager → Test events.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function test_meta() {
		if ( '' === $this->options->get( 'fb_pixel_id' ) || '' === $this->options->get( 'capi_token' ) ) {
			return array( 'ok' => false, 'message' => __( 'Add the Pixel ID and the access token first.', 'beyond-tracking' ) );
		}
		$response = wp_remote_get(
			add_query_arg(
				array(
					'fields'       => 'name',
					'access_token' => rawurlencode( $this->options->get( 'capi_token' ) ),
				),
				'https://graph.facebook.com/' . self::graph_version() . '/' . rawurlencode( $this->options->get( 'fb_pixel_id' ) )
			),
			array( 'timeout' => 8 )
		);
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$error = isset( $json['error']['message'] ) ? $json['error']['message'] : 'HTTP ' . wp_remote_retrieve_response_code( $response );
			self::log( 'meta', 'test', false, $error );
			return array( 'ok' => false, 'message' => $error );
		}

		/* translators: %s: name of the Meta Pixel (dataset). */
		$message = sprintf( __( 'Connected to the Pixel "%s".', 'beyond-tracking' ), isset( $json['name'] ) ? $json['name'] : $this->options->get( 'fb_pixel_id' ) );

		if ( '' !== $this->options->get( 'capi_test_code' ) ) {
			$sent     = $this->send_meta(
				array(
					array(
						'event_name'       => 'PageView',
						'event_time'       => time(),
						'event_id'         => 'bt_test_' . wp_generate_password( 10, false ),
						'event_source_url' => home_url( '/' ),
						'action_source'    => 'website',
						'user_data'        => $this->context_user_data( self::request_context() ),
					),
				)
			);
			$message .= ' ' . ( $sent
				? __( 'A test PageView was sent: look for it in Events Manager → Test events.', 'beyond-tracking' )
				: __( 'The test event could not be sent: see the log.', 'beyond-tracking' ) );
		} else {
			self::log( 'meta', 'test', true, $message );
		}
		return array( 'ok' => true, 'message' => $message );
	}

	/**
	 * Validates a purchase against Google's debug endpoint. It checks the format, not the
	 * API secret: Google does not say whether the secret is right.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function test_ga4() {
		if ( '' === $this->options->get( 'ga4_id' ) || '' === $this->options->get( 'ga4_api_secret' ) ) {
			return array( 'ok' => false, 'message' => __( 'Add the GA4 Measurement ID and the API secret first.', 'beyond-tracking' ) );
		}
		$response = wp_remote_post(
			add_query_arg(
				array(
					'measurement_id' => rawurlencode( $this->options->get( 'ga4_id' ) ),
					'api_secret'     => rawurlencode( $this->options->get( 'ga4_api_secret' ) ),
				),
				'https://www.google-analytics.com/debug/mp/collect'
			),
			array(
				'timeout' => 8,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'client_id' => '1234567890.1234567890',
						'events'    => array(
							array(
								'name'   => 'purchase',
								'params' => array(
									'transaction_id' => 'test',
									'currency'       => 'USD',
									'value'          => 1,
								),
							),
						),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}
		$json     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$problems = isset( $json['validationMessages'] ) ? (array) $json['validationMessages'] : array();
		if ( $problems ) {
			$first = isset( $problems[0]['description'] ) ? $problems[0]['description'] : 'invalid';
			self::log( 'ga4', 'test', false, $first );
			return array( 'ok' => false, 'message' => $first );
		}
		$message = __( 'Google accepts the format. It does not confirm the API secret: check that purchases reach GA4 → Realtime.', 'beyond-tracking' );
		self::log( 'ga4', 'test', true, 'debug/mp/collect OK' );
		return array( 'ok' => true, 'message' => $message );
	}

	/**
	 * Checks the OpenAI Pixel ID and Conversions API key with a validation-only purchase:
	 * OpenAI checks it but saves nothing, so no conversion is counted.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function test_openai() {
		if ( ! $this->options->is_oai_ready() || '' === $this->options->get( 'oai_capi_key' ) ) {
			return array( 'ok' => false, 'message' => __( 'Add the ChatGPT Ads Pixel ID and the Conversions API key first.', 'beyond-tracking' ) );
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		list( $ok, $message ) = $this->send_openai(
			array(
				array(
					'id'            => 'bt_test_' . wp_generate_password( 10, false ),
					'type'          => 'order_created',
					'timestamp_ms'  => time() * 1000,
					'source_url'    => home_url( '/' ),
					'action_source' => 'web',
					'data'          => array(
						'type'     => 'contents',
						'amount'   => Beyond_Tracking_OpenAI::minor( 10, $currency ),
						'currency' => $currency,
					),
				),
			),
			true
		);
		return array(
			'ok'      => $ok,
			'message' => $ok ? __( 'OpenAI accepts the Pixel ID and the key. It was a validation only: no conversion was recorded.', 'beyond-tracking' ) : $message,
		);
	}

	/* ------------------------------------------------------------------
	 * Log
	 * ------------------------------------------------------------------ */

	public static function log( $channel, $event, $ok, $message ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				't'  => time(),
				'c'  => $channel,
				'e'  => substr( (string) $event, 0, 60 ),
				'ok' => $ok ? 1 : 0,
				'm'  => substr( (string) $message, 0, 200 ),
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	public static function get_log() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Events in the log from the last 24 hours.
	 *
	 * @return array{sent:int,errors:int}
	 */
	public static function last_day() {
		$out   = array( 'sent' => 0, 'errors' => 0 );
		$since = time() - DAY_IN_SECONDS;
		foreach ( self::get_log() as $row ) {
			if ( (int) $row['t'] < $since || 'test' === $row['e'] ) {
				continue;
			}
			$out[ $row['ok'] ? 'sent' : 'errors' ]++;
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * A text value from a decoded JSON body; '' when missing or not a scalar.
	 */
	private static function scalar( array $body, $key ) {
		return isset( $body[ $key ] ) && is_scalar( $body[ $key ] ) ? (string) $body[ $key ] : '';
	}

	public static function hash( $value ) {
		return hash( 'sha256', (string) $value );
	}

	private static function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $value ) ) : strtolower( trim( (string) $value ) );
	}

	/**
	 * Phone in international format, digits only (E.164 without the +): "9 8765 4321" with
	 * country code 56 becomes "56987654321". Returns '' when it does not look like a phone.
	 */
	public static function normalize_phone( $phone, $country ) {
		$phone   = trim( (string) $phone );
		$plus    = 0 === strpos( $phone, '+' ) || 0 === strpos( $phone, '00' );
		$digits  = preg_replace( '/\D+/', '', $phone );
		$country = preg_replace( '/\D+/', '', (string) $country );
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( ! $plus && '' !== $country && 0 !== strpos( $digits, $country ) ) {
			$digits = $country . ltrim( $digits, '0' );
		}
		$length = strlen( $digits );
		return ( $length >= 8 && $length <= 15 ) ? $digits : '';
	}

	/**
	 * Visitor IP. CF-Connecting-IP is only believed when the request really comes from
	 * Cloudflare: any client can send that header, so trusting it blindly would let anyone
	 * pick their own address (and dodge the rate limit).
	 */
	public static function client_ip() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated with FILTER_VALIDATE_IP.
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$cf     = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '';
		// phpcs:enable
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		if ( '' !== $cf && filter_var( $cf, FILTER_VALIDATE_IP ) && self::from_cloudflare( $remote ) ) {
			return $cf;
		}
		return $remote;
	}

	private static function from_cloudflare( $ip ) {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		foreach ( self::CLOUDFLARE as $range ) {
			list( $net, $bits ) = explode( '/', $range );
			$net_packed         = inet_pton( $net );
			if ( false === $net_packed || strlen( $net_packed ) !== strlen( $packed ) ) {
				continue;
			}
			$bits  = (int) $bits;
			$bytes = intdiv( $bits, 8 );
			if ( substr( $packed, 0, $bytes ) !== substr( $net_packed, 0, $bytes ) ) {
				continue;
			}
			$rest = $bits % 8;
			if ( 0 === $rest ) {
				return true;
			}
			$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
			if ( ( $packed[ $bytes ] & $mask ) === ( $net_packed[ $bytes ] & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * GA4 client ID from the _ga cookie ("GA1.1.123.456" → "123.456"); random when missing.
	 */
	public static function ga_client_id( $cookie ) {
		if ( preg_match( '/^GA\d\.\d\.(\d+\.\d+)$/', (string) $cookie, $m ) ) {
			return $m[1];
		}
		return wp_rand( 100000000, 999999999 ) . '.' . time();
	}
}
