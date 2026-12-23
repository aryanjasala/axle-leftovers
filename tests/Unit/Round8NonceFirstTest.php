<?php
/**
 * The form handler checks the nonce before the capability.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Admin\Page;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Recorder;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Functions;

/**
 * Order of the two checks in Page::handle().
 */
final class Round8NonceFirstTest extends LeftoversTestCase {

	public function test_nonce_is_checked_before_the_capability(): void {
		$calls = array();
		Functions\when( 'check_admin_referer' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'nonce';
			}
		);
		Functions\when( 'current_user_can' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'capability';
				return false;
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'died' );
			}
		);
		$page = new Page( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ), \Mockery::mock( Ledger::class ), \Mockery::mock( Recorder::class ) );

		try {
			$page->handle();
			$this->fail( 'The request was not refused.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array( 'nonce', 'capability' ), $calls );
		}
	}
}
