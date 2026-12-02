<?php

namespace Shorthand\Services\Files;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Closure;
use WP_Error;

/**
 * The files of one published story, and everything done to them.
 *
 * A bundle lives at `uploads/shorthand/{post_id}/{story_id}`. It is written
 * once per publish and never read back, so the manifest in post meta is the
 * only record of what it holds: it says what to delete, and what a sidecar
 * plugin has to mirror. It says what to skip copying only for the store it was
 * written to, which `story_store` records.
 *
 * Callers ask for a publish, not for file operations. Where a file lands, what
 * is worth copying again, and how a bundle is emptied on a host that cannot
 * list one are all settled here.
 *
 * See `docs/services/file-system.md`.
 */
class Bundle {

	/**
	 * Post meta holding the manifest of the last successful publish.
	 */
	const MANIFEST_META = 'story_manifest';

	/**
	 * Post meta holding the store the stored manifest was written to: the
	 * bundle's `path()` and `url()` at that publish.
	 */
	const STORE_META = 'story_store';

	/**
	 * Uploads directory the bundle is written to.
	 *
	 * @var \Shorthand\Services\Files\Uploads
	 */
	private $uploads;

	/**
	 * Post the bundle belongs to, and holds the manifest.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Shorthand story ID, already validated as a path segment.
	 *
	 * @var string
	 */
	private $story_id;

	/**
	 * Open a bundle through `BundleStore`, which validates the story ID.
	 *
	 * @param \Shorthand\Services\Files\Uploads $uploads  Uploads directory.
	 * @param int                               $post_id  Post the bundle belongs to.
	 * @param string                            $story_id Shorthand story ID, valid as a path segment.
	 */
	public function __construct( Uploads $uploads, int $post_id, string $story_id ) {
		$this->uploads  = $uploads;
		$this->post_id  = $post_id;
		$this->story_id = $story_id;
	}

	/**
	 * Post the bundle belongs to.
	 */
	public function post_id(): int {
		return $this->post_id;
	}

	/**
	 * Absolute path of the bundle directory.
	 */
	public function path(): string {
		return wp_upload_dir()['basedir'] . '/shorthand/' . $this->post_id . '/' . $this->story_id;
	}

	/**
	 * Public URL of the bundle directory.
	 */
	public function url(): string {
		$url = wp_upload_dir()['baseurl'] . '/shorthand/' . $this->post_id . '/' . $this->story_id;

		/**
		 * Filters the public URL a story's files are served from.
		 *
		 * @param string $url Bundle URL derived from the uploads directory.
		 */
		return apply_filters( 'theshed_get_story_url', $url );
	}

	/**
	 * Manifest of the last successful publish.
	 *
	 * @return array<string, array{size: int, crc: int}>
	 */
	public function manifest(): array {
		return Manifest::from_meta( get_post_meta( $this->post_id, self::MANIFEST_META, true ) );
	}

	/**
	 * Records what the bundle holds.
	 *
	 * Called last in a publish, so that a failure while storing the story's
	 * documents leaves the previous manifest in place.
	 *
	 * @param array $manifest Every file the bundle holds, to size and CRC32.
	 */
	public function commit( array $manifest ): void {
		$this->record( $manifest );
		update_post_meta( $this->post_id, self::STORE_META, $this->stamp() );
	}

	/**
	 * Makes the next publish write every file, as a change of store does.
	 *
	 * Marks `story_store` stale and keeps its path, which `delete()` still
	 * reads. A stale stamp matches no store, so `unpack()` skips nothing,
	 * and the next `commit()` replaces it. With no stamp every file is
	 * written anyway, so none is made.
	 */
	public function invalidate(): void {
		$stamp = get_post_meta( $this->post_id, self::STORE_META, true );

		if ( ! is_array( $stamp ) ) {
			return;
		}

		$stamp['stale'] = true;
		update_post_meta( $this->post_id, self::STORE_META, $stamp );
	}

	/**
	 * Writes the manifest alone, leaving `story_store` as it is.
	 *
	 * @param array $manifest Bundle path to size and CRC32.
	 */
	private function record( array $manifest ): void {
		update_post_meta( $this->post_id, self::MANIFEST_META, $manifest );
	}

	/**
	 * Where the bundle is now: the store its files go to, and the base URL
	 * written into `story_head` and `story_body`.
	 *
	 * A destination a sidecar adds while keeping the path and URL, as WP
	 * Stateless backup mode does, is not a change of store. A publish makes
	 * the story depend only on files at `url()`, and copying existing files
	 * to a new destination is the admin's job.
	 *
	 * @return array{path: string, url: string}
	 */
	private function stamp(): array {
		return array(
			'path' => $this->path(),
			'url'  => $this->url(),
		);
	}

	/**
	 * The transfer that fills this bundle, by the nonce identifying it.
	 *
	 * @param string $nonce Request nonce identifying the download.
	 */
	public function download( string $nonce ): Download {
		return new Download( $this->uploads, $this->path(), $nonce );
	}

	/**
	 * Assembles a download, unpacks it, and copies what changed into uploads.
	 *
	 * Everything expensive is hidden here. The archive is assembled and
	 * unpacked locally, because `ZipArchive` cannot target a stream wrapper;
	 * only files whose size or CRC32 differ from the stored manifest are
	 * written; and files that left the story are deleted.
	 *
	 * Entry names that are one file in this store do not stop the publish.
	 * They are returned as `collisions`, for the author to be told.
	 *
	 * @param string $nonce  Request nonce identifying the download.
	 * @param int    $chunks Number of chunks downloaded.
	 * @return array{head: string, article: string, head_path: string, article_path: string, manifest: array, collisions: array}|\WP_Error
	 */
	public function publish( string $nonce, int $chunks ) {
		$download = $this->download( $nonce );

		return $this->staged(
			$download,
			function ( Staging $staging ) use ( $download, $chunks ): ?string {
				return $staging->gather( $download->chunk_paths( $chunks ), 'archive.zip' );
			}
		);
	}

	/**
	 * Publishes an archive already held locally, as `publish()` does chunks.
	 *
	 * For an archive received whole, in the request that publishes it. The
	 * archive never goes into uploads, so nothing reads it back.
	 *
	 * @param string $nonce        Request nonce identifying the download.
	 * @param string $archive_path Local path of the whole archive.
	 * @return array{head: string, article: string, head_path: string, article_path: string, manifest: array, collisions: array}|\WP_Error
	 */
	public function publish_archive( string $nonce, string $archive_path ) {
		return $this->staged(
			$this->download( $nonce ),
			function () use ( $archive_path ): ?string {
				return is_readable( $archive_path ) ? $archive_path : null;
			}
		);
	}

	/**
	 * Removes every file the manifest names, and forgets the manifest.
	 *
	 * The files are removed at `path()`, and at the path `story_store`
	 * recorded when that differs and `recorded_path()` finds this site owns
	 * it. After a move with no successful publish since, the files are all
	 * still at the recorded path, and a failed copy may have left some at
	 * both. A path that holds none of them only costs a delete that answers
	 * false.
	 *
	 * A story last published by 1.0.7 or earlier has no manifest. Its files
	 * were written to local disk, so `delete_legacy_files()` finds them
	 * there.
	 *
	 * The `{post_id}` parent is left alone: it cannot be listed, so it cannot
	 * be known to be empty.
	 *
	 * The manifest goes whether or not every delete landed. This runs on
	 * `before_delete_post`, and WordPress drops the post's meta straight after,
	 * so keeping the record would buy nothing: a file the host refused is an
	 * orphan either way.
	 */
	public function delete(): void {
		$manifest = $this->manifest();
		$recorded = $this->recorded_path();
		$stamp    = get_post_meta( $this->post_id, self::STORE_META, true );
		$legacy   = $this->is_legacy() || ( is_array( $stamp ) && true === ( $stamp['legacy_cleanup'] ?? false ) );

		$this->prune( $manifest, $this->path() );

		if ( null !== $recorded && $recorded !== $this->path() ) {
			$this->prune( $manifest, $recorded );
		}

		if ( $legacy ) {
			$this->delete_legacy_files();
		}

		delete_post_meta( $this->post_id, self::MANIFEST_META );
		delete_post_meta( $this->post_id, self::STORE_META );
	}

	/**
	 * Whether the story was last published by plugin 1.0.7 or earlier.
	 *
	 * Those releases stored `story_body` and kept no manifest.
	 */
	private function is_legacy(): bool {
		return ! metadata_exists( 'post', $this->post_id, self::MANIFEST_META )
			&& metadata_exists( 'post', $this->post_id, 'story_body' );
	}

	/**
	 * Removes the files of a story published before manifests existed.
	 *
	 * Plugin 1.0.7 and earlier wrote the bundle to local disk and kept no
	 * manifest, and `master` removed it by deleting the tree. With no record,
	 * the bundle directory is listed: the one place this plugin lists one.
	 *
	 * Only on a local uploads base, and only when the bundle's real path is
	 * exactly the real base plus `/shorthand/{post_id}/{story_id}`, so a link
	 * cannot lead the walk into another site's folder. Links inside the bundle
	 * are skipped, and never followed. Files are deleted directly, not through
	 * `Uploads`: 1.0.7 wrote them to local disk, never to a sidecar's store.
	 */
	private function delete_legacy_files(): void {
		$base = wp_upload_dir()['basedir'];

		if ( wp_is_stream( $base ) ) {
			return;
		}

		$root = realpath( $base );
		$dir  = realpath( $this->path() );

		if ( false === $root || false === $dir ) {
			return;
		}

		$expected = untrailingslashit( wp_normalize_path( $root ) ) . '/shorthand/' . $this->post_id . '/' . $this->story_id;

		if ( wp_normalize_path( $dir ) !== $expected ) {
			return;
		}

		try {
			$directory = new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS );
		} catch ( \UnexpectedValueException $error ) {
			return;
		}

		$files = new \RecursiveIteratorIterator( $directory, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );

		foreach ( $files as $file ) {
			if ( ! $file->isLink() && $file->isFile() ) {
				wp_delete_file_from_directory( $file->getPathname(), $dir );
			}
		}
	}

	/**
	 * Runs a publish in a staging directory of its own, and removes it after.
	 *
	 * @param \Shorthand\Services\Files\Download $download Transfer the archive arrived in.
	 * @param callable                           $assemble Given the staging directory, answers the local archive path, or null.
	 * @return array{head: string, article: string, head_path: string, article_path: string, manifest: array, collisions: array}|\WP_Error
	 */
	private function staged( Download $download, callable $assemble ) {
		$staging = Staging::open( $this->uploads, 'sh_pull_' . $download->segment() . '_' );

		if ( null === $staging ) {
			return new WP_Error( 'file', 'No file system is available to unpack the story.' );
		}

		try {
			return $this->unpack( $staging, $assemble( $staging ) );
		} finally {
			/*
			 * The story is in uploads by now, so this fails nothing. The
			 * directory name is random and recorded nowhere, so this is the
			 * one chance to say it was left.
			 */
			if ( ! $staging->discard() ) {
				_doing_it_wrong(
					__METHOD__,
					sprintf(
						/* translators: %s: local path of a directory a story publish worked in. */
						esc_html__( 'The story staging directory %s could not be removed, so it stays until the system clears its temp directory.', 'the-shorthand-editor' ),
						esc_html( $staging->path() )
					),
					'1.0.12'
				);
			}
		}
	}

	/**
	 * The publish, with the staging directory already open.
	 *
	 * @param \Shorthand\Services\Files\Staging $staging      Scratch directory for this publish.
	 * @param string|null                       $archive_path Local path of the assembled archive, or null when it could not be assembled.
	 * @return array{head: string, article: string, head_path: string, article_path: string, manifest: array, collisions: array}|\WP_Error
	 */
	private function unpack( Staging $staging, ?string $archive_path ) {
		if ( null === $archive_path ) {
			return new WP_Error( 'file', 'Failed to assemble story download.', $staging->file( 'archive.zip' ) );
		}

		$archive = Archive::open( $archive_path );

		if ( is_wp_error( $archive ) ) {
			return $archive;
		}

		$unpacked = $staging->file( 'unpacked' );

		$extracted = $archive->unpack_to( $unpacked );

		if ( is_wp_error( $extracted ) ) {
			return $extracted;
		}

		$manifest = $archive->manifest();
		$stored   = $this->manifest();
		$key      = Closure::fromCallable( array( $this, 'key' ) );

		/*
		 * A skip is only safe in the store the manifest was written to. After
		 * a move, or with no stamp at all, every file is written again. The
		 * prune below still uses the real manifest, since those files may
		 * still be where `path()` points.
		 */
		$stamp  = get_post_meta( $this->post_id, self::STORE_META, true );
		$same   = $stamp === $this->stamp();
		$copied = $this->copy( $unpacked, $manifest, $same ? $stored : array(), $key );

		if ( is_wp_error( $copied ) ) {
			$written = $copied->get_error_data( 'partial_manifest' );

			if ( ! empty( $written ) ) {
				/*
				 * A story last published by 1.0.7 has no manifest, and the
				 * one recorded below names only what this copy wrote. The
				 * mark keeps `delete()` walking the bundle for the rest,
				 * through any further failed attempt, until `commit()`
				 * replaces the stamp.
				 */
				if ( ! is_array( $stamp ) && $this->is_legacy() ) {
					$stamp = $this->stamp() + array( 'legacy_cleanup' => true );
				}

				/*
				 * The merged checksums describe files written to another
				 * store, so the stamp must stop matching any store first.
				 * It keeps its path for cleanup, and the next `commit()`
				 * replaces it.
				 */
				if ( ! $same && is_array( $stamp ) ) {
					$stamp['incomplete'] = true;
					update_post_meta( $this->post_id, self::STORE_META, $stamp );
				}

				/* A digits-only name is an integer key, which `array_merge()` renumbers. */
				$this->record( array_replace( $stored, $written ) );
			}

			return $copied;
		}

		/*
		 * Only at `path()`. After a move, the copy at the recorded path is
		 * left: on a host where each release's uploads is a link to one
		 * shared directory, both paths name the same files, and deleting the
		 * old path would delete what the copy just wrote.
		 */
		$this->prune( Manifest::removed( $stored, $copied, $key ), $this->path() );

		return array(
			'head'         => $archive->document( 'head.html' ),
			'article'      => $archive->document( 'article.html' ),
			'head_path'    => $this->path() . '/head.html',
			'article_path' => $this->path() . '/article.html',
			'manifest'     => $copied,
			'collisions'   => Manifest::collisions( $archive->names(), $key ),
		);
	}

	/**
	 * Copies an unpacked tree into the bundle, skipping unchanged files.
	 *
	 * Driven from `$manifest`, never by listing either directory. A file is
	 * unchanged when its name, size and CRC32 all match the stored entry, and
	 * `trusted()` has not dropped that entry.
	 *
	 * @param string   $source_dir Unpacked tree in the staging directory.
	 * @param array    $manifest   The tree to copy: bundle path to size and CRC32.
	 * @param array    $stored     Manifest of the last successful publish.
	 * @param callable $key        Maps a bundle path to the key the store files it under.
	 * @return array|\WP_Error The bundle as it now stands, or an error.
	 */
	private function copy( string $source_dir, array $manifest, array $stored, callable $key ) {
		$bundle_path = $this->path();
		$made        = array();
		$written     = array();
		$stored      = self::trusted( $stored, $manifest, $key );

		foreach ( $manifest as $name => $entry ) {
			if ( $this->is_unchanged( $stored, $name, $entry ) ) {
				continue;
			}

			$dest_path   = $bundle_path . '/' . $name;
			$parent_path = dirname( $dest_path );

			if ( ! isset( $made[ $parent_path ] ) ) {
				if ( ! $this->uploads->make_dir( $parent_path ) ) {
					return self::partial( new WP_Error( 'file', "Could not create the bundle directory {$parent_path}.", $parent_path ), $written );
				}

				$made[ $parent_path ] = true;
			}

			$result = $this->uploads->write( $source_dir . '/' . $name, $dest_path );

			if ( is_wp_error( $result ) ) {
				return self::partial( $result, $written );
			}

			if ( ! $result ) {
				return self::partial( new WP_Error( 'file', "Could not write the story file {$dest_path}.", $dest_path ), $written );
			}

			$written[ $name ] = $entry;
		}

		return $manifest;
	}

	/**
	 * Attaches to an error the files that reached uploads before it.
	 *
	 * A file no manifest names can never be removed: `prune()` and `delete()`
	 * both work from the manifest, because uploads cannot be listed.
	 *
	 * @param \WP_Error $error   Failure that ended the copy.
	 * @param array     $written Entries written before it, keyed by bundle path.
	 */
	private static function partial( WP_Error $error, array $written ): WP_Error {
		$error->add( 'partial_manifest', 'Files written before the failure.', $written );

		return $error;
	}

	/**
	 * Deletes every file a manifest names, without listing the directory.
	 *
	 * @param array  $manifest    Files to remove, keyed by path relative to the bundle.
	 * @param string $bundle_path Bundle directory the names are relative to.
	 */
	private function prune( array $manifest, string $bundle_path ): void {
		foreach ( array_keys( $manifest ) as $name ) {
			$path = $bundle_path . '/' . $name;

			$this->uploads->delete( $path );
		}
	}

	/**
	 * The bundle path `story_store` recorded, when this site owns it.
	 *
	 * A database clone keeps `story_store`, the post ID and the story ID, so a
	 * recorded path can belong to another installation, such as production
	 * seen from staging. The path is used only when it is exactly the bundle
	 * under the former uploads base the site names through
	 * `theshed_previous_uploads_basedir`. No base is named by default, so by
	 * default nothing outside `path()` is deleted.
	 *
	 * Meta can be written by any code, so a value that is not an array with a
	 * string `path`, an object included, is no path.
	 *
	 * @return string|null The recorded path, or null when there is none this site owns.
	 */
	private function recorded_path(): ?string {
		$stamp = get_post_meta( $this->post_id, self::STORE_META, true );

		if ( ! is_array( $stamp ) || ! isset( $stamp['path'] ) || ! is_string( $stamp['path'] ) ) {
			return null;
		}

		/**
		 * Filters the uploads base this site used before a move.
		 *
		 * A deployment that moved the uploads directory returns the old base,
		 * so a permanent delete also removes story files still there. Leave
		 * it empty on a copy of another site, such as staging.
		 *
		 * @since 1.0.12
		 *
		 * @param string $basedir Former uploads base of this site. Empty by default.
		 */
		$basedir = apply_filters( 'theshed_previous_uploads_basedir', '' );

		if ( ! is_string( $basedir ) || '' === $basedir ) {
			return null;
		}

		$expected = untrailingslashit( $basedir ) . '/shorthand/' . $this->post_id . '/' . $this->story_id;

		return $expected === $stamp['path'] ? $expected : null;
	}

	/**
	 * The key the store files a bundle file under.
	 *
	 * The store, not this class, decides which names are one file. See
	 * `Uploads::key()`.
	 *
	 * @param string $name Path of the file within the bundle.
	 */
	private function key( string $name ): string {
		return $this->uploads->key( $this->path() . '/' . $name );
	}

	/**
	 * Reports whether an unpacked file matches the entry stored for it.
	 *
	 * @param array                      $stored Manifest of the last successful publish.
	 * @param string                     $name   Path of the file within the bundle.
	 * @param array{size: int, crc: int} $entry  Entry read from the archive index.
	 * @return bool True when the file can be skipped.
	 */
	private function is_unchanged( array $stored, string $name, array $entry ): bool {
		if ( ! isset( $stored[ $name ] ) ) {
			return false;
		}

		$previous = $stored[ $name ];

		return isset( $previous['size'], $previous['crc'] )
			&& (int) $previous['size'] === $entry['size']
			&& (int) $previous['crc'] === $entry['crc'];
	}

	/**
	 * The stored entries a skip can rely on.
	 *
	 * Names that share a key are one file in the store, and that file holds
	 * whichever name was written last. Once the archive drops a name from such
	 * a group, the content left under the others is not known, so their
	 * entries are dropped and the names are written again.
	 *
	 * @param array    $stored   Manifest of the last successful publish.
	 * @param array    $manifest The tree about to be copied.
	 * @param callable $key      Maps a bundle path to the key the store files it under.
	 * @return array The stored manifest, less any group the archive broke up.
	 */
	private static function trusted( array $stored, array $manifest, callable $key ): array {
		foreach ( Manifest::collisions( array_keys( $stored ), $key ) as $group ) {
			$names = array_flip( $group );

			if ( count( array_intersect_key( $manifest, $names ) ) < count( $group ) ) {
				$stored = array_diff_key( $stored, $names );
			}
		}

		return $stored;
	}
}
