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

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

/**
 * Serves locally generated HLS from private storage.
 *
 * Query form (works on every server):
 *   ?vc_hls=12&vc_tk=TOKEN                       master playlist
 *   ?vc_hls=12&vc_r=720p&vc_tk=TOKEN             rendition playlist
 *   ?vc_hls=12&vc_r=720p&vc_f=seg_00001.m4s&…    init / media segment
 *
 * Clean form (setting "Clean stream URLs"; routed by WordPress' own front
 * controller, optionally short-circuited by the generated server rules):
 *   /vcstream/12/master.m3u8?vc_tk=…
 *   /vcstream/12/720p/index.m3u8?vc_tk=…
 *   /vcstream/12/720p/seg_00001.m4s?vc_tk=…
 *   /vcstream/key/12/720p?vc_tk=…               AES-128 key (also REST)
 *
 * Every request: CORS preflight → signed token (one HMAC, no DB) → Origin /
 * Referer allow-list → strict file whitelist. The master additionally runs
 * the viewer access check. Encrypted renditions get their EXT-X-KEY URI
 * rewritten to the token-bearing key endpoint.
 *
 * With "Require signed links" off, the 1.2 behaviour is kept for cached
 * pages: an unsigned master (?vc_hls=12) is access-checked by cookie and
 * hands out vc_e/vc_t-signed child URLs.
 */
class VidCellar_HLS_Stream
{
    public static function init(): void
    {
        add_action('init', [__CLASS__, 'maybe_serve'], 1);
    }

    /** Legacy (1.2–2.1) child token: video + expiry, keyed with the auth salt. */
    public static function token(int $videoId, int $expires): string
    {
        return substr(hash_hmac('sha256', 'hls|' . $videoId . '|' . $expires, wp_salt('auth')), 0, 32);
    }

    public static function maybe_serve(): void
    {
        $req = self::parse_request();
        if (! $req) {
            return;
        }
        VidCellar_Security::maybe_preflight();

        if ('key' === $req['type']) {
            VidCellar_Security::serve_key($req['video'], $req['label'], $req['tk']);
        }

        $videoId = $req['video'];
        $label = $req['label'];
        $file = $req['file'];

        // Signed-token mode (2.2): every request carries vc_tk.
        $claims = null;
        if ('' !== $req['tk']) {
            $claims = VidCellar_Security::verify_token($req['tk'], $videoId);
            if (is_wp_error($claims)) {
                VidCellar_Security::deny($claims);
            }
        } elseif (VidCellar_Security::tokens_required()) {
            VidCellar_Security::deny(new WP_Error('vc_token_missing', 'A signed stream link is required.', ['status' => 403]));
        }

        $origin = VidCellar_Security::check_origin();
        if (is_wp_error($origin)) {
            VidCellar_Security::deny($origin);
        }

        if ('' === $label) {
            self::serve_master($videoId, $req['tk'], ! empty($req['clean']));
        }

        // Legacy child URLs (signed-links off): vc_e/vc_t.
        if (null === $claims) {
            if ($req['e'] < time() || ! hash_equals(self::token($videoId, $req['e']), $req['t'])) {
                self::fail(403, 'Expired or invalid stream token');
            }
        }

        // Strict whitelists: a crafted label/file can never leave the folder.
        if (! preg_match('/^\d{3,4}p$/', $label)) {
            self::fail(404, 'Unknown rendition');
        }
        $dir = trailingslashit(vidcellar_hls_video_dir($videoId)) . $label;

        if ('' === $file) {
            self::serve_rendition($videoId, $label, $dir, $req, ! empty($req['clean']));
        }
        if (! preg_match('/^(init\.mp4|seg_\d{5}\.m4s)$/', $file)) {
            self::fail(404, 'Unknown segment');
        }
        $path = $dir . '/' . $file;
        if (! is_file($path)) {
            self::fail(404, 'Segment missing');
        }
        self::send_file($path, $videoId, $label, $file);
    }

    /**
     * Recognise an HLS request in either URL form.
     *
     * @return array{type:string,video:int,label:string,file:string,tk:string,e:int,t:string,clean:bool}|null
     */
    private static function parse_request(): ?array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed-token media endpoint; no state change.
        $tk = isset($_GET[VidCellar_Security::PARAM]) ? preg_replace('/[^A-Za-z0-9._-]/', '', sanitize_text_field(wp_unslash($_GET[VidCellar_Security::PARAM]))) : '';
        $base = ['tk' => (string) $tk, 'e' => 0, 't' => '', 'label' => '', 'file' => '', 'clean' => false];

        if (isset($_GET['vc_hls'])) {
            return array_merge($base, [
                'type'  => 'media',
                'video' => absint(wp_unslash($_GET['vc_hls'])),
                'label' => isset($_GET['vc_r']) ? sanitize_text_field(wp_unslash($_GET['vc_r'])) : '',
                'file'  => isset($_GET['vc_f']) ? sanitize_file_name(wp_unslash($_GET['vc_f'])) : '',
                'e'     => isset($_GET['vc_e']) ? absint(wp_unslash($_GET['vc_e'])) : 0,
                't'     => isset($_GET['vc_t']) ? sanitize_text_field(wp_unslash($_GET['vc_t'])) : '',
            ]);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only matched against strict patterns below.
        $clean = VidCellar_Security::clean_base();
        if ('' === $uri || false === strpos($uri, '/' . $clean . '/')) {
            return null;
        }
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $homePath = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ('' !== $homePath && 0 === strpos($path, $homePath)) {
            $path = substr($path, strlen($homePath));
        }
        $q = '#^/' . preg_quote($clean, '#') . '/';
        if (preg_match($q . 'key/(\d+)/(\d{3,4}p)/?$#', $path, $m)) {
            return array_merge($base, ['type' => 'key', 'video' => (int) $m[1], 'label' => $m[2], 'clean' => true]);
        }
        if (preg_match($q . '(\d+)/master\.m3u8$#', $path, $m)) {
            return array_merge($base, ['type' => 'media', 'video' => (int) $m[1], 'clean' => true]);
        }
        if (preg_match($q . '(\d+)/(\d{3,4}p)/index\.m3u8$#', $path, $m)) {
            return array_merge($base, ['type' => 'media', 'video' => (int) $m[1], 'label' => $m[2], 'clean' => true]);
        }
        if (preg_match($q . '(\d+)/(\d{3,4}p)/(init\.mp4|seg_\d{5}\.m4s)$#', $path, $m)) {
            return array_merge($base, ['type' => 'media', 'video' => (int) $m[1], 'label' => $m[2], 'file' => $m[3], 'clean' => true]);
        }
        return null;
    }

    private static function serve_master(int $videoId, string $tk, bool $clean): void
    {
        $video = vidcellar_get_video($videoId, false);
        if (! $video || 'ready' !== ($video['abr_status'] ?? '') || 'local' !== ($video['abr_provider'] ?? 'local')) {
            self::fail(404, 'Adaptive stream not available');
        }

        if ('' === $tk) {
            // Legacy unsigned master: decide access by the viewer's cookies.
            if (! apply_filters('vidcellar_hls_access', true, $videoId, $video)) {
                self::fail(403, 'Access denied');
            }
        }

        $masterPath = trailingslashit(vidcellar_storage_dir()) . ltrim((string) $video['abr_manifest'], '/');
        $real = realpath($masterPath);
        $root = realpath(vidcellar_hls_dir());
        if (! $real || ! $root || 0 !== strpos($real, $root) || ! is_file($real)) {
            self::fail(404, 'Master playlist missing');
        }

        $legacy = [];
        if ('' === $tk) {
            $ttl = max(300, (int) apply_filters('vidcellar_hls_token_ttl', 12 * HOUR_IN_SECONDS, $videoId));
            $expires = time() + $ttl;
            $legacy = ['vc_e' => $expires, 'vc_t' => self::token($videoId, $expires)];
        }

        // Preserve the route form selected by the primary URL. This matters
        // when the client is retrying through /vcstream/ after a proxy stalls
        // the root-query media route.
        $useClean = $clean && '' !== $tk;
        $lines = preg_split('/\r?\n/', (string) file_get_contents($real));
        foreach ($lines as $i => $line) {
            if ('' === $line || '#' === $line[0]) {
                continue;
            }
            // "720p/index.m3u8" → signed rendition URL.
            $label = preg_replace('/[^0-9p]/', '', (string) strtok($line, '/'));
            $lines[$i] = '' !== $tk
                ? VidCellar_Security::rendition_url($videoId, $label, $tk, $useClean)
                : add_query_arg(array_merge(['vc_hls' => $videoId, 'vc_r' => $label], $legacy), home_url('/'));
        }

        // One view per playback session (same rule as the MP4 endpoint).
        vidcellar_record_view($videoId);
        self::send_playlist(implode("\n", $lines), 'private, no-store');
    }

    private static function serve_rendition(int $videoId, string $label, string $dir, array $req, bool $clean): void
    {
        $playlist = $dir . '/index.m3u8';
        if (! is_file($playlist)) {
            self::fail(404, 'Rendition missing');
        }
        $tk = $req['tk'];
        $expires = '' !== $tk ? (int) explode('.', $tk)[1] : (int) $req['e'];
        $useClean = $clean && '' !== $tk;
        $build = static function (string $file) use ($videoId, $label, $tk, $req, $expires, $useClean): string {
            $local = '' !== $tk
                ? VidCellar_Security::segment_url($videoId, $label, $file, $tk, $useClean)
                : add_query_arg(['vc_hls' => $videoId, 'vc_r' => $label, 'vc_f' => $file, 'vc_e' => $req['e'], 'vc_t' => $req['t']], home_url('/'));
            return self::segment_url($local, $videoId, $label, $file, $expires);
        };

        $lines = preg_split('/\r?\n/', (string) file_get_contents($playlist));
        foreach ($lines as $i => $line) {
            if (0 === strpos($line, '#EXT-X-MAP:')) {
                $lines[$i] = preg_replace_callback('/URI="([^"]+)"/', static function ($m) use ($build) {
                    return 'URI="' . $build(basename($m[1])) . '"';
                }, $line);
                continue;
            }
            if (0 === strpos($line, '#EXT-X-KEY:')) {
                if ('' === $tk) {
                    // Keys are only ever issued against a signed token.
                    self::fail(403, 'This stream requires a signed link.');
                }
                $keyUrl = VidCellar_Security::key_url($videoId, $label, $tk, $useClean);
                $lines[$i] = preg_replace('/URI="[^"]*"/', 'URI="' . $keyUrl . '"', $line);
                continue;
            }
            if ('' === $line || '#' === $line[0]) {
                continue;
            }
            $lines[$i] = $build(basename($line));
        }
        // Signed URLs are inside; never let a shared cache keep this.
        self::send_playlist(implode("\n", $lines), 'private, no-store');
    }

    /**
     * URL for one init/media segment. By default it points back at this
     * endpoint; a storage add-on (VidCellar Pro offload) can return a signed
     * CDN/object-storage URL instead, so the heavy bytes never touch the
     * WordPress server. Return a URL that expires no later than $expires.
     */
    private static function segment_url(string $local, int $videoId, string $label, string $file, int $expires): string
    {
        $url = (string) apply_filters('vidcellar_hls_segment_url', $local, $videoId, $label, $file, $expires);
        return '' !== $url ? $url : $local;
    }

    /**
     * Stream a segment. After validation the bytes can be handed to the web
     * server (X-Accel-Redirect / X-Sendfile / X-LiteSpeed-Location) so PHP is
     * released immediately; see the generated server rules.
     */
    private static function send_file(string $path, int $videoId, string $label, string $file): void
    {
        $accel = (string) VidCellar_Security::get('accel');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        VidCellar_Security::send_cors_headers();
        if ('off' !== $accel) {
            $rel = 'hls/' . $videoId . '/' . $label . '/' . $file;
            header('Content-Type: video/mp4');
            header('Cache-Control: private, max-age=86400');
            if ('nginx' === $accel) {
                header('X-Accel-Redirect: ' . VidCellar_Security::get('accel_prefix') . $rel);
                exit;
            }
            if ('litespeed' === $accel) {
                header('X-LiteSpeed-Location: ' . VidCellar_Security::get('accel_prefix') . $rel);
                exit;
            }
            if ('apache' === $accel) {
                header('X-Sendfile: ' . $path);
                exit;
            }
        }
        VidCellar_Stream::stream_file($path, 'video/mp4', 'private, max-age=86400');
        exit;
    }

    private static function send_playlist(string $body, string $cache): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header(200);
        VidCellar_Security::send_cors_headers();
        header('Content-Type: application/vnd.apple.mpegurl');
        header('Cache-Control: ' . $cache);
        header('Content-Length: ' . strlen($body));
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HLS playlist (text media manifest), not HTML. URLs are built from validated integers/whitelisted names.
        exit;
    }

    private static function fail(int $code, string $message): void
    {
        status_header($code);
        VidCellar_Security::send_cors_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo esc_html($message);
        exit;
    }
}

// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
