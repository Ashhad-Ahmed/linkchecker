<?php
/**
 * Changes or removes a link inside a post.
 *
 * @package LinkPulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Edits post content. Every change goes through wp_update_post(), so
 * WordPress keeps a revision and the user can undo it from the editor.
 */
class LinkPulse_Fixer {

	/**
	 * Replaces a URL with a new one in every link of the post that uses it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $old_url URL currently in the post.
	 * @param string $new_url New URL.
	 * @return int|WP_Error Number of links changed.
	 */
	public static function replace_url( $post_id, $old_url, $new_url ) {
		$content = get_post_field( 'post_content', $post_id, 'raw' );
		if ( ! is_string( $content ) ) {
			return new WP_Error( 'linkpulse_no_post', __( 'Post not found.', 'linkpulse' ) );
		}

		$changed   = 0;
		$processor = new WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( is_string( $href ) && LinkPulse_Extractor::clean_href( $href ) === $old_url ) {
				$processor->set_attribute( 'href', $new_url );
				++$changed;
			}
		}

		if ( 0 === $changed ) {
			return new WP_Error( 'linkpulse_not_found', __( 'The link was not found in the post. It may have been changed already. Run a new scan.', 'linkpulse' ) );
		}

		return self::save( $post_id, $processor->get_updated_html(), $changed );
	}

	/**
	 * Removes the link but keeps its text, e.g. <a href="x">Hello</a> becomes Hello.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     URL to unlink.
	 * @return int|WP_Error Number of links removed.
	 */
	public static function unlink( $post_id, $url ) {
		$content = get_post_field( 'post_content', $post_id, 'raw' );
		if ( ! is_string( $content ) ) {
			return new WP_Error( 'linkpulse_no_post', __( 'Post not found.', 'linkpulse' ) );
		}

		$changed = 0;
		$updated = preg_replace_callback(
			LinkPulse_Extractor::ANCHOR_REGEX,
			function ( $match ) use ( $url, &$changed ) {
				if ( LinkPulse_Extractor::clean_href( $match[2] ) !== $url ) {
					return $match[0];
				}
				++$changed;
				return $match[3];
			},
			$content
		);

		if ( null === $updated || 0 === $changed ) {
			return new WP_Error( 'linkpulse_not_found', __( 'The link was not found in the post. It may have been changed already. Run a new scan.', 'linkpulse' ) );
		}

		return self::save( $post_id, $updated, $changed );
	}

	/**
	 * Saves new content to the post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content New content.
	 * @param int    $changed How many links were changed.
	 * @return int|WP_Error
	 */
	private static function save( $post_id, $content, $changed ) {
		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				// wp_update_post() expects slashed data.
				'post_content' => wp_slash( $content ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $changed;
	}
}
