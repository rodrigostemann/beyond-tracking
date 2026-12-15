<?php
/**
 * ChatGPT Ads (OpenAI) helpers: amounts in minor units, event names and the item list.
 *
 * The OpenAI Measurement Pixel and Conversions API take money as an integer in the
 * currency's ISO 4217 minor unit: USD 89.00 is 8900, while CLP 8.900 is 8900 because the
 * Chilean peso has no decimals.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_OpenAI {

	/** Standard events. A custom event may not use these names. */
	const STANDARD = array( 'appointment_scheduled', 'checkout_started', 'contents_viewed', 'custom', 'items_added', 'lead_created', 'order_created', 'page_viewed', 'registration_completed', 'subscription_created', 'trial_started', 'app_installed', 'app_opened' );

	/** Currencies with no minor unit (ISO 4217 exponent 0). */
	const ZERO_DECIMAL = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/** Currencies with three decimals. */
	const THREE_DECIMAL = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * Amount as an integer in the currency's minor unit.
	 *
	 * @param float  $amount   Amount in the currency's main unit.
	 * @param string $currency ISO 4217 code.
	 * @return int
	 */
	public static function minor( $amount, $currency ) {
		$currency = strtoupper( (string) $currency );
		$exponent = in_array( $currency, self::ZERO_DECIMAL, true ) ? 0 : ( in_array( $currency, self::THREE_DECIMAL, true ) ? 3 : 2 );
		return (int) round( (float) $amount * pow( 10, $exponent ) );
	}

	/**
	 * Custom event name as OpenAI accepts it: 1 to 64 letters, digits, "_" or "-", starting and
	 * ending with a letter or digit, and not a standard name. '' when nothing usable is left.
	 *
	 * @param string $name Event name from the settings (llamada, mail_to...).
	 * @return string
	 */
	public static function custom_name( $name ) {
		$name = strtolower( preg_replace( '/[^A-Za-z0-9_-]+/', '_', (string) $name ) );
		$name = trim( substr( $name, 0, 64 ), '_-' );
		return ( '' === $name || in_array( $name, self::STANDARD, true ) ) ? '' : $name;
	}

	/**
	 * "contents" event data from GA4-style items (item_id, item_name, quantity, price).
	 *
	 * @param array  $items    Items.
	 * @param float  $value    Event value.
	 * @param string $currency ISO 4217 code.
	 * @return array
	 */
	public static function contents_data( array $items, $value, $currency ) {
		$contents = array();
		foreach ( $items as $item ) {
			$contents[] = array(
				'id'           => (string) $item['item_id'],
				'name'         => substr( (string) $item['item_name'], 0, 200 ),
				'content_type' => 'product',
				'quantity'     => (int) $item['quantity'],
				'amount'       => self::minor( $item['price'], $currency ),
			);
		}
		return array(
			'type'     => 'contents',
			'amount'   => self::minor( $value, $currency ),
			'currency' => strtoupper( (string) $currency ),
			'contents' => $contents,
		);
	}
}
