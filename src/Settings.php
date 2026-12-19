<?php
/**
 * Settings and every filtered default.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `axle_leftovers_settings` and runs each default through its filter,
 * clamping what comes back so a bad filter cannot break the plugin.
 */
final class Settings {

	public const OPTION = 'axle_leftovers_settings';

	public const DEFAULTS = array(
		'retention_days'  => 30,
		'export_max_mb'   => 200,
		'keep_exports'    => false,
		'runtime_ledger'  => true,
		'track_meta_keys' => true,
		'online_lookup'   => false,
		'remote_dataset'  => false,
		'observe_days'    => 7,
		'reinstall_offer' => true,
	);

	/**
	 * The stored settings merged over the defaults.
	 *
	 * @return array{retention_days: int, export_max_mb: int, keep_exports: bool, runtime_ledger: bool, track_meta_keys: bool, online_lookup: bool, remote_dataset: bool, observe_days: int, reinstall_offer: bool}
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return self::sanitize( $stored + self::DEFAULTS );
	}

	/**
	 * Cleans submitted or stored settings.
	 *
	 * @param array $input Raw values.
	 * @return array{retention_days: int, export_max_mb: int, keep_exports: bool, runtime_ledger: bool, track_meta_keys: bool, online_lookup: bool, remote_dataset: bool, observe_days: int, reinstall_offer: bool}
	 */
	public static function sanitize( array $input ): array {
		return array(
			'retention_days'  => max( 1, min( 3650, (int) ( $input['retention_days'] ?? self::DEFAULTS['retention_days'] ) ) ),
			'export_max_mb'   => max( 0, min( 102400, (int) ( $input['export_max_mb'] ?? self::DEFAULTS['export_max_mb'] ) ) ),
			'keep_exports'    => ! empty( $input['keep_exports'] ),
			'runtime_ledger'  => ! empty( $input['runtime_ledger'] ),
			'track_meta_keys' => ! empty( $input['track_meta_keys'] ),
			'online_lookup'   => ! empty( $input['online_lookup'] ),
			'remote_dataset'  => ! empty( $input['remote_dataset'] ),
			'observe_days'    => max( 1, min( 365, (int) ( $input['observe_days'] ?? self::DEFAULTS['observe_days'] ) ) ),
			'reinstall_offer' => ! empty( $input['reinstall_offer'] ),
		);
	}

	/**
	 * Saves settings.
	 *
	 * @param array $input Raw values.
	 */
	public static function save( array $input ): void {
		$old = self::all();
		$new = self::sanitize( $input );
		update_option( self::OPTION, $new, true );

		/**
		 * Fires after the settings are saved, from the screen, WP-CLI or an ability.
		 *
		 * @param array $new The settings now: retention_days, export_max_mb, keep_exports, runtime_ledger, track_meta_keys, online_lookup, remote_dataset, observe_days, reinstall_offer.
		 * @param array $old The settings before.
		 */
		do_action( 'axle_leftovers_settings_saved', $new, $old );
	}

	/**
	 * The capability for the screen, REST routes, abilities and CLI checks.
	 *
	 * @param bool $network Network-wide items.
	 * @return string
	 */
	public static function capability( bool $network = false ): string {
		$default = $network ? 'manage_network' : 'manage_options';

		/**
		 * Filters the capability needed to see and clean up leftovers.
		 *
		 * @param string $capability Default `manage_options`, or `manage_network` for network items.
		 * @param bool   $network    Whether this is for network-wide items.
		 */
		$capability = (string) apply_filters( 'axle_leftovers_capability', $default, $network );

		return '' !== trim( $capability ) ? $capability : $default;
	}

	/**
	 * The capability an item type needs on top of the screen's own, for
	 * things that belong to other parts of WordPress: theme content needs
	 * what the Site Editor and the Customizer need, roles and users need
	 * what the Users screen needs.
	 *
	 * @param string $type Item type.
	 * @return string The base capability for types with no extra requirement.
	 */
	public static function item_capability( string $type ): string {
		$extra = array(
			'template'     => 'edit_theme_options',
			'globalstyles' => 'edit_theme_options',
			'customcss'    => 'edit_css',
			'role'         => 'promote_users',
			'cap'          => 'promote_users',
			'usermeta'     => 'edit_users',
			'posttype'     => 'delete_others_posts',
			'taxonomy'     => 'manage_categories',
		);
		$cap   = $extra[ $type ] ?? self::capability( 'sitemeta' === $type );

		/**
		 * Filters the capability needed to see and trash items of one type.
		 * It is checked in addition to `axle_leftovers_capability`, on the
		 * screen, in REST, in abilities and in WP-CLI when a user is set.
		 *
		 * @param string $cap  Capability. Default: `edit_theme_options` for theme templates and global styles, `edit_css` for theme custom CSS, `promote_users` for roles and capabilities, `edit_users` for user meta, otherwise the plugin's capability.
		 * @param string $type Item type.
		 */
		$filtered = (string) apply_filters( 'axle_leftovers_item_capability', $cap, $type );

		return '' !== trim( $filtered ) ? $filtered : $cap;
	}

	/**
	 * Whether the current user may see and trash an item of a type. Without a
	 * user (WP-CLI, WP-Cron) it is always true: the command line is trusted.
	 *
	 * @param string $type  Item type.
	 * @param string $scope site or network.
	 * @return bool
	 */
	public static function user_can_item( string $type, string $scope = 'site' ): bool {
		if ( get_current_user_id() < 1 ) {
			return true;
		}
		if ( 'network' === $scope && ! current_user_can( self::capability( true ) ) ) {
			return false;
		}
		$cap = self::item_capability( $type );

		return self::capability( 'sitemeta' === $type ) === $cap || current_user_can( $cap );
	}

	/**
	 * Days a batch stays in the trash before the daily purge.
	 *
	 * @return int
	 */
	public static function retention_days(): int {
		/**
		 * Filters how many days trashed items are kept.
		 *
		 * @param int $days Days, 1 to 3650. Default from the settings, 30.
		 */
		return max( 1, min( 3650, (int) apply_filters( 'axle_leftovers_retention_days', self::all()['retention_days'] ) ) );
	}

	/**
	 * Largest table that still gets an SQL export, in bytes.
	 *
	 * @return int
	 */
	public static function export_max_bytes(): int {
		/**
		 * Filters the size above which a table is only renamed, without an SQL export.
		 *
		 * @param int $bytes Bytes. Default 200 MB.
		 */
		return max( 0, (int) apply_filters( 'axle_leftovers_export_max_bytes', self::all()['export_max_mb'] * MB_IN_BYTES ) );
	}

	/**
	 * Whether purging keeps the export files.
	 *
	 * @return bool
	 */
	public static function keep_exports(): bool {
		/**
		 * Filters whether purging the trash keeps the export files.
		 *
		 * @param bool $keep Default from the settings, false.
		 */
		return (bool) apply_filters( 'axle_leftovers_keep_exports', self::all()['keep_exports'] );
	}

	/**
	 * Whether the runtime ledger records who creates things.
	 *
	 * @return bool
	 */
	public static function runtime_ledger(): bool {
		return self::all()['runtime_ledger'];
	}

	/**
	 * Whether new meta keys are recorded with their owner.
	 *
	 * @param string $meta_type post, user, term or comment.
	 * @return bool
	 */
	public static function track_meta_keys( string $meta_type ): bool {
		$all = self::all();

		/**
		 * Filters whether first-seen meta keys of a type are recorded.
		 *
		 * @param bool   $track     Default from the settings, true.
		 * @param string $meta_type post, user, term or comment.
		 */
		return (bool) apply_filters( 'axle_leftovers_track_meta_keys', $all['runtime_ledger'] && $all['track_meta_keys'], $meta_type );
	}

	/**
	 * Whether the online lookup of Unknown items is on.
	 *
	 * @return bool
	 */
	public static function online_lookup(): bool {
		/**
		 * Filters whether the online lookup of Unknown items may run. The setting
		 * has to be on as well: a filter can only turn the lookup off.
		 *
		 * @param bool $enabled True when the setting is on.
		 */
		return self::all()['online_lookup'] && (bool) apply_filters( 'axle_leftovers_lookup_enabled', true );
	}

	/**
	 * Whether downloading the full signature list is on.
	 *
	 * @return bool
	 */
	public static function remote_dataset(): bool {
		/**
		 * Filters whether the full signature list may be downloaded. The setting
		 * has to be on as well: a filter can only turn the download off.
		 *
		 * @param bool $enabled True when the setting is on.
		 */
		return self::all()['remote_dataset'] && (bool) apply_filters( 'axle_leftovers_dataset_download_enabled', true );
	}

	/**
	 * Rows read per scan step.
	 *
	 * @return int
	 */
	public static function scan_batch_size(): int {
		/**
		 * Filters how many rows one scan step reads from a table (options, meta).
		 *
		 * @param int $size Rows, 100 to 1000000. Default 20000.
		 */
		return max( 100, min( 1000000, (int) apply_filters( 'axle_leftovers_scan_batch_size', 20000 ) ) );
	}

	/**
	 * Posts copied, deleted or re-inserted per query for theme content.
	 *
	 * @return int
	 */
	public static function post_batch_size(): int {
		/**
		 * Filters how many posts are copied, deleted or restored per query
		 * when moving theme content to the trash.
		 *
		 * @param int $size Posts, 10 to 5000. Default 500.
		 */
		return max( 10, min( 5000, (int) apply_filters( 'axle_leftovers_post_batch_size', 500 ) ) );
	}

	/**
	 * Days a post type or taxonomy must go unregistered before it is listed.
	 *
	 * @return int
	 */
	public static function observe_days(): int {
		/**
		 * Filters how many days a post type or taxonomy must have gone
		 * unregistered, on every kind of request that is watched, before
		 * Leftovers calls it unregistered and lists its content.
		 *
		 * @param int $days Days, 1 to 365. Default from the settings, 7.
		 */
		return max( 1, min( 365, (int) apply_filters( 'axle_leftovers_observe_days', self::all()['observe_days'] ) ) );
	}

	/**
	 * Request kinds that must have been watched for the whole observation period.
	 *
	 * @return string[]
	 */
	public static function observe_kinds(): array {
		$default = array( 'front', 'admin' );

		/**
		 * Filters the kinds of request that must have been watched for the whole
		 * observation period before a post type or taxonomy counts as unregistered.
		 *
		 * @param string[] $kinds Any of front, admin, rest, cron, ajax, cli. Default front and admin.
		 */
		$filtered = (array) apply_filters( 'axle_leftovers_observe_kinds', $default );
		$kinds    = array_values( array_intersect( array( 'front', 'admin', 'rest', 'cron', 'ajax', 'cli' ), array_map( 'strval', $filtered ) ) );

		return $kinds ? $kinds : $default;
	}

	/**
	 * Most posts or terms a content item may hold to be moved from the screen or REST.
	 *
	 * @return int 0 for no limit.
	 */
	public static function content_max_rows(): int {
		/**
		 * Filters the most posts or terms one item may hold to be moved to the trash
		 * in a web request. A bigger item has to go through WP-CLI, which has no
		 * time limit. Use 0 for no limit.
		 *
		 * @param int $rows Rows, 0 or 1000 and up. Default 100000.
		 */
		$rows = (int) apply_filters( 'axle_leftovers_content_max_rows', 100000 );

		return $rows < 1 ? 0 : max( 1000, $rows );
	}

	/**
	 * Titles shown to help a person recognise a post type or taxonomy.
	 *
	 * @return int
	 */
	public static function sample_size(): int {
		/**
		 * Filters how many example titles are shown for a post type or taxonomy.
		 *
		 * @param int $size Titles, 1 to 20. Default 5.
		 */
		return max( 1, min( 20, (int) apply_filters( 'axle_leftovers_sample_size', 5 ) ) );
	}

	/**
	 * Meta rows copied, deleted or re-inserted per query.
	 *
	 * @return int
	 */
	public static function meta_batch_size(): int {
		/**
		 * Filters how many meta rows are copied, deleted or restored per query.
		 *
		 * @param int $size Rows, 10 to 10000. Default 1000.
		 */
		return max( 10, min( 10000, (int) apply_filters( 'axle_leftovers_meta_batch_size', 1000 ) ) );
	}

	/**
	 * Whether a confidence level needs the item name typed before trashing.
	 *
	 * @param string $confidence certain, likely, guess or unknown.
	 * @return bool
	 */
	public static function require_typed_confirmation( string $confidence ): bool {
		$default = in_array( $confidence, array( 'guess', 'unknown' ), true );

		/**
		 * Filters whether trashing items of a confidence level needs the name typed.
		 *
		 * Guess and Unknown always need it: the filter can add levels, not remove those.
		 *
		 * @param bool   $required   Default true for guess and unknown.
		 * @param string $confidence certain, likely, guess or unknown.
		 */
		$required = (bool) apply_filters( 'axle_leftovers_require_typed_confirmation', $default, $confidence );

		return $default || $required;
	}

	/**
	 * What happens when a plugin whose items are in the trash is activated again.
	 *
	 * @param string $slug Plugin slug.
	 * @return string ask, restore or off.
	 */
	public static function reinstall_mode( string $slug = '' ): string {
		$default = self::all()['reinstall_offer'] ? 'ask' : 'off';

		/**
		 * Filters what Leftovers does when a plugin comes back and its data is in the trash:
		 * `ask` stops the activation on the screen to preview and choose (and stops WP-CLI with the
		 * commands to run), `restore` brings back what does not clash with anything, with no question, and
		 * `off` does nothing. Items that clash are never replaced without a choice.
		 *
		 * @param string $mode ask, restore or off. Default `ask`, or `off` when the setting is off.
		 * @param string $slug Plugin slug.
		 */
		$mode = apply_filters( 'axle_leftovers_reinstall_mode', $default, $slug );

		return in_array( $mode, array( 'ask', 'restore', 'off' ), true ) ? (string) $mode : $default;
	}

	/**
	 * What uninstall does with items still in the trash.
	 *
	 * @return string purge or restore.
	 */
	public static function uninstall_trash_policy(): string {
		/**
		 * Filters what uninstalling does with the trash: `purge` deletes it, `restore` puts everything back.
		 *
		 * @param string $policy Default `purge`.
		 */
		$policy = apply_filters( 'axle_leftovers_uninstall_trash_policy', 'purge' );

		return 'restore' === $policy ? 'restore' : 'purge';
	}

	/**
	 * Confidence levels and their labels.
	 *
	 * @return array<string, string>
	 */
	public static function confidence_levels(): array {
		$levels = array(
			'certain' => __( 'Certain', 'axle-leftovers' ),
			'likely'  => __( 'Likely', 'axle-leftovers' ),
			'guess'   => __( 'Guess', 'axle-leftovers' ),
			'unknown' => __( 'Unknown', 'axle-leftovers' ),
		);

		/**
		 * Filters the labels of the confidence levels. The four keys are fixed.
		 *
		 * @param array $levels Level => label.
		 */
		$filtered = (array) apply_filters( 'axle_leftovers_confidence_levels', $levels );
		foreach ( array_keys( $levels ) as $key ) {
			if ( isset( $filtered[ $key ] ) && is_string( $filtered[ $key ] ) && '' !== $filtered[ $key ] ) {
				$levels[ $key ] = $filtered[ $key ];
			}
		}

		return $levels;
	}

	/**
	 * Item types and their labels.
	 *
	 * @return array<string, string>
	 */
	public static function item_types(): array {
		$types = array(
			'table'        => __( 'Table', 'axle-leftovers' ),
			'option'       => __( 'Option', 'axle-leftovers' ),
			'cron'         => __( 'Cron event', 'axle-leftovers' ),
			'asaction'     => __( 'Scheduled action', 'axle-leftovers' ),
			'postmeta'     => __( 'Post meta', 'axle-leftovers' ),
			'usermeta'     => __( 'User meta', 'axle-leftovers' ),
			'termmeta'     => __( 'Term meta', 'axle-leftovers' ),
			'commentmeta'  => __( 'Comment meta', 'axle-leftovers' ),
			'folder'       => __( 'Uploads folder', 'axle-leftovers' ),
			'template'     => __( 'Theme templates', 'axle-leftovers' ),
			'globalstyles' => __( 'Theme global styles', 'axle-leftovers' ),
			'customcss'    => __( 'Theme custom CSS', 'axle-leftovers' ),
			'posttype'     => __( 'Post type content', 'axle-leftovers' ),
			'taxonomy'     => __( 'Taxonomy terms', 'axle-leftovers' ),
			'role'         => __( 'Role', 'axle-leftovers' ),
			'cap'          => __( 'Capability', 'axle-leftovers' ),
			'sitemeta'     => __( 'Network option', 'axle-leftovers' ),
		);

		/**
		 * Filters which item types are scanned and listed. Remove a type to skip it.
		 * Only the built-in types can be scanned; unknown keys are dropped.
		 *
		 * @param array $types Type => label.
		 */
		$filtered = (array) apply_filters( 'axle_leftovers_item_types', $types );
		$out      = array();
		foreach ( $filtered as $type => $label ) {
			if ( isset( $types[ $type ] ) ) {
				$out[ $type ] = is_string( $label ) && '' !== $label ? $label : $types[ $type ];
			}
		}

		return $out;
	}
}
