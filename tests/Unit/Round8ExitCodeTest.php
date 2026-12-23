<?php
/**
 * Tests for the exit code of a restore that left items behind.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Cli\Command;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;

require_once dirname( __DIR__ ) . '/Stubs/wpcli.php';

final class Round8ExitCodeTest extends LeftoversTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	public function test_a_partial_restore_fails_the_command(): void {
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldReceive( 'restore' )->andReturn(
			array(
				'restored' => array( array( 'id' => 1 ) ),
				'failed'   => array( array( 'message' => 'A table with that name exists.' ) ),
			)
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Restored 1 items. 1 could not be restored.' );

		( new Command( \Mockery::mock( Scanner::class ), $trash, \Mockery::mock( Ledger::class ) ) )->restore( array( 'b1' ), array() );
	}

	public function test_a_network_restore_with_a_failed_site_exits_with_1(): void {
		\Brain\Monkey\Functions\when( 'is_multisite' )->justReturn( true );
		foreach ( array( 'switch_to_blog', 'restore_current_blog', 'update_site_option' ) as $name ) {
			\Brain\Monkey\Functions\when( $name )->justReturn( true );
		}
		\Brain\Monkey\Functions\when( 'get_site_option' )->justReturn( array( 'trashed' => array( 'acme' => array( 2 => 'b2' ) ) ) );
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldReceive( 'restore' )->andReturn( new \WP_Error( 'no', 'No.' ) );
		$scanner = \Mockery::mock( Scanner::class );
		$network = new \AryanX\Axle\Leftovers\Network( $scanner, $trash, \Mockery::mock( Ledger::class ) );
		$command = new Command( $scanner, $trash, \Mockery::mock( Ledger::class ), null, null, $network );

		$this->expectExceptionMessage( 'Halt 1' );

		$command->network( array( 'restore', 'acme' ), array() );
	}
}
