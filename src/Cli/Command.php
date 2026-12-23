<?php
/**
 * WP-CLI: wp axle-leftovers.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Cli;

use AryanX\Axle\Leftovers\Content;
use AryanX\Axle\Leftovers\DatasetUpdater;
use AryanX\Axle\Leftovers\Deletion;
use AryanX\Axle\Leftovers\Dataset;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Lookup;
use AryanX\Axle\Leftovers\Network;
use AryanX\Axle\Leftovers\Inventory;
use AryanX\Axle\Leftovers\Observer;
use AryanX\Axle\Leftovers\Reinstall;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Settings;
use AryanX\Axle\Leftovers\Signature;
use AryanX\Axle\Leftovers\Trash;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Find what deleted plugins left behind and clean it up safely, with undo.
 */
final class Command {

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
	 * The downloaded signature list.
	 *
	 * @var DatasetUpdater
	 */
	private DatasetUpdater $updater;

	/**
	 * The reinstall restore.
	 *
	 * @var Reinstall
	 */
	private Reinstall $reinstall;

	/**
	 * The network sweep.
	 *
	 * @var Network
	 */
	private Network $network;

	/**
	 * Sets up the command.
	 *
	 * @param Scanner             $scanner   Scanner.
	 * @param Trash               $trash     Trash.
	 * @param Ledger              $ledger    Ledger.
	 * @param DatasetUpdater|null $updater   Downloaded list. Default: the stored one.
	 * @param Reinstall|null      $reinstall Reinstall restore. Default: a new one.
	 * @param Network|null        $network   Network sweep. Default: a new one.
	 */
	public function __construct( Scanner $scanner, Trash $trash, Ledger $ledger, ?DatasetUpdater $updater = null, ?Reinstall $reinstall = null, ?Network $network = null ) {
		$this->scanner   = $scanner;
		$this->trash     = $trash;
		$this->ledger    = $ledger;
		$this->updater   = $updater ?? new DatasetUpdater();
		$this->reinstall = $reinstall ?? new Reinstall( $trash, new Inventory() );
		$this->network   = $network ?? new Network( $scanner, $trash, $ledger );
	}

	/**
	 * Lists leftovers from the last scan.
	 *
	 * ## OPTIONS
	 *
	 * [--plugin=<slug>]
	 * : Only items of this owner. Use --plugin= (empty) for items with no owner.
	 *
	 * [--theme=<stylesheet>]
	 * : Only items left by this theme (its folder name).
	 *
	 * [--kind=<kind>]
	 * : Only items of deleted plugins (plugin) or deleted themes (theme).
	 *
	 * [--type=<type>]
	 * : table, option, cron, asaction, postmeta, usermeta, termmeta, commentmeta, folder, template, globalstyles, customcss, posttype, taxonomy, role, cap or sitemeta.
	 *
	 * [--confidence=<level>]
	 * : certain, likely, guess or unknown.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers list --plugin=contact-form-7
	 *     wp axle-leftovers list --theme=twentytwentyone
	 *     wp axle-leftovers list --kind=theme --type=template
	 *     wp axle-leftovers list --type=posttype
	 *     wp axle-leftovers list --confidence=unknown --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ): void {
		$this->ensure_scanned();
		$filters = array(
			'type'       => (string) ( $assoc_args['type'] ?? '' ),
			'confidence' => (string) ( $assoc_args['confidence'] ?? '' ),
			'theme'      => (string) ( $assoc_args['theme'] ?? '' ),
			'kind'       => (string) ( $assoc_args['kind'] ?? '' ),
		);
		if ( array_key_exists( 'plugin', $assoc_args ) ) {
			$filters['plugin'] = true === $assoc_args['plugin'] ? '' : (string) $assoc_args['plugin'];
		}

		$rows = array();
		foreach ( $this->scanner->items( $filters ) as $item ) {
			$rows[] = array(
				'id'         => $item['id'],
				'type'       => $item['type'],
				'name'       => $item['name'],
				'owner'      => $item['owner'],
				'kind'       => $item['owner_kind'] ?? '',
				'confidence' => $item['confidence'],
				'rows'       => $item['rows'],
				'bytes'      => $item['bytes'],
				'autoload'   => $item['autoload'] ? 'yes' : 'no',
				'used_by'    => implode( ', ', $item['refs'] ),
			);
		}

		$this->print_list( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'type', 'name', 'owner', 'kind', 'confidence', 'rows', 'bytes', 'autoload', 'used_by' ) );
	}

	/**
	 * Shows one item with its evidence.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : Item type.
	 *
	 * <name>
	 * : Item name, tables with the prefix.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function show( $args, $assoc_args ): void {
		$this->ensure_scanned();
		$item = $this->scanner->item( (string) $args[0], (string) $args[1] );
		if ( ! $item ) {
			WP_CLI::error( sprintf( '%s %s is not a listed leftover. Run `wp axle-leftovers scan` first, or it is core, protected or in use.', $args[0], $args[1] ) );
			return;
		}

		if ( Content::is_content_type( (string) $item['type'] ) ) {
			// Counts per status, dates, meta, comments, relationships and example titles.
			$item['summary'] = ( new Content() )->summary( $item );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' !== $format ) {
			WP_CLI::print_value( $item, array( 'format' => $format ) );
			return;
		}

		$item['evidence'] = implode( "\n", array_column( $item['evidence'], 'text' ) );
		$item['refs']     = implode( ', ', $item['refs'] );
		$item['autoload'] = $item['autoload'] ? 'yes' : 'no';
		$rows             = array();
		foreach ( $item as $field => $value ) {
			$rows[] = array(
				'field' => $field,
				'value' => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ),
			);
		}
		Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Shows which kinds of request were watched for registered post types and taxonomies.
	 *
	 * A post type or taxonomy is only listed once nothing registered it for the
	 * observation period (7 days by default, setting observe_days) on every
	 * watched kind of request. This shows the kinds, since when, and when the
	 * first unregistered type can be listed. With a type and a name it shows
	 * where that one stands: registered, recent, watching or unregistered.
	 *
	 * ## OPTIONS
	 *
	 * [<type>]
	 * : posttype or taxonomy.
	 *
	 * [<name>]
	 * : Post type or taxonomy slug.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers observe
	 *     wp axle-leftovers observe posttype event
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function observe( $args, $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( isset( $args[1] ) ) {
			$verdict = Observer::verdict( (string) $args[0], (string) $args[1] );
			Utils\format_items(
				$format,
				array(
					array(
						'status'    => $verdict['status'],
						'days'      => $verdict['days'],
						'last_seen' => $verdict['last'] ? gmdate( 'Y-m-d H:i:s', $verdict['last'] ) : '',
						'ready'     => $verdict['ready'] ? gmdate( 'Y-m-d H:i:s', $verdict['ready'] ) : '',
					),
				),
				array( 'status', 'days', 'last_seen', 'ready' )
			);
			return;
		}

		$report = Observer::report();
		Utils\format_items( $format, $report['kinds'], array( 'kind', 'required', 'first', 'last', 'watched_days' ) );
		// A script reading csv, json or yaml gets the list alone on standard output.
		if ( 'table' !== $format ) {
			return;
		}
		WP_CLI::log( sprintf( 'Watching since %s. Period: %d days. %d post types and %d taxonomies seen.', '' !== $report['since'] ? $report['since'] . ' UTC' : 'now', $report['days'], $report['post_types'], $report['taxonomies'] ) );
		WP_CLI::log( '' !== $report['ready'] ? sprintf( 'The first unregistered type can be listed after %s UTC.', $report['ready'] ) : 'Every watched kind of request has been seen for the whole period.' );
	}

	/**
	 * Scans for leftovers now.
	 *
	 * ## OPTIONS
	 *
	 * [--rescan-signatures]
	 * : Read every installed plugin's code again.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function scan( $args, $assoc_args ): void {
		$this->scanner->run_all( ! empty( $assoc_args['rescan-signatures'] ) );
		$items = $this->scanner->items();
		WP_CLI::success( sprintf( 'Found %d leftovers from %d owners.', count( $items ), count( array_unique( array_filter( array_column( $items, 'owner' ) ) ) ) ) );
	}

	/**
	 * Sweeps every site of a multisite network.
	 *
	 * `scan` scans every site in turn. `list` shows what each owner left, with the sites. `trash <owner>` moves that owner's items to the trash of every site that has them, one batch per site. `restore <owner>` puts those batches back.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : scan, list, trash or restore.
	 *
	 * [<owner>]
	 * : With trash and restore: the owner slug, as `list` shows it.
	 *
	 * [--sites=<ids>]
	 * : With trash: only these sites, comma separated. Default: every site that has the owner.
	 *
	 * [--yes]
	 * : With trash: do not ask.
	 *
	 * [--format=<format>]
	 * : With list: table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers network scan
	 *     wp axle-leftovers network list
	 *     wp axle-leftovers network trash old-plugin --yes
	 *     wp axle-leftovers network restore old-plugin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function network( $args, $assoc_args ): void {
		if ( ! is_multisite() ) {
			WP_CLI::error( 'This is not a multisite network.' );
			return;
		}

		$action = (string) ( $args[0] ?? '' );
		$owner  = (string) ( $args[1] ?? '' );
		if ( 'scan' === $action ) {
			$this->network->run_all();
			$owners = $this->network->owners();
			WP_CLI::success( sprintf( 'Scanned %d sites. %d owners left items behind.', count( Network::state()['sites'] ), count( $owners ) ) );
			return;
		}
		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $this->network->owners() as $group ) {
				$rows[] = array(
					'owner'      => $group['owner'],
					'name'       => $group['name'],
					'confidence' => $group['confidence'],
					'sites'      => implode( ',', array_keys( $group['sites'] ) ),
					'items'      => $group['items'],
					'bytes'      => $group['bytes'],
				);
			}
			Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'owner', 'name', 'confidence', 'sites', 'items', 'bytes' ) );
			return;
		}
		if ( ( 'trash' === $action || 'restore' === $action ) && '' !== $owner ) {
			if ( 'restore' === $action ) {
				$results = $this->network->restore_owner( $owner );
			} else {
				WP_CLI::confirm( sprintf( 'Move what %s left to the trash on every site that has it?', $owner ), $assoc_args );
				$args = array( 'check_caps' => false );
				if ( isset( $assoc_args['sites'] ) ) {
					$args['site_ids'] = array_map( 'intval', explode( ',', (string) $assoc_args['sites'] ) );
				}
				$results = $this->network->trash_owner( $owner, $args );
			}
			if ( is_wp_error( $results ) ) {
				WP_CLI::error( $results->get_error_message() );
				return;
			}
			Utils\format_items( 'table', $results, array_keys( (array) reset( $results ) ) );
			if ( array_intersect( array( 'failed', 'partial' ), array_column( $results, 'status' ) ) ) {
				WP_CLI::halt( 1 );
			}
			return;
		}

		WP_CLI::error( 'Use `network scan`, `network list`, `network trash <owner>` or `network restore <owner>`.' );
	}

	/**
	 * Shows what an installed plugin wrote, before it is deleted.
	 *
	 * Lists the items Leftovers saw the plugin create that still exist. To move them to the trash after
	 * deleting the plugin, run `wp axle-leftovers scan` and then `wp axle-leftovers trash --plugin=<slug>`.
	 *
	 * ## OPTIONS
	 *
	 * <plugin>
	 * : Plugin slug or plugin file, such as `contact-form-7` or `contact-form-7/wp-contact-form-7.php`.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function preview( $args, $assoc_args ): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$wanted = (string) ( $args[0] ?? '' );
		$file   = '';
		foreach ( array_keys( get_plugins() ) as $candidate ) {
			if ( (string) $candidate === $wanted || Ledger::slug_for( (string) $candidate ) === $wanted ) {
				$file = (string) $candidate;
				break;
			}
		}
		if ( '' === $file ) {
			WP_CLI::error( sprintf( 'No installed plugin matches "%s".', $wanted ) );
			return;
		}

		$preview = ( new Deletion( $this->scanner, $this->trash, $this->ledger, new Inventory() ) )->preview( $file );
		$format  = (string) ( $assoc_args['format'] ?? 'table' );
		Utils\format_items( $format, $preview['items'], array( 'type', 'name' ) );
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( '%d items, %s.', $preview['total'], size_format( $preview['bytes'] ) ) );
		}
	}

	/**
	 * Exports items without trashing them.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : Item type.
	 *
	 * <name>...
	 * : One or more names.
	 *
	 * [--output=<folder>]
	 * : Folder for the files. Default: a new folder in the plugin's exports folder.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function export( $args, $assoc_args ): void {
		$this->ensure_scanned();
		$type   = (string) array_shift( $args );
		$output = isset( $assoc_args['output'] ) ? untrailingslashit( (string) $assoc_args['output'] ) : '';
		$files  = $this->trash->export_only(
			array_map(
				static function ( $name ) use ( $type ): array {
					return array(
						'type' => $type,
						'name' => (string) $name,
					);
				},
				$args
			),
			$output
		);
		if ( is_wp_error( $files ) ) {
			WP_CLI::error( $files->get_error_message() );
			return;
		}
		foreach ( $files as $file ) {
			WP_CLI::log( $file );
		}
		WP_CLI::success( sprintf( 'Exported %d items.', count( $files ) ) );
	}

	/**
	 * Moves items to the trash, lists the trash, or purges it.
	 *
	 * ## OPTIONS
	 *
	 * [<type-or-action>]
	 * : An item type, or `list` or `purge`.
	 *
	 * [<name>...]
	 * : Item names. Typing a name confirms Guess and Unknown items, and is always needed for a post type or taxonomy.
	 *
	 * [--plugin=<slug>]
	 * : Trash every listed item of this owner (of the given type, if any). Guess and Unknown items still need their names typed.
	 *
	 * [--theme=<stylesheet>]
	 * : Trash every listed item left by this deleted theme (of the given type, if any): its settings, options, templates, global styles and custom CSS.
	 *
	 * [--older-than=<days>]
	 * : With `purge`: only items trashed more than this many days ago. 0 purges everything.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * [--format=<format>]
	 * : With `list`: table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers trash table wp_cf7_entries option cf7_settings --yes
	 *     wp axle-leftovers trash --plugin=contact-form-7 --yes
	 *     wp axle-leftovers trash --theme=old-theme --yes
	 *     wp axle-leftovers trash posttype event --yes
	 *     wp axle-leftovers trash list
	 *     wp axle-leftovers trash purge --older-than=30 --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function trash( $args, $assoc_args ): void {
		$first = (string) ( $args[0] ?? '' );
		if ( 'list' === $first ) {
			$this->trash_list( $assoc_args );
			return;
		}
		if ( 'purge' === $first ) {
			$this->trash_purge( $assoc_args );
			return;
		}

		$this->ensure_scanned();
		$items   = array();
		$confirm = array();
		if ( isset( $assoc_args['plugin'] ) || ! empty( $assoc_args['theme'] ) ) {
			$filters = isset( $assoc_args['plugin'] ) ? array( 'plugin' => (string) $assoc_args['plugin'] ) : array( 'theme' => (string) $assoc_args['theme'] );
			if ( '' !== $first ) {
				$filters['type'] = $first;
			}
			foreach ( $this->scanner->items( $filters ) as $item ) {
				$items[] = array(
					'type' => $item['type'],
					'name' => $item['name'],
				);
			}
			$confirm = array_slice( $args, 1 );
		} else {
			// Pairs or a type followed by names: `table a b option c`.
			$type = '';
			foreach ( $args as $arg ) {
				if ( array_key_exists( (string) $arg, Settings::item_types() ) ) {
					$type = (string) $arg;
					continue;
				}
				if ( '' === $type ) {
					WP_CLI::error( 'Give an item type before the names, such as `table wp_acme_log`.' );
					return;
				}
				$items[]   = array(
					'type' => $type,
					'name' => (string) $arg,
				);
				$confirm[] = (string) $arg;
			}
		}
		if ( ! $items ) {
			WP_CLI::error( 'Nothing to trash.' );
			return;
		}

		WP_CLI::confirm( sprintf( 'Move %d items to the trash?', count( $items ) ), $assoc_args );
		$result = $this->trash->trash(
			$items,
			array(
				'confirm_names' => $confirm,
				'check_caps'    => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::success( sprintf( 'Moved %d items to the trash as batch %s. Undo: wp axle-leftovers restore %s', count( $result['items'] ), $result['batch'], $result['batch'] ) );
	}

	/**
	 * Restores a batch or one trashed item.
	 *
	 * ## OPTIONS
	 *
	 * <batch-or-item>
	 * : A batch ID, or a trash item ID (a number).
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function restore( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$target = (string) $args[0];
		$result = ctype_digit( $target ) ? $this->trash->restore( '', array( (int) $target ) ) : $this->trash->restore( $target );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		foreach ( $result['failed'] as $failed ) {
			WP_CLI::warning( $failed['message'] );
		}
		if ( ! $result['restored'] ) {
			WP_CLI::error( 'Nothing was restored.' );
			return;
		}
		if ( $result['failed'] ) {
			// Items are still in the trash, so the command failed.
			WP_CLI::error( sprintf( 'Restored %d items. %d could not be restored.', count( $result['restored'] ), count( $result['failed'] ) ) );
			return;
		}
		WP_CLI::success( sprintf( 'Restored %d items.', count( $result['restored'] ) ) );
	}

	/**
	 * Brings back the data of a plugin that was installed again.
	 *
	 * When a plugin comes back and the trash holds the tables and options it left, restoring them has
	 * to happen before it is activated, because activation creates empty tables under the same names.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list (installed plugins with data in the trash), preview <plugin>, restore <plugin>, skip <plugin> (start fresh and stop asking at activation) or undo <id>.
	 *
	 * [<target>]
	 * : The plugin slug, or with undo the ID the restore printed.
	 *
	 * [--use-old=<names>]
	 * : With restore: comma-separated names of tables or options that clash with what the plugin wrote since. Their current data goes to the trash, then the old data comes back. Without it, clashes are left alone.
	 *
	 * [--format=<format>]
	 * : With list and preview: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers reinstall list
	 *     wp axle-leftovers reinstall preview acme
	 *     wp axle-leftovers reinstall restore acme
	 *     wp axle-leftovers reinstall restore acme --use-old=acme_settings
	 *     wp axle-leftovers reinstall undo r261120101500abcd
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function reinstall( $args, $assoc_args ): void {
		$action = (string) ( $args[0] ?? '' );
		$target = (string) ( $args[1] ?? '' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );

		switch ( $action ) {
			case 'list':
				$rows = array();
				foreach ( $this->reinstall->pending() as $entry ) {
					$rows[] = array(
						'plugin'   => $entry['slug'],
						'name'     => $entry['name'],
						'active'   => $entry['active'] ? 'yes' : 'no',
						'items'    => $entry['rows'],
						'decision' => $entry['decision'],
					);
				}
				Utils\format_items( $format, $rows, array( 'plugin', 'name', 'active', 'items', 'decision' ) );
				return;

			case 'preview':
				$plan = $this->reinstall->plan( $target );
				if ( ! $plan ) {
					WP_CLI::error( 'The trash holds nothing of that plugin.' );
					return;
				}
				Utils\format_items( $format, $plan, array( 'id', 'type', 'name', 'state', 'default', 'old', 'live' ) );
				return;

			case 'skip':
				$this->reinstall->set_decision( $target, 'skipped' );
				WP_CLI::success( 'Activation will not stop for this plugin. Its old data stays in the trash.' );
				return;

			case 'restore':
				$plan   = $this->reinstall->plan( $target );
				$picked = $this->reinstall->defaults( $plan );
				$old    = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['use-old'] ?? '' ) ) ) );
				foreach ( $plan as $entry ) {
					if ( 'conflict' === $entry['state'] && in_array( $entry['name'], $old, true ) ) {
						$picked[ $entry['id'] ] = 'use_old';
					}
				}
				$result = $this->reinstall->restore( $target, $picked, 'cli' );
				if ( is_wp_error( $result ) ) {
					WP_CLI::error( $result->get_error_message() );
					return;
				}
				foreach ( $result['failed'] as $failed ) {
					WP_CLI::warning( $failed['message'] );
				}
				if ( $result['failed'] ) {
					WP_CLI::error( sprintf( 'Restored %d items. %d could not be restored. Undo: wp axle-leftovers reinstall undo %s', count( $result['entry']['restored'] ), count( $result['failed'] ), $result['entry']['id'] ) );
					return;
				}
				WP_CLI::success( sprintf( 'Restored %d items. Undo: wp axle-leftovers reinstall undo %s', count( $result['entry']['restored'] ), $result['entry']['id'] ) );
				return;

			case 'undo':
				$result = $this->reinstall->undo( $target );
				if ( is_wp_error( $result ) ) {
					WP_CLI::error( $result->get_error_message() );
					return;
				}
				foreach ( $result['failed'] as $failed ) {
					WP_CLI::warning( $failed['message'] );
				}
				if ( $result['failed'] ) {
					WP_CLI::error( sprintf( '%d items could not be undone.', count( $result['failed'] ) ) );
					return;
				}
				WP_CLI::success( 'Undone. What was restored is in the trash again.' );
				return;
		}

		WP_CLI::error( 'Use list, preview <plugin>, restore <plugin>, skip <plugin> or undo <id>.' );
	}

	/**
	 * Shows the plugins Leftovers has seen.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or show.
	 *
	 * [<slug>]
	 * : With `show`: the plugin.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function ledger( $args, $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'show' === ( $args[0] ?? '' ) ) {
			$entry = $this->ledger->get( (string) ( $args[1] ?? '' ) );
			if ( ! $entry ) {
				WP_CLI::error( 'No ledger entry for that slug.' );
				return;
			}
			WP_CLI::print_value( $entry, array( 'format' => 'table' === $format ? 'yaml' : $format ) );
			return;
		}

		$rows = array();
		foreach ( $this->ledger->all() as $entry ) {
			$signature = is_array( $entry['signature'] ) ? $entry['signature'] : Signature::blank();
			$rows[]    = array(
				'slug'       => $entry['slug'],
				'name'       => $entry['name'],
				'version'    => $entry['version'],
				'first_seen' => $entry['first_seen_gmt'],
				'removed'    => (string) $entry['removed_gmt'],
				'how'        => $entry['removed_how'],
				'sources'    => implode( ',', $entry['sources'] ),
				'names'      => array_sum( array_map( 'count', $signature ) ),
			);
		}
		Utils\format_items( $format, $rows, array( 'slug', 'name', 'version', 'first_seen', 'removed', 'how', 'sources', 'names' ) );
	}

	/**
	 * Runs `wp axle-leftovers trash list`.
	 *
	 * @param array $assoc_args Options.
	 */
	private function trash_list( array $assoc_args ): void {
		$rows = array_map( array( Trash::class, 'public_row' ), $this->trash->rows( array( 'status' => 'trashed' ) ) );
		$this->print_list( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'batch', 'type', 'name', 'owner', 'bytes', 'trashed_gmt' ) );
	}

	/**
	 * Runs `wp axle-leftovers trash purge`.
	 *
	 * @param array $assoc_args Options.
	 */
	private function trash_purge( array $assoc_args ): void {
		WP_CLI::confirm( 'Delete trashed items for good?', $assoc_args );
		$args = array();
		if ( isset( $assoc_args['older-than'] ) ) {
			$args['older_than'] = max( 0, (int) $assoc_args['older-than'] );
		}
		$result = $this->trash->purge( $args );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::success( sprintf( 'Purged %d items.', count( $result ) ) );
	}

	/**
	 * Looks an Unknown item up online: which WordPress.org plugins name it in their code.
	 *
	 * Needs the online lookup turned on in Settings. Sends only the item name to
	 * veloria.dev. Results are cached and requests are spaced out.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : Item type.
	 *
	 * <name>
	 * : Item name, tables with the prefix. It has to be a listed leftover with no owner.
	 *
	 * [--refresh]
	 * : Ask again even when a result is cached.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function lookup( $args, $assoc_args ): void {
		$this->ensure_scanned();
		$result = ( new Lookup() )->for_item( $this->scanner, (string) $args[0], (string) $args[1], ! empty( $assoc_args['refresh'] ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		$result = $result['result'];
		if ( empty( $result['candidates'] ) ) {
			WP_CLI::warning( sprintf( '%d plugins name it. No owner was picked.', (int) $result['total'] ) );
			return;
		}
		$rows = array();
		foreach ( $result['candidates'] as $plugin ) {
			$rows[] = array(
				'slug'       => $plugin['slug'],
				'name'       => $plugin['name'],
				'installs'   => $plugin['installs'],
				'url'        => $plugin['url'],
				'confidence' => $result['confidence'],
			);
		}
		Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'slug', 'name', 'installs', 'url', 'confidence' ) );
	}

	/**
	 * Shows or changes the settings.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list, get or set. Default: list.
	 *
	 * [<key>]
	 * : With get or set: retention_days, export_max_mb, keep_exports, runtime_ledger, track_meta_keys, online_lookup, remote_dataset, reinstall_offer or observe_days.
	 *
	 * [<value>]
	 * : With set: a number, or true or false for the switches. Turning on online_lookup or remote_dataset allows the external services described in the readme.
	 *
	 * [--format=<format>]
	 * : With list: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers settings
	 *     wp axle-leftovers settings get retention_days
	 *     wp axle-leftovers settings set retention_days 14
	 *     wp axle-leftovers settings set keep_exports true
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function settings( $args, $assoc_args ): void {
		$action   = (string) ( $args[0] ?? 'list' );
		$settings = Settings::all();
		$key      = (string) ( $args[1] ?? '' );

		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $settings as $name => $value ) {
				$rows[] = array(
					'key'   => $name,
					'value' => is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value,
				);
			}
			Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'key', 'value' ) );
			return;
		}
		if ( ! in_array( $action, array( 'get', 'set' ), true ) || ! array_key_exists( $key, $settings ) ) {
			WP_CLI::error( 'Use list, get <key> or set <key> <value>. Keys: ' . implode( ', ', array_keys( $settings ) ) . '.' );
			return;
		}
		if ( 'get' === $action ) {
			WP_CLI::print_value( $settings[ $key ], array( 'format' => 'json' ) );
			return;
		}

		$value = (string) ( $args[2] ?? '' );
		if ( is_bool( $settings[ $key ] ) ) {
			if ( ! in_array( strtolower( $value ), array( 'true', 'false', '1', '0', 'yes', 'no', 'on', 'off' ), true ) ) {
				WP_CLI::error( sprintf( '%s takes true or false.', $key ) );
				return;
			}
			$settings[ $key ] = in_array( strtolower( $value ), array( 'true', '1', 'yes', 'on' ), true );
		} else {
			if ( ! ctype_digit( $value ) ) {
				WP_CLI::error( sprintf( '%s takes a whole number.', $key ) );
				return;
			}
			$settings[ $key ] = (int) $value;
		}
		Settings::save( $settings );
		WP_CLI::success( sprintf( 'Set %s to %s.', $key, (string) wp_json_encode( Settings::all()[ $key ] ) ) );
	}

	/**
	 * Manages the full signature list (about 10,000 plugins).
	 *
	 * `download` needs the download turned on in Settings. It fetches the list
	 * from raw.githubusercontent.com, checks size, checksum and shape, and merges
	 * it with the bundled list. Nothing from the site is sent. `delete` removes the
	 * downloaded list and goes back to the bundled one; it works with the setting off.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : download, status, delete (or remove).
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-leftovers dataset status
	 *     wp axle-leftovers dataset download
	 *     wp axle-leftovers dataset delete
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function dataset( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$updater = $this->updater;
		switch ( (string) $args[0] ) {
			case 'download':
				$meta = $updater->download();
				if ( is_wp_error( $meta ) ) {
					WP_CLI::error( $meta->get_error_message() );
					return;
				}
				WP_CLI::success( sprintf( 'Downloaded the full list: %d plugins, built %s.', $meta['count'], $meta['built'] ) );
				break;
			case 'delete':
			case 'remove':
				$updater->remove();
				WP_CLI::success( 'Deleted the downloaded list. The bundled list is used.' );
				break;
			case 'status':
				$info = ( new Dataset() )->info();
				WP_CLI::log( sprintf( 'Bundled list: %d plugins, built %s.', $info['bundled_count'], $info['bundled_built'] ) );
				WP_CLI::log( $info['downloaded'] ? sprintf( 'Full list: %d plugins, built %s, downloaded %s UTC.', $info['downloaded']['count'], $info['downloaded']['built'], $info['downloaded']['fetched_gmt'] ) : 'Full list: not downloaded.' );
				WP_CLI::log( sprintf( 'In use: %d plugins.', $info['count'] ) );
				break;
			default:
				WP_CLI::error( 'Use download, status or delete.' );
		}
	}

	/**
	 * Prints rows that have an id. WP-CLI's own ids format joins the rows themselves, which prints "Array".
	 *
	 * @param string  $format Format.
	 * @param array[] $rows   Rows.
	 * @param array   $fields Columns.
	 */
	private function print_list( string $format, array $rows, array $fields ): void {
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}

		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Runs a scan first when there are no results yet, or they are out of date.
	 */
	private function ensure_scanned(): void {
		$this->scanner->detect_removed_outside();
		if ( $this->scanner->needs_scan() || $this->scanner->is_running() ) {
			$this->scanner->run_all();
		}
	}
}
