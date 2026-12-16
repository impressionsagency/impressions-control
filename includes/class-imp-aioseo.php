<?php
/**
 * Impressions Control — v0.11 · Module: AIOSEO global settings (read + write)
 *
 *   GET  /aioseo                         what is stored: stores and their top-level sections
 *   GET  /aioseo?section=localBusiness   one section (add &path=a.b to go deeper)
 *   POST /aioseo                         { section, set:{ "a.b.c": value, ... }, store?, confirm? }
 *
 * Covers the site-wide AIOSEO settings /seo cannot reach: Local SEO, sitemap,
 * llms.txt, schema defaults, social. Per-post SEO stays on /seo.
 *
 * How it writes: AIOSEO keeps each store as one JSON string in a WordPress
 * option (aioseo_options, aioseo_options_pro, aioseo_options_dynamic). This
 * module decodes it, changes ONLY the named paths, and saves it back.
 *   - A path must already exist (no invented keys) and the new value must be
 *     the same kind (text/number/boolean/object) as the old one.
 *   - Only allow-listed sections can be written (not license, access control
 *     or API keys).
 *   - Dry run unless confirm:true. The old value is saved: POST /revert.
 *
 * UNVERIFIED against a live AIOSEO Pro install: the section names below are
 * AIOSEO's documented ones; GET /aioseo lists what each site really has, so
 * run that first. Extend ALLOWED_SECTIONS if a site names something else.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_AIOSEO {

	const STORES = [
		'options' => 'aioseo_options',
		'pro'     => 'aioseo_options_pro',
		'dynamic' => 'aioseo_options_dynamic',
	];

	const ALLOWED_SECTIONS = [
		'localBusiness', 'sitemap', 'searchAppearance', 'social', 'breadcrumbs',
		'rssContent', 'llmsTxt', 'llms', 'redirects',
	];

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	public static function register_routes() {
		IMP_Revert::route( '/aioseo', 'GET',  [ __CLASS__, 'handle_get' ] );
		IMP_Revert::route( '/aioseo', 'POST', [ __CLASS__, 'handle_set' ] );
	}

	/* ---- store access ---- */

	/** Decoded store (objects, so {} stays {}), or null when absent/unreadable. */
	private static function load( $store ) {
		$raw = get_option( self::STORES[ $store ], null );
		if ( ! is_string( $raw ) || '' === $raw ) { return null; }
		$d = json_decode( $raw );
		return ( is_object( $d ) ) ? $d : null;
	}

	private static function save( $store, $data ) {
		update_option( self::STORES[ $store ], wp_json_encode( $data ) );
		try {
			if ( function_exists( 'aioseo' ) && is_object( aioseo()->core ?? null ) && is_object( aioseo()->core->optionsCache ?? null ) ) {
				aioseo()->core->optionsCache->reset();
			}
		} catch ( \Throwable $e ) { /* cache reset is best effort */ }
	}

	private static function store_param( $v ) {
		$v = (string) $v;
		return isset( self::STORES[ $v ] ) ? $v : 'options';
	}

	/** Stores that contain a section, in order: options, pro, dynamic. */
	private static function stores_with( $section ) {
		$found = [];
		foreach ( array_keys( self::STORES ) as $key ) {
			$d = self::load( $key );
			if ( $d && property_exists( $d, $section ) ) { $found[] = $key; }
		}
		return $found;
	}

	/**
	 * Which store to use. An explicit store always wins. Without one, the first
	 * store that has the section (Local SEO lives only in the Pro store).
	 */
	private static function resolve_store( $given, $section ) {
		if ( null !== $given && '' !== (string) $given ) { return self::store_param( $given ); }
		$f = self::stores_with( $section );
		return $f ? $f[0] : 'options';
	}

	/* ---- path helpers (public static + pure, unit-tested) ---- */

	/** Walk a dotted path through objects/arrays. Returns [found, value]. */
	public static function path_get( $node, $parts ) {
		foreach ( $parts as $p ) {
			if ( is_object( $node ) && property_exists( $node, $p ) ) { $node = $node->$p; }
			elseif ( is_array( $node ) && array_key_exists( $p, $node ) ) { $node = $node[ $p ]; }
			else { return [ false, null ]; }
		}
		return [ true, $node ];
	}

	/** Set an existing path. Returns true on success. */
	public static function path_set( &$root, $parts, $value ) {
		$last = array_pop( $parts );
		$node = &$root;
		foreach ( $parts as $p ) {
			if ( is_object( $node ) && property_exists( $node, $p ) ) { $node = &$node->$p; }
			elseif ( is_array( $node ) && array_key_exists( $p, $node ) ) { $node = &$node[ $p ]; }
			else { return false; }
		}
		if ( is_object( $node ) && property_exists( $node, $last ) ) { $node->$last = $value; return true; }
		if ( is_array( $node ) && array_key_exists( $last, $node ) ) { $node[ $last ] = $value; return true; }
		return false;
	}

	/** text / number / bool / container / null: values may be swapped within a kind only. */
	public static function kind( $v ) {
		if ( is_bool( $v ) ) { return 'bool'; }
		if ( is_int( $v ) || is_float( $v ) ) { return 'number'; }
		if ( is_string( $v ) ) { return 'text'; }
		if ( is_array( $v ) || is_object( $v ) ) { return 'container'; }
		return 'null';
	}

	/** Make a request value comparable with decoded storage (objects, not assoc arrays). */
	public static function normalise( $v ) {
		return json_decode( wp_json_encode( $v ) );
	}

	/* ---- routes ---- */

	public static function handle_get( WP_REST_Request $req ) {
		$section = (string) $req->get_param( 'section' );
		if ( '' === $section ) {
			$out = [];
			foreach ( self::STORES as $key => $opt ) {
				$d = self::load( $key );
				$out[ $key ] = [
					'option'   => $opt,
					'present'  => null !== $d,
					'sections' => $d ? array_keys( get_object_vars( $d ) ) : [],
				];
			}
			return [ 'stores' => $out, 'writable_sections' => self::ALLOWED_SECTIONS, 'aioseo_active' => function_exists( 'aioseo' ) ];
		}
		$store = self::resolve_store( $req->get_param( 'store' ), $section );
		$d     = self::load( $store );
		if ( ! $d ) { return IMP_Revert::err( 'no_store', 'Store "' . $store . '" is not present on this site', 404 ); }
		$parts = array_values( array_filter( explode( '.', $section . ( $req->get_param( 'path' ) ? '.' . $req->get_param( 'path' ) : '' ) ), 'strlen' ) );
		list( $found, $val ) = self::path_get( $d, $parts );
		if ( ! $found ) { return IMP_Revert::err( 'no_path', 'No "' . implode( '.', $parts ) . '" in store "' . $store . '"', 404 ); }
		return [ 'store' => $store, 'stores_with_section' => self::stores_with( $parts[0] ), 'path' => implode( '.', $parts ), 'writable' => in_array( $parts[0], self::ALLOWED_SECTIONS, true ), 'value' => $val ];
	}

	public static function handle_set( WP_REST_Request $req ) {
		$b       = IMP_Revert::body( $req );
		$section = (string) ( $b['section'] ?? '' );
		$set     = isset( $b['set'] ) && is_array( $b['set'] ) ? $b['set'] : [];
		$store   = self::resolve_store( $b['store'] ?? null, $section );
		if ( '' === $section || ! $set ) { return IMP_Revert::err( 'bad_request', 'section and set ({"path.inside.section": value}) are required' ); }
		if ( ! in_array( $section, self::ALLOWED_SECTIONS, true ) ) {
			return IMP_Revert::err( 'section_not_allowed', '"' . $section . '" is not a writable section. Allowed: ' . implode( ', ', self::ALLOWED_SECTIONS ), 403 );
		}
		$d = self::load( $store );
		if ( ! $d ) { return IMP_Revert::err( 'no_store', 'Store "' . $store . '" is not present on this site', 404 ); }
		if ( ! property_exists( $d, $section ) ) { return IMP_Revert::err( 'no_section', 'Section "' . $section . '" is not in store "' . $store . '" (GET /aioseo lists what exists)', 404 ); }

		$errors = $changes = $before = [];
		$work   = json_decode( wp_json_encode( $d ) ); // deep copy to modify
		foreach ( $set as $path => $val ) {
			$parts = array_merge( [ $section ], array_values( array_filter( explode( '.', (string) $path ), 'strlen' ) ) );
			list( $found, $old ) = self::path_get( $work, $parts );
			if ( ! $found ) { $errors[ $path ] = 'path does not exist in this section'; continue; }
			$new = self::normalise( $val );
			$ko  = self::kind( $old );
			$kn  = self::kind( $new );
			if ( 'null' !== $ko && $ko !== $kn ) { $errors[ $path ] = 'expected ' . $ko . ', got ' . $kn; continue; }
			if ( wp_json_encode( $old ) === wp_json_encode( $new ) ) { continue; }
			self::path_set( $work, $parts, $new );
			$before[ $path ]  = wp_json_encode( $old );
			$changes[ $path ] = [ 'from' => $old, 'to' => $new ];
		}
		if ( $errors ) { return IMP_Revert::err( 'invalid_set', 'Nothing was changed', 400, [ 'errors' => $errors ] ); }
		if ( ! $changes ) { return [ 'ok' => true, 'changed' => [], 'note' => 'Nothing to change: values already match.' ]; }
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'store' => $store, 'stores_with_section' => self::stores_with( $section ), 'section' => $section, 'would_change' => $changes, 'note' => 'Repeat with confirm:true to apply.' ];
		}
		$rid = IMP_Revert::record( 'aioseo', 'AIOSEO ' . $store . '.' . $section . ': ' . implode( ', ', array_keys( $changes ) ), [ 'store' => $store, 'section' => $section, 'paths' => $before ], [], $req );
		self::save( $store, $work );
		IMP_Revert::log( 'aioseo_set', $store . '.' . $section, [ 'revert_id' => $rid, 'paths' => array_keys( $changes ) ], $req );
		return [ 'ok' => true, 'store' => $store, 'section' => $section, 'changed' => $changes, 'revert_id' => $rid ];
	}

	public static function revert_aioseo( $entry ) {
		$store   = self::store_param( $entry['before']['store'] ?? 'options' );
		$section = (string) ( $entry['before']['section'] ?? '' );
		$d       = self::load( $store );
		if ( ! $d ) { return IMP_Revert::err( 'no_store', 'Store "' . $store . '" is no longer present', 404 ); }
		$work = json_decode( wp_json_encode( $d ) );
		$undo = [];
		foreach ( (array) $entry['before']['paths'] as $path => $old_json ) {
			$parts = array_merge( [ $section ], array_values( array_filter( explode( '.', (string) $path ), 'strlen' ) ) );
			list( $found, $cur ) = self::path_get( $work, $parts );
			if ( ! $found ) { continue; }
			$undo[ $path ] = wp_json_encode( $cur );
			self::path_set( $work, $parts, json_decode( $old_json ) );
		}
		self::save( $store, $work );
		return [ 'undo' => [ 'store' => $store, 'section' => $section, 'paths' => $undo ], 'summary' => 'Restored ' . count( $undo ) . ' AIOSEO value(s) in ' . $section ];
	}
}

IMP_Revert::register_handler( 'aioseo', [ 'IMP_AIOSEO', 'revert_aioseo' ] );
IMP_AIOSEO::init();
