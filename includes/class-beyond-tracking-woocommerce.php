<?php
/**
 * WooCommerce funnel: view_item, add_to_cart, begin_checkout and purchase
 * (GA4 / Google Ads and the matching Meta Pixel and ChatGPT Ads pixel events).
 *
 * Internal keys (session queue, order meta, sessionStorage) keep their names from earlier
 * versions so an update never re-sends events that were already tracked.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_WooCommerce {

	const SESSION_QUEUE   = 'ctm_evq';
	const FRAGMENT_KEY    = 'div.ctm-evq';
	const ORDER_META      = '_ctm_purchase_tracked';
	const QUEUE_MAX_ITEMS = 10;

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		// WooCommerce may load after this plugin, so its presence is checked once all plugins are loaded.
		add_action( 'plugins_loaded', array( $this, 'maybe_hook' ) );
	}

	public function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BEYOND_TRACKING_FILE, true );
		}
	}

	public function maybe_hook() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'wp_footer', array( $this, 'print_purchase' ), 20 );
		add_action( 'wp_footer', array( $this, 'print_funnel' ), 21 );
		add_action( 'woocommerce_add_to_cart', array( $this, 'queue_add_to_cart' ), 10, 4 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'add_queue_fragment' ) );
	}

	/* ------------------------------------------------------------------
	 * Event builders
	 * ------------------------------------------------------------------ */

	/**
	 * Builds a GA4 item. item_id is the WooCommerce ID (the variation's when there is one),
	 * the same ID product feeds use, so events match Merchant Center and the Meta catalog.
	 * Prices include taxes, as the customer sees them.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param int        $qty     Quantity.
	 * @param float|null $price   Unit price; defaults to the displayed price.
	 * @return array
	 */
	private function item( $product, $qty = 1, $price = null ) {
		$parent_id = $product->get_parent_id();
		$parent    = $parent_id ? wc_get_product( $parent_id ) : null;

		$item = array(
			'item_id'                  => (string) $product->get_id(),
			'item_name'                => $parent ? $parent->get_name() : $product->get_name(),
			'quantity'                 => (int) $qty,
			'price'                    => (float) ( null === $price ? wc_get_price_to_display( $product ) : $price ),
			'google_business_vertical' => 'retail',
		);

		if ( $parent ) {
			$item['item_variant'] = wc_get_formatted_variation( $product, true, false, false );
		}

		$categories = get_the_terms( $parent_id ? $parent_id : $product->get_id(), 'product_cat' );
		if ( $categories && ! is_wp_error( $categories ) ) {
			$item['item_category'] = $categories[0]->name;
		}

		return $item;
	}

	/** GA4 event => ChatGPT Ads (OpenAI) standard event. */
	const OPENAI_EVENTS = array(
		'view_item'      => 'contents_viewed',
		'add_to_cart'    => 'items_added',
		'begin_checkout' => 'checkout_started',
	);

	/**
	 * Builds one event for GA4/Ads ("ga"/"gp"), Meta ("fb"/"fp") and, with its pixel, ChatGPT Ads
	 * ("oa"/"op") from a list of items.
	 */
	private function event( $ga_name, $fb_name, array $items, array $extra_fb = array() ) {
		$currency = get_woocommerce_currency();
		$value    = 0;
		$contents = array();

		foreach ( $items as $item ) {
			$value     += $item['price'] * $item['quantity'];
			$contents[] = array(
				'id'       => $item['item_id'],
				'quantity' => $item['quantity'],
			);
		}
		$value = round( $value, wc_get_price_decimals() );

		$event = array(
			'ga' => $ga_name,
			'gp' => array(
				'currency' => $currency,
				'value'    => $value,
				'items'    => $items,
			),
			'fb' => $fb_name,
			'fp' => array_merge(
				array(
					'currency'     => $currency,
					'value'        => $value,
					'content_ids'  => wp_list_pluck( $contents, 'id' ),
					'contents'     => $contents,
					'content_type' => 'product',
				),
				$extra_fb
			),
		);

		if ( $this->options->is_oai_ready() && isset( self::OPENAI_EVENTS[ $ga_name ] ) ) {
			$event['oa'] = self::OPENAI_EVENTS[ $ga_name ];
			$event['op'] = Beyond_Tracking_OpenAI::contents_data( $items, $value, $currency );
		}
		return $event;
	}

	private function has_session() {
		return function_exists( 'WC' ) && WC()->session;
	}

	/* ------------------------------------------------------------------
	 * add_to_cart queue
	 *
	 * The event is queued in the customer session when a product is added (works for AJAX and
	 * regular form submissions) and delivered on the next page render or in the AJAX fragments.
	 * Some themes add to cart via AJAX and redirect straight to checkout, so the fragments do not
	 * empty the queue; each event carries an id so it is never sent twice.
	 * ------------------------------------------------------------------ */

	public function queue_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( ! $this->options->is_ecommerce_enabled() || ! $this->has_session() ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}

		$event       = $this->event( 'add_to_cart', 'AddToCart', array( $this->item( $product, $quantity ) ) );
		$event['id'] = uniqid( 'atc', true );

		$queue   = (array) WC()->session->get( self::SESSION_QUEUE, array() );
		$queue[] = $event;
		WC()->session->set( self::SESSION_QUEUE, array_slice( $queue, -self::QUEUE_MAX_ITEMS ) );
	}

	private function take_queue() {
		if ( ! $this->has_session() ) {
			return array();
		}
		$queue = (array) WC()->session->get( self::SESSION_QUEUE, array() );
		if ( $queue ) {
			WC()->session->set( self::SESSION_QUEUE, array() );
		}
		return $queue;
	}

	public function add_queue_fragment( $fragments ) {
		if ( ! $this->options->is_ecommerce_enabled() || ! $this->has_session() ) {
			return $fragments;
		}
		$queue = (array) WC()->session->get( self::SESSION_QUEUE, array() );
		if ( $queue ) {
			$fragments[ self::FRAGMENT_KEY ] = '<div class="ctm-evq" style="display:none" data-ev="' . esc_attr( wp_json_encode( $queue ) ) . '"></div>';
		}
		return $fragments;
	}

	/* ------------------------------------------------------------------
	 * view_item, begin_checkout and pending add_to_cart events
	 * ------------------------------------------------------------------ */

	public function print_funnel() {
		if ( ! $this->options->is_ecommerce_enabled() ) {
			return;
		}
		$events = array();

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$events[] = $this->event(
					'view_item',
					'ViewContent',
					array( $this->item( $product ) ),
					array(
						'content_type' => $product->is_type( 'variable' ) ? 'product_group' : 'product',
						'content_name' => $product->get_name(),
					)
				);
			}
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && WC()->cart && ! WC()->cart->is_empty() ) {
			$items = array();
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if ( empty( $cart_item['data'] ) || empty( $cart_item['quantity'] ) ) {
					continue;
				}
				$unit    = ( (float) $cart_item['line_total'] + (float) $cart_item['line_tax'] ) / (float) $cart_item['quantity'];
				$items[] = $this->item( $cart_item['data'], $cart_item['quantity'], round( $unit, wc_get_price_decimals() ) );
			}
			if ( $items ) {
				$events[] = $this->event(
					'begin_checkout',
					'InitiateCheckout',
					$items,
					array( 'num_items' => (int) WC()->cart->get_cart_contents_count() )
				);
			}
		}

		$events = array_merge( $events, $this->take_queue() );
		?>
		<script>
		(function(){
			var debug = <?php echo $this->options->is_debug() ? 'true' : 'false'; ?>;
			var sent = {};
			try { sent = JSON.parse(sessionStorage.getItem('ctm_sent') || '{}'); } catch (x) {}
			function send(events){
				for (var i = 0; i < events.length; i++) {
					var e = events[i];
					if (e.id) {
						if (sent[e.id]) { continue; }
						sent[e.id] = 1;
						try { sessionStorage.setItem('ctm_sent', JSON.stringify(sent)); } catch (x) {}
						e.gp.transport_type = 'beacon'; // survives a redirect to checkout
					}
					if (typeof gtag === 'function') { gtag('event', e.ga, e.gp); }
					if (e.fb && typeof fbq === 'function') { fbq('track', e.fb, e.fp); }
					if (e.oa && typeof oaiq === 'function') {
						if (e.id) { oaiq('measure', e.oa, e.op, { event_id: e.id }); } else { oaiq('measure', e.oa, e.op); }
					}
					if (debug) { console.log('[Beyond Tracking] WooCommerce -> ' + e.ga, e.gp); }
				}
			}
			send(<?php echo wp_json_encode( $events ); ?>);
			if (window.jQuery) {
				jQuery(document.body).on('added_to_cart', function(ev, fragments){
					if (!fragments || !fragments['<?php echo esc_js( self::FRAGMENT_KEY ); ?>']) { return; }
					var raw = jQuery(fragments['<?php echo esc_js( self::FRAGMENT_KEY ); ?>']).attr('data-ev');
					if (raw) { send(JSON.parse(raw)); }
				});
			}
		})();
		</script>
		<?php
	}

	/* ------------------------------------------------------------------
	 * purchase
	 *
	 * GA4 + Google Ads conversion (with enhanced conversions data) + Meta Pixel + ChatGPT Ads pixel.
	 * The order is flagged so reloading the thank-you page never counts it twice.
	 * ------------------------------------------------------------------ */

	public function print_purchase() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		if ( ! $order_id || '' === $this->options->get( 'ga4_id' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'failed' === $order->get_status() || $order->get_meta( self::ORDER_META ) ) {
			return;
		}

		$event_name = $this->options->get( 'purchase_event' );
		$event_name = '' !== $event_name ? $event_name : 'purchase';
		$send_to    = $this->options->get( 'purchase_send_to' );
		$pixel_id   = $this->options->get( 'fb_pixel_id' );
		$debug      = $this->options->is_debug();

		$user_data = $this->options->is_enhanced_ready() ? $this->user_data( $order ) : array();

		$items       = array();
		$fb_contents = array();

		foreach ( $order->get_items() as $order_item ) {
			$product = $order_item->get_product();
			$price   = (float) wc_format_decimal( $order->get_item_total( $order_item, true, false ) );

			$item = $product
				? $this->item( $product, $order_item->get_quantity(), $price )
				: array(
					'item_id'   => (string) $order_item->get_product_id(),
					'item_name' => $order_item->get_name(),
					'quantity'  => $order_item->get_quantity(),
					'price'     => $price,
				);

			$items[]       = $item;
			$fb_contents[] = array(
				'id'       => $item['item_id'],
				'quantity' => $order_item->get_quantity(),
			);
		}

		$ga_payload = array(
			'transaction_id' => $order->get_order_number(),
			'currency'       => $order->get_currency(),
			'value'          => (float) $order->get_total(),
			'items'          => $items,
		);
		if ( $debug ) {
			$ga_payload['debug_mode'] = true;
		}

		$ads_payload = array(
			'send_to'        => $send_to,
			'value'          => $ga_payload['value'],
			'currency'       => $ga_payload['currency'],
			'transaction_id' => $ga_payload['transaction_id'],
		);

		$fb_payload = array(
			'value'        => $ga_payload['value'],
			'currency'     => $ga_payload['currency'],
			'contents'     => $fb_contents,
			'content_ids'  => wp_list_pluck( $fb_contents, 'id' ),
			'content_type' => 'product',
		);

		$oai_payload = $this->options->is_oai_ready()
			? Beyond_Tracking_OpenAI::contents_data( $items, $ga_payload['value'], $ga_payload['currency'] )
			: null;

		$order->update_meta_data( self::ORDER_META, current_time( 'mysql' ) );
		$order->save_meta_data();
		?>
		<script>
		jQuery(function(){
			if (typeof gtag !== 'function') { return; }
			<?php if ( $user_data ) : ?>
			gtag('set', 'user_data', <?php echo wp_json_encode( $user_data ); ?>);
			<?php endif; ?>
			<?php if ( '' !== $send_to ) : ?>
			gtag('event', 'conversion', <?php echo wp_json_encode( $ads_payload ); ?>);
			<?php endif; ?>
			gtag('event', <?php echo wp_json_encode( $event_name ); ?>, <?php echo wp_json_encode( $ga_payload ); ?>);
			<?php if ( '' !== $pixel_id ) : ?>
			if (typeof fbq === 'function') {
				fbq('track', 'Purchase', <?php echo wp_json_encode( $fb_payload ); ?>, { eventID: 'wc_order_<?php echo (int) $order->get_id(); ?>' });
			}
			<?php endif; ?>
			<?php if ( $oai_payload ) : ?>
			if (typeof oaiq === 'function') {
				// Same ID the OpenAI Conversions API uses (Beyond_Tracking_Server::openai_purchase_event).
				oaiq('measure', 'order_created', <?php echo wp_json_encode( $oai_payload ); ?>, { event_id: 'wc_order_<?php echo (int) $order->get_id(); ?>' });
			}
			<?php endif; ?>
			<?php if ( $debug ) : ?>
			console.log('[Beyond Tracking] WooCommerce -> ' + <?php echo wp_json_encode( $event_name ); ?>);
			<?php endif; ?>
		});
		</script>
		<?php
	}

	/**
	 * Buyer's data for Google Ads enhanced conversions. The Google tag hashes it before sending.
	 * The phone goes in international format (+56987654321), the only one Google accepts, and
	 * empty fields are left out.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function user_data( $order ) {
		$phone = Beyond_Tracking_Server::normalize_phone( $order->get_billing_phone(), $this->options->get( 'phone_country' ) );

		return array_filter(
			array(
				'email'        => strtolower( trim( (string) $order->get_billing_email() ) ),
				'phone_number' => '' !== $phone ? '+' . $phone : '',
				'address'      => array_filter(
					array(
						'first_name'  => trim( (string) $order->get_billing_first_name() ),
						'last_name'   => trim( (string) $order->get_billing_last_name() ),
						'postal_code' => trim( (string) $order->get_billing_postcode() ),
						'country'     => (string) $order->get_billing_country(),
					)
				),
			)
		);
	}
}
