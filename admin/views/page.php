<?php
/**
 * LinkPulse admin page template.
 *
 * Variables available: $tab (links|settings).
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$linkpulse_state  = LinkPulse_Scanner::state();
$linkpulse_counts = LinkPulse_Links::counts();
?>
<div class="wrap linkpulse">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'LinkPulse', 'linkpulse' ); ?></h1>
	<?php if ( 'links' === $tab ) : ?>
		<button type="button" id="lp-scan" class="page-title-action" <?php disabled( $linkpulse_state['running'] ); ?>>
			<?php echo $linkpulse_state['running'] ? esc_html__( 'Scanning…', 'linkpulse' ) : esc_html__( 'Scan now', 'linkpulse' ); ?>
		</button>
	<?php endif; ?>
	<hr class="wp-header-end">

	<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'LinkPulse sections', 'linkpulse' ); ?>">
		<a href="<?php echo esc_url( LinkPulse_Admin::page_url() ); ?>" class="nav-tab <?php echo 'links' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Links', 'linkpulse' ); ?></a>
		<a href="<?php echo esc_url( LinkPulse_Admin::page_url( array( 'tab' => 'settings' ) ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'linkpulse' ); ?></a>
	</nav>

	<?php if ( 'settings' === $tab ) : ?>

		<?php settings_errors(); ?>
		<form method="post" action="options.php" class="lp-settings">
			<?php
			settings_fields( 'linkpulse' );
			do_settings_sections( LinkPulse_Admin::PAGE );
			submit_button();
			?>
		</form>

	<?php else : ?>

		<p class="lp-last-scan">
			<?php
			if ( $linkpulse_state['finished'] ) {
				printf(
					/* translators: %s: time difference like "2 hours". */
					esc_html__( 'Last full scan finished %s ago.', 'linkpulse' ),
					esc_html( human_time_diff( (int) $linkpulse_state['finished'] ) )
				);
			} elseif ( ! $linkpulse_state['running'] ) {
				esc_html_e( 'No scan has run yet.', 'linkpulse' );
			}

			$linkpulse_next = wp_next_scheduled( LinkPulse_Scanner::CRON_AUTO_SCAN );
			if ( $linkpulse_next ) {
				echo ' ';
				printf(
					/* translators: %s: time difference like "3 days". */
					esc_html__( 'Next automatic scan in %s.', 'linkpulse' ),
					esc_html( human_time_diff( time(), $linkpulse_next ) )
				);
			}
			?>
		</p>

		<div id="lp-progress" class="lp-progress" <?php echo $linkpulse_state['running'] ? '' : 'hidden'; ?>>
			<div class="lp-progress-head">
				<strong id="lp-progress-label" aria-live="polite"><?php esc_html_e( 'Starting scan…', 'linkpulse' ); ?></strong>
				<button type="button" id="lp-stop" class="button-link"><?php esc_html_e( 'Stop scan', 'linkpulse' ); ?></button>
			</div>
			<div class="lp-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span id="lp-bar-fill"></span></div>
			<p class="description"><?php esc_html_e( 'You can leave this page. The scan keeps running in the background.', 'linkpulse' ); ?></p>
		</div>

		<?php if ( 0 === $linkpulse_counts['total'] && ! $linkpulse_state['finished'] && ! $linkpulse_state['running'] ) : ?>
			<div class="lp-welcome">
				<h2><?php esc_html_e( 'Find broken links in your content', 'linkpulse' ); ?></h2>
				<p><?php esc_html_e( 'LinkPulse reads your published posts and pages, checks every link, and shows you which ones are broken, redirected or need a look. You can fix them right here.', 'linkpulse' ); ?></p>
				<p><button type="button" class="button button-primary button-hero" data-lp-start><?php esc_html_e( 'Run your first scan', 'linkpulse' ); ?></button></p>
			</div>
		<?php else : ?>

			<div class="lp-cards">
				<?php
				$linkpulse_cards = array(
					'broken'   => __( 'Broken', 'linkpulse' ),
					'warning'  => __( 'Needs attention', 'linkpulse' ),
					'redirect' => __( 'Redirects', 'linkpulse' ),
					'ok'       => __( 'Working', 'linkpulse' ),
					'total'    => __( 'Total links', 'linkpulse' ),
				);
				foreach ( $linkpulse_cards as $linkpulse_key => $linkpulse_label ) :
					$linkpulse_url = LinkPulse_Admin::page_url( 'total' === $linkpulse_key ? array() : array( 'view' => $linkpulse_key ) );
					?>
					<a class="lp-card lp-card--<?php echo esc_attr( $linkpulse_key ); ?>" href="<?php echo esc_url( $linkpulse_url ); ?>">
						<span class="lp-card-num" data-lp-count="<?php echo esc_attr( $linkpulse_key ); ?>"><?php echo esc_html( number_format_i18n( $linkpulse_counts[ $linkpulse_key ] ) ); ?></span>
						<span class="lp-card-label"><?php echo esc_html( $linkpulse_label ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>

			<?php
			require_once LINKPULSE_DIR . 'admin/class-linkpulse-list-table.php';
			$linkpulse_table = new LinkPulse_List_Table();
			$linkpulse_table->prepare_items();
			?>
			<form method="get" class="lp-table-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( LinkPulse_Admin::PAGE ); ?>">
				<?php
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- keeps the current filter while searching.
				$linkpulse_view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
				if ( $linkpulse_view ) {
					printf( '<input type="hidden" name="view" value="%s">', esc_attr( $linkpulse_view ) );
				}
				$linkpulse_table->views();
				$linkpulse_table->search_box( __( 'Search links', 'linkpulse' ), 'linkpulse' );
				$linkpulse_table->display();
				?>
			</form>

		<?php endif; ?>
	<?php endif; ?>
</div>
