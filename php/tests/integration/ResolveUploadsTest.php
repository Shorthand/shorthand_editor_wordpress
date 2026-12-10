<?php

use Shorthand\Core\Version;
use Shorthand\Plugin\Dependencies;
use Shorthand\Services\Files\Uploads;
use Shorthand\Services\Permissions;

/**
 * The uploads filter is applied on the first file operation, not when
 * `PostAPI` is built.
 *
 * An admin request builds `PostAPI` at `plugins_loaded` priority 10, through
 * `Dependencies::get_admin()`. A sidecar may add its filter later than that,
 * and before `init`. Its store must still receive the delete.
 */
class ResolveUploadsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';

		set_current_screen( 'edit-tse_story' );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );

		parent::tear_down();
	}

	public function test_a_filter_added_after_the_admin_is_built_receives_the_delete(): void {
		$this->assertTrue( is_admin() );

		/* A fresh instance: the plugin's own one may have chosen its store already. */
		$dependencies = new Dependencies( new Version(), new Permissions() );
		$dependencies->get_admin();

		$uploads = new RecordedUploads();

		add_filter(
			'theshed_uploads',
			static function () use ( $uploads ) {
				return $uploads;
			}
		);

		$post_id = self::factory()->post->create( array( 'post_type' => 'tse_story' ) );

		update_post_meta(
			$post_id,
			'story_manifest',
			array(
				'article.html' => array(
					'size' => 1,
					'crc'  => 1,
				),
			)
		);

		$dependencies->get_post_api()->delete_story_bundle( $post_id, 'aBc123' );

		$this->assertSame(
			array( wp_upload_dir()['basedir'] . "/shorthand/{$post_id}/aBc123/article.html" ),
			$uploads->deleted
		);
	}
}

/**
 * Records deletes, and touches no file.
 */
final class RecordedUploads implements Uploads {

	/** @var string[] */
	public $deleted = array();

	public function write( string $source_path, string $dest_path ) {
		return true;
	}

	public function read_into( string $path, string $local_path ): bool {
		return true;
	}

	public function delete( string $path ): bool {
		$this->deleted[] = $path;

		return true;
	}

	public function make_dir( string $path ): bool {
		return true;
	}

	public function key( string $path ): string {
		return strtolower( $path );
	}
}
