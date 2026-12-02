<?php

declare(strict_types=1);

namespace Shorthand\Tests\Services;

use Shorthand\Services\AuthStateManager;
use Shorthand\Services\Files\BundleStore;
use Shorthand\Services\Options;
use Shorthand\Services\Permissions;
use Shorthand\Services\PostAPI;
use Shorthand\Services\Shorthand;
use Shorthand\Services\StoryContentTransformer;
use Shorthand\Services\StoryCover;
use Shorthand\Services\StorySyncProgress;
use Shorthand\Services\StoryTextExtractor;
use Shorthand\Services\StoryUpdateTask;
use Shorthand\Tests\Support\FakeUploads;
use Shorthand\Tests\WordPressTestCase;
use ZipArchive;

/**
 * Publishing a story where the uploads directory is an object store.
 *
 * A publish reads its chunks back out of uploads, assembles and unpacks them
 * locally, and copies the difference in. `ZipArchive::extractTo()` uses native
 * syscalls, so the only way this works is if it never targets uploads.
 */
final class PostAPIUnpackTest extends WordPressTestCase {

	/**
	 * Bundle directory every assertion is written against.
	 */
	const BUNDLE = 'vip://wp-content/uploads/shorthand/7/aBc123';

	/** @var string */
	private $temp_root;

	/** @var \Shorthand\Tests\Support\FakeUploads */
	private $uploads;

	protected function setUp(): void {
		parent::setUp();

		tests_wp_set_upload_dir( 'vip://wp-content/uploads', 'https://example.test/wp-content/uploads' );

		$this->temp_root = sys_get_temp_dir() . '/sh_unpack_' . getmypid() . '_' . uniqid();
		mkdir( $this->temp_root, 0777, true );
		tests_wp_set_temp_dir( $this->temp_root );

		$this->uploads = new FakeUploads();
	}

	protected function tearDown(): void {
		$this->remove_tree( $this->temp_root );

		parent::tearDown();
	}

	public function test_the_archive_is_unpacked_locally_and_copied_into_the_bundle(): void {
		$result = $this->publish(
			'pull1',
			array(
				'head.html'              => '<link rel="stylesheet" href="assets/theme.css">',
				'article.html'           => '<h1>Story</h1>',
				'assets/theme.css'       => 'body{}',
				'assets/media/photo.jpg' => 'binary',
			)
		);

		$this->assertNull( $result );

		$this->assertSame(
			array(
				self::BUNDLE . '/article.html'           => '<h1>Story</h1>',
				self::BUNDLE . '/assets/media/photo.jpg' => 'binary',
				self::BUNDLE . '/assets/theme.css'       => 'body{}',
				self::BUNDLE . '/head.html'              => '<link rel="stylesheet" href="assets/theme.css">',
			),
			$this->bundle_objects()
		);
		$this->assertSame( 4, $this->uploads->writes() );
	}

	/**
	 * The chunks are the one thing read back out of uploads, and a publish
	 * cannot start until they are one archive again.
	 */
	public function test_the_chunks_of_a_download_are_assembled_in_order(): void {
		$archive = $this->make_archive( array( 'article.html' => 'article' ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$bytes = file_get_contents( $archive );
		$half  = (int) ( strlen( $bytes ) / 2 );

		$this->uploads->put( self::BUNDLE . '_pull1_0.part', substr( $bytes, 0, $half ) );
		$this->uploads->put( self::BUNDLE . '_pull1_1.part', substr( $bytes, $half ) );

		$this->assertNull( $this->make_post_api()->publish_story_bundle( 7, 'aBc123', 'pull1', 2 ) );

		$this->assertSame(
			array( self::BUNDLE . '/article.html' ),
			array_keys( $this->bundle_objects() )
		);
	}

	public function test_a_missing_chunk_fails_the_publish(): void {
		$result = $this->make_post_api()->publish_story_bundle( 7, 'aBc123', 'pull1', 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertContains( 'file', $result->get_error_codes() );
		$this->assertSame( array(), $this->bundle_objects() );
	}

	public function test_the_two_documents_are_stored_as_post_meta(): void {
		$this->publish(
			'pull1',
			array(
				'head.html'    => 'head markup',
				'article.html' => 'article markup',
			)
		);

		$this->assertSame( 'head markup', get_post_meta( 7, 'story_head', true ) );
		$this->assertSame( 'article markup', get_post_meta( 7, 'story_body', true ) );
	}

	/**
	 * A document is read from the entry that lands at its path, as it is copied.
	 */
	public function test_a_document_named_by_an_alias_is_stored_as_post_meta(): void {
		$this->publish(
			'pull1',
			array(
				'./head.html'     => 'head markup',
				'.//article.html' => 'article markup',
			)
		);

		$this->assertSame( 'head markup', get_post_meta( 7, 'story_head', true ) );
		$this->assertSame( 'article markup', get_post_meta( 7, 'story_body', true ) );
	}

	/**
	 * The later entry is the file `ZipArchive::extractTo()` leaves.
	 */
	public function test_the_later_of_two_entries_for_a_document_is_stored(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'   => 'first',
				'./article.html' => 'second',
			)
		);

		$this->assertSame( 'second', get_post_meta( 7, 'story_body', true ) );
		$this->assertSame( array( self::BUNDLE . '/article.html' => 'second' ), $this->bundle_objects() );
	}

	/**
	 * The whole point of the manifest: a republish costs the size of the edit.
	 */
	public function test_a_republish_with_no_change_writes_nothing(): void {
		$entries = array(
			'head.html'              => 'head',
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		$this->uploads->reset_counts();

		$this->publish( 'pull2', $entries );

		$this->assertSame( 0, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->deletes() );
	}

	/**
	 * The stamp records where the manifest's files went, and the base URL the
	 * documents were written with.
	 */
	public function test_a_publish_records_the_store_it_wrote_to(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$this->assertSame(
			array(
				'path' => self::BUNDLE,
				'url'  => 'https://example.test/wp-content/uploads/shorthand/7/aBc123',
			),
			get_post_meta( 7, 'story_store', true )
		);
	}

	/**
	 * A new store does not hold the unchanged files the old one does, so a
	 * skip there would leave the story pointing at files that are not served.
	 */
	public function test_a_republish_to_a_new_url_writes_every_file(): void {
		$entries = array(
			'head.html'              => 'head',
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		$this->uploads->reset_counts();

		add_filter(
			'theshed_get_story_url',
			static function (): string {
				return 'https://cdn.example.test/shorthand/7/aBc123';
			}
		);

		$this->publish( 'pull2', $entries );

		$this->assertSame( 3, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->deletes() );
		$this->assertSame( 'https://cdn.example.test/shorthand/7/aBc123', get_post_meta( 7, 'story_store', true )['url'] );
	}

	public function test_a_republish_to_a_new_path_writes_every_file(): void {
		$entries = array(
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		$this->uploads->reset_counts();

		tests_wp_set_upload_dir( 'gs://bucket/uploads', 'https://example.test/wp-content/uploads' );

		$this->publish( 'pull2', $entries );

		$this->assertSame( 2, $this->uploads->writes() );
		$this->assertArrayHasKey( 'gs://bucket/uploads/shorthand/7/aBc123/assets/media/photo.jpg', $this->uploads->objects() );
		$this->assertSame( 'gs://bucket/uploads/shorthand/7/aBc123', get_post_meta( 7, 'story_store', true )['path'] );
	}

	/**
	 * WP Stateless backup mode adds a bucket and keeps the local path and the
	 * public URL. The sidecar names its destinations, so the first republish
	 * fills the bucket and the next one writes nothing.
	 */
	public function test_a_republish_to_new_destinations_writes_every_file(): void {
		$entries = array(
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		$this->uploads->reset_counts();

		add_filter(
			'theshed_uploads_destination_id',
			static function (): string {
				return 'local+gs://bucket';
			}
		);

		$this->publish( 'pull2', $entries );
		$this->assertSame( 2, $this->uploads->writes() );
		$this->assertSame( 'local+gs://bucket', get_post_meta( 7, 'story_store', true )['destination_id'] );

		$this->uploads->reset_counts();
		$this->publish( 'pull3', $entries );
		$this->assertSame( 0, $this->uploads->writes() );
	}

	/**
	 * A manifest from before the stamp existed may have been written to any
	 * store, so it is trusted for nothing but the prune.
	 */
	public function test_a_manifest_with_no_stamp_writes_every_file(): void {
		$entries = array(
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		delete_post_meta( 7, 'story_store' );
		$this->uploads->reset_counts();

		$this->publish( 'pull2', $entries );

		$this->assertSame( 2, $this->uploads->writes() );
		$this->assertNotSame( '', get_post_meta( 7, 'story_store', true ) );
	}

	/**
	 * Returning a post to draft and publishing it again is how an editor
	 * forces every file to be written, without deleting any.
	 */
	public function test_a_republish_after_the_post_left_publishing_writes_every_file(): void {
		$entries = array(
			'head.html'              => 'head',
			'article.html'           => 'article',
			'assets/media/photo.jpg' => 'binary',
		);

		$this->publish( 'pull1', $entries );
		$this->make_post_api()->unpublish_story( 7, 'aBc123' );
		$this->uploads->reset_counts();

		$this->publish( 'pull2', $entries );

		$this->assertSame( 3, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->deletes() );
		$this->assertArrayNotHasKey( 'stale', get_post_meta( 7, 'story_store', true ) );
	}

	/**
	 * Only the first publish after leaving publishing writes everything.
	 */
	public function test_the_publish_after_a_full_republish_skips_again(): void {
		$entries = array(
			'head.html'    => 'head',
			'article.html' => 'article',
		);

		$this->publish( 'pull1', $entries );
		$this->make_post_api()->unpublish_story( 7, 'aBc123' );
		$this->publish( 'pull2', $entries );
		$this->uploads->reset_counts();

		$this->publish( 'pull3', $entries );

		$this->assertSame( 0, $this->uploads->writes() );
	}

	public function test_a_file_that_left_the_story_is_deleted_after_the_post_left_publishing(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			)
		);
		$this->make_post_api()->unpublish_story( 7, 'aBc123' );

		$this->publish( 'pull2', array( 'article.html' => 'article' ) );

		$this->assertSame( array( self::BUNDLE . '/article.html' ), array_keys( $this->bundle_objects() ) );
	}

	/**
	 * The files stay, so the stamp keeps the path `delete()` reads.
	 */
	public function test_leaving_publishing_keeps_the_files_and_the_recorded_store(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );
		$this->uploads->reset_counts();

		$this->make_post_api()->unpublish_story( 7, 'aBc123' );

		$this->assertSame( 0, $this->uploads->deletes() );
		$this->assertSame( array( self::BUNDLE . '/article.html' ), array_keys( $this->bundle_objects() ) );
		$this->assertSame(
			array(
				'path'  => self::BUNDLE,
				'url'   => 'https://example.test/wp-content/uploads/shorthand/7/aBc123',
				'stale' => true,
			),
			get_post_meta( 7, 'story_store', true )
		);
	}

	public function test_leaving_publishing_without_a_stamp_makes_none(): void {
		$this->make_post_api()->unpublish_story( 7, 'aBc123' );

		$this->assertFalse( metadata_exists( 'post', 7, 'story_store' ) );
	}

	/**
	 * A pull in flight stops at its next step. A failed first publish sets its
	 * error before it returns the post to draft, so the error stays.
	 */
	public function test_leaving_publishing_stops_a_pull_and_keeps_its_error(): void {
		$post_api = $this->make_post_api();

		update_post_meta( 7, 'story_update_nonce', '11111' );
		update_post_meta( 7, 'story_version', 12 );
		$post_api->set_story_update_progress( 7, new StorySyncProgress( 50, 'Downloading story' ) );
		$post_api->set_story_update_error( 7, new \WP_Error( 'pretty', 'The download failed.' ) );

		$post_api->unpublish_story( 7, 'aBc123' );

		$this->assertNotSame( '11111', get_post_meta( 7, 'story_update_nonce', true ) );
		$this->assertNull( $post_api->get_post_story_version( 7 ) );
		$this->assertNull( $post_api->get_story_update_progress( 7 ) );
		$this->assertNotNull( $post_api->get_story_update_error( 7 ) );
	}

	public function test_leaving_publishing_with_an_unusable_story_id_reaches_no_uploads_call(): void {
		$this->make_post_api()->unpublish_story( 7, '../escape' );

		$this->assertSame( 0, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->deletes() );
	}

	/**
	 * The prune works from the real manifest, so a file that left the story is
	 * still removed when the files are written again.
	 */
	public function test_a_file_that_left_the_story_is_deleted_after_a_store_change(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'         => 'article',
				'assets/media/old.jpg' => 'binary',
			)
		);
		delete_post_meta( 7, 'story_store' );
		$this->uploads->reset_counts();

		$this->publish( 'pull2', array( 'article.html' => 'article' ) );

		$this->assertSame( 1, $this->uploads->writes() );
		$this->assertSame( 1, $this->uploads->deletes() );
		$this->assertSame( array( self::BUNDLE . '/article.html' ), array_keys( $this->bundle_objects() ) );
	}

	/**
	 * A copy that stops part way has not filled the new store, so the next
	 * publish must not trust the manifest there either. The old path is kept
	 * for cleanup.
	 */
	public function test_a_failed_copy_to_a_new_path_marks_the_old_stamp_incomplete(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$stamp = get_post_meta( 7, 'story_store', true );

		tests_wp_set_upload_dir( 'gs://bucket/uploads', 'https://example.test/wp-content/uploads' );
		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ), 1 );

		$result = $this->publish(
			'pull2',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $stamp + array( 'incomplete' => true ), get_post_meta( 7, 'story_store', true ) );

		/* The written entry is merged into the manifest, so a prune still finds it. */
		$names = array_keys( get_post_meta( 7, 'story_manifest', true ) );
		$this->assertContains( 'article.html', $names );
		foreach ( array_keys( $this->uploads->objects() ) as $path ) {
			if ( 0 === strpos( $path, 'gs://bucket/uploads/shorthand/7/aBc123/' ) ) {
				$this->assertContains( substr( $path, strlen( 'gs://bucket/uploads/shorthand/7/aBc123/' ) ), $names );
			}
		}
	}

	/**
	 * The manifest merged after a failed copy holds checksums of files
	 * written to the new path. Back at the old path those bytes were never
	 * written, so the retry must write every file.
	 */
	public function test_a_retry_after_a_failed_move_and_a_rollback_writes_the_new_bytes(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'           => 'old article',
				'assets/media/photo.jpg' => 'old photo',
			)
		);

		$export = array(
			'article.html'           => 'new article',
			'assets/media/photo.jpg' => 'new photo',
		);

		tests_wp_set_upload_dir( 'gs://bucket/uploads', 'https://example.test/wp-content/uploads' );
		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ), 1 );
		$this->publish( 'pull2', $export );

		tests_wp_set_upload_dir( 'vip://wp-content/uploads', 'https://example.test/wp-content/uploads' );
		$this->uploads->allow_writes();
		$result = $this->publish( 'pull3', $export );

		$this->assertNull( $result );
		$this->assertSame(
			array(
				self::BUNDLE . '/article.html'           => 'new article',
				self::BUNDLE . '/assets/media/photo.jpg' => 'new photo',
			),
			$this->bundle_objects()
		);
	}

	/**
	 * The documents sit at the bundle root, at the paths the archive names.
	 */
	public function test_the_post_processing_filters_receive_the_document_paths(): void {
		$this->publish(
			'pull1',
			array(
				'head.html'    => 'head',
				'article.html' => 'article',
			)
		);

		$this->assertSame(
			array( array( self::BUNDLE, self::BUNDLE . '/article.html' ) ),
			tests_wp_get_filter_args( 'theshed_post_process_body' )
		);
		$this->assertSame(
			array( array( self::BUNDLE, self::BUNDLE . '/head.html' ) ),
			tests_wp_get_filter_args( 'theshed_post_process_head' )
		);
	}

	/**
	 * Releases 1.0.8 to 1.0.11 moved the documents to `docs/{nonce}/`. The
	 * stored manifest names that pair, so the next publish removes it.
	 */
	public function test_documents_moved_by_an_earlier_release_return_to_the_bundle_root(): void {
		$this->uploads->put( self::BUNDLE . '/docs/12345/article.html', 'article' );
		$this->uploads->put( self::BUNDLE . '/docs/12345/head.html', 'head' );

		tests_wp_set_post_meta(
			7,
			'story_manifest',
			array(
				'docs/12345/article.html' => array(
					'size' => 7,
					'crc'  => crc32( 'article' ),
				),
				'docs/12345/head.html'    => array(
					'size' => 4,
					'crc'  => crc32( 'head' ),
				),
			)
		);

		$this->publish(
			'pull1',
			array(
				'head.html'    => 'head',
				'article.html' => 'article',
			)
		);

		$this->assertSame(
			array(
				self::BUNDLE . '/article.html' => 'article',
				self::BUNDLE . '/head.html'    => 'head',
			),
			$this->bundle_objects()
		);
		$this->assertSame( array( 'article.html', 'head.html' ), array_keys( get_post_meta( 7, 'story_manifest', true ) ) );
	}

	public function test_a_republish_writes_only_the_files_that_changed(): void {
		$this->publish(
			'pull1',
			array(
				'head.html'              => 'head',
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			)
		);
		$this->uploads->reset_counts();

		$this->publish(
			'pull2',
			array(
				'head.html'              => 'head',
				'article.html'           => 'article, edited',
				'assets/media/photo.jpg' => 'binary, edited',
			)
		);

		$objects = $this->bundle_objects();

		$this->assertSame( 2, $this->uploads->writes() );
		$this->assertSame( 'article, edited', $objects[ self::BUNDLE . '/article.html' ] );
		$this->assertSame( 'binary, edited', $objects[ self::BUNDLE . '/assets/media/photo.jpg' ] );
	}

	public function test_a_file_that_left_the_story_is_deleted_from_the_bundle(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'         => 'article',
				'assets/media/old.jpg' => 'binary',
			)
		);
		$this->uploads->reset_counts();

		$this->publish( 'pull2', array( 'article.html' => 'article' ) );

		$this->assertSame( 1, $this->uploads->deletes() );
		$this->assertSame(
			array( self::BUNDLE . '/article.html' ),
			array_keys( $this->bundle_objects() )
		);
		$this->assertSame( array( 'article.html' ), array_keys( get_post_meta( 7, 'story_manifest', true ) ) );
	}

	/**
	 * The store folds case, so the old name and the new one are one file there.
	 * Pruning the old name would delete what the copy has just written.
	 */
	public function test_a_file_renamed_only_in_case_is_not_pruned(): void {
		$this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/Photo.JPG' => 'old',
			)
		);
		$this->uploads->reset_counts();

		$this->publish(
			'pull2',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'new',
			)
		);

		$this->assertSame( 0, $this->uploads->deletes() );
		$this->assertSame(
			array(
				self::BUNDLE . '/article.html'           => 'article',
				self::BUNDLE . '/assets/media/Photo.JPG' => 'new',
			),
			$this->bundle_objects()
		);
	}

	/**
	 * A store that keeps case holds the old name as a second file, so the
	 * rename writes the new name and deletes the old one.
	 */
	public function test_a_file_renamed_only_in_case_is_pruned_where_the_store_keeps_case(): void {
		$this->uploads = new FakeUploads( false );

		$this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/Photo.JPG' => 'binary',
			)
		);
		$this->uploads->reset_counts();

		$this->publish(
			'pull2',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			)
		);

		$this->assertSame( 1, $this->uploads->writes() );
		$this->assertSame( 1, $this->uploads->deletes() );
		$this->assertSame(
			array( self::BUNDLE . '/article.html', self::BUNDLE . '/assets/media/photo.jpg' ),
			array_keys( $this->bundle_objects() )
		);
	}

	/**
	 * A bundle directory cannot be listed, so the manifest is the only record
	 * of what to unlink.
	 */
	public function test_deleting_the_bundle_removes_every_file_the_manifest_names(): void {
		$post_api = $this->make_post_api();

		$this->publish(
			'pull1',
			array(
				'head.html'              => 'head',
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			),
			$post_api
		);
		$this->uploads->reset_counts();

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertSame( 3, $this->uploads->deletes() );
		$this->assertSame( '', get_post_meta( 7, 'story_manifest', true ) );
		$this->assertSame( '', get_post_meta( 7, 'story_store', true ) );
	}

	/**
	 * After a move with no publish since, every file is still at the path
	 * `story_store` recorded. The site names its former base, so the delete
	 * goes there too.
	 */
	public function test_deleting_after_a_move_removes_the_files_at_the_recorded_path(): void {
		$post_api = $this->make_post_api();
		$this->name_previous_basedir( 'vip://wp-content/uploads' );

		$this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			),
			$post_api
		);

		tests_wp_set_upload_dir( 'gs://bucket/uploads', 'https://example.test/wp-content/uploads' );

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
	}

	/**
	 * A copy that fails after a move leaves files at both paths, and the
	 * merged manifest names them all.
	 */
	public function test_deleting_after_a_failed_copy_to_a_new_path_removes_both_copies(): void {
		$this->name_previous_basedir( 'vip://wp-content/uploads' );
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		tests_wp_set_upload_dir( 'gs://bucket/uploads', 'https://example.test/wp-content/uploads' );
		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ), 1 );

		$this->publish(
			'pull2',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			)
		);
		$this->assertArrayHasKey( 'gs://bucket/uploads/shorthand/7/aBc123/article.html', $this->uploads->objects() );

		$this->make_post_api()->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertArrayNotHasKey( 'gs://bucket/uploads/shorthand/7/aBc123/article.html', $this->uploads->objects() );
	}

	/**
	 * Meta can be written by any code, so a recorded path outside this
	 * bundle's own folder is never a place to delete from.
	 */
	public function test_deleting_ignores_a_recorded_path_outside_the_bundle(): void {
		$post_api = $this->make_post_api();
		$this->name_previous_basedir( 'vip://wp-content/uploads' );

		$this->publish( 'pull1', array( 'article.html' => 'article' ), $post_api );
		$this->uploads->put( 'vip://wp-content/uploads/other/article.html', 'other' );
		update_post_meta(
			7,
			'story_store',
			array(
				'path' => 'vip://wp-content/uploads/other',
				'url'  => 'https://example.test/wp-content/uploads/other',
			)
		);

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertSame( 'other', $this->uploads->objects()['vip://wp-content/uploads/other/article.html'] );
	}

	/**
	 * A database clone keeps `story_store`, the post ID and the story ID. A
	 * staging site that can write to production's uploads must not delete
	 * production's files, so with no former base named, the recorded path is
	 * left alone.
	 */
	public function test_deleting_on_a_cloned_site_leaves_the_files_at_the_recorded_path(): void {
		$post_api = $this->make_post_api();

		$this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			),
			$post_api
		);

		tests_wp_set_upload_dir( 'gs://staging/uploads', 'https://staging.example.test/wp-content/uploads' );

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame(
			array(
				self::BUNDLE . '/article.html'           => 'article',
				self::BUNDLE . '/assets/media/photo.jpg' => 'binary',
			),
			$this->bundle_objects()
		);
	}

	/**
	 * Any code can write `story_store`, and an object there must not stop the
	 * delete before the bundle is pruned.
	 */
	public function test_deleting_goes_on_past_an_object_in_story_store(): void {
		$post_api = $this->make_post_api();

		$this->publish( 'pull1', array( 'article.html' => 'article' ), $post_api );
		update_post_meta( 7, 'story_store', new \stdClass() );

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertSame( '', get_post_meta( 7, 'story_store', true ) );
	}

	/**
	 * A delete cannot tell a file already gone from one the host refused, so
	 * no false answer stops an unpublish.
	 */
	public function test_deleting_the_bundle_goes_on_past_a_file_already_gone(): void {
		$post_api = $this->make_post_api();

		$this->publish(
			'pull1',
			array(
				'head.html'              => 'head',
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
			),
			$post_api
		);

		/* The first name the delete reaches, so a stop would leave the rest. */
		$names = array_keys( get_post_meta( 7, 'story_manifest', true ) );
		$this->uploads->delete( self::BUNDLE . '/' . $names[0] );
		$this->uploads->reset_counts();

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertSame( 3, $this->uploads->deletes() );
		$this->assertSame( '', get_post_meta( 7, 'story_manifest', true ) );
	}

	/**
	 * The manifest comes back out of post meta, so a name in it is not trusted
	 * to stay inside the bundle.
	 */
	public function test_deleting_the_bundle_leaves_a_stored_name_that_escapes_it(): void {
		tests_wp_set_post_meta(
			7,
			'story_manifest',
			array(
				'../../8/xYz789/article.html' => array(
					'size' => 7,
					'crc'  => 1,
				),
			)
		);

		$this->make_post_api()->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( 0, $this->uploads->deletes() );
		$this->assertCount( 1, tests_wp_doing_it_wrong() );
	}

	/**
	 * An interrupted publish must not leave a manifest claiming files were copied.
	 */
	public function test_a_failed_copy_leaves_the_previous_manifest_in_place(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$stored = get_post_meta( 7, 'story_manifest', true );

		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ) );

		$result = $this->publish(
			'pull2',
			array(
				'article.html'           => 'article, edited',
				'assets/media/photo.jpg' => 'binary',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $stored, get_post_meta( 7, 'story_manifest', true ) );
	}

	/**
	 * A file written before the failure is an orphan unless the manifest names
	 * it: `prune()` and `delete()` both work from the manifest and never list
	 * the directory.
	 */
	public function test_a_failed_copy_records_the_files_it_wrote(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ), 1 );

		$result = $this->publish(
			'pull2',
			array(
				'article.html'           => 'article',
				'assets/media/photo.jpg' => 'binary',
				'assets/theme.css'       => 'body{}',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );

		$names = array_keys( get_post_meta( 7, 'story_manifest', true ) );
		sort( $names );

		$this->assertSame( array( 'article.html', 'assets/media/photo.jpg' ), $names );

		$written = array_keys( $this->bundle_objects() );
		sort( $written );

		$this->assertSame(
			array(
				self::BUNDLE . '/article.html',
				self::BUNDLE . '/assets/media/photo.jpg',
			),
			$written
		);
	}

	/**
	 * PHP stores a digits-only name as an integer key, and a merge that
	 * renumbers keys would record the file under a name it does not have.
	 */
	public function test_a_failed_copy_records_a_digits_only_name_as_written(): void {
		$this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$this->uploads->fail_writes( new \WP_Error( 'file', 'Could not write the story file.' ), 1 );

		$result = $this->publish(
			'pull2',
			array(
				'123'          => 'binary',
				'article.html' => 'article, edited',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );

		$names = array_map( 'strval', array_keys( get_post_meta( 7, 'story_manifest', true ) ) );
		sort( $names );

		$this->assertSame( array( '123', 'article.html' ), $names );
		$this->assertArrayHasKey( self::BUNDLE . '/123', $this->bundle_objects() );
	}

	/**
	 * The manifest is the record of what the bundle holds, so it is stored
	 * once the documents are, not before.
	 */
	public function test_the_manifest_is_stored_after_the_documents(): void {
		$this->publish(
			'pull1',
			array(
				'article.html' => 'article',
				'head.html'    => 'head',
			)
		);

		$order = array();

		foreach ( tests_wp_updated_post_meta() as $call ) {
			if ( in_array( $call['meta_key'], array( 'story_head', 'story_body', 'story_manifest' ), true ) ) {
				$order[] = $call['meta_key'];
			}
		}

		$this->assertSame( array( 'story_head', 'story_body', 'story_manifest' ), $order );
	}

	/**
	 * Without `WP_Filesystem` the chunks cannot be read into staging, and
	 * staging cannot be removed after, so the publish stops before making it.
	 */
	public function test_a_publish_without_a_file_system_leaves_no_staging_directory(): void {
		$this->forgetFileSystemBoot();
		\tests_wp_set_filesystem_available( false );

		$result = $this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), glob( $this->temp_root . '/sh_pull_*' ) );
	}

	/**
	 * The story is already in uploads, so a staging directory the host will
	 * not remove fails nothing. Its name is random and recorded nowhere, so
	 * this is the one chance to say it was left.
	 */
	public function test_a_staging_directory_that_cannot_be_removed_is_reported(): void {
		\tests_wp_set_delete_failure();

		$result = $this->publish( 'pull1', array( 'article.html' => 'article' ) );

		$this->assertNull( $result );

		$left    = glob( $this->temp_root . '/sh_pull_*' );
		$reports = tests_wp_doing_it_wrong();

		$this->assertCount( 1, $left );
		$this->assertCount( 1, $reports );
		$this->assertStringContainsString( $left[0], $reports[0]['message'] );
	}

	public function test_an_unusable_story_id_reaches_no_uploads_call(): void {
		$result = $this->make_post_api()->publish_story_bundle( 7, '../../etc', 'pull1', 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertContains( 'story_id', $result->get_error_codes() );
		$this->assertSame( 0, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->make_dir_calls() );
	}

	/**
	 * PLA-2720. An entry name is a path segment of the bundle, and the archive
	 * comes from outside, so a name that escapes ends the publish before a
	 * directory is created for it.
	 */
	public function test_an_archive_entry_that_escapes_the_bundle_publishes_nothing(): void {
		$result = $this->publish( 'pull1', array( 'x/../../escaped.txt' => 'payload' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->bundle_objects() );
		$this->assertSame( 0, $this->uploads->writes() );
		$this->assertSame( 0, $this->uploads->make_dir_calls() );
	}

	/**
	 * Two names that differ only in case are a fault in the export. The story
	 * still publishes, and the author is told which files may be one.
	 */
	public function test_an_archive_with_two_names_that_fold_to_one_publishes_and_warns(): void {
		$result = $this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/Photo.JPG' => 'first',
				'assets/media/photo.jpg' => 'second',
			)
		);

		$this->assertNull( $result );
		$this->assertSame( 3, $this->uploads->writes() );

		$warning = $this->make_post_api()->get_story_update_warning( 7 );

		$this->assertSame( 'collision', $warning[0]['code'] );
		$this->assertSame( 'assets/media/Photo.JPG and assets/media/photo.jpg', $warning[0]['message'] );
	}

	/**
	 * On a store that keeps case, two names that differ only in case are two
	 * files, so the author is not warned.
	 */
	public function test_names_that_differ_only_in_case_are_no_collision_where_the_store_keeps_case(): void {
		$this->uploads = new FakeUploads( false );

		$result = $this->publish(
			'pull1',
			array(
				'article.html'           => 'article',
				'assets/media/Photo.JPG' => 'first',
				'assets/media/photo.jpg' => 'second',
			)
		);

		$this->assertNull( $result );
		$this->assertSame( 3, $this->uploads->writes() );
		$this->assertNull( $this->make_post_api()->get_story_update_warning( 7 ) );
	}

	/**
	 * On a store that folds case, two names that collide are one file, holding
	 * whichever was written last. Once the export drops one of them, the
	 * other is written again rather than trusted to be unchanged.
	 */
	public function test_a_name_left_alone_by_a_fixed_collision_is_written_again(): void {
		$this->publish(
			'pull1',
			array(
				'article.html' => 'article',
				'A.css'        => 'upper',
				'a.css'        => 'lower',
			)
		);
		$this->uploads->reset_counts();

		$this->publish(
			'pull2',
			array(
				'article.html' => 'article',
				'A.css'        => 'upper',
			)
		);

		$this->assertSame( 1, $this->uploads->writes() );
		$this->assertSame(
			array(
				self::BUNDLE . '/A.css'        => 'upper',
				self::BUNDLE . '/article.html' => 'article',
			),
			$this->bundle_objects()
		);
	}

	/**
	 * The later entry is the file `ZipArchive::extractTo()` leaves, so it is
	 * the one copied, and the one the manifest describes.
	 */
	public function test_an_archive_with_two_names_for_one_path_publishes_the_later_one(): void {
		$result = $this->publish(
			'pull1',
			array(
				'assets/theme.css'   => 'first',
				'assets/./theme.css' => 'second',
			)
		);

		$this->assertNull( $result );
		$this->assertSame( array( self::BUNDLE . '/assets/theme.css' => 'second' ), $this->bundle_objects() );
		$this->assertSame(
			array(
				'assets/theme.css' => array(
					'size' => 6,
					'crc'  => crc32( 'second' ),
				),
			),
			\get_post_meta( 7, 'story_manifest', true )
		);

		$warning = $this->make_post_api()->get_story_update_warning( 7 );

		$this->assertSame( 'assets/theme.css and assets/./theme.css', $warning[0]['message'] );
	}

	/**
	 * Groups of names are told apart in the one message.
	 */
	public function test_each_collision_is_named_in_the_warning(): void {
		$this->publish(
			'pull1',
			array(
				'assets/a.css'   => 'a',
				'assets/./a.css' => 'a',
				'assets/B.css'   => 'b',
				'assets/b.css'   => 'b',
			)
		);

		$warning = $this->make_post_api()->get_story_update_warning( 7 );

		$this->assertSame( 'assets/a.css and assets/./a.css; assets/B.css and assets/b.css', $warning[0]['message'] );
		$this->assertSame(
			array(
				array( 'assets/a.css', 'assets/./a.css' ),
				array( 'assets/B.css', 'assets/b.css' ),
			),
			$warning[0]['data']
		);
	}

	/**
	 * The warning describes the bundle as it stands, so the next clean publish
	 * clears it.
	 */
	public function test_a_publish_without_a_collision_clears_the_warning(): void {
		$this->publish(
			'pull1',
			array(
				'assets/media/Photo.JPG' => 'first',
				'assets/media/photo.jpg' => 'second',
			)
		);

		$this->publish( 'pull2', array( 'assets/media/photo.jpg' => 'second' ) );

		$this->assertNull( $this->make_post_api()->get_story_update_warning( 7 ) );
	}

	/**
	 * Names the uploads base this site used before a move, as a deployment does.
	 *
	 * @param string $basedir Former uploads base.
	 */
	private function name_previous_basedir( string $basedir ): void {
		add_filter(
			'theshed_previous_uploads_basedir',
			static function () use ( $basedir ): string {
				return $basedir;
			}
		);
	}

	/**
	 * The bundle's files, without the chunks the download left in uploads.
	 *
	 * Chunks are removed by `pull_story_cleanup()`, one step further out than
	 * these tests reach.
	 *
	 * @return array<string, string>
	 */
	private function bundle_objects(): array {
		$objects = array();

		foreach ( $this->uploads->objects() as $path => $contents ) {
			if ( 0 === strpos( $path, self::BUNDLE . '/' ) ) {
				$objects[ $path ] = $contents;
			}
		}

		return $objects;
	}

	/**
	 * Publishes an archive as the single chunk of one download.
	 *
	 * @param string                $nonce    Request nonce of the pull.
	 * @param array<string, string> $entries  Archive contents.
	 * @param \Shorthand\Services\PostAPI|null $post_api Instance to publish through.
	 */
	private function publish( string $nonce, array $entries, ?PostAPI $post_api = null ): ?\WP_Error {
		$archive = $this->make_archive( $entries );

		$bundle = ( new BundleStore( $this->uploads ) )->open( 7, 'aBc123' );

		$this->assertNotNull( $bundle );

		/* The chunk is seeded where the download would have written it. */
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		$this->uploads->put( $bundle->download( $nonce )->chunk_path( 0 ), file_get_contents( $archive ) );

		$post_api = $post_api ?? $this->make_post_api();

		return $post_api->publish_story_bundle( 7, 'aBc123', $nonce, 1 );
	}

	/**
	 * The featured image follows the content. A cover that cannot be imported
	 * must not fail the publish, so `sync()` returns a state, never an error.
	 */
	public function test_the_story_cover_is_synced_after_the_content_is_stored(): void {
		$story_cover = $this->createMock( StoryCover::class );
		$story_cover->expects( $this->once() )
			->method( 'sync' )
			->with( 7, 'aBc123' )
			->willReturnCallback(
				function (): string {
					$this->assertSame( '<h1>Story</h1>', \get_post_meta( 7, 'story_body', true ) );
					return StoryCover::OUTCOME_FAILED;
				}
			);

		$result = $this->publish(
			'pull1',
			array(
				'head.html'    => '',
				'article.html' => '<h1>Story</h1>',
			),
			$this->make_post_api( $story_cover )
		);

		$this->assertNull( $result );
	}

	/**
	 * With the experimental option on, the archive is received in one
	 * request into a local file and unpacked from there. It never goes into
	 * uploads, so only the bundle's own files are written.
	 */
	public function test_a_story_downloaded_in_one_request_is_published_without_chunks(): void {
		$archive = $this->make_archive(
			array(
				'head.html'    => '',
				'article.html' => '<h1>Story</h1>',
			)
		);

		$shorthand = $this->createMock( Shorthand::class );
		$shorthand->expects( $this->once() )
			->method( 'shorthand_api_authed_request' )
			->willReturnCallback(
				static function ( $url, $method, $options ) use ( $archive ): array {
					copy( $archive, $options['filename'] );
					return array( 'response' => array( 'code' => 200 ) );
				}
			);

		tests_wp_set_post_meta( 7, 'story_update_nonce', 'pull1' );

		$task           = new StoryUpdateTask( 7, 'aBc123', 'pull1', 'draft', 'https://api.example.test/download/1' );
		$task->file_url = 'https://api.example.test/file/1';
		$task->size     = (int) filesize( $archive );

		$this->assertNull( $this->make_post_api( null, $shorthand, true )->pull_story_cron( $task ) );

		$this->assertSame(
			array( self::BUNDLE . '/article.html', self::BUNDLE . '/head.html' ),
			array_keys( $this->uploads->objects() )
		);
		$this->assertSame( '<h1>Story</h1>', \get_post_meta( 7, 'story_body', true ) );
	}

	private function make_post_api( ?StoryCover $story_cover = null, ?Shorthand $shorthand = null, bool $single = false ): PostAPI {
		$options = $this->createMock( Options::class );
		$options->method( 'get_post_regex_list' )->willReturn( '' );
		$options->method( 'is_single_download' )->willReturn( $single );

		$transformer = $this->createMock( StoryContentTransformer::class );
		$transformer->method( 'rewrite_story_bundle_paths' )->willReturnCallback(
			static function ( string $bundle_url, string $markup ): string {
				return $markup;
			}
		);
		$transformer->method( 'apply_processing_rule_set' )->willReturnCallback(
			static function ( string $head, string $article ): array {
				return array(
					'head'    => $head,
					'article' => $article,
				);
			}
		);

		return new PostAPI(
			$shorthand ?? $this->createMock( Shorthand::class ),
			$options,
			$this->createMock( Permissions::class ),
			'tse_story',
			$this->createMock( AuthStateManager::class ),
			$transformer,
			new BundleStore( $this->uploads ),
			new StoryTextExtractor(),
			$story_cover ?? $this->createMock( StoryCover::class )
		);
	}

	/**
	 * @param array<string, string> $entries
	 */
	private function make_archive( array $entries ): string {
		$path = $this->temp_root . '/archive.zip';

		$zip = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		foreach ( $entries as $name => $contents ) {
			$zip->addFromString( (string) $name, $contents );
		}

		$zip->close();

		return $path;
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
			$child = $path . '/' . $entry;

			if ( is_dir( $child ) ) {
				$this->remove_tree( $child );
			} else {
				unlink( $child );
			}
		}

		rmdir( $path );
	}
}
