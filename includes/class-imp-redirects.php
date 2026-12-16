<?php
/**
 * Impressions Control — v0.11 · Module: redirects (old Wix URLs and the like)
 *
 *   GET  /redirects                 { q?, page?, per_page? }
 *   POST /redirects                 { items:[{source,target,code?}], confirm? }  up to 500, dry run unless confirm:true
 *   POST /redirects/delete          { ids:[...], confirm? }
 *
 * Plugin-owned table (wp_imp_redirects), NOT AIOSEO's redirect manager: AIOSEO's
 * table uses internal hashes that cannot be written safely from outside, and
 * this way every batch is revertible (POST /revert). If AIOSEO Pro's own
 * redirects are also in use, AIOSEO runs first; keep a given URL in one place.
 *
 * A rule only fires on a 404: it can never hijack a URL that has a real page.
 * Codes: 301, 302, 307, 308, or 410 (gone, no target). Source is a path
 * ("/old-page", query string ignored, case-insensitive, trailing slash ignored).
 * Target is a path or an https URL. Self-redirects and two-rule loops are refused;
 * chains are reported as warnings.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_Redirects {

	const DB_VERSION        = '1';
	const OPTION_DB_VERSION = 'imp_redirects_db_version';
	const BATCH_MAX         = 500;
	const CODES             = [ 301, 302, 307, 308, 410 ];

	public static function init() {
		add_action( 'plugins_loaded', [ __CLASS__, 'maybe_upgrade' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_redirect' ], 1 );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'imp_redirects';
	}

	public static function install() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source      VARCHAR(500) NOT NULL,
			source_hash CHAR(32)     NOT NULL,
			target      TEXT         NOT NULL,
			code        SMALLINT     NOT NULL DEFAULT 301,
			created_at  DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_hash (source_hash)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	public static function maybe_upgrade() {
		if ( get_option( self::OPTION_DB_VERSION ) !== self::DB_VERSION ) { self::install(); }
	}

	/* ---- pure helpers (unit-tested) ---- */

	/** "/Old-Page/?x=1#y" -> "/old-page". Returns '' when it is not a usable path. */
	public static function normalise_path( $url ) {
		$url  = trim( (string) $url );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $path && 0 !== strpos( $url, '/' ) ) { return ''; }
		$path = strtolower( rawurldecode( $path ) );
		if ( '' === $path || '/' !== $path[0] ) { return ''; }
		$path = '/' . trim( preg_replace( '#/+#', '/', $path ), '/' );
		return $path;
	}

	/** Paths that must never be redirected away. */
	public static function reserved( $path ) {
		return '/' === $path || (bool) preg_match( '#^/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php)(/|$)#', $path );
	}

	/** [ok, cleaned target | message] */
	public static function clean_target( $t ) {
		$t = trim( (string) $t );
		if ( '' === $t ) { return [ false, 'target is required (except for 410)' ]; }
		if ( 0 === strpos( $t, '/' ) && 0 !== strpos( $t, '//' ) ) { return [ true, $t ]; }
		if ( 0 === stripos( $t, 'https://' ) && wp_parse_url( $t, PHP_URL_HOST ) ) { return [ true, esc_url_raw( $t ) ]; }
		return [ false, 'target must be a path starting with / or an https:// URL' ];
	}

	/* ---- front end ---- */

	public static function maybe_redirect() {
		if ( ! is_404() || is_admin() ) { return; }
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = self::normalise_path( $uri );
		if ( '' === $path || self::reserved( $path ) ) { return; }
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT target, code FROM ' . self::table() . ' WHERE source_hash = %s', md5( $path ) ) );
		if ( ! $row ) { return; }
		if ( 410 === (int) $row->code ) {
			status_header( 410 );
			nocache_headers();
			echo '<!doctype html><title>Gone</title><h1>410 Gone</h1><p>This page has been removed.</p>';
			exit;
		}
		wp_redirect( $row->target, (int) $row->code, 'Impressions Control' ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/* ---- routes ---- */

	public static function register_routes() {
		IMP_Revert::route( '/redirects',        'GET',  [ __CLASS__, 'handle_list' ] );
		IMP_Revert::route( '/redirects',        'POST', [ __CLASS__, 'handle_add' ] );
		IMP_Revert::route( '/redirects/delete', 'POST', [ __CLASS__, 'handle_delete' ] );
	}

	public static function handle_list( WP_REST_Request $req ) {
		global $wpdb;
		$t        = self::table();
		$per      = max( 1, min( 200, (int) ( $req->get_param( 'per_page' ) ?: 50 ) ) );
		$page     = max( 1, (int) ( $req->get_param( 'page' ) ?: 1 ) );
		$q        = trim( (string) $req->get_param( 'q' ) );
		$where    = '';
		$args     = [];
		if ( '' !== $q ) {
			$like  = '%' . $wpdb->esc_like( $q ) . '%';
			$where = ' WHERE source LIKE %s OR target LIKE %s';
			$args  = [ $like, $like ];
		}
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t}{$where}", $args ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) );
		$sql   = "SELECT id, source, target, code, created_at FROM {$t}{$where} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, [ $per, ( $page - 1 ) * $per ] ) ), ARRAY_A );
		return [ 'total' => $total, 'page' => $page, 'per_page' => $per, 'redirects' => $rows ?: [] ];
	}

	private static function row_by_hash( $hash ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE source_hash = %s', $hash ), ARRAY_A );
	}

	public static function handle_add( WP_REST_Request $req ) {
		global $wpdb;
		$b     = IMP_Revert::body( $req );
		$items = isset( $b['items'] ) && is_array( $b['items'] ) ? $b['items'] : [];
		if ( ! $items ) { return IMP_Revert::err( 'no_items', 'items (array of {source, target, code?}) is required' ); }
		if ( count( $items ) > self::BATCH_MAX ) { return IMP_Revert::err( 'too_many', 'At most ' . self::BATCH_MAX . ' items per call; split the batch' ); }

		$plan = []; $errors = []; $warnings = []; $seen = [];
		foreach ( $items as $i => $it ) {
			$it   = is_array( $it ) ? $it : [];
			$src  = self::normalise_path( $it['source'] ?? '' );
			$code = (int) ( $it['code'] ?? 301 );
			if ( '' === $src )                     { $errors[] = [ 'index' => $i, 'error' => 'source must be a path like /old-page' ]; continue; }
			if ( self::reserved( $src ) )          { $errors[] = [ 'index' => $i, 'source' => $src, 'error' => 'reserved path (home, wp-admin, wp-json, wp-content...)' ]; continue; }
			if ( ! in_array( $code, self::CODES, true ) ) { $errors[] = [ 'index' => $i, 'source' => $src, 'error' => 'code must be one of ' . implode( ', ', self::CODES ) ]; continue; }
			if ( isset( $seen[ $src ] ) )          { $errors[] = [ 'index' => $i, 'source' => $src, 'error' => 'duplicate source in this batch' ]; continue; }
			$seen[ $src ] = true;
			if ( 410 === $code ) { $target = ''; }
			else {
				list( $ok, $target ) = self::clean_target( $it['target'] ?? '' );
				if ( ! $ok ) { $errors[] = [ 'index' => $i, 'source' => $src, 'error' => $target ]; continue; }
				if ( self::normalise_path( $target ) === $src && ( 0 === strpos( $target, '/' ) || wp_parse_url( $target, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
					$errors[] = [ 'index' => $i, 'source' => $src, 'error' => 'redirects to itself' ]; continue;
				}
			}
			$plan[ $src ] = [ 'source' => $src, 'target' => $target, 'code' => $code ];
		}
		// Loops and chains, judged against this batch plus what is already stored.
		foreach ( $plan as $src => $r ) {
			if ( '' === $r['target'] ) { continue; }
			$tp = self::normalise_path( $r['target'] );
			if ( '' === $tp ) { continue; }
			$next = isset( $plan[ $tp ] ) ? $plan[ $tp ] : self::row_by_hash( md5( $tp ) );
			if ( ! $next ) { continue; }
			$next_target = is_array( $next ) ? ( $next['target'] ?? '' ) : '';
			if ( '' !== $next_target && self::normalise_path( $next_target ) === $src ) {
				$errors[] = [ 'source' => $src, 'error' => 'loop: ' . $tp . ' redirects back to ' . $src ];
				unset( $plan[ $src ] );
			} else {
				$warnings[] = $src . ' → ' . $tp . ' is itself redirected (chain). Point it straight at the final URL.';
			}
		}
		$status = [ 'new' => 0, 'update' => 0, 'same' => 0 ];
		$rows   = [];
		foreach ( $plan as $src => $r ) {
			$ex = self::row_by_hash( md5( $src ) );
			if ( ! $ex ) { $st = 'new'; }
			elseif ( $ex['target'] === $r['target'] && (int) $ex['code'] === $r['code'] ) { $st = 'same'; }
			else { $st = 'update'; }
			$status[ $st ]++;
			$rows[] = [ 'source' => $src, 'target' => $r['target'], 'code' => $r['code'], 'status' => $st, 'existing' => $ex ];
		}
		if ( $errors && ! IMP_Revert::flag( $b['skip_invalid'] ?? false ) ) {
			return IMP_Revert::err( 'invalid_items', 'Nothing was changed. Fix these, or send skip_invalid:true to apply the valid ones.', 400, [ 'errors' => $errors ] );
		}
		$view = array_map( function ( $r ) { unset( $r['existing'] ); return $r; }, $rows );
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'counts' => $status, 'items' => $view, 'errors' => $errors, 'warnings' => array_values( array_unique( $warnings ) ), 'note' => 'Repeat with confirm:true to apply.' ];
		}

		$inserted = []; $updated = [];
		$now = current_time( 'mysql' );
		$rid = IMP_Revert::record( 'redirects', 'Redirects: ' . $status['new'] . ' new, ' . $status['update'] . ' updated', [ 'inserted' => [], 'updated' => [], 'deleted' => [] ], [], $req );
		foreach ( $rows as $r ) {
			if ( 'same' === $r['status'] ) { continue; }
			if ( 'update' === $r['status'] ) {
				$wpdb->update( self::table(), [ 'target' => $r['target'], 'code' => $r['code'] ], [ 'id' => (int) $r['existing']['id'] ] );
				$updated[] = $r['existing'];
			} else {
				$wpdb->insert( self::table(), [ 'source' => $r['source'], 'source_hash' => md5( $r['source'] ), 'target' => $r['target'], 'code' => $r['code'], 'created_at' => $now ] );
				$inserted[] = (int) $wpdb->insert_id;
			}
		}
		self::set_before( $rid, [ 'inserted' => $inserted, 'updated' => $updated, 'deleted' => [] ] );
		IMP_Revert::log( 'redirects_add', count( $inserted ) + count( $updated ), [ 'revert_id' => $rid, 'new' => count( $inserted ), 'updated' => count( $updated ) ], $req );
		return [ 'ok' => true, 'counts' => $status, 'errors' => $errors, 'warnings' => array_values( array_unique( $warnings ) ), 'revert_id' => $rid ];
	}

	/** Fill in the before-state once the ids are known (record() runs first so a crash still leaves an entry). */
	private static function set_before( $rid, $before ) {
		$store = IMP_Revert::opt( IMP_Revert::STORE_OPT, [] );
		foreach ( $store as &$e ) { if ( (int) $e['id'] === (int) $rid ) { $e['before'] = $before; } }
		unset( $e );
		update_option( IMP_Revert::STORE_OPT, $store, false );
	}

	public static function handle_delete( WP_REST_Request $req ) {
		global $wpdb;
		$b   = IMP_Revert::body( $req );
		$ids = isset( $b['ids'] ) && is_array( $b['ids'] ) ? array_values( array_unique( array_filter( array_map( 'intval', $b['ids'] ) ) ) ) : [];
		if ( ! $ids ) { return IMP_Revert::err( 'no_ids', 'ids (array of redirect ids) is required' ); }
		if ( count( $ids ) > self::BATCH_MAX ) { return IMP_Revert::err( 'too_many', 'At most ' . self::BATCH_MAX . ' ids per call' ); }
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE id IN ({$ph})", $ids ), ARRAY_A );
		if ( ! $rows ) { return IMP_Revert::err( 'not_found', 'None of those ids exist', 404 ); }
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'would_delete' => count( $rows ), 'items' => array_map( function ( $r ) { return [ 'id' => (int) $r['id'], 'source' => $r['source'], 'target' => $r['target'] ]; }, $rows ), 'note' => 'Repeat with confirm:true to apply.' ];
		}
		$rid = IMP_Revert::record( 'redirects', 'Delete ' . count( $rows ) . ' redirect(s)', [ 'inserted' => [], 'updated' => [], 'deleted' => $rows ], [], $req );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE id IN ({$ph})", $ids ) );
		IMP_Revert::log( 'redirects_delete', count( $rows ), [ 'revert_id' => $rid ], $req );
		return [ 'ok' => true, 'deleted' => count( $rows ), 'revert_id' => $rid ];
	}

	/** Revert: delete what was inserted, restore updated rows, re-insert deleted rows. Returns its own inverse. */
	public static function revert_redirects( $entry ) {
		global $wpdb;
		$t   = self::table();
		$bef = (array) $entry['before'];
		$undo = [ 'inserted' => [], 'updated' => [], 'deleted' => [] ];
		foreach ( (array) ( $bef['inserted'] ?? [] ) as $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A );
			if ( $row ) { $undo['deleted'][] = $row; $wpdb->delete( $t, [ 'id' => (int) $id ] ); }
		}
		foreach ( (array) ( $bef['updated'] ?? [] ) as $old ) {
			$cur = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $old['id'] ), ARRAY_A );
			if ( $cur ) { $undo['updated'][] = $cur; $wpdb->update( $t, [ 'target' => $old['target'], 'code' => (int) $old['code'] ], [ 'id' => (int) $old['id'] ] ); }
		}
		foreach ( (array) ( $bef['deleted'] ?? [] ) as $old ) {
			if ( self::row_by_hash( $old['source_hash'] ) ) { continue; }
			$wpdb->insert( $t, [ 'source' => $old['source'], 'source_hash' => $old['source_hash'], 'target' => $old['target'], 'code' => (int) $old['code'], 'created_at' => $old['created_at'] ] );
			$undo['inserted'][] = (int) $wpdb->insert_id;
		}
		return [ 'undo' => $undo, 'summary' => 'Redirects restored' ];
	}
}

IMP_Revert::register_handler( 'redirects', [ 'IMP_Redirects', 'revert_redirects' ] );
IMP_Redirects::init();
