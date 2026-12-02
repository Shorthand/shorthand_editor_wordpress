<?php

namespace Shorthand\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Shorthand\Core\Loader;
use Shorthand\Plugin\Dependencies;
use WP_Post;

/**
 * Keeps a story's bundle in step with its post.
 *
 * When the post leaves publishing, the story is readied to be republished in
 * full: returning a post to draft and publishing it again is how an editor
 * forces every file to be written. When the post is permanently deleted, its
 * bundle files are removed.
 *
 * Registered in every request, not only in wp-admin. Both changes also run
 * from wp-cron, from REST and from WP-CLI, and WordPress drops the
 * `story_manifest` post meta with a deleted post. A delete this hook missed
 * would leave the files in uploads for good, named by nothing.
 *
 * `PostAPI` is built only for a story post with a story ID, so any other post
 * builds nothing.
 */
final class BundleCleanup {

	/**
	 * The story post type; other posts are left alone.
	 *
	 * @var string
	 */
	private $post_type;

	/**
	 * Builds `PostAPI` only when a story is deleted.
	 *
	 * @var \Shorthand\Plugin\Dependencies
	 */
	private $dependencies;

	/**
	 * Statuses a story is published in, and has files for.
	 */
	const PUBLISHING = array( 'publish', 'future' );

	public function __construct( string $post_type, Dependencies $dependencies ) {
		$this->post_type    = $post_type;
		$this->dependencies = $dependencies;
	}

	public function init( Loader $loader ): void {
		$loader->add_action( 'transition_post_status', $this, 'transition_post_status', 10, 3 );
		$loader->add_action( 'before_delete_post', $this, 'before_delete_post', 10, 2 );
	}

	/**
	 * Readies the story to be republished in full when its post leaves publishing.
	 *
	 * Any status counts, `private` and `trash` included: a full republish is
	 * only slower, never wrong.
	 *
	 * @param string   $new_status Status the post now has.
	 * @param string   $old_status Status the post had.
	 * @param \WP_Post $post       Post whose status changed.
	 */
	public function transition_post_status( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || $post->post_type !== $this->post_type ) {
			return;
		}

		if ( ! in_array( $old_status, self::PUBLISHING, true ) || in_array( $new_status, self::PUBLISHING, true ) ) {
			return;
		}

		$story_id = $this->story_id( $post->ID );
		if ( null === $story_id ) {
			return;
		}

		$this->dependencies->get_post_api()->unpublish_story( $post->ID, $story_id );
	}

	/**
	 * Removes every file the story's manifest names, before WordPress drops the manifest.
	 *
	 * @param int      $post_id Post being deleted.
	 * @param \WP_Post $post    Post being deleted.
	 */
	public function before_delete_post( int $post_id, WP_Post $post ): void {
		if ( $post->post_type !== $this->post_type ) {
			return;
		}

		$story_id = $this->story_id( $post_id );
		if ( null === $story_id ) {
			return;
		}

		$this->dependencies->get_post_api()->delete_story_bundle( $post_id, $story_id );
	}

	/**
	 * The post's story ID, or null when it names no bundle.
	 *
	 * Any code can write `story_id`. A value that is not a string names no
	 * bundle, and a `TypeError` in either hook would stop the post being
	 * saved or deleted.
	 *
	 * @param int $post_id Post to read.
	 */
	private function story_id( int $post_id ): ?string {
		$story_id = get_post_meta( $post_id, 'story_id', true );

		return is_string( $story_id ) && '' !== $story_id ? $story_id : null;
	}
}
