<?php
/**
 * Copyright (C) 2026  Suhaib Siddiqi
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Player appearance & behaviour settings (VidCellar → Player).
 *
 * Everything is stored in ONE autoloaded option, `vidcellar_player_settings`,
 * registered through the Settings API so WordPress handles the nonce,
 * capability check and redirect. The sanitize callback is the single gate:
 * every value that reaches the front end (CSS variables, JS config) has
 * already been clamped / whitelisted here.
 *
 * Front-end use:
 *  - css_vars()      → `.vc-player{--vcp-primary:…}` inline style (no extra request)
 *  - client_config() → `vidCellarPlayer.settings` for assets/js/vidcellar-player.js
 */
class VidCellar_Player_Settings
{
    public const OPTION = 'vidcellar_player_settings';
    public const PAGE   = 'vidcellar-player';

    /** Speed presets an admin can offer (0.25× … 2×). */
    public const SPEEDS = [ '0.25', '0.5', '0.75', '1', '1.25', '1.5', '1.75', '2' ];

    /** @var array|null Request cache. */
    private static $cache = null;

    public static function init(): void
    {
        add_action( 'admin_init', [ __CLASS__, 'register' ] );
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 20 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_assets' ] );
        add_action( 'update_option_' . self::OPTION, [ __CLASS__, 'flush_cache' ] );
    }

    // ------------------------------------------------------------------
    // Data
    // ------------------------------------------------------------------

    /**
     * Keys of the control buttons that can be toggled, in bar order. No translated text, so it is safe to use
     * before translations may be loaded (for example while defaults are saved on plugins_loaded).
     *
     * @return string[]
     */
    public static function control_keys(): array
    {
        return [ 'play', 'progress', 'time', 'volume', 'chapters', 'speed', 'quality', 'captions', 'audio', 'transcript', 'pip', 'theater', 'fullscreen' ];
    }

    /**
     * Control buttons that can be toggled, in bar order. Translated: call this on init or later (admin screens).
     *
     * @return array<string,string> key => admin label
     */
    public static function control_labels(): array
    {
        return [
            'play'       => __( 'Play / pause', 'vidcellar-lite' ),
            'progress'   => __( 'Progress bar & chapter markers', 'vidcellar-lite' ),
            'time'       => __( 'Current time / duration', 'vidcellar-lite' ),
            'volume'     => __( 'Volume', 'vidcellar-lite' ),
            'chapters'   => __( 'Chapter title & chapter menu', 'vidcellar-lite' ),
            'speed'      => __( 'Playback speed menu', 'vidcellar-lite' ),
            'quality'    => __( 'Quality selector (HLS)', 'vidcellar-lite' ),
            'captions'   => __( 'Subtitles / captions', 'vidcellar-lite' ),
            'audio'      => __( 'Audio language', 'vidcellar-lite' ),
            'transcript' => __( 'Transcript button', 'vidcellar-lite' ),
            'pip'        => __( 'Picture-in-Picture', 'vidcellar-lite' ),
            'theater'    => __( 'Theater mode', 'vidcellar-lite' ),
            'fullscreen' => __( 'Fullscreen', 'vidcellar-lite' ),
        ];
    }

    public static function defaults(): array
    {
        return [
            // Appearance.
            'primary_color'       => '#1683d8',
            'accent_color'        => '#ffffff',
            'controls_bg'         => '#000000',
            'controls_bg_opacity' => 65,
            'menu_bg'             => '#16181d',
            'radius'              => 8,
            'big_play'            => 1,
            // Logo / watermark.
            'logo_id'             => 0,
            'logo_position'       => 'top-right',
            'logo_width'          => 96,
            'logo_opacity'        => 80,
            'logo_link'           => '',
            // Controls.
            'controls'            => array_fill_keys( self::control_keys(), 1 ),
            'speeds'              => self::SPEEDS,
            'default_speed'       => '1',
            'keyboard'            => 1,
            'remember'            => 1,
            // Captions.
            'captions_auto'       => 1,
            'caption_size'        => 'medium',
            'caption_bg'          => 1,
            // Transcript.
            'transcript_enabled'  => 1,
            'transcript_layout'   => 'below',
            'transcript_open'     => 0,
            'transcript_height'   => 320,
            // Sticky / mini-player.
            'sticky_enabled'      => 1,
            'sticky_position'     => 'bottom-right',
            'sticky_width'        => 360,
            'sticky_offset'       => 16,
            'sticky_only_playing' => 1,
            'sticky_mobile'       => 'bottom',
            'sticky_breakpoint'   => 600,
        ];
    }

    public static function get(): array
    {
        if ( null === self::$cache ) {
            $saved = get_option( self::OPTION, [] );
            self::$cache = self::sanitize( is_array( $saved ) ? $saved : [], false );
        }
        return self::$cache;
    }

    public static function flush_cache(): void
    {
        self::$cache = null;
    }

    // ------------------------------------------------------------------
    // Sanitizing
    // ------------------------------------------------------------------

    private static function color( $value, string $fallback ): string
    {
        $value = sanitize_hex_color( is_string( $value ) ? trim( $value ) : '' );
        return $value ? strtolower( $value ) : $fallback;
    }

    private static function int_range( $value, int $min, int $max, int $fallback ): int
    {
        if ( ! is_numeric( $value ) ) {
            return $fallback;
        }
        return max( $min, min( $max, (int) $value ) );
    }

    private static function choice( $value, array $allowed, string $fallback ): string
    {
        $value = is_string( $value ) ? sanitize_key( $value ) : '';
        return in_array( $value, $allowed, true ) ? $value : $fallback;
    }

    /**
     * Settings API sanitize callback (also used to normalise stored values).
     *
     * @param mixed $input    Raw input.
     * @param bool  $from_form True when called from a form submit: unchecked
     *                         checkboxes are then absent and mean "off".
     */
    public static function sanitize( $input, bool $from_form = true ): array
    {
        $d = self::defaults();
        $in = is_array( $input ) ? $input : [];
        // A form submit omits unchecked boxes; stored data omits nothing.
        $flag = static function ( string $key ) use ( $in, $d, $from_form ): int {
            if ( $from_form ) {
                return empty( $in[ $key ] ) ? 0 : 1;
            }
            return array_key_exists( $key, $in ) ? ( empty( $in[ $key ] ) ? 0 : 1 ) : (int) $d[ $key ];
        };

        $out = [];
        $out['primary_color']       = self::color( $in['primary_color'] ?? '', $d['primary_color'] );
        $out['accent_color']        = self::color( $in['accent_color'] ?? '', $d['accent_color'] );
        $out['controls_bg']         = self::color( $in['controls_bg'] ?? '', $d['controls_bg'] );
        $out['controls_bg_opacity'] = self::int_range( $in['controls_bg_opacity'] ?? null, 0, 100, $d['controls_bg_opacity'] );
        $out['menu_bg']             = self::color( $in['menu_bg'] ?? '', $d['menu_bg'] );
        $out['radius']              = self::int_range( $in['radius'] ?? null, 0, 32, $d['radius'] );
        $out['big_play']            = $flag( 'big_play' );

        $logo_id = absint( $in['logo_id'] ?? 0 );
        $out['logo_id']       = ( $logo_id && wp_attachment_is_image( $logo_id ) ) ? $logo_id : 0;
        $out['logo_position'] = self::choice( $in['logo_position'] ?? '', [ 'top-left', 'top-right', 'bottom-left', 'bottom-right' ], $d['logo_position'] );
        $out['logo_width']    = self::int_range( $in['logo_width'] ?? null, 24, 400, $d['logo_width'] );
        $out['logo_opacity']  = self::int_range( $in['logo_opacity'] ?? null, 10, 100, $d['logo_opacity'] );
        $out['logo_link']     = esc_url_raw( (string) ( $in['logo_link'] ?? '' ), [ 'http', 'https' ] );

        $controls_in = isset( $in['controls'] ) && is_array( $in['controls'] ) ? $in['controls'] : null;
        $out['controls'] = [];
        foreach ( self::control_keys() as $key ) {
            if ( null === $controls_in ) {
                $out['controls'][ $key ] = $from_form ? 0 : 1;
            } elseif ( $from_form ) {
                $out['controls'][ $key ] = empty( $controls_in[ $key ] ) ? 0 : 1;
            } else {
                $out['controls'][ $key ] = array_key_exists( $key, $controls_in ) ? ( empty( $controls_in[ $key ] ) ? 0 : 1 ) : 1;
            }
        }

        $speeds = isset( $in['speeds'] ) && is_array( $in['speeds'] ) ? array_map( 'strval', $in['speeds'] ) : ( $from_form ? [] : $d['speeds'] );
        $speeds = array_values( array_intersect( self::SPEEDS, $speeds ) );
        if ( ! in_array( '1', $speeds, true ) ) {
            // Normal speed must always be reachable.
            $speeds[] = '1';
            usort( $speeds, static function ( $a, $b ) { return (float) $a <=> (float) $b; } );
        }
        $out['speeds'] = $speeds;
        $default_speed = (string) ( $in['default_speed'] ?? $d['default_speed'] );
        $out['default_speed'] = in_array( $default_speed, $speeds, true ) ? $default_speed : '1';
        $out['keyboard'] = $flag( 'keyboard' );
        $out['remember'] = $flag( 'remember' );

        $out['captions_auto'] = $flag( 'captions_auto' );
        $out['caption_size']  = self::choice( $in['caption_size'] ?? '', [ 'small', 'medium', 'large', 'xlarge' ], $d['caption_size'] );
        $out['caption_bg']    = $flag( 'caption_bg' );

        $out['transcript_enabled'] = $flag( 'transcript_enabled' );
        $out['transcript_layout']  = self::choice( $in['transcript_layout'] ?? '', [ 'below', 'side' ], $d['transcript_layout'] );
        $out['transcript_open']    = $flag( 'transcript_open' );
        $out['transcript_height']  = self::int_range( $in['transcript_height'] ?? null, 160, 900, $d['transcript_height'] );

        $out['sticky_enabled']      = $flag( 'sticky_enabled' );
        $out['sticky_position']     = self::choice( $in['sticky_position'] ?? '', [ 'bottom-right', 'bottom-left', 'top-right', 'top-left' ], $d['sticky_position'] );
        $out['sticky_width']        = self::int_range( $in['sticky_width'] ?? null, 200, 640, $d['sticky_width'] );
        $out['sticky_offset']       = self::int_range( $in['sticky_offset'] ?? null, 0, 120, $d['sticky_offset'] );
        $out['sticky_only_playing'] = $flag( 'sticky_only_playing' );
        $out['sticky_mobile']       = self::choice( $in['sticky_mobile'] ?? '', [ 'off', 'same', 'bottom', 'top' ], $d['sticky_mobile'] );
        $out['sticky_breakpoint']   = self::int_range( $in['sticky_breakpoint'] ?? null, 320, 1200, $d['sticky_breakpoint'] );

        return $out;
    }

    // ------------------------------------------------------------------
    // Front-end output
    // ------------------------------------------------------------------

    private static function rgba( string $hex, int $opacity ): string
    {
        $hex = ltrim( $hex, '#' );
        if ( 3 === strlen( $hex ) ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $r = hexdec( substr( $hex, 0, 2 ) );
        $g = hexdec( substr( $hex, 2, 2 ) );
        $b = hexdec( substr( $hex, 4, 2 ) );
        return sprintf( 'rgba(%d,%d,%d,%s)', $r, $g, $b, rtrim( rtrim( number_format( $opacity / 100, 2, '.', '' ), '0' ), '.' ) ?: '0' );
    }

    /**
     * CSS custom properties for every player on the page. All values come
     * from sanitize() (hex colours and clamped integers), so they are safe
     * to print inside a <style> block.
     */
    public static function css_vars(): string
    {
        $s = self::get();
        $sizes = [ 'small' => '1rem', 'medium' => '1.25rem', 'large' => '1.6rem', 'xlarge' => '2rem' ];
        $vars = [
            '--vcp-primary'           => $s['primary_color'],
            '--vcp-accent'            => $s['accent_color'],
            '--vcp-bar-bg'            => self::rgba( $s['controls_bg'], (int) $s['controls_bg_opacity'] ),
            '--vcp-bar-solid'         => $s['controls_bg'],
            '--vcp-menu-bg'           => $s['menu_bg'],
            '--vcp-radius'            => (int) $s['radius'] . 'px',
            '--vcp-logo-width'        => (int) $s['logo_width'] . 'px',
            '--vcp-logo-opacity'      => (string) ( (int) $s['logo_opacity'] / 100 ),
            '--vcp-caption-size'      => $sizes[ $s['caption_size'] ],
            '--vcp-caption-bg'        => $s['caption_bg'] ? 'rgba(0,0,0,.75)' : 'transparent',
            '--vcp-caption-shadow'    => $s['caption_bg'] ? 'none' : '0 0 4px #000, 0 0 2px #000',
            '--vcp-transcript-height' => (int) $s['transcript_height'] . 'px',
            '--vcp-sticky-width'      => (int) $s['sticky_width'] . 'px',
            '--vcp-sticky-offset'     => (int) $s['sticky_offset'] . 'px',
        ];
        $css = '';
        foreach ( $vars as $name => $value ) {
            $css .= $name . ':' . $value . ';';
        }
        // Applied to the shell too so the transcript and mini-player inherit.
        return '.vcp-shell,.vc-player{' . $css . '}';
    }

    /**
     * Settings the JS player needs (no colours: those travel as CSS vars).
     */
    public static function client_config(): array
    {
        $s = self::get();
        $logo = null;
        if ( $s['logo_id'] ) {
            $src = wp_get_attachment_image_url( (int) $s['logo_id'], 'medium' );
            if ( $src ) {
                $logo = [
                    'url'      => esc_url_raw( $src ),
                    'position' => $s['logo_position'],
                    'link'     => $s['logo_link'],
                    'alt'      => (string) get_post_meta( (int) $s['logo_id'], '_wp_attachment_image_alt', true ),
                ];
            }
        }
        return [
            'controls'      => array_map( 'boolval', $s['controls'] ),
            'bigPlay'       => (bool) $s['big_play'],
            'speeds'        => array_map( 'floatval', $s['speeds'] ),
            'defaultSpeed'  => (float) $s['default_speed'],
            'keyboard'      => (bool) $s['keyboard'],
            'remember'      => (bool) $s['remember'],
            'captionsAuto'  => (bool) $s['captions_auto'],
            'logo'          => $logo,
            'transcript'    => [
                'enabled' => (bool) $s['transcript_enabled'],
                'layout'  => $s['transcript_layout'],
                'open'    => (bool) $s['transcript_open'],
            ],
            'sticky'        => [
                'enabled'     => (bool) $s['sticky_enabled'],
                'position'    => $s['sticky_position'],
                'onlyPlaying' => (bool) $s['sticky_only_playing'],
                'mobile'      => $s['sticky_mobile'],
                'breakpoint'  => (int) $s['sticky_breakpoint'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    public static function register(): void
    {
        register_setting(
            'vidcellar_player',
            self::OPTION,
            [
                'type'              => 'array',
                'sanitize_callback' => [ __CLASS__, 'sanitize' ],
                'default'           => self::defaults(),
                'show_in_rest'      => false,
            ]
        );
    }

    public static function menu(): void
    {
        add_submenu_page(
            'vidcellar',
            __( 'Player Appearance', 'vidcellar-lite' ),
            __( 'Player', 'vidcellar-lite' ),
            'manage_options',
            self::PAGE,
            [ __CLASS__, 'render_page' ]
        );
    }

    public static function admin_assets( string $hook ): void
    {
        if ( 'vidcellar_page_' . self::PAGE !== $hook ) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style( 'wp-color-picker' );
        wp_enqueue_style( 'vidcellar-player', VIDCELLAR_PLUGIN_URL . 'assets/css/player.css', [], VIDCELLAR_VERSION );
        wp_enqueue_style( 'vidcellar-admin-player', VIDCELLAR_PLUGIN_URL . 'assets/css/admin-player.css', [ 'vidcellar-player' ], VIDCELLAR_VERSION );
        wp_enqueue_script(
            'vidcellar-admin-player',
            VIDCELLAR_PLUGIN_URL . 'assets/js/admin-player-settings.js',
            [ 'jquery', 'wp-color-picker' ],
            VIDCELLAR_VERSION,
            true
        );
        wp_localize_script(
            'vidcellar-admin-player',
            'vidcellarPlayerAdmin',
            [
                'chooseLogo' => __( 'Choose a logo', 'vidcellar-lite' ),
                'useLogo'    => __( 'Use this logo', 'vidcellar-lite' ),
            ]
        );
    }

    /**
     * Small helpers so the form markup below stays readable.
     */
    private static function name( string $key, string $sub = '' ): string
    {
        return self::OPTION . '[' . $key . ']' . ( '' !== $sub ? '[' . $sub . ']' : '' );
    }

    private static function checkbox( string $key, int $value, string $label, string $sub = '' ): void
    {
        printf(
            '<label class="vcp-admin-check"><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
            esc_attr( self::name( $key, $sub ) ),
            checked( 1, $value, false ),
            esc_html( $label )
        );
    }

    private static function select( string $key, string $value, array $options, string $id = '' ): void
    {
        printf( '<select name="%s" id="%s">', esc_attr( self::name( $key ) ), esc_attr( $id ?: 'vcp-' . $key ) );
        foreach ( $options as $opt_value => $opt_label ) {
            printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $opt_value ), selected( $value, (string) $opt_value, false ), esc_html( $opt_label ) );
        }
        echo '</select>';
    }

    private static function number( string $key, int $value, int $min, int $max, string $unit = '' ): void
    {
        printf(
            '<input type="number" class="small-text" id="vcp-%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d" step="1"> %6$s',
            esc_attr( $key ),
            esc_attr( self::name( $key ) ),
            (int) $value,
            (int) $min,
            (int) $max,
            esc_html( $unit )
        );
    }

    private static function color_field( string $key, string $value ): void
    {
        printf(
            '<input type="text" class="vcp-color" id="vcp-%1$s" name="%2$s" value="%3$s" data-default-color="%4$s" data-var="%1$s">',
            esc_attr( $key ),
            esc_attr( self::name( $key ) ),
            esc_attr( $value ),
            esc_attr( self::defaults()[ $key ] )
        );
    }

    public static function render_page(): void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Forbidden', 'vidcellar-lite' ) );
        }
        $s = self::get();
        $logo_url = $s['logo_id'] ? (string) wp_get_attachment_image_url( (int) $s['logo_id'], 'medium' ) : '';
        $positions = [
            'top-left'     => __( 'Top left', 'vidcellar-lite' ),
            'top-right'    => __( 'Top right', 'vidcellar-lite' ),
            'bottom-left'  => __( 'Bottom left', 'vidcellar-lite' ),
            'bottom-right' => __( 'Bottom right', 'vidcellar-lite' ),
        ];
        ?>
        <div class="wrap vcp-admin">
            <h1><?php esc_html_e( 'Player Appearance', 'vidcellar-lite' ); ?></h1>
            <p class="description"><?php esc_html_e( 'These settings apply to every VidCellar player on the site: the Watch page, the [vidcellar_player] shortcode and the VidCellar Video block. Per-video subtitles, audio tracks and chapters are set under VidCellar → Captions & Chapters.', 'vidcellar-lite' ); ?></p>
            <?php settings_errors(); ?>

            <div class="vcp-admin-layout">
            <form method="post" action="options.php" class="vcp-admin-form">
                <?php settings_fields( 'vidcellar_player' ); ?>

                <nav class="nav-tab-wrapper vcp-admin-tabs" role="tablist">
                    <a href="#vcp-tab-look" class="nav-tab nav-tab-active" role="tab"><?php esc_html_e( 'Colors & logo', 'vidcellar-lite' ); ?></a>
                    <a href="#vcp-tab-controls" class="nav-tab" role="tab"><?php esc_html_e( 'Controls', 'vidcellar-lite' ); ?></a>
                    <a href="#vcp-tab-captions" class="nav-tab" role="tab"><?php esc_html_e( 'Captions & transcript', 'vidcellar-lite' ); ?></a>
                    <a href="#vcp-tab-sticky" class="nav-tab" role="tab"><?php esc_html_e( 'Mini-player', 'vidcellar-lite' ); ?></a>
                </nav>

                <section id="vcp-tab-look" class="vcp-admin-panel" role="tabpanel">
                    <table class="form-table" role="presentation">
                        <tr><th scope="row"><label for="vcp-primary_color"><?php esc_html_e( 'Primary color', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::color_field( 'primary_color', $s['primary_color'] ); ?><p class="description"><?php esc_html_e( 'Progress bar, selected menu items, focus rings and the big play button.', 'vidcellar-lite' ); ?></p></td></tr>
                        <tr><th scope="row"><label for="vcp-accent_color"><?php esc_html_e( 'Accent (icons & text)', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::color_field( 'accent_color', $s['accent_color'] ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-controls_bg"><?php esc_html_e( 'Control bar background', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::color_field( 'controls_bg', $s['controls_bg'] ); ?>
                                <p><label for="vcp-controls_bg_opacity"><?php esc_html_e( 'Opacity', 'vidcellar-lite' ); ?></label>
                                <input type="range" id="vcp-controls_bg_opacity" name="<?php echo esc_attr( self::name( 'controls_bg_opacity' ) ); ?>" min="0" max="100" value="<?php echo (int) $s['controls_bg_opacity']; ?>"> <output for="vcp-controls_bg_opacity"><?php echo (int) $s['controls_bg_opacity']; ?></output>%</p></td></tr>
                        <tr><th scope="row"><label for="vcp-menu_bg"><?php esc_html_e( 'Menu background', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::color_field( 'menu_bg', $s['menu_bg'] ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-radius"><?php esc_html_e( 'Corner radius', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::number( 'radius', (int) $s['radius'], 0, 32, 'px' ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Big play button', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'big_play', (int) $s['big_play'], __( 'Show the large centre play button while paused', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Logo / watermark', 'vidcellar-lite' ); ?></th>
                            <td>
                                <input type="hidden" id="vcp-logo_id" name="<?php echo esc_attr( self::name( 'logo_id' ) ); ?>" value="<?php echo (int) $s['logo_id']; ?>">
                                <div class="vcp-logo-preview"><?php if ( $logo_url ) : ?><img src="<?php echo esc_url( $logo_url ); ?>" alt=""><?php endif; ?></div>
                                <button type="button" class="button" id="vcp-logo-choose"><?php esc_html_e( 'Choose logo', 'vidcellar-lite' ); ?></button>
                                <button type="button" class="button-link-delete" id="vcp-logo-remove" <?php echo $logo_url ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove', 'vidcellar-lite' ); ?></button>
                                <p class="description"><?php esc_html_e( 'A transparent PNG or WebP works best. Shown over the video in the chosen corner, including in fullscreen and the mini-player.', 'vidcellar-lite' ); ?></p>
                            </td></tr>
                        <tr><th scope="row"><label for="vcp-logo_position"><?php esc_html_e( 'Logo position', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'logo_position', $s['logo_position'], $positions ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-logo_width"><?php esc_html_e( 'Logo width', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::number( 'logo_width', (int) $s['logo_width'], 24, 400, 'px' ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-logo_opacity"><?php esc_html_e( 'Logo opacity', 'vidcellar-lite' ); ?></label></th>
                            <td><input type="range" id="vcp-logo_opacity" name="<?php echo esc_attr( self::name( 'logo_opacity' ) ); ?>" min="10" max="100" value="<?php echo (int) $s['logo_opacity']; ?>"> <output for="vcp-logo_opacity"><?php echo (int) $s['logo_opacity']; ?></output>%</td></tr>
                        <tr><th scope="row"><label for="vcp-logo_link"><?php esc_html_e( 'Logo link (optional)', 'vidcellar-lite' ); ?></label></th>
                            <td><input type="url" class="regular-text" id="vcp-logo_link" name="<?php echo esc_attr( self::name( 'logo_link' ) ); ?>" value="<?php echo esc_attr( $s['logo_link'] ); ?>" placeholder="https://"></td></tr>
                    </table>
                </section>

                <section id="vcp-tab-controls" class="vcp-admin-panel" role="tabpanel" hidden>
                    <table class="form-table" role="presentation">
                        <tr><th scope="row"><?php esc_html_e( 'Visible controls', 'vidcellar-lite' ); ?></th>
                            <td><fieldset class="vcp-admin-grid">
                                <?php foreach ( self::control_labels() as $key => $label ) : ?>
                                    <?php self::checkbox( 'controls', (int) $s['controls'][ $key ], $label, $key ); ?>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description"><?php esc_html_e( 'Menus that have nothing to offer for a video (for example Quality on an MP4-only video, or Audio when there is one language) hide themselves automatically.', 'vidcellar-lite' ); ?></p></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Speed presets', 'vidcellar-lite' ); ?></th>
                            <td><fieldset class="vcp-admin-grid vcp-admin-grid--tight">
                                <?php foreach ( self::SPEEDS as $speed ) : ?>
                                    <label class="vcp-admin-check"><input type="checkbox" name="<?php echo esc_attr( self::name( 'speeds' ) ); ?>[]" value="<?php echo esc_attr( $speed ); ?>" <?php checked( in_array( $speed, $s['speeds'], true ) ); ?>> <?php echo esc_html( $speed . '×' ); ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description"><?php esc_html_e( '1× is always available.', 'vidcellar-lite' ); ?></p></td></tr>
                        <tr><th scope="row"><label for="vcp-default_speed"><?php esc_html_e( 'Default speed', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'default_speed', $s['default_speed'], array_combine( self::SPEEDS, array_map( static function ( $v ) { return $v . '×'; }, self::SPEEDS ) ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Keyboard', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'keyboard', (int) $s['keyboard'], __( 'Enable keyboard shortcuts when the player has focus (Space/K, ←/→, ↑/↓, M, F, C, T, I, < >)', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Viewer preferences', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'remember', (int) $s['remember'], __( 'Remember each viewer\'s volume, speed, subtitle language and theater mode in their browser', 'vidcellar-lite' ) ); ?></td></tr>
                    </table>
                </section>

                <section id="vcp-tab-captions" class="vcp-admin-panel" role="tabpanel" hidden>
                    <table class="form-table" role="presentation">
                        <tr><th scope="row"><?php esc_html_e( 'Subtitles', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'captions_auto', (int) $s['captions_auto'], __( 'Turn on the track marked "default" automatically', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-caption_size"><?php esc_html_e( 'Subtitle size', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'caption_size', $s['caption_size'], [ 'small' => __( 'Small', 'vidcellar-lite' ), 'medium' => __( 'Medium', 'vidcellar-lite' ), 'large' => __( 'Large', 'vidcellar-lite' ), 'xlarge' => __( 'Extra large', 'vidcellar-lite' ) ] ); ?>
                                <?php self::checkbox( 'caption_bg', (int) $s['caption_bg'], __( 'Dark box behind subtitle text', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><?php esc_html_e( 'Searchable transcript', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'transcript_enabled', (int) $s['transcript_enabled'], __( 'Show an interactive transcript built from the subtitle file', 'vidcellar-lite' ) ); ?><br>
                                <?php self::checkbox( 'transcript_open', (int) $s['transcript_open'], __( 'Open the transcript by default', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-transcript_layout"><?php esc_html_e( 'Transcript layout', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'transcript_layout', $s['transcript_layout'], [ 'below' => __( 'Below the video', 'vidcellar-lite' ), 'side' => __( 'Beside the video (wide screens)', 'vidcellar-lite' ) ] ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-transcript_height"><?php esc_html_e( 'Transcript height', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::number( 'transcript_height', (int) $s['transcript_height'], 160, 900, 'px' ); ?><p class="description"><?php esc_html_e( 'Used for the "below" layout. The side layout matches the video height.', 'vidcellar-lite' ); ?></p></td></tr>
                    </table>
                </section>

                <section id="vcp-tab-sticky" class="vcp-admin-panel" role="tabpanel" hidden>
                    <table class="form-table" role="presentation">
                        <tr><th scope="row"><?php esc_html_e( 'Sticky mini-player', 'vidcellar-lite' ); ?></th>
                            <td><?php self::checkbox( 'sticky_enabled', (int) $s['sticky_enabled'], __( 'Dock the player to a corner when it scrolls out of view', 'vidcellar-lite' ) ); ?><br>
                                <?php self::checkbox( 'sticky_only_playing', (int) $s['sticky_only_playing'], __( 'Only while the video is playing', 'vidcellar-lite' ) ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-sticky_position"><?php esc_html_e( 'Corner', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'sticky_position', $s['sticky_position'], $positions ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-sticky_width"><?php esc_html_e( 'Width', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::number( 'sticky_width', (int) $s['sticky_width'], 200, 640, 'px' ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-sticky_offset"><?php esc_html_e( 'Distance from edges', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::number( 'sticky_offset', (int) $s['sticky_offset'], 0, 120, 'px' ); ?></td></tr>
                        <tr><th scope="row"><label for="vcp-sticky_mobile"><?php esc_html_e( 'Small screens', 'vidcellar-lite' ); ?></label></th>
                            <td><?php self::select( 'sticky_mobile', $s['sticky_mobile'], [
                                'bottom' => __( 'Full-width bar at the bottom', 'vidcellar-lite' ),
                                'top'    => __( 'Full-width bar at the top', 'vidcellar-lite' ),
                                'same'   => __( 'Same corner as desktop', 'vidcellar-lite' ),
                                'off'    => __( 'Disable docking', 'vidcellar-lite' ),
                            ] ); ?>
                                <p><label for="vcp-sticky_breakpoint"><?php esc_html_e( 'Small screen means narrower than', 'vidcellar-lite' ); ?></label> <?php self::number( 'sticky_breakpoint', (int) $s['sticky_breakpoint'], 320, 1200, 'px' ); ?></p></td></tr>
                    </table>
                </section>

                <?php submit_button(); ?>
            </form>

            <aside class="vcp-admin-preview" aria-label="<?php esc_attr_e( 'Preview', 'vidcellar-lite' ); ?>">
                <h2><?php esc_html_e( 'Preview', 'vidcellar-lite' ); ?></h2>
                <div class="vc-player vcp vcp-preview vcp-controls-visible" style="aspect-ratio:16/9">
                    <div class="vcp-logo vcp-logo--<?php echo esc_attr( $s['logo_position'] ); ?>" <?php echo $logo_url ? '' : 'hidden'; ?>><img src="<?php echo esc_url( $logo_url ); ?>" alt=""></div>
                    <div class="vcp-captions"><span class="vcp-cue"><?php esc_html_e( 'Subtitles look like this.', 'vidcellar-lite' ); ?></span></div>
                    <div class="vcp-big-play" aria-hidden="true"><svg class="vcp-icon" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg></div>
                    <div class="vcp-bar">
                        <div class="vcp-scrubber"><div class="vcp-scrub-track"><div class="vcp-scrub-buffer" style="width:62%"></div><div class="vcp-scrub-fill" style="width:38%"></div><span class="vcp-marker" style="left:20%"></span><span class="vcp-marker" style="left:55%"></span></div><div class="vcp-scrub-thumb" style="left:38%"></div></div>
                        <div class="vcp-row"><span class="vcp-group vcp-group--left"><span class="vcp-btn"><svg class="vcp-icon" viewBox="0 0 24 24"><path d="M6 5h4v14H6zm8 0h4v14h-4z"/></svg></span><span class="vcp-btn"><svg class="vcp-icon" viewBox="0 0 24 24"><path d="M4 9v6h4l5 4V5L8 9H4zm12.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z"/></svg></span><span class="vcp-time">3:41 / 9:42</span><span class="vcp-chapter-label"><?php esc_html_e( 'Chapter 2', 'vidcellar-lite' ); ?></span></span><span class="vcp-spacer"></span><span class="vcp-group vcp-group--right"><span class="vcp-btn"><svg class="vcp-icon" viewBox="0 0 24 24"><path d="M19.4 13a7.5 7.5 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L15 3h-4l-.4 2.7c-.6.3-1.2.6-1.7 1l-2.5-1-2 3.5L6.6 11a7.5 7.5 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1c.5.4 1.1.7 1.7 1L11 21h4l.4-2.7c.6-.3 1.2-.6 1.7-1l2.5 1 2-3.5zM13 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z"/></svg></span><span class="vcp-btn"><svg class="vcp-icon" viewBox="0 0 24 24"><path d="M5 5h5v2H7v3H5zm9 0h5v5h-2V7h-3zM5 14h2v3h3v2H5zm12 3v-3h2v5h-5v-2z"/></svg></span></span></div>
                    </div>
                </div>
            </aside>
            </div>
        </div>
        <?php
    }
}
