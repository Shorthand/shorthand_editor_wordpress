<?php

/**
 * A story whose post leaves publishing outside wp-admin, as REST and WP-CLI
 * unpublish, is readied to be republished in full. Its files stay.
 */
class LeavePublishingTest extends WP_UnitTestCase {

	public function test_returning_a_story_to_draft_outside_wp_admin_marks_its_store_stale(): void {
		$this->assertFalse( is_admin() );

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'tse_story',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $post_id, 'story_id', 'aBc123' );
		update_post_meta( $post_id, 'story_version', 12 );
		update_post_meta(
			$post_id,
			'story_update',
			array(
				'nonce'    => '11111',
				'progress' => null,
			)
		);

		$uploads = wp_upload_dir();
		$path    = $uploads['basedir'] . "/shorthand/{$post_id}/aBc123";
		$url     = $uploads['baseurl'] . "/shorthand/{$post_id}/aBc123";
		$file    = $path . '/article.html';

		wp_mkdir_p( $path );
		file_put_contents( $file, '<h1>Story</h1>' );
		update_post_meta(
			$post_id,
			'story_store',
			array( 'url' => $url )
		);

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		$this->assertFileExists( $file );
		$this->assertSame(
			array(
				'url'   => $url,
				'stale' => true,
			),
			get_post_meta( $post_id, 'story_store', true )
		);
		$this->assertFalse( metadata_exists( 'post', $post_id, 'story_version' ) );
		$this->assertNotSame( '11111', get_post_meta( $post_id, 'story_update', true )['nonce'] );
	}
}
