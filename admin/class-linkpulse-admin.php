<?php
/**
 * Admin screen: menu, page, settings, AJAX actions and CSV export.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything the user sees in wp-admin.
 */
class LinkPulse_Admin {

	const PAGE       = 'linkpulse';
	const CAPABILITY = 'manage_options';
	const NONCE      = 'linkpulse_ajax';

	/**
	 * Hook suffix of our page, used to load CSS/JS only there.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Registers admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_linkpulse_export', array( __CLASS__, 'export_csv' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LINKPULSE_FILE ), array( __CLASS__, 'action_links' ) );

		foreach ( array( 'start', 'process', 'stop', 'recheck', 'edit', 'unlink', 'dismiss' ) as $action ) {
			add_action( 'wp_ajax_linkpulse_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	/**
	 * Adds Tools > LinkPulse, with a red bubble showing broken links.
	 */
	public static function add_menu() {
		$counts = LinkPulse_Links::counts();
		$bubble = '';
		if ( $counts['broken'] > 0 ) {
			$bubble = sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count">%2$s</span></span>',
				(int) $counts['broken'],
				esc_html( number_format_i18n( $counts['broken'] ) )
			);
		}

		self::$hook = add_management_page(
			__( 'LinkPulse - Broken Link Checker', 'linkpulse' ),
			'LinkPulse' . $bubble,
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Adds a "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::page_url( array( 'tab' => 'settings' ) ) ),
				esc_html__( 'Settings', 'linkpulse' )
			)
		);
		return $links;
	}

	/**
	 * URL of our admin page.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Loads CSS and JS on our page only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue_assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}

		wp_enqueue_style( 'linkpulse-admin', LINKPULSE_URL . 'assets/css/admin.css', array(), LINKPULSE_VERSION );
		wp_enqueue_script( 'linkpulse-admin', LINKPULSE_URL . 'assets/js/admin.js', array(), LINKPULSE_VERSION, true );

		wp_localize_script(
			'linkpulse-admin',
			'LinkPulseData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'scan'    => self::scan_payload(),
				'i18n'    => array(
					'starting'  => __( 'Starting scan…', 'linkpulse' ),
					'checking'  => __( 'Checking…', 'linkpulse' ),
					'saving'    => __( 'Saving…', 'linkpulse' ),
					'complete'  => __( 'Scan complete. Refreshing results…', 'linkpulse' ),
					'stopped'   => __( 'Scan stopped.', 'linkpulse' ),
					'error'     => __( 'Something went wrong. Please try again.', 'linkpulse' ),
					'emptyUrl'  => __( 'Please enter a URL.', 'linkpulse' ),
					'scanning'  => __( 'Scanning…', 'linkpulse' ),
					'scanNow'   => __( 'Scan now', 'linkpulse' ),
					'dismissed' => __( 'Hidden from results.', 'linkpulse' ),
					'restored'  => __( 'Restored.', 'linkpulse' ),
					'unlinked'  => __( 'Link removed. The text stays in the post.', 'linkpulse' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	/**
	 * Prints the admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'links';
		$tab = 'settings' === $tab ? 'settings' : 'links';

		require LINKPULSE_DIR . 'admin/views/page.php';
	}

	/**
	 * Status badge HTML used in the table and returned by AJAX.
	 *
	 * @param array $row Link row.
	 * @return string
	 */
	public static function status_html( $row ) {
		$labels = self::status_labels();
		$status = isset( $labels[ $row['status'] ] ) ? $row['status'] : 'pending';
		$label  = $labels[ $status ];

		if ( (int) $row['status_code'] > 0 ) {
			$label .= ' · ' . (int) $row['status_code'];
		}

		$html = sprintf( '<span class="lp-status lp-status--%1$s">%2$s</span>', esc_attr( $status ), esc_html( $label ) );

		if ( 'pending' !== $status && '' !== $row['message'] && 'ok' !== $status ) {
			$html .= sprintf( '<span class="lp-status-msg">%s</span>', esc_html( $row['message'] ) );
		}

		if ( ! empty( $row['final_url'] ) && in_array( $status, array( 'redirect', 'broken', 'warning' ), true ) ) {
			$html .= sprintf(
				'<span class="lp-status-msg lp-final">&rarr; <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></span>',
				esc_url( $row['final_url'] ),
				esc_html( self::short_url( $row['final_url'] ) )
			);
		}

		return $html;
	}

	/**
	 * Human labels for each status.
	 *
	 * @return array
	 */
	public static function status_labels() {
		return array(
			'broken'   => __( 'Broken', 'linkpulse' ),
			'warning'  => __( 'Needs attention', 'linkpulse' ),
			'redirect' => __( 'Redirect', 'linkpulse' ),
			'ok'       => __( 'Working', 'linkpulse' ),
			'pending'  => __( 'Not checked yet', 'linkpulse' ),
		);
	}

	/**
	 * Shortens long URLs for display.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function short_url( $url ) {
		$url = preg_replace( '#^https?://(www\.)?#i', '', $url );
		if ( mb_strlen( $url ) > 70 ) {
			$url = mb_substr( $url, 0, 45 ) . '…' . mb_substr( $url, -20 );
		}
		return $url;
	}

	/**
	 * Progress data for the browser.
	 *
	 * @param array|null $state Scan state.
	 * @return array
	 */
	public static function scan_payload( $state = null ) {
		$state = $state ? $state : LinkPulse_Scanner::state();

		$percent = 0;
		$label   = '';
		if ( 'collect' === $state['phase'] ) {
			$done    = (int) $state['posts_done'];
			$total   = max( 1, (int) $state['posts_total'] );
			$percent = (int) floor( min( 1, $done / $total ) * 25 );
			/* translators: 1: posts read so far, 2: total posts. */
			$label = sprintf( __( 'Reading content: %1$s of %2$s posts', 'linkpulse' ), number_format_i18n( $done ), number_format_i18n( (int) $state['posts_total'] ) );
		} elseif ( 'check' === $state['phase'] ) {
			$done    = (int) $state['urls_done'];
			$total   = max( 1, (int) $state['urls_total'] );
			$percent = 25 + (int) floor( min( 1, $done / $total ) * 75 );
			/* translators: 1: links checked so far, 2: total links. */
			$label = sprintf( __( 'Checking links: %1$s of %2$s', 'linkpulse' ), number_format_i18n( $done ), number_format_i18n( (int) $state['urls_total'] ) );
		} elseif ( 'done' === $state['phase'] ) {
			$percent = 100;
		}

		return array(
			'running' => (bool) $state['running'],
			'busy'    => ! empty( $state['busy'] ),
			'phase'   => $state['phase'],
			'percent' => $percent,
			'label'   => $label,
			'counts'  => LinkPulse_Links::counts(),
		);
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * Registers the settings and their fields.
	 */
	public static function register_settings() {
		register_setting(
			'linkpulse',
			LinkPulse_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'LinkPulse_Settings', 'sanitize' ),
				'default'           => LinkPulse_Settings::defaults(),
			)
		);

		add_settings_section( 'linkpulse_main', '', '__return_false', self::PAGE );

		$fields = array(
			'post_types' => __( 'Content to scan', 'linkpulse' ),
			'frequency'  => __( 'Automatic scans', 'linkpulse' ),
			'timeout'    => __( 'Request timeout', 'linkpulse' ),
			'exclude'    => __( 'Skip these domains', 'linkpulse' ),
			'email'      => __( 'Email report', 'linkpulse' ),
		);
		foreach ( $fields as $id => $title ) {
			add_settings_field( 'linkpulse_' . $id, $title, array( __CLASS__, 'field_' . $id ), self::PAGE, 'linkpulse_main' );
		}
	}

	/**
	 * Name attribute for a settings field.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private static function field_name( $key ) {
		return LinkPulse_Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Post type checkboxes.
	 */
	public static function field_post_types() {
		$selected = (array) LinkPulse_Settings::get( 'post_types' );
		echo '<fieldset>';
		foreach ( LinkPulse_Settings::available_post_types() as $slug => $label ) {
			printf(
				'<label class="lp-check"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> %4$s</label>',
				esc_attr( self::field_name( 'post_types' ) ),
				esc_attr( $slug ),
				checked( in_array( $slug, $selected, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '<p class="description">' . esc_html__( 'Links inside published items of these types are checked.', 'linkpulse' ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Scan frequency select.
	 */
	public static function field_frequency() {
		$value   = LinkPulse_Settings::get( 'frequency' );
		$options = array(
			'off'    => __( 'Off (scan manually)', 'linkpulse' ),
			'daily'  => __( 'Once a day', 'linkpulse' ),
			'weekly' => __( 'Once a week', 'linkpulse' ),
		);
		printf( '<select name="%s">', esc_attr( self::field_name( 'frequency' ) ) );
		foreach ( $options as $key => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Runs in the background with WP-Cron. New links are also checked about a minute after you publish or update a post.', 'linkpulse' ) . '</p>';
	}

	/**
	 * Timeout field.
	 */
	public static function field_timeout() {
		printf(
			'<input type="number" min="3" max="30" step="1" class="small-text" name="%1$s" value="%2$d"> %3$s',
			esc_attr( self::field_name( 'timeout' ) ),
			(int) LinkPulse_Settings::get( 'timeout' ),
			esc_html__( 'seconds', 'linkpulse' )
		);
		echo '<p class="description">' . esc_html__( 'How long to wait for a site to answer before marking it as timed out.', 'linkpulse' ) . '</p>';
	}

	/**
	 * Excluded domains textarea.
	 */
	public static function field_exclude() {
		printf(
			'<textarea name="%1$s" rows="4" class="large-text code" placeholder="facebook.com&#10;linkedin.com">%2$s</textarea>',
			esc_attr( self::field_name( 'exclude' ) ),
			esc_textarea( LinkPulse_Settings::get( 'exclude' ) )
		);
		echo '<p class="description">' . esc_html__( 'One domain per line. Useful for sites that block automatic checks (social networks often do). Subdomains are skipped too.', 'linkpulse' ) . '</p>';
	}

	/**
	 * Email report fields.
	 */
	public static function field_email() {
		printf(
			'<label class="lp-check"><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
			esc_attr( self::field_name( 'email_report' ) ),
			checked( (int) LinkPulse_Settings::get( 'email_report' ), 1, false ),
			esc_html__( 'Email me when an automatic scan finds problems', 'linkpulse' )
		);
		printf(
			'<p><input type="email" class="regular-text" name="%1$s" value="%2$s" aria-label="%3$s"></p>',
			esc_attr( self::field_name( 'email' ) ),
			esc_attr( LinkPulse_Settings::get( 'email' ) ),
			esc_attr__( 'Email address', 'linkpulse' )
		);
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	/**
	 * Checks nonce and permission for every AJAX request.
	 */
	private static function verify_ajax() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page and try again.', 'linkpulse' ) ), 403 );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'linkpulse' ) ), 403 );
		}
	}

	/**
	 * Reads the link row sent by the browser and checks the user can edit its post.
	 *
	 * @return array Row.
	 */
	private static function row_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_ajax().
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$row = $id ? LinkPulse_Links::get( $id ) : null;
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'This link no longer exists. Reload the page.', 'linkpulse' ) ), 404 );
		}
		if ( ! current_user_can( 'edit_post', (int) $row['post_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this post.', 'linkpulse' ) ), 403 );
		}
		return $row;
	}

	/**
	 * HTML of one table row (so the browser can swap it in place).
	 *
	 * @param int $id Row ID.
	 * @return string
	 */
	private static function row_html( $id ) {
		$row = LinkPulse_Links::get( $id );
		if ( ! $row ) {
			return '';
		}
		require_once LINKPULSE_DIR . 'admin/class-linkpulse-list-table.php';
		$table = new LinkPulse_List_Table();
		ob_start();
		$table->single_row( $row );
		return ob_get_clean();
	}

	/**
	 * Starts a scan and runs the first batch.
	 */
	public static function ajax_start() {
		self::verify_ajax();
		LinkPulse_Scanner::start( 'manual' );
		wp_send_json_success( self::scan_payload( LinkPulse_Scanner::process_batch() ) );
	}

	/**
	 * Runs one batch.
	 */
	public static function ajax_process() {
		self::verify_ajax();
		wp_send_json_success( self::scan_payload( LinkPulse_Scanner::process_batch() ) );
	}

	/**
	 * Stops the scan.
	 */
	public static function ajax_stop() {
		self::verify_ajax();
		wp_send_json_success( self::scan_payload( LinkPulse_Scanner::stop() ) );
	}

	/**
	 * Checks one link again right now.
	 */
	public static function ajax_recheck() {
		self::verify_ajax();
		$row = self::row_from_request();
		LinkPulse_Scanner::check_url( $row['url_hash'], $row['url'] );
		wp_send_json_success(
			array(
				'row'    => self::row_html( (int) $row['id'] ),
				'counts' => LinkPulse_Links::counts(),
			)
		);
	}

	/**
	 * Replaces the URL in the post, then checks the new URL.
	 */
	public static function ajax_edit() {
		self::verify_ajax();
		$row = self::row_from_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_ajax().
		$new_url = isset( $_POST['url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['url'] ) ) ) : '';
		if ( '' === $new_url ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid URL.', 'linkpulse' ) ), 400 );
		}

		if ( $new_url === $row['url'] ) {
			wp_send_json_error( array( 'message' => __( 'The new URL is the same as the old one.', 'linkpulse' ) ), 400 );
		}

		$result = LinkPulse_Fixer::replace_url( (int) $row['post_id'], $row['url'], $new_url );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		// Saving the post re-synced its links; make sure, then check the new URL now.
		LinkPulse_Links::sync_post( (int) $row['post_id'] );
		$new_id = LinkPulse_Links::find_id( (int) $row['post_id'], $new_url );
		if ( $new_id ) {
			LinkPulse_Scanner::check_url( LinkPulse_Extractor::hash( $new_url ), $new_url );
		}

		wp_send_json_success(
			array(
				'row'     => $new_id ? self::row_html( $new_id ) : '',
				'counts'  => LinkPulse_Links::counts(),
				/* translators: %d: number of links updated. */
				'message' => sprintf( _n( '%d link updated.', '%d links updated.', $result, 'linkpulse' ), $result ),
			)
		);
	}

	/**
	 * Removes the link from the post but keeps its text.
	 */
	public static function ajax_unlink() {
		self::verify_ajax();
		$row    = self::row_from_request();
		$result = LinkPulse_Fixer::unlink( (int) $row['post_id'], $row['url'] );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		LinkPulse_Links::sync_post( (int) $row['post_id'] );
		wp_send_json_success( array( 'counts' => LinkPulse_Links::counts() ) );
	}

	/**
	 * Hides a link from results, or shows it again.
	 */
	public static function ajax_dismiss() {
		self::verify_ajax();
		$row = self::row_from_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_ajax().
		$dismiss = ! empty( $_POST['dismiss'] );
		LinkPulse_Links::set_dismissed( (int) $row['id'], $dismiss );
		wp_send_json_success( array( 'counts' => LinkPulse_Links::counts() ) );
	}

	/* ---------------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------------ */

	/**
	 * Downloads the current view as a CSV file.
	 */
	public static function export_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'linkpulse' ), 403 );
		}
		check_admin_referer( 'linkpulse_export' );

		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'all';
		$data = LinkPulse_Links::query(
			array(
				'view'     => $view,
				'per_page' => 0,
			)
		);

		$filename = sprintf( 'linkpulse-%1$s-%2$s.csv', $view, gmdate( 'Y-m-d' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$labels = self::status_labels();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- writing to the output stream, not a file.
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel shows Urdu/Arabic text correctly.

		fputcsv( $out, array( 'URL', 'Status', 'HTTP code', 'Details', 'Redirects to', 'Link text', 'Found in', 'Post URL', 'Last checked (UTC)' ) );
		foreach ( $data['items'] as $row ) {
			fputcsv(
				$out,
				array_map(
					array( __CLASS__, 'csv_safe' ),
					array(
						$row['url'],
						isset( $labels[ $row['status'] ] ) ? $labels[ $row['status'] ] : $row['status'],
						$row['status_code'] ? $row['status_code'] : '',
						$row['message'],
						$row['final_url'],
						$row['link_text'],
						get_the_title( (int) $row['post_id'] ),
						get_permalink( (int) $row['post_id'] ),
						$row['last_checked'],
					)
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- output stream.
		exit;
	}

	/**
	 * Stops spreadsheet apps from running a cell as a formula.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}
}
