<?php
/**
 * Only read-only abilities.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Abilities;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Functions;

/**
 * The abilities read; nothing that changes the site is exposed.
 */
final class AbilitiesReadOnlyTest extends LeftoversTestCase {

	/**
	 * Registers the abilities and returns what was registered.
	 *
	 * @return array
	 */
	private function registered(): array {
		$registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( $name, $args ) use ( &$registered ) {
				$registered[ $name ] = $args;
			}
		);

		( new Abilities( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ) ) )->register_abilities();

		return $registered;
	}

	public function test_exactly_the_six_read_abilities_are_registered(): void {
		$this->assertSame(
			array( 'axle-leftovers/list-leftovers', 'axle-leftovers/get-item', 'axle-leftovers/get-observation', 'axle-leftovers/list-trash', 'axle-leftovers/preview-reinstall', 'axle-leftovers/get-settings' ),
			array_keys( $this->registered() )
		);
	}

	public function test_every_ability_is_read_only_and_public(): void {
		foreach ( $this->registered() as $name => $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'], $name );
			$this->assertTrue( $args['meta']['mcp']['public'], $name );
			$this->assertArrayNotHasKey( 'destructive', array_filter( $args['meta']['annotations'] ), $name );
		}
	}

	public function test_the_permission_callback_needs_the_plugin_capability(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'manage_options' === $cap;
			}
		);
		$registered = $this->registered();

		$this->assertTrue( $registered['axle-leftovers/list-leftovers']['permission_callback']() );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( $registered['axle-leftovers/list-trash']['permission_callback']() );
	}
}
