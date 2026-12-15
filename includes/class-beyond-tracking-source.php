<?php
/**
 * Lead source: adds where the visitor came from (campaign, Google or Meta click, referrer,
 * landing page) to the emails sent by contact forms.
 *
 * The browser keeps the source in the bt_src cookie (assets/js/events.js). When a form is
 * sent, the form plugin calls wp_mail() in the same request, which carries the cookie. It works
 * with any form plugin that sends email through wp_mail (Contact Form 7, Elementor, WPForms,
 * Gravity Forms, Fluent Forms...). The auto-reply to the visitor is left alone: an email
 * addressed to an address typed in the form gets nothing added.
 *
 * @package BeyondTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Beyond_Tracking_Source {

	const COOKIE = 'bt_src';

	/** @var Beyond_Tracking_Options */
	private $options;

	public function __construct( Beyond_Tracking_Options $options ) {
		$this->options = $options;
	}

	public function register() {
		add_filter( 'wp_mail', array( $this, 'add_to_email' ), 20 );
	}

	/**
	 * The visitor's source, or an empty array.
	 *
	 * @return array<string,string> Keys: source, medium, campaign, term, content, gclid, fbclid, landing, date.
	 */
	public static function get() {
		if ( empty( $_COOKIE[ self::COOKIE ] ) ) {
			return array();
		}
		$raw = json_decode( wp_unslash( $_COOKIE[ self::COOKIE ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is sanitized below.
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$map = array(
			's' => 'source',
			'm' => 'medium',
			'c' => 'campaign',
			't' => 'term',
			'n' => 'content',
			'g' => 'gclid',
			'f' => 'fbclid',
			'l' => 'landing',
			'd' => 'date',
		);
		$out = array();
		foreach ( $map as $short => $key ) {
			if ( isset( $raw[ $short ] ) && is_scalar( $raw[ $short ] ) && '' !== (string) $raw[ $short ] ) {
				$out[ $key ] = substr( sanitize_text_field( (string) $raw[ $short ] ), 0, 120 );
			}
		}
		return (array) apply_filters( 'beyond_tracking_lead_source', $out );
	}

	/**
	 * Lines for the email, already translated.
	 *
	 * @return array<string,string> Label => value.
	 */
	public static function lines( array $src ) {
		$labels = array(
			'source'   => __( 'Source', 'beyond-tracking' ),
			'medium'   => __( 'Medium', 'beyond-tracking' ),
			'campaign' => __( 'Campaign', 'beyond-tracking' ),
			'term'     => __( 'Keyword', 'beyond-tracking' ),
			'content'  => __( 'Ad', 'beyond-tracking' ),
			'gclid'    => __( 'Google Ads click (gclid)', 'beyond-tracking' ),
			'fbclid'   => __( 'Meta ad click (fbclid)', 'beyond-tracking' ),
			'landing'  => __( 'Landing page', 'beyond-tracking' ),
			'date'     => __( 'First visit', 'beyond-tracking' ),
		);
		$out = array();
		foreach ( $labels as $key => $label ) {
			if ( isset( $src[ $key ] ) ) {
				$out[ $label ] = 'gclid' === $key ? __( 'yes', 'beyond-tracking' ) . ' (' . $src[ $key ] . ')' : ( 'fbclid' === $key ? __( 'yes', 'beyond-tracking' ) : $src[ $key ] );
			}
		}
		return $out;
	}

	/**
	 * wp_mail filter.
	 *
	 * @param array $args to, subject, message, headers, attachments.
	 * @return array
	 */
	public function add_to_email( $args ) {
		if ( ! $this->options->is_on( 'lead_source' ) || ! $this->is_form_request() ) {
			return $args;
		}
		$src = self::get();
		if ( ! $src || $this->is_reply_to_visitor( $args['to'] ) ) {
			return $args;
		}

		$lines   = self::lines( $src );
		$title   = __( 'Lead source', 'beyond-tracking' );
		$message = (string) $args['message'];

		if ( $this->is_html( $args, $message ) ) {
			$rows = '';
			foreach ( $lines as $label => $value ) {
				$rows .= '<tr><td style="padding:2px 12px 2px 0;color:#71717a">' . esc_html( $label ) . '</td><td style="padding:2px 0">' . esc_html( $value ) . '</td></tr>';
			}
			$block = '<div style="margin-top:24px;padding-top:12px;border-top:1px solid #e4e4e7;font-size:13px"><strong>' . esc_html( $title ) . '</strong><table style="margin-top:6px;border-collapse:collapse">' . $rows . '</table></div>';
			$args['message'] = false !== stripos( $message, '</body>' ) ? str_ireplace( '</body>', $block . '</body>', $message ) : $message . $block;
		} else {
			$text = "\n\n-- \n" . $title . "\n";
			foreach ( $lines as $label => $value ) {
				$text .= $label . ': ' . $value . "\n";
			}
			$args['message'] = $message . $text;
		}
		return $args;
	}

	/**
	 * A visitor sending something: a POST on the front end, through admin-ajax or the REST API.
	 * Emails sent from the admin screens (password resets, order notes...) are left alone.
	 */
	private function is_form_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || wp_doing_cron() ) {
			return false;
		}
		return ! is_admin() || wp_doing_ajax();
	}

	/**
	 * True when the email goes to an address typed in the form (the auto-reply).
	 *
	 * @param string|string[] $to Recipients.
	 */
	private function is_reply_to_visitor( $to ) {
		$typed = array();
		array_walk_recursive(
			$_POST, // phpcs:ignore WordPress.Security.NonceVerification -- read only, compared with the recipients.
			function ( $value ) use ( &$typed ) {
				if ( is_string( $value ) && is_email( trim( $value ) ) ) {
					$typed[] = strtolower( trim( $value ) );
				}
			}
		);
		if ( ! $typed ) {
			return false;
		}
		$recipients = is_array( $to ) ? $to : explode( ',', (string) $to );
		foreach ( $recipients as $recipient ) {
			if ( preg_match( '/<([^>]+)>/', $recipient, $m ) ) {
				$recipient = $m[1];
			}
			if ( in_array( strtolower( trim( $recipient ) ), $typed, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function is_html( $args, $message ) {
		$headers = is_array( $args['headers'] ) ? implode( "\n", $args['headers'] ) : (string) $args['headers'];
		if ( false !== stripos( $headers, 'text/html' ) ) {
			return true;
		}
		if ( 'text/html' === apply_filters( 'wp_mail_content_type', 'text/plain' ) ) {
			return true;
		}
		return (bool) preg_match( '/<(br|p|div|table|html)[\s>\/]/i', $message );
	}
}
