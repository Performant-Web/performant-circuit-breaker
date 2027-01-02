<?php
/**
 * Covers Policy\PluginRules.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use ReflectionProperty;
use Performant\CircuitBreaker\Log\Requests;
use WP_Error;

/**
 * Covers PluginRules: save, validation, the filter and the unknown caller.
 */
class PluginRulesTest extends GateTestCase {

	/**
	 * How many times the stubbed caller was asked.
	 *
	 * @var int
	 */
	private $walks = 0;

	/**
	 * Rebuilds the Gate so the calling plugin is the one named.
	 *
	 * @param string $plugin Folder name the stub returns.
	 */
	private function call_as( string $plugin ): void {
		$this->observer->unregister();
		$this->gate->unregister();
		$this->walks    = 0;
		$this->gate     = new Gate(
			$this->store,
			$this->clock,
			null,
			function () use ( &$plugin ) {
				++$this->walks;
				return $plugin;
			}
		);
		$this->observer = new Observer( $this->store, $this->gate, $this->clock );
		$this->gate->register();
		$this->observer->register();
	}

	private function url( string $host = self::HOST ): string {
		return 'https://' . $host . '/x';
	}

	/**
	 * The row the Gate buffered last for the request log; Requests is final, so its buffer is read.
	 *
	 * @return array<string, mixed>
	 */
	private function newest_logged_row(): array {
		$buffer = perfbreaker_accessible( new ReflectionProperty( Requests::class, 'buffer' ) )->getValue( Plugin::requests() );
		return end( $buffer );
	}

	public function test_never_passes_that_plugin_while_another_is_paused() {
		$this->set_mode( 'all' );
		( new PluginRules() )->save(
			array(
				'good' => 'never',
				'bad'  => 'pause',
			)
		);
		$this->trip();
		$calls = $this->lab->calls( self::HOST );

		$this->call_as( 'good' );
		wp_remote_get( $this->url() );
		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ) );

		$this->call_as( 'bad' );
		$result = wp_remote_get( $this->url() );
		$this->assertSame( 'perfbreaker_open', $result->get_error_code() );
		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ) );
	}

	public function test_pause_in_mode_chosen_pauses_a_non_chosen_open_host_for_that_plugin_only() {
		$this->set_mode( 'chosen', array( 'other.example.test' ) );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		$this->trip();

		$this->call_as( 'bad' );
		$result = wp_remote_get( $this->url() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( self::HOST, $result->get_error_message() );
		$this->assertStringContainsString( 'bad', $result->get_error_message() );
		$this->assertStringContainsString( '5 minutes', $result->get_error_message() );
		$this->assertSame( 'bad', $result->get_error_data()['plugin'] );

		// The log is only buffered here (no table in this case), so read the newest buffered row.
		$logged = $this->newest_logged_row();
		$this->assertSame( 'blocked', $logged['result'] );
		$this->assertSame( 'bad', $logged['plugin'] );

		$calls = $this->lab->calls( self::HOST );
		$this->call_as( 'bystander' );
		wp_remote_get( $this->url() );
		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ) );
	}

	public function test_mode_off_blocks_nothing_even_for_a_paused_plugin() {
		$this->set_mode( 'off' );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		$this->trip();
		$calls = $this->lab->calls( self::HOST );

		$this->call_as( 'bad' );
		wp_remote_get( $this->url() );

		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ) );
	}

	public function test_a_pause_rule_never_blocks_the_built_in_or_owner_hosts() {
		$this->set_mode( 'all' );
		update_option( 'perfbreaker_never_block', array( 'hosts' => array( 'owner.example.test' ) ) );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		// The payment list ships empty until its issue lands; the filter stands in for a gateway host.
		add_filter(
			'perfbreaker_protected_hosts',
			static function ( $hosts ) {
				$hosts[] = 'api.stripe.com';
				return $hosts;
			}
		);
		$own = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( array( 'api.wordpress.org', $own, 'owner.example.test', 'api.stripe.com' ) as $host ) {
			$this->trip( $host );
		}
		$this->call_as( 'bad' );

		foreach ( array( 'api.wordpress.org', $own, 'owner.example.test', 'api.stripe.com' ) as $host ) {
			$calls = $this->lab->calls( $host );
			wp_remote_get( $this->url( $host ) );
			$this->assertSame( $calls + 1, $this->lab->calls( $host ), $host );
		}
	}

	public function test_an_unknown_caller_gets_the_mode_decision() {
		$this->set_mode( 'chosen', array( 'other.example.test' ) );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		$this->trip();
		$calls = $this->lab->calls( self::HOST );

		$this->call_as( '' );
		wp_remote_get( $this->url() );

		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ) );
	}

	public function test_a_closed_host_makes_no_stack_walk_and_no_query_even_with_rules() {
		$this->set_mode( 'all' );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		$this->lab->script( 'ok.example.test', array( 200 ) );
		wp_remote_get( $this->url( 'ok.example.test' ) );
		$this->store->persist();
		wp_load_alloptions();
		$this->call_as( 'bad' );

		$queries = QueryCounter::count(
			function () {
				wp_remote_get( $this->url( 'ok.example.test' ) );
			}
		);

		$this->assertSame( 0, $this->walks );
		$this->assertSame( 0, $queries );
	}

	public function test_an_open_host_with_no_rules_makes_no_stack_walk() {
		$this->set_mode( 'all' );
		$this->trip();
		$this->call_as( 'bad' );

		wp_remote_get( $this->url() );

		$this->assertSame( 0, $this->walks );
	}

	public function test_a_trial_due_for_a_paused_plugin_is_the_one_trial() {
		$this->set_mode( 'all' );
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		$this->trip();
		$this->call_as( 'bad' );
		$this->clock->advance( 600 );
		$this->lab->script( self::HOST, array( 200 ) );
		$calls  = $this->lab->calls( self::HOST );
		$nested = null;
		// Fires inside the trial's own call, before the Observer ends it: a second call now must not reach the network.
		$second = function ( $response, $context, $class_name, $args, $url ) use ( &$nested ) {
			if ( null !== $nested || 'response' !== $context || $this->url() !== $url ) {
				return;
			}
			// Mark it before the call, so the nested answer does not re-enter this listener.
			$nested = true;
			$nested = wp_remote_get( $this->url() );
		};
		add_action( 'http_api_debug', $second, 1, 5 );

		wp_remote_get( $this->url() );
		remove_action( 'http_api_debug', $second, 1 );

		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ), 'Only the trial reached the network.' );
		$this->assertInstanceOf( WP_Error::class, $nested );
		$this->assertSame( 'perfbreaker_open', $nested->get_error_code() );
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertCount( 0, $record['failures'] );
	}

	public function test_a_never_call_to_an_open_due_host_keeps_its_timeout_and_the_trial_lock() {
		$this->set_mode( 'all' );
		( new PluginRules() )->save( array( 'good' => 'never' ) );
		$this->trip();
		$this->clock->advance( 600 );
		$this->call_as( 'good' );
		$this->lab->script( self::HOST, array( 200 ) );

		wp_remote_get( $this->url(), array( 'timeout' => 10 ) );

		$args = $this->lab->last_args( self::HOST );
		$this->assertSame( 10, $args['timeout'], 'A never call keeps its own timeout, not the trial cap.' );
		$this->assertTrue( $this->store->acquire_lock( self::HOST ), 'A never call does not take the trial lock.' );
	}

	public function test_a_valid_list_saves_and_reads_back() {
		$list = array(
			'woocommerce' => 'never',
			'a.b-c_d'     => 'pause',
		);
		$this->assertTrue( ( new PluginRules() )->save( $list ) );
		$rules = new PluginRules();
		$this->assertSame( 'never', $rules->rule_for( 'woocommerce' ) );
		$this->assertSame( 'pause', $rules->rule_for( 'a.b-c_d' ) );
		$this->assertSame( 'none', $rules->rule_for( 'other' ) );
		$this->assertTrue( $rules->has_any() );
	}

	public function test_none_removes_an_entry() {
		$rules = new PluginRules();
		$rules->save(
			array(
				'a' => 'never',
				'b' => 'pause',
			)
		);
		$rules->save(
			array(
				'a' => 'none',
				'b' => 'pause',
			)
		);
		$this->assertSame( array( 'b' => 'pause' ), ( new PluginRules() )->stored() );
	}

	public function test_a_missing_key_reads_as_no_rules() {
		update_option(
			Mode::OPTION,
			array(
				'mode'   => 'all',
				'chosen' => array(),
			)
		);
		$rules = new PluginRules();
		$this->assertFalse( $rules->has_any() );
		$this->assertSame( 'none', $rules->rule_for( 'x' ) );
	}

	public function test_an_unknown_caller_always_has_no_rule() {
		( new PluginRules() )->save( array( 'a' => 'never' ) );
		$this->assertSame( 'none', ( new PluginRules() )->rule_for( '' ) );
	}

	/**
	 * A bad list is refused and the option stays as it was.
	 *
	 * @dataProvider bad_lists
	 * @param array $bad A list that must be refused.
	 */
	public function test_a_bad_list_is_refused_and_nothing_changes( array $bad ) {
		( new PluginRules() )->save( array( 'keep' => 'never' ) );
		$before = wp_json_encode( get_option( Mode::OPTION ) );

		$result = ( new PluginRules() )->save( $bad );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfbreaker_invalid_plugin_rules', $result->get_error_code() );
		$this->assertSame( $before, wp_json_encode( get_option( Mode::OPTION ) ) );
	}

	public function bad_lists(): array {
		$many = array();
		for ( $i = 0; $i < 201; $i++ ) {
			$many[ 'p' . $i ] = 'never';
		}
		return array(
			'unknown choice' => array( array( 'a' => 'block' ) ),
			'slash'          => array( array( 'a/b' => 'never' ) ),
			'backslash'      => array( array( 'a\\b' => 'never' ) ),
			'dot dot'        => array( array( '..' => 'never' ) ),
			'dot'            => array( array( '.' => 'never' ) ),
			'too long'       => array( array( str_repeat( 'a', 101 ) => 'never' ) ),
			'too many'       => array( $many ),
			'good and bad'   => array(
				array(
					'ok'  => 'never',
					'x y' => 'pause',
				),
			),
		);
	}

	public function test_the_filter_can_add_a_rule_and_invalid_entries_are_dropped() {
		$add   = static fn( $rules ) => $rules + array(
			'added' => 'pause',
			'a/b'   => 'never',
			'bad'   => 'zzz',
		);
		add_filter( 'perfbreaker_plugin_rules', $add );
		$rules = new PluginRules();
		$used  = $rules->rules();
		remove_filter( 'perfbreaker_plugin_rules', $add );

		$this->assertSame( array( 'added' => 'pause' ), $used );
		$this->assertSame( 'pause', $rules->rule_for( 'added' ) );
	}
}
