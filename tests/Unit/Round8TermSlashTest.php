<?php
/**
 * Tests for bringing back a term whose name holds a backslash.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Functions;

final class Round8TermSlashTest extends LeftoversTestCase {

	public function test_a_recreated_term_keeps_its_backslash(): void {
		$saved = '';
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( false );
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		// Like WordPress, which unslashes the name before it saves it.
		Functions\when( 'wp_insert_term' )->alias(
			static function ( $name ) use ( &$saved ) {
				$saved = stripslashes( $name );
				return array(
					'term_id'          => 3,
					'term_taxonomy_id' => 3,
				);
			}
		);

		$method = new \ReflectionMethod( Trash::class, 'term_taxonomy_for' );
		$method->setAccessible( true );
		$method->invoke( ( new \ReflectionClass( Trash::class ) )->newInstanceWithoutConstructor(), 'category', 'ac-dc', 'AC\\DC' );

		$this->assertSame( 'AC\\DC', $saved );
	}
}
