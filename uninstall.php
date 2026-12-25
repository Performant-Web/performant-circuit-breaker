<?php
/**
 * Uninstall: removes our options, transients and the log table on every site, keeping the log table
 * (with its version and the keep flag) when "keep data" is on (SPEC §14, §9 Data).
 *
 * @package Performant\CircuitBreaker
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Lifecycle.php';
Performant\CircuitBreaker\Lifecycle::uninstall();
