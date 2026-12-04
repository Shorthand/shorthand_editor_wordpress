<?php

/**
 * A story's files are removed when its post is permanently deleted outside
 * wp-admin, as wp-cron, REST and WP-CLI delete.
 */
class PermanentDeleteTest extends WP_UnitTestCase {

	public function test_a_permanent_delete_outside_wp_admin_removes_the_story_files(): void {
		$this->assertFalse( is_admin() );

		$post_id = self::factory()->post->create( array( 'post_type' => 'tse_story' ) );
		update_post_meta( $post_id, 'story_id', 'aBc123' );

		$file = wp_upload_dir()['basedir'] . "/shorthand/{$post_id}/aBc123/article.html";
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, '<h1>Story</h1>' );

		update_post_meta(
			$post_id,
			'story_manifest',
			array(
				'article.html' => array(
					'size' => 14,
					'crc'  => crc32( '<h1>Story</h1>' ),
				),
			)
		);

		$this->assertFileExists( $file );

		wp_delete_post( $post_id, true );

		$this->assertFileDoesNotExist( $file );
	}
}
