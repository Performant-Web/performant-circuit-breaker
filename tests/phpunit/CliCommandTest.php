<?php
/**
 * Covers the WP-CLI command bodies.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostRow;
use Performant\CircuitBreaker\Cli\Command;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use WP_Error;
use WP_UnitTestCase;

/**
 * The list, try, reset and mode bodies.
 */
class CliCommandTest extends WP_UnitTestCase {

	const HOST = 'a.example.test';

	/**
	 * The scripted network.
	 *
	 * @var HttpLab
	 */
	private $lab;

	public function set_up() {
		parent::set_up();
		delete_option( Mode::OPTION );
		delete_option( 'perfbreaker_never_block' );
		foreach ( array_keys( Plugin::store()->all() ) as $host ) {
			Plugin::store()->forget( $host );
		}
		$this->lab = new HttpLab();
		$this->lab->install();
	}

	public function tear_down() {
		Plugin::store()->release_lock( self::HOST );
		foreach ( array_keys( Plugin::store()->all() ) as $host ) {
			Plugin::store()->forget( $host );
		}
		$this->lab->reset();
		parent::tear_down();
	}

	private function put( string $host, string $state, int $last_error_at ): void {
		Plugin::store()->put(
			$host,
			array_merge(
				Store::fresh_record(),
				array(
					'state'         => $state,
					'last_error_at' => $last_error_at,
					'pause'         => 'open' === $state ? 300 : 0,
					'next_trial_at' => 'open' === $state ? time() + 300 : 0,
				)
			)
		);
	}

	private function fields( array $row ): array {
		return array_intersect_key( $row, array_flip( Command::FIELDS ) );
	}

	public function test_list_orders_like_the_screen() {
		( new Mode() )->update( 'all' );
		$this->put( 'a.example.test', 'closed', 100 );
		$this->put( 'b.example.test', 'open', 50 );
		$this->put( 'api.wordpress.org', 'open', 200 );

		$rows = Command::list_rows();

		$this->assertSame( array( 'b.example.test', 'api.wordpress.org', 'a.example.test' ), array_column( $rows, 'host' ) );
		foreach ( $rows as $row ) {
			$record = Plugin::store()->get( $row['host'] );
			$this->assertSame( $this->fields( HostRow::from_record( $row['host'], $record ) ), $row );
		}
	}

	public function test_list_with_no_records_is_empty() {
		$this->assertSame( array(), Command::list_rows() );
	}

	public function test_empty_message_is_only_for_the_table() {
		$this->assertSame( 'No outside calls recorded yet.', Command::empty_message( 'table' ) );
		foreach ( array( 'json', 'csv', 'yaml', 'count' ) as $format ) {
			$this->assertNull( Command::empty_message( $format ), $format );
		}
	}

	public function test_try_success_makes_one_call() {
		$this->put( self::HOST, 'open', 0 );

		$result = Command::try_host( self::HOST );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 1, $this->lab->calls( self::HOST ) );
		$this->assertStringContainsString( 'Status: watching.', $result['lines'][0] );
	}

	public function test_try_timeout_fails() {
		$this->put( self::HOST, 'open', 0 );
		$this->lab->script( self::HOST, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );

		$result = Command::try_host( self::HOST );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( 1, $this->lab->calls( self::HOST ) );
		$this->assertStringContainsString( 'did not answer', $result['lines'][0] );
	}

	public function test_try_bad_host_and_held_lock_fail_without_a_call() {
		$this->assertFalse( Command::try_host( 'bad host' )['ok'] );

		$this->put( self::HOST, 'open', 0 );
		Plugin::store()->acquire_lock( self::HOST );
		$this->assertFalse( Command::try_host( self::HOST )['ok'] );
		$this->assertSame( 0, $this->lab->calls( self::HOST ) );
	}

	public function test_reset_closes_the_host_and_fires_once() {
		$this->put( self::HOST, 'open', 0 );
		$fired = 0;
		$count = function ( $host, $event ) use ( &$fired ) {
			if ( 'reset' === $event ) {
				++$fired;
			}
		};
		add_action( 'perfbreaker_transition', $count, 10, 2 );

		$result = Command::reset_host( self::HOST );
		remove_action( 'perfbreaker_transition', $count, 10 );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 1, $fired );
		$this->assertSame( 'closed', Plugin::store()->get( self::HOST )['state'] );
		$this->assertFalse( Command::reset_host( 'unknown.example.test' )['ok'] );
	}

	public function test_reset_while_a_trial_runs_fails_and_changes_nothing() {
		$this->put( self::HOST, 'open', 0 );
		$before = Plugin::store()->get( self::HOST );
		Plugin::store()->acquire_lock( self::HOST );

		$result = Command::reset_host( self::HOST );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'already under way', $result['lines'][0] );
		$this->assertSame( $before, Plugin::store()->get( self::HOST ) );
	}

	public function test_mode_saves_and_rejects() {
		$this->assertTrue( Command::mode_command( 'chosen', 'a.example.test' )['ok'] );
		$mode = new Mode();
		$this->assertSame( 'chosen', $mode->current() );
		$this->assertSame( array( 'a.example.test' ), $mode->chosen() );

		$this->assertFalse( Command::mode_command( 'everything', null )['ok'] );
		$this->assertFalse( Command::mode_command( 'all', 'a.example.test' )['ok'] );
		$this->assertSame( 'chosen', ( new Mode() )->current() );
		$this->assertSame( array( 'chosen', 'a.example.test' ), Command::mode_command( null, null )['lines'] );
	}
}
