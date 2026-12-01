<?php

declare(strict_types=1);

namespace Shorthand\Tests\Support;

use Shorthand\Services\Files\Uploads;

/**
 * An uploads directory that is an in-memory object store.
 *
 * Reproduces the constraint table in `docs/services/file-system.md`: uploads
 * cannot be enumerated, `make_dir()` reports success without creating
 * anything, and every write and delete is a round trip that is counted here.
 *
 * Keys fold case by default, as `WpUploads` does, and two paths with one key
 * are one object. The object keeps the path it was first written under, as a
 * disk that ignores case but keeps it does. Construct it with `$folds` false
 * to stand in for a store that keeps case.
 *
 * The staging directory is untouched by this class, because it is local on
 * every host.
 */
final class FakeUploads implements Uploads {

	/**
	 * Path each object was first written under, to its contents.
	 *
	 * @var array<string, string>
	 */
	private $objects = array();

	/** @var int */
	private $writes = 0;

	/** @var int */
	private $deletes = 0;

	/** @var int */
	private $make_dir_calls = 0;

	/** @var \WP_Error|null */
	private $write_error = null;

	/** @var int */
	private $writes_before_error = 0;

	/** @var bool */
	private $make_dir_fails = false;

	/** @var bool */
	private $folds;

	/**
	 * @param bool $folds Whether `key()` folds case, as a store that ignores case does.
	 */
	public function __construct( bool $folds = true ) {
		$this->folds = $folds;
	}

	/**
	 * @return bool|\WP_Error
	 */
	public function write( string $source_path, string $dest_path ) {
		++$this->writes;

		if ( null !== $this->write_error && $this->writes > $this->writes_before_error ) {
			return $this->write_error;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the local staging directory, not uploads.
		$contents = file_get_contents( $source_path );

		if ( false === $contents ) {
			return false;
		}

		$this->objects[ $this->name( $dest_path ) ] = $contents;

		return true;
	}

	public function read_into( string $path, string $local_path ): bool {
		$path = $this->name( $path );

		if ( ! isset( $this->objects[ $path ] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes the local staging directory, not uploads.
		return false !== file_put_contents( $local_path, $this->objects[ $path ], FILE_APPEND );
	}

	public function delete( string $path ): bool {
		++$this->deletes;

		$path = $this->name( $path );

		if ( ! isset( $this->objects[ $path ] ) ) {
			return false;
		}

		unset( $this->objects[ $path ] );

		return true;
	}

	/**
	 * An object store has no directories, so this creates nothing.
	 */
	public function make_dir( string $path ): bool {
		++$this->make_dir_calls;

		return ! $this->make_dir_fails;
	}

	public function key( string $path ): string {
		return $this->folds ? strtolower( $path ) : $path;
	}

	/**
	 * Makes later writes fail the way a host that refuses one does.
	 *
	 * @param \WP_Error $error Error to answer with.
	 * @param int       $after Writes to let through first, for a part-written bundle.
	 */
	public function fail_writes( \WP_Error $error, int $after = 0 ): void {
		$this->write_error         = $error;
		$this->writes_before_error = $this->writes + $after;
	}

	/**
	 * Lets writes through again, as a host that recovered does.
	 */
	public function allow_writes(): void {
		$this->write_error = null;
	}

	/**
	 * Makes `make_dir()` answer false, as a host that refuses one does.
	 */
	public function fail_make_dir(): void {
		$this->make_dir_fails = true;
	}

	/**
	 * Seeds the store, standing in for a write made by an earlier request.
	 *
	 * @param string $path     Path in uploads.
	 * @param string $contents Contents to store under it.
	 */
	public function put( string $path, string $contents ): void {
		$this->objects[ $this->name( $path ) ] = $contents;
	}

	/**
	 * Object paths, and the contents stored under them.
	 *
	 * @return array<string, string>
	 */
	public function objects(): array {
		ksort( $this->objects );

		return $this->objects;
	}

	public function writes(): int {
		return $this->writes;
	}

	public function deletes(): int {
		return $this->deletes;
	}

	public function make_dir_calls(): int {
		return $this->make_dir_calls;
	}

	public function reset_counts(): void {
		$this->writes         = 0;
		$this->deletes        = 0;
		$this->make_dir_calls = 0;
	}

	/**
	 * The path the object `$path` names is held under.
	 *
	 * @param string $path Path in uploads.
	 * @return string The path of the object with the same key, or `$path` when there is none.
	 */
	private function name( string $path ): string {
		foreach ( array_keys( $this->objects ) as $name ) {
			if ( $this->key( $name ) === $this->key( $path ) ) {
				return $name;
			}
		}

		return $path;
	}
}
