<?php
/**
 * Before a plugin is deleted: what it wrote, and the choice to move that data to the trash afterwards.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

defined( 'ABSPATH' ) || exit;

/**
 * Previews what a plugin wrote (from the ledger), and when the person chose
 * "delete and move its data to the trash", runs the usual scan and trash for
 * that plugin after WordPress deleted it, so the plugin's own uninstall ran first.
 */
final class Deletion implements Service {

	public const NONCE = 'axle_leftovers_delete';

	public const OPTION = 'axle_leftovers_plans';

	public const CRON = 'axle_leftovers_plan_step';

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
	 * The inventory.
	 *
	 * @var Inventory
	 */
	private Inventory $inventory;

	/**
	 * Sets up the service.
	 *
	 * @param Scanner   $scanner   Scanner.
	 * @param Trash     $trash     Trash.
	 * @param Ledger    $ledger    Ledger.
	 * @param Inventory $inventory Inventory.
	 */
	public function __construct( Scanner $scanner, Trash $trash, Ledger $ledger, Inventory $inventory ) {
		$this->scanner   = $scanner;
		$this->trash     = $trash;
		$this->ledger    = $ledger;
		$this->inventory = $inventory;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'delete_plugin', array( $this, 'remember_plan' ), 5, 1 );
		add_action( 'deleted_plugin', array( $this, 'after_delete' ), 20, 2 );
		add_action( self::CRON, array( $this, 'run_plans' ) );
		add_action( 'admin_init', array( $this, 'continue_plans' ) );
	}

	/**
	 * What a plugin wrote and still has: items Leftovers saw it create, that exist now and that this user may move.
	 *
	 * @param string $plugin Plugin file, such as `acme/acme.php`.
	 * @return array{slug: string, counts: array<string, int>, bytes: int, total: int, items: array<int, array{type: string, name: string}>}
	 */
	public function preview( string $plugin ): array {
		$slug    = Ledger::slug_for( $plugin );
		$seen    = $this->ledger->seen_all();
		$present = $this->inventory->names();
		$counts  = array();
		$items   = array();
		$tables  = array();
		$options = array();

		foreach ( $seen as $type => $names ) {
			if ( ! isset( $present[ $type ] ) ) {
				continue;
			}
			$exists = array_flip( array_map( 'strval', $present[ $type ] ) );
			foreach ( $names as $name => $record ) {
				$name = (string) $name;
				if ( $record['owner'] !== $slug || ! isset( $exists[ $name ] ) || Core::is_protected( (string) $type, $name ) || ! Settings::user_can_item( (string) $type ) ) {
					continue;
				}
				$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
				$items[]         = array(
					'type' => (string) $type,
					'name' => $name,
				);
				if ( 'table' === $type ) {
					$tables[] = $name;
				} elseif ( 'option' === $type ) {
					$options[] = $name;
				}
			}
		}

		$bytes = 0;
		foreach ( $this->inventory->table_stats( $tables ) as $stat ) {
			$bytes += (int) $stat['bytes'];
		}
		$bytes += $this->option_bytes( $options );

		$preview = array(
			'slug'   => $slug,
			'counts' => $counts,
			'bytes'  => $bytes,
			'total'  => count( $items ),
			'items'  => array_slice( $items, 0, 200 ),
		);

		/**
		 * Filters the preview shown before a plugin is deleted.
		 *
		 * @param array  $preview slug, counts (type => number), bytes, total and items (type, name).
		 * @param string $plugin  Plugin file.
		 */
		$filtered = (array) apply_filters( 'axle_leftovers_delete_preview', $preview, $plugin );

		return isset( $filtered['counts'], $filtered['bytes'], $filtered['total'] ) ? $filtered + $preview : $preview;
	}

	/**
	 * Total size of the values of some options.
	 *
	 * @param string[] $names Option names.
	 * @return int Bytes.
	 */
	private function option_bytes( array $names ): int {
		global $wpdb;

		$bytes = 0;
		foreach ( array_chunk( $names, 200 ) as $chunk ) {
			$marks = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- A size sum over a short list of names; there is no API for option sizes. The placeholders are generated.
			$bytes += (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE option_name IN ($marks)", $chunk ) );
		}

		return $bytes;
	}

	/**
	 * Notes the choice "delete and move its data to the trash", sent with the delete request.
	 *
	 * @param string $plugin Plugin file.
	 */
	public function remember_plan( $plugin ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is the first thing checked below.
		if ( empty( $_REQUEST['axle_leftovers_trash'] ) || empty( $_REQUEST['axle_leftovers_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['axle_leftovers_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		$plugin = (string) $plugin;
		if ( ! current_user_can( 'delete_plugins' ) || ! current_user_can( Settings::capability() ) || plugin_basename( PLUGIN_FILE ) === $plugin ) {
			return;
		}

		$slug           = Ledger::slug_for( $plugin );
		$plans          = $this->plans();
		$plans[ $slug ] = array(
			'user' => get_current_user_id(),
			'time' => time(),
		);
		update_option( self::OPTION, $plans, false );

		/**
		 * Fires when a plugin is deleted with the choice to move its data to the trash.
		 *
		 * @param string $slug Plugin slug.
		 * @param int    $user User ID of the person who chose.
		 */
		do_action( 'axle_leftovers_delete_planned', $slug, get_current_user_id() );
	}

	/**
	 * After the files are gone: clean up now, or later when the scan needs more time.
	 *
	 * @param string $plugin  Plugin file.
	 * @param bool   $deleted Whether the files were deleted.
	 */
	public function after_delete( $plugin, $deleted = true ): void {
		$slug  = Ledger::slug_for( (string) $plugin );
		$plans = $this->plans();
		if ( ! isset( $plans[ $slug ] ) ) {
			return;
		}
		if ( ! $deleted ) {
			unset( $plans[ $slug ] );
			update_option( self::OPTION, $plans, false );
			return;
		}

		$this->run_plans( 8.0 );
	}

	/**
	 * Admin screens: finish a clean-up that is waiting for the scan.
	 */
	public function continue_plans(): void {
		if ( ! $this->plans() || ! current_user_can( Settings::capability() ) ) {
			return;
		}

		$this->run_plans( 5.0 );
	}

	/**
	 * Moves the data of every deleted plugin that has a plan to the trash.
	 *
	 * @param float $budget Seconds for the scan.
	 */
	public function run_plans( $budget = 15.0 ): void {
		$plans = $this->plans();
		if ( ! $plans ) {
			return;
		}

		$ready = $this->scanner->ensure_fresh( (float) $budget );
		foreach ( $plans as $slug => $plan ) {
			$slug = (string) $slug;
			if ( time() - (int) $plan['time'] > DAY_IN_SECONDS ) {
				unset( $plans[ $slug ] );
				continue;
			}
			$entry = $this->ledger->get( $slug );
			if ( ! $entry || null === $entry['removed_gmt'] ) {
				// The files are not gone yet, or the plugin came back.
				continue;
			}
			if ( ! $ready ) {
				continue;
			}
			$this->move( $slug, (int) $plan['user'] );
			unset( $plans[ $slug ] );
		}

		update_option( self::OPTION, $plans, false );
		if ( $plans && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 30, self::CRON );
		}
	}

	/**
	 * Moves what one deleted plugin left to the trash, as that user.
	 *
	 * @param string $slug Plugin slug.
	 * @param int    $user User who chose.
	 */
	private function move( string $slug, int $user ): void {
		/**
		 * Filters which confidence levels a delete with "move its data to the trash" moves without asking again.
		 *
		 * @param string[] $levels Levels. Default: certain.
		 * @param string   $slug   Plugin slug.
		 */
		$levels = array_map( 'strval', (array) apply_filters( 'axle_leftovers_delete_trash_confidences', array( 'certain' ), $slug ) );
		$items  = array();
		foreach ( $this->scanner->items( array( 'plugin' => $slug ) ) as $item ) {
			// Posts and terms need their names typed; they stay on the Leftovers screen.
			if ( Content::is_content_type( (string) $item['type'] ) || Themes::is_content_type( (string) $item['type'] ) || ! in_array( (string) $item['confidence'], $levels, true ) ) {
				continue;
			}
			$items[] = array(
				'type' => (string) $item['type'],
				'name' => (string) $item['name'],
			);
		}

		$name   = $this->scanner->attribution()->owner_name( $slug );
		$result = $items ? $this->trash_as( $user, $items ) : null;
		if ( ! $result || is_wp_error( $result ) ) {
			$message = $items
				/* translators: %s: plugin name. */
				? sprintf( __( 'Could not move the data of %s to the trash. Open Leftovers to review it.', 'axle-leftovers' ), $name )
				/* translators: %s: plugin name. */
				: sprintf( __( '%s left nothing that Leftovers could move to the trash on its own.', 'axle-leftovers' ), $name );
		} else {
			/* translators: 1: plugin name, 2: number of items. */
			$message = sprintf( _n( 'Moved %2$s item of %1$s to the Leftovers trash. You can restore it for %3$s days.', 'Moved %2$s items of %1$s to the Leftovers trash. You can restore them for %3$s days.', count( $result['items'] ), 'axle-leftovers' ), $name, number_format_i18n( count( $result['items'] ) ), number_format_i18n( Settings::retention_days() ) );

			/**
			 * Fires after the data of a deleted plugin was moved to the trash on request.
			 *
			 * @param string $slug  Plugin slug.
			 * @param string $batch Batch ID.
			 * @param int    $count Items moved.
			 */
			do_action( 'axle_leftovers_delete_trashed', $slug, (string) $result['batch'], count( $result['items'] ) );
		}

		$key      = 'axle_leftovers_planned_' . $user;
		$messages = get_transient( $key );
		$messages = is_array( $messages ) ? $messages : array();
		set_transient( $key, array_merge( $messages, array( $message ) ), HOUR_IN_SECONDS );
	}

	/**
	 * Trashes items with the capability checks of that user; items the checks refuse are left out and the rest still go.
	 *
	 * @param int     $user  User ID.
	 * @param array[] $items type and name.
	 * @return array|\WP_Error
	 */
	private function trash_as( int $user, array $items ) {
		$previous = get_current_user_id();
		if ( $user !== $previous ) {
			wp_set_current_user( $user );
		}

		$result = $this->trash->trash( $items );
		if ( is_wp_error( $result ) && 'axle_leftovers_refused' === $result->get_error_code() ) {
			$data   = (array) $result->get_error_data();
			$refuse = array_column( (array) ( $data['items'] ?? array() ), 'id' );
			$rest   = array_values(
				array_filter(
					$items,
					static function ( array $item ) use ( $refuse ): bool {
						return ! in_array( $item['type'] . ':' . $item['name'], $refuse, true );
					}
				)
			);
			$result = $rest && count( $rest ) < count( $items ) ? $this->trash->trash( $rest ) : $result;
		}

		if ( $user !== $previous ) {
			wp_set_current_user( $previous );
		}

		return $result;
	}

	/**
	 * Plans waiting for their plugin to be gone and the scan to finish.
	 *
	 * @return array<string, array{user: int, time: int}>
	 */
	private function plans(): array {
		$plans = get_option( self::OPTION, array() );

		return is_array( $plans ) ? $plans : array();
	}
}
