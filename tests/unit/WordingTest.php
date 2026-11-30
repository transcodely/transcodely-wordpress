<?php
/**
 * Viewer progress is described as "played", never "watched": the player counts playback,
 * not attention. Checks the texts a site owner reads before installing.
 *
 * @package Transcodely
 */

namespace Transcodely\WP\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Wording of the plugin header and the readme.
 */
class WordingTest extends TestCase {

	/**
	 * Files a site owner reads.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function texts() {
		return array(
			'plugin header' => array( 'transcodely.php' ),
			'readme.txt'    => array( 'readme.txt' ),
			'README.md'     => array( 'README.md' ),
			'reference'     => array( 'docs/reference.md' ),
		);
	}

	/**
	 * @dataProvider texts
	 * @param string $file File relative to the plugin root.
	 */
	public function test_progress_is_never_called_watched( $file ) {
		$text = (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
		$this->assertNotSame( '', $text );
		$this->assertSame( 0, preg_match( '/\bwatched\b|\bverified watch\b|\bwatch time\b/i', $text ), $file . ' describes progress as watched' );
	}
}
