<?php

namespace Shorthand\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Shorthand\Admin\ConnectionErrorPage;
use Shorthand\Core\Version;
use Shorthand\Services\Options;
use WP_Error;
use Exception;

use Shorthand\Vendor\Firebase\JWT\JWT;

class Shorthand {

	/**
	 * @var \Shorthand\Services\Options
	 */
	private $options;
	/**
	 * @var \Shorthand\Core\Version
	 */
	private $version;
	/**
	 * @var \Shorthand\Services\ShorthandApiClient
	 */
	private $api_client;
	/**
	 * @var \Shorthand\Services\WordPressContextProvider
	 */
	private $context_provider;

	/**
	 * @var \Shorthand\Admin\ConnectionErrorPage
	 */
	private $connection_error_page;

	/**
	 * @var \Shorthand\Services\ConnectionFailureClassifier
	 */
	private $failure_classifier;

	public function __construct(
		Options $options,
		Version $version,
		ShorthandApiClient $api_client,
		WordPressContextProvider $context_provider,
		ConnectionErrorPage $connection_error_page,
		ConnectionFailureClassifier $failure_classifier
	) {
		$this->options               = $options;
		$this->version               = $version;
		$this->api_client            = $api_client;
		$this->context_provider      = $context_provider;
		$this->connection_error_page = $connection_error_page;
		$this->failure_classifier    = $failure_classifier;
	}

	/**
	 * Create a URL to connect to a workspace that returns to the given target
	 *
	 * @param string $target_url a URL
	 * @return string
	 */
	public function get_integration_url( string $target_url ): string {
		try {
			$this->refresh_next_keys();
		} catch ( \Throwable $generation_error ) {
			$this->connection_error_page->render(
				ConnectionFailure::signing_keys_unavailable()->with_diagnostics(
					array( 'exception' => get_class( $generation_error ) )
				)
			);
			return '';
		}

		$identity = $this->sign_identity_for_connection( $target_url ); // 15 minutes

		$args = array(
			'type'  => 'wordpress',
			'token' => rawurlencode( $identity ),
		);

		$url = $this->options->get_app_url() . '/integration/v2/connect';
		return add_query_arg( $args, $url );
	}

	/**
	 * Stage a new ES384 pair. An existing connection still needs its own signing key until the API accepts this one.
	 *
	 * @throws Exception When this host cannot create a P-384 signing key.
	 */
	private function refresh_next_keys(): void {
		if ( ! defined( 'OPENSSL_KEYTYPE_EC' ) || ! function_exists( 'openssl_pkey_new' ) ) {
			throw new Exception( 'EC key generation requires PHP OpenSSL.' );
		}

		$key_pair = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'secp384r1',
			)
		);
		if ( false === $key_pair || ! openssl_pkey_export( $key_pair, $private_pem ) ) {
			throw new Exception( 'Could not export the site signing key.' );
		}

		$details = openssl_pkey_get_details( $key_pair );
		if ( ! isset( $details['ec']['curve_name'], $details['ec']['x'], $details['ec']['y'] ) || 'secp384r1' !== $details['ec']['curve_name'] ) {
			throw new Exception( 'Missing P-384 public key coordinates.' );
		}

		// This private option holds the input to JWT::encode(). Keep its existing field names for upgrades and rollback.
		$signing_key = array(
			'alg' => 'ES384',
			'd'   => $private_pem,
		);

		// Only this public JWK travels to Shorthand. RFC 7518 requires full-width, unsigned coordinates.
		$verifying_key = array(
			'kty' => 'EC',
			'kid' => JWT::urlsafeB64Encode( random_bytes( 16 ) ),
			'crv' => 'P-384',
			'alg' => $signing_key['alg'],
			'x'   => JWT::urlsafeB64Encode( str_pad( $details['ec']['x'], 48, "\0", STR_PAD_LEFT ) ),
			'y'   => JWT::urlsafeB64Encode( str_pad( $details['ec']['y'], 48, "\0", STR_PAD_LEFT ) ),
		);

		$this->options->set_v2_next_signing_and_verifying_keys( $signing_key, $verifying_key );
	}

	public function connect( $token ): void {
		try {
			$tks = explode( '.', (string) $token );
			if ( 3 !== count( $tks ) ) {
				throw new Exception( 'The return token does not have three segments.' );
			}
			[, $bodyb64] = $tks;
			$payload     = JWT::jsonDecode( JWT::urlsafeB64Decode( $bodyb64 ) );
		} catch ( \Throwable $parse_error ) {
			$this->connection_error_page->render(
				ConnectionFailure::return_token_malformed()->with_diagnostics(
					array( 'parse_error' => get_class( $parse_error ) )
				)
			);
			return;
		}

		$nonce = isset( $payload->nonce ) && is_string( $payload->nonce ) ? $payload->nonce : '';
		if ( '' === $nonce ) {
			$this->connection_error_page->render(
				ConnectionFailure::return_token_malformed()->with_diagnostics(
					array( 'parse_error' => 'missing-nonce' )
				)
			);
			return;
		}

		// https://darutk.medium.com/illustrated-dpop-oauth-access-token-security-enhancement-801680d761ff
		// The dpop response is a separate JWT to the token.
		$dpop = $this->sign_dpop_for_connection( $nonce );

		$url  = $this->options->get_api_url() . '/v2/connect?type=wordpress'; /* phpcs:ignore WordPress.WP.CapitalPDangit */
		$body = array(
			'token'             => $token,
			'dpop'              => $dpop,
			'wordpress_context' => $this->context_provider->get_context(),
		);

		$response = $this->api_client->request( $url, 'POST', null, array(), $body );

		$failure = $this->failure_classifier->classify( $response );
		if ( null !== $failure ) {
			$this->connection_error_page->render(
				$failure->with_diagnostics( array( 'request_url' => $url ) )
			);
			return;
		}

		// The classifier only passes a response whose body carries a non-empty
		// string apiToken; guard anyway — this line persists credentials.
		$body      = json_decode( wp_remote_retrieve_body( $response ), true );
		$api_token = isset( $body['apiToken'] ) && is_string( $body['apiToken'] ) ? $body['apiToken'] : '';

		if ( '' === $api_token ) {
			$this->connection_error_page->render(
				ConnectionFailure::response_invalid()->with_diagnostics( array( 'request_url' => $url ) )
			);
			return;
		}

		$this->options->update_v2_signing_keys();
		update_option( 'shorthand_v2_token', $api_token );
	}


	public function get_story_creation_url( string $return_url ): string {
		return $this->get_authorised_resource_url( $return_url, 'stories', 'create' );
	}

	public function get_story_editor_url( string $return_url, string $story_id ): string {
		return $this->get_authorised_resource_url( $return_url, "stories/{$story_id}", 'edit' );
	}

	private function get_authorised_resource_url( string $return_url, string $resource, string $view_mode ): string {
		$base_url = $this->options->get_app_url();
		$team_id  = $this->options->get_token_team_id();
		$token    = $this->sign_identity_for_current_user( $resource, $return_url );
		return add_query_arg(
			array(
				'token'      => rawurlencode( $token ),
				'view_mode'  => rawurlencode( $view_mode ),
				'team'       => rawurlencode( $team_id ),
				'return_url' => rawurlencode( $return_url ),
			),
			"{$base_url}/integration/v2/authorise"
		);
	}

	/**
	 * @return \WP_Error|string
	 */
	public function get_story_title( string $story_id ) {
		$url = $this->options->get_api_url() . '/v2/stories/' . $story_id . '/settings';

		$response = $this->shorthand_api_authed_request(
			$url,
			'GET',
			array()
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			$error = new WP_Error( 'story', "The Shorthand story ID is {$story_id}.", $story_id );
			$error->add( 'pretty', 'The story title could not be retrieved.' );
			$error->add( 'status', "Retrieved HTTP status {$status}.", $status );
			return $error;
		}

		$body     = wp_remote_retrieve_body( $response );
		$settings = json_decode( $body, true );
		return isset( $settings['meta']['title'] ) ? $settings['meta']['title'] : 'Untitled story';
	}

	public function set_story_title( string $story_id, string $title ): ?\WP_Error {
		$url = $this->options->get_api_url() . '/v2/stories/' . $story_id . '/settings';

		$response = $this->shorthand_api_authed_request(
			$url,
			'POST',
			array(),
			array( 'meta' => array( 'title' => $title ) )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status && 204 !== $status ) {
			return new WP_Error( 'status', "Received HTTP status code {$status}.", $status );
		}

		return null;
	}

	/**
	 * The content version Shorthand currently holds for a story, read from
	 * its settings. Cheaper than a build: no archive is generated.
	 *
	 * @return int|\WP_Error
	 */
	public function get_story_version( string $story_id ) {
		$settings = $this->get_story_settings( $story_id );

		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$version = $settings['meta']['contentVersion'] ?? null;
		if ( ! is_numeric( $version ) ) {
			return new WP_Error( 'story', "The Shorthand story ID is {$story_id}.", $story_id );
		}

		return (int) $version;
	}

	/**
	 * @return \WP_Error|bool
	 */
	public function set_story_external_id( string $story_id, int $post_id ) {
		$url = $this->options->get_api_url() . '/v2/stories/' . $story_id . '/settings';

		$response = $this->shorthand_api_authed_request(
			$url,
			'POST',
			array(),
			array(
				'external' => array(
					'externalId' => (string) $post_id,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code && 204 !== $status_code ) {
			return new WP_Error( 'status', "Received HTTP status code {$status_code}.", $status_code );
		}

		return true;
	}

	/**
	 * @return mixed[]|\WP_Error
	 */
	public function get_story_settings( $story_id ) {
		$url = $this->options->get_api_url() . '/v2/stories/' . $story_id . '/settings';

		$response = $this->shorthand_api_authed_request(
			$url,
			'GET',
			array(
				'timeout' => '10',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		$info     = 200 === $status_code ? json_decode( $body, true ) : null;
		$json_err = 200 === $status_code ? json_last_error() : JSON_ERROR_NONE;

		if ( ! $info || 200 !== $status_code || JSON_ERROR_NONE !== $json_err ) {
			$error = new WP_Error( 'story', "The Shorthand story ID is {$story_id}.", $story_id );
			if ( JSON_ERROR_NONE !== $json_err ) {
				$msg = json_last_error_msg();
				$error->add( 'json', "JSON decoding error message: {$msg}.", $json_err );
			} else {
				$error->add( 'status', "Received HTTP status {$status_code}.", $status_code );
			}
			return $error;
		}

		return $info;
	}

	/**
	 * List stories in the connected Shorthand site.
	 *
	 * Wraps `GET /v2/stories`, which returns a page of story objects ordered
	 * by `updatedAt` descending. Supports keyword filtering and opaque
	 * cursor-based pagination via the `cursor` param.
	 *
	 * @param array{cursor?: string, limit?: int, keyword?: string} $args Optional request parameters.
	 * @return mixed[]|\WP_Error List of story objects, or WP_Error on failure.
	 */
	public function list_stories( array $args = array() ) {
		$query_args = array();

		if ( ! empty( $args['cursor'] ) ) {
			$query_args['cursor'] = rawurlencode( (string) $args['cursor'] );
		}

		if ( isset( $args['limit'] ) ) {
			$query_args['limit'] = absint( $args['limit'] );
		}

		if ( ! empty( $args['keyword'] ) ) {
			$query_args['keyword'] = rawurlencode( (string) $args['keyword'] );
		}

		$url = add_query_arg( $query_args, $this->options->get_api_url() . '/v2/stories' );

		$response = $this->shorthand_api_authed_request(
			$url,
			'GET',
			array(
				'timeout' => '10',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		$stories  = 200 === $status_code ? json_decode( $body, true ) : null;
		$json_err = 200 === $status_code ? json_last_error() : JSON_ERROR_NONE;

		if ( ! is_array( $stories ) || 200 !== $status_code || JSON_ERROR_NONE !== $json_err ) {
			$error = new WP_Error( 'stories', __( 'Could not list Shorthand stories.', 'the-shorthand-editor' ) );
			if ( JSON_ERROR_NONE !== $json_err ) {
				$msg = json_last_error_msg();
				$error->add( 'json', "JSON decoding error message: {$msg}.", $json_err );
			} else {
				$error->add( 'status', "Received HTTP status {$status_code}.", $status_code );
			}
			return $error;
		}

		return $stories;
	}

	/**
	 * @return mixed[]|\WP_Error
	 */
	public function shorthand_api_authed_request( $url, $method = 'GET', $options = array(), $body = null ) {
		return $this->api_client->authed_request( $url, $method, $options, $body );
	}

	/**
	 * Requests info from Shorthand about the given token.
	 * Returns the token info or WP_Error on failure.
	 *
	 * @param string $token
	 * @return mixed[]|\WP_Error Token info object or error
	 */
	public function fetch_token_info( $token ) {
		return $this->api_client->fetch_token_info( $token );
	}

	private function sign_identity_for_current_user( string $res, string $return_url ): string {
		// Missing or corrupt key options surface as a TypeError, not an
		// Exception, so the whole extraction-and-signing operation is guarded.
		try {
			$jwk_secret = $this->options->get_v2_signing_key();
			$alg        = $jwk_secret['alg'];
			$key        = $jwk_secret['d'];

			$user    = wp_get_current_user();
			$time    = time();
			$payload = array(
				'iss'             => get_site_url(),
				'aud'             => 'shorthand.com',
				'iat'             => $time,
				'exp'             => $time + 5 * 60, // 5 minutes
				'sub'             => "wordpress/{$user->ID}",
				'scope'           => 'stories',
				'session_request' => array(
					'return_url'        => $return_url,
					'resource_context'  => array(
						'resource'     => $res,
						'team'         => $this->options->get_token_team_id(),
						'organisation' => $this->options->get_token_org_id(),
					),
					'wordpress_context' => $this->context_provider->get_context(),
				),
			);

			return JWT::encode( $payload, $key, $alg );
		} catch ( \Throwable $signing_error ) {
			$this->connection_error_page->render(
				ConnectionFailure::signing_keys_missing()->with_diagnostics(
					array( 'exception' => get_class( $signing_error ) )
				)
			);
			return '';
		}
	}

	private function sign_identity_for_connection( string $return_url, ?string $nonce = null ): string {
		// Missing or corrupt key options surface as a TypeError, not an
		// Exception, so the whole extraction-and-signing operation is guarded.
		try {
			[$signing_key, $verifying_key] = $this->options->get_v2_next_signing_and_verifying_keys();

			$jwk_secret = $signing_key;
			$jwk        = $verifying_key;
			$alg        = $jwk_secret['alg'];
			$key        = $jwk_secret['d'];

			$user    = wp_get_current_user();
			$time    = time();
			$payload = array(
				'iss'             => get_site_url(),
				'aud'             => 'shorthand.com',
				'iat'             => $time,
				'exp'             => $time + 15 * 60, // 15 minutes
				'sub'             => "wordpress/{$user->ID}",
				'scope'           => 'connect',
				'connect_request' => array(
					'return_url'        => $return_url,
					'wordpress_context' => $this->context_provider->get_context(),
				),
			);

			if ( $nonce ) {
				$payload['nonce'] = $nonce;
				$payload['jti']   = JWT::urlsafeB64Encode( random_bytes( 16 ) );
			}

			$head = array(
				'jwk' => $jwk,
			);

			return JWT::encode( $payload, $key, $alg, null, $head );
		} catch ( \Throwable $signing_error ) {
			$this->connection_error_page->render(
				ConnectionFailure::signing_keys_missing()->with_diagnostics(
					array( 'exception' => get_class( $signing_error ) )
				)
			);
			return '';
		}
	}

	private function sign_dpop_for_connection( string $nonce ): string {
		// Missing or corrupt key options surface as a TypeError, not an
		// Exception, so the whole extraction-and-signing operation is guarded.
		try {
			[$signing_key, $verifying_key] = $this->options->get_v2_next_signing_and_verifying_keys();

			$jwk_secret = $signing_key;
			$jwk        = $verifying_key;
			$alg        = $jwk_secret['alg'];
			$key        = $jwk_secret['d'];

			$user    = wp_get_current_user();
			$time    = time();
			$payload = array(
				'iss'   => get_site_url(),
				'aud'   => 'shorthand.com',
				'iat'   => $time,
				'exp'   => $time + 15 * 60, // 15 minutes
				'sub'   => "wordpress/{$user->ID}",
				'scope' => 'connect',
			);

			$payload['nonce'] = $nonce;
			$payload['jti']   = JWT::urlsafeB64Encode( random_bytes( 16 ) );

			$head = array(
				'typ' => 'dpop+jwt',
				'jwk' => $jwk,
			);

			return JWT::encode( $payload, $key, $alg, null, $head );
		} catch ( \Throwable $signing_error ) {
			$this->connection_error_page->render(
				ConnectionFailure::signing_keys_missing()->with_diagnostics(
					array( 'exception' => get_class( $signing_error ) )
				)
			);
			return '';
		}
	}

}
