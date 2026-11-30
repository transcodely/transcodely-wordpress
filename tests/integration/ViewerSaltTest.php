<?php
/**
 * The site salt is created once and never overwritten by a concurrent request.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use Transcodely\WP\Viewer;

/**
 * Salt creation.
 */
class ViewerSaltTest extends Test_Case {

	public function test_salt_is_created_once_and_stable() {
		delete_option( Viewer::SALT_OPTION );
		$salt = Viewer::salt();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $salt );
		$this->assertSame( $salt, Viewer::salt() );
	}

	public function test_concurrent_first_request_does_not_overwrite_the_other_salt() {
		// Another request already stored its salt, but this request read the option before that happened.
		$theirs = str_repeat( 'ab', 32 );
		delete_option( Viewer::SALT_OPTION );
		add_option( Viewer::SALT_OPTION, $theirs, '', false );

		$stale  = true;
		$filter = static function ( $pre ) use ( &$stale ) {
			if ( $stale ) {
				$stale = false;
				return ''; // The first read sees no salt yet.
			}
			return $pre;
		};
		add_filter( 'pre_option_' . Viewer::SALT_OPTION, $filter );
		$ours = Viewer::salt();
		remove_filter( 'pre_option_' . Viewer::SALT_OPTION, $filter );

		$this->assertSame( $theirs, $ours, 'agrees with the salt the other request stored' );
		$this->assertSame( $theirs, get_option( Viewer::SALT_OPTION ), 'and did not overwrite it' );
	}
}
