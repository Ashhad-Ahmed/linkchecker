<?php
/**
 * Finds links inside post content.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pulls <a href="..."> links out of HTML and turns them into full URLs.
 */
class LinkPulse_Extractor {

	/**
	 * Matches an <a> tag with a quoted href, and its inner HTML.
	 * Group 2 = href, group 3 = inner HTML.
	 */
	const ANCHOR_REGEX = '#<a\s[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is';

	/**
	 * Returns the links found in a piece of HTML, one entry per unique URL.
	 *
	 * @param string $html Post content.
	 * @return array md5(url) => array( url, text )
	 */
	public static function extract( $html ) {
		$links = array();
		if ( '' === trim( (string) $html ) ) {
			return $links;
		}

		if ( ! preg_match_all( self::ANCHOR_REGEX, $html, $matches, PREG_SET_ORDER ) ) {
			return $links;
		}

		foreach ( $matches as $match ) {
			$url = self::clean_href( $match[2] );
			if ( ! self::should_check( $url ) ) {
				continue;
			}

			$hash = self::hash( $url );
			if ( isset( $links[ $hash ] ) ) {
				continue;
			}

			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $match[3] ) ) );
			if ( '' === $text && preg_match( '/<img[^>]+alt\s*=\s*(["\'])(.*?)\1/i', $match[3], $img ) ) {
				/* translators: %s: alt text of an image used as a link. */
				$text = sprintf( __( 'Image: %s', 'linkpulse' ), $img[2] );
			} elseif ( '' === $text && false !== stripos( $match[3], '<img' ) ) {
				$text = __( '(image link)', 'linkpulse' );
			}

			$links[ $hash ] = array(
				'url'  => $url,
				'text' => mb_substr( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), 0, 200 ),
			);
		}

		return $links;
	}

	/**
	 * Turns an href attribute value into a plain URL string.
	 *
	 * @param string $href Raw attribute value.
	 * @return string
	 */
	public static function clean_href( $href ) {
		return trim( html_entity_decode( (string) $href, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Same hash everywhere so the same URL is only checked once.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function hash( $url ) {
		return md5( $url );
	}

	/**
	 * Skips things that are not web pages (mailto:, tel:, #anchors...)
	 * and domains the user excluded.
	 *
	 * @param string $url URL as written in the post.
	 * @return bool
	 */
	public static function should_check( $url ) {
		if ( '' === $url || '#' === $url[0] ) {
			return false;
		}

		$absolute = self::to_absolute( $url );
		if ( '' === $absolute ) {
			return false;
		}

		$host = self::host( $absolute );
		if ( '' === $host ) {
			return false;
		}

		// Links to this site's dashboard or login always redirect for visitors; skip them.
		if ( $host === self::host( home_url() ) ) {
			$path = (string) wp_parse_url( $absolute, PHP_URL_PATH );
			if ( false !== strpos( $path, '/wp-admin' ) || false !== strpos( $path, '/wp-login.php' ) ) {
				return false;
			}
		}

		foreach ( LinkPulse_Settings::excluded_domains() as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Lower-case host without "www.".
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	public static function host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) {
			return '';
		}
		return preg_replace( '#^www\.#', '', strtolower( $host ) );
	}

	/**
	 * Converts relative links ("/about", "contact") to full URLs.
	 * Returns an empty string for links that are not http(s).
	 *
	 * @param string $url URL as written in the post.
	 * @return string
	 */
	public static function to_absolute( $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		// Remove the #fragment, the server never sees it.
		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$url = substr( $url, 0, $hash_pos );
			if ( '' === $url ) {
				return '';
			}
		}

		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}

		if ( 0 === strpos( $url, '//' ) ) {
			return 'https:' . $url;
		}

		// Any other scheme (mailto:, tel:, javascript:, data:...) is not checked.
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url ) ) {
			return '';
		}

		$home  = wp_parse_url( home_url() );
		$scheme = isset( $home['scheme'] ) ? $home['scheme'] : 'http';
		$origin = $scheme . '://' . ( isset( $home['host'] ) ? $home['host'] : '' );
		if ( ! empty( $home['port'] ) ) {
			$origin .= ':' . $home['port'];
		}

		if ( '/' === $url[0] ) {
			return $origin . $url;
		}

		// Plain relative link like "contact" or "?page=2": resolve from the home URL.
		return trailingslashit( home_url() ) . ltrim( $url, './' );
	}
}
