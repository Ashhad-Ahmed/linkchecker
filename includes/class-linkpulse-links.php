<?php
/**
 * Everything that reads or writes the links table lives here.
 *
 * The plugin keeps its own table because a site can have thousands of links
 * and options/postmeta are not built for that kind of searching and counting.
 *
 * @package LinkPulse
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data layer for the {prefix}linkpulse_links table.
 */
class LinkPulse_Links {

	/**
	 * Every status a link can have.
	 */
	const STATUSES = array( 'pending', 'ok', 'redirect', 'warning', 'broken' );

	/**
	 * Full table name with the site prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'linkpulse_links';
	}

	/**
	 * Current time in MySQL format (UTC).
	 *
	 * @return string
	 */
	private static function now() {
		return current_time( 'mysql', true );
	}

	/**
	 * Reads the links inside one post and makes the table match it:
	 * new links are added, links that were removed from the post are deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of links found in the post.
	 */
	public static function sync_post( $post_id ) {
		global $wpdb;

		$post = get_post( $post_id );
		if ( ! $post || ! self::is_scannable( $post ) ) {
			self::delete_for_post( $post_id );
			return 0;
		}

		$found    = LinkPulse_Extractor::extract( $post->post_content );
		$table    = self::table();
		$existing = $wpdb->get_col(
			$wpdb->prepare( 'SELECT url_hash FROM %i WHERE post_id = %d', $table, $post_id )
		);

		// Array keys that look like numbers become integers in PHP; keep hashes as strings.
		$found_hashes = array_map( 'strval', array_keys( $found ) );

		// Delete rows whose link is no longer in the post.
		$stale = array_diff( $existing, $found_hashes );
		foreach ( $stale as $hash ) {
			$wpdb->delete(
				$table,
				array(
					'post_id'  => $post_id,
					'url_hash' => $hash,
				),
				array( '%d', '%s' )
			);
		}

		// Add rows for links that are new in this post.
		foreach ( $found as $hash => $link ) {
			$hash = (string) $hash;
			if ( in_array( $hash, $existing, true ) ) {
				continue;
			}
			self::insert( $post_id, $hash, $link['url'], $link['text'] );
		}

		if ( $stale || count( $found ) !== count( $existing ) ) {
			self::flush_cache();
		}

		return count( $found );
	}

	/**
	 * Adds one link row. If the same URL was already checked for another post,
	 * the old result is copied so we do not hit that URL again.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $hash    md5 of the URL.
	 * @param string $url     URL as written in the post.
	 * @param string $text    Link text.
	 */
	private static function insert( $post_id, $hash, $url, $text ) {
		global $wpdb;
		$table = self::table();

		$known = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT status, status_code, message, final_url, last_checked FROM %i WHERE url_hash = %s AND last_checked IS NOT NULL ORDER BY last_checked DESC LIMIT 1',
				$table,
				$hash
			),
			ARRAY_A
		);

		$row = array(
			'post_id'    => $post_id,
			'url'        => $url,
			'url_hash'   => $hash,
			'link_text'  => $text,
			'status'     => 'pending',
			'created_at' => self::now(),
		);

		if ( $known ) {
			$row['status']       = $known['status'];
			$row['status_code']  = (int) $known['status_code'];
			$row['message']      = $known['message'];
			$row['final_url']    = $known['final_url'];
			$row['last_checked'] = $known['last_checked'];
		}

		$wpdb->insert( $table, $row );
	}

	/**
	 * Is this post published and of a type the user wants scanned?
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public static function is_scannable( $post ) {
		$types = (array) LinkPulse_Settings::get( 'post_types' );
		return 'publish' === $post->post_status && in_array( $post->post_type, $types, true );
	}

	/**
	 * Removes all rows of one post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_for_post( $post_id ) {
		global $wpdb;
		$deleted = $wpdb->delete( self::table(), array( 'post_id' => $post_id ), array( '%d' ) );
		if ( $deleted ) {
			self::flush_cache();
		}
	}

	/**
	 * Deletes rows that belong to posts that were deleted, unpublished
	 * or whose post type is no longer being scanned.
	 */
	public static function remove_orphans() {
		global $wpdb;
		$post_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i', self::table() ) );
		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || ! self::is_scannable( $post ) ) {
				self::delete_for_post( (int) $post_id );
			}
		}
	}

	/**
	 * One link row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ),
			ARRAY_A
		);
	}

	/**
	 * Row ID for a URL inside a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     URL.
	 * @return int
	 */
	public static function find_id( $post_id, $url ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE post_id = %d AND url_hash = %s',
				self::table(),
				$post_id,
				LinkPulse_Extractor::hash( $url )
			)
		);
	}

	/**
	 * Unique URLs that still need a check.
	 *
	 * @param int         $limit          How many to return.
	 * @param string|null $checked_before Also include URLs checked before this
	 *                                    time (used by full scans). Null means
	 *                                    only never-checked URLs.
	 * @return array[] Each item has url_hash and url.
	 */
	public static function urls_to_check( $limit, $checked_before = null ) {
		global $wpdb;
		$table = self::table();

		if ( $checked_before ) {
			$sql = $wpdb->prepare(
				'SELECT url_hash, MIN(url) AS url FROM %i WHERE dismissed = 0 AND (last_checked IS NULL OR last_checked < %s) GROUP BY url_hash LIMIT %d',
				$table,
				$checked_before,
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				'SELECT url_hash, MIN(url) AS url FROM %i WHERE dismissed = 0 AND last_checked IS NULL GROUP BY url_hash LIMIT %d',
				$table,
				$limit
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * How many unique URLs still need a check.
	 *
	 * @param string|null $checked_before See urls_to_check().
	 * @return int
	 */
	public static function count_to_check( $checked_before = null ) {
		global $wpdb;
		$table = self::table();
		if ( $checked_before ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE dismissed = 0 AND (last_checked IS NULL OR last_checked < %s)',
					$table,
					$checked_before
				)
			);
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE dismissed = 0 AND last_checked IS NULL', $table )
		);
	}

	/**
	 * Saves a check result on every row that has this URL.
	 *
	 * @param string $hash   md5 of the URL.
	 * @param array  $result Result from LinkPulse_Checker::check().
	 */
	public static function save_result( $hash, $result ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'status'       => $result['status'],
				'status_code'  => (int) $result['code'],
				'message'      => substr( (string) $result['message'], 0, 250 ),
				'final_url'    => $result['final_url'],
				'last_checked' => self::now(),
			),
			array( 'url_hash' => $hash ),
			array( '%s', '%d', '%s', '%s', '%s' ),
			array( '%s' )
		);
		self::flush_cache();
	}

	/**
	 * Hides or un-hides a link from the results.
	 *
	 * @param int  $id        Row ID.
	 * @param bool $dismissed True to hide.
	 */
	public static function set_dismissed( $id, $dismissed ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'dismissed' => $dismissed ? 1 : 0 ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
		self::flush_cache();
	}

	/**
	 * Number of links per status (dismissed links are counted separately).
	 *
	 * @return array status => count, plus "total" and "dismissed".
	 */
	public static function counts() {
		$cached = get_transient( 'linkpulse_counts' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$table  = self::table();
		$counts = array_fill_keys( self::STATUSES, 0 );

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE dismissed = 0 GROUP BY status', $table ),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
		}

		$counts['total']     = array_sum( $counts );
		$counts['dismissed'] = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE dismissed = 1', $table )
		);

		set_transient( 'linkpulse_counts', $counts, HOUR_IN_SECONDS );
		return $counts;
	}

	/**
	 * Clears the cached counts after any change.
	 */
	public static function flush_cache() {
		delete_transient( 'linkpulse_counts' );
	}

	/**
	 * Rows for the admin table and CSV export.
	 *
	 * @param array $args {
	 *     @type string $view     all|broken|warning|redirect|ok|pending|dismissed.
	 *     @type string $search   Text to look for in URL or link text.
	 *     @type string $orderby  url|status|last_checked|post.
	 *     @type string $order    asc|desc.
	 *     @type int    $per_page Rows per page, 0 for all.
	 *     @type int    $paged    Page number.
	 * }
	 * @return array { items: array[], total: int }
	 */
	public static function query( $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'view'     => 'all',
				'search'   => '',
				'orderby'  => '',
				'order'    => 'desc',
				'per_page' => 20,
				'paged'    => 1,
			)
		);

		$where  = array();
		$params = array( self::table() );

		if ( 'dismissed' === $args['view'] ) {
			$where[] = 'dismissed = 1';
		} else {
			$where[] = 'dismissed = 0';
			if ( in_array( $args['view'], self::STATUSES, true ) ) {
				$where[]  = 'status = %s';
				$params[] = $args['view'];
			}
		}

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(url LIKE %s OR link_text LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$order = 'asc' === strtolower( $args['order'] ) ? 'ASC' : 'DESC';
		switch ( $args['orderby'] ) {
			case 'url':
				$order_sql = "url {$order}";
				break;
			case 'last_checked':
				$order_sql = "last_checked {$order}";
				break;
			case 'post':
				$order_sql = "post_id {$order}";
				break;
			default:
				// Most serious problems first.
				$order_sql = "CASE status WHEN 'broken' THEN 0 WHEN 'warning' THEN 1 WHEN 'redirect' THEN 2 WHEN 'pending' THEN 3 ELSE 4 END ASC, id DESC";
		}

		$where_sql = implode( ' AND ', $where );

		$total = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql only holds fixed SQL with placeholders.
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", $params )
		);

		$limit_sql = '';
		if ( $args['per_page'] > 0 ) {
			$params[]  = (int) $args['per_page'];
			$params[]  = ( max( 1, (int) $args['paged'] ) - 1 ) * (int) $args['per_page'];
			$limit_sql = 'LIMIT %d OFFSET %d';
		}

		$items = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed SQL pieces, values use placeholders.
			$wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$order_sql} {$limit_sql}", $params ),
			ARRAY_A
		);

		return array(
			'items' => $items ? $items : array(),
			'total' => $total,
		);
	}
}
