<?php

declare(strict_types=1);

namespace Shorthand\Tests\Services\Files;

use Shorthand\Services\Files\LazyUploads;
use Shorthand\Services\Files\Uploads;
use Shorthand\Tests\WordPressTestCase;

/**
 * An uploads directory chosen on its first file operation, then kept.
 */
final class LazyUploadsTest extends WordPressTestCase {

	/**
	 * Services are built at `plugins_loaded`, before a sidecar may have added
	 * its filter, so building one must not choose the store.
	 */
	public function test_the_constructor_does_not_resolve_the_store(): void {
		$calls = 0;

		new LazyUploads(
			static function () use ( &$calls ): Uploads {
				++$calls;
				return new RecordingUploads();
			}
		);

		$this->assertSame( 0, $calls );
	}

	/**
	 * One request uses one store, so a decorator is built once.
	 */
	public function test_the_store_is_resolved_once_across_every_operation(): void {
		$calls   = 0;
		$uploads = new LazyUploads(
			static function () use ( &$calls ): Uploads {
				++$calls;
				return new RecordingUploads();
			}
		);

		$uploads->make_dir( '/up/a' );
		$uploads->write( '/tmp/a', '/up/a/b' );
		$uploads->read_into( '/up/a/b', '/tmp/c' );
		$uploads->delete( '/up/a/b' );
		$uploads->key( '/up/a/b' );

		$this->assertSame( 1, $calls );
	}

	public function test_every_operation_forwards_its_arguments_and_answer(): void {
		$inner   = new RecordingUploads();
		$uploads = new LazyUploads(
			static function () use ( $inner ): Uploads {
				return $inner;
			}
		);

		$this->assertSame( $inner->write_answer, $uploads->write( '/tmp/a', '/up/b' ) );
		$this->assertTrue( $uploads->read_into( '/up/b', '/tmp/c' ) );
		$this->assertFalse( $uploads->delete( '/up/d' ) );
		$this->assertTrue( $uploads->make_dir( '/up/e' ) );
		$this->assertSame( 'key:/up/F', $uploads->key( '/up/F' ) );

		$this->assertSame(
			array(
				array( 'write', '/tmp/a', '/up/b' ),
				array( 'read_into', '/up/b', '/tmp/c' ),
				array( 'delete', '/up/d' ),
				array( 'make_dir', '/up/e' ),
				array( 'key', '/up/F' ),
			),
			$inner->calls
		);
	}
}

/**
 * Records each call, and answers each with a value a test can tell apart.
 */
final class RecordingUploads implements Uploads {

	/** @var array<int, array<int, string>> */
	public $calls = array();

	/** @var \WP_Error */
	public $write_answer;

	public function __construct() {
		$this->write_answer = new \WP_Error( 'file', 'Refused.' );
	}

	/**
	 * @return \WP_Error
	 */
	public function write( string $source_path, string $dest_path ) {
		$this->calls[] = array( 'write', $source_path, $dest_path );

		return $this->write_answer;
	}

	public function read_into( string $path, string $local_path ): bool {
		$this->calls[] = array( 'read_into', $path, $local_path );

		return true;
	}

	public function delete( string $path ): bool {
		$this->calls[] = array( 'delete', $path );

		return false;
	}

	public function make_dir( string $path ): bool {
		$this->calls[] = array( 'make_dir', $path );

		return true;
	}

	public function key( string $path ): string {
		$this->calls[] = array( 'key', $path );

		return 'key:' . $path;
	}
}
