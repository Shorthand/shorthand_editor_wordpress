<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1024 * 1024 );
}

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * Bare post object; carries the fields the plugin reads.
	 */
	class WP_Post {
		/**
		 * @var int
		 */
		public $ID = 0;
		/**
		 * @var string
		 */
		public $post_type = 'post';
		/**
		 * @var string
		 */
		public $post_status = 'draft';

		/**
		 * @param array<string, mixed> $fields
		 */
		public function __construct( array $fields = array() ) {
			foreach ( $fields as $name => $value ) {
				$this->$name = $value;
			}
		}
	}
}

if ( ! defined( 'THESHED_PLUGIN_FILE' ) ) {
	define( 'THESHED_PLUGIN_FILE', '/var/www/html/wp-content/plugins/the-shorthand-editor/the-shorthand-editor.php' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/**
		 * @var array<string, array<int, string>>
		 */
		public $errors = array();

		/**
		 * @var array<string, mixed>
		 */
		public $error_data = array();

		/**
		 * @param mixed $data
		 */
		public function __construct( string $code = '', string $message = '', $data = null ) {
			if ( $code !== '' ) {
				$this->errors[ $code ] = array( $message );
				if ( null !== $data ) {
					$this->error_data[ $code ] = $data;
				}
			}
		}

		/**
		 * Copies every code and message from another error.
		 *
		 * @param WP_Error $error Error to copy from.
		 */
		public function merge_from( WP_Error $error ): void {
			foreach ( $error->errors as $code => $messages ) {
				foreach ( $messages as $message ) {
					$this->add( (string) $code, $message );
				}
			}
		}

		/**
		 * @return string[]
		 */
		public function get_error_codes(): array {
			return array_keys( $this->errors );
		}

		public function get_error_code(): string {
			foreach ( $this->errors as $code => $_messages ) {
				return (string) $code;
			}
			return '';
		}

		public function get_error_message( string $code = '' ): string {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}

			if ( $code === '' || empty( $this->errors[ $code ] ) ) {
				return '';
			}

			return $this->errors[ $code ][0];
		}

		/**
		 * @return mixed
		 */
		public function get_error_data( string $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}

			return $this->error_data[ $code ] ?? null;
		}

		/**
		 * @param mixed $data
		 */
		public function add( string $code, string $message, $data = null ): void {
			if ( ! isset( $this->errors[ $code ] ) ) {
				$this->errors[ $code ] = array();
			}

			$this->errors[ $code ][] = $message;

			if ( null !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}
	}
}

/**
 * Reset the small slice of WordPress state used by the unit tests.
 */
function tests_wp_reset_state(): void {
	unset( $GLOBALS['post'] );

	$GLOBALS['tests_wp_state'] = array(
		'options'              => array(),
		'filter_args'          => array(),
		'transients'           => array(),
		'transient_ttls'       => array(),
		'site_transients'      => array(),
		'settings_errors'      => array(),
		'settings_sections'    => array(),
		'settings_fields'      => array(),
		'remote_requests'      => array(),
		'remote_get_response'  => array(
			'response' => array(
				'code' => 200,
			),
			'body'     => '',
		),
		'enqueued_scripts'     => array(),
		'registered_scripts'   => array(),
		'inline_scripts'       => array(),
		'enqueued_styles'      => array(),
		'registered_styles'    => array(),
		'inline_styles'        => array(),
		'environment_type'     => 'production',
		'bloginfo'             => array( 'name' => 'Example Site' ),
		'posts_queries'        => array(),
		'posts_query_result'   => array(),
		'inserted_posts'       => array(),
		'insert_post_result'   => 0,
		'stub_posts'           => array(),
		'updated_post_meta'    => array(),
		'updated_posts'        => array(),
		'update_post_observer' => null,
		'post_fields'          => array(),
		'post_meta'            => array(),
		'post_meta_reads'      => array(),
		'is_block_theme'       => false,
		'template_calls'       => array(),
		'password_required'    => false,
		'rewrite_flushes'      => 0,
		'post_types'           => array(),
		'registered_post_meta' => array(),
		'deleted_post_meta'    => array(),
		'deleted_files'        => array(),
		'downloads'            => array(),
		'download_result'      => '/tmp/cover.tmp',
		'sideloads'            => array(),
		'sideload_result'      => null,
		'next_attachment_id'   => 501,
		'deleted_attachments'  => array(),
		'json_responses'       => array(),
		'upload_dir'           => array(
			'basedir' => '/var/www/html/wp-content/uploads',
			'baseurl' => 'https://example.test/wp-content/uploads',
		),
		'temp_dir'             => sys_get_temp_dir() . '/',
		'temp_writable'        => true,
		'copy_error'           => null,
		'copy_failure'         => false,
		'delete_failure'       => false,
		'filesystem_available' => true,
		'credential_requests'  => 0,
		'is_admin'             => false,
		'doing_it_wrong'       => array(),
		'wp_rand_calls'        => 0,
		'status_headers'       => array(),
		'nocache_calls'        => 0,
		'current_user_can'     => true,
		'verify_nonce'         => true,
		'safe_redirects'       => array(),
		'hooks'                => array(),
		'is_preview'           => false,
		'is_front_page'        => false,
		'singular_post_type'   => null,
		'post_type_by_id'      => array(),
		'located_templates'    => array(),
		'queried_object_id'    => 0,
		'have_posts'           => 0,
		'actions_done'         => array(),
	);
	$GLOBALS['wp_version']   = '6.0';

	/* `WP_Filesystem` is booted once per request, and one test is one request. */
	if ( isset( $GLOBALS['wp_filesystem'] ) && is_a( $GLOBALS['wp_filesystem'], 'WP_Filesystem_Base' ) ) {
		$GLOBALS['wp_filesystem']->errors = new WP_Error();
	}
}

tests_wp_reset_state();

/**
 * @param mixed $response
 */
function tests_wp_set_remote_response( $response ): void {
	$GLOBALS['tests_wp_state']['remote_get_response'] = $response;
}

/**
 * @param mixed $value
 */
function tests_wp_set_option( string $name, $value ): void {
	$GLOBALS['tests_wp_state']['options'][ $name ] = $value;
}

/**
 * @param mixed $value
 */
function tests_wp_set_transient( string $name, $value, int $ttl = 0 ): void {
	$GLOBALS['tests_wp_state']['transients'][ $name ]     = $value;
	$GLOBALS['tests_wp_state']['transient_ttls'][ $name ] = $ttl;
}

/**
 * @return mixed
 */
function tests_wp_get_transient( string $name ) {
	return $GLOBALS['tests_wp_state']['transients'][ $name ] ?? false;
}

function tests_wp_get_transient_ttl( string $name ): ?int {
	return $GLOBALS['tests_wp_state']['transient_ttls'][ $name ] ?? null;
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_remote_requests(): array {
	return $GLOBALS['tests_wp_state']['remote_requests'];
}

/**
 * @return array<int, array<string, string>>
 */
/**
 * @return array<int, array{function: string, message: string, version: string}>
 */
function tests_wp_doing_it_wrong(): array {
	return $GLOBALS['tests_wp_state']['doing_it_wrong'];
}

function _doing_it_wrong( string $function_name, string $message, string $version ): void {
	$GLOBALS['tests_wp_state']['doing_it_wrong'][] = array(
		'function' => $function_name,
		'message'  => $message,
		'version'  => $version,
	);
}

function tests_wp_settings_errors(): array {
	return $GLOBALS['tests_wp_state']['settings_errors'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_enqueued_scripts(): array {
	return $GLOBALS['tests_wp_state']['enqueued_scripts'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_registered_scripts(): array {
	return $GLOBALS['tests_wp_state']['registered_scripts'];
}

/**
 * @return array<int, array<string, string>>
 */
function tests_wp_inline_scripts(): array {
	return $GLOBALS['tests_wp_state']['inline_scripts'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_enqueued_styles(): array {
	return $GLOBALS['tests_wp_state']['enqueued_styles'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_registered_styles(): array {
	return $GLOBALS['tests_wp_state']['registered_styles'];
}

/**
 * @return array<int, array<string, string>>
 */
function tests_wp_inline_styles(): array {
	return $GLOBALS['tests_wp_state']['inline_styles'];
}

function add_action( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	tests_wp_record_hook( $hook_name, $callback, $priority, $accepted_args );
}

function add_filter( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	tests_wp_record_hook( $hook_name, $callback, $priority, $accepted_args );
}

/**
 * @param callable|array<int, mixed> $callback
 */
function tests_wp_record_hook( string $hook_name, $callback, int $priority, int $accepted_args ): void {
	$GLOBALS['tests_wp_state']['hooks'][ $hook_name ][] = array(
		'callback'      => $callback,
		'priority'      => $priority,
		'accepted_args' => $accepted_args,
	);
}

/**
 * Registrations against a hook, in registration order. Each entry holds the
 * callback, its priority and its accepted argument count.
 *
 * @return array<int, array<string, mixed>>
 */
function tests_wp_hook_callbacks( string $hook_name ): array {
	return $GLOBALS['tests_wp_state']['hooks'][ $hook_name ] ?? array();
}

function remove_filter( string $hook_name, $callback, int $priority = 10 ): void {}

function register_activation_hook( string $file, $callback ): void {}

function register_deactivation_hook( string $file, $callback ): void {}

function register_setting( string $option_group, string $option_name, array $args = array() ): bool {
	return true;
}

function is_admin(): bool {
	return $GLOBALS['tests_wp_state']['is_admin'];
}

/**
 * Makes the request an admin page, as `is_admin()` reports it.
 *
 * @param bool $admin Whether the request is an admin page.
 */
function tests_wp_set_admin( bool $admin = true ): void {
	$GLOBALS['tests_wp_state']['is_admin'] = $admin;
}

function wp_doing_ajax(): bool {
	return false;
}

function wp_doing_cron(): bool {
	return false;
}

function flush_rewrite_rules(): void {
	++$GLOBALS['tests_wp_state']['rewrite_flushes'];
}

function tests_wp_rewrite_flushes(): int {
	return $GLOBALS['tests_wp_state']['rewrite_flushes'];
}

function post_type_exists( string $post_type ): bool {
	return isset( $GLOBALS['tests_wp_state']['post_types'][ $post_type ] );
}

function tests_wp_register_post_type( string $post_type ): void {
	$GLOBALS['tests_wp_state']['post_types'][ $post_type ] = true;
}

function wp_allowed_protocols(): array {
	return array( 'http', 'https' );
}

function plugin_basename( string $file ): string {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function plugin_dir_path( string $file ): string {
	return trailingslashit( dirname( $file ) );
}

function plugins_url( string $path = '', string $plugin = '' ): string {
	$base_url = 'https://example.test/wp-content/plugins/' . basename( dirname( $plugin ) );
	if ( $path === '' ) {
		return $base_url;
	}

	return $base_url . '/' . ltrim( $path, '/' );
}

function wp_get_environment_type(): string {
	return $GLOBALS['tests_wp_state']['environment_type'];
}

function delete_transient( string $transient ): bool {
	unset( $GLOBALS['tests_wp_state']['transients'][ $transient ] );
	unset( $GLOBALS['tests_wp_state']['transient_ttls'][ $transient ] );
	return true;
}

/**
 * @return mixed
 */
function get_transient( string $transient ) {
	return $GLOBALS['tests_wp_state']['transients'][ $transient ] ?? false;
}

/**
 * @param mixed $value
 */
function set_transient( string $transient, $value, int $expiration ): bool {
	$GLOBALS['tests_wp_state']['transients'][ $transient ]     = $value;
	$GLOBALS['tests_wp_state']['transient_ttls'][ $transient ] = $expiration;
	return true;
}

/**
 * @return array<string, mixed>|WP_Error
 */
function wp_remote_get( string $url, array $args = array() ) {
	$GLOBALS['tests_wp_state']['remote_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);

	return $GLOBALS['tests_wp_state']['remote_get_response'];
}

/**
 * @return array<string, mixed>|WP_Error
 */
function wp_remote_request( string $url, array $args = array() ) {
	$GLOBALS['tests_wp_state']['remote_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);

	return $GLOBALS['tests_wp_state']['remote_get_response'];
}

/**
 * @param mixed $thing
 */
function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

/**
 * @param array<string, mixed> $response
 */
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) ( $response['response']['code'] ?? 0 );
}

/**
 * @param array<string, mixed> $response
 */
function wp_remote_retrieve_body( array $response ): string {
	return (string) ( $response['body'] ?? '' );
}

/**
 * @param array<string, mixed> $response
 * @return string
 */
function wp_remote_retrieve_header( array $response, string $name ): string {
	foreach ( $response['headers'] ?? array() as $header => $value ) {
		if ( strtolower( (string) $header ) === strtolower( $name ) ) {
			return (string) $value;
		}
	}

	return '';
}

/**
 * @return string|false
 */
function get_post_status( int $post_id ) {
	$post = get_post( $post_id );

	if ( null === $post ) {
		return false;
	}

	return $post->post_status ?? 'draft';
}

function current_user_can( string $capability, ...$args ): bool {
	return (bool) $GLOBALS['tests_wp_state']['current_user_can'];
}

function tests_wp_set_current_user_can( bool $can ): void {
	$GLOBALS['tests_wp_state']['current_user_can'] = $can;
}

/**
 * @param mixed $nonce
 */
function wp_verify_nonce( $nonce, string $action = '' ): bool {
	return (bool) $GLOBALS['tests_wp_state']['verify_nonce'];
}

function tests_wp_set_verify_nonce( bool $valid ): void {
	$GLOBALS['tests_wp_state']['verify_nonce'] = $valid;
}

function wp_create_nonce( string $action = '' ): string {
	return 'test-nonce';
}

function wp_safe_redirect( string $location, int $status = 302 ): bool {
	$GLOBALS['tests_wp_state']['safe_redirects'][] = array(
		'location' => $location,
		'status'   => $status,
	);
	return true;
}

/**
 * @return array<int, array{location: string, status: int}>
 */
function tests_wp_safe_redirects(): array {
	return $GLOBALS['tests_wp_state']['safe_redirects'];
}

function esc_url( string $url ): string {
	return $url;
}

function status_header( int $code ): void {
	$GLOBALS['tests_wp_state']['status_headers'][] = $code;
}

/**
 * @return int[]
 */
function tests_wp_status_headers(): array {
	return $GLOBALS['tests_wp_state']['status_headers'];
}

function nocache_headers(): void {
	$GLOBALS['tests_wp_state']['nocache_calls']++;
}

function tests_wp_nocache_calls(): int {
	return $GLOBALS['tests_wp_state']['nocache_calls'];
}

function wp_get_current_user(): object {
	return (object) array( 'ID' => 1 );
}

function __( string $text, string $domain = '' ): string {
	return $text;
}

/**
 * @param mixed $message
 */
function add_settings_error( string $setting, string $code, $message ): void {
	$GLOBALS['tests_wp_state']['settings_errors'][] = array(
		'setting' => $setting,
		'code'    => $code,
		'message' => (string) $message,
	);
}

/**
 * @param callable|null        $callback
 * @param array<string, mixed> $args
 */
function add_settings_section( string $id, string $title, $callback, string $page, array $args = array() ): void {
	$GLOBALS['tests_wp_state']['settings_sections'][] = array(
		'id'    => $id,
		'title' => $title,
		'page'  => $page,
	);
}

/**
 * @param callable|null        $callback
 * @param array<string, mixed> $args
 */
function add_settings_field( string $id, string $title, $callback, string $page, string $section = 'default', array $args = array() ): void {
	$GLOBALS['tests_wp_state']['settings_fields'][] = array(
		'id'      => $id,
		'title'   => $title,
		'page'    => $page,
		'section' => $section,
		'args'    => $args,
	);
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_get_settings_sections(): array {
	return $GLOBALS['tests_wp_state']['settings_sections'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_get_settings_fields(): array {
	return $GLOBALS['tests_wp_state']['settings_fields'];
}

/**
 * @return mixed
 */
function get_option( string $option, $default = false ) {
	return $GLOBALS['tests_wp_state']['options'][ $option ] ?? $default;
}

/**
 * @param mixed $value
 */
function update_option( string $option, $value ): bool {
	$GLOBALS['tests_wp_state']['options'][ $option ] = $value;
	return true;
}

/**
 * @param mixed $value
 * @param mixed $deprecated
 */
function add_option( string $option, $value = '', $deprecated = '', bool $autoload = true ): bool {
	if ( isset( $GLOBALS['tests_wp_state']['options'][ $option ] ) ) {
		return false;
	}

	$GLOBALS['tests_wp_state']['options'][ $option ] = $value;
	return true;
}

function delete_option( string $option ): bool {
	unset( $GLOBALS['tests_wp_state']['options'][ $option ] );
	return true;
}

/**
 * @param mixed $meta_value
 */
function delete_metadata( string $meta_type, int $object_id, string $meta_key, $meta_value = '', bool $delete_all = false ): bool {
	return true;
}

/**
 * @param array<int, string> $deps
 * @param mixed $ver
 * @param mixed $args
 */
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), $ver = false, $args = false ): void {
	$GLOBALS['tests_wp_state']['enqueued_scripts'][] = array(
		'handle' => $handle,
		'src'    => $src,
		'deps'   => $deps,
		'ver'    => $ver,
		'args'   => $args,
	);
}

/**
 * @param array<int, string> $deps
 * @param mixed $ver
 * @param mixed $args
 */
function wp_register_script( string $handle, $src = '', array $deps = array(), $ver = false, $args = false ): void {
	$GLOBALS['tests_wp_state']['registered_scripts'][] = array(
		'handle' => $handle,
		'src'    => false === $src ? '' : (string) $src,
		'deps'   => $deps,
		'ver'    => $ver,
		'args'   => $args,
	);
}

function wp_add_inline_script( string $handle, string $data ): bool {
	$GLOBALS['tests_wp_state']['inline_scripts'][] = array(
		'handle' => $handle,
		'data'   => $data,
	);
	return true;
}

/**
 * @param array<int, string> $deps
 * @param mixed $ver
 */
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), $ver = false, string $media = 'all' ): void {
	$GLOBALS['tests_wp_state']['enqueued_styles'][] = array(
		'handle' => $handle,
		'src'    => $src,
		'deps'   => $deps,
		'ver'    => $ver,
		'media'  => $media,
	);
}

/**
 * @param array<int, string> $deps
 * @param mixed $ver
 */
function wp_register_style( string $handle, $src = '', array $deps = array(), $ver = false, string $media = 'all' ): void {
	$GLOBALS['tests_wp_state']['registered_styles'][] = array(
		'handle' => $handle,
		'src'    => false === $src ? '' : (string) $src,
		'deps'   => $deps,
		'ver'    => $ver,
		'media'  => $media,
	);
}

function wp_add_inline_style( string $handle, string $data ): bool {
	$GLOBALS['tests_wp_state']['inline_styles'][] = array(
		'handle' => $handle,
		'data'   => $data,
	);
	return true;
}

/**
 * @param mixed $value
 * @param int   $flags json_encode flags, honoured as in core.
 */
function wp_json_encode( $value, $flags = 0 ): string {
	return (string) json_encode( $value, $flags );
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function wp_kses_no_null( string $value ): string {
	return str_replace( "\0", '', $value );
}

function get_bloginfo( string $show = '' ): string {
	return $GLOBALS['tests_wp_state']['bloginfo'][ $show ] ?? 'Example Site';
}

/**
 * Mirrors the core mapping for ENT_QUOTES; other quote styles are unused here.
 *
 * @param int $quote_style
 */
function wp_specialchars_decode( string $text, $quote_style = ENT_NOQUOTES ): string {
	$others = array(
		'&lt;'   => '<',
		'&gt;'   => '>',
		'&amp;'  => '&',
	);

	if ( ENT_QUOTES === $quote_style ) {
		$others['&#039;'] = "'";
		$others['&#39;']  = "'";
		$others['&quot;'] = '"';
	}

	return strtr( $text, $others );
}

function get_site_url(): string {
	return 'https://example.test';
}

/**
 * @return mixed
 */
function get_site_transient( string $transient ) {
	return $GLOBALS['tests_wp_state']['site_transients'][ $transient ] ?? false;
}

/**
 * @param mixed $value
 */
function set_site_transient( string $transient, $value, int $expiration = 0 ): bool {
	$GLOBALS['tests_wp_state']['site_transients'][ $transient ] = $value;
	return true;
}

function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

function self_admin_url( string $path = '' ): string {
	return admin_url( $path );
}

function get_rest_url(): string {
	return 'https://example.test/wp-json';
}

function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}

/**
 * Minimal stand-in for WordPress's `add_query_arg()`, supporting only the
 * `add_query_arg( array $args, string $url )` call form used in this
 * codebase (not the 3-arg `key, value, url` form).
 *
 * @param array<string, mixed> $args
 */
function add_query_arg( array $args, string $url ): string {
	if ( empty( $args ) ) {
		return $url;
	}

	$pairs = array();
	foreach ( $args as $key => $value ) {
		$pairs[] = $key . '=' . $value;
	}

	$separator = false === strpos( $url, '?' ) ? '?' : '&';

	return $url . $separator . implode( '&', $pairs );
}

/**
 * @param mixed $value
 */
function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_key( string $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $value ) ?? '' );
}

/**
 * @param mixed $value
 * @return mixed
 */
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function sanitize_textarea_field( string $value ): string {
	return trim( wp_strip_all_tags( $value ) );
}

function wp_strip_all_tags( string $value, bool $remove_breaks = false ): string {
	$stripped = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $value );
	$value    = strip_tags( is_string( $stripped ) ? $stripped : $value );

	if ( $remove_breaks ) {
		$collapsed = preg_replace( '/[\r\n\t ]+/', ' ', $value );
		$value     = is_string( $collapsed ) ? $collapsed : $value;
	}

	return trim( $value );
}

/**
 * @return array<int, mixed>
 */
function tests_wp_posts_queries(): array {
	return $GLOBALS['tests_wp_state']['posts_queries'];
}

/**
 * @param array<int, mixed> $result
 */
function tests_wp_set_posts_query_result( array $result ): void {
	$GLOBALS['tests_wp_state']['posts_query_result'] = $result;
}

/**
 * @param array<string, mixed> $args
 * @return array<int, mixed>
 */
function get_posts( array $args = array() ): array {
	$GLOBALS['tests_wp_state']['posts_queries'][] = $args;
	return $GLOBALS['tests_wp_state']['posts_query_result'];
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_inserted_posts(): array {
	return $GLOBALS['tests_wp_state']['inserted_posts'];
}

/**
 * @param mixed $result
 */
function tests_wp_set_insert_post_result( $result ): void {
	$GLOBALS['tests_wp_state']['insert_post_result'] = $result;
}

/**
 * @param array<string, mixed> $postarr
 * @param mixed                $wp_error
 * @return mixed
 */
function wp_insert_post( array $postarr, $wp_error = false ) {
	$GLOBALS['tests_wp_state']['inserted_posts'][] = $postarr;
	return $GLOBALS['tests_wp_state']['insert_post_result'];
}

/**
 * @param mixed $post
 */
function tests_wp_set_post( int $post_id, $post ): void {
	$GLOBALS['tests_wp_state']['stub_posts'][ $post_id ] = $post;
}

/**
 * Without an ID, returns the global post, as core does.
 *
 * @return mixed
 */
function get_post( ?int $post_id = null ) {
	if ( null === $post_id ) {
		return $GLOBALS['post'] ?? null;
	}

	return $GLOBALS['tests_wp_state']['stub_posts'][ $post_id ] ?? null;
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_updated_post_meta(): array {
	return $GLOBALS['tests_wp_state']['updated_post_meta'];
}

/**
 * As in core, a non-empty `$prev_value` makes the write conditional on an
 * existing key: `update_post_meta` fires first, then the value is compared
 * with `$prev_value` as serialized, and the write is skipped on a mismatch. A
 * missing key is added with no compare.
 *
 * @param int    $post_id    Post to write to.
 * @param string $meta_key   Key to write.
 * @param mixed  $meta_value Value to write.
 * @param mixed  $prev_value Value the stored one must equal, or empty for no compare.
 * @return bool False when the compare fails.
 */
function update_post_meta( int $post_id, string $meta_key, $meta_value, $prev_value = '' ): bool {
	if ( metadata_exists( 'post', $post_id, $meta_key ) ) {
		do_action( 'update_post_meta', 0, $post_id, $meta_key, $meta_value );

		if ( ! empty( $prev_value )
			&& serialize( $GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ] ) !== serialize( $prev_value ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		) {
			return false;
		}
	}

	$GLOBALS['tests_wp_state']['updated_post_meta'][] = array(
		'post_id'    => $post_id,
		'meta_key'   => $meta_key,
		'meta_value' => $meta_value,
	);
	$GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ] = is_string( $meta_value )
		? stripslashes( $meta_value )
		: $meta_value;

	/* Core fires `added_post_meta` for a new key instead; one hook is enough here. */
	do_action( 'updated_post_meta', 0, $post_id, $meta_key, $meta_value );

	return true;
}

function tests_wp_set_post_field( int $post_id, string $field, string $value ): void {
	$GLOBALS['tests_wp_state']['post_fields'][ $post_id ][ $field ] = $value;
}

/**
 * @param mixed $post
 * @return mixed
 */
function get_post_field( string $field, $post = 0, string $context = 'display' ) {
	$post_id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return $GLOBALS['tests_wp_state']['post_fields'][ $post_id ][ $field ] ?? '';
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_updated_posts(): array {
	return $GLOBALS['tests_wp_state']['updated_posts'];
}

/**
 * Observes wp_update_post() from inside the call, so a test can assert on
 * state that only holds for its duration.
 */
function tests_wp_set_update_post_observer( callable $observer ): void {
	$GLOBALS['tests_wp_state']['update_post_observer'] = $observer;
}

/**
 * @param array<string, mixed> $postarr
 * @return int|WP_Error
 */
function wp_update_post( array $postarr = array(), bool $wp_error = false ) {
	$GLOBALS['tests_wp_state']['updated_posts'][] = $postarr;

	$observer = $GLOBALS['tests_wp_state']['update_post_observer'] ?? null;
	if ( is_callable( $observer ) ) {
		$observer( $postarr );
	}

	$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;

	foreach ( array( 'post_content', 'post_excerpt', 'post_title' ) as $field ) {
		if ( isset( $postarr[ $field ] ) ) {
			$GLOBALS['tests_wp_state']['post_fields'][ $post_id ][ $field ] = stripslashes( (string) $postarr[ $field ] );
		}
	}

	return $post_id;
}

/**
 * @param mixed $value
 * @return mixed
 */
function wp_slash( $value ) {
	return is_string( $value ) ? addslashes( $value ) : $value;
}

function wp_trim_words( string $text, int $num_words = 55, ?string $more = null ): string {
	if ( null === $more ) {
		$more = '&hellip;';
	}

	$text  = wp_strip_all_tags( $text );
	$words = preg_split( "/[\n\r\t ]+/", $text, $num_words + 1, PREG_SPLIT_NO_EMPTY );

	if ( ! is_array( $words ) ) {
		return '';
	}

	if ( count( $words ) > $num_words ) {
		array_pop( $words );
		return implode( ' ', $words ) . $more;
	}

	return implode( ' ', $words );
}

function tests_wp_set_is_block_theme( bool $is_block_theme ): void {
	$GLOBALS['tests_wp_state']['is_block_theme'] = $is_block_theme;
}

function tests_wp_set_password_required( bool $password_required ): void {
	$GLOBALS['tests_wp_state']['password_required'] = $password_required;
}

/**
 * @return array<int, string>
 */
function tests_wp_template_calls(): array {
	return $GLOBALS['tests_wp_state']['template_calls'];
}

function wp_is_block_theme(): bool {
	return $GLOBALS['tests_wp_state']['is_block_theme'];
}

function language_attributes(): void {
	echo 'lang="en-US"';
}

function bloginfo( string $show ): void {
	if ( 'charset' === $show ) {
		echo 'UTF-8';
	}
}

function wp_head(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'wp_head';
}

function body_class(): void {
	echo 'class="test-body"';
}

function wp_body_open(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'wp_body_open';
}

function block_template_part( string $part ): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'block_template_part:' . $part;
	echo '<!--part:' . $part . '-->';
}

function get_header(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'get_header';
}

function post_password_required( int $post_id ): bool {
	return $GLOBALS['tests_wp_state']['password_required'];
}

/**
 * @param mixed $post
 */
function get_the_password_form( $post = 0 ): string {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'get_the_password_form';
	return '<form class="post-password-form"></form>';
}

function have_posts(): bool {
	if ( $GLOBALS['tests_wp_state']['have_posts'] < 1 ) {
		return false;
	}

	--$GLOBALS['tests_wp_state']['have_posts'];

	return true;
}

function wp_footer(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'wp_footer';
}

function get_footer(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'get_footer';
}

function tests_wp_set_is_preview( bool $is_preview ): void {
	$GLOBALS['tests_wp_state']['is_preview'] = $is_preview;
}

function is_preview(): bool {
	return $GLOBALS['tests_wp_state']['is_preview'];
}

function tests_wp_set_singular( ?string $post_type ): void {
	$GLOBALS['tests_wp_state']['singular_post_type'] = $post_type;
}

/**
 * False on every route the suite models. A story serving as the static front
 * page is singular, and not single.
 */
function is_single(): bool {
	return false;
}

function is_singular( string $post_type = '' ): bool {
	$singular = $GLOBALS['tests_wp_state']['singular_post_type'];

	if ( null === $singular ) {
		return false;
	}

	return '' === $post_type || $post_type === $singular;
}

if ( ! class_exists( 'WP_Query' ) ) {
	/**
	 * Stands in for the query object handed to `pre_get_posts`.
	 */
	class WP_Query {
		/**
		 * @var array<string, mixed>
		 */
		public $query_vars = array();

		/**
		 * @var bool
		 */
		public $main_query = true;

		/**
		 * @param array<string, mixed> $query_vars
		 */
		public function __construct( array $query_vars = array() ) {
			$this->query_vars = $query_vars;
		}

		/**
		 * @param mixed $default
		 * @return mixed
		 */
		public function get( string $name, $default = '' ) {
			return $this->query_vars[ $name ] ?? $default;
		}

		/**
		 * @param mixed $value
		 */
		public function set( string $name, $value ): void {
			$this->query_vars[ $name ] = $value;
		}

		public function is_main_query(): bool {
			return $this->main_query;
		}
	}
}

function tests_wp_set_front_page( bool $is_front_page ): void {
	$GLOBALS['tests_wp_state']['is_front_page'] = $is_front_page;
}

function is_front_page(): bool {
	return $GLOBALS['tests_wp_state']['is_front_page'];
}

function tests_wp_set_post_type( int $post_id, string $post_type ): void {
	$GLOBALS['tests_wp_state']['post_type_by_id'][ $post_id ] = $post_type;
}

/**
 * Without an argument, resolves the global post, as core does.
 *
 * @param mixed $post
 * @return string|false
 */
function get_post_type( $post = null ) {
	if ( null === $post ) {
		$post = get_post();
	}

	if ( is_object( $post ) && isset( $post->post_type ) ) {
		return $post->post_type;
	}

	$post_id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return $GLOBALS['tests_wp_state']['post_type_by_id'][ $post_id ] ?? false;
}

/**
 * Maps a template name a theme provides to the path locate_template() returns.
 */
function tests_wp_set_located_template( string $template_name, string $path ): void {
	$GLOBALS['tests_wp_state']['located_templates'][ $template_name ] = $path;
}

/**
 * @param string|string[] $template_names
 */
function locate_template( $template_names, bool $load = false, bool $load_once = true, array $args = array() ): string {
	foreach ( (array) $template_names as $template_name ) {
		if ( isset( $GLOBALS['tests_wp_state']['located_templates'][ $template_name ] ) ) {
			return $GLOBALS['tests_wp_state']['located_templates'][ $template_name ];
		}
	}

	return '';
}

function tests_wp_set_queried_object_id( int $post_id ): void {
	$GLOBALS['tests_wp_state']['queried_object_id'] = $post_id;
}

function get_queried_object_id(): int {
	return $GLOBALS['tests_wp_state']['queried_object_id'];
}

function tests_wp_set_have_posts( int $count ): void {
	$GLOBALS['tests_wp_state']['have_posts'] = $count;
}

function the_post(): void {
	$GLOBALS['tests_wp_state']['template_calls'][] = 'the_post';
}

/**
 * @param mixed ...$args
 */
function do_action( string $hook_name, ...$args ): void {
	$GLOBALS['tests_wp_state']['actions_done'][ $hook_name ][] = $args;

	foreach ( tests_wp_hook_callbacks_in_order( $hook_name ) as $registration ) {
		call_user_func_array(
			$registration['callback'],
			array_slice( $args, 0, $registration['accepted_args'] )
		);
	}
}

/**
 * Registrations in the order WordPress would run them: lowest priority first,
 * and registration order within a priority.
 *
 * @param string $hook_name Hook name.
 * @return array<int, array<string, mixed>>
 */
function tests_wp_hook_callbacks_in_order( string $hook_name ): array {
	$registrations = $GLOBALS['tests_wp_state']['hooks'][ $hook_name ] ?? array();

	/* usort() is only stable from PHP 8.0, so registration order is the tiebreak. */
	$order = array_keys( $registrations );
	usort(
		$order,
		static function ( int $a, int $b ) use ( $registrations ): int {
			$by_priority = $registrations[ $a ]['priority'] <=> $registrations[ $b ]['priority'];

			return 0 !== $by_priority ? $by_priority : $a <=> $b;
		}
	);

	return array_map(
		static function ( int $index ) use ( $registrations ): array {
			return $registrations[ $index ];
		},
		$order
	);
}

/**
 * @return array<int, array<int, mixed>>
 */
function tests_wp_actions_done( string $hook_name ): array {
	return $GLOBALS['tests_wp_state']['actions_done'][ $hook_name ] ?? array();
}

/**
 * How many times an action has started, from the `do_action()` calls a test made.
 */
function did_action( string $hook_name ): int {
	return count( tests_wp_actions_done( $hook_name ) );
}

function esc_html_e( string $text, string $domain = '' ): void {
	echo esc_html( $text );
}


/**
 * Raised in place of `wp_die()`, which halts the request in WordPress.
 */
class Tests_WP_Die_Exception extends Exception {}

/**
 * @param string|WP_Error $message
 * @param string|array    $title
 * @param string|array    $args
 * @throws Tests_WP_Die_Exception Always.
 */
function wp_die( $message = '', $title = '', $args = array() ): void {
	throw new Tests_WP_Die_Exception( is_string( $message ) ? $message : '' );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}

function esc_html__( string $text, string $domain = '' ): string {
	return esc_html( $text );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}

/**
 * @param mixed $value
 * @param mixed ...$args
 * @return mixed
 */
function apply_filters( string $hook_name, $value, ...$args ) {
	$GLOBALS['tests_wp_state']['filter_args'][ $hook_name ][] = $args;

	foreach ( tests_wp_hook_callbacks_in_order( $hook_name ) as $registration ) {
		$value = call_user_func_array(
			$registration['callback'],
			array_slice( array_merge( array( $value ), $args ), 0, $registration['accepted_args'] )
		);
	}

	return $value;
}

/**
 * Arguments passed after the filtered value, one entry per call.
 *
 * @param string $hook_name Filter name.
 * @return array<int, array<int, mixed>>
 */
function tests_wp_get_filter_args( string $hook_name ): array {
	return $GLOBALS['tests_wp_state']['filter_args'][ $hook_name ] ?? array();
}

function tests_wp_set_upload_dir( string $basedir, string $baseurl ): void {
	$GLOBALS['tests_wp_state']['upload_dir'] = array(
		'basedir' => $basedir,
		'baseurl' => $baseurl,
	);
}

function wp_upload_dir(): array {
	return $GLOBALS['tests_wp_state']['upload_dir'];
}

/**
 * Meta keys read this request, in order. An empty key is the whole-post form.
 *
 * @return array<int, string>
 */
function tests_wp_post_meta_reads(): array {
	return $GLOBALS['tests_wp_state']['post_meta_reads'];
}

/**
 * @param mixed $meta_value
 */
function tests_wp_set_post_meta( int $post_id, string $meta_key, $meta_value ): void {
	$GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ] = $meta_value;
}

/**
 * @return mixed
 */
function get_post_meta( int $post_id, string $meta_key = '', bool $single = false ) {
	$GLOBALS['tests_wp_state']['post_meta_reads'][] = $meta_key;

	$meta = isset( $GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ] )
		? $GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ]
		: null;

	if ( $single ) {
		return null === $meta ? '' : $meta;
	}

	return null === $meta ? array() : array( $meta );
}

/**
 * Post meta here is read straight from the state, with no cache to drop.
 *
 * @param int|string $key   Cache key.
 * @param string     $group Cache group.
 */
function wp_cache_delete( $key, string $group = '' ): bool {
	return true;
}

/**
 * @param mixed $meta_value
 */
function delete_post_meta( int $post_id, string $meta_key, $meta_value = '' ): bool {
	$GLOBALS['tests_wp_state']['deleted_post_meta'][] = array(
		'post_id'  => $post_id,
		'meta_key' => $meta_key,
	);
	unset( $GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $meta_key ] );

	return true;
}

function tests_wp_deleted_post_meta(): array {
	return $GLOBALS['tests_wp_state']['deleted_post_meta'];
}

function wp_delete_file( string $file ): void {
	$GLOBALS['tests_wp_state']['deleted_files'][] = $file;
}

function tests_wp_deleted_files(): array {
	return $GLOBALS['tests_wp_state']['deleted_files'];
}

/**
 * Core's guard, without the `wp_delete_file` filter: the real file must sit
 * inside the real directory.
 */
function wp_delete_file_from_directory( string $file, string $directory ): bool {
	$real_file      = realpath( $file );
	$real_directory = realpath( $directory );

	if ( false === $real_file || false === $real_directory || 0 !== strpos( $real_file, $real_directory . '/' ) ) {
		return false;
	}

	wp_delete_file( $file );

	return true;
}

function metadata_exists( string $meta_type, int $object_id, string $meta_key ): bool {
	return 'post' === $meta_type && isset( $GLOBALS['tests_wp_state']['post_meta'][ $object_id ][ $meta_key ] );
}

/**
 * @param mixed $data
 * @return mixed
 */
function maybe_serialize( $data ) {
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
}

/**
 * The `$wpdb` calls the plugin makes, against the post meta in the test state.
 *
 * The state keeps one value per key, so a post here never holds two rows of a
 * key, and `update_post_meta()` here never inserts a row it reports by ID.
 */
class Tests_Wpdb {

	/** @var string */
	public $postmeta = 'wp_postmeta';

	/**
	 * A conditional UPDATE of one post meta row, which inserts nothing.
	 *
	 * Fires `update_post_meta` before the compare and `updated_post_meta`
	 * after a write, as the `update_post_meta()` double does, so a test can
	 * land a race inside it.
	 *
	 * @param string               $table        Table to write.
	 * @param array<string, mixed> $data         Column values to set.
	 * @param array<string, mixed> $where        Column values the row must have.
	 * @param mixed                $format       Unused.
	 * @param mixed                $where_format Unused.
	 * @return int Rows changed.
	 */
	public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int {
		$post_id = (int) $where['post_id'];
		$key     = (string) $where['meta_key'];

		if ( $this->postmeta !== $table || ! metadata_exists( 'post', $post_id, $key ) ) {
			return 0;
		}

		do_action( 'update_post_meta', 0, $post_id, $key, $data['meta_value'] );

		if ( ! metadata_exists( 'post', $post_id, $key )
			|| maybe_serialize( $GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $key ] ) !== $where['meta_value']
		) {
			return 0;
		}

		$value = unserialize( $data['meta_value'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		$GLOBALS['tests_wp_state']['updated_post_meta'][] = array(
			'post_id'    => $post_id,
			'meta_key'   => $key,
			'meta_value' => $value,
		);
		$GLOBALS['tests_wp_state']['post_meta'][ $post_id ][ $key ] = $value;

		do_action( 'updated_post_meta', 0, $post_id, $key, $value );

		return 1;
	}
}

$GLOBALS['wpdb'] = new Tests_Wpdb();

/**
 * Any `scheme://` path counts as a stream, so the tests' `vip://` and `gs://`
 * bases stand in for registered wrappers.
 */
function wp_is_stream( string $path ): bool {
	return false !== strpos( $path, '://' );
}

function wp_normalize_path( string $path ): string {
	return (string) preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
}

/**
 * @return null
 */
function register_post_type( string $post_type, array $args = array() ) {
	tests_wp_register_post_type( $post_type );

	return null;
}

function register_taxonomy_for_object_type( string $taxonomy, string $object_type ): bool {
	return true;
}

function register_post_meta( string $post_type, string $meta_key, array $args = array() ): bool {
	$GLOBALS['tests_wp_state']['registered_post_meta'][ $post_type ][ $meta_key ] = $args;

	return true;
}

function tests_wp_registered_post_meta( string $post_type, string $meta_key ): array {
	return isset( $GLOBALS['tests_wp_state']['registered_post_meta'][ $post_type ][ $meta_key ] )
		? $GLOBALS['tests_wp_state']['registered_post_meta'][ $post_type ][ $meta_key ]
		: array();
}

/**
 * The subset of `WP_Filesystem_Direct` the plugin uses, acting on the real
 * file system. Only the local temp directory and PHPUnit's own scratch space
 * are ever passed to it under test.
 */
class WP_Filesystem_Base {

	/**
	 * Errors left by the last operation, as `WP_Filesystem_VIP` reports them.
	 *
	 * @var WP_Error|null
	 */
	public $errors = null;
}

class Tests_WP_Filesystem extends WP_Filesystem_Base {

	public function __construct() {
		$this->errors = new WP_Error();
	}

	public function exists( string $path ): bool {
		return file_exists( $path );
	}

	public function is_dir( string $path ): bool {
		return is_dir( $path );
	}

	public function mkdir( string $path ): bool {
		return is_dir( $path ) || mkdir( $path, 0777, true );
	}

	public function rmdir( string $path, bool $recursive = false ): bool {
		if ( ! is_dir( $path ) ) {
			return false;
		}

		if ( ! $recursive ) {
			return rmdir( $path );
		}

		return $this->delete( $path, true );
	}

	/**
	 * @param string|false $type
	 */
	public function delete( string $path, bool $recursive = false, $type = false ): bool {
		if ( $GLOBALS['tests_wp_state']['delete_failure'] ) {
			return false;
		}

		if ( is_file( $path ) ) {
			return unlink( $path );
		}

		if ( ! is_dir( $path ) ) {
			return false;
		}

		if ( ! $recursive ) {
			return rmdir( $path );
		}

		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
			$this->delete( $path . '/' . $entry, true );
		}

		return rmdir( $path );
	}

	/**
	 * @return string|false
	 */
	public function get_contents( string $path ) {
		return is_file( $path ) ? file_get_contents( $path ) : false;
	}

	/**
	 * @param string|int $mode
	 */
	public function put_contents( string $path, string $contents, $mode = false ): bool {
		return false !== file_put_contents( $path, $contents );
	}

	public function copy( string $source, string $destination, bool $overwrite = false ): bool {
		$failure = $GLOBALS['tests_wp_state']['copy_error'];

		if ( null !== $failure ) {
			/*
			 * A remote uploads host reports a refused write by replacing
			 * `errors` and answering false, never by throwing or warning.
			 */
			$this->errors = new WP_Error( $failure[0], $failure[1] );

			return false;
		}

		if ( $GLOBALS['tests_wp_state']['copy_failure'] ) {
			/* A plain failure answers false and leaves `errors` as it found it. */
			return false;
		}

		if ( ! $overwrite && file_exists( $destination ) ) {
			return false;
		}

		return copy( $source, $destination );
	}
}

/**
 * Makes every `WP_Filesystem::copy()` fail, leaving an error behind it.
 *
 * @param string|null $code    Error code, or null to copy normally again.
 * @param string      $message Error message.
 */
function tests_wp_set_copy_error( ?string $code, string $message = '' ): void {
	$GLOBALS['tests_wp_state']['copy_error'] = null === $code ? null : array( $code, $message );
}

/**
 * Makes every `WP_Filesystem::copy()` fail without naming a reason.
 *
 * `errors` is left as it stands, which is how a failure after a named one
 * leaves the earlier error in place.
 *
 * @param bool $fails Whether copying fails.
 */
function tests_wp_set_copy_failure( bool $fails = true ): void {
	$GLOBALS['tests_wp_state']['copy_failure'] = $fails;
}

/**
 * Makes every `WP_Filesystem::delete()` fail, as a host that refuses one does.
 *
 * @param bool $fails Whether deleting fails.
 */
function tests_wp_set_delete_failure( bool $fails = true ): void {
	$GLOBALS['tests_wp_state']['delete_failure'] = $fails;
}

function WP_Filesystem(): bool {
	if ( ! $GLOBALS['tests_wp_state']['filesystem_available'] ) {
		/*
		 * Core assigns the transport before it connects, so a failed FTP
		 * connection answers false and leaves a disconnected object behind.
		 */
		$GLOBALS['wp_filesystem'] = new Tests_WP_Filesystem();

		return false;
	}

	if ( ! isset( $GLOBALS['wp_filesystem'] ) || ! is_a( $GLOBALS['wp_filesystem'], 'WP_Filesystem_Base' ) ) {
		$GLOBALS['wp_filesystem'] = new Tests_WP_Filesystem();
	}

	return true;
}

/**
 * Whether `WP_Filesystem()` can boot at all.
 *
 * @param bool $available False to boot without credentials, as a locked-down
 *                        host does.
 */
function tests_wp_set_filesystem_available( bool $available ): void {
	$GLOBALS['tests_wp_state']['filesystem_available'] = $available;
}

function wp_raise_memory_limit( string $context = 'admin' ): bool {
	return true;
}

/**
 * @return array|false
 */
function request_filesystem_credentials( string $form_post ) {
	$GLOBALS['tests_wp_state']['credential_requests']++;

	/* With no credentials to hand, core prints its form and answers false. */
	echo '<form id="request-filesystem-credentials-form"></form>';

	return false;
}

/**
 * How many times the credentials form was asked for.
 */
function tests_wp_credential_requests(): int {
	return $GLOBALS['tests_wp_state']['credential_requests'];
}

function site_url( string $path = '' ): string {
	return 'https://example.test' . $path;
}

function get_temp_dir(): string {
	return $GLOBALS['tests_wp_state']['temp_dir'];
}

function wp_tempnam( string $filename = '', string $dir = '' ): string {
	$dir = '' === $dir ? get_temp_dir() : $dir;

	/* As in WordPress: a directory that cannot be written still yields a path, with no file at it. */
	if ( ! $GLOBALS['tests_wp_state']['temp_writable'] ) {
		return trailingslashit( $dir ) . $filename . uniqid() . '.tmp';
	}

	$path = tempnam( $dir, $filename );
	return false === $path ? '' : $path;
}

function tests_wp_set_temp_dir( string $path ): void {
	$GLOBALS['tests_wp_state']['temp_dir'] = trailingslashit( $path );
}

function tests_wp_set_temp_writable( bool $writable ): void {
	$GLOBALS['tests_wp_state']['temp_writable'] = $writable;
}

function wp_mkdir_p( string $target ): bool {
	return is_dir( $target ) || mkdir( $target, 0777, true );
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/\\' );
}

function wp_rand( int $min = 0, int $max = 0 ): int {
	// Deterministic but distinct per call, so nonce-rotation logic stays observable.
	$calls = $GLOBALS['tests_wp_state']['wp_rand_calls'];

	$GLOBALS['tests_wp_state']['wp_rand_calls'] = $calls + 1;

	if ( $max <= $min ) {
		return $min + $calls;
	}
	return $min + ( $calls % ( $max - $min + 1 ) );
}

/**
 * @return int|false
 */
function wp_filesize( string $path ) {
	return file_exists( $path ) ? filesize( $path ) : 0;
}

require_once __DIR__ . '/../vendor/autoload.php';
spl_autoload_register(
	function ( string $class ): void {
		$prefix = 'Shorthand\\';

		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$test_prefix = 'Shorthand\\Tests\\';

		if ( strncmp( $class, $test_prefix, strlen( $test_prefix ) ) === 0 ) {
			$relative_test = substr( $class, strlen( $test_prefix ) );
			$test_file     = __DIR__ . '/' . str_replace( '\\', '/', $relative_test ) . '.php';

			if ( is_readable( $test_file ) ) {
				require_once $test_file;
			}

			return;
		}

		$relative_class = substr( $class, strlen( $prefix ) );
		$file           = __DIR__ . '/../src/lib/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
spl_autoload_register(
	function ( string $class_name ): void {
		$prefix = 'Shorthand\\Vendor\\Firebase\\JWT\\';

		if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class_name, strlen( $prefix ) );
		$file           = __DIR__ . '/../src/vendor_prefixed/firebase/php-jwt/src/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
/*
 * Media library and admin-ajax stubs, used by the story cover import.
 */

function get_post_thumbnail_id( int $post_id ): int {
	return (int) get_post_meta( $post_id, '_thumbnail_id', true );
}

function set_post_thumbnail( int $post_id, int $thumbnail_id ): bool {
	update_post_meta( $post_id, '_thumbnail_id', $thumbnail_id );
	return true;
}

/**
 * @return string|WP_Error
 */
function download_url( string $url, int $timeout = 300 ) {
	$GLOBALS['tests_wp_state']['downloads'][] = $url;
	return $GLOBALS['tests_wp_state']['download_result'];
}

/**
 * @param string|WP_Error $result
 */
function tests_wp_set_download_result( $result ): void {
	$GLOBALS['tests_wp_state']['download_result'] = $result;
}

/**
 * @return array<int, string>
 */
function tests_wp_downloads(): array {
	return $GLOBALS['tests_wp_state']['downloads'];
}

/**
 * @param array<string, mixed> $file_array
 * @return int|WP_Error
 */
function media_handle_sideload( array $file_array, int $post_id = 0, ?string $desc = null, array $post_data = array() ) {
	$GLOBALS['tests_wp_state']['sideloads'][] = array(
		'file'    => $file_array,
		'post_id' => $post_id,
	);

	$result = $GLOBALS['tests_wp_state']['sideload_result'];
	if ( null !== $result ) {
		return $result;
	}

	$id = $GLOBALS['tests_wp_state']['next_attachment_id']++;
	tests_wp_set_post( $id, new WP_Post( array( 'ID' => $id, 'post_type' => 'attachment' ) ) );

	return $id;
}

/**
 * @param int|WP_Error|null $result Null restores the counter from 501.
 */
function tests_wp_set_sideload_result( $result ): void {
	$GLOBALS['tests_wp_state']['sideload_result'] = $result;
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_sideloads(): array {
	return $GLOBALS['tests_wp_state']['sideloads'];
}

/**
 * Mirrors core: every post whose `_thumbnail_id` is the attachment loses it.
 *
 * @return WP_Post|false|null
 */
function wp_delete_attachment( int $post_id, bool $force_delete = false ) {
	$GLOBALS['tests_wp_state']['deleted_attachments'][] = array(
		'post_id' => $post_id,
		'force'   => $force_delete,
	);

	$post = get_post( $post_id );
	unset( $GLOBALS['tests_wp_state']['stub_posts'][ $post_id ] );

	foreach ( $GLOBALS['tests_wp_state']['post_meta'] as $owner => $meta ) {
		if ( (int) ( $meta['_thumbnail_id'] ?? 0 ) === $post_id ) {
			unset( $GLOBALS['tests_wp_state']['post_meta'][ $owner ]['_thumbnail_id'] );
		}
	}

	return $post ?? false;
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_deleted_attachments(): array {
	return $GLOBALS['tests_wp_state']['deleted_attachments'];
}

function esc_url_raw( string $url ): string {
	return esc_url( $url );
}

function sanitize_mime_type( string $mime_type ): string {
	return (string) preg_replace( '/[^-+*.a-zA-Z0-9\/]/', '', $mime_type );
}

/**
 * @return mixed
 */
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_basename( string $path, string $suffix = '' ): string {
	return urldecode( basename( str_replace( array( '%2F', '%5C' ), '/', urlencode( $path ) ), $suffix ) );
}

/**
 * @return int|false
 */
function check_ajax_referer( $action = -1, $query_arg = false, bool $stop = true ) {
	$nonce = ( $query_arg && isset( $_REQUEST[ $query_arg ] ) ) ? $_REQUEST[ $query_arg ] : '';
	$valid = wp_verify_nonce( $nonce, (string) $action );
	if ( ! $valid && $stop ) {
		wp_die( 'The link you followed has expired.', '', array( 'response' => 403 ) );
	}
	return $valid ? 1 : false;
}

/**
 * Records the response, then halts as core does.
 *
 * @param mixed $data
 * @throws Tests_WP_Die_Exception Always.
 */
function wp_send_json_success( $data = null, ?int $status_code = null ): void {
	$GLOBALS['tests_wp_state']['json_responses'][] = array(
		'success' => true,
		'data'    => $data,
		'status'  => $status_code,
	);
	throw new Tests_WP_Die_Exception( 'json' );
}

/**
 * @param mixed $data
 * @throws Tests_WP_Die_Exception Always.
 */
function wp_send_json_error( $data = null, ?int $status_code = null ): void {
	$GLOBALS['tests_wp_state']['json_responses'][] = array(
		'success' => false,
		'data'    => $data,
		'status'  => $status_code,
	);
	throw new Tests_WP_Die_Exception( 'json' );
}

/**
 * @return array<int, array<string, mixed>>
 */
function tests_wp_json_responses(): array {
	return $GLOBALS['tests_wp_state']['json_responses'];
}

require_once __DIR__ . '/WordPressTestCase.php';
