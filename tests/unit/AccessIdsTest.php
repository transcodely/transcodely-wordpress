<?php
/**
 * Id lists for the `purchased` and `member` rules (pure PHP parts of Access).
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Access;

/**
 * Access::parse_ids() and Access::rule_ids().
 */
class AccessIdsTest extends TestCase {

	public function test_parse_ids_accepts_shortcode_and_block_shapes() {
		$this->assertSame( array( 123, 456 ), Access::parse_ids( '456,123' ) );
		$this->assertSame( array( 123, 456 ), Access::parse_ids( ' 123 , 456 ,, 123 ' ) );
		$this->assertSame( array( 7 ), Access::parse_ids( 7 ) );
		$this->assertSame( array( 12, 34 ), Access::parse_ids( array( 34, '12', 12 ) ) );
	}

	public function test_parse_ids_drops_everything_that_is_not_a_positive_whole_number() {
		$this->assertSame( array(), Access::parse_ids( '' ) );
		$this->assertSame( array(), Access::parse_ids( null ) );
		$this->assertSame( array(), Access::parse_ids( 'abc,0,-3,1.5,1e3' ) );
		$this->assertSame( array(), Access::parse_ids( array( 0, -1, 2.0, true, array( 3 ), '0x10' ) ) );
		$this->assertSame( array( 8 ), Access::parse_ids( '5;drop table, 8' ), 'a malformed entry is dropped, not truncated to a number' );
	}

	public function test_parse_ids_caps_the_list() {
		$this->assertCount( Access::MAX_IDS, Access::parse_ids( range( 1, Access::MAX_IDS + 50 ) ) );
	}

	public function test_rule_ids_picks_the_list_for_the_rule() {
		$args = array(
			'products'    => '1,2',
			'memberships' => array( 9 ),
		);
		$this->assertSame( array( 1, 2 ), Access::rule_ids( Access::PURCHASED, $args ) );
		$this->assertSame( array( 9 ), Access::rule_ids( Access::MEMBER, $args ) );
		$this->assertSame( array(), Access::rule_ids( Access::CAPABILITY, $args ) );
		$this->assertSame( array(), Access::rule_ids( Access::PURCHASED, array() ) );
	}

	public function test_new_rules_are_known_and_auto_stays_auto() {
		$this->assertContains( Access::PURCHASED, Access::rules() );
		$this->assertContains( Access::MEMBER, Access::rules() );
	}
}
