<?php
/**
 * Player URL contract.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;
use Transcodely\WP\Contract\Player;

/**
 * Player page URL, script URL, complete_at handling.
 */
class PlayerTest extends TestCase {

	public function test_embed_url_without_token() {
		$this->assertSame( 'https://play.transcodely.com/v/vid_abc', Player::embed_url( 'https://play.transcodely.com/', 'vid_abc' ) );
	}

	public function test_embed_url_with_token_and_threshold() {
		$this->assertSame(
			'https://play.transcodely.com/v/vid_abc?token=ptk_a.b-c_d&complete_at=0.8',
			Player::embed_url( 'https://play.transcodely.com', 'vid_abc', 'ptk_a.b-c_d', 0.8 )
		);
	}

	public function test_script_url_is_versioned() {
		$this->assertSame( 'https://play.transcodely.com/player.v1.js', Player::script_url( 'https://play.transcodely.com/' ) );
	}

	public function test_normalize_complete_at() {
		$this->assertSame( 0.8, Player::normalize_complete_at( '0.8' ) );
		$this->assertSame( 1.0, Player::normalize_complete_at( 1 ) );
		$this->assertNull( Player::normalize_complete_at( '' ) );
		$this->assertNull( Player::normalize_complete_at( '0.05' ) );
		$this->assertNull( Player::normalize_complete_at( '1.5' ) );
		$this->assertNull( Player::normalize_complete_at( 'abc' ) );
	}
}
