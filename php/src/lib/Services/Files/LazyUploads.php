<?php

namespace Shorthand\Services\Files;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The uploads directory, chosen on the first file operation of a request.
 *
 * Building a service applies no filter. The store is resolved when it is
 * first used, so a sidecar that adds its `theshed_uploads` filter any time
 * before `init` is still used, even by a service built at `plugins_loaded`.
 * The resolved store is kept, so a request uses one `Uploads` throughout.
 *
 * See `docs/services/file-system.md`, section "Decision: resolve uploads on
 * first use".
 *
 * @since 1.0.12
 */
final class LazyUploads implements Uploads {

	/**
	 * Answers the store to use, called once.
	 *
	 * @var callable
	 */
	private $resolve;

	/**
	 * The store, once resolved.
	 *
	 * @var \Shorthand\Services\Files\Uploads|null
	 */
	private $uploads;

	/**
	 * Resolves nothing; the first file operation does.
	 *
	 * @param callable $resolve Answers the `Uploads` to use.
	 */
	public function __construct( callable $resolve ) {
		$this->resolve = $resolve;
	}

	/**
	 * Copies a local file into uploads, replacing whatever is there.
	 *
	 * @param string $source_path Absolute path of a local file.
	 * @param string $dest_path   Absolute path in uploads.
	 * @return bool|\WP_Error True on success, false on failure, or an error the host named.
	 */
	public function write( string $source_path, string $dest_path ) {
		return $this->uploads()->write( $source_path, $dest_path );
	}

	/**
	 * Appends a file held in uploads to a local file.
	 *
	 * @param string $path       Absolute path in uploads.
	 * @param string $local_path Absolute local path to append to.
	 */
	public function read_into( string $path, string $local_path ): bool {
		return $this->uploads()->read_into( $path, $local_path );
	}

	/**
	 * Deletes one file from uploads.
	 *
	 * @param string $path Absolute path in uploads.
	 */
	public function delete( string $path ): bool {
		return $this->uploads()->delete( $path );
	}

	/**
	 * Creates a directory in uploads, and any missing parent.
	 *
	 * @param string $path Absolute path in uploads.
	 */
	public function make_dir( string $path ): bool {
		return $this->uploads()->make_dir( $path );
	}

	/**
	 * The name the store files `$path` under.
	 *
	 * @param string $path Absolute path in uploads.
	 */
	public function key( string $path ): string {
		return $this->uploads()->key( $path );
	}

	/**
	 * The store, resolved on the first call and kept for the request.
	 */
	private function uploads(): Uploads {
		if ( null === $this->uploads ) {
			$this->uploads = call_user_func( $this->resolve );
		}

		return $this->uploads;
	}
}
