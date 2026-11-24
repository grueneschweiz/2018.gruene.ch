<?php
/**
 * Lean form endpoints
 *
 * Loads only the plugins the form endpoints need (nonce, progress, submit).
 * Cuts the CPU cost of these high-volume requests to about a third.
 *
 * This file ships with the theme, so the endpoint list stays in sync with the
 * form code. It must run before plugins load, so it is NOT loaded by the theme
 * itself, but by a loader in wp-content/mu-plugins/ (see mu-plugins/README.md).
 * Sites without the loader are not affected.
 *
 * Disable on a site: define( 'SUPT_LEAN_FORM_ENDPOINTS', false ); in wp-config.php,
 * or remove the loader.
 *
 * How: filters the active plugins list for these requests only, before plugins load.
 * Every write of the active plugins option is blocked during such a request, so the
 * reduced list can never be saved.
 *
 * Keep KEEP in sync when the form code starts to depend on another plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'SUPT_LEAN_FORM_ENDPOINTS' ) && ! SUPT_LEAN_FORM_ENDPOINTS ) {
	return;
}

// a standalone copy of an earlier version is active in mu-plugins (it used this class name)
if ( class_exists( 'SUPT_Lean_Form_Endpoints', false ) ) {
	return;
}

// only with the les-verts theme active: the endpoints and KEEP list are theme specific
if ( 'les-verts' !== get_option( 'template' ) ) {
	return;
}

final class Les_Verts_Lean_Form_Endpoints {
	/**
	 * Plugin directories (or single-file plugin names) to keep per endpoint.
	 * Everything else is skipped for that request.
	 * ACF Pro is always needed: the theme only loads its form module if ACF Pro is active.
	 */
	const KEEP = array(
		// Nonce + Limiter only use the options table
		'nonce'    => array( 'advanced-custom-fields-pro' ),
		// pll_get_post_translations(): adds the counts of the translated forms
		'progress' => array( 'advanced-custom-fields-pro', 'polylang-pro' ),
		// form definition and settings (ACF), language and translated messages (Polylang)
		'submit'   => array( 'advanced-custom-fields-pro', 'polylang-pro', 'theme-translation-for-polylang' ),
	);

	private static $endpoint = null;

	public static function init() {
		self::$endpoint = self::detect_endpoint();
		if ( null === self::$endpoint ) {
			return;
		}

		add_filter( 'option_active_plugins', array( __CLASS__, 'filter_plugins' ), PHP_INT_MAX );
		add_filter( 'site_option_active_sitewide_plugins', array( __CLASS__, 'filter_sitewide_plugins' ), PHP_INT_MAX );

		// never persist the reduced list
		add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'block_write' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_update_site_option_active_sitewide_plugins', array( __CLASS__, 'block_write' ), PHP_INT_MAX, 2 );

		if ( ! headers_sent() ) {
			header( 'X-SUPT-Lean: ' . self::$endpoint );
		}
	}

	/**
	 * Detect the endpoint from the raw request, before WordPress parses it.
	 * Only unprefixed /wp-json/ paths and ?rest_route= are matched, as language
	 * prefixes would need Polylang's rewrite rules.
	 */
	private static function detect_endpoint() {
		if ( 'cli' === PHP_SAPI ) {
			return null;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path   = (string) parse_url( $uri, PHP_URL_PATH );

		if ( 'GET' === $method ) {
			$route = null;
			if ( preg_match( '#^/wp-json(/supt-form/v1/.*)$#', $path, $m ) ) {
				$route = $m[1];
			} elseif ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
				$route = $_GET['rest_route'];
			}

			if ( null !== $route ) {
				$route = rtrim( $route, '/' );
				if ( '/supt-form/v1/nonce' === $route ) {
					return 'nonce';
				}
				if ( preg_match( '#^/supt-form/v1/progress/\d+$#', $route ) ) {
					return 'progress';
				}
			}

			return null;
		}

		if ( 'POST' === $method
		     && '/wp-admin/admin-ajax.php' === $path
		     && isset( $_REQUEST['action'] ) && 'supt_form_submit' === $_REQUEST['action'] ) {
			return 'submit';
		}

		return null;
	}

	private static function keep( $plugin_file ) {
		$slug = strtok( (string) $plugin_file, '/' );
		$slug = preg_replace( '/\.php$/', '', $slug );

		return in_array( $slug, self::KEEP[ self::$endpoint ], true );
	}

	public static function filter_plugins( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}

		return array_values( array_filter( $plugins, array( __CLASS__, 'keep' ) ) );
	}

	public static function filter_sitewide_plugins( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}

		return array_filter( $plugins, array( __CLASS__, 'keep' ), ARRAY_FILTER_USE_KEY );
	}

	public static function block_write( $value, $old_value ) {
		return $old_value;
	}
}

Les_Verts_Lean_Form_Endpoints::init();
