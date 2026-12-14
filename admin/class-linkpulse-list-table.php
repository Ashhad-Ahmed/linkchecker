<?php
/**
 * The links table on the LinkPulse page, built on WordPress' own WP_List_Table
 * so it looks and behaves like the Posts screen (views, search, sorting, pages).
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists link rows with filters and row actions.
 */
class LinkPulse_List_Table extends WP_List_Table {

	/**
	 * Current view (status filter).
	 *
	 * @var string
	 */
	private $view = 'all';

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
				'screen'   => 'tools_page_linkpulse',
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$view       = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'all';
		$allowed    = array_merge( array( 'all', 'dismissed' ), LinkPulse_Links::STATUSES );
		$this->view = in_array( $view, $allowed, true ) ? $view : 'all';

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'url' );
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'url'          => __( 'URL', 'linkpulse' ),
			'status'       => __( 'Status', 'linkpulse' ),
			'link_text'    => __( 'Link text', 'linkpulse' ),
			'post'         => __( 'Found in', 'linkpulse' ),
			'last_checked' => __( 'Last checked', 'linkpulse' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'url'          => array( 'url', false ),
			'post'         => array( 'post', false ),
			'last_checked' => array( 'last_checked', true ),
		);
	}

	/**
	 * Status filter links above the table.
	 *
	 * @return array
	 */
	protected function get_views() {
		$counts = LinkPulse_Links::counts();
		$items  = array(
			'all'       => array( __( 'All', 'linkpulse' ), $counts['total'] ),
			'broken'    => array( __( 'Broken', 'linkpulse' ), $counts['broken'] ),
			'warning'   => array( __( 'Needs attention', 'linkpulse' ), $counts['warning'] ),
			'redirect'  => array( __( 'Redirects', 'linkpulse' ), $counts['redirect'] ),
			'ok'        => array( __( 'Working', 'linkpulse' ), $counts['ok'] ),
			'pending'   => array( __( 'Not checked', 'linkpulse' ), $counts['pending'] ),
			'dismissed' => array( __( 'Hidden', 'linkpulse' ), $counts['dismissed'] ),
		);

		$views = array();
		foreach ( $items as $key => $item ) {
			if ( 'all' !== $key && 0 === $item[1] && $this->view !== $key ) {
				continue;
			}
			$views[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( LinkPulse_Admin::page_url( 'all' === $key ? array() : array( 'view' => $key ) ) ),
				$this->view === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $item[0] ),
				esc_html( number_format_i18n( $item[1] ) )
			);
		}
		return $views;
	}

	/**
	 * Loads the rows for the current page.
	 */
	public function prepare_items() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list parameters.
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable

		$per_page = $this->get_items_per_page( 'linkpulse_per_page', 20 );
		$data     = LinkPulse_Links::query(
			array(
				'view'     => $this->view,
				'search'   => $search,
				'orderby'  => $orderby,
				'order'    => $order,
				'per_page' => $per_page,
				'paged'    => $this->get_pagenum(),
			)
		);

		$this->items = $data['items'];

		// Load all posts of this page in one query instead of one per row.
		$post_ids = array_unique( array_map( 'intval', wp_list_pluck( $this->items, 'post_id' ) ) );
		if ( $post_ids ) {
			_prime_post_caches( $post_ids, false, false );
		}

		$this->set_pagination_args(
			array(
				'total_items' => $data['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $data['total'] / $per_page ),
			)
		);
	}

	/**
	 * Adds data-id to each row so JavaScript knows which link it is.
	 *
	 * @param array $item Row.
	 */
	public function single_row( $item ) {
		printf(
			'<tr id="lp-row-%1$d" data-id="%1$d" data-url="%2$s" data-final="%3$s" class="lp-row lp-row--%4$s">',
			(int) $item['id'],
			esc_attr( $item['url'] ),
			esc_attr( (string) $item['final_url'] ),
			esc_attr( $item['status'] )
		);
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * URL column with row actions and the inline edit / unlink panels.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_url( $item ) {
		$id       = (int) $item['id'];
		$absolute = LinkPulse_Extractor::to_absolute( $item['url'] );
		$title    = get_the_title( (int) $item['post_id'] );

		$html = sprintf(
			'<a class="lp-url" href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s">%3$s</a>',
			esc_url( $absolute ? $absolute : $item['url'] ),
			esc_attr( $item['url'] ),
			esc_html( LinkPulse_Admin::short_url( $item['url'] ) )
		);

		$actions = array();
		if ( (int) $item['dismissed'] ) {
			$actions['restore'] = $this->action_button( 'restore', __( 'Restore', 'linkpulse' ) );
		} else {
			$actions['edit'] = $this->action_button( 'edit', __( 'Edit URL', 'linkpulse' ) );
			if ( 'redirect' === $item['status'] && ! empty( $item['final_url'] ) ) {
				$actions['use_final'] = $this->action_button( 'use-final', __( 'Update to final URL', 'linkpulse' ) );
			}
			$actions['unlink']  = $this->action_button( 'unlink', __( 'Unlink', 'linkpulse' ), 'lp-danger' );
			$actions['recheck'] = $this->action_button( 'recheck', __( 'Recheck', 'linkpulse' ) );
			$actions['dismiss'] = $this->action_button( 'dismiss', __( 'Hide', 'linkpulse' ) );
		}
		$html .= $this->row_actions( $actions );

		// Inline edit form (hidden until "Edit URL" is clicked).
		$html .= sprintf(
			'<div class="lp-panel lp-edit" hidden>
				<label for="lp-edit-%1$d" class="screen-reader-text">%2$s</label>
				<input type="text" id="lp-edit-%1$d" class="lp-edit-input" value="%3$s" spellcheck="false" autocomplete="off">
				<div class="lp-panel-buttons">
					<button type="button" class="button button-primary" data-lp-action="save-edit">%4$s</button>
					<button type="button" class="button" data-lp-action="cancel">%5$s</button>
				</div>
				<p class="description">%6$s</p>
			</div>',
			$id,
			esc_html__( 'New URL', 'linkpulse' ),
			esc_attr( $item['url'] ),
			esc_html__( 'Update link', 'linkpulse' ),
			esc_html__( 'Cancel', 'linkpulse' ),
			/* translators: %s: post title. */
			esc_html( sprintf( __( 'Every link with this URL in "%s" is changed. WordPress keeps a revision, so you can undo it from the editor.', 'linkpulse' ), $title ) )
		);

		// Inline unlink confirmation.
		$html .= sprintf(
			'<div class="lp-panel lp-confirm" hidden>
				<p>%1$s</p>
				<div class="lp-panel-buttons">
					<button type="button" class="button lp-button-danger" data-lp-action="confirm-unlink">%2$s</button>
					<button type="button" class="button" data-lp-action="cancel">%3$s</button>
				</div>
			</div>',
			/* translators: %s: post title. */
			esc_html( sprintf( __( 'Remove this link from "%s"? The link text stays in the post.', 'linkpulse' ), $title ) ),
			esc_html__( 'Remove link', 'linkpulse' ),
			esc_html__( 'Cancel', 'linkpulse' )
		);

		$html .= '<p class="lp-row-msg" role="status" aria-live="polite"></p>';

		return $html;
	}

	/**
	 * A button used as a row action.
	 *
	 * @param string $action Action name for JavaScript.
	 * @param string $label  Visible text.
	 * @param string $class  Extra CSS class.
	 * @return string
	 */
	private function action_button( $action, $label, $class = '' ) {
		return sprintf(
			'<button type="button" class="button-link %1$s" data-lp-action="%2$s">%3$s</button>',
			esc_attr( $class ),
			esc_attr( $action ),
			esc_html( $label )
		);
	}

	/**
	 * Status column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		return LinkPulse_Admin::status_html( $item );
	}

	/**
	 * Link text column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_link_text( $item ) {
		$text = (string) $item['link_text'];
		return '' === $text ? '<span class="lp-muted">&mdash;</span>' : esc_html( $text );
	}

	/**
	 * Post the link was found in, with edit / view links.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_post( $item ) {
		$post_id = (int) $item['post_id'];
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return '<span class="lp-muted">&mdash;</span>';
		}

		$title = get_the_title( $post );
		$title = '' === $title ? __( '(no title)', 'linkpulse' ) : $title;
		$type  = get_post_type_object( $post->post_type );

		$html = '';
		$edit = get_edit_post_link( $post_id );
		if ( $edit ) {
			$html .= sprintf( '<a href="%1$s"><strong>%2$s</strong></a>', esc_url( $edit ), esc_html( $title ) );
		} else {
			$html .= '<strong>' . esc_html( $title ) . '</strong>';
		}

		$html .= sprintf(
			'<span class="lp-post-meta">%1$s · <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></span>',
			esc_html( $type ? $type->labels->singular_name : $post->post_type ),
			esc_url( get_permalink( $post ) ),
			esc_html__( 'View', 'linkpulse' )
		);

		return $html;
	}

	/**
	 * Last checked column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_last_checked( $item ) {
		if ( empty( $item['last_checked'] ) ) {
			return '<span class="lp-muted">' . esc_html__( 'Never', 'linkpulse' ) . '</span>';
		}
		$time = strtotime( $item['last_checked'] . ' UTC' );
		return sprintf(
			'<time datetime="%1$s" title="%2$s">%3$s</time>',
			esc_attr( gmdate( 'c', $time ) ),
			esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ),
			/* translators: %s: time difference like "5 mins". */
			esc_html( sprintf( __( '%s ago', 'linkpulse' ), human_time_diff( $time ) ) )
		);
	}

	/**
	 * Export button next to the pagination.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which || ! $this->has_items() ) {
			return;
		}
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'linkpulse_export',
					'view'   => $this->view,
				),
				admin_url( 'admin-post.php' )
			),
			'linkpulse_export'
		);
		printf(
			'<div class="alignleft actions"><a class="button" href="%1$s">%2$s</a></div>',
			esc_url( $url ),
			esc_html__( 'Export CSV', 'linkpulse' )
		);
	}

	/**
	 * Message when the table is empty.
	 */
	public function no_items() {
		if ( 'broken' === $this->view ) {
			esc_html_e( 'No broken links. Nice work!', 'linkpulse' );
			return;
		}
		esc_html_e( 'No links found here.', 'linkpulse' );
	}
}
