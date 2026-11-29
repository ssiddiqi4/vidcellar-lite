<?php
/**
 * Viewer features: resume playback, watchlist, series and seasons, scheduled releases,
 * related videos and new-video emails. GPLv2 or later.
 *
 * - Resume: the browser remembers where each video stopped (localStorage); signed-in viewers also sync it to their
 *   account, so it follows them to another device. The "Continue watching" row reads it.
 * - Watchlist and new-video emails are for signed-in viewers (account based); the email opt-in has a one-click
 *   unsubscribe link in every message.
 * - Series: a series has seasons and episodes; the video page shows where you are and offers the next episode.
 * - Scheduled releases: a video with a release time is hidden from listings and refused for streaming until then.
 *
 * @package VidCellar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VidCellar_Viewer {

	const PROGRESS_META = 'vidcellar_progress';
	const WATCH_META    = 'vidcellar_watchlist';
	const NOTIFY_META   = 'vidcellar_notify';
	const SERIES_OPTION = 'vidcellar_series';
	const CRON          = 'vidcellar_notify_tick';
	const STATE_OPTION  = 'vidcellar_notify_state';
	const MAX_ENTRIES   = 100;

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_filter( 'vidcellar_viewer_decision', [ __CLASS__, 'premiere_gate' ], 5, 2 );
		add_action( 'vidcellar_video_page_after', [ __CLASS__, 'page_extras' ] );
		add_action( 'template_redirect', [ __CLASS__, 'handle_unsubscribe' ] );
		add_action( self::CRON, [ __CLASS__, 'tick' ] );
		add_action( 'init', [ __CLASS__, 'schedule' ] );
		add_action( 'vidcellar_video_saved', [ __CLASS__, 'video_saved' ], 20, 2 );
		add_action( 'vidcellar_video_form_rows', [ __CLASS__, 'form_rows' ] );
		add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ], 30 );
		add_action( 'admin_post_vidcellar_series', [ __CLASS__, 'handle_series_post' ] );
		add_shortcode( 'vidcellar_continue', [ __CLASS__, 'sc_continue' ] );
		add_shortcode( 'vidcellar_watchlist', [ __CLASS__, 'sc_watchlist' ] );
		add_shortcode( 'vidcellar_series', [ __CLASS__, 'sc_series' ] );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	/* ------------------------------------------------------------ assets */

	public static function enqueue(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		wp_enqueue_style( 'vidcellar-viewer', VIDCELLAR_PLUGIN_URL . 'assets/css/viewer.css', [], VIDCELLAR_VERSION );
		wp_enqueue_script( 'vidcellar-viewer', VIDCELLAR_PLUGIN_URL . 'assets/js/viewer.js', [], VIDCELLAR_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		$progress = [];
		if ( is_user_logged_in() ) {
			foreach ( self::progress_map( get_current_user_id() ) as $id => $p ) {
				$progress[ (int) $id ] = [ 't' => (float) $p['t'], 'd' => (float) $p['d'], 'done' => ! empty( $p['done'] ) ? 1 : 0 ];
			}
		}
		wp_localize_script( 'vidcellar-viewer', 'vcViewer', [
			'restUrl'  => esc_url_raw( rest_url( 'vidcellar/v1/viewer' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'loggedIn' => is_user_logged_in(),
			'progress' => (object) $progress,
			'i18n'     => [
				'resumed'   => __( 'Resumed from', 'vidcellar-lite' ),
				'startOver' => __( 'Start over', 'vidcellar-lite' ),
				'nextIn'    => __( 'Next episode in', 'vidcellar-lite' ),
				'playNow'   => __( 'Play now', 'vidcellar-lite' ),
				'cancel'    => __( 'Cancel', 'vidcellar-lite' ),
				'add'       => __( '+ Add to watchlist', 'vidcellar-lite' ),
				'remove'    => __( '✓ On your watchlist', 'vidcellar-lite' ),
				'login'     => __( 'Please sign in to use your watchlist.', 'vidcellar-lite' ),
			],
		] );
	}

	/* ------------------------------------------------------------ data */

	/** @return array<int,array{t:float,d:float,ts:int,done:int}> */
	public static function progress_map( int $user_id ): array {
		$m = get_user_meta( $user_id, self::PROGRESS_META, true );
		return is_array( $m ) ? $m : [];
	}

	/** @return int[] */
	public static function watchlist( int $user_id ): array {
		$m = get_user_meta( $user_id, self::WATCH_META, true );
		return is_array( $m ) ? array_values( array_unique( array_map( 'intval', $m ) ) ) : [];
	}

	/** @return array<int,array<string,string>> */
	public static function all_series(): array {
		$s = get_option( self::SERIES_OPTION, [] );
		return is_array( $s ) ? $s : [];
	}

	/** @return array<string,string>|null */
	public static function series( int $id ): ?array {
		$all = self::all_series();
		return isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** @param int[] $ids @return array<int,array<string,mixed>> Released videos by id, in the order given. */
	public static function videos_by_ids( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return [];
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ($marks)", array_merge( [ vidcellar_videos_table() ], $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholders are generated from the number of ids.
		$by    = [];
		foreach ( (array) $rows as $r ) {
			if ( vidcellar_is_released( $r ) || vidcellar_sees_unreleased() ) {
				$by[ (int) $r['id'] ] = $r;
			}
		}
		$out = [];
		foreach ( $ids as $id ) {
			if ( isset( $by[ $id ] ) ) {
				$out[ $id ] = $by[ $id ];
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ scheduled release */

	public static function premiere_gate( $decision, $video ) {
		$decision = (array) $decision;
		if ( is_array( $video ) && ! vidcellar_is_released( $video ) && ! current_user_can( 'manage_options' ) ) {
			$decision['allowed'] = false;
			$decision['reason']  = 'premiere';
		}
		return $decision;
	}

	/** Shown instead of the video page until the release time. @param array<string,mixed> $video */
	public static function premiere_html( array $video ): string {
		self::enqueue();
		$when = get_date_from_gmt( (string) $video['release_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		ob_start();
		echo '<div class="vidcellar vidcellar-video vc-premiere"><h1>' . esc_html( (string) $video['title'] ) . '</h1>';
		if ( ! empty( $video['thumbnail'] ) ) {
			echo '<img class="vc-premiere__poster" src="' . esc_url( vidcellar_thumbnail_url( (string) $video['thumbnail'] ) ) . '" alt="" loading="lazy" decoding="async">';
		}
		echo '<p class="vc-premiere__when">' . esc_html( sprintf( /* translators: %s: date and time */ __( 'Premieres %s', 'vidcellar-lite' ), $when ) ) . '</p>';
		echo '<p>' . nl2br( esc_html( (string) $video['description'] ) ) . '</p>';
		if ( is_user_logged_in() ) {
			echo '<p class="vc-premiere__note">' . ( get_user_meta( get_current_user_id(), self::NOTIFY_META, true ) ? esc_html__( 'You will get an email when new videos are added.', 'vidcellar-lite' ) : '<label><input type="checkbox" data-vc-notify> ' . esc_html__( 'Email me when new videos are added', 'vidcellar-lite' ) . '</label>' ) . '</p>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------ cards */

	/** @param array<string,mixed> $v @param array<string,mixed> $opt */
	public static function card( array $v, array $opt = [] ): string {
		$label = (string) apply_filters( 'vidcellar_card_price_label', 'Free', $v );
		$html  = '<a class="vc-card" href="' . esc_url( vidcellar_video_url( (int) $v['id'] ) ) . '">';
		if ( ! empty( $v['thumbnail'] ) ) {
			$html .= '<img src="' . esc_url( vidcellar_thumbnail_url( (string) $v['thumbnail'] ) ) . '" alt="' . esc_attr( (string) $v['title'] ) . '" width="640" height="360" loading="lazy" decoding="async">';
		}
		if ( ! empty( $opt['progress'] ) ) {
			$html .= '<span class="vc-card-progress"><span style="width:' . (int) $opt['progress'] . '%"></span></span>';
		}
		$html .= '<div class="vc-card-title">' . esc_html( (string) $v['title'] ) . '</div>';
		if ( ! empty( $opt['sub'] ) ) {
			$html .= '<div class="vc-card-category">' . esc_html( (string) $opt['sub'] ) . '</div>';
		} elseif ( ! empty( $v['category'] ) ) {
			$html .= '<div class="vc-card-category">' . esc_html( vidcellar_video_category_label( (string) $v['category'] ) ) . '</div>';
		}
		if ( '' !== $label ) {
			$html .= '<div class="vc-card-price">' . esc_html( $label ) . '</div>';
		}
		return $html . '</a>';
	}

	/* ------------------------------------------------------------ video page extras */

	/** Called by the Lite and Pro watch pages, inside the video container. @param array<string,mixed> $video */
	public static function page_extras( $video ): void {
		if ( ! is_array( $video ) || empty( $video['id'] ) ) {
			return;
		}
		self::enqueue();
		$id = (int) $video['id'];
		echo '<div class="vc-viewer-bar">';
		$on = is_user_logged_in() && in_array( $id, self::watchlist( get_current_user_id() ), true );
		echo '<button type="button" class="vc-watch-btn' . ( $on ? ' is-on' : '' ) . '" data-vc-watch="' . (int) $id . '" aria-pressed="' . ( $on ? 'true' : 'false' ) . '">' . esc_html( $on ? __( '✓ On your watchlist', 'vidcellar-lite' ) : __( '+ Add to watchlist', 'vidcellar-lite' ) ) . '</button>';
		echo '</div>';
		echo self::series_nav( $video ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
		echo self::related_html( $video ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
	}

	/** Series header with the previous and next episode. @param array<string,mixed> $video */
	public static function series_nav( array $video ): string {
		$sid    = (int) ( $video['series_id'] ?? 0 );
		$series = $sid ? self::series( $sid ) : null;
		if ( ! $series ) {
			return '';
		}
		$eps  = self::episodes( $sid );
		$keys = array_keys( $eps );
		$pos  = array_search( (int) $video['id'], $keys, true );
		if ( false === $pos ) {
			return '';
		}
		$prev = $pos > 0 ? $eps[ $keys[ $pos - 1 ] ] : null;
		$next = $pos < count( $keys ) - 1 ? $eps[ $keys[ $pos + 1 ] ] : null;
		$out  = '<nav class="vc-series-nav" aria-label="' . esc_attr__( 'Series', 'vidcellar-lite' ) . '"><div class="vc-series-nav__title"><strong>' . esc_html( (string) $series['name'] ) . '</strong>';
		if ( (int) $video['season_no'] > 0 || (int) $video['episode_no'] > 0 ) {
			$out .= ' · ' . esc_html( self::episode_label( $video ) );
		}
		$out .= '</div><div class="vc-series-nav__links">';
		if ( $prev ) {
			$out .= '<a rel="prev" href="' . esc_url( vidcellar_video_url( (int) $prev['id'] ) ) . '">← ' . esc_html( (string) $prev['title'] ) . '</a>';
		}
		if ( $next ) {
			$out .= '<a rel="next" class="vc-next-up" data-vc-next-title="' . esc_attr( (string) $next['title'] ) . '" href="' . esc_url( vidcellar_video_url( (int) $next['id'] ) ) . '">' . esc_html( (string) $next['title'] ) . ' →</a>';
		}
		return $out . '</div></nav>';
	}

	/** @param array<string,mixed> $v */
	public static function episode_label( array $v ): string {
		$parts = [];
		if ( (int) $v['season_no'] > 0 ) {
			/* translators: %d: season number */
			$parts[] = sprintf( __( 'Season %d', 'vidcellar-lite' ), (int) $v['season_no'] );
		}
		if ( (int) $v['episode_no'] > 0 ) {
			/* translators: %d: episode number */
			$parts[] = sprintf( __( 'Episode %d', 'vidcellar-lite' ), (int) $v['episode_no'] );
		}
		return implode( ' · ', $parts );
	}

	/** Released episodes of a series in order (memoised per request). @return array<int,array<string,mixed>> */
	public static function episodes( int $series_id ): array {
		static $memo = [];
		$key = $series_id . ( vidcellar_sees_unreleased() ? 'a' : 'p' );
		if ( ! isset( $memo[ $key ] ) ) {
			$res         = vidcellar_query_videos( [ 'series_id' => $series_id, 'order' => 'series' ], 1, 500 );
			$memo[ $key ] = [];
			foreach ( $res['videos'] as $v ) {
				$memo[ $key ][ (int) $v['id'] ] = $v;
			}
		}
		return $memo[ $key ];
	}

	/* ------------------------------------------------------------ related */

	/** @param array<string,mixed> $video @return int[] */
	public static function related_ids( array $video, int $limit = 4 ): array {
		$cache = 'vcrel_' . (int) $video['id'] . '_' . $limit;
		$hit   = get_transient( $cache );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$ids  = [];
		$skip = [ (int) $video['id'] ];
		$take = static function ( array $args ) use ( &$ids, &$skip, $limit ): void {
			if ( count( $ids ) >= $limit ) {
				return;
			}
			$res = vidcellar_query_videos( $args + [ 'not_ids' => $skip ], 1, $limit - count( $ids ) );
			foreach ( $res['videos'] as $v ) {
				$ids[]  = (int) $v['id'];
				$skip[] = (int) $v['id'];
			}
		};
		if ( ! empty( $video['series_id'] ) ) {
			$take( [ 'series_id' => (int) $video['series_id'], 'order' => 'series' ] );
		}
		if ( ! empty( $video['category'] ) ) {
			$take( [ 'category' => (string) $video['category'], 'order' => 'views' ] );
		}
		$take( [ 'order' => 'views' ] );
		set_transient( $cache, $ids, 10 * MINUTE_IN_SECONDS );
		return $ids;
	}

	/** @param array<string,mixed> $video */
	public static function related_html( array $video, int $limit = 4 ): string {
		$rows = self::videos_by_ids( self::related_ids( $video, $limit ) );
		if ( ! $rows ) {
			return '';
		}
		$out = '<section class="vc-related"><h2>' . esc_html__( 'More to watch', 'vidcellar-lite' ) . '</h2><div class="vc-grid">';
		foreach ( $rows as $r ) {
			$out .= self::card( $r );
		}
		return $out . '</div></section>';
	}

	/* ------------------------------------------------------------ shortcodes */

	public static function sc_continue( $atts = [] ): string {
		self::enqueue();
		$limit = max( 1, min( 24, (int) ( is_array( $atts ) ? ( $atts['limit'] ?? 6 ) : 6 ) ) );
		if ( ! is_user_logged_in() ) {
			// Guests: the browser's own memory, filled in by viewer.js.
			return '<section class="vc-continue" data-vc-continue="' . (int) $limit . '" hidden><h2>' . esc_html__( 'Continue watching', 'vidcellar-lite' ) . '</h2><div class="vc-grid"></div></section>';
		}
		$map = array_filter( self::progress_map( get_current_user_id() ), static function ( $p ) {
			return empty( $p['done'] ) && (float) $p['t'] > 10;
		} );
		uasort( $map, static function ( $a, $b ) { return (int) $b['ts'] <=> (int) $a['ts']; } );
		$rows = self::videos_by_ids( array_slice( array_keys( $map ), 0, $limit ) );
		if ( ! $rows ) {
			return '';
		}
		$out = '<section class="vc-continue"><h2>' . esc_html__( 'Continue watching', 'vidcellar-lite' ) . '</h2><div class="vc-grid">';
		foreach ( $rows as $id => $v ) {
			$pc   = (float) $map[ $id ]['d'] > 0 ? (int) min( 100, round( 100 * (float) $map[ $id ]['t'] / (float) $map[ $id ]['d'] ) ) : 0;
			$out .= self::card( $v, [ 'progress' => $pc ] );
		}
		return $out . '</div></section>';
	}

	public static function sc_watchlist(): string {
		self::enqueue();
		if ( ! is_user_logged_in() ) {
			return '<p class="vc-watchlist-login"><a href="' . esc_url( wp_login_url( (string) get_permalink() ) ) . '">' . esc_html__( 'Sign in to see your watchlist.', 'vidcellar-lite' ) . '</a></p>';
		}
		$uid  = get_current_user_id();
		$rows = self::videos_by_ids( self::watchlist( $uid ) );
		$out  = '<section class="vc-watchlist"><h2>' . esc_html__( 'Your watchlist', 'vidcellar-lite' ) . '</h2>';
		$out .= '<p><label><input type="checkbox" data-vc-notify ' . checked( (bool) get_user_meta( $uid, self::NOTIFY_META, true ), true, false ) . '> ' . esc_html__( 'Email me when new videos are added', 'vidcellar-lite' ) . '</label></p>';
		if ( ! $rows ) {
			return $out . '<p>' . esc_html__( 'Nothing here yet. Use "Add to watchlist" on any video.', 'vidcellar-lite' ) . '</p></section>';
		}
		$out .= '<div class="vc-grid">';
		foreach ( $rows as $v ) {
			$out .= '<div class="vc-watch-item">' . self::card( $v ) . '<button type="button" class="vc-watch-btn is-on" data-vc-watch="' . (int) $v['id'] . '" data-vc-remove-card>' . esc_html__( 'Remove', 'vidcellar-lite' ) . '</button></div>';
		}
		return $out . '</div></section>';
	}

	/** [vidcellar_series id="3"] */
	public static function sc_series( $atts = [] ): string {
		self::enqueue();
		$sid    = (int) ( is_array( $atts ) ? ( $atts['id'] ?? 0 ) : 0 );
		$series = $sid ? self::series( $sid ) : null;
		if ( ! $series ) {
			return '';
		}
		$by = [];
		foreach ( self::episodes( $sid ) as $v ) {
			$by[ (int) $v['season_no'] ][] = $v;
		}
		ksort( $by );
		$out = '<section class="vc-series"><h2>' . esc_html( (string) $series['name'] ) . '</h2>';
		if ( '' !== (string) $series['description'] ) {
			$out .= '<p>' . esc_html( (string) $series['description'] ) . '</p>';
		}
		foreach ( $by as $season => $list ) {
			if ( $season > 0 ) {
				/* translators: %d: season number */
				$out .= '<h3>' . esc_html( sprintf( __( 'Season %d', 'vidcellar-lite' ), $season ) ) . '</h3>';
			}
			$out .= '<div class="vc-grid">';
			foreach ( $list as $v ) {
				$out .= self::card( $v, [ 'sub' => $v['episode_no'] ? sprintf( /* translators: %d: episode number */ __( 'Episode %d', 'vidcellar-lite' ), (int) $v['episode_no'] ) : '' ] );
			}
			$out .= '</div>';
		}
		return $out . '</section>';
	}

	/* ------------------------------------------------------------ REST */

	public static function register_routes(): void {
		$auth = static function () { return is_user_logged_in(); };
		register_rest_route( 'vidcellar/v1', '/viewer/progress', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_progress' ], 'permission_callback' => $auth ] );
		register_rest_route( 'vidcellar/v1', '/viewer/watchlist', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_watchlist' ], 'permission_callback' => $auth ] );
		register_rest_route( 'vidcellar/v1', '/viewer/notify', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_notify' ], 'permission_callback' => $auth ] );
		register_rest_route( 'vidcellar/v1', '/viewer/cards', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_cards' ], 'permission_callback' => '__return_true' ] );
	}

	public static function rest_progress( WP_REST_Request $r ) {
		$id = (int) $r->get_param( 'video_id' );
		$t  = max( 0.0, min( 86400.0, (float) $r->get_param( 't' ) ) );
		$d  = max( 0.0, min( 86400.0, (float) $r->get_param( 'd' ) ) );
		if ( $id <= 0 || ! vidcellar_get_video( $id, false ) ) {
			return new WP_Error( 'vc_not_found', 'Video not found', [ 'status' => 404 ] );
		}
		$uid = get_current_user_id();
		$map = self::progress_map( $uid );
		$map[ $id ] = [ 't' => round( $t, 1 ), 'd' => round( $d, 1 ), 'ts' => time(), 'done' => ( $d > 0 && $t >= $d - 20 ) ? 1 : 0 ];
		if ( count( $map ) > self::MAX_ENTRIES ) {
			uasort( $map, static function ( $a, $b ) { return (int) $b['ts'] <=> (int) $a['ts']; } );
			$map = array_slice( $map, 0, self::MAX_ENTRIES, true );
		}
		update_user_meta( $uid, self::PROGRESS_META, $map );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function rest_watchlist( WP_REST_Request $r ) {
		$id = (int) $r->get_param( 'video_id' );
		if ( $id <= 0 || ! vidcellar_get_video( $id, false ) ) {
			return new WP_Error( 'vc_not_found', 'Video not found', [ 'status' => 404 ] );
		}
		$uid  = get_current_user_id();
		$list = self::watchlist( $uid );
		$on   = in_array( $id, $list, true );
		if ( '' !== (string) $r->get_param( 'on' ) ) {
			$want = (bool) (int) $r->get_param( 'on' );
		} else {
			$want = ! $on;
		}
		if ( $want && ! $on ) {
			array_unshift( $list, $id );
		} elseif ( ! $want ) {
			$list = array_values( array_diff( $list, [ $id ] ) );
		}
		update_user_meta( $uid, self::WATCH_META, array_slice( $list, 0, 500 ) );
		return new WP_REST_Response( [ 'on' => $want ], 200 );
	}

	public static function rest_notify( WP_REST_Request $r ) {
		$on = (bool) (int) $r->get_param( 'on' );
		update_user_meta( get_current_user_id(), self::NOTIFY_META, $on ? '1' : '0' );
		return new WP_REST_Response( [ 'on' => $on ], 200 );
	}

	/** Public card data (title, picture, link) for released videos; used for guests' "Continue watching". */
	public static function rest_cards( WP_REST_Request $r ) {
		$ids  = array_slice( array_filter( array_map( 'intval', explode( ',', (string) $r->get_param( 'ids' ) ) ) ), 0, 24 );
		$out  = [];
		foreach ( self::videos_by_ids( $ids ) as $id => $v ) {
			$out[] = [ 'id' => $id, 'html' => self::card( $v ) ];
		}
		return new WP_REST_Response( $out, 200 );
	}

	/* ------------------------------------------------------------ new-video emails */

	private static function unsub_sig( int $uid ): string {
		return substr( hash_hmac( 'sha256', 'vcunsub|' . $uid, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function unsubscribe_url( int $uid ): string {
		return add_query_arg( [ 'vc_unsub' => $uid, 'sig' => self::unsub_sig( $uid ) ], home_url( '/' ) );
	}

	public static function handle_unsubscribe(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- One-click link from an email; protected by a signature, changes only this person's own email preference.
		if ( ! isset( $_GET['vc_unsub'], $_GET['sig'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$uid = absint( wp_unslash( $_GET['vc_unsub'] ) );
		$sig = sanitize_text_field( wp_unslash( $_GET['sig'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $uid > 0 && hash_equals( self::unsub_sig( $uid ), $sig ) ) {
			update_user_meta( $uid, self::NOTIFY_META, '0' );
			wp_die( esc_html__( 'You will no longer get emails about new videos.', 'vidcellar-lite' ), esc_html__( 'Unsubscribed', 'vidcellar-lite' ), [ 'response' => 200 ] );
		}
	}

	/** Email one video to the next batch of subscribers; one video at a time. */
	public static function tick(): void {
		global $wpdb;
		$deadline = time() + 20;
		$sent     = 0;
		while ( time() < $deadline && $sent < 300 ) {
			$state = get_option( self::STATE_OPTION );
			if ( ! is_array( $state ) ) {
				$next = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE notified_at IS NULL AND (release_at IS NULL OR release_at <= UTC_TIMESTAMP()) AND created_at > (UTC_TIMESTAMP() - INTERVAL 14 DAY) ORDER BY created_at ASC LIMIT 1", vidcellar_videos_table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table.
				if ( ! $next ) {
					return;
				}
				// Claimed first, so two overlapping runs never send the same video twice.
				$wpdb->update( vidcellar_videos_table(), [ 'notified_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $next['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table.
				if ( ! apply_filters( 'vidcellar_notify_video', true, $next ) ) {
					continue;
				}
				$state = [ 'video_id' => (int) $next['id'], 'after' => 0 ];
				update_option( self::STATE_OPTION, $state, false );
			}
			$video = vidcellar_get_video( (int) $state['video_id'], false );
			if ( ! $video ) {
				delete_option( self::STATE_OPTION );
				continue;
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM %i WHERE meta_key = %s AND meta_value = '1' AND user_id > %d ORDER BY user_id ASC LIMIT 50", $wpdb->usermeta, self::NOTIFY_META, (int) $state['after'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the opt-in flag.
			foreach ( $ids as $uid ) {
				$user = get_userdata( (int) $uid );
				if ( $user && is_email( $user->user_email ) ) {
					self::send( $user, $video );
					++$sent;
				}
				$state['after'] = (int) $uid;
			}
			if ( count( $ids ) < 50 ) {
				delete_option( self::STATE_OPTION );
			} else {
				update_option( self::STATE_OPTION, $state, false );
			}
		}
	}

	/** @param array<string,mixed> $video */
	private static function send( WP_User $user, array $video ): void {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$body = sprintf(
			/* translators: 1: site name, 2: video title, 3: description, 4: link, 5: unsubscribe link */
			__( "New on %1\$s: %2\$s\n\n%3\$s\n\nWatch it here:\n%4\$s\n\nYou get this because you asked for emails about new videos. Stop them any time:\n%5\$s\n", 'vidcellar-lite' ),
			$site,
			(string) $video['title'],
			wp_trim_words( wp_strip_all_tags( (string) $video['description'] ), 40 ),
			vidcellar_video_url( (int) $video['id'] ),
			self::unsubscribe_url( (int) $user->ID )
		);
		wp_mail( $user->user_email, '[' . $site . '] ' . sprintf( /* translators: %s: video title */ __( 'New video: %s', 'vidcellar-lite' ), (string) $video['title'] ), $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Plain notification email.
	}

	/* ------------------------------------------------------------ admin */

	private static function local_from_gmt( ?string $gmt ): string {
		if ( ! $gmt || 0 === strpos( $gmt, '0000' ) ) {
			return '';
		}
		return str_replace( ' ', 'T', substr( get_date_from_gmt( $gmt, 'Y-m-d H:i' ), 0, 16 ) );
	}

	/** @param array<string,mixed>|null $v */
	public static function form_rows( $v = null ): void {
		$v      = is_array( $v ) ? $v : [];
		$series = self::all_series();
		echo '<tr><th><label for="vc_release_at">' . esc_html__( 'Release date', 'vidcellar-lite' ) . '</label></th><td><input type="datetime-local" id="vc_release_at" name="vc_release_at" value="' . esc_attr( self::local_from_gmt( $v['release_at'] ?? null ) ) . '"> <span class="description">' . esc_html__( 'Leave empty to publish now. Until then the video is hidden and cannot be streamed.', 'vidcellar-lite' ) . '</span></td></tr>';
		echo '<tr><th><label for="vc_series_id">' . esc_html__( 'Series', 'vidcellar-lite' ) . '</label></th><td><select id="vc_series_id" name="vc_series_id"><option value="0">' . esc_html__( 'None', 'vidcellar-lite' ) . '</option>';
		foreach ( $series as $sid => $s ) {
			echo '<option value="' . (int) $sid . '"' . selected( (int) ( $v['series_id'] ?? 0 ), (int) $sid, false ) . '>' . esc_html( (string) $s['name'] ) . '</option>';
		}
		echo '</select> ' . esc_html__( 'Season', 'vidcellar-lite' ) . ' <input type="number" name="vc_season_no" min="0" max="999" class="small-text" value="' . esc_attr( (string) (int) ( $v['season_no'] ?? 0 ) ) . '"> ' . esc_html__( 'Episode', 'vidcellar-lite' ) . ' <input type="number" name="vc_episode_no" min="0" max="9999" class="small-text" value="' . esc_attr( (string) (int) ( $v['episode_no'] ?? 0 ) ) . '"> <a href="' . esc_url( admin_url( 'admin.php?page=vidcellar-series' ) ) . '">' . esc_html__( 'Manage series', 'vidcellar-lite' ) . '</a></td></tr>';
		if ( ! $v || empty( $v['notified_at'] ) ) {
			echo '<tr><th>' . esc_html__( 'Unlisted', 'vidcellar-lite' ) . '</th><td><input type="hidden" name="vc_unlisted_present" value="1"><label><input type="checkbox" name="vc_unlisted" value="1"' . checked( ! empty( $v['unlisted'] ), true, false ) . '> ' . esc_html__( 'Leave out of the library, search and related videos (people with the link can still watch)', 'vidcellar-lite' ) . '</label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Email subscribers', 'vidcellar-lite' ) . '</th><td><label><input type="checkbox" name="vc_notify" value="1" checked> ' . esc_html__( 'Tell subscribers about this video when it is released', 'vidcellar-lite' ) . '</label></td></tr>';
		} else {
			echo '<tr><th>' . esc_html__( 'Email subscribers', 'vidcellar-lite' ) . '</th><td><span class="description">' . esc_html__( 'Already handled (sent or skipped).', 'vidcellar-lite' ) . '</span></td></tr>';
		}
	}

	/** Lite verified its own nonce before firing this action. */
	public static function video_saved( $video_id, $context = '' ): void {
		$video_id = (int) $video_id;
		if ( $video_id <= 0 || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by VidCellar Lite before vidcellar_video_saved fires.
		$data = [];
		$raw  = isset( $_POST['vc_release_at'] ) ? sanitize_text_field( wp_unslash( $_POST['vc_release_at'] ) ) : null;
		if ( null !== $raw ) {
			$ts             = '' !== $raw ? strtotime( str_replace( 'T', ' ', $raw ) . ':00' ) : false;
			$data['release_at'] = $ts ? get_gmt_from_date( gmdate( 'Y-m-d H:i:s', $ts ) ) : null;
		}
		if ( isset( $_POST['vc_series_id'] ) ) {
			$sid                = absint( wp_unslash( $_POST['vc_series_id'] ) );
			$data['series_id']  = self::series( $sid ) ? $sid : 0;
			$data['season_no']  = isset( $_POST['vc_season_no'] ) ? min( 999, absint( wp_unslash( $_POST['vc_season_no'] ) ) ) : 0;
			$data['episode_no'] = isset( $_POST['vc_episode_no'] ) ? min( 9999, absint( wp_unslash( $_POST['vc_episode_no'] ) ) ) : 0;
		}
		if ( isset( $_POST['vc_unlisted_present'] ) ) {
			$data['unlisted'] = empty( $_POST['vc_unlisted'] ) ? 0 : 1;
			if ( ! empty( $data['unlisted'] ) ) {
				$data['notified_at'] = gmdate( 'Y-m-d H:i:s' ); // Unlisted videos are not announced.
			}
		}
		$form_has_notify = isset( $_POST['vc_series_id'] ); // The rows are posted together.
		if ( $form_has_notify && empty( $_POST['vc_notify'] ) ) {
			$cur = vidcellar_get_video( $video_id, false );
			if ( $cur && empty( $cur['notified_at'] ) ) {
				$data['notified_at'] = gmdate( 'Y-m-d H:i:s' );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $data ) {
			vidcellar_update_video( $video_id, $data );
		}
		if ( 'create' === $context && empty( $data['notified_at'] ) ) {
			wp_schedule_single_event( time() + 60, self::CRON );
		}
	}

	public static function admin_menu(): void {
		add_submenu_page( 'vidcellar', __( 'Series', 'vidcellar-lite' ), __( 'Series', 'vidcellar-lite' ), 'manage_options', 'vidcellar-series', [ __CLASS__, 'render_series_admin' ] );
	}

	public static function handle_series_post(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'vidcellar_series' );
		$all = self::all_series();
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id  = isset( $_POST['series_id'] ) ? absint( wp_unslash( $_POST['series_id'] ) ) : 0;
		if ( 'delete' === $do && isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			global $wpdb;
			$wpdb->update( vidcellar_videos_table(), [ 'series_id' => 0, 'season_no' => 0, 'episode_no' => 0 ], [ 'series_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table.
		} elseif ( 'save' === $do ) {
			$name = isset( $_POST['name'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['name'] ) ), 0, 120 ) : '';
			if ( '' !== $name ) {
				$id = $id ?: ( $all ? max( array_keys( $all ) ) + 1 : 1 );
				$all[ $id ] = [ 'name' => $name, 'description' => isset( $_POST['description'] ) ? substr( sanitize_textarea_field( wp_unslash( $_POST['description'] ) ), 0, 500 ) : '' ];
			}
		}
		update_option( self::SERIES_OPTION, $all, false );
		wp_safe_redirect( admin_url( 'admin.php?page=vidcellar-series&saved=1' ) );
		exit;
	}

	public static function render_series_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden' );
		}
		$all = self::all_series();
		echo '<div class="wrap"><h1>' . esc_html__( 'Series', 'vidcellar-lite' ) . '</h1><p>' . esc_html__( 'Group videos into a series with seasons and episodes. Put a video in a series on its edit form. Show a series on any page with the shortcode below.', 'vidcellar-lite' ) . '</p>';
		if ( $all ) {
			echo '<table class="widefat striped" style="max-width:800px"><thead><tr><th>' . esc_html__( 'Series', 'vidcellar-lite' ) . '</th><th>' . esc_html__( 'Shortcode', 'vidcellar-lite' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $all as $sid => $s ) {
				echo '<tr><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'vidcellar_series' );
				echo '<input type="hidden" name="action" value="vidcellar_series"><input type="hidden" name="do" value="save"><input type="hidden" name="series_id" value="' . (int) $sid . '"><input name="name" value="' . esc_attr( (string) $s['name'] ) . '" class="regular-text"> <input name="description" value="' . esc_attr( (string) $s['description'] ) . '" class="regular-text" placeholder="' . esc_attr__( 'Description', 'vidcellar-lite' ) . '"> <button class="button">' . esc_html__( 'Save', 'vidcellar-lite' ) . '</button></form></td><td><code>[vidcellar_series id="' . (int) $sid . '"]</code></td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete this series? Its videos stay, without a series.', 'vidcellar-lite' ) ) . '\')">';
				wp_nonce_field( 'vidcellar_series' );
				echo '<input type="hidden" name="action" value="vidcellar_series"><input type="hidden" name="do" value="delete"><input type="hidden" name="series_id" value="' . (int) $sid . '"><button class="button-link-delete">' . esc_html__( 'Delete', 'vidcellar-lite' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<h2>' . esc_html__( 'Add a series', 'vidcellar-lite' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vidcellar_series' );
		echo '<input type="hidden" name="action" value="vidcellar_series"><input type="hidden" name="do" value="save"><p><input name="name" class="regular-text" placeholder="' . esc_attr__( 'Name', 'vidcellar-lite' ) . '" required> <input name="description" class="regular-text" placeholder="' . esc_attr__( 'Description', 'vidcellar-lite' ) . '"> <button class="button button-primary">' . esc_html__( 'Add series', 'vidcellar-lite' ) . '</button></p></form>';
		echo '<h2>' . esc_html__( 'Other shortcodes', 'vidcellar-lite' ) . '</h2><p><code>[vidcellar_continue]</code> ' . esc_html__( 'Continue watching row', 'vidcellar-lite' ) . ' · <code>[vidcellar_watchlist]</code> ' . esc_html__( 'The viewer\'s watchlist and the new-video email switch', 'vidcellar-lite' ) . '</p></div>';
	}
}
