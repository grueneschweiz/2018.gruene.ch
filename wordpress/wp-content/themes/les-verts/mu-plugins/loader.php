<?php
/**
 * Plugin Name: Les Verts Lean Form Endpoints
 * Description: Loads only the plugins the form endpoints need (nonce, progress, submit). The logic ships with the les-verts theme.
 *
 * Copy this file to wp-content/mu-plugins/les-verts-lean-form-endpoints.php to enable it on a site.
 * Remove it to disable. Does nothing if the theme file is missing (e.g. during a theme sync).
 */

$supt_lean_form_endpoints = WP_CONTENT_DIR . '/themes/les-verts/mu-plugins/lean-form-endpoints.php';
if ( is_readable( $supt_lean_form_endpoints ) ) {
	require_once $supt_lean_form_endpoints;
}
unset( $supt_lean_form_endpoints );
