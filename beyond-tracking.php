<?php
/**
 * Plugin Name:          Beyond Tracking
 * Plugin URI:           https://www.beyondagency.cl
 * Description:          Adds GA4, Google Ads and Meta Pixel, tracks clicks (WhatsApp, phone, email, forms) and the full WooCommerce funnel (product view, cart, checkout, purchase). Built at Beyond Agency.
 * Version:              6.0.0
 * Requires at least:    5.8
 * Requires PHP:         7.4
 * Author:               Rodrigo Stemann
 * Author URI:           https://www.beyondagency.cl
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          beyond-tracking
 * Domain Path:          /languages
 * WC requires at least: 6.0
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BEYOND_TRACKING_VERSION', '6.0.0' );
define( 'BEYOND_TRACKING_FILE', __FILE__ );
define( 'BEYOND_TRACKING_DIR', plugin_dir_path( __FILE__ ) );
define( 'BEYOND_TRACKING_URL', plugin_dir_url( __FILE__ ) );

require_once BEYOND_TRACKING_DIR . 'includes/class-beyond-tracking-options.php';
require_once BEYOND_TRACKING_DIR . 'includes/class-beyond-tracking-admin.php';
require_once BEYOND_TRACKING_DIR . 'includes/class-beyond-tracking-frontend.php';
require_once BEYOND_TRACKING_DIR . 'includes/class-beyond-tracking-woocommerce.php';
require_once BEYOND_TRACKING_DIR . 'includes/class-beyond-tracking.php';

register_activation_hook( __FILE__, array( 'Beyond_Tracking', 'activate' ) );

Beyond_Tracking::instance();
