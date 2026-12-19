<?php
/**
 * Abilities for AI agents and other Abilities API clients.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Leftovers' abilities on WordPress 6.9 and later. On older
 * WordPress nothing here runs.
 *
 * The trash-items and purge-trash abilities are destructive; restore-items and
 * rescan are not read-only, so Axle Read-Only Mode refuses them during a freeze. The
 * trash itself refuses too.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-leftovers';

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
	 * Sets up the abilities.
	 *
	 * @param Scanner             $scanner   Scanner.
	 * @param Trash               $trash     Trash.
	 * @param DatasetUpdater|null $updater   Downloaded list. Default: the stored one.
	 * @param Reinstall|null      $reinstall Reinstall restore. Default: a new one.
	 */
	public function __construct( Scanner $scanner, Trash $trash, ?DatasetUpdater $updater = null, ?Reinstall $reinstall = null ) {
		$this->scanner   = $scanner;
		$this->trash     = $trash;
		$this->updater   = $updater ?? new DatasetUpdater();
		$this->reinstall = $reinstall ?? new Reinstall( $trash, new Inventory() );
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Axle Leftovers category the abilities belong to.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Leftovers', 'axle-leftovers' ),
				'description' => __( 'Find what deleted plugins and themes left behind, with evidence, and move it to a trash with undo.', 'axle-leftovers' ),
			)
		);
	}

	/**
	 * Registers the 16 abilities, from list-leftovers to delete-dataset.
	 */
	public function register_abilities(): void {
		$permission = static function (): bool {
			return current_user_can( Settings::capability() );
		};
		$types      = array_keys( Settings::item_types() );
		$levels     = array_keys( Attribution::RANK );
		$item       = array(
			'type'       => 'object',
			'properties' => array(
				'id'         => array( 'type' => 'string' ),
				'type'       => array( 'type' => 'string' ),
				'name'       => array( 'type' => 'string' ),
				'scope'      => array( 'type' => 'string' ),
				'owner'      => array( 'type' => 'string' ),
				'owner_name' => array( 'type' => 'string' ),
				'owner_kind' => array( 'type' => 'string' ),
				'confidence' => array( 'type' => 'string' ),
				'evidence'   => array( 'type' => 'array' ),
				'rows'       => array( 'type' => 'integer' ),
				'bytes'      => array( 'type' => 'integer' ),
				'autoload'   => array( 'type' => 'boolean' ),
				'detail'     => array( 'type' => 'object' ),
				'summary'    => array( 'type' => 'object' ),
				'refs'       => array( 'type' => 'array' ),
			),
		);
		$row        = array(
			'type'       => 'object',
			'properties' => array(
				'id'          => array( 'type' => 'integer' ),
				'batch'       => array( 'type' => 'string' ),
				'type'        => array( 'type' => 'string' ),
				'name'        => array( 'type' => 'string' ),
				'owner'       => array( 'type' => 'string' ),
				'confidence'  => array( 'type' => 'string' ),
				'bytes'       => array( 'type' => 'integer' ),
				'export'      => array( 'type' => 'string' ),
				'status'      => array( 'type' => 'string' ),
				'trashed_gmt' => array( 'type' => 'string' ),
			),
		);
		$rows       = array(
			'type'  => 'array',
			'items' => $row,
		);

		$this->ability(
			'list-leftovers',
			__( 'List leftovers', 'axle-leftovers' ),
			__( 'Tables, options, cron events, meta keys, uploads folders, roles, capabilities, the settings, templates, global styles and custom CSS of deleted themes, and the posts and terms of post types and taxonomies nothing registers any more, left by deleted plugins and themes, with the owner, confidence and evidence. Filter by plugin slug (empty string for unknown items), theme folder name, owner kind (plugin or theme), type or confidence.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'plugin'     => array( 'type' => 'string' ),
					'theme'      => array( 'type' => 'string' ),
					'kind'       => array(
						'type' => 'string',
						'enum' => array( 'plugin', 'theme', 'mu-plugin' ),
					),
					'type'       => array(
						'type' => 'string',
						'enum' => $types,
					),
					'confidence' => array(
						'type' => 'string',
						'enum' => $levels,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'  => 'array',
				'items' => $item,
			),
			array( $this, 'list_leftovers' ),
			$permission,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-item',
			__( 'Get one leftover', 'axle-leftovers' ),
			__( 'One listed item with its evidence, size and reference check result. For a post type or taxonomy it also holds a summary: counts per status, dates, meta, comments and relationships, and example titles.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'type' => array(
						'type' => 'string',
						'enum' => $types,
					),
					'name' => array( 'type' => 'string' ),
				),
				'required'             => array( 'type', 'name' ),
				'additionalProperties' => false,
			),
			$item,
			array( $this, 'get_item' ),
			$permission,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'get-observation',
			__( 'Get the observation record', 'axle-leftovers' ),
			__( 'Which kinds of request (front end, admin, REST, cron, AJAX, WP-CLI) Leftovers has watched for registered post types and taxonomies, since when, and when a type that nothing registers can first be listed.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'days'       => array( 'type' => 'integer' ),
					'since'      => array( 'type' => 'string' ),
					'kinds'      => array( 'type' => 'array' ),
					'post_types' => array( 'type' => 'integer' ),
					'taxonomies' => array( 'type' => 'integer' ),
					'ready'      => array( 'type' => 'string' ),
				),
			),
			array( $this, 'get_observation' ),
			$permission,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'list-trash',
			__( 'List the trash', 'axle-leftovers' ),
			__( 'Items in the Leftovers trash, with their batch, owner, size and export.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
				'default'              => array(),
			),
			$rows,
			array( $this, 'list_trash' ),
			$permission,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'trash-items',
			__( 'Move leftovers to the trash', 'axle-leftovers' ),
			__( 'Exports, then moves the items to the trash as one batch. Refuses items in use, items active code references, and Guess or Unknown items unless each name is repeated in confirm_names. Posts of a post type and terms of a taxonomy always need their name repeated in confirm_names, and are refused until the type has gone unregistered for the observation period.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'items'         => array(
						'type'     => 'array',
						'minItems' => 1,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'type' => array(
									'type' => 'string',
									'enum' => $types,
								),
								'name' => array( 'type' => 'string' ),
							),
							'required'             => array( 'type', 'name' ),
							'additionalProperties' => false,
						),
					),
					'confirm_names' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
				'required'             => array( 'items' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'batch' => array( 'type' => 'string' ),
					'items' => $rows,
				),
			),
			array( $this, 'trash_items' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			)
		);

		$this->ability(
			'restore-items',
			__( 'Restore from the trash', 'axle-leftovers' ),
			__( 'Puts a trashed batch, or single trashed items, back where they were.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'batch' => array( 'type' => 'string' ),
					'items' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'restored' => $rows,
					'failed'   => array( 'type' => 'array' ),
				),
			),
			array( $this, 'restore_items' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$plan_schema = array(
			'type'       => 'object',
			'properties' => array(
				'plugins' => array( 'type' => 'array' ),
				'plan'    => array( 'type' => 'array' ),
			),
		);
		$this->ability(
			'preview-reinstall',
			__( 'Preview a reinstalled plugin\'s data', 'axle-leftovers' ),
			__( 'Without a plugin: the installed plugins whose old data is in the trash. With one: what restoring each trashed item would do now (free, clashes with something the plugin wrote, identical, taken).', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'plugin' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			$plan_schema,
			array( $this, 'preview_reinstall' ),
			$permission,
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$this->ability(
			'restore-reinstall',
			__( 'Bring back a reinstalled plugin\'s data', 'axle-leftovers' ),
			__( 'Restores the trashed data of an installed plugin. `items` maps a trash item ID to `restore` (nothing is in the way) or `use_old` (the plugin wrote its own; its current data goes to the trash first). Items not listed are left alone. Returns an `undo` ID.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'plugin' => array( 'type' => 'string' ),
					'items'  => array( 'type' => 'object' ),
				),
				'required'             => array( 'plugin', 'items' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'entry'  => array( 'type' => 'object' ),
					'failed' => array( 'type' => 'array' ),
				),
			),
			array( $this, 'restore_reinstall' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			)
		);

		$this->ability(
			'undo-reinstall',
			__( 'Undo a reinstall restore', 'axle-leftovers' ),
			__( 'Moves what a reinstall restore brought back into the trash again, and puts back what it replaced.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array( 'type' => 'string' ),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'entry'  => array( 'type' => 'object' ),
					'failed' => array( 'type' => 'array' ),
				),
			),
			array( $this, 'undo_reinstall' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			)
		);

		$this->ability(
			'purge-trash',
			__( 'Empty the trash', 'axle-leftovers' ),
			__( 'Deletes trashed items for good: all of them, one batch, or those trashed more than older_than days ago.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'older_than' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'batch'      => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array( 'purged' => $rows ),
			),
			array( $this, 'purge_trash' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			)
		);

		$this->ability(
			'rescan',
			__( 'Scan for leftovers', 'axle-leftovers' ),
			__( 'Runs the scan for up to 20 seconds; WP-Cron finishes the rest. rescan_signatures reads every installed plugin\'s code again.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'rescan_signatures' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'finished' => array( 'type' => 'boolean' ),
					'items'    => array( 'type' => 'integer' ),
				),
			),
			array( $this, 'rescan' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$this->ability(
			'lookup-item',
			__( 'Look up an Unknown item online', 'axle-leftovers' ),
			__( 'Searches the code of every WordPress.org plugin for the name of a listed leftover with no owner, through veloria.dev, and returns the plugins that name it. Needs the online lookup turned on in Settings. Sends only the item name. Results are cached and requests are spaced out.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'type'    => array( 'type' => 'string' ),
					'name'    => array( 'type' => 'string' ),
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'required'             => array( 'type', 'name' ),
				'additionalProperties' => false,
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'confidence' => array( 'type' => 'string' ),
					'total'      => array( 'type' => 'integer' ),
					'candidates' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'slug'     => array( 'type' => 'string' ),
								'name'     => array( 'type' => 'string' ),
								'installs' => array( 'type' => 'integer' ),
								'url'      => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			array( $this, 'lookup_item' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$settings_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'retention_days'  => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 3650,
				),
				'export_max_mb'   => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'keep_exports'    => array( 'type' => 'boolean' ),
				'runtime_ledger'  => array( 'type' => 'boolean' ),
				'track_meta_keys' => array( 'type' => 'boolean' ),
				'online_lookup'   => array( 'type' => 'boolean' ),
				'remote_dataset'  => array( 'type' => 'boolean' ),
				'reinstall_offer' => array( 'type' => 'boolean' ),
				'observe_days'    => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 365,
				),
			),
			'additionalProperties' => false,
		);

		$this->ability(
			'get-settings',
			__( 'Get the settings', 'axle-leftovers' ),
			__( 'How long the trash keeps items, what is recorded, and whether the online lookup and the full list download are allowed.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
				'default'              => array(),
			),
			$settings_schema,
			array( $this, 'get_settings' ),
			$permission,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'update-settings',
			__( 'Change the settings', 'axle-leftovers' ),
			__( 'Changes the settings you pass and keeps the rest. Turning on online_lookup or remote_dataset allows the external services described in the readme. Safe to repeat.', 'axle-leftovers' ),
			array_merge( $settings_schema, array( 'minProperties' => 1 ) ),
			$settings_schema,
			array( $this, 'update_settings' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$this->ability(
			'download-dataset',
			__( 'Download the full signature list', 'axle-leftovers' ),
			__( 'Downloads the signatures of about 10,000 WordPress.org plugins from GitHub, checks the size, checksum and shape, and merges them with the bundled list. Needs the download turned on in Settings. Sends nothing from the site.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'built'       => array( 'type' => 'string' ),
					'count'       => array( 'type' => 'integer' ),
					'fetched_gmt' => array( 'type' => 'string' ),
					'size'        => array( 'type' => 'integer' ),
				),
			),
			array( $this, 'download_dataset' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		);

		$this->ability(
			'delete-dataset',
			__( 'Delete the downloaded signature list', 'axle-leftovers' ),
			__( 'Deletes the downloaded full signature list. The bundled list is used afterwards. Safe to repeat: with nothing downloaded it does nothing. Works with the download setting off.', 'axle-leftovers' ),
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'deleted' => array( 'type' => 'boolean' ),
				),
			),
			array( $this, 'delete_dataset' ),
			$permission,
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			)
		);
	}

	/**
	 * Runs the get-settings ability: the plugin's settings.
	 *
	 * @return array
	 */
	public function get_settings(): array {
		return Settings::all();
	}

	/**
	 * Changes the settings that were passed.
	 *
	 * @param array $input Settings to change.
	 * @return array The settings now.
	 */
	public function update_settings( $input ): array {
		$settings = Settings::all();
		foreach ( array_intersect_key( (array) $input, $settings ) as $key => $value ) {
			$settings[ $key ] = is_bool( $settings[ $key ] ) ? (bool) $value : (int) $value;
		}
		Settings::save( $settings );

		return Settings::all();
	}

	/**
	 * Deletes the downloaded signature list.
	 *
	 * @return array{deleted: bool}
	 */
	public function delete_dataset(): array {
		$had = null !== DatasetUpdater::meta();
		$this->updater->remove();

		return array( 'deleted' => $had );
	}

	/**
	 * Looks an item up online.
	 *
	 * @param array $input type, name, refresh.
	 * @return array|WP_Error
	 */
	public function lookup_item( $input ) {
		$input  = (array) $input;
		$result = ( new Lookup() )->for_item( $this->scanner, (string) ( $input['type'] ?? '' ), (string) ( $input['name'] ?? '' ), ! empty( $input['refresh'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'confidence' => (string) $result['result']['confidence'],
			'total'      => (int) $result['result']['total'],
			'candidates' => array_values( (array) $result['result']['candidates'] ),
		);
	}

	/**
	 * Downloads the full signature list.
	 *
	 * @return array|WP_Error
	 */
	public function download_dataset() {
		return ( new DatasetUpdater() )->download();
	}

	/**
	 * Runs the list-leftovers ability, with its filters.
	 *
	 * @param array|null $input plugin, theme, kind, type, confidence.
	 * @return array
	 */
	public function list_leftovers( $input = array() ): array {
		$input   = (array) $input;
		$filters = array(
			'type'       => (string) ( $input['type'] ?? '' ),
			'confidence' => (string) ( $input['confidence'] ?? '' ),
			'theme'      => (string) ( $input['theme'] ?? '' ),
			'kind'       => (string) ( $input['kind'] ?? '' ),
		);
		if ( isset( $input['plugin'] ) ) {
			$filters['plugin'] = (string) $input['plugin'];
		}

		return $this->scanner->items( $filters );
	}

	/**
	 * One item.
	 *
	 * @param array $input type, name.
	 * @return array|WP_Error
	 */
	public function get_item( $input ) {
		$input = (array) $input;
		$item  = $this->scanner->item( (string) ( $input['type'] ?? '' ), (string) ( $input['name'] ?? '' ) );

		if ( ! $item ) {
			return new WP_Error( 'axle_leftovers_not_listed', Messages::get( 'not_listed', (string) ( $input['name'] ?? '' ) ), array( 'status' => 404 ) );
		}
		if ( Content::is_content_type( (string) $item['type'] ) ) {
			$item['summary'] = ( new Content() )->summary( $item );
		}

		return $item;
	}

	/**
	 * What the observer has seen.
	 *
	 * @return array
	 */
	public function get_observation(): array {
		return Observer::report();
	}

	/**
	 * Runs the list-trash ability: the items in the trash now.
	 *
	 * @return array
	 */
	public function list_trash(): array {
		return array_map( array( Trash::class, 'public_row' ), $this->trash->listed( array( 'status' => 'trashed' ) ) );
	}

	/**
	 * Runs the trash-items ability.
	 *
	 * @param array $input items, confirm_names.
	 * @return array|WP_Error
	 */
	public function trash_items( $input ) {
		$input = (array) $input;

		return $this->trash->trash( (array) ( $input['items'] ?? array() ), array( 'confirm_names' => (array) ( $input['confirm_names'] ?? array() ) ) );
	}

	/**
	 * Restores items.
	 *
	 * @param array $input batch, items.
	 * @return array|WP_Error
	 */
	public function restore_items( $input ) {
		$input = (array) $input;

		return $this->trash->restore( (string) ( $input['batch'] ?? '' ), (array) ( $input['items'] ?? array() ) );
	}

	/**
	 * Previews a reinstalled plugin's data, or lists the plugins that have some waiting.
	 *
	 * @param mixed $input plugin.
	 * @return array
	 */
	public function preview_reinstall( $input ) {
		$slug = (string) ( ( (array) $input )['plugin'] ?? '' );

		return '' === $slug ? array( 'plugins' => array_values( $this->reinstall->pending() ) ) : array( 'plan' => $this->reinstall->plan( $slug ) );
	}

	/**
	 * Restores a reinstalled plugin's data.
	 *
	 * @param mixed $input plugin, items.
	 * @return array|WP_Error
	 */
	public function restore_reinstall( $input ) {
		$input  = (array) $input;
		$picked = array();
		foreach ( (array) ( $input['items'] ?? array() ) as $id => $choice ) {
			$picked[ (int) $id ] = (string) $choice;
		}
		$result = $this->reinstall->restore( (string) ( $input['plugin'] ?? '' ), $picked, 'ability' );

		return is_wp_error( $result ) ? $result : array(
			'entry'  => Reinstall::public_entry( $result['entry'] ),
			'failed' => $result['failed'],
		);
	}

	/**
	 * Undoes a reinstall restore.
	 *
	 * @param mixed $input id.
	 * @return array|WP_Error
	 */
	public function undo_reinstall( $input ) {
		$result = $this->reinstall->undo( (string) ( ( (array) $input )['id'] ?? '' ) );

		return is_wp_error( $result ) ? $result : array(
			'entry'  => Reinstall::public_entry( $result['entry'] ),
			'failed' => $result['failed'],
		);
	}

	/**
	 * Purges the trash.
	 *
	 * @param array|null $input older_than, batch.
	 * @return array|WP_Error
	 */
	public function purge_trash( $input = array() ) {
		$input = (array) $input;
		$args  = array( 'batch' => (string) ( $input['batch'] ?? '' ) );
		if ( isset( $input['older_than'] ) ) {
			$args['older_than'] = (int) $input['older_than'];
		}
		$result = $this->trash->purge( $args );

		return is_wp_error( $result ) ? $result : array( 'purged' => $result );
	}

	/**
	 * Scans.
	 *
	 * @param array|null $input rescan_signatures.
	 * @return array
	 */
	public function rescan( $input = array() ): array {
		$input = (array) $input;
		$this->scanner->start( ! empty( $input['rescan_signatures'] ) );
		$done = $this->scanner->step( 20.0 );

		return array(
			'finished' => $done,
			'items'    => count( $this->scanner->items() ),
		);
	}

	/**
	 * Registers one ability.
	 *
	 * @param string   $name        Name without the category.
	 * @param string   $label       Label.
	 * @param string   $description Description.
	 * @param array    $input       Input schema.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Callback.
	 * @param callable $permission  Permission callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		wp_register_ability(
			self::CATEGORY . '/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => $output,
				'execute_callback'    => $execute,
				'permission_callback' => $permission,
				'meta'                => array(
					'annotations'  => $annotations,
					'show_in_rest' => true,
					// Clients such as the MCP adapter only list abilities marked public:
					// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
					'public'       => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}
}
