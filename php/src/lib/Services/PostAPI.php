<?php

namespace Shorthand\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use Shorthand\Services\Files\Bundle;
use Shorthand\Services\Files\BundleStore;
use Shorthand\Services\Files\Download;
use Shorthand\Services\Options;
use Shorthand\Services\Permissions;

use WP_REST_Request;

use WP_Post;
use WP_Error;


class PostAPI {

	const HTTP_TOO_MANY_REQUESTS = 429;

	/**
	 * Seconds one chunk request may take, from connect to last byte.
	 *
	 * Core's 5 s default needs 1 MB/s to move a 5 MB chunk. 30 s needs about
	 * 170 KB/s, and leaves room under a 60 s limit on the whole request for
	 * the write to uploads.
	 */
	const CHUNK_TIMEOUT = 30;

	/**
	 * Seconds a single-request download may take. Matches core's `download_url()`.
	 */
	const ARCHIVE_TIMEOUT = 300;

	/**
	 * @var \Shorthand\Services\Shorthand
	 */
	private $shorthand;
	/**
	 * @var \Shorthand\Services\Options
	 */
	private $options;
	/**
	 * @var \Shorthand\Services\Permissions
	 */
	private $permissions;
	/**
	 * @var string
	 */
	private $post_type;
	/**
	 * @var \Shorthand\Services\StoryContentTransformer
	 */
	private $content_transformer;
	/**
	 * @var \Shorthand\Services\AuthStateManager
	 */
	private $auth_state_manager;
	/**
	 * @var \Shorthand\Services\Files\BundleStore
	 */
	private $bundles;
	/**
	 * Derives the plain text stored on the post.
	 *
	 * @var \Shorthand\Services\StoryTextExtractor
	 */
	private $text_extractor;
	/**
	 * Applies the story cover as the featured image.
	 *
	 * @var \Shorthand\Services\StoryCover
	 */
	private $story_cover;
	/**
	 * Guards the plugin's own write against the publish hooks it fires.
	 *
	 * @var bool
	 */
	private $storing_text = false;

	public function __construct( Shorthand $shorthand, Options $options, Permissions $permissions, string $post_type, AuthStateManager $auth_state_manager, StoryContentTransformer $content_transformer, BundleStore $bundles, StoryTextExtractor $text_extractor, StoryCover $story_cover ) {
		$this->shorthand           = $shorthand;
		$this->options             = $options;
		$this->permissions         = $permissions;
		$this->post_type           = $post_type;
		$this->content_transformer = $content_transformer;
		$this->auth_state_manager  = $auth_state_manager;
		$this->bundles             = $bundles;
		$this->text_extractor      = $text_extractor;
		$this->story_cover         = $story_cover;
	}

	/**
	 * Whether a story's own text is being written back to its post right now.
	 *
	 * `store_story_text()` calls `wp_update_post()`, which fires the same save
	 * hooks that publishing runs on. Editor checks this before acting on them,
	 * so the write does not schedule a second publish.
	 */
	public function is_storing_text(): bool {
		return $this->storing_text;
	}

	/**
	 * Create or link a local WordPress post for a Shorthand story.
	 *
	 * When `$post_id` is null, a new post of the configured post type is
	 * created with the story's title, in the given `$post_status` (`draft`
	 * by default, matching `wp_insert_post()`'s own default). The new post
	 * is then linked to the story via the `story_id` meta and the story's
	 * `externalId` is pushed back to Shorthand.
	 *
	 * @param string   $story_id    Shorthand story ID to connect.
	 * @param int|null $post_id     Existing post ID. Currently unsupported; passing a value terminates the request.
	 * @param string   $post_status Status to create the new post with when `$post_id` is null.
	 * @return \WP_Post|\WP_Error The linked post, or a WP_Error should linking to Shorthand fail after creation.
	 */
	public function connect_story( string $story_id, ?int $post_id, string $post_status = 'draft' ) {
		if ( ! StoryId::is_valid( $story_id ) ) {
			wp_die(
				esc_html__( 'Shorthand returned a story identifier that could not be recognised.', 'the-shorthand-editor' ),
				esc_html__( 'Error linking post to story.', 'the-shorthand-editor' )
			);
		}

		if ( ! $post_id ) {
			$title = 'Add your title';

			$story_settings = $this->shorthand->get_story_settings( $story_id );
			if ( is_wp_error( $story_settings ) ) {
				wp_die(
					esc_html( $story_settings->get_error_message() ),
					esc_html__( 'Error getting story info.', 'the-shorthand-editor' )
				);
			}
			$story_info = isset( $story_settings['meta'] ) ? $story_settings['meta'] : array();
			if ( isset( $story_info['title'] ) ) {
				$title = sanitize_text_field( $story_info['title'] );
			}
			if ( isset( $story_info['description'] ) ) {
				$description = sanitize_textarea_field( $story_info['description'] );
			}

			$post_id = wp_insert_post(
				array(
					'post_title'  => $title,
					'post_type'   => $this->post_type,
					'post_status' => $post_status,
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				wp_die(
					esc_html( $post_id->get_error_message() ),
					esc_html__( 'Error creating post.', 'the-shorthand-editor' )
				);
			}
		} else {
			wp_die(
				esc_html__( 'Action is not supported.', 'the-shorthand-editor' )
			);
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			wp_die(
				esc_html__( 'Post not found.', 'the-shorthand-editor' )
			);
		}

		update_post_meta( $post_id, 'story_id', $story_id );

		$err = $this->shorthand->set_story_external_id( $story_id, $post_id );
		if ( is_wp_error( $err ) ) {
			wp_die(
				esc_html( $err->get_error_message() ),
				esc_html__( 'Error linking post to story.', 'the-shorthand-editor' ),
				array(
					'back_link' => true,
				)
			);
		}

		return $post;
	}

	public function get_story_update_error( int $post_id ): ?array {
		$error = get_post_meta( $post_id, 'story_update_error', true );
		return is_array( $error ) ? $error : null;
	}


	public function set_story_update_error( int $post_id, ?\WP_Error $error = null ) {
		if ( ! isset( $error ) ) {
			delete_post_meta( $post_id, 'story_update_error' );
		} elseif ( is_wp_error( $error ) ) {
			update_post_meta( $post_id, 'story_update_error', $this->get_wp_error_as_array( $error ) );
		}
	}

	/**
	 * The warning left by the last successful publish, as stored.
	 *
	 * @param int $post_id Post the story belongs to.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function get_story_update_warning( int $post_id ): ?array {
		$warning = get_post_meta( $post_id, 'story_update_warning', true );
		return is_array( $warning ) ? $warning : null;
	}

	/**
	 * Records or clears the warning left by a successful publish.
	 *
	 * @param int            $post_id Post the story belongs to.
	 * @param \WP_Error|null $warning What the author should know, or null to clear.
	 */
	public function set_story_update_warning( int $post_id, ?\WP_Error $warning = null ): void {
		if ( null === $warning ) {
			delete_post_meta( $post_id, 'story_update_warning' );
		} else {
			update_post_meta( $post_id, 'story_update_warning', $this->get_wp_error_as_array( $warning ) );
		}
	}

	/**
	 * The pull in flight and its progress, as stored in `story_update`.
	 *
	 * One record holds both, so a reader never sees a nonce without its
	 * progress. The array is returned as stored, so a progress write can
	 * compare it with the stored row.
	 *
	 * The newest row is read. Two resets that both find no record each insert
	 * a row, and the later insert owns the record until the earlier row is
	 * deleted. WordPress loads a post's meta in `meta_id` order.
	 *
	 * @param int $post_id Post being pulled.
	 * @return array{nonce: string, progress: array|null}|null Null when the post has no record, as after a pull begun before 1.1.0.
	 */
	private function get_story_update( int $post_id ): ?array {
		$records = get_post_meta( $post_id, 'story_update', false );
		$update  = is_array( $records ) && $records ? end( $records ) : null;

		if ( ! is_array( $update ) || ! isset( $update['nonce'] ) || ! is_string( $update['nonce'] ) || ! array_key_exists( 'progress', $update ) ) {
			return null;
		}

		return $update;
	}

	/**
	 * Nonce of the pull in flight.
	 *
	 * A pull begun before 1.1.0 is named by `story_update_nonce` until the
	 * next reset writes `story_update`.
	 *
	 * @param int $post_id Post being pulled.
	 */
	private function get_story_update_nonce( int $post_id ): string {
		$update = $this->get_story_update( $post_id );

		if ( null === $update ) {
			return (string) get_post_meta( $post_id, 'story_update_nonce', true );
		}

		return $update['nonce'];
	}

	/**
	 * Progress of the pull in flight.
	 *
	 * A pull begun before 1.1.0 keeps its progress in `story_update_state`
	 * until the next reset writes `story_update`.
	 *
	 * @param int $post_id Post being pulled.
	 */
	public function get_story_update_progress( int $post_id ): ?StorySyncProgress {
		$update = $this->get_story_update( $post_id );

		if ( null === $update ) {
			return StorySyncProgress::from_meta_value( get_post_meta( $post_id, 'story_update_state', true ) );
		}

		return StorySyncProgress::from_meta_value( $update['progress'] );
	}

	/**
	 * Writes or clears the progress of one pull.
	 *
	 * The write is a compare-and-set on the whole `story_update` record: one
	 * UPDATE that matches the row as it was read. A reset between the read and
	 * the write changes the row, so a superseded pull's write fails and the
	 * replacement's progress stands. A row deleted between the two, as by a
	 * permanent delete, stays deleted. `update_post_meta()` cannot do this: on
	 * a missing row it inserts before it compares, and would bring the old
	 * nonce back. The post meta cache is dropped first, so the value compared
	 * is the stored one, and again after a write.
	 *
	 * Without a record, a pull begun before 1.1.0 writes
	 * `story_update_state`, with no compare.
	 *
	 * @param int                                        $post_id  Post being pulled.
	 * @param \Shorthand\Services\StorySyncProgress|null $progress Progress to write, or null to clear it.
	 * @param string|null                                $nonce    Pull the progress belongs to, or null for the pull in flight.
	 */
	public function set_story_update_progress( int $post_id, ?StorySyncProgress $progress = null, ?string $nonce = null ): void {
		wp_cache_delete( $post_id, 'post_meta' );

		$observed = $this->get_story_update( $post_id );
		$value    = null === $progress ? null : $progress->to_array();

		if ( null === $observed ) {
			$this->set_legacy_progress( $post_id, $value, $nonce );
			return;
		}

		if ( null !== $nonce && $nonce !== $observed['nonce'] ) {
			return;
		}

		$next             = $observed;
		$next['progress'] = $value;

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- No meta API updates a row without inserting one when it is gone.
		$changed = $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $next ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One post's row, found by post_id and key.
			array(
				'post_id'    => $post_id,
				'meta_key'   => 'story_update', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One post's row, found by post_id.
				'meta_value' => maybe_serialize( $observed ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The compare of the compare-and-set.
			),
			array( '%s' ),
			array( '%d', '%s', '%s' )
		);

		if ( $changed ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
	}

	/**
	 * Writes or clears the progress of a pull begun before 1.1.0.
	 *
	 * @param int         $post_id Post being pulled.
	 * @param array|null  $value   Progress to write, or null to clear it.
	 * @param string|null $nonce   Pull the progress belongs to, or null for the pull in flight.
	 */
	private function set_legacy_progress( int $post_id, ?array $value, ?string $nonce ): void {
		if ( null !== $nonce && get_post_meta( $post_id, 'story_update_nonce', true ) !== $nonce ) {
			return;
		}

		if ( null === $value ) {
			delete_post_meta( $post_id, 'story_update_state' );
		} else {
			update_post_meta( $post_id, 'story_update_state', $value );
		}
	}

	/**
	 * Check if user has permissions to pull a post's associated Shorthand story into
	 * WordPress.
	 *
	 * Only those with editing or publishing permissions can pull a Shorthand story
	 *
	 * @param mixed $request
	 * @return bool
	 */
	public function has_pull_story_permission( WP_REST_Request $request ) {
		$nonce = sanitize_text_field( wp_unslash( $request->get_header( 'x-wp-nonce' ) ) );
		if ( ! isset( $nonce ) || ! wp_verify_nonce( $nonce, 'wp-rest-pull-story' ) ) {
			return false;
		}

		$user = wp_get_current_user();
		if ( $user->ID === 0 ) {
			return false;
		}

		$post_id = \intval( $request['post_id'] );
		if ( ! $post_id || $post_id <= 0 ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		return $this->permissions->can_pull_story( $post_id );
	}

	/**
	 * @return \Shorthand\Services\StoryUpdateTask|\WP_Error
	 */
	public function pull_story_begin( int $post_id ) {
		if ( ! $this->auth_state_manager->is_connected() ) {
			return new WP_Error( 'auth', __( 'Cannot publish: the Shorthand connection is not active.', 'the-shorthand-editor' ) );
		}

		$story_id = get_post_meta( $post_id, 'story_id', true );
		if ( ! $story_id ) {
			return new WP_Error( 'pretty', 'Post does not have a Shorthand story associated with it' );
		}

		/* Checked as stored: cast first, an array would become the valid ID "Array". */
		$bundle = $this->bundles->open( $post_id, $story_id );
		if ( null === $bundle ) {
			return $this->get_invalid_story_id_error( is_string( $story_id ) ? $story_id : '' );
		}

		/* abort any outstanding requests by updating the nonce */
		$request_nonce = $this->reset_story_pull_request_nonce( $post_id, new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );

		$this->sweep_story_pulls( $bundle );

		$this->set_story_update_error( $post_id );

		$download_url = $this->post_download_request( $story_id );

		if ( is_wp_error( $download_url ) ) {
			return $download_url;
		}

		/* Nothing is recorded until uploads will take the chunks. */
		if ( ! $bundle->download( $request_nonce )->start() ) {
			return new WP_Error( 'pretty', __( 'Cannot publish: the story files cannot be written to this site\'s uploads.', 'the-shorthand-editor' ) );
		}

		$this->record_story_pull( $post_id, $request_nonce, 0 );

		return new StoryUpdateTask(
			$post_id,
			$story_id,
			$request_nonce,
			get_post_status( $post_id ),
			$download_url
		);
	}

	/**
	 * Gives the post a new pull nonce, which stops any pull in flight at its next step.
	 *
	 * The nonce and the new pull's first progress go into `story_update` in
	 * one write. No reader sees one without the other, and when two resets
	 * overlap, the last write owns both.
	 *
	 * Two resets that both find no record, as the first after an upgrade from
	 * 1.0.11 can, each insert a row. A reset whose write inserted then deletes
	 * the rows older than its own, never a newer one, so the later insert is
	 * left, and readers take the newest row in the meantime.
	 *
	 * The two keys that held this state before 1.1.0, `story_update_nonce`
	 * and `story_update_state`, go after the write. Nothing reads them once
	 * `story_update` exists.
	 *
	 * The new nonce always differs from the old one, so a worker of the old
	 * pull sees the change.
	 *
	 * @param int                                        $post_id Post to pull.
	 * @param \Shorthand\Services\StorySyncProgress|null $initial Progress of the new pull, or null when no pull follows.
	 * @return string The new nonce.
	 */
	private function reset_story_pull_request_nonce( int $post_id, ?StorySyncProgress $initial = null ): string {
		$previous = $this->get_story_update_nonce( $post_id );

		do {
			$nonce = (string) wp_rand( 10000, 99999 );
		} while ( $nonce === $previous );

		$written = update_post_meta(
			$post_id,
			'story_update',
			array(
				'nonce'    => $nonce,
				'progress' => null === $initial ? null : $initial->to_array(),
			)
		);

		if ( is_int( $written ) ) {
			$this->delete_story_updates_before( $post_id, $written );
		}

		delete_post_meta( $post_id, 'story_update_nonce' );
		delete_post_meta( $post_id, 'story_update_state' );

		return $nonce;
	}

	/**
	 * Deletes the `story_update` rows inserted before the given one.
	 *
	 * Rows are told apart by `meta_id`, not by value, so a slower request
	 * never deletes a row inserted after its own. No meta API lists the
	 * `meta_id` of a post's rows outside wp-admin.
	 *
	 * @param int $post_id Post being pulled.
	 * @param int $meta_id Row the reset inserted.
	 */
	private function delete_story_updates_before( int $post_id, int $meta_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No meta API lists meta IDs, and the rows must come from the database, not a cache.
		$older = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_id < %d",
				$post_id,
				'story_update',
				$meta_id
			)
		);

		foreach ( $older as $older_id ) {
			delete_metadata_by_mid( 'post', (int) $older_id );
		}
	}

	/**
	 * @return string|\WP_Error
	 */
	private function post_download_request( string $story_id ) {
		$url = add_query_arg(
			array(
				'story' => $story_id,
			),
			$this->options->get_api_url() . '/v2/stories/' . $story_id . '/generate'
		);

		$response = $this->shorthand->shorthand_api_authed_request( $url, 'POST' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$payload     = json_decode( $body );

		if ( 202 !== $status_code ) {
			return $this->get_error_from_payload( $story_id, $payload, $status_code );
		}

		$download_url = wp_remote_retrieve_header( $response, 'Location' );
		$download_url = $this->fix_api_url( $download_url );

		return $download_url;
	}

	private function add_error_params( WP_Error $error, $payload ): void {
		if ( ! empty( $payload->code ) ) {
			$error->add( 'code', "The error responsible was {$payload->code}.", $payload->code );
		}
		if ( ! empty( $payload->message ) ) {
			$error->add( 'pretty', $payload->message );
		}
	}

	/**
	 * Whether this pull is still the post's latest.
	 *
	 * A pull can run for minutes, and a newer publish writes the nonce from
	 * another request. Without a persistent object cache, the meta read at the
	 * start of this request stays cached for the rest of it, so it is dropped.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args Pull to check.
	 */
	private function check_pull_story_status( StoryUpdateTask $args ): bool {
		wp_cache_delete( $args->post_id, 'post_meta' );

		return $this->get_story_update_nonce( $args->post_id ) === $args->request_nonce;
	}

	private function check_file_url( StoryUpdateTask $args ): ?\WP_Error {
		if ( $args->file_url ) {
			return null;
		}

		$response = $this->shorthand->shorthand_api_authed_request( $args->download_url, 'GET' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		$file_url = wp_remote_retrieve_header( $response, 'Location' );

		$body    = wp_remote_retrieve_body( $response );
		$payload = json_decode( $body );

		if ( 202 === $status_code ) {
			return new WP_Error( 'retry', 'File download not ready.', 5 ); /* 5 second retry */
		}

		if ( self::HTTP_TOO_MANY_REQUESTS === $status_code ) {
			return $this->get_rate_limited_error( $args->story_id, $payload );
		}

		if ( 302 !== $status_code ) {
			$error = new WP_Error( 'status', "Download query received HTTP status {$status_code}.", $status_code );
			$this->add_error_params( $error, $payload );
			return $error;
		}

		$content_version = is_int( $payload->contentVersion ) ? $payload->contentVersion : null;

		$args->file_url        = $this->fix_api_url( $file_url );
		$args->content_version = $content_version;

		$response    = $this->shorthand->shorthand_api_authed_request( $args->file_url, 'HEAD' );
		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			$error = new WP_Error( 'pretty', 'An error occurred while requesting the story from Shorthand' );
			$error->add( 'status', "File size query received HTTP status {$status_code}.", $status_code );
			return $error;
		}

		$args->size = \intval( wp_remote_retrieve_header( $response, 'Content-Length' ) );
		return null;
	}

	/**
	 * Resolve the status a post should return to when a publish is interrupted.
	 *
	 * A post that has never been published has no restorable public status
	 * (`auto-draft`, or no status at all), so it falls back to `draft`.
	 *
	 * @param string|false|null $prior_status Status the post held before publishing began.
	 * @return string
	 */
	public static function get_restore_status( $prior_status ): string {
		if ( empty( $prior_status ) || 'auto-draft' === $prior_status ) {
			return 'draft';
		}
		return $prior_status;
	}

	public function fix_api_url( string $url ): string {
		if ( strncmp( $url, 'https://localhost', strlen( 'https://localhost' ) ) === 0 ) {
			return str_replace( 'https://localhost', 'https://host.docker.internal', $url );
		}
		return $url;
	}

	/**
	 * @return null|int|\WP_Error
	 */
	public function pull_story_cron( StoryUpdateTask $args ) {
		if ( ! $this->check_pull_story_status( $args ) ) {
			/* terminate this request immediately if there is a new request in flight */
			return null;
		}

		if ( $args->stale_chunks > 0 ) {
			$this->discard_legacy_chunks( $args );
		}

		$res = $this->check_file_url( $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( $this->options->is_single_download() && 0 === $args->files ) {
			/* A pull that has stored a chunk finishes in chunks. */
			return $this->pull_story_archive( $args );
		}

		$args->ensure_chunk_window();

		if ( $args->is_download_complete() ) {
			/* this request has been completed */
			return $this->pull_story_completed( $args );
		}

		return $this->pull_story_chunk( $args );
	}

	/**
	 * Clears the chunks of a download queued before the chunk rename.
	 *
	 * Those chunks sit at paths this release cannot resume from, so the task
	 * restarts its download and they are removed once, here.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args Task whose old chunks are counted in 'stale_chunks'.
	 */
	private function discard_legacy_chunks( StoryUpdateTask $args ): void {
		$bundle = $this->bundles->open( $args->post_id, $args->story_id );

		if ( null !== $bundle ) {
			$bundle->download( $args->request_nonce )->discard_legacy( $args->stale_chunks );
		}

		$args->stale_chunks = 0;
	}

	/**
	 * Downloads and stores the task's next chunk, then asks cron to run the task again.
	 *
	 * A pull superseded while the chunk downloaded, by a newer publish or by
	 * the post leaving publishing, discards the chunk and stops without
	 * asking for a retry.
	 *
	 * The progress write compares the `story_update` record, so it fails once
	 * a reset has replaced the record, and a reset after the write replaces
	 * the written progress. Either way the progress of a pull that replaced
	 * this one stands, and the post shows no progress of this pull.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args Pull to download.
	 * @return \WP_Error|null
	 */
	private function pull_story_chunk( StoryUpdateTask $args ) {
		$bundle = $this->bundles->open( $args->post_id, $args->story_id );
		if ( null === $bundle ) {
			return $this->get_invalid_story_id_error( $args->story_id );
		}

		$download = $bundle->download( $args->request_nonce );

		/* The transport streams into this file; uploads only takes a whole chunk. */
		$local_path = self::make_local_file( 'sh_chunk_' );

		if ( is_wp_error( $local_path ) ) {
			return $local_path;
		}

		try {
			$stored = $this->receive_chunk( $args, $download, $local_path );
		} finally {
			wp_delete_file( $local_path );
		}

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		/* `story_pulls` does not count this chunk until the nonce check passes. */
		$chunk = $args->files;

		$args->mark_chunk_downloaded();

		$progress = $args->get_progress_percent( 90 );

		$this->set_story_update_progress( $args->post_id, new StorySyncProgress( $progress, 'Saving story to WordPress' ), $args->request_nonce );

		if ( ! $this->check_pull_story_status( $args ) ) {
			$download->discard_chunk( $chunk );
			return null;
		}

		$this->record_story_pull( $args->post_id, $args->request_nonce, $args->files );

		return new WP_Error( 'retry', 'Request further file data', 0 );
	}

	/**
	 * Downloads the task's next range into a local file, then stores it in uploads.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args       Task naming the range.
	 * @param \Shorthand\Services\Files\Download  $download   Transfer the chunk belongs to.
	 * @param string                              $local_path Local file to receive into.
	 * @return true|\WP_Error
	 */
	private function receive_chunk( StoryUpdateTask $args, Download $download, string $local_path ) {
		$start    = $args->start;
		$end      = $args->end - 1;
		$response = $this->shorthand->shorthand_api_authed_request(
			$args->file_url,
			'GET',
			array(
				'stream'   => true,
				'filename' => $local_path,
				'timeout'  => self::download_timeout( self::CHUNK_TIMEOUT, $end - $start + 1 ),
				'headers'  => array(
					'Range' => "bytes={$start}-{$end}",
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( $status_code !== 206 ) {
			return new WP_Error( 'status', "Pulling story chunk received HTTP status {$status_code}.", $status_code );
		}

		if ( $args->size > 0 ) {
			$short = self::check_received( $local_path, min( $args->end, $args->size ) - $start );

			if ( null !== $short ) {
				return $short;
			}
		}

		$stored = $download->store( $args->files, $local_path );

		if ( true === $stored ) {
			return true;
		}

		/* `files` counts only chunks that were stored, so cleanup would miss a part-written one. */
		$download->discard_chunk( $args->files );

		return is_wp_error( $stored ) ? $stored : new WP_Error( 'file', 'Failed to store story chunk.', $download->chunk_path( $args->files ) );
	}

	/**
	 * Downloads the whole archive in one request, then publishes it.
	 *
	 * The archive is received into a local temp file and unpacked from there,
	 * so it never goes into uploads. Used when `Options::is_single_download()`.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args Pull to download.
	 */
	private function pull_story_archive( StoryUpdateTask $args ): ?WP_Error {
		$local_path = self::make_local_file( 'sh_story_' );

		if ( is_wp_error( $local_path ) ) {
			return $local_path;
		}

		try {
			$error = $this->receive_archive( $args, $local_path );

			if ( null === $error && ! $this->check_pull_story_status( $args ) ) {
				/* A newer publish began during the download, and owns the bundle now. */
				return null;
			}

			if ( null === $error ) {
				$error = $this->publish_story(
					$args->post_id,
					$args->story_id,
					static function ( Bundle $bundle ) use ( $args, $local_path ) {
						return $bundle->publish_archive( $args->request_nonce, $local_path );
					}
				);
			}
		} finally {
			wp_delete_file( $local_path );
		}

		return $this->finish_pull( $args, $error );
	}

	/**
	 * Downloads the whole archive, with no Range header, into a local file.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args       Pull to download.
	 * @param string                              $local_path Local file to receive into.
	 */
	private function receive_archive( StoryUpdateTask $args, string $local_path ): ?WP_Error {
		$response = $this->shorthand->shorthand_api_authed_request(
			$args->file_url,
			'GET',
			array(
				'stream'   => true,
				'filename' => $local_path,
				'timeout'  => self::download_timeout( self::ARCHIVE_TIMEOUT, $args->size ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status_code ) {
			return new WP_Error( 'status', "Pulling story received HTTP status {$status_code}.", $status_code );
		}

		return $args->size > 0 ? self::check_received( $local_path, $args->size ) : null;
	}

	/**
	 * A new local file for the transport to stream a download into.
	 *
	 * `wp_tempnam()` answers with a path even where it could not make the
	 * file. Requested anyway, the download fails as "Shorthand is not
	 * available", which sends the author after the wrong fault.
	 *
	 * @param string $prefix Start of the file name.
	 * @return string|\WP_Error Path of the file, or why there is none.
	 */
	private static function make_local_file( string $prefix ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$path = wp_tempnam( $prefix );

		if ( ! is_file( $path ) ) {
			$dir = get_temp_dir();

			return new WP_Error( 'file', "Could not create a temporary file in {$dir}.", $dir );
		}

		return $path;
	}

	/**
	 * Seconds one download request may take.
	 *
	 * A longer timeout does not help where the host ends the whole PHP request
	 * sooner. See "Decision: a chunk request may take 30 seconds" in
	 * `docs/flows/publishing.md`.
	 *
	 * @param int $timeout Default for the request.
	 * @param int $bytes   Bytes the request asks for; 0 when not known.
	 */
	private static function download_timeout( int $timeout, int $bytes ): int {
		/**
		 * Filters the seconds one story download request may take.
		 *
		 * @since 1.1.0
		 *
		 * @param int $timeout Seconds; 30 for a chunk, 300 for a whole archive.
		 * @param int $bytes   Bytes the request asks for; 0 when not known.
		 */
		return (int) apply_filters( 'theshed_story_download_timeout', $timeout, $bytes );
	}

	/**
	 * Checks a received file holds the bytes asked for.
	 *
	 * The HTTP transport does not check its writes to the file, so a full
	 * disk can leave a short file behind a 2xx response.
	 *
	 * @param string $local_path Local file the transport streamed into.
	 * @param int    $expected   Bytes asked for.
	 */
	private static function check_received( string $local_path, int $expected ): ?WP_Error {
		clearstatcache( true, $local_path );

		$received = (int) filesize( $local_path );

		if ( $expected === $received ) {
			return null;
		}

		return new WP_Error( 'file', "Received {$received} of {$expected} bytes of the story download." );
	}

	public function pull_story_failed( StoryUpdateTask $args, WP_Error $result ): void {
		if ( ! $this->check_pull_story_status( $args ) ) {
			return;
		}

		$result->add( 'post', "Post ID {$args->post_id}.", $args->post_id );

		$this->set_story_update_error( $args->post_id, $result );

		// Restore the original post status; a first-time publish returns to draft.
		$prior_status = self::get_restore_status( $args->prior_status );
		$status       = get_post_status( $args->post_id );
		if ( $status !== $prior_status ) {
			wp_update_post(
				array(
					'ID'          => $args->post_id,
					'post_status' => $prior_status,
				)
			);
		}

		$this->pull_story_cleanup( $args );
	}

	private function pull_story_cleanup( StoryUpdateTask $args ): void {
		$bundle = $this->bundles->open( $args->post_id, $args->story_id );
		if ( null !== $bundle ) {
			$bundle->download( $args->request_nonce )->discard( $args->files );
		}

		$this->forget_story_pull( $args->post_id, $args->request_nonce );
	}

	/**
	 * The in-flight pulls of a post, keyed by request nonce.
	 *
	 * A pull recorded in the older shape also wrote its chunks at the older
	 * naming, so the shape is carried through rather than flattened away: it
	 * is what tells the sweep which paths to remove.
	 *
	 * @param int $post_id Post being published.
	 * @return array<string, array{files: int, legacy: bool}>
	 */
	private function get_story_pulls( int $post_id ): array {
		$pulls = get_post_meta( $post_id, 'story_pulls', true );

		if ( ! is_array( $pulls ) ) {
			return array();
		}

		$records = array();
		foreach ( $pulls as $nonce => $files ) {
			$legacy = is_array( $files );

			if ( $legacy ) {
				$files = isset( $files['files'] ) ? $files['files'] : 0;
			}

			$records[ (string) $nonce ] = array(
				'files'  => (int) $files,
				'legacy' => $legacy,
			);
		}

		return $records;
	}

	/**
	 * Writes the pull records back, each in the shape it was read in.
	 *
	 * @param int   $post_id Post being published.
	 * @param array $pulls   Records keyed by request nonce.
	 */
	private function store_story_pulls( int $post_id, array $pulls ): void {
		if ( array() === $pulls ) {
			delete_post_meta( $post_id, 'story_pulls' );
			return;
		}

		$stored = array();
		foreach ( $pulls as $nonce => $pull ) {
			$stored[ $nonce ] = $pull['legacy'] ? array( 'files' => $pull['files'] ) : $pull['files'];
		}

		update_post_meta( $post_id, 'story_pulls', $stored );
	}

	/**
	 * Notes how many chunks one request has downloaded.
	 *
	 * A superseded pull returns without cleaning up, so the record is what
	 * lets a later publish find its chunks.
	 *
	 * @param int    $post_id Post being published.
	 * @param string $nonce   Request nonce identifying the pull.
	 * @param int    $files   Number of chunks downloaded so far.
	 */
	private function record_story_pull( int $post_id, string $nonce, int $files ): void {
		$pulls = $this->get_story_pulls( $post_id );

		$pulls[ $nonce ] = array(
			'files'  => $files,
			'legacy' => false,
		);

		$this->store_story_pulls( $post_id, $pulls );
	}

	/**
	 * Drops the record of one pull.
	 *
	 * @param int    $post_id Post being published.
	 * @param string $nonce   Request nonce identifying the pull.
	 */
	private function forget_story_pull( int $post_id, string $nonce ): void {
		$pulls = $this->get_story_pulls( $post_id );

		unset( $pulls[ $nonce ] );

		$this->store_story_pulls( $post_id, $pulls );
	}

	/**
	 * Cleans up every recorded pull.
	 *
	 * Runs before the pull starting now records or writes anything, so a
	 * record that shares its nonce holds only stale chunks and goes too.
	 *
	 * @param \Shorthand\Services\Files\Bundle $bundle Bundle the pulls belong to.
	 */
	private function sweep_story_pulls( Bundle $bundle ): void {
		$post_id = $bundle->post_id();

		foreach ( $this->get_story_pulls( $post_id ) as $stale_nonce => $pull ) {
			/* The key came out of the database and becomes part of a path. */
			if ( ! StoryId::is_valid( (string) $stale_nonce ) ) {
				continue;
			}

			$download = $bundle->download( (string) $stale_nonce );

			if ( $pull['legacy'] ) {
				$download->discard_legacy( $pull['files'] );
				continue;
			}

			$download->discard( $pull['files'] );
		}

		delete_post_meta( $post_id, 'story_pulls' );
	}

	public function pull_story_completed( StoryUpdateTask $args ): ?\WP_Error {
		return $this->finish_pull( $args, $this->publish_story_bundle( $args->post_id, $args->story_id, $args->request_nonce, $args->files ) );
	}

	/**
	 * Ends a pull: on a publish without error, records it and cleans up.
	 *
	 * @param \Shorthand\Services\StoryUpdateTask $args  Pull to end.
	 * @param \WP_Error|null                      $error What the publish returned.
	 */
	private function finish_pull( StoryUpdateTask $args, ?WP_Error $error ): ?WP_Error {
		if ( null !== $error ) {
			return $error;
		}

		$this->set_story_update_progress( $args->post_id, null, $args->request_nonce );

		$this->set_post_story_version( $args->post_id, (int) $args->content_version );

		$this->pull_story_cleanup( $args );
		return null;
	}

	private function get_error_from_payload( $story_id, $payload, $status_code ): WP_Error {
		if ( self::HTTP_TOO_MANY_REQUESTS === $status_code ) {
			return $this->get_rate_limited_error( $story_id, $payload );
		}

		$error = new WP_Error( 'story', "The Shorthand story ID is {$story_id}.", $story_id );
		$error->add( 'status', "Received HTTP status {$status_code}.", $status_code );
		$this->add_error_params( $error, $payload );
		return $error;
	}

	/**
	 * Build the error served when the Shorthand API rate limits a story build.
	 *
	 * The API rejects story builds beyond the organisation's concurrency cap
	 * with a bare 429 and no Retry-After header, so the publish fails fast
	 * and the user chooses when to retry. The `pretty` entry is added before
	 * any payload params so the editor toolbar shows this message.
	 *
	 * @param string $story_id Shorthand story ID being published.
	 * @param mixed  $payload  Decoded JSON response body, if any.
	 * @return WP_Error
	 */
	private function get_rate_limited_error( string $story_id, $payload ): WP_Error {
		$error = new WP_Error( 'rate_limited', "The Shorthand story ID is {$story_id}.", $story_id );
		$error->add( 'pretty', __( 'Your Shorthand workspace is publishing too many stories at once. Wait a moment, then publish again.', 'the-shorthand-editor' ) );
		$error->add( 'status', 'Received HTTP status ' . self::HTTP_TOO_MANY_REQUESTS . '.', self::HTTP_TOO_MANY_REQUESTS );
		$this->add_error_params( $error, $payload );
		return $error;
	}

	public function get_post_story_version( $post_id ): ?int {
		$version = get_post_meta( $post_id, 'story_version', true );
		$version = ! empty( $version ) || '0' === $version ? (int) $version : null;
		return $version;
	}

	public function set_post_story_version( int $post_id, ?int $content_version ): void {
		if ( isset( $content_version ) ) {
			update_post_meta( $post_id, 'story_version', $content_version );
		} else {
			delete_post_meta( $post_id, 'story_version' );
		}
	}

	/**
	 * Publishes a story from the chunks it was downloaded in.
	 *
	 * @param int|string $post_id  Post the story belongs to.
	 * @param string     $story_id Shorthand story ID.
	 * @param string     $nonce    Request nonce of this pull.
	 * @param int        $chunks   Number of chunks downloaded for this pull.
	 */
	public function publish_story_bundle( $post_id, $story_id, string $nonce, int $chunks ): ?\WP_Error {
		return $this->publish_story(
			$post_id,
			$story_id,
			static function ( Bundle $bundle ) use ( $nonce, $chunks ) {
				return $bundle->publish( $nonce, $chunks );
			}
		);
	}

	/**
	 * Publishes a downloaded story: bundle first, then the post's documents.
	 *
	 * @param int|string $post_id  Post the story belongs to.
	 * @param string     $story_id Shorthand story ID.
	 * @param callable   $unpack   Given the bundle, answers what `Bundle::publish()` does.
	 */
	private function publish_story( $post_id, $story_id, callable $unpack ): ?\WP_Error {
		$bundle = $this->bundles->open( $post_id, (string) $story_id );

		if ( null === $bundle ) {
			return $this->get_invalid_story_id_error( (string) $story_id );
		}

		$story = $unpack( $bundle );

		if ( is_wp_error( $story ) ) {
			$error = new WP_Error( 'story', 'Story being published', $story_id );
			$error->merge_from( $story );
			return $error;
		}

		$this->store_story_content( absint( $post_id ), $bundle, $story );

		/* Never fails the publish; the featured image is a courtesy on top of the content. */
		$this->story_cover->sync( absint( $post_id ), (string) $story_id );

		/* Last, so that a failure above leaves the previous manifest in place. */
		$bundle->commit( $story['manifest'] );

		$this->set_story_update_warning( absint( $post_id ), self::get_collision_warning( $story['collisions'] ) );

		return null;
	}

	/**
	 * The warning for file names that can be one file on some host.
	 *
	 * The fault is in the export, so the story is published regardless; the
	 * author is told which files may show in place of another.
	 *
	 * @param array<int, string[]> $collisions Groups from `Manifest::collisions()`.
	 * @return \WP_Error|null Null when there are none.
	 */
	private static function get_collision_warning( array $collisions ): ?WP_Error {
		if ( empty( $collisions ) ) {
			return null;
		}

		$groups = array();

		foreach ( $collisions as $names ) {
			$groups[] = implode( ' and ', $names );
		}

		return new WP_Error( 'collision', implode( '; ', $groups ), $collisions );
	}

	/**
	 * Stores a published bundle's documents against the post.
	 *
	 * @param int                              $post_id Post the story belongs to.
	 * @param \Shorthand\Services\Files\Bundle $bundle  Bundle just published.
	 * @param array                            $story   Documents returned by the publish.
	 */
	private function store_story_content( int $post_id, Bundle $bundle, array $story ): void {
		$bundle_path = $bundle->path();

		$head    = $story['head'];
		$article = $story['article'];

		$head    = $this->content_transformer->rewrite_story_bundle_paths( $bundle->url(), $head );
		$article = $this->content_transformer->rewrite_story_bundle_paths( $bundle->url(), $article );

		$head    = apply_filters( 'theshed_fix_content_paths', $head );
		$article = apply_filters( 'theshed_fix_content_paths', $article );

		$transformed_story = $this->content_transformer->apply_processing_rule_set(
			$head,
			$article,
			$this->options->get_post_regex_list()
		);
		$head              = $transformed_story['head'];
		$article           = $transformed_story['article'];

		$article = apply_filters( 'theshed_post_process_body', $article, $bundle_path, $story['article_path'] );
		$head    = apply_filters( 'theshed_post_process_head', $head, $bundle_path, $story['head_path'] );

		update_post_meta( $post_id, 'story_head', wp_slash( $head ) );
		update_post_meta( $post_id, 'story_body', wp_slash( $article ) );

		$this->store_story_text( $post_id, $article );
	}

	/**
	 * Mirrors the story's text into `post_content` and `post_excerpt`.
	 *
	 * Neither column is rendered — `single-tse-story.php` builds the page from
	 * `story_body` — but core search reads no other columns, so this is what
	 * makes story prose findable and gives listing views something to show.
	 *
	 * @param int    $post_id Post being published.
	 * @param string $article The story bundle's `article.html`.
	 */
	private function store_story_text( int $post_id, string $article ): void {
		$text = $this->text_extractor->extract( $article );

		$update = array( 'ID' => $post_id );

		/**
		 * Filters the plain text stored as a story's `post_content`.
		 *
		 * @param string $content Text extracted from the story body.
		 * @param int    $post_id Post being published.
		 */
		$content = (string) apply_filters( 'theshed_story_content', $text['content'], $post_id );
		if ( '' !== $content ) {
			$update['post_content'] = wp_slash( $content );
		}

		$excerpt = $this->prepare_story_excerpt( $post_id, $text['prose'] );
		if ( null !== $excerpt ) {
			$update['post_excerpt'] = wp_slash( $excerpt );
		}

		if ( 1 === count( $update ) ) {
			return;
		}

		$this->storing_text = true;
		try {
			$result = wp_update_post( $update, true );
		} finally {
			$this->storing_text = false;
		}

		if ( is_wp_error( $result ) || ! isset( $update['post_excerpt'] ) ) {
			return;
		}

		/*
		 * Record what the column actually holds. `excerpt_save_pre` re-encodes
		 * entities, so comparing the next publish against the value passed in
		 * would read our own excerpt as an author's edit.
		 */
		update_post_meta( $post_id, 'story_excerpt', wp_slash( (string) get_post_field( 'post_excerpt', $post_id, 'raw' ) ) );
	}

	/**
	 * Builds the excerpt, unless the post already carries one worth keeping.
	 *
	 * @param int    $post_id Post being published.
	 * @param string $prose   Story body text, without the title section.
	 * @return string|null Null when nothing should be written.
	 */
	private function prepare_story_excerpt( int $post_id, string $prose ): ?string {
		if ( '' === $prose ) {
			return null;
		}

		$current = (string) get_post_field( 'post_excerpt', $post_id, 'raw' );
		$stored  = (string) get_post_meta( $post_id, 'story_excerpt', true );

		/*
		 * Only ours is replaceable. Clearing the excerpt is an edit like any
		 * other, so an empty column with a non-empty meta stays empty.
		 */
		if ( $current !== $stored ) {
			return null;
		}

		/**
		 * Filters the word count of a generated story excerpt.
		 *
		 * @param int $length  Words to keep. Defaults to the core excerpt length.
		 * @param int $post_id Post being published.
		 */
		$length = (int) apply_filters( 'theshed_story_excerpt_length', 55, $post_id );

		$excerpt = wp_trim_words( $prose, $length, '' );

		/**
		 * Filters the generated story excerpt before it is stored.
		 *
		 * @param string $excerpt Trimmed excerpt.
		 * @param int    $post_id Post being published.
		 * @param string $prose   Full story body text it was trimmed from.
		 */
		$excerpt = (string) apply_filters( 'theshed_story_excerpt', $excerpt, $post_id, $prose );

		return '' === trim( $excerpt ) ? null : $excerpt;
	}

	/**
	 * The error returned wherever a stored story ID cannot be used as a path.
	 *
	 * @param string $story_id The rejected story ID, carried as error data.
	 */
	private function get_invalid_story_id_error( string $story_id ): WP_Error {
		$error = new WP_Error( 'pretty', __( 'This post is linked to a story that Shorthand does not recognise. Please reconnect the post to its story.', 'the-shorthand-editor' ) );
		$error->add( 'story_id', 'Stored Shorthand story ID is not a valid path segment.', $story_id );
		return $error;
	}

	/**
	 * Removes a published bundle, and the chunks of any pull still in flight.
	 *
	 * WordPress drops `story_pulls` with the post, and nothing else names the
	 * chunks, so they are swept while the record is still there. A chunk
	 * event already running may still write one more after this.
	 *
	 * @param int    $post_id  Post the bundle belongs to.
	 * @param string $story_id Shorthand story ID.
	 */
	public function delete_story_bundle( int $post_id, string $story_id ): void {
		$bundle = $this->bundles->open( $post_id, $story_id );

		if ( null !== $bundle ) {
			$this->sweep_story_pulls( $bundle );
			$bundle->delete();
		}
	}

	/**
	 * Readies a story whose post left publishing to be republished in full.
	 *
	 * The next publish downloads the story again, since its version is
	 * forgotten, and writes every file, since its store is marked stale. The
	 * files stay where they are. A pull in flight stops at its next step, and
	 * its progress is cleared. An error is kept: a failed first publish sets
	 * one, then returns the post to draft.
	 *
	 * @param int    $post_id  Post that left publishing.
	 * @param string $story_id Shorthand story ID.
	 */
	public function unpublish_story( int $post_id, string $story_id ): void {
		$this->set_post_story_version( $post_id, null );

		/* The new nonce stops a pull in flight and retires its progress. */
		$this->reset_story_pull_request_nonce( $post_id );

		$bundle = $this->bundles->open( $post_id, $story_id );

		if ( null !== $bundle ) {
			$bundle->invalidate();
		}
	}

	public function get_preview_content( $post_id ): ?StoryPreview {
		$story_id = get_post_meta( $post_id, 'story_id', true );
		if ( ! $story_id ) {
			return null;
		}

		$response = $this->shorthand->shorthand_api_authed_request(
			$this->options->get_api_url() . '/v2/stories/' . $story_id . '/preview',
			'GET'
		);

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}

		$payload = json_decode( wp_remote_retrieve_body( $response ) );

		$content_version = wp_remote_retrieve_header( $response, 'content-version' );

		if ( is_array( $content_version ) ) {
			$content_version = isset( $content_version[0] ) ? $content_version[0] : '';
		}

		$content_version = ! empty( $content_version ) ? (int) $content_version : null;
		$preview         = StoryPreview::from_payload( $payload, $content_version );
		if ( null === $preview ) {
			return null;
		}

		$transformed_preview = $this->content_transformer->apply_processing_rule_set(
			$preview->get_head(),
			$preview->get_body(),
			$this->options->get_post_regex_list()
		);

		return $preview->with_content( $transformed_preview['head'], $transformed_preview['article'] );
	}

	public function get_wp_error_as_array( WP_Error $error ): array {
		$result = array();
		if ( $error instanceof WP_Error ) {
			foreach ( $error->get_error_codes() as $code ) {
				$result[] = array(
					'message' => $error->get_error_message( $code ),
					'data'    => $error->get_error_data( $code ),
					'code'    => $code,
				);
			}
		}
		return $result;
	}
}
