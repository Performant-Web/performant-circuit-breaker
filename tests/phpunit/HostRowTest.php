<?php
/**
 * Covers the shared host row.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostRow;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\State\Store;
use WP_UnitTestCase;

/**
 * The four status values.
 */
class HostRowTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Mode::OPTION );
		delete_option( 'perfbreaker_never_block' );
	}

	private function open(): array {
		return array_merge( Store::fresh_record(), array( 'state' => 'open' ) );
	}

	public function test_closed_host_is_watching() {
		$row = HostRow::from_record( 'api.example.test', Store::fresh_record() );
		$this->assertSame( 'watching', $row['status'] );
		$this->assertNull( $row['protected'] );
	}

	public function test_open_host_is_would_pause_when_mode_is_off() {
		$this->assertSame( 'would_pause', HostRow::from_record( 'api.example.test', $this->open() )['status'] );
	}

	public function test_open_host_is_paused_when_mode_blocks_it() {
		( new Mode() )->update( 'all' );
		$this->assertSame( 'paused', HostRow::from_record( 'api.example.test', $this->open() )['status'] );
	}

	public function test_open_wordpress_org_is_never_blocked_even_in_mode_all() {
		( new Mode() )->update( 'all' );
		$row = HostRow::from_record( 'api.wordpress.org', $this->open() );
		$this->assertSame( 'never_blocked', $row['status'] );
		$this->assertSame( 'wordpress_org', $row['protected'] );
	}
}
