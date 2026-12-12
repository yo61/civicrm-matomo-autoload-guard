<?php
/**
 * Plugin Name: YO61 CiviCRM/Matomo Autoloader Guard
 * Description: Stops CiviCRM's civimix-schema autoloader from throwing a fatal
 *              when Matomo's archiver calls class_exists() for a non-CiviCRM
 *              class at shutdown. Workaround for "Call to a member function
 *              loadClass() on null" corrupting Matomo's archive API response.
 * Version:     2.0.0
 * Author:      YO61
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * WHERE THIS GOES
 *   wp-content/mu-plugins/yo61-civicrm-matomo-autoload-guard.php
 *   (must-use plugins load automatically on every request, very early.)
 *
 * WHY v2
 *   The autoloader is registered as the string function `CiviMix\Schema\loadClass`,
 *   which delegates to `$GLOBALS['CiviMixSchema']->loadClass($class)`. The fatal
 *   is that global being NULL when Matomo's FrontController::__destruct() runs
 *   `class_exists('Piwik\\Profiler')` at shutdown. v1 tried to replace the
 *   autoloader at plugins_loaded, but CiviCRM registers it LATER, so there was
 *   nothing to replace yet. v2 attacks it from both ends:
 *
 *     1. Replace the autoloader with a defensive wrapper whenever it appears
 *        (checked across plugins_loaded / init / admin_init, late priority).
 *        The wrapper no-ops for non-CiviMix classes and only delegates to the
 *        original for real CiviMix classes, inside try/catch.
 *     2. As a safety net, on shutdown (queued from the mu-plugin body, so it
 *        runs before object destructors) unregister the autoloader outright and
 *        backfill $GLOBALS['CiviMixSchema'] with a harmless stub, so even a
 *        stray call can't dereference null.
 *
 *   It only changes behaviour for classes CiviCRM's schema autoloader was never
 *   meant to handle, so CiviCRM's own loading is unaffected.
 *
 * IMPORTANT
 *   - Test on a staging copy first. Confirm CiviCRM admin +
 *     contact/CiviMail pages still load, then re-run archiving from Matomo's
 *     diagnostics troubleshooting tab and check the errors are gone.
 *   - This is a stopgap. The durable fix is upstream (Matomo catching Throwable
 *     in FrontController::__destruct, or CiviCRM hardening the autoloader).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'yo61_civi_guard_replace_autoloader' ) ) {

	/**
	 * If CiviCRM's civimix-schema autoloader is currently registered, swap it
	 * for a defensive wrapper. Idempotent: once swapped, the named function is
	 * no longer in the autoload stack, so re-running does nothing.
	 */
	function yo61_civi_guard_replace_autoloader() {
		$functions = spl_autoload_functions();
		if ( ! is_array( $functions ) ) {
			return;
		}

		foreach ( $functions as $autoloader ) {
			if ( ! is_string( $autoloader ) ) {
				continue; // We only target the named-function registration.
			}
			// Match with or without a leading backslash, case-insensitively.
			$normalized = ltrim( $autoloader, '\\' );
			if ( strcasecmp( $normalized, 'CiviMix\\Schema\\loadClass' ) !== 0 ) {
				continue;
			}

			spl_autoload_unregister( $autoloader );

			spl_autoload_register( function ( $class ) use ( $autoloader ) {
				// Never let CiviCRM's schema autoloader run for foreign classes.
				if ( strpos( ltrim( $class, '\\' ), 'CiviMix\\' ) !== 0 ) {
					return;
				}
				try {
					call_user_func( $autoloader, $class );
				} catch ( \Throwable $e ) {
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( '[YO61 autoload guard] suppressed while loading ' . $class . ': ' . $e->getMessage() );
					}
				}
			} );

			break;
		}
	}
}

// 1) Try to replace it at several points during the request, since CiviCRM may
//    register the autoloader at any of them.
add_action( 'plugins_loaded', 'yo61_civi_guard_replace_autoloader', 99 );
add_action( 'init', 'yo61_civi_guard_replace_autoloader', 99 );
add_action( 'admin_init', 'yo61_civi_guard_replace_autoloader', 99 );

// 2) Safety net. Queued now (mu-plugins load very early), so this runs during
//    the shutdown-function phase, BEFORE Matomo's FrontController destructor.
register_shutdown_function( function () {
	// Remove the fataling autoloader — the request's work is done by now.
	if ( function_exists( 'CiviMix\\Schema\\loadClass' ) ) {
		@spl_autoload_unregister( 'CiviMix\\Schema\\loadClass' );
	}
	// If anything still reaches the delegate, make it safe rather than null.
	if ( empty( $GLOBALS['CiviMixSchema'] ) ) {
		$GLOBALS['CiviMixSchema'] = new class {
			public function loadClass( $class ) {
				return null;
			}
		};
	}
} );

