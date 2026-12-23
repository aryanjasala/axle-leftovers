<?php
/**
 * Tests for --format=csv|json|yaml|count: nothing but the list on standard output.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Cli\Command;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;

require_once dirname( __DIR__ ) . '/Stubs/wpcli.php';

final class Round8ListMessagesTest extends LeftoversTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	public function test_observe_as_json_prints_the_list_alone(): void {
		\Brain\Monkey\Functions\when( 'get_option' )->justReturn( array() );

		( new Command( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ), \Mockery::mock( Ledger::class ) ) )->observe( array(), array( 'format' => 'json' ) );

		$this->assertSame( array( 'table' ), array_column( \WP_CLI::$lines, 0 ) );
	}

	public function test_preview_as_count_prints_the_count_alone(): void {
		\Brain\Monkey\Functions\when( 'get_option' )->justReturn( array() );
		\Brain\Monkey\Functions\when( 'get_plugins' )->justReturn( array( 'acme/acme.php' => array() ) );
		\Brain\Monkey\Functions\when( 'size_format' )->justReturn( '0 B' );
		\Brain\Monkey\Functions\when( 'wp_roles' )->justReturn( (object) array( 'roles' => array() ) );
		\Brain\Monkey\Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => sys_get_temp_dir() . '/axle-round8-none' ) );
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'seen_all' )->andReturn( array() );

		( new Command( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ), $ledger ) )->preview( array( 'acme' ), array( 'format' => 'count' ) );

		$this->assertSame( array( 'table' ), array_column( \WP_CLI::$lines, 0 ) );
	}
}
