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
 * Registers Leftovers' read-only abilities on WordPress 6.9 and later. On older
 * WordPress nothing here runs. Everything that changes the site (trashing,
 * restoring, purging, settings, lookups) stays on the screen, REST and WP-CLI.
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
	 * The reinstall restore.
	 *
	 * @var Reinstall
	 */
	private Reinstall $reinstall;

	/**
	 * Sets up the abilities.
	 *
	 * @param Scanner        $scanner   Scanner.
	 * @param Trash          $trash     Trash.
	 * @param Reinstall|null $reinstall Reinstall restore. Default: a new one.
	 */
	public function __construct( Scanner $scanner, Trash $trash, ?Reinstall $reinstall = null ) {
		$this->scanner   = $scanner;
		$this->trash     = $trash;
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
				'description' => __( 'Read what deleted plugins and themes left behind, with evidence.', 'axle-leftovers' ),
			)
		);
	}

	/**
	 * Registers the six read-only abilities, from list-leftovers to get-settings.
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
