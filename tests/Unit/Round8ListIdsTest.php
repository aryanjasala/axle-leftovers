<?php
/**
 * Tests for --format=ids on the two lists.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Cli\Command;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;

require_once dirname( __DIR__ ) . '/Stubs/wpcli.php';

final class Round8ListIdsTest extends LeftoversTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$lines = array();
	}

	public function test_list_prints_the_item_ids(): void {
		$scanner = \Mockery::mock( Scanner::class );
		$scanner->shouldReceive( 'detect_removed_outside' );
		$scanner->shouldReceive( 'needs_scan' )->andReturn( false );
		$scanner->shouldReceive( 'is_running' )->andReturn( false );
		$item = array(
			'type'       => 'option',
			'owner'      => 'acme',
			'confidence' => 'certain',
			'rows'       => 1,
			'bytes'      => 10,
			'autoload'   => false,
			'refs'       => array(),
		);
		$scanner->shouldReceive( 'items' )->andReturn(
			array(
				$item + array( 'id' => 'option:acme_a', 'name' => 'acme_a' ),
				$item + array( 'id' => 'option:acme_b', 'name' => 'acme_b' ),
			)
		);

		( new Command( $scanner, \Mockery::mock( Trash::class ), \Mockery::mock( Ledger::class ) ) )->list_( array(), array( 'format' => 'ids' ) );

		$this->assertSame( array( array( 'line', 'option:acme_a option:acme_b' ) ), \WP_CLI::$lines );
	}

	public function test_trash_list_prints_the_trash_ids(): void {
		$row   = array(
			'batch_id'        => 'b1',
			'item_type'       => 'option',
			'name'            => 'acme_a',
			'owner_slug'      => 'acme',
			'owner_name'      => 'Acme',
			'confidence'      => 'certain',
			'scope'           => 'site',
			'status'          => 'trashed',
			'rows_count'      => 1,
			'size_bytes'      => 10,
			'export_path'     => '',
			'trashed_gmt'     => '2026-10-30 10:00:00',
			'purge_after_gmt' => '2026-11-30 10:00:00',
			'user_id'         => 1,
			'payload'         => '',
			'trash_location'  => '',
			'restored_gmt'    => null,
		);
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldReceive( 'rows' )->andReturn( array( $row + array( 'id' => 4 ), $row + array( 'id' => 5 ) ) );

		( new Command( \Mockery::mock( Scanner::class ), $trash, \Mockery::mock( Ledger::class ) ) )->trash( array( 'list' ), array( 'format' => 'ids' ) );

		$this->assertSame( array( array( 'line', '4 5' ) ), \WP_CLI::$lines );
	}
}
