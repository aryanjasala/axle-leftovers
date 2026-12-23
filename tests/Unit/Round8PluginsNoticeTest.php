<?php
/**
 * What Leftovers prints above the Plugins screen about reinstalled plugins.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Admin\Notices;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Functions;

/**
 * No standing offer there, and the Undo notice only once.
 */
final class Round8PluginsNoticeTest extends LeftoversTestCase {

	public function test_only_the_result_of_a_restore_is_shown_and_only_once(): void {
		$transients = array();
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transients ) {
				$transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'plugins' ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'self_admin_url' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'get_plugins' )->justReturn( array() );
		$this->options['axle_leftovers_reinstall'] = array(
			'log' => array(
				array(
					'id'       => 'r1',
					'slug'     => 'acme',
					'user'     => 1,
					'gmt'      => gmdate( 'Y-m-d H:i:s' ),
					'undone'   => '',
					'restored' => array( 4 ),
				),
			),
		);
		// The offer to restore belongs to the Leftovers screen, so the trash is not read here.
		$trash = \Mockery::mock( Trash::class );
		$trash->shouldNotReceive( 'listed' );
		$notices = new Notices( \Mockery::mock( Scanner::class ), $trash );

		ob_start();
		$notices->restored_notice();
		$first = (string) ob_get_clean();
		ob_start();
		$notices->restored_notice();
		$second = (string) ob_get_clean();

		$this->assertStringContainsString( 'Brought back 1 item for acme.', $first );
		$this->assertStringContainsString( 'reinstall_undo', $first );
		$this->assertSame( '', $second );
	}
}
