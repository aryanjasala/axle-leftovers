// Action Scheduler actions whose hook nothing handles are leftovers too: listed, exported,
// removed and restored by id. The tables are created here the way Action Scheduler does,
// so the test needs no copy of the library.
const { test, expect, wp, wpEval } = require( './utils' );
const seed = require( './seed' );

const TABLES = [
	'CREATE TABLE IF NOT EXISTS wp_actionscheduler_groups ( group_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, slug varchar(255) NOT NULL, PRIMARY KEY (group_id) )',
	'CREATE TABLE IF NOT EXISTS wp_actionscheduler_actions ( action_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, hook varchar(191) NOT NULL, status varchar(20) NOT NULL, scheduled_date_gmt datetime DEFAULT "0000-00-00 00:00:00", scheduled_date_local datetime DEFAULT "0000-00-00 00:00:00", priority tinyint unsigned NOT NULL DEFAULT 10, args varchar(191), schedule longtext, group_id bigint(20) unsigned NOT NULL DEFAULT 0, attempts int(11) NOT NULL DEFAULT 0, last_attempt_gmt datetime DEFAULT "0000-00-00 00:00:00", last_attempt_local datetime DEFAULT "0000-00-00 00:00:00", claim_id bigint(20) unsigned NOT NULL DEFAULT 0, extended_args varchar(8000), PRIMARY KEY (action_id), KEY hook (hook) )',
	'CREATE TABLE IF NOT EXISTS wp_actionscheduler_logs ( log_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, action_id bigint(20) unsigned NOT NULL, message text NOT NULL, log_date_gmt datetime DEFAULT "0000-00-00 00:00:00", log_date_local datetime DEFAULT "0000-00-00 00:00:00", PRIMARY KEY (log_id), KEY action_id (action_id) )',
];

function rows( hook ) {
	return Number( seed.query( `SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE hook = '${ hook }'` )[ 0 ][ 0 ] );
}

test.describe( 'Action Scheduler leftovers', () => {
	test.beforeAll( () => {
		seed.installHelpers();
		seed.resetAll();
	} );

	test.beforeEach( () => {
		for ( const sql of TABLES ) {
			wp( 'db', 'query', sql );
		}
		wp( 'db', 'query', "INSERT INTO wp_actionscheduler_groups (slug) VALUES ('ghost-group')" );
		for ( let i = 0; i < 3; i++ ) {
			wp( 'db', 'query', `INSERT INTO wp_actionscheduler_actions (hook, status, scheduled_date_gmt, args, group_id) VALUES ('ghost_hook', 'pending', NOW(), '[]', 1)` );
		}
		wp( 'db', 'query', "INSERT INTO wp_actionscheduler_actions (hook, status, scheduled_date_gmt, args) VALUES ('ghost_hook', 'complete', NOW(), '[]')" );
		wp( 'db', 'query', "INSERT INTO wp_actionscheduler_logs (action_id, message, log_date_gmt) SELECT MIN(action_id), 'created', NOW() FROM wp_actionscheduler_actions WHERE hook = 'ghost_hook'" );
	} );

	test.afterEach( () => {
		for ( const table of [ 'actions', 'logs', 'groups' ] ) {
			wp( 'db', 'query', `DROP TABLE IF EXISTS wp_actionscheduler_${ table }` );
		}
		seed.resetAll();
	} );

	test( 'a hook nothing handles is listed, trashed with its logs, and restored by id', () => {
		wp( 'axle-leftovers', 'scan' );
		expect( wp( 'axle-leftovers', 'list', '--type=asaction', '--format=csv' ) ).toContain( 'ghost_hook' );

		const before = seed.query( "SELECT action_id FROM wp_actionscheduler_actions WHERE hook = 'ghost_hook' AND status = 'pending' ORDER BY action_id" );
		wp( 'axle-leftovers', 'trash', 'asaction', 'ghost_hook', '--yes' );
		// The finished action is history, not work: it stays.
		expect( rows( 'ghost_hook' ) ).toBe( 1 );
		expect( seed.query( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' ) ).toEqual( [ [ '0' ] ] );
		expect( wp( 'axle-leftovers', 'trash', 'list', '--format=csv' ) ).toContain( 'ghost_hook' );

		const batch = JSON.parse( wp( 'axle-leftovers', 'trash', 'list', '--format=json' ) )[ 0 ].batch;
		wp( 'axle-leftovers', 'restore', batch );
		expect( seed.query( "SELECT action_id FROM wp_actionscheduler_actions WHERE hook = 'ghost_hook' AND status = 'pending' ORDER BY action_id" ) ).toEqual( before );
		expect( seed.query( 'SELECT COUNT(*) FROM wp_actionscheduler_logs' ) ).toEqual( [ [ '1' ] ] );
	} );

	test( 'a hook with a callback is never listed', () => {
		// The callback has to exist in every new process, so it goes in a must-use plugin.
		wpEval( 'file_put_contents( WPMU_PLUGIN_DIR . "/alo-ghost.php", "<?php add_action( \'ghost_hook\', \'__return_true\' );" );' );
		try {
			wp( 'axle-leftovers', 'scan' );
			expect( wp( 'axle-leftovers', 'list', '--type=asaction', '--format=csv' ) ).not.toContain( 'ghost_hook' );
		} finally {
			wpEval( '@unlink( WPMU_PLUGIN_DIR . "/alo-ghost.php" );' );
		}
	} );
} );
