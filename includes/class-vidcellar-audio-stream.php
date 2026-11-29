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
 * Protected delivery of alternate audio languages.
 *
 *   1. Files live in uploads/vidcellar-private/videos/audio/{video_id}/ —
 *      never in the Media Library, so there is no public file URL.
 *   2. Every request passes the `vidcellar_audio_access` filter (Lite: everyone,
 *      all videos are free; Pro: buyers / valid guest cookie only), checked on
 *      every byte-range request, not just the first.
 *   3. URLs carry an expiring HMAC token:
 *        ?vc_audio=12&vc_lang=es&vc_e=<expiry>&vc_t=<hmac>
 *      A copied link stops working after `vidcellar_audio_token_ttl` (6 h by
 *      default; Pro shortens it for paid videos), and — because of (2) — never
 *      works for someone without access, even before it expires.
 *
 * Refresh: ?vc_audio_url=12&vc_lang=es returns {"url","expires"} for a viewer
 * who still has access, so a long session can continue after expiry.
 *
 * As with any media a browser can play, this stops link sharing and direct
 * downloads; it cannot stop someone recording what their own computer plays.
 */
class VidCellar_Audio_Stream
{
    public static function init(): void
    {
        add_action('init', [__CLASS__, 'maybe_serve'], 1);
        add_action('vidcellar_video_deleted', [__CLASS__, 'purge_video'], 10, 1);
    }

    public static function token(int $videoId, string $lang, int $expires): string
    {
        return substr(hash_hmac('sha256', 'audio|' . $videoId . '|' . $lang . '|' . $expires, wp_salt('auth')), 0, 32);
    }

    /**
     * Signed URL for one audio language.
     *
     * @return array{url:string,expires:int,refresh:string}
     */
    public static function signed(int $videoId, string $lang): array
    {
        $ttl = max(60, (int) apply_filters('vidcellar_audio_token_ttl', 6 * HOUR_IN_SECONDS, $videoId));
        $expires = time() + $ttl;
        return [
            'url'     => add_query_arg(['vc_audio' => $videoId, 'vc_lang' => $lang, 'vc_e' => $expires, 'vc_t' => self::token($videoId, $lang, $expires)], home_url('/')),
            'expires' => $expires,
            'refresh' => add_query_arg(['vc_audio_url' => $videoId, 'vc_lang' => $lang], home_url('/')),
        ];
    }

    /** Relative path stored in player_tracks must stay inside this video's folder. */
    public static function valid_file(int $videoId, string $file): bool
    {
        return (bool) preg_match('#^audio/' . $videoId . '/[a-z0-9-]+\.(mp3|m4a|aac|ogg|oga|opus|wav|weba|webm|flac)$#', $file);
    }

    public static function path(int $videoId, string $file): string
    {
        if (! self::valid_file($videoId, $file)) {
            return '';
        }
        $path = trailingslashit(vidcellar_storage_dir()) . $file;
        $real = realpath($path);
        $root = realpath(vidcellar_audio_dir());
        if (! $real || ! $root || 0 !== strpos($real, trailingslashit($root)) || ! is_file($real)) {
            return '';
        }
        return $real;
    }

    private static function find_track(array $video, string $lang): ?array
    {
        $data = VidCellar_Player_Tracks::get($video);
        foreach ($data['audio'] as $row) {
            if ($row['lang'] === $lang && ! empty($row['file'])) {
                return $row;
            }
        }
        return null;
    }

    private static function allowed(int $videoId, array $video, string $lang): bool
    {
        /**
         * Gate alternate-audio playback. Lite allows everyone (all videos are
         * free); VidCellar Pro returns false for viewers without a purchase.
         *
         * @param bool   $allowed
         * @param int    $videoId
         * @param array  $video
         * @param string $lang
         */
        return (bool) apply_filters('vidcellar_audio_access', true, $videoId, $video, $lang);
    }

    public static function maybe_serve(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed-token media endpoints; read-only.
        if (isset($_GET['vc_audio_url'])) {
            self::serve_refresh(absint(wp_unslash($_GET['vc_audio_url'])), isset($_GET['vc_lang']) ? sanitize_text_field(wp_unslash($_GET['vc_lang'])) : '');
        }
        if (! isset($_GET['vc_audio'])) {
            return;
        }
        $videoId = absint(wp_unslash($_GET['vc_audio']));
        $lang    = isset($_GET['vc_lang']) ? sanitize_text_field(wp_unslash($_GET['vc_lang'])) : '';
        $expires = isset($_GET['vc_e']) ? absint(wp_unslash($_GET['vc_e'])) : 0;
        $token   = isset($_GET['vc_t']) ? sanitize_text_field(wp_unslash($_GET['vc_t'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        // Cheap checks first: token and expiry need no database query.
        if (! preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $lang)
            || $expires < time()
            || ! hash_equals(self::token($videoId, $lang, $expires), $token)) {
            self::fail(403, 'Expired or invalid audio link');
        }
        $video = vidcellar_get_video($videoId, false);
        if (! $video) {
            self::fail(404, 'Video not found');
        }
        if (! self::allowed($videoId, $video, $lang)) {
            self::fail(403, 'Access denied');
        }
        $track = self::find_track($video, $lang);
        $path = $track ? self::path($videoId, (string) $track['file']) : '';
        if ('' === $path) {
            self::fail(404, 'Audio track missing');
        }
        header('X-Robots-Tag: noindex, nofollow');
        // Never cache longer than the token lives.
        $maxAge = max(0, min(3600, $expires - time()));
        VidCellar_Stream::stream_file($path, (string) ($track['mime'] ?? '') ?: 'audio/mpeg', 'private, no-transform, max-age=' . $maxAge);
        exit;
    }

    private static function serve_refresh(int $videoId, string $lang): void
    {
        nocache_headers();
        $video = $videoId ? vidcellar_get_video($videoId, false) : null;
        if (! $video || ! preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $lang) || ! self::find_track($video, $lang)) {
            wp_send_json(['error' => 'not_found'], 404);
        }
        if (! self::allowed($videoId, $video, $lang)) {
            wp_send_json(['error' => 'access_denied'], 403);
        }
        $signed = self::signed($videoId, $lang);
        wp_send_json(['url' => $signed['url'], 'expires' => $signed['expires']], 200);
    }

    /** Remove a video's private audio when the video is deleted. */
    public static function purge_video($videoId): void
    {
        $dir = vidcellar_audio_video_dir((int) $videoId);
        if (! is_dir($dir)) {
            return;
        }
        foreach ((array) glob(trailingslashit($dir) . '*') as $file) {
            if (is_file($file)) {
                wp_delete_file($file);
            }
        }
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        (new WP_Filesystem_Direct(false))->rmdir($dir);
    }

    private static function fail(int $code, string $message): void
    {
        status_header($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo esc_html($message);
        exit;
    }
}
