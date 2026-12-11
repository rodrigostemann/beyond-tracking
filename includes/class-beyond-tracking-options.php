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

	/** Checkbox settings: stored as '1' or '0'. */
	const CHECKBOXES = array( 'debug', 'ecommerce' );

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

	/**
	 * Debug output (console logs and GA4 debug_mode) is only enabled for administrators,
	 * never for regular visitors.
	 */
	public function is_debug() {
		return '1' === $this->get( 'debug' ) && current_user_can( 'manage_options' );
	}

	public function is_ecommerce_enabled() {
		return class_exists( 'WooCommerce' ) && '1' === $this->get( 'ecommerce' ) && '' !== $this->get( 'ga4_id' );
	}

	/**
	 * Sanitize callback for register_setting().
	 *
	 * @param mixed $input Raw form input.
	 * @return array<string,string>
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		foreach ( $input as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$clean[ sanitize_key( $key ) ] = sanitize_text_field( (string) $value );
			}
		}

		$clean['debug'] = isset( $input['debug'] ) ? '1' : '0';

		// Without WooCommerce the checkbox is not rendered, so its absence must not switch it off.
		if ( class_exists( 'WooCommerce' ) ) {
			$clean['ecommerce'] = isset( $input['ecommerce'] ) ? '1' : '0';
		}

		return $clean;
	}
}
