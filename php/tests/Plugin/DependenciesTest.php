<?php

declare(strict_types=1);

namespace Shorthand\Tests\Plugin;

use Shorthand\Admin\AdminController;
use Shorthand\Core\Version;
use Shorthand\Plugin\Dependencies;
use Shorthand\Plugin\FrontPage;
use Shorthand\Plugin\PostType;
use Shorthand\Plugin\Templates;
use Shorthand\Services\AuthStateManager;
use Shorthand\Services\BundleCleanup;
use Shorthand\Services\Cron;
use Shorthand\Services\Options;
use Shorthand\Services\Permissions;
use Shorthand\Services\Files\Uploads;
use Shorthand\Services\Files\WpUploads;
use Shorthand\Services\PostAPI;
use Shorthand\Services\Shorthand;
use Shorthand\Services\ShorthandApiClient;
use Shorthand\Services\TokenManager;
use Shorthand\Services\WordPressContextProvider;
use Shorthand\Tests\Support\FakeUploads;
use Shorthand\Tests\WordPressTestCase;

final class DependenciesTest extends WordPressTestCase {

	public function test_constructor_does_not_boot_services(): void {
		$dependencies = new TestDependencies();

		$this->assertSame( 0, $dependencies->options_created );
		$this->assertSame( 0, $dependencies->token_manager_created );
		$this->assertSame( 0, $dependencies->post_type_created );
		$this->assertSame( 0, $dependencies->templates_created );
		$this->assertSame( 0, $dependencies->front_page_created );
		$this->assertSame( 0, $dependencies->cron_created );
	}

	public function test_boot_initialises_each_service_once(): void {
		$dependencies = new TestDependencies();

		$dependencies->boot();
		$dependencies->boot();

		$this->assertSame( 1, $dependencies->options_created );
		$this->assertSame( 1, $dependencies->token_manager_created );
		$this->assertSame( 1, $dependencies->post_type_created );
		$this->assertSame( 1, $dependencies->templates_created );
		$this->assertSame( 1, $dependencies->front_page_created );
		$this->assertSame( 1, $dependencies->cron_created );
		$this->assertTrue( $dependencies->test_options->init_called );
		$this->assertTrue( $dependencies->test_token_manager->init_called );
		$this->assertTrue( $dependencies->test_post_type->init_called );
		$this->assertTrue( $dependencies->test_templates->init_called );
		$this->assertTrue( $dependencies->test_front_page->init_called );
		$this->assertTrue( $dependencies->test_cron->init_called );
	}

	/**
	 * A permanent delete also runs from wp-cron, REST and WP-CLI, where no
	 * admin code loads, so the story files are removed from every request.
	 */
	public function test_boot_registers_the_bundle_cleanup_outside_wp_admin(): void {
		$this->assertFalse( is_admin() );

		( new TestDependencies() )->boot();

		$callbacks = \tests_wp_hook_callbacks( 'before_delete_post' );

		$this->assertCount( 1, $callbacks );
		$this->assertInstanceOf( BundleCleanup::class, $callbacks[0]['callback'][0] );
		$this->assertSame( 2, $callbacks[0]['accepted_args'] );
	}

	/**
	 * In an admin request `PostAPI` is built at `plugins_loaded`, before a
	 * sidecar may have added its filter, so building it applies none.
	 */
	public function test_get_post_api_does_not_apply_the_uploads_filter(): void {
		( new TestDependencies() )->get_post_api();

		$this->assertSame( array(), \tests_wp_get_filter_args( 'theshed_uploads' ) );
	}

	/**
	 * The bug this guards: a filter added after `PostAPI` was built went
	 * unused, and the delete reached the local folder only.
	 */
	public function test_a_filter_added_after_get_post_api_is_used_by_the_first_file_operation(): void {
		do_action( 'init' );

		$post_api  = ( new TestDependencies() )->get_post_api();
		$decorator = new FakeUploads();

		add_filter(
			'theshed_uploads',
			static function () use ( $decorator ): Uploads {
				return $decorator;
			}
		);

		\tests_wp_set_post_meta(
			7,
			'story_manifest',
			array(
				'article.html' => array(
					'size' => 1,
					'crc'  => 1,
				),
			)
		);

		$post_api->delete_story_bundle( 7, 'aBc123' );

		$this->assertSame( 1, $decorator->deletes() );
	}

	public function test_the_first_file_operation_uses_a_theshed_uploads_filter_result(): void {
		do_action( 'init' );

		$decorator = new FakeUploads();

		add_filter(
			'theshed_uploads',
			static function () use ( $decorator ): Uploads {
				return $decorator;
			}
		);

		$this->assertSame( $decorator, $this->resolved( ( new TestDependencies() )->get_post_api() ) );
		$this->assertSame( array(), \tests_wp_doing_it_wrong() );
	}

	/**
	 * A silent fallback would hide a broken sidecar, so it is reported.
	 */
	public function test_a_filter_value_that_is_not_an_uploads_falls_back_to_wp_uploads_and_is_reported(): void {
		do_action( 'init' );

		add_filter(
			'theshed_uploads',
			static function () {
				return 'not an uploads implementation';
			}
		);

		$this->assertInstanceOf( WpUploads::class, $this->resolved( ( new TestDependencies() )->get_post_api() ) );
		$this->assertCount( 1, \tests_wp_doing_it_wrong() );
	}

	/**
	 * A sidecar may add its filter at any time before `init`, so choosing the
	 * store earlier may miss it.
	 */
	public function test_choosing_the_store_before_init_is_reported(): void {
		$this->resolved( ( new TestDependencies() )->get_post_api() );

		$this->assertCount( 1, \tests_wp_doing_it_wrong() );
	}

	public function test_choosing_the_store_after_init_is_not_reported(): void {
		do_action( 'init' );

		$this->resolved( ( new TestDependencies() )->get_post_api() );

		$this->assertSame( array(), \tests_wp_doing_it_wrong() );
	}

	/**
	 * Runs one file operation through the store `PostAPI` holds, and answers
	 * the store it resolved to.
	 *
	 * @param \Shorthand\Services\PostAPI $post_api Instance to read.
	 */
	private function resolved( PostAPI $post_api ): Uploads {
		$bundles = $this->getPrivateProperty( $post_api, 'bundles' );
		$uploads = $this->getPrivateProperty( $bundles, 'uploads' );

		$uploads->key( '/var/www/html/wp-content/uploads/probe' );

		return $this->getPrivateProperty( $uploads, 'uploads' );
	}
}

final class TestDependencies extends Dependencies {
	public $options_created       = 0;
	public $token_manager_created = 0;
	public $post_type_created     = 0;
	public $templates_created     = 0;
	public $front_page_created    = 0;
	public $cron_created          = 0;

	public $test_options;
	public $test_token_manager;
	public $test_post_type;
	public $test_templates;
	public $test_front_page;
	public $test_cron;

	public function __construct() {
		parent::__construct( new Version(), new Permissions() );
	}

	protected function create_options( Version $version ): Options {
		++$this->options_created;
		$this->test_options = new TestOptions();
		return $this->test_options;
	}

	protected function create_shorthand( Options $options, Version $version, ShorthandApiClient $api_client, WordPressContextProvider $context_provider ): Shorthand {
		return new TestShorthand();
	}

	protected function create_token_manager( Options $options, Shorthand $shorthand, AuthStateManager $auth_state_manager ): TokenManager {
		++$this->token_manager_created;
		$this->test_token_manager = new TestTokenManager();
		return $this->test_token_manager;
	}

	protected function create_post_type( Options $options, Version $version ): PostType {
		++$this->post_type_created;
		$this->test_post_type = new TestPostType();
		return $this->test_post_type;
	}

	protected function create_templates( string $post_type, Options $options, Version $version ): Templates {
		++$this->templates_created;
		$this->test_templates = new TestTemplates();
		return $this->test_templates;
	}

	protected function create_front_page( string $post_type, Templates $templates ): FrontPage {
		++$this->front_page_created;
		$this->test_front_page = new TestFrontPage();
		return $this->test_front_page;
	}

	protected function create_cron( Dependencies $dependencies ): Cron {
		++$this->cron_created;
		$this->test_cron = new TestCron();
		return $this->test_cron;
	}
}

final class TestOptions extends Options {
	public $init_called = false;

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}

	public function get_permalink(): string {
		return 'tse_story';
	}
}

final class TestShorthand extends Shorthand {
	public function __construct() {}
}

final class TestTokenManager extends TokenManager {
	public $init_called = false;

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}
}

final class TestPostType extends PostType {
	public $init_called = false;
	public $post_type   = 'tse_story';

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}
}

final class TestTemplates extends Templates {
	public $init_called = false;

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}
}

final class TestFrontPage extends FrontPage {
	public $init_called = false;

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}
}

final class TestCron extends Cron {
	public $init_called = false;

	public function __construct() {}

	public function init() {
		$this->init_called = true;
	}
}
