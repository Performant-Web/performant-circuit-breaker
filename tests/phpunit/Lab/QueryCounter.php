<?php
/**
 * Counts the database queries a callback runs, for the "+0 queries" tests (SPEC §10).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests\Lab;

/**
 * Measures queries with $wpdb's own counter.
 */
class QueryCounter {

	/**
	 * Runs a callback and returns how many queries it ran.
	 *
	 * @param callable $callback Code to measure.
	 * @return int
	 */
	public static function count( callable $callback ): int {
		global $wpdb;

		$before = (int) $wpdb->num_queries;
		$callback();

		return (int) $wpdb->num_queries - $before;
	}
}
