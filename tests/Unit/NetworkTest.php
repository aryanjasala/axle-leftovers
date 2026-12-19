<?php
/**
 * The network sweep.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Network;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * What the sweep keeps, which sites it visits, and what it refuses.
 */
final class NetworkTest extends LeftoversTestCase {

	private function network(): Network {
		return new Network( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ), new Ledger() );
	}

	private function sites(): array {
		return array(
			2 => array(
				'label'   => 'a.example/one',
				'owners'  => array(
					'acme' => array( 'name' => 'Acme', 'confidence' => 'certain', 'items' => 3, 'bytes' => 1000 ),
				),
				'unknown' => 0,
			),
			5 => array(
				'label'   => 'a.example/two',
				'owners'  => array(
					'acme' => array( 'name' => 'Acme', 'confidence' => 'likely', 'items' => 2, 'bytes' => 500 ),
					'beta' => array( 'name' => 'Beta', 'confidence' => 'certain', 'items' => 1, 'bytes' => 10 ),
				),
				'unknown' => 4,
			),
		);
	}

	public function test_aggregate_groups_by_owner_and_keeps_the_lowest_confidence(): void {
		$owners = Network::aggregate( $this->sites() );

		$this->assertSame( array( 'acme', 'beta' ), array_keys( $owners ) );
		$this->assertSame( 5, $owners['acme']['items'] );
		$this->assertSame( 1500, $owners['acme']['bytes'] );
		$this->assertSame( 'likely', $owners['acme']['confidence'] );
		$this->assertSame( array( 2, 5 ), array_keys( $owners['acme']['sites'] ) );
		$this->assertSame( 'a.example/two', $owners['acme']['sites'][5]['label'] );
	}

	public function test_state_has_defaults_and_keeps_stored_values(): void {
		Functions\when( 'get_site_option' )->justReturn( array( 'status' => 'running', 'queue' => array( 3 ) ) );

		$state = Network::state();

		$this->assertSame( 'running', $state['status'] );
		$this->assertSame( array( 3 ), $state['queue'] );
		$this->assertSame( array(), $state['sites'] );
		$this->assertSame( array(), $state['trashed'] );
	}

	public function test_sites_come_from_get_sites_and_the_filter_is_cleaned(): void {
		Functions\when( 'get_sites' )->justReturn( array( 1, 2, 3 ) );
		Filters\expectApplied( 'axle_leftovers_network_sites' )->once()->with( array( 1, 2, 3 ) )->andReturn( array( '3', 0, 2, 2, 'x' ) );

		$this->assertSame( array( 3, 2 ), $this->network()->site_ids() );
	}

	public function test_the_site_limit_is_clamped(): void {
		Filters\expectApplied( 'axle_leftovers_network_site_limit' )->once()->with( 500 )->andReturn( -4 );
		Functions\expect( 'get_sites' )->once()->with( \Mockery::on( static function ( $args ) {
			return 1 === $args['number'];
		} ) )->andReturn( array( 1 ) );

		$this->assertSame( array( 1 ), $this->network()->site_ids() );
	}

	public function test_forget_site_drops_its_summary_and_queue_entry(): void {
		Functions\when( 'get_site_option' )->justReturn( array( 'sites' => $this->sites(), 'queue' => array( 2, 5 ), 'trashed' => array( 'acme' => array( 2 => 'b1' ) ) ) );
		$saved = null;
		Functions\when( 'update_site_option' )->alias(
			static function ( $name, $value ) use ( &$saved ) {
				$saved = $value;
				return true;
			}
		);

		$this->network()->forget_site( (object) array( 'blog_id' => 5 ) );

		$this->assertSame( array( 2 ), array_keys( $saved['sites'] ) );
		$this->assertSame( array( 2 ), $saved['queue'] );
	}

	public function test_trash_owner_refuses_an_owner_no_site_has(): void {
		Functions\when( 'get_site_option' )->justReturn( array( 'sites' => $this->sites() ) );

		$result = $this->network()->trash_owner( 'nobody' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_leftovers_network_empty', $result->get_error_code() );
	}

	public function test_restore_owner_refuses_when_nothing_was_trashed(): void {
		Functions\when( 'get_site_option' )->justReturn( array( 'sites' => $this->sites() ) );

		$this->assertInstanceOf( \WP_Error::class, $this->network()->restore_owner( 'acme' ) );
	}

	public function test_import_removed_copies_only_removed_entries_that_are_missing(): void {
		$ledger = new Ledger();
		$entry  = array(
			'slug'              => 'acme',
			'plugin_file'       => 'acme/acme.php',
			'name'              => 'Acme',
			'version'           => '1.0',
			'first_seen_gmt'    => '2026-01-01 00:00:00',
			'last_seen_gmt'     => '2026-02-01 00:00:00',
			'removed_gmt'       => '2026-03-01 00:00:00',
			'removed_how'       => 'admin',
			'sources'           => array( 'static' ),
			'signature'         => null,
			'signature_version' => '1.0',
		);

		$this->assertTrue( $ledger->import_removed( $entry ) );
		$this->assertFalse( $ledger->import_removed( $entry ), 'An existing entry is kept.' );
		$this->assertFalse( $ledger->import_removed( array_merge( $entry, array( 'slug' => 'live', 'removed_gmt' => null ) ) ), 'An installed plugin is not copied.' );
	}
}
