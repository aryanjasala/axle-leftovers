<?php
/**
 * The preview before a plugin is deleted, and the clean-up after.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Attribution;
use AryanX\Axle\Leftovers\Deletion;
use AryanX\Axle\Leftovers\Inventory;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Schema;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * What the preview counts, and what moves to the trash.
 */
final class DeletionTest extends LeftoversTestCase {

	/** @var array */
	private $store = array();

	/** @var int */
	private $blog = 1;

	/** @var int[] */
	private $stack = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store = array();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return $this->store[ $name ] ?? $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->store[ 't_' . $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->store[ 't_' . $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'size_format' )->returnArg();
	}

	private function deletion( $scanner = null, $trash = null, $ledger = null, $inventory = null ): Deletion {
		return new Deletion( $scanner ?? \Mockery::mock( Scanner::class ), $trash ?? \Mockery::mock( Trash::class ), $ledger ?? \Mockery::mock( Ledger::class ), $inventory ?? \Mockery::mock( Inventory::class ) );
	}

	public function test_the_preview_counts_what_the_plugin_wrote_and_still_exists(): void {
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'seen_all' )->andReturn(
			array(
				'table'  => array(
					'wp_acme_log'   => array( 'owner' => 'acme', 'first_seen' => '', 'evidence' => 'activation' ),
					'wp_acme_gone'  => array( 'owner' => 'acme', 'first_seen' => '', 'evidence' => 'activation' ),
					'wp_other_log'  => array( 'owner' => 'other', 'first_seen' => '', 'evidence' => 'activation' ),
				),
				'cron'   => array( 'acme_sync' => array( 'owner' => 'acme', 'first_seen' => '', 'evidence' => 'runtime' ) ),
				'option' => array( 'siteurl' => array( 'owner' => 'acme', 'first_seen' => '', 'evidence' => 'runtime' ) ),
			)
		);
		$inventory = \Mockery::mock( Inventory::class );
		$inventory->shouldReceive( 'names' )->andReturn(
			array(
				'table'  => array( 'wp_acme_log', 'wp_other_log' ),
				'cron'   => array( 'acme_sync' ),
				'option' => array( 'siteurl' ),
			)
		);
		$inventory->shouldReceive( 'table_stats' )->with( array( 'wp_acme_log' ) )->andReturn( array( 'wp_acme_log' => array( 'rows' => 4, 'bytes' => 2048 ) ) );

		$preview = $this->deletion( null, null, $ledger, $inventory )->preview( 'acme/acme.php' );

		$this->assertSame( 'acme', $preview['slug'] );
		$this->assertSame( array( 'table' => 1, 'cron' => 1 ), $preview['counts'] );
		$this->assertSame( 2, $preview['total'] );
		$this->assertSame( 2048, $preview['bytes'] );
	}

	public function test_the_choice_needs_a_valid_nonce_and_the_capability(): void {
		$_REQUEST['axle_leftovers_trash'] = '1';
		$_REQUEST['axle_leftovers_nonce'] = 'bad';
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		Actions\expectDone( 'axle_leftovers_delete_planned' )->never();

		$this->deletion()->remember_plan( 'acme/acme.php' );
		$this->assertArrayNotHasKey( Deletion::OPTION, $this->store );

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Actions\expectDone( 'axle_leftovers_delete_planned' )->once()->with( 'acme', 1 );
		$this->deletion()->remember_plan( 'acme/acme.php' );
		$this->assertArrayHasKey( 'acme', $this->store[ Deletion::OPTION ] );
		unset( $_REQUEST['axle_leftovers_trash'], $_REQUEST['axle_leftovers_nonce'] );
	}

	public function test_after_the_delete_only_certain_non_content_items_move_to_the_trash(): void {
		$this->store[ Deletion::OPTION ] = array(
			'acme' => array( 'user' => 7, 'time' => time() ),
		);
		$scanner = \Mockery::mock( Scanner::class );
		$scanner->shouldReceive( 'ensure_fresh' )->andReturn( true );
		$scanner->shouldReceive( 'items' )->with( array( 'plugin' => 'acme' ) )->andReturn(
			array(
				array( 'type' => 'table', 'name' => 'wp_acme_log', 'confidence' => 'certain' ),
				array( 'type' => 'option', 'name' => 'acme_guess', 'confidence' => 'likely' ),
				array( 'type' => 'posttype', 'name' => 'acme_post', 'confidence' => 'certain' ),
			)
		);
		$attribution = \Mockery::mock( Attribution::class );
		$attribution->shouldReceive( 'owner_name' )->andReturn( 'Acme' );
		$scanner->shouldReceive( 'attribution' )->andReturn( $attribution );
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'get' )->with( 'acme' )->andReturn( array( 'removed_gmt' => '2026-12-19 10:00:00' ) );
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldReceive( 'trash' )->once()->with( array( array( 'type' => 'table', 'name' => 'wp_acme_log' ) ) )->andReturn(
			array(
				'batch' => 'b1',
				'items' => array( array() ),
			)
		);
		Filters\expectApplied( 'axle_leftovers_delete_trash_confidences' )->once()->andReturn( array( 'certain' ) );
		Actions\expectDone( 'axle_leftovers_delete_trashed' )->once()->with( 'acme', 'b1', 1 );

		$this->deletion( $scanner, $trash, $ledger )->run_plans();

		$this->assertSame( array(), $this->store[ Deletion::OPTION ] );
		$this->assertStringContainsString( 'Acme', $this->store['t_axle_leftovers_planned_7'][0] );
	}

	public function test_on_a_network_the_preview_adds_up_every_site(): void {
		$this->network_of( array( 1, 3 ) );
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'seen_all' )->andReturnUsing(
			function () {
				return array( 'cron' => array( 'acme_sync_' . $this->blog => array( 'owner' => 'acme', 'first_seen' => '', 'evidence' => 'runtime' ) ) );
			}
		);
		$inventory = \Mockery::mock( Inventory::class );
		$inventory->shouldReceive( 'names' )->andReturnUsing(
			function () {
				return array( 'cron' => array( 'acme_sync_' . $this->blog ) );
			}
		);
		$inventory->shouldReceive( 'table_stats' )->andReturn( array() );

		$preview = $this->deletion( null, null, $ledger, $inventory )->preview( 'acme/acme.php' );

		$this->assertSame( array( 'cron' => 2 ), $preview['counts'] );
		$this->assertSame( 2, $preview['sites'] );
		$this->assertSame( 0, $preview['sites_unchecked'] );
		$this->assertSame( array( 1, 3 ), array_column( $preview['items'], 'site' ) );
		$this->assertSame( 1, $this->blog );
	}

	public function test_on_a_network_the_choice_cleans_every_site(): void {
		$this->network_of( array( 1, 3 ) );
		$_REQUEST['axle_leftovers_trash'] = '1';
		$_REQUEST['axle_leftovers_nonce'] = 'good';
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		$scanner = \Mockery::mock( Scanner::class );
		$scanner->shouldReceive( 'start' )->twice();
		$scanner->shouldReceive( 'step' )->andReturn( true );
		$scanner->shouldReceive( 'items' )->andReturnUsing(
			function () {
				return array(
					array( 'type' => 'option', 'name' => 'acme_' . $this->blog, 'confidence' => 'certain', 'scope' => 'site' ),
					array( 'type' => 'sitemeta', 'name' => 'acme_net', 'confidence' => 'certain', 'scope' => 'network' ),
				);
			}
		);
		$attribution = \Mockery::mock( Attribution::class );
		$attribution->shouldReceive( 'owner_name' )->andReturn( 'Acme' );
		$scanner->shouldReceive( 'attribution' )->andReturn( $attribution );
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'get' )->andReturn( array( 'removed_gmt' => '2026-12-19 10:00:00' ) );
		$ledger->shouldReceive( 'all' )->andReturn( array() );
		$ledger->shouldReceive( 'flush' );
		$moved = array();
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldReceive( 'trash' )->twice()->andReturnUsing(
			function ( $items ) use ( &$moved ) {
				$moved[ $this->blog ] = array_column( $items, 'name' );
				return array(
					'batch' => 'b' . $this->blog,
					'items' => $items,
				);
			}
		);

		$deletion = $this->deletion( $scanner, $trash, $ledger );
		$deletion->remember_plan( 'acme/acme.php' );
		$deletion->run_plans();

		$this->assertSame( array( 1 => array( 'acme_1', 'acme_net' ), 3 => array( 'acme_3' ) ), $moved );
		$this->assertSame( array( 1 => 'b1', 3 => 'b3' ), $this->store['site']['trashed']['acme'] );
		$this->assertSame( array(), $this->store[ Deletion::OPTION ] );
		$this->assertStringContainsString( 'Sites: 2', $this->store['t_axle_leftovers_planned_1'][0] );
		unset( $_REQUEST['axle_leftovers_trash'], $_REQUEST['axle_leftovers_nonce'] );
	}

	private function network_of( array $sites ): void {
		$this->store[ Schema::DB_VERSION_OPTION ] = Schema::DB_VERSION;
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( $sites );
		Functions\when( 'get_site' )->justReturn( (object) array() );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'get_site_option' )->alias(
			function () {
				return $this->store['site'] ?? array();
			}
		);
		Functions\when( 'update_site_option' )->alias(
			function ( $name, $value ) {
				$this->store['site'] = $value;
				return true;
			}
		);
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->stack[] = $this->blog;
				$this->blog    = (int) $id;
			}
		);
		Functions\when( 'restore_current_blog' )->alias(
			function () {
				$this->blog = array_pop( $this->stack );
			}
		);
	}

	public function test_a_plan_waits_while_the_scan_is_still_running(): void {
		$this->store[ Deletion::OPTION ] = array(
			'acme' => array( 'user' => 7, 'time' => time() ),
		);
		$scanner = \Mockery::mock( Scanner::class );
		$scanner->shouldReceive( 'ensure_fresh' )->andReturn( false );
		$ledger = \Mockery::mock( Ledger::class );
		$ledger->shouldReceive( 'get' )->andReturn( array( 'removed_gmt' => '2026-12-19 10:00:00' ) );
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldNotReceive( 'trash' );

		$this->deletion( $scanner, $trash, $ledger )->run_plans();

		$this->assertArrayHasKey( 'acme', $this->store[ Deletion::OPTION ] );
	}
}
