<?php
/**
 * The markup the screen helpers may print.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Admin\Display;
use Brain\Monkey\Functions;

/**
 * Helper markup is filtered at the point it is echoed.
 */
final class DisplayKsesTest extends LeftoversTestCase {

	public function test_the_allowed_list_is_tight(): void {
		$allowed = Display::allowed_html();

		$this->assertArrayHasKey( 'time', $allowed );
		$this->assertSame( array( 'class' => true, 'datetime' => true, 'title' => true ), $allowed['time'] );
		foreach ( array( 'script', 'style', 'iframe', 'img', 'form', 'input', 'a' ) as $tag ) {
			$this->assertArrayNotHasKey( $tag, $allowed, $tag );
		}
		foreach ( $allowed as $tag => $attributes ) {
			$this->assertSame( array(), array_diff( array_keys( $attributes ), array( 'class', 'datetime', 'title' ) ), $tag );
		}
	}
}
