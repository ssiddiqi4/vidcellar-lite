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
 * Facade player: a poster image + play button that costs one image request.
 *
 * Nothing heavy is in the initial HTML: no <video> element (so no media
 * metadata/byte-range requests), no hls.js, no control markup. On click,
 * assets/js/vidcellar-player.js builds the 2.0 player (custom controls,
 * chapters, subtitles, audio languages, transcript, mini-player), picks the
 * best source (native HLS → hls.js → MP4) and starts playback.
 *
 * Used by the Watch page, the [vidcellar_player] shortcode and the
 * "VidCellar Video" block (blocks/video).
 */
class VidCellar_Player
{
    /** Number of facades rendered in this request (first one is LCP-eligible). */
    private static $count = 0;

    public static function init(): void
    {
        add_shortcode('vidcellar_player', [__CLASS__, 'shortcode']);
        add_action('init', [__CLASS__, 'register_block'], 20);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    // ------------------------------------------------------------------
    // Entry points
    // ------------------------------------------------------------------

    /**
     * [vidcellar_player id="12" title="yes" loading="auto|eager|lazy"
     *                   sticky="default|yes|no" transcript="default|yes|no|open"]
     */
    public static function shortcode($atts): string
    {
        $atts = shortcode_atts(
            ['id' => 0, 'title' => 'no', 'loading' => 'auto', 'sticky' => 'default', 'transcript' => 'default'],
            is_array($atts) ? $atts : [],
            'vidcellar_player'
        );
        $video = vidcellar_get_video(absint($atts['id']), false);
        if (! $video) {
            return current_user_can('edit_posts') ? '<p class="vc-player-missing">VidCellar: video not found.</p>' : '';
        }
        vidcellar_enqueue_frontend_assets();
        $out = '';
        if (in_array(strtolower((string) $atts['title']), ['yes', '1', 'true'], true)) {
            $out .= '<h3 class="vc-player-title">' . esc_html($video['title']) . '</h3>';
        }
        return $out . self::render($video, [
            'loading'    => sanitize_key((string) $atts['loading']),
            'sticky'     => self::tristate((string) $atts['sticky']),
            'transcript' => strtolower((string) $atts['transcript']),
        ]);
    }

    /** "yes"/"no"/"default" → true/false/null. */
    private static function tristate(string $value)
    {
        $value = strtolower(trim($value));
        if (in_array($value, ['yes', '1', 'true', 'on'], true)) {
            return true;
        }
        if (in_array($value, ['no', '0', 'false', 'off'], true)) {
            return false;
        }
        return null;
    }

    public static function register_block(): void
    {
        if (! function_exists('register_block_type')) {
            return;
        }
        // The block.json "style" handle must exist before registration so
        // block themes print it in <head> (no late-loaded CSS → no CLS).
        vidcellar_register_frontend_assets();
        register_block_type(VIDCELLAR_PLUGIN_DIR . 'blocks/video', [
            'render_callback' => [__CLASS__, 'render_block'],
        ]);
    }

    public static function render_block(array $attributes): string
    {
        return self::shortcode([
            'id'         => absint($attributes['videoId'] ?? 0),
            'title'      => ! empty($attributes['showTitle']) ? 'yes' : 'no',
            'loading'    => sanitize_key((string) ($attributes['loading'] ?? 'auto')),
            'sticky'     => sanitize_key((string) ($attributes['sticky'] ?? 'default')),
            'transcript' => sanitize_key((string) ($attributes['transcript'] ?? 'default')),
        ]);
    }

    /**
     * Lightweight list for the block editor's video picker.
     */
    public static function register_routes(): void
    {
        register_rest_route('vidcellar/v1', '/videos', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_videos'],
            'permission_callback' => static function () { return current_user_can('edit_posts'); },
            'args'                => ['search' => ['type' => 'string', 'required' => false]],
        ]);
    }

    public static function rest_videos(WP_REST_Request $request): WP_REST_Response
    {
        $search = sanitize_text_field((string) $request->get_param('search'));
        $result = vidcellar_list_videos($search, '', 1, 100);
        $items = [];
        foreach ($result['videos'] as $v) {
            $items[] = ['id' => (int) $v['id'], 'title' => (string) $v['title']];
        }
        return new WP_REST_Response($items, 200);
    }

    // ------------------------------------------------------------------
    // Markup
    // ------------------------------------------------------------------

    /**
     * Loading strategy for the poster:
     *  - "eager": in the HTML src with fetchpriority=high (likely LCP).
     *  - "lazy":  data-src, loaded by IntersectionObserver ~300px before view.
     *  - "auto":  first player on the page is eager, the rest lazy.
     */
    private static function poster_attrs(string $loading): array
    {
        self::$count++;
        $eager = 'eager' === $loading || ('auto' === $loading && 1 === self::$count);
        return $eager
            ? ['eager' => true, 'loading' => 'eager', 'fetchpriority' => 'high']
            : ['eager' => false, 'loading' => 'lazy', 'fetchpriority' => 'low'];
    }

    /**
     * Player markup (2.0).
     *
     *   <div class="vcp-shell" data-vcp-shell data-vcp-config="{…}">
     *     <div class="vcp-main">
     *       <div class="vcp-stage">            ← keeps its height when the player docks
     *         <div class="vc-player vcp …" data-vc-facade>
     *           <button class="vc-facade">poster + play</button>
     *           <noscript><video controls …></noscript>
     *         </div>
     *       </div>
     *       <div class="vcp-below"><button class="vcp-transcript-toggle">…</div>
     *     </div>
     *     <aside class="vcp-transcript" hidden></aside>
     *   </div>
     *
     * The controls are built by assets/js/vidcellar-player.js on first click,
     * so the page still costs one poster image until the visitor presses play.
     *
     * @param array $video Video row.
     * @param array $args  loading, ads, ad_interval, sticky (bool|null),
     *                     transcript ('default'|'yes'|'no'|'open'), mp4, hls,
     *                     tracks (false to skip), label, class.
     */
    public static function render(array $video, array $args = []): string
    {
        vidcellar_enqueue_player_assets();

        // 2.2 content protection. A library video (not a trailer, which
        // passes its own public 'mp4') is checked against add-on access rules
        // first (VidCellar Pro): a viewer without access gets the locked card, and
        // the markup then contains no stream URL at all.
        $isLibraryVideo = ! array_key_exists('mp4', $args);
        if ($isLibraryVideo && empty($args['skip_access'])) {
            $decision = VidCellar_Security::authorize($video);
            if (! $decision['allowed']) {
                return VidCellar_Security::render_locked($video, $decision);
            }
        }
        // Signed-session playback: no URL is printed into the (cacheable)
        // page. The player asks /stream/session on click and receives
        // short-lived signed URLs plus the viewer's watermark identity.
        $secure = $isLibraryVideo && VidCellar_Security::needs_session($video) && (! isset($args['secure']) || false !== $args['secure']);

        $videoId = (int) $video['id'];
        $title = (string) $video['title'];
        $label = isset($args['label']) ? (string) $args['label'] : $title;
        $poster = ! empty($video['thumbnail']) ? vidcellar_thumbnail_url((string) $video['thumbnail']) : '';
        $p = self::poster_attrs((string) ($args['loading'] ?? 'auto'));
        $hls = $secure ? '' : (array_key_exists('hls', $args) ? (string) $args['hls'] : vidcellar_hls_url($video));
        $mp4 = $secure ? '' : (array_key_exists('mp4', $args) ? (string) $args['mp4'] : vidcellar_stream_url($videoId));
        $settings = VidCellar_Player_Settings::get();

        $tracks = (isset($args['tracks']) && false === $args['tracks'])
            ? ['chapters' => [], 'chaptersUrl' => '', 'subtitles' => [], 'audio' => [], 'originalAudioLabel' => '']
            : VidCellar_Player_Tracks::client_data($video);

        // Transcript: global setting, per-player override, and it needs subtitles.
        $tr_arg = strtolower((string) ($args['transcript'] ?? 'default'));
        $tr_on = in_array($tr_arg, ['yes', 'open', '1', 'true', 'on'], true)
            || (! in_array($tr_arg, ['no', '0', 'false', 'off'], true) && $settings['transcript_enabled'] && $settings['controls']['transcript']);
        $has_transcript = $tr_on && ! empty($tracks['subtitles']);
        $tr_open = $has_transcript && ('open' === $tr_arg || ('default' === $tr_arg && $settings['transcript_open']));

        $ads = isset($args['ads']) && is_array($args['ads']) ? array_values($args['ads']) : [];
        $conf = [
            'id'             => $videoId,
            'title'          => $label,
            'mp4'            => esc_url_raw($mp4),
            'hls'            => esc_url_raw($hls),
            'poster'         => $poster ? esc_url_raw($poster) : '',
            'duration'       => (int) ($video['duration_seconds'] ?? 0),
            'tracks'         => $tracks,
            'ads'            => $ads,
            'adInterval'     => (int) ($args['ad_interval'] ?? 0),
            'sticky'         => isset($args['sticky']) && is_bool($args['sticky']) ? $args['sticky'] : null,
            'transcriptOpen' => $tr_open,
        ];
        if ($secure) {
            $conf['secure'] = [
                'session'  => esc_url_raw(rest_url(VidCellar_Security::NS . '/stream/session')),
                'nonce'    => wp_create_nonce('wp_rest'),
                'nonceUrl' => esc_url_raw(admin_url('admin-ajax.php?action=rest-nonce')),
                'param'    => VidCellar_Security::PARAM,
            ];
        }
        /**
         * Filter the per-player configuration passed to the JS player.
         *
         * @param array $conf  Player configuration.
         * @param array $video Video row.
         * @param array $args  render() arguments.
         */
        $conf = (array) apply_filters('vidcellar_player_config', $conf, $video, $args);

        $shell_classes = ['vcp-shell', 'vcp-shell--transcript-' . $settings['transcript_layout']];
        if (! empty($args['class'])) {
            $shell_classes[] = sanitize_html_class((string) $args['class']);
        }

        ob_start(); ?>
        <div class="<?php echo esc_attr(implode(' ', $shell_classes)); ?>" data-vcp-shell data-vcp-config="<?php echo esc_attr((string) wp_json_encode($conf)); ?>">
            <div class="vcp-main">
                <div class="vcp-stage">
                    <div class="vc-player vc-player--facade" data-vc-facade="1" data-video-id="<?php echo (int) $videoId; ?>" style="aspect-ratio:16/9">
                        <?php echo self::facade_button($label, $poster, $p); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside facade_button(). ?>
                        <?php if ($secure) : ?>
                        <noscript><p class="vc-noscript"><?php esc_html_e('Please enable JavaScript to watch this protected video.', 'vidcellar-lite'); ?></p></noscript>
                        <?php else : ?>
                        <noscript><video class="vc-video-element" controls playsinline preload="none" src="<?php echo esc_url($mp4); ?>"<?php echo $poster ? ' poster="' . esc_url($poster) . '"' : ''; ?>><?php
                        foreach ($tracks['subtitles'] as $t) {
                            printf('<track kind="%s" label="%s" srclang="%s" src="%s"%s>', esc_attr($t['kind']), esc_attr($t['label']), esc_attr($t['lang']), esc_url($t['src']), ! empty($t['default']) ? ' default' : '');
                        }
                        ?></video></noscript>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($has_transcript) : ?>
                    <div class="vcp-below">
                        <button type="button" class="vcp-transcript-toggle"><svg class="vcp-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 6h16v2H4zm0 5h16v2H4zm0 5h10v2H4z"/></svg><?php esc_html_e('Transcript', 'vidcellar-lite'); ?></button>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($has_transcript) : ?>
                <aside class="vcp-transcript" hidden aria-label="<?php esc_attr_e('Transcript', 'vidcellar-lite'); ?>"></aside>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Trailers are public Media Library files. Since 2.2 they open in a
     * modal pop-up: the page shows a compact "Watch trailer" button, and the
     * same white-label player (MP4 only, no docking or transcript) plays
     * inside an accessible <dialog>. Closing it stops playback.
     */
    public static function render_trailer(array $video, string $trailerUrl): string
    {
        $player = self::render($video, [
            'mp4'        => $trailerUrl,
            'hls'        => '',
            'tracks'     => false,
            'sticky'     => false,
            'transcript' => 'no',
            'loading'    => 'lazy',
            'label'      => 'Trailer: ' . (string) $video['title'],
            'class'      => 'vcp-shell--trailer',
        ]);
        $poster = ! empty($video['thumbnail']) ? vidcellar_thumbnail_url((string) $video['thumbnail']) : '';
        $id = 'vc-trailer-' . (int) $video['id'] . '-' . wp_rand(1000, 9999);
        $title = sprintf(/* translators: %s: video title */ __('Trailer: %s', 'vidcellar-lite'), (string) $video['title']);

        ob_start(); ?>
        <div class="vc-trailer" data-vc-trailer>
            <button type="button" class="vc-trailer-open" data-vc-trailer-open="<?php echo esc_attr($id); ?>" aria-haspopup="dialog" aria-controls="<?php echo esc_attr($id); ?>">
                <?php if ('' !== $poster) : ?>
                    <img class="vc-trailer-open__thumb" src="<?php echo esc_url($poster); ?>" alt="" width="96" height="54" loading="lazy" decoding="async">
                <?php endif; ?>
                <span class="vc-trailer-open__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" focusable="false"><path fill="currentColor" d="M8 5v14l11-7z"/></svg></span>
                <span class="vc-trailer-open__label"><?php esc_html_e('Watch trailer', 'vidcellar-lite'); ?></span>
            </button>
            <dialog class="vc-trailer-modal" id="<?php echo esc_attr($id); ?>" aria-label="<?php echo esc_attr($title); ?>">
                <div class="vc-trailer-modal__inner">
                    <div class="vc-trailer-modal__head">
                        <span class="vc-trailer-modal__title"><?php echo esc_html($title); ?></span>
                        <button type="button" class="vc-trailer-modal__close" data-vc-trailer-close aria-label="<?php esc_attr_e('Close trailer', 'vidcellar-lite'); ?>"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg></button>
                    </div>
                    <?php echo $player; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside render(). ?>
                </div>
            </dialog>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function facade_button(string $title, string $poster, array $p): string
    {
        $img = '';
        if ('' !== $poster) {
            // width/height reserve a 16:9 box before the image arrives (no CLS).
            $src = $p['eager']
                ? 'src="' . esc_url($poster) . '"'
                : 'src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" data-src="' . esc_url($poster) . '"';
            $img = '<img class="vc-facade-poster" ' . $src . ' alt="" width="1280" height="720" decoding="async" loading="' . esc_attr($p['loading']) . '" fetchpriority="' . esc_attr($p['fetchpriority']) . '">';
        }
        return '<button type="button" class="vc-facade' . ('' === $poster ? ' vc-facade--noposter' : '') . '" aria-label="' . esc_attr('Play video: ' . $title) . '">'
            . $img
            . '<span class="vc-facade-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="32" height="32" focusable="false"><path d="M8 5v14l11-7z"/></svg></span>'
            . '</button>';
    }
}
