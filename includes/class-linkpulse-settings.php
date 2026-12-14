<?php
/**
 * Plugin settings: defaults, reading and sanitizing.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores all options in one array named "linkpulse_settings".
 */
class LinkPulse_Settings {

	const OPTION = 'linkpulse_settings';

	/**
	 * Default values used on a fresh install.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'post_types'   => array( 'post', 'page' ),
			'frequency'    => 'weekly',
			'timeout'      => 10,
			'exclude'      => '',
			'email_report' => 0,
			'email'        => get_option( 'admin_email' ),
		);
	}

	/**
	 * Returns all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Returns a single setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Domains the user asked us to skip, one per line in settings.
	 *
	 * @return string[]
	 */
	public static function excluded_domains() {
		$lines   = preg_split( '/[\r\n,]+/', (string) self::get( 'exclude' ) );
		$domains = array();
		foreach ( $lines as $line ) {
			$line = strtolower( trim( $line ) );
			$line = preg_replace( '#^https?://#', '', $line );
			$line = preg_replace( '#^www\.#', '', $line );
			$line = trim( $line, '/ ' );
			if ( '' !== $line ) {
				$domains[] = $line;
			}
		}
		return $domains;
	}

	/**
	 * Cleans the settings form before it is saved.
	 *
	 * @param mixed $input Raw form values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$clean    = array();

		$allowed_types       = array_keys( self::available_post_types() );
		$types               = isset( $input['post_types'] ) ? (array) $input['post_types'] : array();
		$types               = array_map( 'sanitize_key', $types );
		$clean['post_types'] = array_values( array_intersect( $types, $allowed_types ) );

		$frequency          = isset( $input['frequency'] ) ? sanitize_key( $input['frequency'] ) : $defaults['frequency'];
		$clean['frequency'] = in_array( $frequency, array( 'off', 'daily', 'weekly' ), true ) ? $frequency : $defaults['frequency'];

		$timeout          = isset( $input['timeout'] ) ? absint( $input['timeout'] ) : $defaults['timeout'];
		$clean['timeout'] = min( 30, max( 3, $timeout ) );

		$clean['exclude'] = isset( $input['exclude'] ) ? sanitize_textarea_field( $input['exclude'] ) : '';

		$clean['email_report'] = empty( $input['email_report'] ) ? 0 : 1;
		$email                 = isset( $input['email'] ) ? sanitize_email( $input['email'] ) : '';
		$clean['email']        = is_email( $email ) ? $email : get_option( 'admin_email' );

		return $clean;
	}

	/**
	 * Public post types the user can choose to scan.
	 *
	 * @return array slug => label
	 */
	public static function available_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$list  = array();
		foreach ( $types as $slug => $type ) {
			if ( 'attachment' === $slug ) {
				continue;
			}
			$list[ $slug ] = $type->labels->name;
		}
		return $list;
	}
}
