<?php
/**
 * The settings form reads only the settings' own fields.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Tests\Unit;

use AryanX\Axle\Leftovers\Admin\Page;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Recorder;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Settings;
use AryanX\Axle\Leftovers\Trash;
use Brain\Monkey\Functions;

/**
 * What Page::handle() takes from the request when saving settings.
 */
final class Round8SettingsKeysTest extends LeftoversTestCase {

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_only_setting_fields_are_read_from_the_request(): void {
		$_POST = array(
			'do'             => 'settings',
			'retention_days' => '45',
			'keep_exports'   => '1',
			'unrelated'      => 'not-a-setting',
		);
		$read  = array();
		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) use ( &$read ) {
				$read[] = $value;
				return $value;
			}
		);
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'add_query_arg' )->justReturn( 'url' );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		$page = new Page( \Mockery::mock( Scanner::class ), \Mockery::mock( Trash::class ), \Mockery::mock( Ledger::class ), \Mockery::mock( Recorder::class ) );

		try {
			$page->handle();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertSame( array( 'settings', '45', '1' ), $read );
		$this->assertSame( 45, $this->options[ Settings::OPTION ]['retention_days'] );
		$this->assertTrue( $this->options[ Settings::OPTION ]['keep_exports'] );
		$this->assertFalse( $this->options[ Settings::OPTION ]['runtime_ledger'] );
	}
}
