<?php

namespace Shorthand\Services\Files;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots `WP_Filesystem`, once per request.
 *
 * Booting pulls in an admin include and raises the memory limit, so nothing
 * boots on construction. Every caller goes through here and gets the same
 * instance back.
 */
class FileSystem {

	/**
	 * Whether a boot has been tried for this request, whatever its result.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * The connected `WP_Filesystem` for this request, or null where there is none.
	 *
	 * @var \WP_Filesystem_Base|null
	 */
	private static $filesystem = null;

	/**
	 * The connected `WP_Filesystem`, or null where there is none.
	 *
	 * A boot can fail: credentials may be missing, or a connection refused.
	 * Only a true answer from `WP_Filesystem()` counts. Core assigns the
	 * transport before it connects, so after a failed FTP connection the
	 * global still holds an object, and that object is not returned.
	 *
	 * A failed boot is remembered too. Credentials arrive with a new request,
	 * never part way through this one, so a second try would only print the
	 * credentials form again.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	public static function boot(): ?\WP_Filesystem_Base {
		if ( self::$booted ) {
			return self::$filesystem;
		}

		self::$booted     = true;
		self::$filesystem = null;

		wp_raise_memory_limit( 'admin' );

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$ready = WP_Filesystem();

		if ( true !== $ready ) {
			$credentials = self::credentials();
			$ready       = false !== $credentials && true === WP_Filesystem( $credentials );
		}

		if ( true === $ready && $GLOBALS['wp_filesystem'] instanceof \WP_Filesystem_Base ) {
			self::$filesystem = $GLOBALS['wp_filesystem'];
		}

		return self::$filesystem;
	}

	/**
	 * Asks for credentials, printing the form only on an interactive admin page.
	 *
	 * Without credentials, core prints a form and answers false. A REST,
	 * cron, AJAX or CLI request has no page to show it on, and the HTML would
	 * corrupt its response, so there the form is asked for and thrown away.
	 *
	 * @return array|bool Credentials, true where none are needed, or false.
	 */
	private static function credentials() {
		$interactive = is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI );

		if ( $interactive ) {
			return request_filesystem_credentials( site_url() );
		}

		ob_start();

		try {
			return request_filesystem_credentials( site_url() );
		} finally {
			ob_end_clean();
		}
	}
}
