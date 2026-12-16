<?php
/**
 * Impressions Control — v0.11 · Module: shared revert store + activity log
 *
 * The safety net for every v0.11 write that is NOT Elementor page data
 * (those keep using IMP_Change_History):
 *   - plugin activate / deactivate  (class-imp-wpsite.php)
 *   - WordPress settings            (class-imp-wpsite.php)
 *   - Gravity Forms notifications   (class-imp-forms.php)
 *   - AIOSEO global options         (class-imp-aioseo.php)
 *   - redirects                     (class-imp-redirects.php)
 *
 * How it works: a module calls IMP_Revert::record() with the BEFORE state
 * just ahead of its write, and registers a handler for its type with
 * IMP_Revert::register_handler(). POST /revert {revert_id} calls that handler,
 * which restores the state and returns the state it just overwrote, so a
 * revert is itself recorded and can be undone.
 *
 *   POST /revert          { revert_id, dry_run?, force? }
 *   GET  /revert/history  { limit?, type? }   newest first, no before-blobs
 *   GET  /revert/{id}     one entry including its before-state
 *
 * Not a backup. It undoes changes made through the Hub; plugin file deletes
 * and database-level problems need a WP Engine backup point.
 *
 * Uses IMP_NS and imp_authed() from impressions-control.php (Bearer only).
 * The activity log is the same option IMP_Trash writes (imp_activity_log).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_Revert {

	const STORE_OPT   = 'imp_revert_store';
	const COUNTER_OPT = 'imp_revert_counter';
	const MAX         = 60;
	const LOG_OPT     = 'imp_activity_log';
	const LOG_MAX     = 200;

	/** @var array<string,callable> */
	private static $handlers = [];

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/* ---------------------------------------------------------------- */
	/*  Small helpers shared by the v0.11 modules                        */
	/* ---------------------------------------------------------------- */

	/**
	 * Read one of the plugin's own options straight from the database, skipping
	 * the object cache. WP Engine's persistent cache can serve a stale "this
	 * option does not exist" for an option added moments ago (seen live on
	 * knighthome: troubleshooting mode reported on, but the next request read it
	 * as off). Used for the options where a stale read changes behaviour.
	 */
	public static function opt( $name, $default = false ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null === $v ? $default : maybe_unserialize( $v );
	}

	/** True for true / 1 / "1" / "true" only. Anything else is false. */
	public static function flag( $v ) {
		return true === $v || 1 === $v || '1' === $v || ( is_string( $v ) && 'true' === strtolower( $v ) );
	}

	public static function body( WP_REST_Request $req ) {
		$b = $req->get_json_params();
		return is_array( $b ) ? $b : [];
	}

	public static function caller( $req = null ) {
		if ( ! ( $req instanceof WP_REST_Request ) ) { return ''; }
		$b = self::body( $req );
		$c = (string) ( $b['caller'] ?? $req->get_header( 'x-imp-caller' ) ?? '' );
		return mb_substr( sanitize_text_field( $c ), 0, 80 );
	}

	public static function err( $code, $msg, $status = 400, $extra = [] ) {
		return new WP_Error( $code, $msg, array_merge( [ 'status' => $status ], $extra ) );
	}

	/** Wrap a route callback so a thrown error comes back as JSON, not a 500 page. */
	public static function wrap( $cb ) {
		return function ( WP_REST_Request $req ) use ( $cb ) {
			try {
				return call_user_func( $cb, $req );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'module_error', $e->getMessage(), [
					'status' => 500,
					'where'  => basename( $e->getFile() ) . ':' . $e->getLine(),
				] );
			}
		};
	}

	/** Register a write route. All v0.11 routes are Bearer-authenticated. */
	public static function route( $path, $methods, $cb ) {
		register_rest_route( IMP_NS, $path, [
			'methods'             => $methods,
			'permission_callback' => 'imp_authed',
			'callback'            => self::wrap( $cb ),
		] );
	}

	/* ---------------------------------------------------------------- */
	/*  Activity log (same option as IMP_Trash, so /activity shows it)   */
	/* ---------------------------------------------------------------- */

	public static function log( $action, $ref, $extra = [], $req = null ) {
		$entry = array_merge( [
			'time'   => gmdate( 'c' ),
			'action' => $action,
			'ref'    => is_scalar( $ref ) ? (string) $ref : '',
			'caller' => self::caller( $req ),
			'ip'     => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
		], $extra );
		$log = get_option( self::LOG_OPT, [] );
		if ( ! is_array( $log ) ) { $log = []; }
		array_unshift( $log, $entry );
		update_option( self::LOG_OPT, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/* ---------------------------------------------------------------- */
	/*  Revert store                                                     */
	/* ---------------------------------------------------------------- */

	public static function register_handler( $type, $cb ) {
		self::$handlers[ $type ] = $cb;
	}

	private static function store() {
		$s = self::opt( self::STORE_OPT, [] );
		return is_array( $s ) ? $s : [];
	}

	/**
	 * Save a before-state. Call this immediately BEFORE the write.
	 * Returns the revert id to hand back to the caller.
	 */
	public static function record( $type, $label, $before, $extra = [], $req = null ) {
		$n = (int) self::opt( self::COUNTER_OPT, 0 ) + 1;
		update_option( self::COUNTER_OPT, $n, false );
		$entry = array_merge( [
			'id'          => $n,
			'time'        => gmdate( 'c' ),
			'type'        => $type,
			'label'       => $label,
			'before'      => $before,
			'caller'      => self::caller( $req ),
			'reverted_by' => null,
		], $extra );
		$store = self::store();
		array_unshift( $store, $entry );
		update_option( self::STORE_OPT, array_slice( $store, 0, self::MAX ), false );
		return $n;
	}

	/** Drop an entry whose write failed, so the history only shows real changes. */
	public static function discard( $id ) {
		$store = array_values( array_filter( self::store(), function ( $e ) use ( $id ) { return (int) $e['id'] !== (int) $id; } ) );
		update_option( self::STORE_OPT, $store, false );
	}

	private static function find( $id ) {
		foreach ( self::store() as $e ) {
			if ( (int) $e['id'] === (int) $id ) { return $e; }
		}
		return null;
	}

	private static function mark_reverted( $id, $by ) {
		$store = self::store();
		foreach ( $store as &$e ) {
			if ( (int) $e['id'] === (int) $id ) { $e['reverted_by'] = (int) $by; }
		}
		unset( $e );
		update_option( self::STORE_OPT, $store, false );
	}

	/* ---------------------------------------------------------------- */
	/*  Routes                                                           */
	/* ---------------------------------------------------------------- */

	public static function register_routes() {
		self::route( '/revert',                       'POST', [ __CLASS__, 'handle_revert' ] );
		self::route( '/revert/history',               'GET',  [ __CLASS__, 'handle_history' ] );
		self::route( '/revert/(?P<id>\d+)',           'GET',  [ __CLASS__, 'handle_get' ] );
	}

	public static function handle_revert( WP_REST_Request $req ) {
		$b  = self::body( $req );
		$id = (int) ( $b['revert_id'] ?? $req->get_param( 'revert_id' ) ?? 0 );
		if ( $id < 1 ) { return self::err( 'no_id', 'revert_id is required (see GET /revert/history)' ); }
		$entry = self::find( $id );
		if ( ! $entry ) { return self::err( 'not_found', 'No revert entry #' . $id . ' (only the last ' . self::MAX . ' are kept)', 404 ); }
		if ( ! empty( $entry['reverted_by'] ) && ! self::flag( $b['force'] ?? false ) ) {
			return self::err( 'already_reverted', 'Entry #' . $id . ' was already reverted by #' . $entry['reverted_by'] . '. Revert that one to undo it, or pass force:true.', 409 );
		}
		if ( empty( self::$handlers[ $entry['type'] ] ) ) {
			return self::err( 'no_handler', 'No revert handler for type "' . $entry['type'] . '" on this build', 500 );
		}
		if ( self::flag( $b['dry_run'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'would_revert' => self::summarise( $entry ) ];
		}
		$res = call_user_func( self::$handlers[ $entry['type'] ], $entry );
		if ( is_wp_error( $res ) ) { return $res; }
		$new = self::record( $entry['type'], 'Revert of #' . $id . ': ' . $entry['label'], $res['undo'], [ 'reverts_id' => $id ], $req );
		self::mark_reverted( $id, $new );
		self::log( 'revert', $id, [ 'type' => $entry['type'], 'new_revert_id' => $new, 'label' => $entry['label'] ], $req );
		return [
			'ok'        => true,
			'reverted'  => $id,
			'revert_id' => $new,
			'summary'   => $res['summary'] ?? '',
			'note'      => 'To undo this revert, POST /revert with revert_id ' . $new . '.',
		];
	}

	private static function summarise( $e ) {
		return [
			'id'          => (int) $e['id'],
			'time'        => $e['time'],
			'type'        => $e['type'],
			'label'       => $e['label'],
			'caller'      => $e['caller'] ?? '',
			'reverts_id'  => $e['reverts_id'] ?? null,
			'reverted_by' => $e['reverted_by'] ?? null,
		];
	}

	public static function handle_history( WP_REST_Request $req ) {
		$type  = (string) $req->get_param( 'type' );
		$limit = max( 1, min( self::MAX, (int) ( $req->get_param( 'limit' ) ?: 25 ) ) );
		$rows  = [];
		foreach ( self::store() as $e ) {
			if ( '' !== $type && $e['type'] !== $type ) { continue; }
			$rows[] = self::summarise( $e );
			if ( count( $rows ) >= $limit ) { break; }
		}
		return [ 'count' => count( $rows ), 'entries' => $rows ];
	}

	public static function handle_get( WP_REST_Request $req ) {
		$e = self::find( (int) $req['id'] );
		return $e ? $e : self::err( 'not_found', 'No such revert entry', 404 );
	}
}

IMP_Revert::init();
