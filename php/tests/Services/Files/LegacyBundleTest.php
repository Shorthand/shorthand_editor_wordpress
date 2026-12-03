<?php

declare(strict_types=1);

namespace Shorthand\Tests\Services\Files;

use Shorthand\Services\Files\Bundle;
use Shorthand\Tests\Support\FakeUploads;
use Shorthand\Tests\WordPressTestCase;

/**
 * Deleting a story last published by 1.0.7 or earlier, which kept no manifest.
 *
 * These bundles were written to local disk, so each test works in a real
 * temporary uploads directory.
 */
final class LegacyBundleTest extends WordPressTestCase {

	/** @var string */
	private $base;

	/** @var string */
	private $outside;

	protected function setUp(): void {
		parent::setUp();

		$this->base    = sys_get_temp_dir() . '/sh-legacy-' . uniqid();
		$this->outside = sys_get_temp_dir() . '/sh-outside-' . uniqid();

		mkdir( $this->base );
		mkdir( $this->outside );

		tests_wp_set_upload_dir( $this->base, 'https://example.test/uploads' );
	}

	protected function tearDown(): void {
		$this->remove( $this->base );
		$this->remove( $this->outside );

		parent::tearDown();
	}

	public function test_a_story_published_by_1_0_7_is_deleted_with_its_nested_media(): void {
		$files = $this->write_bundle(
			array(
				'article.html',
				'head.html',
				'assets/media/photo.jpg',
				'assets/media/large/photo.jpg',
			)
		);
		update_post_meta( 7, 'story_body', '<article></article>' );

		$this->bundle()->delete();

		$this->assertEqualsCanonicalizing( $files, $this->deleted() );
	}

	/**
	 * The first republish records the files 1.0.7 left as the manifest, and a
	 * failed copy adds to it. The files the copy did not reach must still go
	 * when the post is deleted, after any number of failed attempts.
	 */
	public function test_a_legacy_story_whose_republish_failed_twice_is_deleted_with_its_media(): void {
		$files = $this->write_bundle( array( 'article.html', 'assets/photo.jpg' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$uploads = $this->stored( array( 'article.html', 'assets/photo.jpg' ) );
		$bundle  = new Bundle( $uploads, 7, 'aBc123' );
		$archive = $this->make_archive(
			array(
				'article.html'     => 'article',
				'assets/photo.jpg' => 'photo',
			)
		);

		foreach ( array( '11111', '22222' ) as $nonce ) {
			$uploads->fail_writes( new \WP_Error( 'file', 'Refused.' ), 1 );

			$this->assertInstanceOf( \WP_Error::class, $bundle->publish_archive( $nonce, $archive ) );
		}

		$this->assertEqualsCanonicalizing( array( 'article.html', 'assets/photo.jpg' ), array_keys( get_post_meta( 7, 'story_manifest', true ) ) );

		$later = $this->write_bundle( array( 'assets/later.jpg' ) );

		$bundle->delete();

		$this->assertSame( array(), $uploads->objects(), 'The image 1.0.7 wrote was left in uploads.' );
		$this->assertEqualsCanonicalizing( $files, array_unique( $this->deleted() ), 'The files 1.0.7 wrote were left on local disk.' );
		$this->assertNotContains( $later[0], $this->deleted(), 'A file 1.0.7 did not write was deleted.' );
	}

	/**
	 * When uploads is a bucket, as with WP Stateless `ephemeral`, its deletes
	 * never reach the files 1.0.7 wrote to local disk. A successful republish
	 * removes from disk what the export dropped, and the delete removes the
	 * rest. A file written there after the listing is not 1.0.7's, and stays.
	 */
	public function test_a_legacy_story_republished_to_a_bucket_leaves_nothing_on_local_disk(): void {
		$files = $this->write_bundle( array( 'article.html', 'assets/photo.jpg', 'assets/old.jpg' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$uploads = new FakeUploads();
		$bundle  = new Bundle( $uploads, 7, 'aBc123' );
		$archive = $this->make_archive(
			array(
				'article.html'     => 'article',
				'assets/photo.jpg' => 'photo',
			)
		);

		$this->assertIsArray( $bundle->publish_archive( '11111', $archive ) );

		$this->assertSame( array( $files[2] ), $this->deleted(), 'The republish did not remove the dropped image from local disk, or removed more.' );

		$later = $this->write_bundle( array( 'assets/later.jpg' ) );

		$bundle->delete();

		$this->assertSame( array(), $uploads->objects() );
		$this->assertEqualsCanonicalizing( $files, array_unique( $this->deleted() ), 'The files 1.0.7 wrote were left on local disk.' );
		$this->assertNotContains( $later[0], $this->deleted(), 'A file 1.0.7 did not write was deleted.' );
	}

	/**
	 * Local disk may fold case. A name the export only re-cased is the file
	 * the republish just wrote, so it is not deleted as dropped.
	 */
	public function test_a_legacy_republish_that_only_changes_case_deletes_nothing_from_local_disk(): void {
		$this->write_bundle( array( 'article.html', 'assets/Photo.JPG' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$bundle = new Bundle( new FakeUploads(), 7, 'aBc123' );

		$this->assertIsArray(
			$bundle->publish_archive(
				'11111',
				$this->make_archive(
					array(
						'article.html'     => 'article',
						'assets/photo.jpg' => 'photo',
					)
				)
			)
		);

		$this->assertSame( array(), $this->deleted() );
	}

	/**
	 * A file 1.0.7 wrote that the new export no longer has is pruned by the
	 * first successful republish.
	 */
	public function test_a_legacy_republish_removes_what_the_new_export_dropped(): void {
		$this->write_bundle( array( 'article.html', 'assets/old.jpg' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$uploads = $this->stored( array( 'article.html', 'assets/old.jpg' ) );
		$bundle  = new Bundle( $uploads, 7, 'aBc123' );

		$this->assertIsArray( $bundle->publish_archive( '11111', $this->make_archive( array( 'article.html' => 'new' ) ) ) );

		$this->assertSame( array( $bundle->path() . '/article.html' ), array_keys( $uploads->objects() ) );
	}

	/**
	 * The rebuilt manifest names what 1.0.7 left, but never lets a file be
	 * skipped: a 1.0.7 post has no `story_store`, so every file is written.
	 */
	public function test_a_legacy_republish_writes_every_file(): void {
		$this->write_bundle( array( 'article.html' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$uploads = new FakeUploads();
		$bundle  = new Bundle( $uploads, 7, 'aBc123' );

		$this->assertIsArray( $bundle->publish_archive( '11111', $this->make_archive( array( 'article.html' => 'article' ) ) ) );

		$this->assertSame( 1, $uploads->writes() );
	}

	/**
	 * The rebuilt manifest names no link, so nothing a link points to is
	 * pruned or deleted through it.
	 */
	public function test_a_legacy_republish_does_not_list_links(): void {
		$this->write_bundle( array( 'article.html' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );
		file_put_contents( $this->outside . '/secret.txt', 'secret' );
		symlink( $this->outside . '/secret.txt', $this->bundle()->path() . '/linked.txt' );

		$uploads = new FakeUploads();
		$uploads->fail_writes( new \WP_Error( 'file', 'Refused.' ), 1 );

		$bundle = new Bundle( $uploads, 7, 'aBc123' );
		$archive = $this->make_archive(
			array(
				'article.html' => 'article',
				'b.css'        => 'b',
			)
		);

		$bundle->publish_archive( '11111', $archive );

		$this->assertSame( array( 'article.html' ), array_keys( get_post_meta( 7, 'story_manifest', true ) ) );
		$this->assertFileExists( $this->outside . '/secret.txt' );
	}

	/**
	 * A link inside the bundle may point anywhere, so neither it nor what it
	 * points to is deleted.
	 */
	public function test_links_in_a_legacy_bundle_are_left_alone(): void {
		$files = $this->write_bundle( array( 'article.html' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );

		file_put_contents( $this->outside . '/secret.txt', 'secret' );
		mkdir( $this->outside . '/dir' );
		file_put_contents( $this->outside . '/dir/inner.txt', 'inner' );
		symlink( $this->outside . '/secret.txt', $this->bundle()->path() . '/linked.txt' );
		symlink( $this->outside . '/dir', $this->bundle()->path() . '/linked-dir' );

		$this->bundle()->delete();

		$this->assertSame( $files, $this->deleted() );
	}

	/**
	 * A bundle reached through a link is not this site's own folder.
	 */
	public function test_a_legacy_bundle_reached_through_a_link_is_left_alone(): void {
		mkdir( $this->outside . '/7/aBc123', 0777, true );
		file_put_contents( $this->outside . '/7/aBc123/article.html', 'article' );
		mkdir( $this->base . '/shorthand' );
		symlink( $this->outside . '/7', $this->base . '/shorthand/7' );
		update_post_meta( 7, 'story_body', '<article></article>' );

		$this->bundle()->delete();

		$this->assertSame( array(), $this->deleted() );
	}

	/**
	 * A manifest is the record whenever there is one, so nothing is listed.
	 */
	public function test_a_story_with_a_manifest_is_not_listed(): void {
		$this->write_bundle( array( 'article.html', 'unlisted.css' ) );
		update_post_meta( 7, 'story_body', '<article></article>' );
		update_post_meta(
			7,
			'story_manifest',
			array(
				'article.html' => array(
					'size' => 7,
					'crc'  => crc32( 'article' ),
				),
			)
		);

		$this->bundle()->delete();

		$this->assertSame( array(), $this->deleted() );
	}

	/**
	 * A post that was never published has no files to find.
	 */
	public function test_a_story_never_published_is_not_listed(): void {
		$this->write_bundle( array( 'article.html' ) );

		$this->bundle()->delete();

		$this->assertSame( array(), $this->deleted() );
	}

	/**
	 * A store that already holds the files 1.0.7 wrote, at their bundle paths.
	 *
	 * @param string[] $names Paths within the bundle.
	 */
	private function stored( array $names ): FakeUploads {
		$uploads = new FakeUploads();

		foreach ( $names as $name ) {
			$uploads->put( $this->bundle()->path() . '/' . $name, 'article' );
		}

		return $uploads;
	}

	private function bundle(): Bundle {
		return new Bundle( new FakeUploads(), 7, 'aBc123' );
	}

	/**
	 * Writes files into the bundle directory, as 1.0.7 left them.
	 *
	 * @param string[] $names Paths within the bundle.
	 * @return string[] Real paths of the files written.
	 */
	private function write_bundle( array $names ): array {
		$written = array();

		foreach ( $names as $name ) {
			$path = $this->bundle()->path() . '/' . $name;

			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}

			file_put_contents( $path, 'article' );
			$written[] = realpath( $path );
		}

		return $written;
	}

	/**
	 * Writes a story export to a zip file outside uploads.
	 *
	 * @param array<string, string> $entries Contents by entry name.
	 * @return string Path of the zip file.
	 */
	private function make_archive( array $entries ): string {
		$path = $this->outside . '/story.zip';
		$zip  = new \ZipArchive();

		$zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );

		foreach ( $entries as $name => $contents ) {
			$zip->addFromString( $name, $contents );
		}

		$zip->close();

		return $path;
	}

	/**
	 * Real paths of the files deleted.
	 *
	 * @return string[]
	 */
	private function deleted(): array {
		return array_map( 'realpath', tests_wp_deleted_files() );
	}

	private function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );

			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
			$this->remove( $path . '/' . $name );
		}

		rmdir( $path );
	}
}
