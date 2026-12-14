<?php
/**
 * Checks if a URL works by sending an HTTP request to it.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one request per URL and turns the answer into a simple status.
 *
 * Statuses:
 *   ok       - page loads (2xx).
 *   redirect - page loads, but only after a redirect (worth updating).
 *   warning  - could not be confirmed (blocked, timeout, rate limit, temporary error).
 *   broken   - page not found, gone, domain missing or connection refused.
 */
class LinkPulse_Checker {

	/**
	 * Checks one URL.
	 *
	 * @param string $url URL as written in the post (may be relative).
	 * @return array { status, code, message, final_url }
	 */
	public static function check( $url ) {
		$absolute = LinkPulse_Extractor::to_absolute( $url );
		if ( '' === $absolute || ! preg_match( '#^https?://[^/\s]+#i', $absolute ) ) {
			return self::result( 'broken', 0, __( 'Invalid URL', 'linkpulse' ) );
		}

		$internal = self::is_internal( $absolute );

		// 1) HEAD request without following redirects, so we can see redirects.
		$response = self::request( 'HEAD', $absolute, $internal, 0 );

		// Some servers do not answer HEAD properly. Try a normal GET before deciding.
		if ( self::needs_get_retry( $response ) ) {
			$response = self::request( 'GET', $absolute, $internal, 0 );
		}

		if ( is_wp_error( $response ) ) {
			return self::from_error( $response );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		// 2) Redirect: follow it to the end and judge the final page.
		if ( $code >= 300 && $code < 400 ) {
			$final = self::request( 'GET', $absolute, $internal, 5 );
			if ( is_wp_error( $final ) ) {
				$result              = self::from_error( $final );
				$result['message']   = __( 'Redirects to a page that fails:', 'linkpulse' ) . ' ' . $result['message'];
				$result['final_url'] = self::location( $response, $absolute );
				return $result;
			}

			$final_code = (int) wp_remote_retrieve_response_code( $final );
			$final_url  = self::final_url( $final, self::location( $response, $absolute ) );

			if ( $final_code >= 200 && $final_code < 300 ) {
				return self::result(
					'redirect',
					$code,
					/* translators: %d: HTTP status code such as 301. */
					sprintf( __( 'Redirects (%d)', 'linkpulse' ), $code ),
					$final_url
				);
			}

			$result              = self::from_code( $final_code );
			$result['message']   = __( 'Redirects to:', 'linkpulse' ) . ' ' . $result['message'];
			$result['final_url'] = $final_url;
			return $result;
		}

		return self::from_code( $code );
	}

	/**
	 * Sends the actual request.
	 *
	 * Links to this site use wp_remote_*; links to other sites use the safe
	 * version, which refuses private/local network addresses.
	 *
	 * @param string $method    HEAD or GET.
	 * @param string $url       Absolute URL.
	 * @param bool   $internal  Is it a link to this site.
	 * @param int    $redirects How many redirects to follow.
	 * @return array|WP_Error
	 */
	private static function request( $method, $url, $internal, $redirects ) {
		$args = array(
			'method'              => $method,
			'timeout'             => (int) LinkPulse_Settings::get( 'timeout' ),
			'redirection'         => $redirects,
			'user-agent'          => 'Mozilla/5.0 (compatible; LinkPulse/' . LINKPULSE_VERSION . '; +' . home_url( '/' ) . ')',
			'headers'             => array(
				'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8',
			),
			// For GET we only need the status, not the whole page.
			'limit_response_size' => 'GET' === $method ? 4096 : null,
		);

		if ( $internal ) {
			// Same rule WordPress core uses for requests to its own site.
			$args['sslverify'] = apply_filters( 'https_local_ssl_verify', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			return wp_remote_request( $url, $args );
		}

		/**
		 * Lets developers change the request arguments for external links.
		 *
		 * @param array  $args Request arguments.
		 * @param string $url  URL being checked.
		 */
		$args = apply_filters( 'linkpulse_request_args', $args, $url );
		return wp_safe_remote_request( $url, $args );
	}

	/**
	 * Should a failed HEAD request be repeated with GET?
	 *
	 * @param array|WP_Error $response HEAD response.
	 * @return bool
	 */
	private static function needs_get_retry( $response ) {
		if ( is_wp_error( $response ) ) {
			// DNS failures and timeouts will fail again; anything else is worth one more try.
			$message = strtolower( $response->get_error_message() );
			return ! self::is_dns_error( $message ) && false === strpos( $message, 'timed out' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return in_array( $code, array( 0, 400, 403, 404, 405, 406, 429, 500, 501, 503 ), true );
	}

	/**
	 * Converts an HTTP status code to our status.
	 *
	 * @param int $code HTTP status code.
	 * @return array
	 */
	private static function from_code( $code ) {
		if ( $code >= 200 && $code < 300 ) {
			return self::result( 'ok', $code, __( 'Working', 'linkpulse' ) );
		}

		switch ( $code ) {
			case 404:
				return self::result( 'broken', $code, __( 'Not found', 'linkpulse' ) );
			case 410:
				return self::result( 'broken', $code, __( 'Gone (removed permanently)', 'linkpulse' ) );
			case 400:
				return self::result( 'broken', $code, __( 'Bad request', 'linkpulse' ) );
			case 401:
			case 403:
				return self::result( 'warning', $code, __( 'Access denied. The site may block automatic checks; open it to confirm.', 'linkpulse' ) );
			case 429:
				return self::result( 'warning', $code, __( 'Too many requests. Will be checked again next scan.', 'linkpulse' ) );
			case 503:
				return self::result( 'warning', $code, __( 'Service temporarily unavailable', 'linkpulse' ) );
		}

		if ( $code >= 500 ) {
			return self::result( 'broken', $code, __( 'Server error', 'linkpulse' ) );
		}

		if ( $code >= 400 ) {
			/* translators: %d: HTTP status code. */
			return self::result( 'broken', $code, sprintf( __( 'Error %d', 'linkpulse' ), $code ) );
		}

		/* translators: %d: HTTP status code. */
		return self::result( 'warning', $code, sprintf( __( 'Unexpected response (%d)', 'linkpulse' ), $code ) );
	}

	/**
	 * Converts a connection error to our status.
	 *
	 * @param WP_Error $error Error from the HTTP API.
	 * @return array
	 */
	private static function from_error( $error ) {
		$message = $error->get_error_message();
		$lower   = strtolower( $message );

		if ( self::is_dns_error( $message ) ) {
			return self::result( 'broken', 0, __( 'Domain not found', 'linkpulse' ) );
		}
		if ( false !== strpos( $lower, 'timed out' ) || false !== strpos( $lower, 'timeout' ) ) {
			return self::result( 'warning', 0, __( 'Timed out. The site is slow or not responding.', 'linkpulse' ) );
		}
		if ( false !== strpos( $lower, 'ssl' ) || false !== strpos( $lower, 'certificate' ) ) {
			return self::result( 'warning', 0, __( 'SSL certificate problem', 'linkpulse' ) );
		}
		if ( false !== strpos( $lower, 'refused' ) || false !== strpos( $lower, "couldn't connect" ) || false !== strpos( $lower, 'could not connect' ) ) {
			return self::result( 'broken', 0, __( 'Connection refused', 'linkpulse' ) );
		}
		if ( 'http_request_not_executed' === $error->get_error_code() || false !== strpos( $lower, 'valid url' ) ) {
			return self::result( 'broken', 0, __( 'Invalid or blocked URL', 'linkpulse' ) );
		}

		return self::result( 'warning', 0, wp_strip_all_tags( $message ) );
	}

	/**
	 * Does the error mean the domain does not exist?
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private static function is_dns_error( $message ) {
		$lower = strtolower( $message );
		return false !== strpos( $lower, 'resolve host' ) || false !== strpos( $lower, 'name or service not known' ) || false !== strpos( $lower, 'could not resolve' );
	}

	/**
	 * Is this link pointing to the same site?
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	public static function is_internal( $url ) {
		return LinkPulse_Extractor::host( $url ) === LinkPulse_Extractor::host( home_url() );
	}

	/**
	 * Location header of a redirect, made absolute.
	 *
	 * @param array  $response Response.
	 * @param string $base     URL that was requested.
	 * @return string
	 */
	private static function location( $response, $base ) {
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( is_array( $location ) ) {
			$location = end( $location );
		}
		$location = (string) $location;
		if ( '' === $location ) {
			return '';
		}
		return WP_Http::make_absolute_url( $location, $base );
	}

	/**
	 * URL of the page we ended on after following redirects.
	 *
	 * @param array  $response Final response.
	 * @param string $fallback Used if the final URL is unknown.
	 * @return string
	 */
	private static function final_url( $response, $fallback ) {
		if ( isset( $response['http_response'] ) && $response['http_response'] instanceof WP_HTTP_Requests_Response ) {
			$object = $response['http_response']->get_response_object();
			if ( ! empty( $object->url ) ) {
				return (string) $object->url;
			}
		}
		return $fallback;
	}

	/**
	 * Builds a result array.
	 *
	 * @param string $status    Status.
	 * @param int    $code      HTTP code (0 if none).
	 * @param string $message   Human readable message.
	 * @param string $final_url Where a redirect ends.
	 * @return array
	 */
	private static function result( $status, $code, $message, $final_url = '' ) {
		return array(
			'status'    => $status,
			'code'      => (int) $code,
			'message'   => $message,
			'final_url' => $final_url,
		);
	}
}
