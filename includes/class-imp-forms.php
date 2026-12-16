<?php
/**
 * Impressions Control — v0.11 · Module: Gravity Forms settings + notifications
 *
 *   GET  /forms                                  list forms
 *   GET  /forms/{id}                             form settings summary + notifications
 *   POST /forms/{id}                             { title?, description?, enabled?, confirm? }
 *   GET  /forms/{id}/notifications               every notification (no message bodies)
 *   POST /forms/{id}/notifications/{nid}         { to?, to_type?, subject?, from?, from_name?,
 *                                                  reply_to?, bcc?, enabled?, confirm? }
 *
 * Changing a notification recipient decides where leads go, so every write is
 * a dry run unless confirm:true, only the fields above can change, the old
 * value is saved (POST /revert) and the change is logged to /activity.
 *
 * Needs Gravity Forms. If it is not active the routes answer 409 gf_missing
 * instead of failing. Uses GFAPI only; never touches Gravity Forms tables.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_Forms {

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	public static function register_routes() {
		IMP_Revert::route( '/forms',                                              'GET',  [ __CLASS__, 'handle_list' ] );
		IMP_Revert::route( '/forms/(?P<id>\d+)',                                  'GET',  [ __CLASS__, 'handle_get' ] );
		IMP_Revert::route( '/forms/(?P<id>\d+)',                                  'POST', [ __CLASS__, 'handle_set_form' ] );
		IMP_Revert::route( '/forms/(?P<id>\d+)/notifications',                    'GET',  [ __CLASS__, 'handle_notifications' ] );
		IMP_Revert::route( '/forms/(?P<id>\d+)/notifications/(?P<nid>[A-Za-z0-9_-]+)', 'POST', [ __CLASS__, 'handle_set_notification' ] );
	}

	private static function gf_ready() {
		return class_exists( 'GFAPI' );
	}

	private static function missing() {
		return IMP_Revert::err( 'gf_missing', 'Gravity Forms is not active on this site', 409 );
	}

	/** One address, or a merge tag like {admin_email} / {Email:3}. */
	private static function valid_address( $a ) {
		$a = trim( $a );
		return is_email( $a ) || (bool) preg_match( '/^\{[^{}]+\}$/', $a );
	}

	/** Comma-separated addresses. Returns [ok, cleaned string | message]. */
	public static function clean_address_list( $v ) {
		if ( ! is_string( $v ) || '' === trim( $v ) ) { return [ false, 'must be a non-empty string of address(es)' ]; }
		$parts = array_filter( array_map( 'trim', explode( ',', $v ) ), 'strlen' );
		foreach ( $parts as $p ) {
			if ( ! self::valid_address( $p ) ) { return [ false, '"' . $p . '" is not a valid email address or merge tag' ]; }
		}
		return [ true, implode( ',', $parts ) ];
	}

	private static function notif_view( $n ) {
		return [
			'id'        => $n['id'] ?? '',
			'name'      => $n['name'] ?? '',
			'event'     => $n['event'] ?? '',
			'enabled'   => ! isset( $n['isActive'] ) || ! empty( $n['isActive'] ),
			'to_type'   => $n['toType'] ?? '',
			'to'        => $n['to'] ?? '',
			'subject'   => $n['subject'] ?? '',
			'from'      => $n['from'] ?? '',
			'from_name' => $n['fromName'] ?? '',
			'reply_to'  => $n['replyTo'] ?? '',
			'bcc'       => $n['bcc'] ?? '',
		];
	}

	private static function get_form( $id ) {
		$f = GFAPI::get_form( (int) $id );
		return ( $f && ! is_wp_error( $f ) ) ? $f : null;
	}

	public static function handle_list( WP_REST_Request $req ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$out = [];
		foreach ( (array) GFAPI::get_forms() as $f ) {
			$out[] = [
				'id'            => (int) $f['id'],
				'title'         => $f['title'],
				'enabled'       => ! isset( $f['is_active'] ) || ! empty( $f['is_active'] ),
				'notifications' => isset( $f['notifications'] ) ? count( (array) $f['notifications'] ) : 0,
			];
		}
		return [ 'count' => count( $out ), 'forms' => $out ];
	}

	public static function handle_get( WP_REST_Request $req ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$f = self::get_form( $req['id'] );
		if ( ! $f ) { return IMP_Revert::err( 'not_found', 'No such form', 404 ); }
		$conf = [];
		foreach ( (array) ( $f['confirmations'] ?? [] ) as $c ) {
			$conf[] = [ 'id' => $c['id'] ?? '', 'name' => $c['name'] ?? '', 'type' => $c['type'] ?? '', 'is_default' => ! empty( $c['isDefault'] ) ];
		}
		return [
			'id'            => (int) $f['id'],
			'title'         => $f['title'],
			'description'   => $f['description'] ?? '',
			'enabled'       => ! isset( $f['is_active'] ) || ! empty( $f['is_active'] ),
			'field_count'   => count( (array) ( $f['fields'] ?? [] ) ),
			'confirmations' => $conf,
			'notifications' => array_values( array_map( [ __CLASS__, 'notif_view' ], (array) ( $f['notifications'] ?? [] ) ) ),
		];
	}

	public static function handle_notifications( WP_REST_Request $req ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$f = self::get_form( $req['id'] );
		if ( ! $f ) { return IMP_Revert::err( 'not_found', 'No such form', 404 ); }
		$list = array_values( array_map( [ __CLASS__, 'notif_view' ], (array) ( $f['notifications'] ?? [] ) ) );
		return [ 'form_id' => (int) $f['id'], 'count' => count( $list ), 'notifications' => $list ];
	}

	public static function handle_set_notification( WP_REST_Request $req ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$fid = (int) $req['id'];
		$nid = (string) $req['nid'];
		$f   = self::get_form( $fid );
		if ( ! $f ) { return IMP_Revert::err( 'not_found', 'No such form', 404 ); }
		if ( empty( $f['notifications'][ $nid ] ) ) { return IMP_Revert::err( 'no_notification', 'Form ' . $fid . ' has no notification "' . $nid . '"', 404 ); }
		$cur = $f['notifications'][ $nid ];
		$b   = IMP_Revert::body( $req );

		$map = [ 'to' => 'to', 'to_type' => 'toType', 'subject' => 'subject', 'from' => 'from', 'from_name' => 'fromName', 'reply_to' => 'replyTo', 'bcc' => 'bcc' ];
		$new = []; $errors = []; $ignored = [];
		foreach ( $b as $k => $v ) {
			if ( in_array( $k, [ 'confirm', 'caller', 'dry_run' ], true ) ) { continue; }
			if ( 'enabled' === $k ) { $new['isActive'] = IMP_Revert::flag( $v ) ? 1 : 0; continue; }
			if ( ! isset( $map[ $k ] ) ) { $ignored[] = $k; continue; }
			$prop = $map[ $k ];
			if ( 'to_type' === $k ) {
				if ( ! in_array( $v, [ 'email', 'field', 'routing', 'hidden' ], true ) ) { $errors[ $k ] = 'must be email, field, routing or hidden'; continue; }
				$new[ $prop ] = $v; continue;
			}
			if ( in_array( $k, [ 'to', 'from', 'reply_to', 'bcc' ], true ) ) {
				if ( 'bcc' === $k && '' === $v ) { $new[ $prop ] = ''; continue; }
				if ( 'reply_to' === $k && '' === $v ) { $new[ $prop ] = ''; continue; }
				list( $ok, $val ) = self::clean_address_list( $v );
				if ( ! $ok ) { $errors[ $k ] = $val; continue; }
				if ( in_array( $k, [ 'from' ], true ) && false !== strpos( $val, ',' ) ) { $errors[ $k ] = 'from takes a single address'; continue; }
				$new[ $prop ] = $val; continue;
			}
			if ( ! is_string( $v ) ) { $errors[ $k ] = 'must be text'; continue; }
			$new[ $prop ] = mb_substr( sanitize_text_field( $v ), 0, 250 );
		}
		if ( array_key_exists( 'to', $b ) ) {
			$type = $new['toType'] ?? ( $cur['toType'] ?? 'email' );
			if ( 'email' !== $type ) { $errors['to'] = 'This notification sends by "' . $type . '". Send to_type:"email" in the same call to switch it to a fixed address.'; }
		}
		if ( $errors ) { return IMP_Revert::err( 'invalid_notification', 'Nothing was changed', 400, [ 'errors' => $errors, 'ignored' => $ignored ] ); }
		if ( ! $new ) { return IMP_Revert::err( 'nothing', 'No editable fields sent. Allowed: to, to_type, subject, from, from_name, reply_to, bcc, enabled', 400, [ 'ignored' => $ignored ] ); }

		$changes = []; $before = [];
		foreach ( $new as $prop => $val ) {
			$old = $cur[ $prop ] ?? null;
			if ( (string) $old === (string) $val ) { continue; }
			$before[ $prop ]  = $old;
			$changes[ $prop ] = [ 'from' => $old, 'to' => $val ];
		}
		if ( ! $changes ) { return [ 'ok' => true, 'changed' => [], 'note' => 'Nothing to change: values already match.' ]; }
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [
				'ok' => true, 'dry_run' => true, 'form_id' => $fid, 'notification' => $nid,
				'name' => $cur['name'] ?? '', 'would_change' => $changes, 'ignored' => $ignored,
				'note' => 'Repeat with confirm:true to apply. This changes where form submissions are emailed.',
			];
		}
		$rid = IMP_Revert::record( 'gf_notification', 'Form ' . $fid . ' notification "' . ( $cur['name'] ?? $nid ) . '": ' . implode( ', ', array_keys( $changes ) ), [ 'form_id' => $fid, 'nid' => $nid, 'props' => $before ], [], $req );
		foreach ( $new as $prop => $val ) { $f['notifications'][ $nid ][ $prop ] = $val; }
		$r = GFAPI::update_form( $f, $fid );
		if ( is_wp_error( $r ) ) { IMP_Revert::discard( $rid ); return IMP_Revert::err( 'gf_update_failed', $r->get_error_message(), 500 ); }
		IMP_Revert::log( 'gf_notification', $fid . ':' . $nid, [ 'revert_id' => $rid, 'fields' => array_keys( $changes ) ], $req );
		return [ 'ok' => true, 'form_id' => $fid, 'notification' => $nid, 'changed' => $changes, 'ignored' => $ignored, 'revert_id' => $rid ];
	}

	public static function handle_set_form( WP_REST_Request $req ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$fid = (int) $req['id'];
		$f   = self::get_form( $fid );
		if ( ! $f ) { return IMP_Revert::err( 'not_found', 'No such form', 404 ); }
		$b   = IMP_Revert::body( $req );
		$new = []; $ignored = [];
		foreach ( $b as $k => $v ) {
			if ( in_array( $k, [ 'confirm', 'caller', 'dry_run' ], true ) ) { continue; }
			if ( 'title' === $k ) {
				if ( ! is_string( $v ) || '' === trim( $v ) ) { return IMP_Revert::err( 'bad_title', 'title must be non-empty text' ); }
				$new['title'] = mb_substr( sanitize_text_field( $v ), 0, 200 );
			} elseif ( 'description' === $k ) {
				if ( ! is_string( $v ) ) { return IMP_Revert::err( 'bad_description', 'description must be text' ); }
				$new['description'] = wp_kses_post( $v );
			} elseif ( 'enabled' === $k ) {
				$new['is_active'] = IMP_Revert::flag( $v ) ? '1' : '0';
			} else {
				$ignored[] = $k;
			}
		}
		if ( ! $new ) { return IMP_Revert::err( 'nothing', 'No editable fields sent. Allowed: title, description, enabled', 400, [ 'ignored' => $ignored ] ); }
		$changes = []; $before = [];
		foreach ( $new as $prop => $val ) {
			$old = $f[ $prop ] ?? null;
			if ( (string) $old === (string) $val ) { continue; }
			$before[ $prop ] = $old;
			$changes[ $prop ] = [ 'from' => $old, 'to' => $val ];
		}
		if ( ! $changes ) { return [ 'ok' => true, 'changed' => [], 'note' => 'Nothing to change: values already match.' ]; }
		if ( ! IMP_Revert::flag( $b['confirm'] ?? false ) ) {
			return [ 'ok' => true, 'dry_run' => true, 'form_id' => $fid, 'would_change' => $changes, 'ignored' => $ignored, 'note' => 'Repeat with confirm:true to apply.' ];
		}
		$rid = IMP_Revert::record( 'gf_form', 'Form ' . $fid . ' settings: ' . implode( ', ', array_keys( $changes ) ), [ 'form_id' => $fid, 'props' => $before ], [], $req );
		foreach ( $new as $prop => $val ) { $f[ $prop ] = $val; }
		$r = GFAPI::update_form( $f, $fid );
		if ( is_wp_error( $r ) ) { IMP_Revert::discard( $rid ); return IMP_Revert::err( 'gf_update_failed', $r->get_error_message(), 500 ); }
		IMP_Revert::log( 'gf_form', (string) $fid, [ 'revert_id' => $rid, 'fields' => array_keys( $changes ) ], $req );
		return [ 'ok' => true, 'form_id' => $fid, 'changed' => $changes, 'ignored' => $ignored, 'revert_id' => $rid ];
	}

	/* ---- revert handlers ---- */

	public static function revert_notification( $entry ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$fid = (int) $entry['before']['form_id'];
		$nid = (string) $entry['before']['nid'];
		$f   = self::get_form( $fid );
		if ( ! $f || empty( $f['notifications'][ $nid ] ) ) { return IMP_Revert::err( 'gone', 'The form or notification no longer exists', 404 ); }
		$undo = [];
		foreach ( (array) $entry['before']['props'] as $prop => $old ) {
			$undo[ $prop ] = $f['notifications'][ $nid ][ $prop ] ?? null;
			if ( null === $old ) { unset( $f['notifications'][ $nid ][ $prop ] ); } else { $f['notifications'][ $nid ][ $prop ] = $old; }
		}
		$r = GFAPI::update_form( $f, $fid );
		if ( is_wp_error( $r ) ) { return IMP_Revert::err( 'gf_update_failed', $r->get_error_message(), 500 ); }
		return [ 'undo' => [ 'form_id' => $fid, 'nid' => $nid, 'props' => $undo ], 'summary' => 'Restored notification ' . $nid . ' on form ' . $fid ];
	}

	public static function revert_form( $entry ) {
		if ( ! self::gf_ready() ) { return self::missing(); }
		$fid = (int) $entry['before']['form_id'];
		$f   = self::get_form( $fid );
		if ( ! $f ) { return IMP_Revert::err( 'gone', 'The form no longer exists', 404 ); }
		$undo = [];
		foreach ( (array) $entry['before']['props'] as $prop => $old ) {
			$undo[ $prop ] = $f[ $prop ] ?? null;
			$f[ $prop ]    = $old;
		}
		$r = GFAPI::update_form( $f, $fid );
		if ( is_wp_error( $r ) ) { return IMP_Revert::err( 'gf_update_failed', $r->get_error_message(), 500 ); }
		return [ 'undo' => [ 'form_id' => $fid, 'props' => $undo ], 'summary' => 'Restored settings on form ' . $fid ];
	}
}

IMP_Revert::register_handler( 'gf_notification', [ 'IMP_Forms', 'revert_notification' ] );
IMP_Revert::register_handler( 'gf_form',         [ 'IMP_Forms', 'revert_form' ] );
IMP_Forms::init();
