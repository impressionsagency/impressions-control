<?php
/**
 * Impressions Control — v0.10.1 · Module: safe Trash for media and posts
 *
 *   POST /media/{id}/trash    dry run by default; confirm_trash:true to act
 *   POST /posts/{id}/trash    same, plus confirm_published for live posts
 *   POST /media/{id}/restore  take an item back out of the Trash
 *   POST /posts/{id}/restore  (posts come back as drafts: WordPress default)
 *   GET  /activity            the plugin's activity log (newest first)
 *
 * What this module will NOT do, by design: permanent delete, empty trash,
 * bulk delete (one id per call), delete pages, delete the site logo / site
 * icon (favicon) / Elementor kit logo or favicon.
 *
 * WordPress traps handled here:
 *   - wp_delete_attachment($id, false) PERMANENTLY deletes unless the
 *     MEDIA_TRASH constant is true (it is false by default, and cannot be
 *     set from a plugin). So media goes through wp_trash_post(), which
 *     trashes any post type and never touches files on disk.
 *   - wp_trash_post() permanently deletes when EMPTY_TRASH_DAYS is 0. We
 *     refuse to run in that case.
 *   - With MEDIA_TRASH off the Media Library UI has no Trash view, so a
 *     trashed image is hidden there. The response says so and gives the
 *     /restore route. WordPress still purges it after EMPTY_TRASH_DAYS.
 *
 * Uses IMP_NS and imp_authed() from impressions-control.php (Bearer only).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class IMP_Trash {

	const LOG_OPT = 'imp_activity_log';
	const LOG_MAX = 200;

	/** Statuses that make a use "live": it blocks the trash unless overridden. */
	const LIVE = [ 'publish', 'future' ];

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	public static function register_routes() {
		$routes = [
			'/media/(?P<id>\d+)/trash'   => 'handle_trash_media',
			'/posts/(?P<id>\d+)/trash'   => 'handle_trash_post',
			'/media/(?P<id>\d+)/restore' => 'handle_restore_media',
			'/posts/(?P<id>\d+)/restore' => 'handle_restore_post',
		];
		foreach ( $routes as $path => $cb ) {
			register_rest_route( IMP_NS, $path, [
				'methods'             => 'POST',
				'permission_callback' => 'imp_authed',
				'callback'            => [ __CLASS__, $cb ],
			] );
		}
		register_rest_route( IMP_NS, '/activity', [
			'methods'             => 'GET',
			'permission_callback' => 'imp_authed',
			'callback'            => [ __CLASS__, 'handle_activity' ],
		] );
	}

	/* ------------------------------------------------------------------ */
	/*  Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private static function flag( $b, $key, $default = false ) {
		return array_key_exists( $key, $b ) ? rest_sanitize_boolean( $b[ $key ] ) : $default;
	}

	/** Refuse when WordPress would delete for good instead of trashing. */
	private static function trash_enabled_error() {
		if ( ! EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'trash_disabled', 'EMPTY_TRASH_DAYS is 0 on this site, so WordPress would delete permanently instead of using the Trash. Refusing.', [ 'status' => 409 ] );
		}
		return null;
	}

	private static function log( $action, $id, $extra = [] ) {
		$req    = isset( $GLOBALS['imp_trash_req'] ) ? $GLOBALS['imp_trash_req'] : null;
		$caller = '';
		if ( $req instanceof WP_REST_Request ) {
			$b      = (array) $req->get_json_params();
			$caller = (string) ( $b['caller'] ?? $req->get_header( 'x-imp-caller' ) ?? '' );
		}
		$entry = array_merge( [
			'time'    => gmdate( 'c' ),
			'action'  => $action,
			'id'      => (int) $id,
			'caller'  => mb_substr( sanitize_text_field( $caller ), 0, 80 ),
			'ip'      => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'agent'   => isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 120 ) : '',
		], $extra );
		$log = get_option( self::LOG_OPT, [] );
		if ( ! is_array( $log ) ) { $log = []; }
		array_unshift( $log, $entry );
		update_option( self::LOG_OPT, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/** Public-site logo, favicon and Elementor kit logo/favicon attachment ids. */
	private static function protected_ids() {
		$ids = [ (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ) ];
		$kit = (int) get_option( 'elementor_active_kit' );
		if ( $kit ) {
			$s = get_post_meta( $kit, '_elementor_page_settings', true );
			if ( is_array( $s ) ) {
				foreach ( [ 'site_logo', 'site_favicon' ] as $k ) {
					if ( ! empty( $s[ $k ]['id'] ) ) { $ids[] = (int) $s[ $k ]['id']; }
				}
			}
		}
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/** Build "col LIKE %s OR col LIKE %s ..." for a list of needles. */
	private static function like_any( $col, array $needles, array &$params ) {
		global $wpdb;
		$parts = [];
		foreach ( $needles as $n ) {
			$parts[]  = "$col LIKE %s";
			$params[] = '%' . $wpdb->esc_like( $n ) . '%';
		}
		return '(' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Where is this attachment used? Returns [ used_by[], site_roles[] ].
	 * used_by entries are merged per post: { post_id, title, post_type,
	 * status, live, where[] } with where in featured|inline|gallery|elementor.
	 * Covers featured image, post content (URL, wp-image-ID, block id),
	 * [gallery ids] and block galleries, Elementor data (id or URL). It does
	 * not see theme options, widgets or plugin tables: the caller is told so.
	 */
	private static function media_usage( $id ) {
		global $wpdb;
		$used = [];
		$add  = function ( $row, $where ) use ( &$used ) {
			$pid = (int) $row->ID;
			if ( $pid === 0 ) { return; }
			if ( ! isset( $used[ $pid ] ) ) {
				$used[ $pid ] = [
					'post_id'   => $pid,
					'title'     => $row->post_title,
					'post_type' => $row->post_type,
					'status'    => $row->post_status,
					'live'      => in_array( $row->post_status, self::LIVE, true ),
					'where'     => [],
				];
			}
			if ( ! in_array( $where, $used[ $pid ]['where'], true ) ) { $used[ $pid ]['where'][] = $where; }
		};
		$skip_types  = "'revision','attachment','nav_menu_item','customize_changeset','oembed_cache'";
		$skip_status = "'trash','auto-draft','inherit'";

		// Featured image.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, p.post_status FROM {$wpdb->postmeta} m
			 JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = '_thumbnail_id' AND m.meta_value = %s
			 AND p.post_type NOT IN ($skip_types) AND p.post_status NOT IN ($skip_status)", (string) $id ) );
		foreach ( (array) $rows as $r ) { $add( $r, 'featured' ); }

		// Needles: the file path without extension (matches every thumbnail size).
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$stem = preg_replace( '/\.[^.\/]+$/', '', $file );
		$has_stem = strlen( (string) $stem ) > 3;

		// Post content.
		$params  = [];
		$needles = [ 'wp-image-' . $id, '[gallery', '"ids"', '"id":' . $id ];
		if ( $has_stem ) { $needles[] = $stem; }
		$cond  = self::like_any( 'post_content', $needles, $params );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
			 WHERE $cond AND post_type NOT IN ($skip_types) AND post_status NOT IN ($skip_status)", $params ) );
		foreach ( (array) $rows as $r ) {
			$c = $r->post_content;
			if ( ( $has_stem && false !== strpos( $c, $stem ) )
				|| preg_match( '/wp-image-' . $id . '(?!\d)/', $c )
				|| preg_match( '/"id":' . $id . '(?!\d)/', $c ) ) {
				$add( $r, 'inline' );
			}
			if ( preg_match_all( '/\[gallery[^\]]*\bids=["\']?([\d,\s]+)/i', $c, $m ) ) {
				foreach ( $m[1] as $list ) {
					if ( in_array( (string) $id, array_map( 'trim', explode( ',', $list ) ), true ) ) { $add( $r, 'gallery' ); }
				}
			}
			if ( preg_match_all( '/"ids":\s*\[([\d,\s"]*)\]/', $c, $m ) ) {
				foreach ( $m[1] as $list ) {
					if ( in_array( (string) $id, array_map( function ( $v ) { return trim( $v, " \t\"" ); }, explode( ',', $list ) ), true ) ) { $add( $r, 'gallery' ); }
				}
			}
		}

		// Elementor data (JSON; URLs are stored with escaped slashes).
		$params  = [];
		$needles = [ '"id":' . $id . ',', '"id":' . $id . '}', '"id":"' . $id . '"' ];
		if ( $has_stem ) { $needles[] = $stem; $needles[] = str_replace( '/', '\/', $stem ); }
		$cond = self::like_any( 'm.meta_value', $needles, $params );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, p.post_status FROM {$wpdb->postmeta} m
			 JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = '_elementor_data' AND $cond
			 AND p.post_type NOT IN ($skip_types) AND p.post_status NOT IN ($skip_status)", $params ) );
		foreach ( (array) $rows as $r ) { $add( $r, 'elementor' ); }

		return array_values( $used );
	}

	private static function media_info( $a ) {
		$file = get_attached_file( $a->ID );
		return [
			'id'       => $a->ID,
			'type'     => 'media',
			'title'    => $a->post_title,
			'filename' => $file ? wp_basename( $file ) : '',
			'url'      => wp_get_attachment_url( $a->ID ),
			'mime'     => $a->post_mime_type,
			'status'   => $a->post_status,
		];
	}

	/* ------------------------------------------------------------------ */
	/*  POST /media/{id}/trash                                             */
	/* ------------------------------------------------------------------ */

	public static function handle_trash_media( WP_REST_Request $req ) {
		$GLOBALS['imp_trash_req'] = $req;
		$id = (int) $req->get_param( 'id' );
		$a  = get_post( $id );
		if ( ! $a || 'attachment' !== $a->post_type ) {
			return new WP_Error( 'bad_media', 'Attachment not found.', [ 'status' => 404 ] );
		}
		$b       = (array) $req->get_json_params();
		$confirm = self::flag( $b, 'confirm_trash' );
		$dry     = ! $confirm || self::flag( $b, 'dry_run', false ); // dry unless confirmed; explicit dry_run:true still wins
		$allow   = self::flag( $b, 'allow_in_use' );

		$info      = self::media_info( $a );
		$used_by   = 'trash' === $a->post_status ? [] : self::media_usage( $id );
		$live      = array_values( array_filter( $used_by, function ( $u ) { return $u['live']; } ) );
		$protected = in_array( $id, self::protected_ids(), true );

		$blocked = null; $code = null; $http = 409;
		if ( 'trash' === $a->post_status ) {
			$blocked = 'Already in the Trash.'; $code = 'already_trashed';
		} elseif ( $protected ) {
			$blocked = 'This is the site logo or favicon. It is never trashed by this tool.'; $code = 'protected_media'; $http = 403;
		} elseif ( $live && ! $allow ) {
			$bits = [];
			foreach ( $live as $u ) { $bits[] = sprintf( '%s of %s %d "%s" (%s)', implode( '/', $u['where'] ), $u['post_type'], $u['post_id'], $u['title'], $u['status'] ); }
			$blocked = 'In use by live content: ' . implode( '; ', $bits ) . '. Send allow_in_use:true to override.'; $code = 'in_use';
		}
		$info += [
			'used_by'                 => $used_by,
			'unused'                  => empty( $used_by ),
			'protected'               => $protected,
			'would_trash'             => null === $blocked,
			'blocked_reason'          => $blocked,
			'warnings'                => array_values( array_map( function ( $u ) { return sprintf( 'Also used by %s %d "%s" (%s): %s', $u['post_type'], $u['post_id'], $u['title'], $u['status'], implode( '/', $u['where'] ) ); }, array_filter( $used_by, function ( $u ) { return ! $u['live']; } ) ) ),
			'usage_checked'           => 'featured image, post content (URL, wp-image id, blocks), [gallery], Elementor data, site logo/favicon. Not checked: theme options, widgets, plugin tables.',
			'trash_visible_in_media_library' => defined( 'MEDIA_TRASH' ) && MEDIA_TRASH,
		];

		if ( $dry ) {
			return [ 'ok' => true, 'dry_run' => true, 'trashed' => false ] + $info;
		}
		if ( $blocked ) {
			self::log( 'media_trash_refused', $id, [ 'title' => $a->post_title, 'filename' => $info['filename'], 'reason' => $code ] );
			return new WP_Error( $code, $blocked, [ 'status' => $http, 'id' => $id, 'used_by' => $used_by ] );
		}
		if ( $err = self::trash_enabled_error() ) { return $err; }

		// wp_trash_post, NOT wp_delete_attachment: the latter deletes for good
		// unless MEDIA_TRASH is on. wp_trash_post leaves every file on disk.
		$res = wp_trash_post( $id );
		if ( ! $res || 'trash' !== get_post_status( $id ) ) {
			return new WP_Error( 'trash_failed', 'WordPress did not move the attachment to the Trash.', [ 'status' => 500 ] );
		}
		self::log( 'media_trash', $id, [ 'title' => $a->post_title, 'filename' => $info['filename'], 'allow_in_use' => (bool) $live ] );

		$hint = ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH )
			? sprintf( 'Media > Library > Trash > Restore, or POST /media/%d/restore. Purged automatically after %d days.', $id, EMPTY_TRASH_DAYS )
			: sprintf( 'MEDIA_TRASH is off on this site, so the Media Library has no Trash view. Restore with POST /media/%d/restore. WordPress purges it after %d days.', $id, EMPTY_TRASH_DAYS );
		return [
			'ok' => true, 'id' => $id, 'trashed' => true, 'restore_hint' => $hint,
			'title' => $info['title'], 'filename' => $info['filename'],
			'was_in_use' => (bool) $live, 'warnings' => $info['warnings'],
		];
	}

	/* ------------------------------------------------------------------ */
	/*  POST /posts/{id}/trash                                             */
	/* ------------------------------------------------------------------ */

	public static function handle_trash_post( WP_REST_Request $req ) {
		$GLOBALS['imp_trash_req'] = $req;
		$id = (int) $req->get_param( 'id' );
		$p  = get_post( $id );
		if ( ! $p || 'attachment' === $p->post_type ) {
			return new WP_Error( 'bad_post', 'Post not found.', [ 'status' => 404 ] );
		}
		if ( 'post' !== $p->post_type ) {
			return new WP_Error( 'not_a_post', 'Only blog posts can be trashed here, not ' . $p->post_type . ' items.', [ 'status' => 400 ] );
		}
		$b       = (array) $req->get_json_params();
		$confirm = self::flag( $b, 'confirm_trash' );
		$dry     = ! $confirm || self::flag( $b, 'dry_run', false ); // dry unless confirmed; explicit dry_run:true still wins
		$conf_pub = self::flag( $b, 'confirm_published' );

		$is_live = in_array( $p->post_status, self::LIVE, true );
		$blocked = null; $code = null;
		if ( 'trash' === $p->post_status ) {
			$blocked = 'Already in the Trash.'; $code = 'already_trashed';
		} elseif ( $is_live && ! $conf_pub ) {
			$blocked = sprintf( 'This post is %s. Send confirm_published:true as well to trash it.', 'future' === $p->post_status ? 'scheduled' : 'published' ); $code = 'confirm_published_required';
		}
		$info = [
			'id' => $p->ID, 'type' => 'post', 'title' => $p->post_title, 'slug' => $p->post_name,
			'status' => $p->post_status, 'date' => $p->post_date,
			'permalink' => $is_live ? get_permalink( $p->ID ) : null,
			'featured_media' => get_post_thumbnail_id( $p->ID ) ?: null,
			'would_trash' => null === $blocked, 'blocked_reason' => $blocked,
		];
		if ( $dry ) {
			return [ 'ok' => true, 'dry_run' => true, 'trashed' => false ] + $info;
		}
		if ( $blocked ) {
			self::log( 'post_trash_refused', $id, [ 'title' => $p->post_title, 'status' => $p->post_status, 'reason' => $code ] );
			return new WP_Error( $code, $blocked, [ 'status' => 409, 'id' => $id ] );
		}
		if ( $err = self::trash_enabled_error() ) { return $err; }

		$res = wp_trash_post( $id );
		if ( ! $res || 'trash' !== get_post_status( $id ) ) {
			return new WP_Error( 'trash_failed', 'WordPress did not move the post to the Trash.', [ 'status' => 500 ] );
		}
		self::log( 'post_trash', $id, [ 'title' => $p->post_title, 'status' => $p->post_status ] );
		return [
			'ok' => true, 'id' => $id, 'trashed' => true,
			'restore_hint' => sprintf( 'Posts > Trash > Restore, or POST /posts/%d/restore (comes back as a draft). Purged automatically after %d days.', $id, EMPTY_TRASH_DAYS ),
			'title' => $p->post_title, 'was_status' => $p->post_status,
		];
	}

	/* ------------------------------------------------------------------ */
	/*  Restore                                                            */
	/* ------------------------------------------------------------------ */

	private static function restore( WP_REST_Request $req, $type ) {
		$GLOBALS['imp_trash_req'] = $req;
		$id = (int) $req->get_param( 'id' );
		$p  = get_post( $id );
		$ok_type = $p && ( 'media' === $type ? 'attachment' === $p->post_type : 'post' === $p->post_type );
		if ( ! $ok_type ) {
			return new WP_Error( 'not_found', ucfirst( $type ) . ' item not found.', [ 'status' => 404 ] );
		}
		if ( 'trash' !== $p->post_status ) {
			return new WP_Error( 'not_trashed', 'Item is not in the Trash (status: ' . $p->post_status . ').', [ 'status' => 409 ] );
		}
		if ( ! wp_untrash_post( $id ) || 'trash' === get_post_status( $id ) ) {
			return new WP_Error( 'restore_failed', 'WordPress did not restore the item.', [ 'status' => 500 ] );
		}
		$file = 'media' === $type ? wp_basename( (string) get_attached_file( $id ) ) : '';
		self::log( $type . '_restore', $id, [ 'title' => $p->post_title, 'filename' => $file ] );
		return [ 'ok' => true, 'id' => $id, 'restored' => true, 'status' => get_post_status( $id ) ];
	}

	public static function handle_restore_media( WP_REST_Request $req ) { return self::restore( $req, 'media' ); }
	public static function handle_restore_post( WP_REST_Request $req )  { return self::restore( $req, 'post' ); }

	/* ------------------------------------------------------------------ */
	/*  GET /activity                                                      */
	/* ------------------------------------------------------------------ */

	public static function handle_activity( WP_REST_Request $req ) {
		$log = get_option( self::LOG_OPT, [] );
		$log = is_array( $log ) ? $log : [];
		$act = (string) $req->get_param( 'action' );
		if ( '' !== $act ) {
			$log = array_values( array_filter( $log, function ( $e ) use ( $act ) { return ( $e['action'] ?? '' ) === $act; } ) );
		}
		$limit = max( 1, min( 200, (int) ( $req->get_param( 'limit' ) ?: 50 ) ) );
		return [ 'count' => min( $limit, count( $log ) ), 'total' => count( $log ), 'entries' => array_slice( $log, 0, $limit ) ];
	}
}

IMP_Trash::init();
