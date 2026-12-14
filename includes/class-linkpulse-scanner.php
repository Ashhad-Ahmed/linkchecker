<?php
/**
 * Runs scans in small batches so big sites never time out.
 *
 * A scan has two phases:
 *   1. collect - read posts and store their links in the table.
 *   2. check   - send a request to every unique URL and save the result.
 *
 * Batches are driven by the browser while the LinkPulse page is open, and by
 * WP-Cron in the background, so a scan keeps going if the page is closed.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scan state machine, cron jobs and post hooks.
 */
class LinkPulse_Scanner {

	const CRON_AUTO_SCAN  = 'linkpulse_auto_scan';
	const CRON_BATCH      = 'linkpulse_process_batch';
	const CRON_NEW_LINKS  = 'linkpulse_check_new_links';
	const STATE_OPTION    = 'linkpulse_scan_state';
	const LOCK            = 'linkpulse_batch_lock';
	const POSTS_PER_BATCH = 25;
	const URLS_PER_QUERY  = 5;
	const TIME_BUDGET     = 15; // Seconds of work per batch.

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( self::CRON_AUTO_SCAN, array( __CLASS__, 'start_auto_scan' ) );
		add_action( self::CRON_BATCH, array( __CLASS__, 'cron_batch' ) );
		add_action( self::CRON_NEW_LINKS, array( __CLASS__, 'check_new_links' ) );

		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete_post' ) );
		add_action( 'update_option_' . LinkPulse_Settings::OPTION, array( __CLASS__, 'on_settings_change' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Scan state
	 * ------------------------------------------------------------------ */

	/**
	 * Current scan state.
	 *
	 * @return array
	 */
	public static function state() {
		$defaults = array(
			'running'     => false,
			'phase'       => 'idle',
			'source'      => '',
			'started'     => 0,
			'started_gmt' => '',
			'finished'    => 0,
			'posts_total' => 0,
			'posts_done'  => 0,
			'urls_total'  => 0,
			'urls_done'   => 0,
		);
		$state    = get_option( self::STATE_OPTION, array() );
		return wp_parse_args( is_array( $state ) ? $state : array(), $defaults );
	}

	/**
	 * Saves the scan state (not autoloaded, it is only needed by the scanner).
	 *
	 * @param array $state State.
	 */
	private static function save_state( $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Starts a full scan.
	 *
	 * @param string $source manual or auto.
	 * @return array New state.
	 */
	public static function start( $source = 'manual' ) {
		$posts_total = 0;
		foreach ( (array) LinkPulse_Settings::get( 'post_types' ) as $type ) {
			$counts = wp_count_posts( $type );
			if ( isset( $counts->publish ) ) {
				$posts_total += (int) $counts->publish;
			}
		}

		$state = array(
			'running'     => true,
			'phase'       => 'collect',
			'source'      => $source,
			'started'     => time(),
			'started_gmt' => current_time( 'mysql', true ),
			'finished'    => 0,
			'posts_total' => $posts_total,
			'posts_done'  => 0,
			'urls_total'  => 0,
			'urls_done'   => 0,
		);
		self::save_state( $state );

		// Background fallback in case the browser tab is closed.
		wp_clear_scheduled_hook( self::CRON_BATCH );
		wp_schedule_single_event( time() + 20, self::CRON_BATCH );

		return self::state();
	}

	/**
	 * Stops the current scan. Links already checked keep their result.
	 *
	 * @return array New state.
	 */
	public static function stop() {
		$state            = self::state();
		$state['running'] = false;
		$state['phase']   = 'stopped';
		self::save_state( $state );
		wp_clear_scheduled_hook( self::CRON_BATCH );
		delete_transient( self::LOCK );
		return $state;
	}

	/**
	 * Does one batch of work. Safe to call from AJAX and from cron at the same
	 * time: a short lock makes sure only one batch runs at once.
	 *
	 * @return array State, with "busy" => true if another batch was running.
	 */
	public static function process_batch() {
		$state = self::state();
		if ( ! $state['running'] ) {
			return $state;
		}

		if ( get_transient( self::LOCK ) ) {
			$state['busy'] = true;
			return $state;
		}
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );

		$start = microtime( true );

		if ( 'collect' === $state['phase'] ) {
			$state = self::collect_batch( $state );
		}

		if ( 'check' === $state['phase'] ) {
			$state = self::check_batch( $state, $start );
		}

		self::save_state( $state );
		delete_transient( self::LOCK );

		if ( 'done' === $state['phase'] ) {
			self::finish( $state );
		}

		return self::state();
	}

	/**
	 * Phase 1: read the next group of posts and store their links.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function collect_batch( $state ) {
		$ids = get_posts(
			array(
				'post_type'        => (array) LinkPulse_Settings::get( 'post_types' ),
				'post_status'      => 'publish',
				'posts_per_page'   => self::POSTS_PER_BATCH,
				'offset'           => (int) $state['posts_done'],
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( $ids as $post_id ) {
			LinkPulse_Links::sync_post( $post_id );
		}

		$state['posts_done'] += count( $ids );

		if ( count( $ids ) < self::POSTS_PER_BATCH ) {
			// All posts read. Clean up rows of deleted/unpublished posts and move on.
			LinkPulse_Links::remove_orphans();
			$state['posts_done'] = max( $state['posts_done'], $state['posts_total'] );
			$state['phase']      = 'check';
			$state['urls_total'] = LinkPulse_Links::count_to_check( $state['started_gmt'] );
			$state['urls_done']  = 0;
		}

		return $state;
	}

	/**
	 * Phase 2: check URLs until the time budget for this batch is used.
	 *
	 * @param array $state State.
	 * @param float $start When this batch started (microtime).
	 * @return array
	 */
	private static function check_batch( $state, $start ) {
		$timeout = (int) LinkPulse_Settings::get( 'timeout' );

		while ( true ) {
			$urls = LinkPulse_Links::urls_to_check( self::URLS_PER_QUERY, $state['started_gmt'] );
			if ( empty( $urls ) ) {
				$state['phase'] = 'done';
				break;
			}

			foreach ( $urls as $row ) {
				self::check_url( $row['url_hash'], $row['url'] );
				// Stop early if one more slow request could pass the budget.
				if ( microtime( true ) - $start > self::TIME_BUDGET - $timeout ) {
					break 2;
				}
			}
		}

		$remaining           = LinkPulse_Links::count_to_check( $state['started_gmt'] );
		$state['urls_total'] = max( (int) $state['urls_total'], (int) $state['urls_done'] + $remaining );
		$state['urls_done']  = $state['urls_total'] - $remaining;

		return $state;
	}

	/**
	 * Marks the scan finished and sends the email report if enabled.
	 *
	 * @param array $state State.
	 */
	private static function finish( $state ) {
		$state['running']  = false;
		$state['phase']    = 'done';
		$state['finished'] = time();
		self::save_state( $state );
		wp_clear_scheduled_hook( self::CRON_BATCH );
		LinkPulse_Links::flush_cache();

		if ( 'auto' === $state['source'] && LinkPulse_Settings::get( 'email_report' ) ) {
			self::send_report();
		}
	}

	/**
	 * Checks one URL and saves the result on every row that uses it.
	 *
	 * @param string $hash md5 of the URL.
	 * @param string $url  URL.
	 * @return array Result.
	 */
	public static function check_url( $hash, $url ) {
		$result = LinkPulse_Checker::check( $url );
		LinkPulse_Links::save_result( $hash, $result );
		return $result;
	}

	/* ---------------------------------------------------------------------
	 * Cron jobs
	 * ------------------------------------------------------------------ */

	/**
	 * Scheduled daily/weekly scan.
	 */
	public static function start_auto_scan() {
		$state = self::state();
		if ( $state['running'] ) {
			return;
		}
		self::start( 'auto' );
	}

	/**
	 * Background batch; schedules the next one until the scan is done.
	 */
	public static function cron_batch() {
		$state = self::process_batch();
		if ( $state['running'] ) {
			wp_schedule_single_event( time() + 10, self::CRON_BATCH );
		}
	}

	/**
	 * Checks links that were added since the last scan (when a post is saved).
	 */
	public static function check_new_links() {
		$state = self::state();
		if ( $state['running'] || get_transient( self::LOCK ) ) {
			// A full scan will check them anyway.
			return;
		}

		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );
		$start   = microtime( true );
		$timeout = (int) LinkPulse_Settings::get( 'timeout' );

		foreach ( LinkPulse_Links::urls_to_check( 20 ) as $row ) {
			self::check_url( $row['url_hash'], $row['url'] );
			if ( microtime( true ) - $start > self::TIME_BUDGET - $timeout ) {
				break;
			}
		}
		delete_transient( self::LOCK );

		if ( LinkPulse_Links::count_to_check() > 0 ) {
			wp_schedule_single_event( time() + 30, self::CRON_NEW_LINKS );
		}
	}

	/**
	 * (Re)creates the daily/weekly scan event from settings.
	 */
	public static function schedule_auto_scan() {
		wp_clear_scheduled_hook( self::CRON_AUTO_SCAN );
		$frequency = LinkPulse_Settings::get( 'frequency' );
		if ( in_array( $frequency, array( 'daily', 'weekly' ), true ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $frequency, self::CRON_AUTO_SCAN );
		}
	}

	/* ---------------------------------------------------------------------
	 * Hooks
	 * ------------------------------------------------------------------ */

	/**
	 * Keeps the table up to date when a post is saved, so new links are
	 * checked within a minute without waiting for the next full scan.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$tracked = in_array( $post->post_type, (array) LinkPulse_Settings::get( 'post_types' ), true );
		if ( ! $tracked ) {
			return;
		}

		LinkPulse_Links::sync_post( $post_id );

		if ( LinkPulse_Links::count_to_check() > 0 && ! wp_next_scheduled( self::CRON_NEW_LINKS ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_NEW_LINKS );
		}
	}

	/**
	 * Removes links of a deleted post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete_post( $post_id ) {
		LinkPulse_Links::delete_for_post( $post_id );
	}

	/**
	 * Reschedules the automatic scan when the frequency setting changes.
	 *
	 * @param array $old_value Old settings.
	 * @param array $new_value New settings.
	 */
	public static function on_settings_change( $old_value, $new_value ) {
		$old = isset( $old_value['frequency'] ) ? $old_value['frequency'] : '';
		$new = isset( $new_value['frequency'] ) ? $new_value['frequency'] : '';
		if ( $old !== $new ) {
			self::schedule_auto_scan();
		}
	}

	/**
	 * Emails a short summary after an automatic scan, only if there are problems.
	 */
	private static function send_report() {
		$counts = LinkPulse_Links::counts();
		if ( 0 === $counts['broken'] && 0 === $counts['warning'] ) {
			return;
		}

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: 1: number of broken links, 2: site name. */
			_n( '[LinkPulse] %1$d broken link found on %2$s', '[LinkPulse] %1$d broken links found on %2$s', $counts['broken'], 'linkpulse' ),
			$counts['broken'],
			$site
		);

		$lines   = array();
		/* translators: %s: site address. */
		$lines[] = sprintf( __( 'LinkPulse finished scanning %s.', 'linkpulse' ), home_url() );
		$lines[] = '';
		/* translators: %d: number of links. */
		$lines[] = sprintf( __( 'Broken: %d', 'linkpulse' ), $counts['broken'] );
		/* translators: %d: number of links. */
		$lines[] = sprintf( __( 'Need attention: %d', 'linkpulse' ), $counts['warning'] );
		/* translators: %d: number of links. */
		$lines[] = sprintf( __( 'Redirects: %d', 'linkpulse' ), $counts['redirect'] );
		$lines[] = '';
		$lines[] = __( 'Review and fix them here:', 'linkpulse' );
		$lines[] = admin_url( 'tools.php?page=linkpulse&view=broken' );

		wp_mail( LinkPulse_Settings::get( 'email' ), $subject, implode( "\n", $lines ) );
	}
}
