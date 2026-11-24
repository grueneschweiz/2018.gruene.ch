<?php

namespace SUPT;

/**
 * Slow down the admin heartbeat from 15 s (10 s in the editor) to 60 s.
 *
 * Every heartbeat is a full WordPress request (measured 2026-11-24: about
 * 0.75 s CPU each). An open editor tab therefore used about 8% of a CPU core
 * and competes with visitors. Post locks and autosave keep working, just
 * with less frequent checks.
 */
add_filter( 'heartbeat_settings', function ( $settings ) {
	$settings['interval'] = 60;

	return $settings;
} );
