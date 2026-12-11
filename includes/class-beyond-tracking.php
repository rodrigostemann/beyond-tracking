<?php
/**
 * Plugin bootstrap: wires the components together and loads translations.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Beyond_Tracking {

	const TEXT_DOMAIN = 'beyond-tracking';

	/** @var Beyond_Tracking|null */
	private static $instance = null;

	/** @var Beyond_Tracking_Options */
	private $options;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->options = new Beyond_Tracking_Options();

		add_action( 'init', array( $this, 'load_textdomain' ) );

		if ( is_admin() ) {
			( new Beyond_Tracking_Admin( $this->options ) )->register();
		}
		( new Beyond_Tracking_Frontend( $this->options ) )->register();
		( new Beyond_Tracking_WooCommerce( $this->options ) )->register();
	}

	public function options() {
		return $this->options;
	}

	/**
	 * Stores the default settings on first activation. Existing settings are never overwritten.
	 */
	public static function activate() {
		$options = new Beyond_Tracking_Options();
		add_option( Beyond_Tracking_Options::OPTION_NAME, $options->all() );
	}

	/**
	 * Loads translations. The plugin ships a single Spanish translation (es_ES), which is
	 * also used for any other Spanish locale (es_CL, es_MX, es_AR...) that has no file of its own.
	 */
	public function load_textdomain() {
		$locale = determine_locale();
		$dir    = BEYOND_TRACKING_DIR . 'languages/';

		if ( 0 === strpos( $locale, 'es_' ) && ! file_exists( $dir . self::TEXT_DOMAIN . '-' . $locale . '.mo' ) ) {
			load_textdomain( self::TEXT_DOMAIN, $dir . self::TEXT_DOMAIN . '-es_ES.mo' );
			return;
		}

		load_plugin_textdomain( self::TEXT_DOMAIN, false, dirname( plugin_basename( BEYOND_TRACKING_FILE ) ) . '/languages' );
	}
}
