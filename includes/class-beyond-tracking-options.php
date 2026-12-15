<?php
/**
 * Settings storage and access.
 *
 * The option name (ctm_options) and its keys are kept from earlier versions of the plugin
 * so existing installations keep their configuration after updating.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Options {

	const OPTION_NAME  = 'ctm_options';
	const OPTION_GROUP = 'ctm_options_group';

	/** Switches: stored as '1' or '0'. */
	const CHECKBOXES = array( 'debug', 'ecommerce', 'capi', 'enhanced', 'ga4_mp', 'oai_capi', 'consent', 'lead_source' );

	/** Secrets: never printed back in the settings page. An empty field keeps the saved value. */
	const SECRETS = array( 'capi_token', 'ga4_api_secret', 'oai_capi_key' );

	/**
	 * Default values. Event names are editable in the settings page.
	 *
	 * @return array<string,string>
	 */
	public function defaults() {
		return array(
			'ga4_id'             => '',
			'ads_id'             => '',
			'fb_pixel_id'        => '',
			'oai_pixel_id'       => '',
			'whatsapp_event'     => 'whatsapp',
			'call_event'         => 'llamada',
			'email_event'        => 'mail_to',
			'form_event'         => 'form_submit',
			'whatsapp_send_to'   => '',
			'whatsapp_selector'  => '',
			'call_send_to'       => '',
			'email_send_to'      => '',
			'form_send_to'       => '',
			'form_selector'      => '',
			'form_meta_selector' => '',
			'form_meta_event'    => 'SubmitApplication',
			'form_meta_ga4'      => 'postulacion',
			'purchase_event'     => '',
			'purchase_send_to'   => '',
			'ecommerce'          => '1',
			'debug'              => '0',
			// Server-side APIs.
			'capi'               => '0',
			'capi_token'         => '',
			'capi_test_code'     => '',
			'enhanced'           => '0',
			'phone_country'      => '56',
			'ga4_mp'             => '0',
			'ga4_api_secret'     => '',
			'oai_capi'           => '0',
			'oai_capi_key'       => '',
			// Privacy and lead source.
			'consent'            => '0',
			'lead_source'        => '0',
		);
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array<string,string>
	 */
	public function all() {
		$saved = get_option( self::OPTION_NAME, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $this->defaults() );
	}

	/**
	 * A single setting, trimmed.
	 */
	public function get( $key ) {
		$all = $this->all();
		return isset( $all[ $key ] ) ? trim( (string) $all[ $key ] ) : '';
	}

	public function is_on( $key ) {
		return '1' === $this->get( $key );
	}

	/**
	 * Debug output (console logs and GA4 debug_mode) is only enabled for administrators,
	 * never for regular visitors.
	 */
	public function is_debug() {
		return $this->is_on( 'debug' ) && current_user_can( 'manage_options' );
	}

	public function is_ecommerce_enabled() {
		return class_exists( 'WooCommerce' ) && $this->is_on( 'ecommerce' ) && '' !== $this->get( 'ga4_id' );
	}

	/** Meta Conversions API: switch on, Pixel ID and access token present. */
	public function is_capi_ready() {
		return $this->is_on( 'capi' ) && '' !== $this->get( 'fb_pixel_id' ) && '' !== $this->get( 'capi_token' );
	}

	/** ChatGPT Ads (OpenAI) Measurement Pixel: a Pixel ID. */
	public function is_oai_ready() {
		return '' !== $this->get( 'oai_pixel_id' );
	}

	/** OpenAI Conversions API: switch on, Pixel ID and Conversions API key present. */
	public function is_oai_capi_ready() {
		return $this->is_on( 'oai_capi' ) && $this->is_oai_ready() && '' !== $this->get( 'oai_capi_key' );
	}

	/** Google Ads enhanced conversions: switch on and an Ads account. */
	public function is_enhanced_ready() {
		return $this->is_on( 'enhanced' ) && '' !== $this->get( 'ads_id' ) && '' !== $this->get( 'ga4_id' );
	}

	/** GA4 Measurement Protocol: switch on, Measurement ID and API secret present. */
	public function is_mp_ready() {
		return $this->is_on( 'ga4_mp' ) && '' !== $this->get( 'ga4_id' ) && '' !== $this->get( 'ga4_api_secret' );
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * Starts from the saved settings, so a key that is not in the form (the WooCommerce tab when
	 * WooCommerce is off) keeps its value. WordPress may run this callback twice on the first
	 * save; switches are only read from a real form post (marked with "_form").
	 *
	 * @param mixed $input Raw form input.
	 * @return array<string,string>
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$saved = get_option( self::OPTION_NAME, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$clean = wp_parse_args( $saved, $this->defaults() );

		$known = $this->defaults();
		foreach ( $input as $key => $value ) {
			$key = sanitize_key( $key );
			// Only known settings: anything else posted to the form is dropped.
			if ( ! array_key_exists( $key, $known ) || in_array( $key, self::SECRETS, true ) || ! is_scalar( $value ) ) {
				continue;
			}
			$clean[ $key ] = sanitize_text_field( (string) $value );
		}

		if ( isset( $input['_form'] ) ) {
			foreach ( self::CHECKBOXES as $key ) {
				if ( 'ecommerce' === $key && ! class_exists( 'WooCommerce' ) ) {
					continue; // Not rendered without WooCommerce: its absence must not switch it off.
				}
				$clean[ $key ] = ! empty( $input[ $key ] ) ? '1' : '0';
			}
		}

		foreach ( self::SECRETS as $key ) {
			$typed = isset( $input[ $key ] ) ? preg_replace( '/\s+/', '', (string) $input[ $key ] ) : '';
			if ( ! empty( $input[ '_clear_' . $key ] ) ) {
				$clean[ $key ] = '';
			} elseif ( '' !== $typed ) {
				$clean[ $key ] = sanitize_text_field( $typed );
			}
		}

		$clean['fb_pixel_id']   = preg_replace( '/\D+/', '', (string) $clean['fb_pixel_id'] );
		$clean['oai_pixel_id']  = preg_replace( '/[^A-Za-z0-9_-]+/', '', (string) $clean['oai_pixel_id'] );
		$clean['ga4_id']        = strtoupper( trim( (string) $clean['ga4_id'] ) );
		$clean['ads_id']        = strtoupper( trim( (string) $clean['ads_id'] ) );
		$clean['phone_country'] = preg_replace( '/\D+/', '', (string) $clean['phone_country'] );

		return $clean;
	}
}
