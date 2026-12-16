<?php
/**
 * Impressions Control — v0.11 · Module: WordPress settings + plugin management
 *
 *   GET  /wp-settings                 allow-listed WordPress options
 *   POST /wp-settings                 { set:{...}, confirm? }  dry run unless confirm:true
 *   GET  /plugins                     every plugin: active, protected, version
 *   POST /plugins/deactivate          { plugins:[slug|file], override_protected?, reason?,
 *                                       confirm_self_disable?, dry_run? }
 *   POST /plugins/activate            { plugins:[slug|file], dry_run? }
 *   POST /plugins/delete              { plugin, confirm_delete, confirm_backup,
 *                                       override_protected?, reason? }
 *   GET  /protected-plugins           the protected list
 *   POST /protected-plugins           { add?:[slug], remove?:[slug] }
 *   GET  /plugins/troubleshooting     is troubleshooting mode on?
 *   POST /plugins/troubleshooting     { minutes }  0 = off, max 240
 *
 * Protected plugins are a guardrail, not a lock (the team must be able to
 * deactivate anything while troubleshooting):
 *   - per call:  override_protected:true (+ reason, logged)
 *   - temporary: troubleshooting mode lifts the guardrail for N minutes
 * Impressions Control itself is the one exception: deactivating it cuts the
 * Hub off from the site, so through the Hub it ALSO needs
 * confirm_self_disable:true, and it can never be deleted through the Hub.
 * Any request that names it gets a warning in the response.
 *
 * Deactivate / activate run immediately (they are reversible and the team
 * needs them fast) and record a before-state: POST /revert {revert_id}.
 * Delete is never reversible, so it needs confirm_delete AND confirm_backup,
 * and the plugin must already be inactive.
 *
 * Single-site only: network-activated plugins are not handled.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_WPSite {

	const PROTECTED_OPT    = 'imp_protected_plugins';
	const TROUBLESHOOT_OPT = 'imp_troubleshooting_until';

	/** Main list. Seeds each site; edit per site with POST /protected-plugins. */
	const PROTECTED_DEFAULT = [
		'impressions-control',
		'elementor',
		'elementor-pro',
		'all-in-one-seo-pack',
		'all-in-one-seo-pack-pro',
		'gravityforms',
		'robin-image-optimizer',
		'impressions-booking', // slug is a guess: confirm against the real folder name
	];

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	public static function register_routes() {
		IMP_Revert::route( '/wp-settings',             'GET',  [ __CLASS__, 'handle_settings_get' ] );
		IMP_Revert::route( '/wp-settings',             'POST', [ __CLASS__, 'handle_settings_set' ] );
		IMP_Revert::route( '/plugins',                 'GET',  [ __CLASS__, 'handle_plugins' ] );
		IMP_Revert::route( '/plugins/deactivate',      'POST', [ __CLASS__, 'handle_deactivate' ] );
		IMP_Revert::route( '/plugins/activate',        'POST', [ __CLASS__, 'handle_activate' ] );
		IMP_Revert::route( '/plugins/delete',          'POST', [ __CLASS__, 'handle_delete' ] );
		IMP_Revert::route( '/protected-plugins',       'GET',  [ __CLASS__, 'handle_protected_get' ] );
		IMP_Revert::route( '/protected-plugins',       'POST', [ __CLASS__, 'handle_protected_set' ] );
		IMP_Revert::route( '/plugins/troubleshooting', 'GET',  [ __CLASS__, 'handle_ts_get' ] );
		IMP_Revert::route( '/plugins/troubleshooting', 'POST', [ __CLASS__, 'handle_ts_set' ] );
	}

	/* ================================================================ */
	/*  Plugins                                                         */
	/* ================================================================ */

	private static function all_plugins() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		return get_plugins();
	}

	public static function slug_of( $file ) {
		$d = dirname( $file );
		return '.' === $d ? basename( $file, '.php' ) : $d;
	}

	/** Plugin file of THIS plugin, as WordPress lists it. */
	private static function self_file() {
		return plugin_basename( dirname( __DIR__ ) . '/impressions-control.php' );
	}

	private static function is_self( $file ) {
		return $file === self::self_file() || 'impressions-control' === self::slug_of( $file );
	}

	/** slug or plugin file -> plugin file, or null. */
	private static function resolve( $id, $all ) {
		$id = trim( (string) $id );
		if ( '' === $id ) { return null; }
		if ( isset( $all[ $id ] ) ) { return $id; }
		foreach ( $all as $file => $_ ) {
			if ( self::slug_of( $file ) === $id ) { return $file; }
		}
		return null;
	}

	public static function protected_list() {
		$l = IMP_Revert::opt( self::PROTECTED_OPT, null );
		if ( ! is_array( $l ) ) { $l = self::PROTECTED_DEFAULT; }
		return array_values( array_unique( array_map( 'strval', $l ) ) );
	}

	private static function is_protected( $file ) {
		return self::is_self( $file ) || in_array( self::slug_of( $file ), self::protected_list(), true );
	}

	private static function troubleshooting_until() {
		$t = (int) IMP_Revert::opt( self::TROUBLESHOOT_OPT, 0 );
		return $t > time() ? $t : 0;
	}

	private static function active_list() {
		$a = get_option( 'active_plugins', [] );
		return is_array( $a ) ? array_values( $a ) : [];
	}

	private static function id_list( $b ) {
		$p = $b['plugins'] ?? ( $b['plugin'] ?? [] );
		if ( is_string( $p ) ) { $p = [ $p ]; }
		return is_array( $p ) ? array_values( array_filter( array_map( 'strval', $p ) ) ) : [];
	}

	public static function handle_plugins( WP_REST_Request $req ) {
		$all    = self::all_plugins();
		$active = self::active_list();
		$upd    = get_site_transient( 'update_plugins' );
		$out    = [];
		foreach ( $all as $file => $d ) {
			$out[] = [
				'slug'             => self::slug_of( $file ),
				'file'             => $file,
				'name'             => $d['Name'],
				'version'          => $d['Version'],
				'active'           => in_array( $file, $active, true ),
				'protected'        => self::is_protected( $file ),
				'update_available' => ( is_object( $upd ) && isset( $upd->response[ $file ] ) ) ? $upd->response[ $file ]->new_version : null,
			];
		}
		$ts = self::troubleshooting_until();
		return [
			'count'                => count( $out ),
			'troubleshooting_mode' => $ts ? [ 'on' => true, 'until' => gmdate( 'c', $ts ) ] : [ 'on' => false ],
			'plugins'              => $out,
		];
	}

	/** Shared by deactivate/activate: warn when Impressions Control is in the request. */
	private static function self_warning( $verb ) {
		return 'WARNING: Impressions Control is in this request. Once it is ' . $verb
			. ', the Hub can no longer reach this site (and cannot reactivate it). Reactivate it in wp-admin → Plugins or through WP Engine.';
	}

	public static function handle_deactivate( WP_REST_Request $req ) {
		$b       = IMP_Revert::body( $req );
		$ids     = self::id_list( $b );
		if ( ! $ids ) { return IMP_Revert::err( 'no_plugins', 'plugins (array of slugs or plugin files) is required' ); }
		$override = IMP_Revert::flag( $b['override_protected'] ?? false );
		$self_ok  = IMP_Revert::flag( $b['confirm_self_disable'] ?? false );
		$reason   = mb_substr( sanitize_text_field( (string) ( $b['reason'] ?? '' ) ), 0, 200 );
		$ts       = (bool) self::troubleshooting_until();
		$dry      = IMP_Revert::flag( $b['dry_run'] ?? false );
		$all      = self::all_plugins();
		$active   = self::active_list();

		$unknown = $blocked = $skipped = $todo = $warnings = [];
		foreach ( $ids as $id ) {
			$file = self::resolve( $id, $all );
			if ( ! $file ) { $unknown[] = $id; continue; }
			if ( ! in_array( $file, $active, true ) ) { $skipped[] = self::slug_of( $file ) . ' (already inactive)'; continue; }
			if ( self::is_self( $file ) ) {
				$warnings[] = self::self_warning( 'deactivated' );
				if ( ! ( $override && $self_ok ) ) {
					$blocked[] = [ 'slug' => self::slug_of( $file ), 'why' => 'Impressions Control: deactivating it cuts off the Hub. Needs override_protected:true AND confirm_self_disable:true.' ];
					continue;
				}
			} elseif ( self::is_protected( $file ) && ! $override && ! $ts ) {
				$blocked[] = [ 'slug' => self::slug_of( $file ), 'why' => 'Protected plugin. Pass override_protected:true (and a reason), or turn on troubleshooting mode.' ];
				continue;
			}
			$todo[ $file ] = self::slug_of( $file );
		}
		$warnings = array_values( array_unique( $warnings ) );

		if ( $unknown ) { return IMP_Revert::err( 'unknown_plugin', 'Not installed: ' . implode( ', ', $unknown ), 404, [ 'warnings' => $warnings ] ); }
		if ( $blocked ) {
			return IMP_Revert::err( 'protected_plugin', 'Nothing was changed: ' . count( $blocked ) . ' protected plugin(s) in this request.', 409, [ 'blocked' => $blocked, 'warnings' => $warnings ] );
		}
		if ( $dry || ! $todo ) {
			return [ 'ok' => true, 'dry_run' => $dry, 'would_deactivate' => array_values( $todo ), 'skipped' => $skipped, 'warnings' => $warnings ];
		}

		$rid = IMP_Revert::record( 'plugins', 'Deactivate ' . implode( ', ', $todo ), [ 'active_plugins' => $active ], [], $req );
		deactivate_plugins( array_keys( $todo ), false, false );
		IMP_Revert::log( 'plugin_deactivate', implode( ',', $todo ), [
			'revert_id' => $rid,
			'reason'    => $reason,
			'override'  => $override || $ts,
			'self'      => in_array( 'impressions-control', $todo, true ),
		], $req );
		return [
			'ok'          => true,
			'deactivated' => array_values( $todo ),
			'skipped'     => $skipped,
			'revert_id'   => $rid,
			'warnings'    => $warnings,
			'note'        => 'Undo with POST /revert {"revert_id":' . $rid . '}.',
		];
	}

	public static function handle_activate( WP_REST_Request $req ) {
		$b   = IMP_Revert::body( $req );
		$ids = self::id_list( $b );
		if ( ! $ids ) { return IMP_Revert::err( 'no_plugins', 'plugins (array of slugs or plugin files) is required' ); }
		$dry    = IMP_Revert::flag( $b['dry_run'] ?? false );
		$all    = self::all_plugins();
		$active = self::active_list();
		$todo   = $skipped = $unknown = [];
		foreach ( $ids as $id ) {
			$file = self::resolve( $id, $all );
			if ( ! $file ) { $unknown[] = $id; continue; }
			if ( in_array( $file, $active, true ) ) { $skipped[] = self::slug_of( $file ) . ' (already active)'; continue; }
			$todo[ $file ] = self::slug_of( $file );
		}
		if ( $unknown ) { return IMP_Revert::err( 'unknown_plugin', 'Not installed: ' . implode( ', ', $unknown ), 404 ); }
		if ( $dry || ! $todo ) { return [ 'ok' => true, 'dry_run' => $dry, 'would_activate' => array_values( $todo ), 'skipped' => $skipped ]; }

		$rid  = IMP_Revert::record( 'plugins', 'Activate ' . implode( ', ', $todo ), [ 'active_plugins' => $active ], [], $req );
		$done = $failed = [];
		foreach ( $todo as $file => $slug ) {
			$r = activate_plugin( $file, '', false, true );
			if ( is_wp_error( $r ) ) { $failed[] = [ 'slug' => $slug, 'error' => $r->get_error_message() ]; } else { $done[] = $slug; }
		}
		if ( ! $done ) { IMP_Revert::discard( $rid ); $rid = null; }
		IMP_Revert::log( 'plugin_activate', implode( ',', $done ), [ 'revert_id' => $rid, 'failed' => count( $failed ) ], $req );
		return [ 'ok' => ! $failed, 'activated' => $done, 'failed' => $failed, 'skipped' => $skipped, 'revert_id' => $rid ];
	}

	public static function handle_delete( WP_REST_Request $req ) {
		$b    = IMP_Revert::body( $req );
		$ids  = self::id_list( $b );
		if ( 1 !== count( $ids ) ) { return IMP_Revert::err( 'one_plugin', 'Send exactly one plugin per delete call' ); }
		$all  = self::all_plugins();
		$file = self::resolve( $ids[0], $all );
		if ( ! $file ) { return IMP_Revert::err( 'unknown_plugin', 'Not installed: ' . $ids[0], 404 ); }
		$slug = self::slug_of( $file );
		if ( self::is_self( $file ) ) {
			return IMP_Revert::err( 'self_delete', 'Impressions Control cannot be deleted through the Hub. Remove it in wp-admin if you really mean to.', 403, [ 'warnings' => [ self::self_warning( 'deleted' ) ] ] );
		}
		if ( in_array( $file, self::active_list(), true ) ) {
			return IMP_Revert::err( 'still_active', $slug . ' is active. Deactivate it first (POST /plugins/deactivate), check the site, then delete.', 409 );
		}
		if ( self::is_protected( $file ) && ! IMP_Revert::flag( $b['override_protected'] ?? false ) && ! self::troubleshooting_until() ) {
			return IMP_Revert::err( 'protected_plugin', $slug . ' is on the protected list. Pass override_protected:true to delete it.', 409 );
		}
		$plan = [ 'plugin' => $slug, 'name' => $all[ $file ]['Name'], 'version' => $all[ $file ]['Version'] ];
		if ( ! IMP_Revert::flag( $b['confirm_delete'] ?? false ) || ! IMP_Revert::flag( $b['confirm_backup'] ?? false ) ) {
			return [
				'ok' => true, 'dry_run' => true, 'would_delete' => $plan,
				'note' => 'Delete is NOT reversible through /revert (the files are removed). Take a WP Engine backup point first, then repeat with confirm_delete:true and confirm_backup:true.',
			];
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		ob_start();
		$r = delete_plugins( [ $file ] );
		ob_end_clean();
		if ( is_wp_error( $r ) ) { return IMP_Revert::err( 'delete_failed', $r->get_error_message(), 500 ); }
		if ( true !== $r ) { return IMP_Revert::err( 'delete_failed', 'WordPress could not delete the files directly (filesystem credentials needed). Delete it in wp-admin.', 500 ); }
		IMP_Revert::log( 'plugin_delete', $slug, [ 'reason' => mb_substr( sanitize_text_field( (string) ( $b['reason'] ?? '' ) ), 0, 200 ), 'version' => $plan['version'] ], $req );
		return [ 'ok' => true, 'deleted' => $plan, 'revert_id' => null, 'note' => 'Files removed. Reinstall from wp-admin or a backup to restore it.' ];
	}

	/* ---- protected list + troubleshooting mode ---- */

	public static function handle_protected_get( WP_REST_Request $req ) {
		return [
			'protected'   => self::protected_list(),
			'always'      => [ 'impressions-control' ],
			'customised'  => is_array( IMP_Revert::opt( self::PROTECTED_OPT, null ) ),
			'default'     => self::PROTECTED_DEFAULT,
		];
	}

	public static function handle_protected_set( WP_REST_Request $req ) {
		$b   = IMP_Revert::body( $req );
		$add = isset( $b['add'] ) && is_array( $b['add'] ) ? $b['add'] : [];
		$rem = isset( $b['remove'] ) && is_array( $b['remove'] ) ? $b['remove'] : [];
		$clean = function ( $a ) { return array_values( array_filter( array_map( 'sanitize_title', array_map( 'strval', $a ) ) ) ); };
		$add = $clean( $add );
		$rem = $clean( $rem );
		if ( ! $add && ! $rem ) { return IMP_Revert::err( 'nothing', 'Send add and/or remove (arrays of plugin folder slugs)' ); }
		if ( in_array( 'impressions-control', $rem, true ) ) {
			return IMP_Revert::err( 'always_protected', 'Impressions Control is always protected and cannot be removed from the list' );
		}
		$list = array_values( array_diff( array_unique( array_merge( self::protected_list(), $add ) ), $rem ) );
		update_option( self::PROTECTED_OPT, $list, false );
		IMP_Revert::log( 'protected_list', count( $list ), [ 'added' => $add, 'removed' => $rem ], $req );
		return [ 'ok' => true, 'protected' => $list ];
	}

	public static function handle_ts_get( WP_REST_Request $req ) {
		$t = self::troubleshooting_until();
		return $t ? [ 'on' => true, 'until' => gmdate( 'c', $t ), 'seconds_left' => $t - time() ] : [ 'on' => false ];
	}

	public static function handle_ts_set( WP_REST_Request $req ) {
		$b = IMP_Revert::body( $req );
		if ( ! isset( $b['minutes'] ) ) { return IMP_Revert::err( 'no_minutes', 'minutes is required (0 turns it off, max 240)' ); }
		$m = max( 0, min( 240, (int) $b['minutes'] ) );
		if ( 0 === $m ) {
			delete_option( self::TROUBLESHOOT_OPT );
			IMP_Revert::log( 'troubleshooting', 'off', [], $req );
			return [ 'ok' => true, 'on' => false ];
		}
		$until = time() + $m * 60;
		update_option( self::TROUBLESHOOT_OPT, $until, false );
		IMP_Revert::log( 'troubleshooting', 'on', [ 'minutes' => $m ], $req );
		return [
			'ok' => true, 'on' => true, 'until' => gmdate( 'c', $until ),
			'note' => 'Protected plugins can be deactivated without override_protected until then. Impressions Control still needs confirm_self_disable.',
		];
	}

	/* ================================================================ */
	/*  WordPress settings                                              */
	/* ================================================================ */

	private static function setting_defs() {
		return [
			'blogname'            => [ 'type' => 'text' ],
			'blogdescription'     => [ 'type' => 'text' ],
			'show_on_front'       => [ 'type' => 'enum', 'values' => [ 'posts', 'page' ] ],
			'page_on_front'       => [ 'type' => 'page' ],
			'page_for_posts'      => [ 'type' => 'page' ],
			'permalink_structure' => [ 'type' => 'permalink' ],
			'blog_public'         => [ 'type' => 'bool01' ],
			'timezone_string'     => [ 'type' => 'tz' ],
			'date_format'         => [ 'type' => 'text' ],
			'time_format'         => [ 'type' => 'text' ],
			'start_of_week'       => [ 'type' => 'int', 'min' => 0, 'max' => 6 ],
			'posts_per_page'      => [ 'type' => 'int', 'min' => 1, 'max' => 100 ],
			'admin_email'         => [ 'type' => 'email' ],
		];
	}

	/** Returns [ok, normalised value] or [false, message]. Pure except for page lookups. */
	public static function validate_setting( $name, $def, $v ) {
		switch ( $def['type'] ) {
			case 'text':
				if ( ! is_scalar( $v ) ) { return [ false, 'must be text' ]; }
				return [ true, mb_substr( sanitize_text_field( (string) $v ), 0, 300 ) ];
			case 'enum':
				return in_array( $v, $def['values'], true ) ? [ true, $v ] : [ false, 'must be one of: ' . implode( ', ', $def['values'] ) ];
			case 'int':
				if ( ! is_numeric( $v ) || (int) $v != $v ) { return [ false, 'must be a whole number' ]; }
				$v = (int) $v;
				return ( $v >= $def['min'] && $v <= $def['max'] ) ? [ true, $v ] : [ false, 'must be between ' . $def['min'] . ' and ' . $def['max'] ];
			case 'bool01':
				return in_array( $v, [ 0, 1, '0', '1', true, false ], true ) ? [ true, (int) $v ] : [ false, 'must be 0 or 1' ];
			case 'email':
				return ( is_string( $v ) && is_email( $v ) ) ? [ true, sanitize_email( $v ) ] : [ false, 'must be a valid email address' ];
			case 'tz':
				return ( is_string( $v ) && in_array( $v, timezone_identifiers_list(), true ) ) ? [ true, $v ] : [ false, 'must be a PHP timezone name, e.g. America/New_York' ];
			case 'page':
				if ( ! is_numeric( $v ) || (int) $v < 0 ) { return [ false, 'must be a page id (0 for none)' ]; }
				$v = (int) $v;
				if ( 0 === $v ) { return [ true, 0 ]; }
				$p = get_post( $v );
				return ( $p && 'page' === $p->post_type && 'publish' === $p->post_status ) ? [ true, $v ] : [ false, 'page ' . $v . ' does not exist or is not published' ];
			case 'permalink':
				if ( ! is_string( $v ) || 0 !== strpos( $v, '/' ) ) { return [ false, 'must start with / (Plain permalinks break the REST API and are refused)' ]; }
				if ( ! preg_match( '/%(postname|post_id|year|monthnum|day|category|author)%/', $v ) ) { return [ false, 'must contain a structure tag such as %postname%' ]; }
				return [ true, $v ];
		}
		return [ false, 'unsupported setting' ];
	}

	private static function read_setting( $name ) {
		return get_option( $name, null );
	}

	public static function handle_settings_get( WP_REST_Request $req ) {
		$out = [];
		foreach ( self::setting_defs() as $name => $_ ) { $out[ $name ] = self::read_setting( $name ); }
		$front = (int) $out['page_on_front'];
		$posts = (int) $out['page_for_posts'];
		return [
			'settings'        => $out,
			'front_page_title' => $front ? get_the_title( $front ) : null,
			'posts_page_title' => $posts ? get_the_title( $posts ) : null,
			'allowed_keys'    => array_keys( self::setting_defs() ),
		];
	}

	public static function handle_settings_set( WP_REST_Request $req ) {
		$b   = IMP_Revert::body( $req );
		$set = isset( $b['set'] ) && is_array( $b['set'] ) ? $b['set'] : [];
		if ( ! $set ) { return IMP_Revert::err( 'no_set', 'set (object of setting => value) is required. Allowed: ' . implode( ', ', array_keys( self::setting_defs() ) ) ); }
		$defs = self::setting_defs();
		$errors = $ignored = $changes = $warnings = [];
		$new = [];
		foreach ( $set as $name => $v ) {
			if ( ! isset( $defs[ $name ] ) ) { $ignored[] = $name; continue; }
			list( $ok, $val ) = self::validate_setting( $name, $defs[ $name ], $v );
			if ( ! $ok ) { $errors[ $name ] = $val; continue; }
			$new[ $name ] = $val;
		}
		if ( isset( $new['show_on_front'] ) && 'page' === $new['show_on_front'] ) {
			$front = array_key_exists( 'page_on_front', $new ) ? $new['page_on_front'] : (int) self::read_setting( 'page_on_front' );
			if ( ! $front ) { $errors['show_on_front'] = 'show_on_front=page needs page_on_front (send it in the same call)'; }
		}
		if ( isset( $new['blog_public'] ) && 0 === $new['blog_public'] && ! IMP_Revert::flag( $b['confirm_noindex'] ?? false ) ) {
			$errors['blog_public'] = 'Setting 0 tells search engines NOT to index the site. Send confirm_noindex:true if you mean it.';
		}
		if ( $errors ) { return IMP_Revert::err( 'invalid_settings', 'Nothing was changed', 400, [ 'errors' => $errors, 'ignored' => $ignored ] ); }

		$before = [];
		foreach ( $new as $name => $val ) {
			$cur = self::read_setting( $name );
			if ( (string) $cur === (string) $val ) { continue; }
			$before[ $name ]  = $cur;
			$changes[ $name ] = [ 'from' => $cur, 'to' => $val ];
		}
		if ( isset( $changes['permalink_structure'] ) ) {
			$warnings[] = 'Changing permalinks changes every page and post URL. Old URLs will 404 unless redirects are added (POST /redirects).';
		}
		if ( ! $changes ) { return [ 'ok' => true, 'changed' => [], 'ignored' => $ignored, 'note' => 'Nothing to change: values already match.' ]; }
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'would_change' => $changes, 'ignored' => $ignored, 'warnings' => $warnings, 'note' => 'Repeat with confirm:true to apply.' ];
		}
		$rid = IMP_Revert::record( 'wp_options', 'WP settings: ' . implode( ', ', array_keys( $changes ) ), $before, [], $req );
		self::apply_options( array_combine( array_keys( $changes ), array_column( $changes, 'to' ) ) );
		IMP_Revert::log( 'wp_settings', implode( ',', array_keys( $changes ) ), [ 'revert_id' => $rid ], $req );
		return [ 'ok' => true, 'changed' => $changes, 'ignored' => $ignored, 'warnings' => $warnings, 'revert_id' => $rid ];
	}

	/** Write options; permalinks go through WP_Rewrite so rules are rebuilt. */
	private static function apply_options( $map ) {
		foreach ( $map as $name => $val ) {
			if ( 'permalink_structure' === $name ) {
				global $wp_rewrite;
				$wp_rewrite->set_permalink_structure( (string) $val );
				continue;
			}
			if ( null === $val ) { delete_option( $name ); } else { update_option( $name, $val ); }
		}
		if ( array_key_exists( 'permalink_structure', $map ) ) { flush_rewrite_rules(); }
	}

	public static function revert_options( $entry ) {
		$before = is_array( $entry['before'] ) ? $entry['before'] : [];
		$undo   = [];
		foreach ( $before as $name => $_ ) { $undo[ $name ] = self::read_setting( $name ); }
		self::apply_options( $before );
		return [ 'undo' => $undo, 'summary' => 'Restored ' . implode( ', ', array_keys( $before ) ) ];
	}

	public static function revert_plugins( $entry ) {
		$want    = isset( $entry['before']['active_plugins'] ) && is_array( $entry['before']['active_plugins'] ) ? $entry['before']['active_plugins'] : [];
		$current = self::active_list();
		$all     = self::all_plugins();
		$undo    = [ 'active_plugins' => $current ];
		$to_on   = array_values( array_filter( array_diff( $want, $current ), function ( $f ) use ( $all ) { return isset( $all[ $f ] ); } ) );
		$to_off  = array_values( array_diff( $current, $want ) );
		$to_off  = array_values( array_filter( $to_off, function ( $f ) { return ! self::is_self( $f ); } ) ); // never switch the Hub off from a revert
		$failed  = [];
		if ( $to_off ) { deactivate_plugins( $to_off, false, false ); }
		foreach ( $to_on as $f ) {
			$r = activate_plugin( $f, '', false, true );
			if ( is_wp_error( $r ) ) { $failed[] = self::slug_of( $f ) . ': ' . $r->get_error_message(); }
		}
		if ( $failed ) {
			return IMP_Revert::err( 'revert_partial', 'Some plugins could not be reactivated: ' . implode( '; ', $failed ), 500 );
		}
		return [ 'undo' => $undo, 'summary' => 'Reactivated ' . count( $to_on ) . ', deactivated ' . count( $to_off ) ];
	}
}

IMP_Revert::register_handler( 'wp_options', [ 'IMP_WPSite', 'revert_options' ] );
IMP_Revert::register_handler( 'plugins',    [ 'IMP_WPSite', 'revert_plugins' ] );
IMP_WPSite::init();
