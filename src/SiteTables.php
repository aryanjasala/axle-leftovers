<?php
/**
 * This plugin's tables on the other sites of a network.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

defined( 'ABSPATH' ) || exit;

/**
 * Drops a site's tables with the site. Core only drops its own.
 *
 * Kept free of other classes, so uninstall.php can require it on its own.
 */
final class SiteTables {

	/**
	 * Table names without the site prefix.
	 */
	public const NAMES = array(
		'axle_leftovers_ledger',
		'axle_leftovers_seen',
		'axle_leftovers_trash',
		'axlt_',
	);

	/**
	 * Listens for site deletion.
	 */
	public static function register(): void {
		if ( is_multisite() ) {
			add_filter( 'wpmu_drop_tables', array( self::class, 'drop_with_site' ), 10, 2 );
		}
	}

	/**
	 * Adds this plugin's tables to the ones dropped with a site.
	 *
	 * @param mixed $tables  Tables core will drop.
	 * @param mixed $site_id Site being deleted.
	 * @return array
	 */
	public static function drop_with_site( $tables, $site_id ): array {
		global $wpdb;

		$tables = (array) $tables;
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		foreach ( self::NAMES as $name ) {
			if ( 'axlt_' !== $name ) {
				$tables[] = $prefix . $name;
				continue;
			}
			// Trashed tables are renamed to {prefix}axlt_<id>.
			foreach ( self::like( $prefix . $name, '' ) as $table ) {
				if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . 'axlt_\d+$/', $table ) ) {
					$tables[] = $table;
				}
			}
		}

		return $tables;
	}

	/**
	 * Drops tables left by sites deleted while the plugin was not loaded. For uninstall.
	 */
	public static function drop_orphaned(): void {
		global $wpdb;

		foreach ( self::NAMES as $name ) {
			$trashed = 'axlt_' === $name;
			$found   = self::like( $wpdb->base_prefix, $trashed ? '' : '_' . $name, $trashed ? '_axlt_' : '' );
			foreach ( $found as $table ) {
				if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '\d+_' . $name . ( $trashed ? '\d+' : '' ) . '$/', $table ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing this plugin's own table.
					$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
				}
			}
		}
	}

	/**
	 * Table names that start with a prefix and hold the given parts.
	 *
	 * @param string $start  Start of the name.
	 * @param string $end    End of the name, or an empty string for any.
	 * @param string $middle Text somewhere after the start, or an empty string.
	 * @return string[]
	 */
	private static function like( string $start, string $end, string $middle = '' ): array {
		global $wpdb;

		$pattern = $wpdb->esc_like( $start ) . '%' . ( '' !== $middle ? $wpdb->esc_like( $middle ) . '%' : '' ) . $wpdb->esc_like( $end );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds this plugin's own tables.
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) ) );
	}
}
