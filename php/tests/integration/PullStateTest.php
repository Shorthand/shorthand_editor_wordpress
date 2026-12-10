<?php

use Shorthand\Core\Version;
use Shorthand\Plugin\Dependencies;
use Shorthand\Services\Permissions;
use Shorthand\Services\PostAPI;
use Shorthand\Services\StorySyncProgress;

/**
 * The `story_update` record against a real database, where a post can hold
 * more than one row for a key and a write can find its row gone.
 */
class PullStateTest extends WP_UnitTestCase {

	/** @var \Shorthand\Services\PostAPI */
	private $post_api;

	/** @var int */
	private $post_id;

	public function set_up(): void {
		parent::set_up();

		$this->post_api = ( new Dependencies( new Version(), new Permissions() ) )->get_post_api();
		$this->post_id  = self::factory()->post->create( array( 'post_type' => 'tse_story' ) );
	}

	/**
	 * Two resets that both find no `story_update`, as the first after an
	 * upgrade from 1.0.11 can, each insert a row. The later insert owns the
	 * record, and the earlier row goes.
	 */
	public function test_two_first_resets_leave_one_record_owned_by_the_later(): void {
		update_post_meta( $this->post_id, 'story_update_nonce', '11111' );

		$inner = null;
		$this->once_on(
			'add_post_meta',
			function ( $post_id, $key ) use ( &$inner ): bool {
				if ( 'story_update' !== $key ) {
					return false;
				}

				/* A move to draft in another request, inserting first. */
				$inner = $this->reset( null );

				return true;
			}
		);

		$outer = $this->reset( new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );

		$this->assertNotNull( $inner, 'The two resets did not overlap.' );

		$records = get_post_meta( $this->post_id, 'story_update', false );

		$this->assertCount( 1, $records );
		$this->assertSame( $outer, $records[0]['nonce'] );
		$this->assertSame( 'Requesting story from Shorthand', $this->post_api->get_story_update_progress( $this->post_id )->to_array()['status'] );
	}

	/**
	 * A post can already hold two rows, left by a version without the clean
	 * up. The reader takes the newest, which the last reset wrote.
	 */
	public function test_the_newest_record_is_read(): void {
		add_post_meta(
			$this->post_id,
			'story_update',
			array(
				'nonce'    => '11111',
				'progress' => null,
			)
		);
		add_post_meta(
			$this->post_id,
			'story_update',
			array(
				'nonce'    => '22222',
				'progress' => array(
					'percent' => 10.0,
					'status'  => 'Saving story to WordPress',
				),
			)
		);

		$this->assertSame( 'Saving story to WordPress', $this->post_api->get_story_update_progress( $this->post_id )->to_array()['status'] );
	}

	/**
	 * A progress write that finds its row deleted, as a permanent delete or
	 * a reset racing it can leave, writes nothing.
	 */
	public function test_a_late_progress_write_does_not_recreate_a_deleted_record(): void {
		update_post_meta(
			$this->post_id,
			'story_update',
			array(
				'nonce'    => '35791',
				'progress' => null,
			)
		);

		$this->once_on_query(
			function (): void {
				delete_post_meta( $this->post_id, 'story_update' );
			}
		);

		$this->post_api->set_story_update_progress( $this->post_id, new StorySyncProgress( 50, 'Saving' ), '35791' );

		wp_cache_delete( $this->post_id, 'post_meta' );

		$this->assertFalse( metadata_exists( 'post', $this->post_id, 'story_update' ) );
	}

	/**
	 * A new publish that replaces the record between a worker's read and its
	 * write fails the write's compare, so the new pull's progress stands.
	 */
	public function test_a_progress_write_raced_by_a_new_publish_fails(): void {
		$nonce       = $this->reset( new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );
		$replacement = null;

		$this->once_on_query(
			function () use ( &$replacement ): void {
				$replacement = $this->reset( new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );
			}
		);

		$this->post_api->set_story_update_progress( $this->post_id, new StorySyncProgress( 50, 'Saving story to WordPress' ), $nonce );

		$this->assertNotNull( $replacement, 'The new publish did not land inside the write.' );
		$this->assertSame( $replacement, get_post_meta( $this->post_id, 'story_update', true )['nonce'] );
		$this->assertSame(
			array(
				'percent' => 0.0,
				'status'  => 'Requesting story from Shorthand',
			),
			$this->post_api->get_story_update_progress( $this->post_id )->to_array()
		);
	}

	/**
	 * The write compares the record it read with the stored bytes, so a
	 * value written by `update_post_meta()` must compare equal.
	 */
	public function test_progress_written_after_a_reset_replaces_the_record(): void {
		$nonce = $this->reset( new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );

		$this->post_api->set_story_update_progress( $this->post_id, new StorySyncProgress( 37.5, 'Saving story to WordPress' ), $nonce );
		$this->post_api->set_story_update_progress( $this->post_id, new StorySyncProgress( 62.5, 'Saving story to WordPress' ), $nonce );

		$this->assertSame( 62.5, $this->post_api->get_story_update_progress( $this->post_id )->to_array()['percent'] );

		$this->post_api->set_story_update_progress( $this->post_id, null, $nonce );

		$this->assertNull( $this->post_api->get_story_update_progress( $this->post_id ) );
		$this->assertSame( $nonce, get_post_meta( $this->post_id, 'story_update', true )['nonce'] );
	}

	/**
	 * A stale pull's write leaves the record alone.
	 */
	public function test_a_superseded_pull_writes_no_progress(): void {
		$nonce = $this->reset( new StorySyncProgress( 0, 'Requesting story from Shorthand' ) );

		$this->post_api->set_story_update_progress( $this->post_id, new StorySyncProgress( 50, 'Saving story to WordPress' ), $nonce . '0' );

		$this->assertSame( 0.0, $this->post_api->get_story_update_progress( $this->post_id )->to_array()['percent'] );
	}

	/**
	 * Calls the private nonce reset, as a publish or a move to draft does.
	 *
	 * @param \Shorthand\Services\StorySyncProgress|null $initial Progress of the new pull, or null when no pull follows.
	 * @return string The new nonce.
	 */
	private function reset( ?StorySyncProgress $initial ): string {
		$reset = new ReflectionMethod( PostAPI::class, 'reset_story_pull_request_nonce' );

		/* Needed before PHP 8.1, and deprecated from PHP 8.5. */
		if ( PHP_VERSION_ID < 80100 ) {
			$reset->setAccessible( true );
		}

		return $reset->invoke( $this->post_api, $this->post_id, $initial );
	}

	/**
	 * Runs a callback inside the first matching firing of an action.
	 *
	 * @param string   $hook     Action to hook.
	 * @param callable $callback Given the action's first two arguments; answers whether it ran.
	 */
	private function once_on( string $hook, callable $callback ): void {
		$done = false;

		add_action(
			$hook,
			static function ( ...$args ) use ( $callback, &$done ): void {
				if ( $done ) {
					return;
				}

				/* Set first: the callback may fire the action again. */
				$done = true;
				$done = $callback( $args[0], $args[1] );
			},
			10,
			3
		);
	}

	/**
	 * Runs a callback before the first query that names `story_update`.
	 *
	 * The progress write reads the record with a query on every key of the
	 * post, so the first query naming the key is the write.
	 *
	 * @param callable $callback Run once.
	 */
	private function once_on_query( callable $callback ): void {
		$done = false;

		add_filter(
			'query',
			static function ( string $query ) use ( $callback, &$done ): string {
				if ( ! $done && false !== strpos( $query, "'story_update'" ) ) {
					$done = true;
					$callback();
				}

				return $query;
			}
		);
	}
}
