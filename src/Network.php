<?php
/**
 * The network sweep: one scan and one trash across every site of a multisite network.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Deleting a plugin from the network leaves tables and options on every site
 * that used it. Each site keeps its own scan, ledger and trash, so the sweep
 * visits the sites one after another inside a time budget, keeps a small
 * summary of each, and moves one owner's items to the trash of every site it
 * left them on. Every site restores its own batch, or all of them at once.
 */
final class Network implements Service {

	public const OPTION = 'axle_leftovers_network';

	/**
	 * The scanner.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * The trash.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * The ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Sets up the service.
	 *
	 * @param Scanner $scanner Scanner.
	 * @param Trash   $trash   Trash.
	 * @param Ledger  $ledger  Ledger.
	 */
	public function __construct( Scanner $scanner, Trash $trash, Ledger $ledger ) {
		$this->scanner = $scanner;
		$this->trash   = $trash;
		$this->ledger  = $ledger;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'wp_uninitialize_site', array( $this, 'forget_site' ), 10, 1 );
	}

	/**
	 * Drops a deleted site from the stored sweep.
	 *
	 * @param mixed $site The site that was deleted.
	 */
	public function forget_site( $site ): void {
		$id = is_object( $site ) && isset( $site->blog_id ) ? (int) $site->blog_id : 0;
		if ( $id < 1 ) {
			return;
		}

		$state = self::state();
		unset( $state['sites'][ $id ], $state['trashed'] );
		$state['queue'] = array_values( array_diff( array_map( 'intval', (array) ( $state['queue'] ?? array() ) ), array( $id ) ) );
		self::save( $state );
	}

	/**
	 * The stored sweep: status, the sites still to scan, and a summary per site.
	 *
	 * @return array
	 */
	public static function state(): array {
		$state = get_site_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array_merge(
			array(
				'status'       => 'idle',
				'queue'        => array(),
				'total'        => 0,
				'started_gmt'  => '',
				'finished_gmt' => '',
				'sites'        => array(),
				'trashed'      => array(),
			),
			$state
		);
	}

	/**
	 * Saves the sweep.
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ): void {
		update_site_option( self::OPTION, $state );
	}

	/**
	 * The sites a sweep visits.
	 *
	 * @return int[]
	 */
	public function site_ids(): array {
		/**
		 * Filters how many sites one network sweep visits.
		 *
		 * @param int $limit Default 500. Kept between 1 and 10000.
		 */
		$limit = (int) apply_filters( 'axle_leftovers_network_site_limit', 500 );
		$limit = min( 10000, max( 1, $limit ) );

		$ids = (array) get_sites(
			array(
				'fields'  => 'ids',
				'number'  => $limit,
				'deleted' => 0,
				'spam'    => 0,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);

		/**
		 * Filters the sites a network sweep visits.
		 *
		 * @param int[] $ids Site IDs.
		 */
		$filtered = (array) apply_filters( 'axle_leftovers_network_sites', $ids );

		return array_slice( array_values( array_unique( array_filter( array_map( 'intval', $filtered ) ) ) ), 0, $limit );
	}

	/**
	 * Whether a sweep is in progress.
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return 'running' === self::state()['status'];
	}

	/**
	 * Starts a sweep over every site, dropping one in progress. Old summaries stay until each site is scanned again.
	 */
	public function start(): void {
		$state                = self::state();
		$ids                  = $this->site_ids();
		$state['status']      = 'running';
		$state['queue']       = $ids;
		$state['total']       = count( $ids );
		$state['started_gmt'] = gmdate( 'Y-m-d H:i:s' );
		self::save( $state );

		/**
		 * Fires when a network sweep starts.
		 *
		 * @param int[] $ids The sites it will visit.
		 */
		do_action( 'axle_leftovers_network_scan_started', $ids );
	}

	/**
	 * Scans sites until the budget is spent or every site is done.
	 *
	 * @param float $budget Seconds.
	 * @return bool Whether the sweep is finished.
	 */
	public function step( float $budget = 15.0 ): bool {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return true;
		}

		$deadline = microtime( true ) + $budget;
		while ( $state['queue'] ) {
			$id   = (int) $state['queue'][0];
			$left = max( 1.0, $deadline - microtime( true ) );
			$done = $this->scan_site( $id, $left, $state );
			if ( $done ) {
				array_shift( $state['queue'] );
			}
			self::save( $state );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		if ( $state['queue'] ) {
			return false;
		}

		$state['status']       = 'idle';
		$state['finished_gmt'] = gmdate( 'Y-m-d H:i:s' );
		self::save( $state );

		/**
		 * Fires when a network sweep has visited every site.
		 *
		 * @param array $owners What was found, by owner: see Network::owners().
		 */
		do_action( 'axle_leftovers_network_scan_finished', $this->owners() );

		return true;
	}

	/**
	 * Runs a whole sweep now (WP-CLI).
	 */
	public function run_all(): void {
		$this->start();
		do {
			$done = $this->step( 30.0 );
		} while ( ! $done );
	}

	/**
	 * Scans one site as far as the budget allows and stores its summary when done.
	 *
	 * @param int   $id     Site ID.
	 * @param float $budget Seconds.
	 * @param array $state  The sweep state, updated.
	 * @return bool Whether the site is done (or gone).
	 */
	private function scan_site( int $id, float $budget, array &$state ): bool {
		if ( ! get_site( $id ) ) {
			unset( $state['sites'][ $id ] );
			return true;
		}

		$done = false;
		switch_to_blog( $id );
		try {
			if ( Schema::DB_VERSION !== get_option( Schema::DB_VERSION_OPTION ) ) {
				Schema::install();
			}
			$this->borrow_ledger( $id );
			if ( ! $this->scanner->is_running() ) {
				$this->scanner->start();
			}
			$done = $this->scanner->step( $budget );
			if ( $done ) {
				wp_clear_scheduled_hook( Schema::CRON_STEP );
				$state['sites'][ $id ] = $this->summary( $id );

				/**
				 * Fires after a network sweep scanned one site.
				 *
				 * @param int   $id      Site ID.
				 * @param array $summary The site's label, scan time, owners and unknown count.
				 */
				do_action( 'axle_leftovers_network_site_scanned', $id, $state['sites'][ $id ] );
			}
		} finally {
			restore_current_blog();
		}

		return $done;
	}

	/**
	 * Keeps a batch trashed on one site, so `restore_owner()` can bring back every site's at once.
	 *
	 * @param string $owner Owner slug.
	 * @param int    $id    Site ID.
	 * @param string $batch Batch ID.
	 */
	public function remember_batch( string $owner, int $id, string $batch ): void {
		$state                             = self::state();
		$state['trashed'][ $owner ][ $id ] = $batch;
		self::save( $state );
	}

	/**
	 * Copies the main site's removed plugins into this site's ledger, so the scan can name what they left here.
	 *
	 * @param int $id The site being scanned.
	 */
	public function borrow_ledger( int $id ): void {
		$main = (int) get_main_site_id();
		if ( $id === $main ) {
			return;
		}

		switch_to_blog( $main );
		try {
			$removed = array_filter(
				$this->ledger->all(),
				static function ( array $entry ): bool {
					return null !== $entry['removed_gmt'];
				}
			);
		} finally {
			restore_current_blog();
		}

		foreach ( $removed as $entry ) {
			$this->ledger->import_removed( $entry );
		}
		$this->ledger->flush();
	}

	/**
	 * What the current site's finished scan found, kept small: counts per owner.
	 *
	 * @param int $id Site ID.
	 * @return array{label: string, scanned_gmt: string, owners: array<string, array>, unknown: int}
	 */
	private function summary( int $id ): array {
		$site    = get_site( $id );
		$owners  = array();
		$unknown = 0;
		foreach ( $this->scanner->by_plugin( 'site' ) as $owner => $group ) {
			$owners[ (string) $owner ] = array(
				'name'       => (string) $group['owner_name'],
				'confidence' => (string) $group['confidence'],
				'items'      => count( $group['items'] ),
				'bytes'      => (int) $group['bytes'],
			);
		}
		foreach ( $this->scanner->items( array( 'plugin' => '' ) ) as $item ) {
			$unknown += 'site' === $item['scope'] ? 1 : 0;
		}

		return array(
			'label'       => $site ? untrailingslashit( $site->domain . $site->path ) : (string) $id,
			'scanned_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'owners'      => $owners,
			'unknown'     => $unknown,
		);
	}

	/**
	 * The stored summaries turned around: one row per owner, with the sites it left items on.
	 *
	 * @return array<string, array{owner: string, name: string, confidence: string, items: int, bytes: int, sites: array<int, array{items: int, bytes: int, label: string}>}>
	 */
	public function owners(): array {
		return self::aggregate( self::state()['sites'] );
	}

	/**
	 * Groups site summaries by owner. The owner's confidence is the lowest it has on any site.
	 *
	 * @param array $sites Site summaries by site ID.
	 * @return array
	 */
	public static function aggregate( array $sites ): array {
		$out = array();
		foreach ( $sites as $id => $summary ) {
			foreach ( (array) ( $summary['owners'] ?? array() ) as $owner => $row ) {
				$owner = (string) $owner;
				$group = $out[ $owner ] ?? array(
					'owner'      => $owner,
					'name'       => (string) $row['name'],
					'confidence' => (string) $row['confidence'],
					'items'      => 0,
					'bytes'      => 0,
					'sites'      => array(),
				);
				if ( ( Attribution::RANK[ $row['confidence'] ] ?? 0 ) < ( Attribution::RANK[ $group['confidence'] ] ?? 0 ) ) {
					$group['confidence'] = (string) $row['confidence'];
				}
				$group['items']             += (int) $row['items'];
				$group['bytes']             += (int) $row['bytes'];
				$group['sites'][ (int) $id ] = array(
					'items' => (int) $row['items'],
					'bytes' => (int) $row['bytes'],
					'label' => (string) ( $summary['label'] ?? $id ),
				);
				$out[ $owner ]               = $group;
			}
		}

		uasort(
			$out,
			static function ( array $a, array $b ): int {
				return array( count( $b['sites'] ), $b['bytes'], $a['name'] ) <=> array( count( $a['sites'] ), $a['bytes'], $b['name'] );
			}
		);

		return $out;
	}

	/**
	 * Moves one owner's items to the trash of every site that has them, one batch per site.
	 * Items that need a typed name (anything not Certain, posts and terms) stay where they are,
	 * and the result says so for that site: review them on the site's own Leftovers screen.
	 *
	 * @param string $owner Owner slug.
	 * @param array  $args  site_ids (int[], default every site that has the owner), check_caps (bool, default true).
	 * @return array<int, array{site: int, label: string, status: string, batch: string, count: int, message: string}>|WP_Error
	 */
	public function trash_owner( string $owner, array $args = array() ) {
		if ( Trash::frozen() ) {
			return new WP_Error( 'axle_leftovers_frozen', Messages::get( 'frozen' ), array( 'status' => 423 ) );
		}

		$state = self::state();
		$known = isset( $this->owners()[ $owner ] ) ? array_keys( $this->owners()[ $owner ]['sites'] ) : array();
		$ids   = isset( $args['site_ids'] ) ? array_values( array_intersect( array_map( 'intval', (array) $args['site_ids'] ), $known ) ) : $known;
		if ( ! $ids ) {
			return new WP_Error( 'axle_leftovers_network_empty', __( 'No site has leftovers from that owner. Scan the sites first.', 'axle-leftovers' ), array( 'status' => 404 ) );
		}

		/**
		 * Fires before a network sweep moves an owner's items to the trash on several sites.
		 *
		 * @param string $owner Owner slug.
		 * @param int[]  $ids   Site IDs.
		 */
		do_action( 'axle_leftovers_network_before_trash', $owner, $ids );

		$results = array();
		foreach ( $ids as $id ) {
			$results[ $id ] = $this->trash_on_site( (int) $id, $owner, (bool) ( $args['check_caps'] ?? true ) );
			if ( 'trashed' === $results[ $id ]['status'] ) {
				$state['trashed'][ $owner ][ $id ] = $results[ $id ]['batch'];
			}
		}
		$state = array_merge( self::state(), array( 'trashed' => $state['trashed'] ) );
		foreach ( $ids as $id ) {
			if ( isset( $results[ $id ]['summary'] ) ) {
				$state['sites'][ $id ] = $results[ $id ]['summary'];
			}
			unset( $results[ $id ]['summary'] );
		}
		self::save( $state );

		/**
		 * Fires after a network sweep moved an owner's items to the trash on several sites.
		 *
		 * @param string $owner   Owner slug.
		 * @param array  $results Per site: status (trashed, skipped, failed), batch, count and message.
		 */
		do_action( 'axle_leftovers_network_trashed', $owner, $results );

		return array_values( $results );
	}

	/**
	 * Moves one owner's items to one site's trash.
	 *
	 * @param int    $id         Site ID.
	 * @param string $owner      Owner slug.
	 * @param bool   $check_caps Check the current user's capability per item.
	 * @return array
	 */
	private function trash_on_site( int $id, string $owner, bool $check_caps ): array {
		$result = array(
			'site'    => $id,
			'label'   => (string) ( self::state()['sites'][ $id ]['label'] ?? $id ),
			'status'  => 'skipped',
			'batch'   => '',
			'count'   => 0,
			'message' => '',
		);

		switch_to_blog( $id );
		try {
			if ( ! $this->scanner->ensure_fresh( 10.0 ) ) {
				$result['message'] = __( 'The scan of this site is not finished. Sweep again in a minute.', 'axle-leftovers' );
				return $result;
			}

			$group = $this->scanner->by_plugin( 'site' )[ $owner ] ?? null;
			if ( ! $group ) {
				$result['message'] = __( 'Nothing from this owner is left on this site.', 'axle-leftovers' );
				$result['summary'] = $this->summary( $id );
				return $result;
			}

			$requested = array();
			foreach ( $group['items'] as $item ) {
				$requested[] = array(
					'type' => (string) $item['type'],
					'name' => (string) $item['name'],
				);
			}
			$args    = array( 'check_caps' => $check_caps );
			$checked = $this->trash->check( $requested, $args );
			$ok      = array();
			foreach ( $checked['items'] as $item ) {
				$ok[] = array(
					'type' => (string) $item['type'],
					'name' => (string) $item['name'],
				);
			}
			$held = count( $requested ) - count( $ok );

			if ( ! $ok ) {
				$result['message'] = $checked['errors'] ? (string) $checked['errors'][0]['message'] : __( 'Nothing could be moved on this site.', 'axle-leftovers' );
				return $result;
			}

			$moved = $this->trash->trash( $ok, $args );
			if ( is_wp_error( $moved ) ) {
				$result['status']  = 'failed';
				$result['message'] = $moved->get_error_message();
				return $result;
			}

			$result['status'] = 'trashed';
			$result['batch']  = (string) $moved['batch'];
			$result['count']  = count( $moved['items'] );
			if ( $held > 0 ) {
				/* translators: %d: number of items. */
				$result['message'] = sprintf( _n( '%d item needs a look on this site first.', '%d items need a look on this site first.', $held, 'axle-leftovers' ), $held );
			}
			$result['summary'] = $this->summary( $id );
		} finally {
			restore_current_blog();
		}

		return $result;
	}

	/**
	 * Restores, on every site, the batches the last sweep trashed for an owner.
	 *
	 * @param string $owner Owner slug.
	 * @return array<int, array{site: int, label: string, status: string, count: int, message: string}>|WP_Error
	 */
	public function restore_owner( string $owner ) {
		$state   = self::state();
		$batches = (array) ( $state['trashed'][ $owner ] ?? array() );
		if ( ! $batches ) {
			return new WP_Error( 'axle_leftovers_network_empty', __( 'The network sweep has no trashed batch for that owner.', 'axle-leftovers' ), array( 'status' => 404 ) );
		}

		$results = array();
		foreach ( $batches as $id => $batch ) {
			$row = array(
				'site'    => (int) $id,
				'label'   => (string) ( $state['sites'][ $id ]['label'] ?? $id ),
				'status'  => 'failed',
				'count'   => 0,
				'message' => '',
			);
			switch_to_blog( (int) $id );
			try {
				$restored = $this->trash->restore( (string) $batch );
				if ( is_wp_error( $restored ) ) {
					$row['message'] = $restored->get_error_message();
				} else {
					$row['status'] = $restored['failed'] ? 'partial' : 'restored';
					$row['count']  = count( $restored['restored'] );
					if ( $restored['failed'] ) {
						$row['message'] = (string) $restored['failed'][0]['message'];
					}
					$this->scanner->start();
					$this->scanner->step( 10.0 );
					wp_clear_scheduled_hook( Schema::CRON_STEP );
					$state['sites'][ $id ] = $this->summary( (int) $id );
				}
			} finally {
				restore_current_blog();
			}
			if ( 'failed' !== $row['status'] && 'partial' !== $row['status'] ) {
				unset( $state['trashed'][ $owner ][ $id ] );
			}
			$results[] = $row;
		}
		if ( empty( $state['trashed'][ $owner ] ) ) {
			unset( $state['trashed'][ $owner ] );
		}
		self::save(
			array_merge(
				self::state(),
				array(
					'sites'   => $state['sites'],
					'trashed' => $state['trashed'],
				) 
			) 
		);

		/**
		 * Fires after a network sweep restored an owner's batches on several sites.
		 *
		 * @param string $owner   Owner slug.
		 * @param array  $results Per site: status (restored, partial, failed), count and message.
		 */
		do_action( 'axle_leftovers_network_restored', $owner, $results );

		return $results;
	}
}
