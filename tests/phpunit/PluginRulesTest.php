<?php
/**
 * Covers Policy\PluginRules.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\PluginRules;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers PluginRules: save, validation, the filter and the unknown caller.
 */
class PluginRulesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Mode::OPTION );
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
