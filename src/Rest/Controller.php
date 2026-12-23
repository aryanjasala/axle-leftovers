<?php
/**
 * REST routes under axle-leftovers/v1.
 *
 * @package AryanX\Axle\Leftovers
 */

namespace AryanX\Axle\Leftovers\Rest;

use AryanX\Axle\Leftovers\Admin\Display;
use AryanX\Axle\Leftovers\Admin\Notices;
use AryanX\Axle\Leftovers\Content;
use AryanX\Axle\Leftovers\Deletion;
use AryanX\Axle\Leftovers\Inventory;
use AryanX\Axle\Leftovers\Ledger;
use AryanX\Axle\Leftovers\Reinstall;
use AryanX\Axle\Leftovers\Messages;
use AryanX\Axle\Leftovers\Observer;
use AryanX\Axle\Leftovers\Scanner;
use AryanX\Axle\Leftovers\Service;
use AryanX\Axle\Leftovers\Settings;
use AryanX\Axle\Leftovers\Trash;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use const AryanX\Axle\Leftovers\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Lists leftovers and the trash, and runs trash, restore, purge and scan,
 * with the same capability and checks as the screen.
 */
final class Controller implements Service {

	public const NAMESPACE = 'axle-leftovers/v1';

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
	 * Sets up the routes.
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
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Whether the current user may use the routes.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return current_user_can( Settings::capability() );
	}

	/**
	 * Whether the current user may delete plugins and use Leftovers.
	 *
	 * @return bool
	 */
	public function permission_delete(): bool {
		return current_user_can( 'delete_plugins' ) && current_user_can( Settings::capability() );
	}

	/**
	 * GET /preview: what plugins wrote, before they are deleted.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$deletion  = new Deletion( $this->scanner, $this->trash, new Ledger(), new Inventory() );
		$out       = array();
		foreach ( array_slice( array_map( 'sanitize_text_field', (array) $request->get_param( 'plugins' ) ), 0, 50 ) as $file ) {
			if ( ! isset( $installed[ $file ] ) || plugin_basename( PLUGIN_FILE ) === $file ) {
				continue;
			}
			$preview         = $deletion->preview( $file );
			$preview['name'] = (string) $installed[ $file ]['Name'];
			$preview['file'] = $file;
			$summary         = Display::count_list( $preview['counts'] );
			if ( '' !== $summary && $preview['bytes'] > 0 ) {
				/* translators: 1: list such as "3 tables and 41 options", 2: size such as "4.2 MB". */
				$summary = sprintf( __( '%1$s (%2$s)', 'axle-leftovers' ), $summary, size_format( $preview['bytes'] ) );
			}
			if ( '' !== $summary && ( $preview['sites'] > 1 || $preview['sites_unchecked'] ) ) {
				/* translators: 1: list such as "3 tables and 41 options (4.2 MB)", 2: number of sites. */
				$summary = sprintf( __( '%1$s, sites with data: %2$s', 'axle-leftovers' ), $summary, number_format_i18n( $preview['sites'] ) );
			}
			if ( $preview['sites_unchecked'] ) {
				/* translators: %s: number of sites. */
				$unchecked = sprintf( __( 'sites not counted yet: %s', 'axle-leftovers' ), number_format_i18n( $preview['sites_unchecked'] ) );
				$summary   = '' === $summary ? $unchecked : $summary . ', ' . $unchecked;
			}
			$preview['summary'] = $summary;
			$out[]              = $preview;
		}

		return new WP_REST_Response(
			array(
				'plugins' => $out,
				'nonce'   => wp_create_nonce( Deletion::NONCE ),
			)
		);
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$items = array(
			'type'     => 'array',
			'required' => true,
			'items'    => array(
				'type'       => 'object',
				'properties' => array(
					'type' => array( 'type' => 'string' ),
					'name' => array( 'type' => 'string' ),
				),
				'required'   => array( 'type', 'name' ),
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permission_delete' ),
				'args'                => array(
					'plugins' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_items' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'plugin'     => array( 'type' => 'string' ),
					'theme'      => array( 'type' => 'string' ),
					'kind'       => array(
						'type' => 'string',
						'enum' => array( 'plugin', 'theme', 'mu-plugin' ),
					),
					'type'       => array( 'type' => 'string' ),
					'confidence' => array(
						'type' => 'string',
						'enum' => array( 'certain', 'likely', 'guess', 'unknown' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/trash',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_trash' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'trash_items' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'items'         => $items,
						'confirm_names' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'older_than' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'batch'      => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'batch' => array(
						'type'    => 'string',
						'default' => '',
					),
					'items' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reinstall',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'reinstall_list' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'plugin' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reinstall/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reinstall_restore' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'plugin' => array(
						'type'     => 'string',
						'required' => true,
					),
					'items'  => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reinstall/undo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reinstall_undo' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/content',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'content' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'type' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => Content::TYPES,
					),
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/observation',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'observation' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/notice',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'notice' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * GET /items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_items( WP_REST_Request $request ): WP_REST_Response {
		$filters = array(
			'type'       => (string) $request->get_param( 'type' ),
			'confidence' => (string) $request->get_param( 'confidence' ),
			'theme'      => (string) $request->get_param( 'theme' ),
			'kind'       => (string) $request->get_param( 'kind' ),
		);
		if ( null !== $request->get_param( 'plugin' ) ) {
			$filters['plugin'] = (string) $request->get_param( 'plugin' );
		}

		return new WP_REST_Response( $this->scanner->items( $filters ) );
	}

	/**
	 * GET /trash.
	 *
	 * @return WP_REST_Response
	 */
	public function list_trash(): WP_REST_Response {
		$out = array();
		foreach ( $this->trash->batches( 'site' ) + $this->trash->batches( 'network' ) as $batch ) {
			$batch['items'] = array_map( array( Trash::class, 'public_row' ), $batch['items'] );
			$out[]          = $batch;
		}

		return new WP_REST_Response( $out );
	}

	/**
	 * POST /trash.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trash_items( WP_REST_Request $request ) {
		$result = $this->trash->trash( (array) $request->get_param( 'items' ), array( 'confirm_names' => (array) $request->get_param( 'confirm_names' ) ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * POST /restore.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		$result = $this->trash->restore( (string) $request->get_param( 'batch' ), (array) $request->get_param( 'items' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * GET /reinstall: installed plugins with data in the trash, or one plugin's preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function reinstall_list( WP_REST_Request $request ): WP_REST_Response {
		$slug = (string) $request->get_param( 'plugin' );

		return new WP_REST_Response( '' === $slug ? array( 'plugins' => array_values( $this->reinstall->pending() ) ) : array( 'plan' => $this->reinstall->plan( $slug ) ) );
	}

	/**
	 * POST /reinstall/restore.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reinstall_restore( WP_REST_Request $request ) {
		$picked = array();
		foreach ( (array) $request->get_param( 'items' ) as $id => $choice ) {
			$picked[ (int) $id ] = (string) $choice;
		}
		$result = $this->reinstall->restore( (string) $request->get_param( 'plugin' ), $picked, 'rest' );

		return is_wp_error( $result ) ? $result : new WP_REST_Response(
			array(
				'entry'  => Reinstall::public_entry( $result['entry'] ),
				'failed' => $result['failed'],
			)
		);
	}

	/**
	 * POST /reinstall/undo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reinstall_undo( WP_REST_Request $request ) {
		$result = $this->reinstall->undo( (string) $request->get_param( 'id' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response(
			array(
				'entry'  => Reinstall::public_entry( $result['entry'] ),
				'failed' => $result['failed'],
			)
		);
	}

	/**
	 * DELETE /trash.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge( WP_REST_Request $request ) {
		$args = array( 'batch' => (string) $request->get_param( 'batch' ) );
		if ( null !== $request->get_param( 'older_than' ) ) {
			$args['older_than'] = (int) $request->get_param( 'older_than' );
		}
		$result = $this->trash->purge( $args );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'purged' => $result ) );
	}

	/**
	 * POST /scan: runs the scan for up to 20 seconds; WP-Cron finishes the rest.
	 *
	 * @return WP_REST_Response
	 */
	public function scan(): WP_REST_Response {
		$this->scanner->start();
		$done = $this->scanner->step( 20.0 );

		return new WP_REST_Response(
			array(
				'finished' => $done,
				'items'    => count( $this->scanner->items() ),
			)
		);
	}

	/**
	 * GET /content: one post type or taxonomy item with its status counts and example titles.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function content( WP_REST_Request $request ) {
		$name = (string) $request->get_param( 'name' );
		$item = $this->scanner->item( (string) $request->get_param( 'type' ), $name );
		if ( ! $item ) {
			return new WP_Error( 'axle_leftovers_not_listed', Messages::get( 'not_listed', $name ), array( 'status' => 404 ) );
		}
		$item['summary'] = ( new Content() )->summary( $item );

		return new WP_REST_Response( $item );
	}

	/**
	 * GET /observation: which kinds of request were watched, and since when.
	 *
	 * @return WP_REST_Response
	 */
	public function observation(): WP_REST_Response {
		return new WP_REST_Response( Observer::report() );
	}

	/**
	 * GET /notice: what a plugin deleted over AJAX left behind.
	 *
	 * @return WP_REST_Response
	 */
	public function notice(): WP_REST_Response {
		$notices = new Notices( $this->scanner, $this->trash );

		return new WP_REST_Response( array( 'html' => array_map( array( Notices::class, 'notice_html' ), $notices->pending_messages() ) ) );
	}
}
