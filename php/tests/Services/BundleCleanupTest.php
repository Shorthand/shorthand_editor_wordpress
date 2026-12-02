<?php

declare(strict_types=1);

namespace Shorthand\Tests\Services;

use Shorthand\Plugin\Dependencies;
use Shorthand\Services\BundleCleanup;
use Shorthand\Services\PostAPI;
use Shorthand\Tests\WordPressTestCase;
use WP_Post;

/**
 * Readying a story for a full republish when its post leaves publishing, and
 * removing its files when its post is permanently deleted.
 */
final class BundleCleanupTest extends WordPressTestCase {

	const POST_TYPE = 'tse_story';

	/**
	 * Deleting any other post must not build `PostAPI`.
	 */
	public function test_a_post_of_another_type_builds_nothing(): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		\tests_wp_set_post_meta( 7, 'story_id', 'aBc123' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->before_delete_post( 7, $this->post( 7, 'post' ) );
	}

	public function test_a_story_without_a_story_id_builds_nothing(): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->before_delete_post( 7, $this->post( 7, self::POST_TYPE ) );
	}

	/**
	 * Any code can write `story_id`. A value that is not a string names no
	 * bundle, and must not throw inside `before_delete_post`, where a fatal
	 * would stop the post itself from being deleted.
	 */
	public function test_a_story_id_that_is_not_a_string_builds_nothing(): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		\tests_wp_set_post_meta( 7, 'story_id', array( 'aBc123' ) );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->before_delete_post( 7, $this->post( 7, self::POST_TYPE ) );
	}

	public function test_a_story_has_its_bundle_deleted(): void {
		$post_api = $this->createMock( PostAPI::class );
		$post_api->expects( $this->once() )
			->method( 'delete_story_bundle' )
			->with( 7, 'aBc123' );

		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->method( 'get_post_api' )->willReturn( $post_api );

		\tests_wp_set_post_meta( 7, 'story_id', 'aBc123' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->before_delete_post( 7, $this->post( 7, self::POST_TYPE ) );
	}

	/**
	 * @dataProvider departures
	 */
	public function test_a_story_leaving_publishing_is_readied_for_a_full_republish( string $old_status, string $new_status ): void {
		$post_api = $this->createMock( PostAPI::class );
		$post_api->expects( $this->once() )
			->method( 'unpublish_story' )
			->with( 7, 'aBc123' );

		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->method( 'get_post_api' )->willReturn( $post_api );

		\tests_wp_set_post_meta( 7, 'story_id', 'aBc123' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->transition_post_status( $new_status, $old_status, $this->post( 7, self::POST_TYPE ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function departures(): array {
		return array(
			'published to draft'     => array( 'publish', 'draft' ),
			'published to pending'   => array( 'publish', 'pending' ),
			'published to private'   => array( 'publish', 'private' ),
			'published to trash'     => array( 'publish', 'trash' ),
			'scheduled to draft'     => array( 'future', 'draft' ),
		);
	}

	/**
	 * A save that stays in, or enters, publishing leaves the story alone.
	 *
	 * @dataProvider non_departures
	 */
	public function test_a_story_not_leaving_publishing_builds_nothing( string $old_status, string $new_status ): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		\tests_wp_set_post_meta( 7, 'story_id', 'aBc123' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->transition_post_status( $new_status, $old_status, $this->post( 7, self::POST_TYPE ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function non_departures(): array {
		return array(
			'draft saved'          => array( 'draft', 'draft' ),
			'draft published'      => array( 'draft', 'publish' ),
			'published saved'      => array( 'publish', 'publish' ),
			'scheduled going live' => array( 'future', 'publish' ),
			'draft to pending'     => array( 'draft', 'pending' ),
			'new post'             => array( 'new', 'auto-draft' ),
		);
	}

	public function test_a_post_of_another_type_leaving_publishing_builds_nothing(): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		\tests_wp_set_post_meta( 7, 'story_id', 'aBc123' );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->transition_post_status( 'draft', 'publish', $this->post( 7, 'post' ) );
	}

	public function test_a_story_id_that_is_not_a_string_leaving_publishing_builds_nothing(): void {
		$dependencies = $this->createMock( Dependencies::class );
		$dependencies->expects( $this->never() )->method( 'get_post_api' );

		\tests_wp_set_post_meta( 7, 'story_id', array( 'aBc123' ) );

		( new BundleCleanup( self::POST_TYPE, $dependencies ) )->transition_post_status( 'draft', 'publish', $this->post( 7, self::POST_TYPE ) );
	}

	private function post( int $id, string $post_type ): WP_Post {
		return new WP_Post(
			array(
				'ID'        => $id,
				'post_type' => $post_type,
			)
		);
	}
}
