<?php
/**
 * A clock tests can move forward by hand, passed where a class takes a `callable $now`.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests\Lab;

/**
 * Returns a Unix time that only changes when a test advances it.
 */
class TestClock {

	/**
	 * Current Unix time.
	 *
	 * @var int
	 */
	private $now;

	/**
	 * Starts the clock.
	 *
	 * @param int $start Unix time to start at (default 2026-01-01 00:00 UTC).
	 */
	public function __construct( int $start = 1767225600 ) {
		$this->now = $start;
	}

	/**
	 * Current Unix time.
	 *
	 * @return int
	 */
	public function __invoke(): int {
		return $this->now;
	}

	/**
	 * Moves the clock forward.
	 *
	 * @param int $seconds Seconds to add.
	 */
	public function advance( int $seconds ) {
		$this->now += $seconds;
	}
}
