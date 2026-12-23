<?php
/**
 * Action Scheduler's tables, read and written in id ranges: pending and failed actions whose hook nobody handles.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of one hook, copied to an export file, deleted, and put back with their IDs.
 * Only `pending` and `failed` actions that no worker holds are touched.
 */
class ActionStore {
	/**
	 * The highest action ID the last copy() wrote, so delete() leaves anything scheduled after it.
	 *
	 * @var int
	 */
	private int $copied_to = 0;


	/**
	 * Statuses that can be moved to the trash.
	 */
	public const STATUSES = array( 'pending', 'failed' );

	/**
	 * Whether this site has Action Scheduler's actions table.
	 *
	 * @return bool
	 */
	public function available(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists at all.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'actionscheduler_actions' ) ) );
	}

	/**
	 * Pending and failed actions, by hook, one grouped query.
	 *
	 * @return array<string, array{rows: int, bytes: int, oldest: string}>
	 */
	public function hooks(): array {
		global $wpdb;

		if ( ! $this->available() ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A grouped count over the hook index; there is no API for this.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hook, COUNT(*) AS c, SUM(LENGTH(args)) AS b, MIN(scheduled_date_gmt) AS oldest FROM %i WHERE status IN (%s, %s) AND claim_id = 0 GROUP BY hook', $wpdb->prefix . 'actionscheduler_actions', self::STATUSES[0], self::STATUSES[1] ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hook'] ] = array(
				'rows'   => (int) $row['c'],
				'bytes'  => (int) $row['b'],
				'oldest' => (string) $row['oldest'],
			);
		}

		return $out;
	}

	/**
	 * How many movable actions a hook has.
	 *
	 * @param string $hook Hook name.
	 * @return int
	 */
	public function count( string $hook ): int {
		global $wpdb;

		if ( ! $this->available() ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live count for the safety check.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE hook = %s AND status IN (%s, %s) AND claim_id = 0', $wpdb->prefix . 'actionscheduler_actions', $hook, self::STATUSES[0], self::STATUSES[1] ) );
	}

	/**
	 * Copies the actions of a hook, with their logs and group names, to a JSON-lines file.
	 *
	 * @param string  $hook Hook name.
	 * @param string  $path Absolute path of the file.
	 * @param Storage $storage Storage.
	 * @return int|null Actions copied, or null when the file cannot be written.
	 */
	public function copy( string $hook, string $path, Storage $storage ): ?int {
		global $wpdb;

		$this->copied_to = 0;
		$actions         = $wpdb->prefix . 'actionscheduler_actions';
		$handle          = $storage->open_append( $path );
		if ( false === $handle ) {
			return null;
		}

		$batch  = self::batch_size();
		$cursor = 0;
		$count  = 0;
		do {
			$read = 0;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One id range of the actions of one hook.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE hook = %s AND status IN (%s, %s) AND claim_id = 0 AND action_id > %d ORDER BY action_id LIMIT %d', $actions, $hook, self::STATUSES[0], self::STATUSES[1], $cursor, $batch ), ARRAY_A );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['action_id'];
				$line   = array(
					'action' => $row,
					'group'  => $this->group_slug( (int) $row['group_id'] ),
					'logs'   => $this->logs( (int) $row['action_id'] ),
				);
				$storage->write( $handle, (string) wp_json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n" );
				++$count;
			}
			$read = count( $rows );
		} while ( $read === $batch );
		$storage->close( $handle );
		$this->copied_to = $cursor;

		return $count;
	}

	/**
	 * Deletes the actions the last copy() exported, and their logs, in id ranges. An action scheduled while the export ran is not in the file, so it stays.
	 *
	 * @param string $hook Hook name.
	 * @return int Actions deleted.
	 */
	public function delete( string $hook ): int {
		global $wpdb;

		$read    = 0;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		$batch   = self::batch_size();
		$total   = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One id range.
			$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT action_id FROM %i WHERE hook = %s AND status IN (%s, %s) AND claim_id = 0 AND action_id <= %d ORDER BY action_id LIMIT %d', $actions, $hook, self::STATUSES[0], self::STATUSES[1], $this->copied_to, $batch ) ) );
			$read = count( $ids );
			if ( ! $read ) {
				break;
			}
			$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Deleting copied actions and their logs by id; the placeholders are generated.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE action_id IN ($marks)", array_merge( array( $logs ), $ids ) ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE action_id IN ($marks)", array_merge( array( $actions ), $ids ) ) );
			// phpcs:enable
			$total += $read;
		} while ( $read === $batch );

		return $total;
	}

	/**
	 * Puts the exported actions back with their original IDs. Refuses when any ID is taken again.
	 *
	 * @param string $hook Hook name.
	 * @param string $path Absolute path of the export.
	 * @return true|WP_Error
	 */
	public function restore( string $hook, string $path ) {
		global $wpdb;

		if ( ! $this->available() ) {
			return new WP_Error( 'axle_leftovers_gone', Messages::get( 'gone', $hook ) );
		}
		if ( ! is_file( $path ) ) {
			return new WP_Error( 'axle_leftovers_gone', Messages::get( 'gone', $hook ) );
		}

		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';

		// The check first, so a refusal changes nothing.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read line by line; the file can be large.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return new WP_Error( 'axle_leftovers_gone', Messages::get( 'gone', $hook ) );
		}
		$batch = self::batch_size();
		$ids   = array();
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reads the file line by line.
			$row = json_decode( $line, true );
			if ( is_array( $row ) && isset( $row['action']['action_id'] ) ) {
				$ids[] = (int) $row['action']['action_id'];
			}
			if ( count( $ids ) >= $batch ) {
				if ( $this->ids_taken( $ids ) ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
					return new WP_Error( 'axle_leftovers_taken', Messages::get( 'taken', $hook ) );
				}
				$ids = array();
			}
		}
		if ( $this->ids_taken( $ids ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
			return new WP_Error( 'axle_leftovers_taken', Messages::get( 'taken', $hook ) );
		}

		rewind( $handle );
		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reads the file line by line.
			$row = json_decode( $line, true );
			if ( ! is_array( $row ) || ! isset( $row['action'] ) || ! is_array( $row['action'] ) ) {
				continue;
			}
			$action             = $row['action'];
			$action['claim_id'] = 0;
			$action['group_id'] = $this->group_id( (string) ( $row['group'] ?? '' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Re-inserting an exported action with its original ID.
			$wpdb->insert( $actions, $action );
			foreach ( (array) ( $row['logs'] ?? array() ) as $log ) {
				unset( $log['log_id'] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Re-inserting the action's log lines.
				$wpdb->insert( $logs, (array) $log );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.

		return true;
	}

	/**
	 * Rows per query.
	 *
	 * @return int
	 */
	public static function batch_size(): int {
		/**
		 * Filters how many Action Scheduler actions are copied, deleted or restored per query.
		 *
		 * @param int $size Actions, 50 to 5000. Default 500.
		 */
		return max( 50, min( 5000, (int) apply_filters( 'axle_leftovers_action_batch_size', 500 ) ) );
	}

	/**
	 * Whether any of these action IDs exists.
	 *
	 * @param int[] $ids Action IDs.
	 * @return bool
	 */
	private function ids_taken( array $ids ): bool {
		global $wpdb;

		if ( ! $ids ) {
			return false;
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- A live check by id; the placeholders are generated.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE action_id IN ($marks)", array_merge( array( $wpdb->prefix . 'actionscheduler_actions' ), $ids ) ) ) > 0;
	}

	/**
	 * The log lines of one action.
	 *
	 * @param int $id Action ID.
	 * @return array<int, array>
	 */
	private function logs( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Log lines of an action being exported.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE action_id = %d ORDER BY log_id', $wpdb->prefix . 'actionscheduler_logs', $id ), ARRAY_A );
	}

	/**
	 * The slug of a group.
	 *
	 * @param int $id Group ID.
	 * @return string
	 */
	private function group_slug( int $id ): string {
		global $wpdb;

		if ( $id < 1 ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One group name.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE group_id = %d', $wpdb->prefix . 'actionscheduler_groups', $id ) );
	}

	/**
	 * The ID of a group by slug, created when it is gone.
	 *
	 * @param string $slug Group slug.
	 * @return int 0 for no group.
	 */
	private function group_id( string $slug ): int {
		global $wpdb;

		if ( '' === $slug ) {
			return 0;
		}
		$table = $wpdb->prefix . 'actionscheduler_groups';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One group lookup.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $table, $slug ) );
		if ( $id < 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The group was deleted since; Action Scheduler creates groups the same way.
			$wpdb->insert( $table, array( 'slug' => $slug ) );
			$id = (int) $wpdb->insert_id;
		}

		return $id;
	}
}
