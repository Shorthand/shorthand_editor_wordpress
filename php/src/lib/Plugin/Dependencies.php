<?php

namespace Shorthand\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Shorthand\Core\Loader;
use Shorthand\Core\Version;
use Shorthand\Plugin\FrontPage;
use Shorthand\Plugin\PostType;
use Shorthand\Plugin\Templates;
use Shorthand\Services\AuthStateManager;
use Shorthand\Services\BundleCleanup;
use Shorthand\Services\ConnectionFailureClassifier;
use Shorthand\Services\Files\BundleStore;
use Shorthand\Services\Files\LazyUploads;
use Shorthand\Services\Files\Uploads;
use Shorthand\Services\Files\WpUploads;
use Shorthand\Services\LivePreview;
use Shorthand\Services\Options;
use Shorthand\Services\Permissions;
use Shorthand\Services\PostAPI;
use Shorthand\Services\Shorthand;
use Shorthand\Services\ShorthandApiClient;
use Shorthand\Services\ShorthandHttpTransport;
use Shorthand\Services\StoryContentTransformer;
use Shorthand\Services\StoryCover;
use Shorthand\Services\StoryTextExtractor;
use Shorthand\Services\StoryTitleSync;
use Shorthand\Services\TokenManager;
use Shorthand\Services\WordPressContextProvider;
use Shorthand\Admin\AdminController;
use Shorthand\Admin\ConnectionErrorPage;
use Shorthand\Services\Cron;

class Dependencies {

	/**
	 * @var \Shorthand\Core\Version
	 */
	protected $version;
	/**
	 * @var \Shorthand\Plugin\PostType
	 */
	protected $post_type;
	/**
	 * @var \Shorthand\Plugin\Templates
	 */
	protected $templates;
	/**
	 * @var \Shorthand\Plugin\FrontPage
	 */
	protected $front_page;
	/**
	 * @var \Shorthand\Services\Options
	 */
	protected $options;
	/**
	 * @var \Shorthand\Services\AuthStateManager
	 */
	protected $auth_state_manager;
	/**
	 * @var \Shorthand\Services\Shorthand
	 */
	protected $shorthand;
	/**
	 * @var \Shorthand\Services\TokenManager
	 */
	protected $token_manager;
	/**
	 * @var \Shorthand\Services\Permissions
	 */
	protected $permissions;
	/**
	 * @var \Shorthand\Services\PostAPI
	 */
	protected $post_api;
	/**
	 * @var \Shorthand\Services\StoryCover
	 */
	protected $story_cover;
	/**
	 * @var \Shorthand\Admin\AdminController
	 */
	protected $admin;
	/**
	 * @var \Shorthand\Services\Cron
	 */
	protected $cron;
	/**
	 * @var \Shorthand\Services\LivePreview
	 */
	protected $live_preview;
	/**
	 * @var \Shorthand\Services\StoryTitleSync
	 */
	protected $title_sync;
	/**
	 * @var \Shorthand\Services\BundleCleanup
	 */
	protected $bundle_cleanup;

	/**
	 * @var bool
	 */
	private $booted = false;

	public function __construct( Version $version, Permissions $permissions ) {
		$this->version     = $version;
		$this->permissions = $permissions;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->options = $this->create_options( $this->version );
		$this->options->init();

		$this->auth_state_manager = $this->create_auth_state_manager();

		$api_client       = $this->create_api_client( $this->options, $this->version, $this->auth_state_manager );
		$context_provider = new WordPressContextProvider( $this->version );
		$this->shorthand  = $this->create_shorthand( $this->options, $this->version, $api_client, $context_provider );

		$this->token_manager = $this->create_token_manager( $this->options, $this->shorthand, $this->auth_state_manager );
		$this->token_manager->init();

		$this->post_type = $this->create_post_type( $this->options, $this->version );
		$this->post_type->init();

		$this->templates = $this->create_templates( $this->post_type->post_type, $this->options, $this->version );
		$this->templates->init();

		$this->front_page = $this->create_front_page( $this->post_type->post_type, $this->templates );
		$this->front_page->init();

		$this->live_preview = $this->create_live_preview( $this->post_type->post_type, $this->auth_state_manager, $this->version, $this );
		$this->live_preview->init();

		$this->cron = $this->create_cron( $this );
		$this->cron->init();

		$this->title_sync     = new StoryTitleSync( $this->shorthand, $this->auth_state_manager, $this->post_type->post_type );
		$this->bundle_cleanup = new BundleCleanup( $this->post_type->post_type, $this );
		$loader               = new Loader();
		$this->title_sync->init( $loader );
		$this->bundle_cleanup->init( $loader );
		$loader->register();

		$this->booted = true;
	}

	protected function create_options( Version $version ): Options {
		return new Options( $version );
	}

	protected function create_auth_state_manager(): AuthStateManager {
		return new AuthStateManager( $this->version );
	}

	protected function create_api_client( Options $options, Version $version, AuthStateManager $auth_state_manager ): ShorthandApiClient {
		return new ShorthandApiClient( $options, $version, $auth_state_manager, new ShorthandHttpTransport() );
	}

	protected function create_shorthand( Options $options, Version $version, ShorthandApiClient $api_client, WordPressContextProvider $context_provider ): Shorthand {
		return new Shorthand( $options, $version, $api_client, $context_provider, new ConnectionErrorPage(), new ConnectionFailureClassifier() );
	}

	protected function create_token_manager( Options $options, Shorthand $shorthand, AuthStateManager $auth_state_manager ): TokenManager {
		return new TokenManager( $options, $shorthand, $auth_state_manager );
	}

	protected function create_post_type( Options $options, Version $version ): PostType {
		return new PostType( $options, $version );
	}

	protected function create_templates( string $post_type, Options $options, Version $version ): Templates {
		return new Templates( $post_type, $options, $version );
	}

	protected function create_front_page( string $post_type, Templates $templates ): FrontPage {
		return new FrontPage( $post_type, $templates );
	}

	protected function create_live_preview( string $post_type, AuthStateManager $auth_state_manager, Version $version, Dependencies $dependencies ): LivePreview {
		return new LivePreview( $post_type, $auth_state_manager, $version, $dependencies );
	}

	protected function create_cron( Dependencies $dependencies ): Cron {
		return new Cron( $dependencies );
	}

	public function get_version(): Version {
		return $this->version;
	}

	public function get_permissions(): Permissions {
		return $this->permissions;
	}

	public function get_post_type(): PostType {
		$this->boot();
		return $this->post_type;
	}

	public function get_templates(): Templates {
		$this->boot();
		return $this->templates;
	}

	public function get_front_page(): FrontPage {
		$this->boot();
		return $this->front_page;
	}

	public function get_post_api(): PostAPI {
		$this->boot();
		if ( ! isset( $this->post_api ) ) {
			$uploads = new LazyUploads(
				function (): Uploads {
					return $this->resolve_uploads();
				}
			);

			$this->post_api = new PostAPI( $this->shorthand, $this->get_options(), $this->get_permissions(), $this->get_post_type()->post_type, $this->get_auth_state_manager(), new StoryContentTransformer(), new BundleStore( $uploads ), new StoryTextExtractor(), $this->get_story_cover() );
		}
		return $this->post_api;
	}

	/**
	 * The uploads directory for this request, from the `theshed_uploads` filter.
	 *
	 * Called once, by `LazyUploads`, on the first file operation of the
	 * request. Every file operation runs after `init`, so a call before it is
	 * reported: a sidecar that adds its filter later would be missed.
	 *
	 * A filter value that is not an `Uploads` is reported and replaced by
	 * `WpUploads`. Ignoring it without a word would hide a broken sidecar.
	 *
	 * See `docs/services/file-system.md`, section "Decision: resolve uploads
	 * on first use".
	 */
	private function resolve_uploads(): Uploads {
		if ( ! did_action( 'init' ) ) {
			/* Not translated: translations load at `init`, and translating earlier raises its own notice. */
			_doing_it_wrong(
				__METHOD__,
				'The uploads directory was chosen before init, so a theshed_uploads filter added after this point is missed.',
				'1.0.12'
			);
		}

		$default_uploads = new WpUploads();

		/**
		 * Filters the uploads directory the story publish pipeline writes through.
		 *
		 * A sidecar plugin returns a decorator to redirect, mirror, or annotate every
		 * write, read and delete. The five methods of the interface are the whole
		 * surface: nothing else in the plugin touches uploads.
		 *
		 * Applied once per request, on the first file operation. Add the filter
		 * before `init`.
		 *
		 * @param \Shorthand\Services\Files\Uploads $uploads The default implementation.
		 */
		$uploads = apply_filters( 'theshed_uploads', $default_uploads );

		if ( ! ( $uploads instanceof Uploads ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html__( 'The theshed_uploads filter returned a value that is not an Uploads, so it is ignored and the default uploads directory is used.', 'the-shorthand-editor' ),
				'1.0.12'
			);

			$uploads = $default_uploads;
		}

		return $uploads;
	}

	public function get_story_cover(): StoryCover {
		$this->boot();
		if ( ! isset( $this->story_cover ) ) {
			$this->story_cover = new StoryCover( $this->get_shorthand() );
		}
		return $this->story_cover;
	}

	public function get_admin(): AdminController {
		$this->boot();
		if ( ! isset( $this->admin ) ) {
			$this->admin = new AdminController(
				$this->get_options(),
				$this->get_shorthand(),
				$this->get_cron(),
				$this->get_post_api(),
				$this->get_permissions(),
				$this->version,
				$this->get_post_type()->post_type,
				$this->get_auth_state_manager(),
				$this->get_story_cover(),
				$this->get_title_sync()
			);
			$this->admin->init();
		}
		return $this->admin;
	}

	public function get_options(): Options {
		$this->boot();
		return $this->options;
	}

	public function get_shorthand(): Shorthand {
		$this->boot();
		return $this->shorthand;
	}

	public function get_token_manager(): TokenManager {
		$this->boot();
		return $this->token_manager;
	}

	public function get_auth_state_manager(): AuthStateManager {
		$this->boot();
		return $this->auth_state_manager;
	}

	public function get_cron(): Cron {
		$this->boot();
		return $this->cron;
	}

	public function get_live_preview(): LivePreview {
		$this->boot();
		return $this->live_preview;
	}

	public function get_title_sync(): StoryTitleSync {
		$this->boot();
		return $this->title_sync;
	}
}
