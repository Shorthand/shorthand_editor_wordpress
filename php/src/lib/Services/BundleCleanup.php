<?php

namespace Shorthand\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Shorthand\Core\Loader;
use Shorthand\Plugin\Dependencies;
use WP_Post;

/**
 * Removes a story's bundle files whenever its post is permanently deleted.
 *
 * Registered in every request, not only in wp-admin. A permanent delete also
 * runs from wp-cron emptying the trash, from REST and from WP-CLI, and
 * WordPress drops the `story_manifest` post meta with the post. A delete this
 * hook missed would leave the files in uploads for good, named by nothing.
 *
 * `PostAPI` is built only for a story post with a story ID, so deleting any
 * other post builds nothing.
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

	public function __construct( string $post_type, Dependencies $dependencies ) {
		$this->post_type    = $post_type;
		$this->dependencies = $dependencies;
	}

	public function init( Loader $loader ): void {
		$loader->add_action( 'before_delete_post', $this, 'before_delete_post', 10, 2 );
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

		/*
		 * Any code can write `story_id`. A value that is not a string names no
		 * bundle, and a `TypeError` here would stop the post being deleted.
		 */
		$story_id = get_post_meta( $post_id, 'story_id', true );
		if ( ! is_string( $story_id ) || '' === $story_id ) {
			return;
		}

		$this->dependencies->get_post_api()->delete_story_bundle( $post_id, $story_id );
	}
}
