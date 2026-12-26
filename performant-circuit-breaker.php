<?php
/**
 * Plugin Name:       Performant Circuit Breaker
 * Description:       When a service your site calls is slow or down, stop calling it for a while, fail fast, and try again by itself. Watches first; blocks only when you say so.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-circuit-breaker
 *
 * @package Performant\CircuitBreaker
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The early loader may have loaded this file already, possibly by another path (a symlink).
if ( defined( 'PERFBREAKER_FILE' ) ) {
	return;
}

define( 'PERFBREAKER_VERSION', '0.1.0' );
define( 'PERFBREAKER_FILE', __FILE__ );
define( 'PERFBREAKER_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\CircuitBreaker\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\CircuitBreaker\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\CircuitBreaker\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\CircuitBreaker\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\CircuitBreaker\Lifecycle::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\CircuitBreaker\Plugin::class, 'boot' ) );
