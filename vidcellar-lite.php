<?php
/**
 * Plugin Name: VidCellar Lite
 * Description: Free WordPress video library with a white-label HTML5 player: adaptive streaming with AES-128 encryption, signed short-lived links, anti-hotlinking, dynamic watermarks, chapters, multi-language subtitles and audio, searchable transcripts and a sticky mini-player.
 * Version: 2.5.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Suhaib Siddiqi
 * Author URI: https://canvasly.pro/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: vidcellar-lite
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'VIDCELLAR_VERSION', '2.5.1' );
define( 'VIDCELLAR_PLUGIN_FILE', __FILE__ );
define( 'VIDCELLAR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIDCELLAR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once VIDCELLAR_PLUGIN_DIR . 'includes/functions-storage.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/functions-video.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-activator.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-rest.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-stream.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-chunk-upload.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-ffmpeg.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-transcoder.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-abr.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-security.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-hls-crypto.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-server-rules.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-hls-stream.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-audio-stream.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-player-settings.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-player-tracks.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-player.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-other-plugins.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-admin.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-security-admin.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-viewer.php';
require_once VIDCELLAR_PLUGIN_DIR . 'includes/class-vidcellar-shortcodes.php';

register_activation_hook( __FILE__, [ 'VidCellar_Activator', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'VidCellar_Activator', 'deactivate' ] );

add_action( 'plugins_loaded', [ 'VidCellar_Activator', 'maybe_upgrade' ], 5 );
add_action(
    'plugins_loaded',
    static function () {
        VidCellar_REST::init();
        VidCellar_Stream::init();
        VidCellar_Chunk_Upload::init();
        VidCellar_Transcoder::init();
        VidCellar_ABR::init();
        VidCellar_Security::init();
        VidCellar_HLS_Crypto::init();
        VidCellar_HLS_Stream::init();
        VidCellar_Audio_Stream::init();
        VidCellar_Player_Settings::init();
        VidCellar_Player_Tracks::init();
        VidCellar_Player::init();
        VidCellar_Admin::init();
        VidCellar_Security_Admin::init();
        VidCellar_Shortcodes::init();
        VidCellar_Viewer::init();
    },
    10
);

/**
 * Register (not enqueue) the public assets. Registration happens early so the
 * block's block.json "style" handles resolve and block themes can print the
 * stylesheets in <head>.
 */
function vidcellar_register_frontend_assets(): void {
    if ( wp_style_is( 'vidcellar', 'registered' ) ) {
        return;
    }
    wp_register_style(
        'vidcellar',
        VIDCELLAR_PLUGIN_URL . 'assets/css/style.css',
        [],
        VIDCELLAR_VERSION
    );
    // 2.0 player styles; colours, logo size etc. arrive as CSS variables
    // from VidCellar → Player in a small inline block (no extra request).
    wp_register_style(
        'vidcellar-player',
        VIDCELLAR_PLUGIN_URL . 'assets/css/player.css',
        [ 'vidcellar' ],
        VIDCELLAR_VERSION
    );
    wp_add_inline_style( 'vidcellar-player', VidCellar_Player_Settings::css_vars() );

    // Ratings and 1.x server-rendered players.
    wp_register_script(
        'vidcellar',
        VIDCELLAR_PLUGIN_URL . 'assets/js/frontend.js',
        [],
        VIDCELLAR_VERSION,
        [ 'in_footer' => true, 'strategy' => 'defer' ]
    );
    // The player: dependency-free, deferred. hls.js is NOT enqueued; the
    // player loads it on demand only on browsers without native HLS.
    $min = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) || ! file_exists( VIDCELLAR_PLUGIN_DIR . 'assets/js/vidcellar-player.min.js' ) ? '' : '.min';
    wp_register_script(
        'vidcellar-player',
        VIDCELLAR_PLUGIN_URL . 'assets/js/vidcellar-player' . $min . '.js',
        [],
        VIDCELLAR_VERSION,
        [ 'in_footer' => true, 'strategy' => 'defer' ]
    );
}
add_action( 'init', 'vidcellar_register_frontend_assets', 5 );

/**
 * Strings used by the JS player (translatable through the plugin's text domain).
 */
function vidcellar_player_i18n(): array {
    return [
        'Play' => __( 'Play', 'vidcellar-lite' ),
        'Pause' => __( 'Pause', 'vidcellar-lite' ),
        'Replay' => __( 'Replay', 'vidcellar-lite' ),
        'Mute' => __( 'Mute', 'vidcellar-lite' ),
        'Unmute' => __( 'Unmute', 'vidcellar-lite' ),
        'Volume' => __( 'Volume', 'vidcellar-lite' ),
        'Seek' => __( 'Seek', 'vidcellar-lite' ),
        'Settings' => __( 'Settings', 'vidcellar-lite' ),
        'Back to settings' => __( 'Back to settings', 'vidcellar-lite' ),
        'Fullscreen' => __( 'Fullscreen', 'vidcellar-lite' ),
        'Exit fullscreen' => __( 'Exit fullscreen', 'vidcellar-lite' ),
        'Picture-in-picture' => __( 'Picture-in-picture', 'vidcellar-lite' ),
        'Picture-in-picture is not available.' => __( 'Picture-in-picture is not available.', 'vidcellar-lite' ),
        'Theater mode' => __( 'Theater mode', 'vidcellar-lite' ),
        'Default view' => __( 'Default view', 'vidcellar-lite' ),
        'Video player' => __( 'Video player', 'vidcellar-lite' ),
        'Video player: %s' => /* translators: %s: placeholder value */ __( 'Video player: %s', 'vidcellar-lite' ),
        '%1$s of %2$s' => /* translators: 1: current position (time or match number), 2: total (duration or match count) */ __( '%1$s of %2$s', 'vidcellar-lite' ),
        'Speed %s' => /* translators: %s: placeholder value */ __( 'Speed %s', 'vidcellar-lite' ),
        'Playback speed' => __( 'Playback speed', 'vidcellar-lite' ),
        'Normal' => __( 'Normal', 'vidcellar-lite' ),
        'Quality' => __( 'Quality', 'vidcellar-lite' ),
        'Quality: %s' => /* translators: %s: placeholder value */ __( 'Quality: %s', 'vidcellar-lite' ),
        'Auto' => __( 'Auto', 'vidcellar-lite' ),
        'Track' => __( 'Track', 'vidcellar-lite' ),
        'Chapters' => __( 'Chapters', 'vidcellar-lite' ),
        'Chapter: %s' => /* translators: %s: placeholder value */ __( 'Chapter: %s', 'vidcellar-lite' ),
        'Chapter: %s. Open chapter list' => /* translators: %s: placeholder value */ __( 'Chapter: %s. Open chapter list', 'vidcellar-lite' ),
        'Subtitles/closed captions' => __( 'Subtitles/closed captions', 'vidcellar-lite' ),
        'Subtitles/CC' => __( 'Subtitles/CC', 'vidcellar-lite' ),
        'Subtitles: %s' => /* translators: %s: placeholder value */ __( 'Subtitles: %s', 'vidcellar-lite' ),
        'Subtitles off' => __( 'Subtitles off', 'vidcellar-lite' ),
        'Off' => __( 'Off', 'vidcellar-lite' ),
        'Subtitles could not be loaded.' => __( 'Subtitles could not be loaded.', 'vidcellar-lite' ),
        'Audio' => __( 'Audio', 'vidcellar-lite' ),
        'Audio: %s' => /* translators: %s: placeholder value */ __( 'Audio: %s', 'vidcellar-lite' ),
        'Original' => __( 'Original', 'vidcellar-lite' ),
        'This audio language could not be loaded.' => __( 'This audio language could not be loaded.', 'vidcellar-lite' ),
        'Transcript' => __( 'Transcript', 'vidcellar-lite' ),
        'Search transcript' => __( 'Search transcript', 'vidcellar-lite' ),
        'Transcript language' => __( 'Transcript language', 'vidcellar-lite' ),
        'Transcript lines' => __( 'Transcript lines', 'vidcellar-lite' ),
        'Previous match' => __( 'Previous match', 'vidcellar-lite' ),
        'Next match' => __( 'Next match', 'vidcellar-lite' ),
        'Close transcript' => __( 'Close transcript', 'vidcellar-lite' ),
        'Sync to video' => __( 'Sync to video', 'vidcellar-lite' ),
        'Loading transcript…' => __( 'Loading transcript…', 'vidcellar-lite' ),
        'The transcript could not be loaded.' => __( 'The transcript could not be loaded.', 'vidcellar-lite' ),
        'This transcript is empty.' => __( 'This transcript is empty.', 'vidcellar-lite' ),
        '%s matches' => /* translators: %s: placeholder value */ __( '%s matches', 'vidcellar-lite' ),
        'No matches' => __( 'No matches', 'vidcellar-lite' ),
        'Back to video' => __( 'Back to video', 'vidcellar-lite' ),
        'Close mini player' => __( 'Close mini player', 'vidcellar-lite' ),
        'Mini player' => __( 'Mini player', 'vidcellar-lite' ),
        'Advertisement' => __( 'Advertisement', 'vidcellar-lite' ),
        'Advertisement • %ss' => /* translators: %s: placeholder value */ __( 'Advertisement • %ss', 'vidcellar-lite' ),
        'This video format is not supported by your browser.' => __( 'This video format is not supported by your browser.', 'vidcellar-lite' ),
        'Unable to play this video. Please refresh the page and try again.' => __( 'Unable to play this video. Please refresh the page and try again.', 'vidcellar-lite' ),
        'Unable to start playback. Please refresh the page and try again.' => __( 'Unable to start playback. Please refresh the page and try again.', 'vidcellar-lite' ),
        'Playback paused: the video watermark was modified.' => __( 'Playback paused: the video watermark was modified.', 'vidcellar-lite' ),
    ];
}

/**
 * Enqueue the 2.0 player (CSS, JS and its configuration). Safe to call from
 * any render path, including VidCellar Pro's Watch page.
 */
function vidcellar_enqueue_player_assets(): void {
    static $enqueued = false;
    if ( $enqueued ) {
        return;
    }
    $enqueued = true;
    vidcellar_register_frontend_assets();
    wp_enqueue_style( 'vidcellar-player' );
    wp_enqueue_script( 'vidcellar-player' );
    wp_localize_script(
        'vidcellar-player',
        'vidCellarPlayer',
        [
            // hls.js 1.7.3 (Apache-2.0), bundled locally; fetched lazily.
            'hlsLib'   => esc_url_raw( add_query_arg( 'ver', '1.7.3', VIDCELLAR_PLUGIN_URL . 'assets/vendor/hls/hls.light.min.js' ) ),
            'settings' => VidCellar_Player_Settings::client_config(),
            'i18n'     => vidcellar_player_i18n(),
        ]
    );
}

/**
 * Enqueue public CSS/JS only on pages that render the plugin's shortcodes or block.
 *
 * @param bool $with_player Also enqueue the video player (not needed by the library grid).
 */
function vidcellar_enqueue_frontend_assets( bool $with_player = true ): void {
    static $enqueued = false;
    if ( ! $enqueued ) {
        $enqueued = true;
        vidcellar_register_frontend_assets();
        wp_enqueue_style( 'vidcellar' );
        wp_enqueue_script( 'vidcellar' );
        wp_localize_script(
            'vidcellar',
            'vidCellar',
            [
                'restUrl'          => esc_url_raw( rest_url( 'vidcellar/v1' ) ),
                'nonce'            => wp_create_nonce( 'wp_rest' ),
                'isLoggedIn'       => is_user_logged_in(),
                'currentUserEmail' => is_user_logged_in() ? sanitize_email( wp_get_current_user()->user_email ) : '',
                'loginUrl'         => wp_login_url( (string) get_permalink() ),
            ]
        );
    }
    if ( $with_player ) {
        VidCellar_Viewer::enqueue();
        vidcellar_enqueue_player_assets();
    }
}

add_action(
    'wp_enqueue_scripts',
    static function () {
        if ( ! is_singular() ) {
            return;
        }
        $post = get_post();
        if ( ! ( $post instanceof WP_Post ) ) {
            return;
        }
        // Enqueue in <head> whenever the page uses VidCellar so the player's
        // CSS (aspect-ratio box, facade) is present before first paint.
        // The library grid ([vidcellar_browse] alone) shows thumbnail cards
        // only, so it skips the player's 37 KB stylesheet and 78 KB script.
        $player = has_shortcode( $post->post_content, 'vidcellar_video' )
            || has_shortcode( $post->post_content, 'vidcellar_player' )
            || has_block( 'vidcellar/video', $post );
        if ( $player || has_shortcode( $post->post_content, 'vidcellar_browse' ) ) {
            vidcellar_enqueue_frontend_assets( $player );
        }
    }
);
