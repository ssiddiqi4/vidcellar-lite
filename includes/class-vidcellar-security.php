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

// The sessions log is a plugin-owned table with no WordPress content API.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Content protection core (2.2.0).
 *
 * One class answers the three questions every protected media request asks:
 *
 *  1. Is the URL genuine and fresh?   → short-lived HMAC stream tokens
 *  2. Is it being used where it may?  → HTTP Referer / Origin allow-list, CORS
 *  3. May this viewer watch it?        → add-on filters. Lite itself has no
 *                                        login, membership or payment gating;
 *                                        VidCellar Pro adds them through
 *                                        `vidcellar_viewer_decision` and
 *                                        `vidcellar_hls_access`.
 *
 * Stream token (URL parameter `vc_tk`, ~60 characters, URL-safe):
 *
 *     {video}.{expires}.{user}.{bind}.{sig}
 *     sig  = base64url( HMAC-SHA256( secret, "vc2|video|expires|user|bind" )[0..16] )
 *     bind = "0", or a 10-hex-digit HMAC of the viewer's network (/24 IPv4,
 *            /64 IPv6) when "Bind links to the viewer's network" is on.
 *
 * Validation is one HMAC and no database query, so the hundreds of segment
 * requests of a long film stay cheap. The secret is a dedicated option (not
 * the WordPress salts), so an administrator can revoke every link in
 * circulation without logging anyone out.
 *
 * Tokens are minted only by POST /wp-json/vidcellar/v1/stream/session, after
 * the full access check. The player refreshes them at half-life, which also
 * re-runs the access check: access an add-on revokes stops playback within one
 * token lifetime.
 *
 * Honest limitation: this is strong *access control* (no link sharing, no
 * hotlinking, no plain downloads, encrypted segments, traceable watermark).
 * It is not studio DRM (Widevine/FairPlay/PlayReady): a determined user can
 * still record what their own screen shows. The forensic watermark exists to
 * make such recordings traceable.
 */
class VidCellar_Security
{
    public const OPTION         = 'vidcellar_security_settings';
    public const SECRET_OPTION  = 'vidcellar_stream_secret';
    public const PARAM          = 'vc_tk';
    public const NS             = 'vidcellar/v1';
    public const SESSION_CLEANUP_HOOK = 'vidcellar_sessions_cleanup';

    /** @var array|null */
    private static $settings = null;

    public static function init(): void
    {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
        add_action(self::SESSION_CLEANUP_HOOK, [__CLASS__, 'cleanup_sessions']);
        if (! wp_next_scheduled(self::SESSION_CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::SESSION_CLEANUP_HOOK);
        }
        // Lite's own media gates (Pro adds its purchase checks at priority 10).
        add_filter('vidcellar_hls_access', [__CLASS__, 'filter_media_access'], 5, 3);
        add_filter('vidcellar_audio_access', [__CLASS__, 'filter_media_access'], 5, 3);
        add_filter('vidcellar_hls_token_ttl', [__CLASS__, 'filter_ttl'], 1, 2);
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public static function defaults(): array
    {
        return [
            // Encrypted HLS
            'hls_encryption'           => 1,
            'block_mp4_when_encrypted' => 1,
            // Signed links
            'require_token'            => 1,
            'token_ttl'                => 600,
            'bind_ip'                  => 0,
            'ip_header'                => '',
            // Anti-hotlinking
            'referrer_check'           => 1,
            'allow_empty_referrer'     => 1,
            'allowed_domains'          => '',
            'session_rate_limit'       => 120,
            // Delivery
            'clean_urls'               => 0,
            'accel'                    => 'off',
            'accel_prefix'             => '/vc-protected/',
            // Watermark
            'watermark_mode'           => 'protected',
            'wm_fields'                => [ 'email', 'username', 'ip', 'time', 'code' ],
            'wm_interval_min'          => 5,
            'wm_interval_max'          => 10,
            'wm_opacity_min'           => 0.25,
            'wm_opacity_max'           => 0.5,
            'wm_size'                  => 'medium',
            'wm_color'                 => '#ffffff',
            'wm_guest_label'           => 'Guest',
            'wm_disable_pip'           => 1,
            'wm_tamper_pause'          => 1,
            // Access
            // Forensics
            'log_sessions'             => 1,
            'log_retention_days'       => 30,
        ];
    }

    public static function settings(): array
    {
        if (null === self::$settings) {
            $saved = get_option(self::OPTION, []);
            self::$settings = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        }
        return (array) apply_filters('vidcellar_security_settings', self::$settings);
    }

    public static function get(string $key)
    {
        $s = self::settings();
        return $s[$key] ?? null;
    }

    public static function flush_cache(): void
    {
        self::$settings = null;
    }

    public static function sanitize(array $in): array
    {
        $d = self::defaults();
        $bool = static function ($key) use ($in) { return empty($in[$key]) ? 0 : 1; };
        $int = static function ($key, $min, $max) use ($in, $d) {
            return isset($in[$key]) && '' !== $in[$key] ? max($min, min($max, (int) $in[$key])) : $d[$key];
        };
        $float = static function ($key, $min, $max) use ($in, $d) {
            return isset($in[$key]) && '' !== $in[$key] ? max($min, min($max, round((float) $in[$key], 2))) : $d[$key];
        };
        $text = static function ($key, $max = 300) use ($in, $d) {
            return isset($in[$key]) ? substr(sanitize_text_field((string) $in[$key]), 0, $max) : $d[$key];
        };

        $domains = [];
        foreach (preg_split('/[\s,]+/', (string) ($in['allowed_domains'] ?? '')) as $line) {
            $host = self::normalize_host($line);
            if ('' !== $host) {
                $domains[] = $host;
            }
        }

        $fields = array_values(array_intersect(['email', 'username', 'name', 'ip', 'time', 'code', 'site'], array_map('strval', (array) ($in['wm_fields'] ?? []))));

        $out = [
            'hls_encryption'           => $bool('hls_encryption'),
            'block_mp4_when_encrypted' => $bool('block_mp4_when_encrypted'),
            'require_token'            => $bool('require_token'),
            'token_ttl'                => $int('token_ttl', 60, 6 * HOUR_IN_SECONDS),
            'bind_ip'                  => $bool('bind_ip'),
            'ip_header'                => in_array($in['ip_header'] ?? '', ['', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP'], true) ? (string) $in['ip_header'] : '',
            'referrer_check'           => $bool('referrer_check'),
            'allow_empty_referrer'     => $bool('allow_empty_referrer'),
            'allowed_domains'          => implode("\n", array_unique($domains)),
            'session_rate_limit'       => $int('session_rate_limit', 10, 5000),
            'clean_urls'               => $bool('clean_urls'),
            'accel'                    => in_array($in['accel'] ?? '', ['off', 'nginx', 'apache', 'litespeed'], true) ? (string) $in['accel'] : 'off',
            'accel_prefix'             => '/' . trim(preg_replace('#[^A-Za-z0-9/_-]#', '', (string) ($in['accel_prefix'] ?? $d['accel_prefix'])), '/') . '/',
            'watermark_mode'           => in_array($in['watermark_mode'] ?? '', ['off', 'protected', 'logged_in', 'all'], true) ? (string) $in['watermark_mode'] : $d['watermark_mode'],
            'wm_fields'                => $fields ?: ['time'],
            'wm_interval_min'          => $int('wm_interval_min', 2, 120),
            'wm_interval_max'          => $int('wm_interval_max', 2, 300),
            'wm_opacity_min'           => $float('wm_opacity_min', 0.05, 1),
            'wm_opacity_max'           => $float('wm_opacity_max', 0.05, 1),
            'wm_size'                  => in_array($in['wm_size'] ?? '', ['small', 'medium', 'large'], true) ? (string) $in['wm_size'] : 'medium',
            'wm_color'                 => sanitize_hex_color((string) ($in['wm_color'] ?? '')) ?: $d['wm_color'],
            'wm_guest_label'           => $text('wm_guest_label', 40),
            'wm_disable_pip'           => $bool('wm_disable_pip'),
            'wm_tamper_pause'          => $bool('wm_tamper_pause'),
            'log_sessions'             => $bool('log_sessions'),
            'log_retention_days'       => $int('log_retention_days', 1, 365),
        ];
        if ($out['wm_interval_max'] < $out['wm_interval_min']) {
            $out['wm_interval_max'] = $out['wm_interval_min'];
        }
        if ($out['wm_opacity_max'] < $out['wm_opacity_min']) {
            $out['wm_opacity_max'] = $out['wm_opacity_min'];
        }
        return $out;
    }

    public static function save(array $in): void
    {
        update_option(self::OPTION, self::sanitize($in), true);
        self::flush_cache();
    }

    // ------------------------------------------------------------------
    // Secret & tokens
    // ------------------------------------------------------------------

    public static function secret(): string
    {
        $secret = (string) get_option(self::SECRET_OPTION, '');
        if (strlen($secret) < 32) {
            $secret = self::random_secret();
            update_option(self::SECRET_OPTION, $secret, true);
        }
        return $secret;
    }

    /** Invalidate every stream link, playlist and key URL in circulation. */
    public static function rotate_secret(): void
    {
        update_option(self::SECRET_OPTION, self::random_secret(), true);
    }

    private static function random_secret(): string
    {
        try {
            return bin2hex(random_bytes(32));
        } catch (Exception $e) {
            return wp_generate_password(64, true, true);
        }
    }

    private static function sign(string $payload): string
    {
        $raw = substr(hash_hmac('sha256', 'vc2|' . $payload, self::secret(), true), 0, 16);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Mint a signed stream token for one video.
     *
     * @return array{token:string,expires:int}
     */
    public static function issue_token(int $videoId, int $userId, int $ttl): array
    {
        $expires = time() + max(30, $ttl);
        $bind = self::get('bind_ip') ? self::network_bind(self::client_ip()) : '0';
        $payload = absint($videoId) . '.' . $expires . '.' . absint($userId) . '.' . $bind;
        return ['token' => $payload . '.' . self::sign($payload), 'expires' => $expires];
    }

    /**
     * Validate a token for a video. No database access.
     *
     * @return array{video:int,expires:int,user:int}|WP_Error
     */
    public static function verify_token(string $token, int $videoId)
    {
        if (strlen($token) > 160 || ! preg_match('/^(\d{1,12})\.(\d{9,12})\.(\d{1,12})\.([0-9a-f]{10}|0)\.([A-Za-z0-9_-]{16,32})$/', $token, $m)) {
            return new WP_Error('vc_token_malformed', 'Missing or malformed stream token.', ['status' => 403]);
        }
        $payload = $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4];
        if (! hash_equals(self::sign($payload), $m[5])) {
            return new WP_Error('vc_token_invalid', 'Invalid stream token.', ['status' => 403]);
        }
        if ((int) $m[1] !== $videoId) {
            return new WP_Error('vc_token_video', 'This link belongs to another video.', ['status' => 403]);
        }
        if ((int) $m[2] < time()) {
            return new WP_Error('vc_token_expired', 'This stream link has expired.', ['status' => 403]);
        }
        if ('0' !== $m[4] && ! hash_equals($m[4], self::network_bind(self::client_ip()))) {
            return new WP_Error('vc_token_network', 'This stream link was issued to a different network.', ['status' => 403]);
        }
        return ['video' => (int) $m[1], 'expires' => (int) $m[2], 'user' => (int) $m[3]];
    }

    /** Token lifetime for players that can refresh it (hls.js / MP4). */
    public static function ttl(int $videoId): int
    {
        return max(60, (int) apply_filters('vidcellar_stream_token_ttl', (int) self::get('token_ttl'), $videoId));
    }

    /**
     * Safari / iOS play HLS natively and cannot swap a token inside URLs they
     * already hold, so their playlists get a lifetime that covers the film
     * (1.5× duration + 10 min, at least the normal TTL, at most 6 h).
     * The progressive MP4 link has the same problem (the browser re-requests
     * byte ranges from the URL it was given), so it uses this lifetime too.
     * Unknown duration: assume a feature-length video (3 h).
     */
    public static function native_ttl(array $video): int
    {
        $duration = (int) ($video['duration_seconds'] ?? 0);
        if ($duration <= 0) {
            $duration = 3 * HOUR_IN_SECONDS;
        }
        $ttl = max(self::ttl((int) $video['id']), (int) round($duration * 1.5) + 600);
        return (int) min(6 * HOUR_IN_SECONDS, (int) apply_filters('vidcellar_native_stream_token_ttl', $ttl, $video));
    }

    /** Lite's legacy `vidcellar_hls_token_ttl` (unsigned-master mode) follows the setting too. */
    public static function filter_ttl($ttl, $videoId): int
    {
        return min((int) $ttl, max(300, (int) self::get('token_ttl') * 6));
    }

    // ------------------------------------------------------------------
    // Network identity
    // ------------------------------------------------------------------

    /**
     * Viewer IP. Proxy headers are trusted only when the administrator chose
     * one (Cloudflare, a load balancer…), because any client can send them.
     */
    public static function client_ip(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $header = (string) self::get('ip_header');
        if ('' !== $header && ! empty($_SERVER[$header])) {
            $candidate = trim(explode(',', sanitize_text_field(wp_unslash($_SERVER[$header])))[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** /24 for IPv4, /64 for IPv6: survives NAT pools and privacy addresses. */
    public static function network_bind(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $net = implode('.', array_slice(explode('.', $ip), 0, 3));
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            $net = $bin ? bin2hex(substr($bin, 0, 8)) : $ip;
        } else {
            $net = 'unknown';
        }
        return substr(hash_hmac('sha256', 'net|' . $net, self::secret()), 0, 10);
    }

    // ------------------------------------------------------------------
    // Referrer / Origin validation and CORS
    // ------------------------------------------------------------------

    public static function normalize_host(string $value): string
    {
        $value = strtolower(trim($value));
        if ('' === $value) {
            return '';
        }
        if (false !== strpos($value, '://')) {
            $value = (string) wp_parse_url($value, PHP_URL_HOST);
        }
        $value = preg_replace('/:\d+$/', '', $value);
        return preg_match('/^(\*\.)?[a-z0-9.-]+$/', (string) $value) ? (string) $value : '';
    }

    /** Hosts allowed to play: this site, its admin host and the admin's list. */
    public static function allowed_hosts(): array
    {
        $hosts = [
            self::normalize_host((string) wp_parse_url(home_url(), PHP_URL_HOST)),
            self::normalize_host((string) wp_parse_url(site_url(), PHP_URL_HOST)),
        ];
        foreach (preg_split('/\s+/', (string) self::get('allowed_domains')) as $line) {
            $hosts[] = self::normalize_host($line);
        }
        $hosts = array_values(array_unique(array_filter($hosts)));
        return (array) apply_filters('vidcellar_allowed_stream_hosts', $hosts);
    }

    public static function host_allowed(string $host): bool
    {
        $host = self::normalize_host($host);
        if ('' === $host) {
            return false;
        }
        foreach (self::allowed_hosts() as $allowed) {
            if ($allowed === $host) {
                return true;
            }
            if (0 === strpos($allowed, '*.')) {
                $base = substr($allowed, 2);
                if ($host === $base || substr($host, -strlen('.' . $base)) === '.' . $base) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Anti-hotlinking: the request must come from a page on an allowed host.
     *
     * Origin is preferred (browsers send it on CORS requests and it cannot be
     * set by page script); Referer is the fallback. Requests with neither are
     * allowed only when "Allow requests without a referrer" is on — Safari's
     * native HLS stack, privacy extensions and some corporate proxies strip
     * the header, so turning it off can block legitimate viewers.
     *
     * @return true|WP_Error
     */
    public static function check_origin()
    {
        if (! self::get('referrer_check')) {
            return true;
        }
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        if ('' !== $origin && 'null' !== $origin) {
            $host = (string) wp_parse_url($origin, PHP_URL_HOST);
            return self::host_allowed($host) ? true : new WP_Error('vc_origin', 'Playback is not allowed from this website.', ['status' => 403]);
        }
        if ('' !== $referer) {
            $host = (string) wp_parse_url($referer, PHP_URL_HOST);
            return self::host_allowed($host) ? true : new WP_Error('vc_referer', 'Playback is not allowed from this website.', ['status' => 403]);
        }
        return self::get('allow_empty_referrer') ? true : new WP_Error('vc_no_referer', 'Direct access to this stream is not allowed.', ['status' => 403]);
    }

    /**
     * CORS + resource-policy headers for a media response.
     *
     * - Allowed origins get Access-Control-Allow-Origin (hls.js on an allowed
     *   partner domain). Others get none, so a browser on a foreign site can
     *   never read the playlist or key.
     * - Cross-Origin-Resource-Policy: same-site blocks a foreign page from
     *   loading the media in no-cors mode (<video src> hotlinking), unless
     *   partner domains are configured.
     */
    public static function send_cors_headers(): void
    {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        header('Vary: Origin', false);
        if ('' !== $origin && self::host_allowed((string) wp_parse_url($origin, PHP_URL_HOST))) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
            header('Access-Control-Allow-Headers: Range');
            header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
            header('Access-Control-Max-Age: 600');
        }
        if (self::get('referrer_check') && '' === trim((string) self::get('allowed_domains'))) {
            header('Cross-Origin-Resource-Policy: same-site');
        }
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    /** Answer a CORS preflight for a media URL and stop. */
    public static function maybe_preflight(): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ('OPTIONS' !== $method) {
            return;
        }
        self::send_cors_headers();
        status_header(204);
        exit;
    }

    // ------------------------------------------------------------------
    // Access decision
    // ------------------------------------------------------------------

    /**
     * May $userId watch $video? Lite has no login, membership or payment
     * rules of its own: every video is allowed unless an add-on (VidCellar
     * Pro) says otherwise through `vidcellar_viewer_decision`.
     *
     * @return array{allowed:bool,reason:string,rule:array,source:string}
     */
    public static function viewer_decision(array $video, ?int $userId = null): array
    {
        $userId = $userId ?? get_current_user_id();
        $decision = ['allowed' => true, 'reason' => '', 'rule' => [], 'source' => ''];
        /**
         * Decide whether a viewer may watch a video.
         *
         * @param array $decision {allowed, reason, rule, source}
         * @param array $video    Video row.
         * @param int   $userId   Viewer (0 = guest).
         */
        $decision = (array) apply_filters('vidcellar_viewer_decision', $decision, $video, (int) $userId);
        return array_merge(['allowed' => true, 'reason' => '', 'rule' => [], 'source' => ''], $decision);
    }

    /**
     * Gate for Lite's own `vidcellar_hls_access` / `vidcellar_audio_access`
     * filters: the viewer decision for the *current* user.
     */
    public static function filter_media_access($allowed, $videoId, $video = null): bool
    {
        if (! $allowed) {
            return false;
        }
        $video = is_array($video) ? $video : vidcellar_get_video((int) $videoId, false);
        if (! $video) {
            return false;
        }
        return (bool) self::viewer_decision($video)['allowed'];
    }

    /**
     * Full decision for the current user: the viewer decision, then every
     * add-on media gate (VidCellar Pro purchases, custom code).
     *
     * @return array{allowed:bool,reason:string,rule:array,source:string}
     */
    public static function authorize(array $video): array
    {
        $decision = self::viewer_decision($video);
        if (! $decision['allowed']) {
            return $decision;
        }
        if (! apply_filters('vidcellar_hls_access', true, (int) $video['id'], $video)) {
            $decision['allowed'] = false;
            $decision['reason'] = 'purchase';
        }
        return $decision;
    }

    /**
     * Data for the locked-video card, shown when an add-on refuses playback:
     * by the server-rendered card and by the player when the session
     * endpoint refuses playback after page load. Add-ons supply the wording
     * and buttons through the `vidcellar_paywall` filter.
     */
    public static function paywall_data(array $video, array $decision): array
    {
        $data = [
            'title'   => 'This video is locked',
            'message' => 'You do not have access to this video.',
            'reason'  => (string) ($decision['reason'] ?? ''),
            'actions' => [],
            'poster'  => ! empty($video['thumbnail']) ? vidcellar_thumbnail_url((string) $video['thumbnail']) : '',
        ];
        /**
         * Filter the card shown over a locked video.
         *
         * @param array $data     {title, message, reason, actions[{label,url,primary}], poster}
         * @param array $video    Video row.
         * @param array $decision Access decision.
         */
        $data = (array) apply_filters('vidcellar_paywall', $data, $video, $decision);
        return array_merge(['title' => '', 'message' => '', 'reason' => '', 'actions' => [], 'poster' => ''], $data);
    }

    /**
     * Render the locked-video card over a player-shaped frame. No stream URL,
     * token or player config is present in this markup.
     */
    public static function render_locked(array $video, array $decision): string
    {
        if (function_exists('vidcellar_enqueue_player_assets')) {
            vidcellar_enqueue_player_assets();
        }
        $d = self::paywall_data($video, $decision);
        $titleId = 'vc-paywall-' . (int) $video['id'] . '-' . wp_rand(100, 999);
        ob_start(); ?>
        <div class="vcp-shell vcp-shell--locked">
            <div class="vcp-main">
                <div class="vcp-stage">
                    <div class="vc-paywall" style="aspect-ratio:16/9" data-reason="<?php echo esc_attr((string) $d['reason']); ?>">
                        <?php if ('' !== (string) $d['poster']) : ?>
                            <img class="vc-paywall__bg" src="<?php echo esc_url((string) $d['poster']); ?>" alt="" width="1280" height="720" decoding="async" loading="lazy">
                        <?php endif; ?>
                        <div class="vc-paywall__scrim" aria-hidden="true"></div>
                        <div class="vc-paywall__card" role="group" aria-labelledby="<?php echo esc_attr($titleId); ?>">
                            <span class="vc-paywall__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" focusable="false"><path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 0 1 6 0v3H9zm3 4a2 2 0 0 1 1 3.73V19h-2v-1.27A2 2 0 0 1 12 14z"/></svg></span>
                            <h3 class="vc-paywall__title" id="<?php echo esc_attr($titleId); ?>"><?php echo esc_html((string) $d['title']); ?></h3>
                            <p class="vc-paywall__message"><?php echo esc_html((string) $d['message']); ?></p>
                            <?php if ($d['actions']) : ?>
                                <div class="vc-paywall__actions">
                                    <?php foreach ((array) $d['actions'] as $a) : ?>
                                        <a class="vc-paywall__btn<?php echo ! empty($a['primary']) ? ' vc-paywall__btn--primary' : ''; ?>" href="<?php echo esc_url((string) ($a['url'] ?? '')); ?>"><?php echo esc_html((string) ($a['label'] ?? '')); ?></a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /** Should playback of this video go through tokens at all? */
    public static function tokens_required(): bool
    {
        return (bool) self::get('require_token');
    }

    /**
     * Does this video play through signed sessions? Always true for an
     * encrypted ladder: AES-128 keys are only ever issued against a token.
     */
    public static function needs_session(array $video): bool
    {
        return self::tokens_required() || (class_exists('VidCellar_HLS_Crypto') && VidCellar_HLS_Crypto::is_encrypted($video));
    }

    /** Should the progressive MP4 be refused (encrypted HLS only)? */
    public static function mp4_blocked(array $video): bool
    {
        return (bool) self::get('block_mp4_when_encrypted')
            && 'ready' === ($video['abr_status'] ?? '')
            && class_exists('VidCellar_HLS_Crypto')
            && VidCellar_HLS_Crypto::is_encrypted($video);
    }

    /**
     * Guard for the progressive MP4 endpoint (?vc_stream=ID). Used by Lite's
     * VidCellar_Stream and by VidCellar Pro's stream handler. Ends the request
     * with 403 when the link is not acceptable.
     */
    public static function guard_mp4_request(int $videoId, ?array $video): void
    {
        self::maybe_preflight();
        $origin = self::check_origin();
        if (is_wp_error($origin)) {
            self::deny($origin);
        }
        if ($video && self::mp4_blocked($video)) {
            self::deny(new WP_Error('vc_mp4_blocked', 'This video is only available as an encrypted stream.', ['status' => 403]));
        }
        if (! self::tokens_required()) {
            return;
        }
        $token = isset($_GET[self::PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PARAM])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed media URL.
        $valid = self::verify_token($token, $videoId);
        if (is_wp_error($valid)) {
            self::deny($valid);
        }
    }

    /** End a media request with a plain-text error. */
    public static function deny(WP_Error $error): void
    {
        $data = $error->get_error_data();
        $code = is_array($data) && ! empty($data['status']) ? (int) $data['status'] : 403;
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header($code);
        nocache_headers();
        self::send_cors_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-VidCellar-Error: ' . sanitize_key($error->get_error_code()));
        echo esc_html($error->get_error_message());
        exit;
    }

    // ------------------------------------------------------------------
    // URLs
    // ------------------------------------------------------------------

    /** Base path of clean stream URLs ("/vcstream/"), relative to the home URL. */
    public static function clean_base(): string
    {
        return (string) apply_filters('vidcellar_clean_stream_base', 'vcstream');
    }

    /**
     * Build a signed HLS master URL.
     *
     * $forceClean lets the player retry the same protected stream through the
     * clean endpoint when an intermediary mishandles the query-string media
     * route. It never changes the token or relaxes access checks.
     */
    public static function master_url(int $videoId, string $token, ?bool $forceClean = null): string
    {
        $clean = null === $forceClean ? (bool) self::get('clean_urls') : $forceClean;
        if ($clean) {
            return add_query_arg(self::PARAM, rawurlencode($token), home_url('/' . self::clean_base() . '/' . $videoId . '/master.m3u8'));
        }
        return add_query_arg(['vc_hls' => $videoId, self::PARAM => rawurlencode($token)], home_url('/'));
    }

    public static function rendition_url(int $videoId, string $label, string $token, ?bool $forceClean = null): string
    {
        $clean = null === $forceClean ? (bool) self::get('clean_urls') : $forceClean;
        if ($clean) {
            return add_query_arg(self::PARAM, rawurlencode($token), home_url('/' . self::clean_base() . '/' . $videoId . '/' . $label . '/index.m3u8'));
        }
        return add_query_arg(['vc_hls' => $videoId, 'vc_r' => $label, self::PARAM => rawurlencode($token)], home_url('/'));
    }

    public static function segment_url(int $videoId, string $label, string $file, string $token, ?bool $forceClean = null): string
    {
        $clean = null === $forceClean ? (bool) self::get('clean_urls') : $forceClean;
        if ($clean) {
            return add_query_arg(self::PARAM, rawurlencode($token), home_url('/' . self::clean_base() . '/' . $videoId . '/' . $label . '/' . $file));
        }
        return add_query_arg(['vc_hls' => $videoId, 'vc_r' => $label, 'vc_f' => $file, self::PARAM => rawurlencode($token)], home_url('/'));
    }

    public static function key_url(int $videoId, string $label, string $token, ?bool $forceClean = null): string
    {
        $clean = null === $forceClean ? (bool) self::get('clean_urls') : $forceClean;
        if ($clean) {
            return add_query_arg(self::PARAM, rawurlencode($token), home_url('/' . self::clean_base() . '/key/' . $videoId . '/' . $label));
        }
        return add_query_arg(self::PARAM, rawurlencode($token), rest_url(self::NS . '/hls/key/' . $videoId . '/' . $label));
    }

    public static function mp4_url(int $videoId, string $token): string
    {
        return add_query_arg(['vc_stream' => $videoId, self::PARAM => rawurlencode($token)], home_url('/'));
    }

    // ------------------------------------------------------------------
    // REST API
    // ------------------------------------------------------------------

    public static function register_routes(): void
    {
        // Mint (or refresh) a playback session: access check + signed URLs +
        // watermark identity. POST so it is never cached by proxies.
        register_rest_route(self::NS, '/stream/session', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_session'],
            'permission_callback' => '__return_true',
            'args'                => [
                'video_id' => ['type' => 'integer', 'required' => true, 'minimum' => 1],
                'native'   => ['type' => 'boolean', 'required' => false, 'default' => false],
                'refresh'  => ['type' => 'boolean', 'required' => false, 'default' => false],
            ],
        ]);
        // AES-128 key exchange for one rendition.
        register_rest_route(self::NS, '/hls/key/(?P<id>\d+)/(?P<label>\d{3,4}p)', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_key'],
            'permission_callback' => '__return_true',
        ]);
        // Fragment validation for web-server auth subrequests (nginx
        // auth_request): 204 = serve the file, 403 = refuse.
        register_rest_route(self::NS, '/stream/validate', [
            'methods'             => ['GET', 'HEAD'],
            'callback'            => [__CLASS__, 'rest_validate'],
            'permission_callback' => '__return_true',
        ]);
        // Generated server configuration for administrators / WP-CLI.
        register_rest_route(self::NS, '/stream/server-rules', [
            'methods'             => 'GET',
            'callback'            => static function (WP_REST_Request $r) {
                return new WP_REST_Response(['server' => $r->get_param('server') ?: 'nginx', 'rules' => VidCellar_Server_Rules::text((string) ($r->get_param('server') ?: 'nginx'))], 200);
            },
            'permission_callback' => static function () { return current_user_can('manage_options'); },
        ]);
    }

    /**
     * POST /vidcellar/v1/stream/session  {video_id, native?, refresh?}
     *
     * 200 {ok, token, expires, refreshIn, hls, mp4, encrypted, watermark, pip}
     * 401/403 {code: "vc_locked", paywall: {...}}
     */
    public static function rest_session(WP_REST_Request $request)
    {
        nocache_headers();
        $origin = self::check_origin();
        if (is_wp_error($origin)) {
            return $origin;
        }
        if (! self::rate_limit_ok()) {
            return new WP_Error('vc_rate_limited', 'Too many playback requests. Please wait a moment.', ['status' => 429]);
        }

        $videoId = absint($request->get_param('video_id'));
        $video = vidcellar_get_video($videoId, false);
        if (! $video) {
            return new WP_Error('vc_not_found', 'Video not found.', ['status' => 404]);
        }

        $decision = self::authorize($video);
        if (! $decision['allowed']) {
            $paywall = self::paywall_data($video, $decision);
            return new WP_REST_Response([
                'ok'      => false,
                'code'    => 'vc_locked',
                'reason'  => $decision['reason'],
                'paywall' => $paywall,
            ], is_user_logged_in() ? 403 : 401);
        }

        $native = (bool) $request->get_param('native');
        $refresh = (bool) $request->get_param('refresh');
        $userId = get_current_user_id();
        /**
         * Last check before a playback session is issued (or refreshed): device and stream limits, regions, and so on.
         * Return null to carry on, or an array to refuse: ['reason' => 'streams', 'title' => '…', 'message' => '…',
         * 'actions' => [['label' => '…', 'url' => '…', 'primary' => true]]]. The player shows it like a paywall.
         *
         * @param array|null      $gate    Null.
         * @param array           $video   Video row.
         * @param int             $userId  Viewer (0 = guest).
         * @param bool            $refresh True when the player is renewing its link.
         * @param WP_REST_Request $request The session request (the session code of a refresh is in the X-VidCellar-Session header).
         */
        $gate = apply_filters('vidcellar_session_gate', null, $video, (int) $userId, $refresh, $request);
        if (is_array($gate)) {
            $data = [
                'title'   => (string) ($gate['title'] ?? ''),
                'message' => (string) ($gate['message'] ?? ''),
                'reason'  => (string) ($gate['reason'] ?? 'blocked'),
                'actions' => (array) ($gate['actions'] ?? []),
                'poster'  => ! empty($video['thumbnail']) ? vidcellar_thumbnail_url((string) $video['thumbnail']) : '',
            ];
            return new WP_REST_Response([
                'ok'      => false,
                'code'    => 'vc_locked',
                'reason'  => $data['reason'],
                'paywall' => $data,
            ], is_user_logged_in() ? 403 : 401);
        }
        $ttl = $native ? self::native_ttl($video) : self::ttl($videoId);
        // <video src="…mp4"> keeps re-requesting byte ranges (seeks, resumed
        // downloads) from the URL it was given and cannot pick up a refreshed
        // token, so a 10-minute link made playback stall with 403s.
        $mp4Ttl = self::native_ttl($video);

        // Never let a link outlive a rental / complimentary window (Pro).
        $accessEnds = (int) apply_filters('vidcellar_access_expires', 0, $videoId, $video, $userId);
        if ($accessEnds > 0) {
            $ttl = max(30, min($ttl, $accessEnds - time()));
            $mp4Ttl = max(30, min($mp4Ttl, $accessEnds - time()));
        }
        $tok = self::issue_token($videoId, $userId, $ttl);
        $mp4Tok = $mp4Ttl === $ttl ? $tok : self::issue_token($videoId, $userId, $mp4Ttl);

        $hls = '';
        $hlsFallback = '';
        $isLocalHls = 'ready' === ($video['abr_status'] ?? '') && 'local' === ($video['abr_provider'] ?? 'local') && ! empty($video['abr_manifest']);
        if ($isLocalHls) {
            $hls = self::master_url($videoId, $tok['token']);
            // Cloud proxies sometimes treat a protected root-query request as
            // HTML while allowing the identical signed clean media path. Keep
            // this private retry URL separate from the configured primary
            // route; the client only uses it after HLS fails to start.
            $hlsFallback = self::master_url($videoId, $tok['token'], true);
        } elseif ('ready' === ($video['abr_status'] ?? '')) {
            $hls = vidcellar_hls_url($video); // Cloud provider: its own signed URL.
        }
        $mp4 = '';
        if (! self::mp4_blocked($video) && ! empty($video['video_filename'])) {
            $mp4 = self::mp4_url($videoId, $mp4Tok['token']);
        }

        $code = '';
        if (! $refresh) {
            $code = self::log_session($videoId, $userId);
        } else {
            $code = sanitize_text_field((string) $request->get_header('x_vidcellar_session'));
        }

        $response = [
            'ok'        => true,
            'token'     => $tok['token'],
            'param'     => self::PARAM,
            'expires'   => $tok['expires'],
            'ttl'       => $ttl,
            // Refresh at half-life (never more often than every 20 s).
            'refreshIn' => max(20, (int) floor($ttl / 2)),
            'hls'       => esc_url_raw($hls),
            'hlsFallback' => esc_url_raw($hlsFallback),
            'mp4'       => esc_url_raw($mp4),
            'encrypted' => class_exists('VidCellar_HLS_Crypto') && VidCellar_HLS_Crypto::is_encrypted($video),
            'session'   => $code,
            'watermark' => self::watermark_payload($video, $decision, $code),
            'pip'       => true,
        ];
        if ($response['watermark'] && self::get('wm_disable_pip')) {
            $response['pip'] = false;
        }
        /**
         * A playback session was issued: the response holds the session code, link expiry and refresh interval.
         *
         * @param array           $response Session payload.
         * @param array           $video    Video row.
         * @param int             $userId   Viewer (0 = guest).
         * @param WP_REST_Request $request  The request (native = whole-film link, no refresh).
         */
        do_action('vidcellar_session_issued', $response, $video, (int) $userId, $request);
        /**
         * Filter the playback session returned to the player.
         *
         * @param array $response Session payload.
         * @param array $video    Video row.
         */
        return new WP_REST_Response((array) apply_filters('vidcellar_stream_session', $response, $video), 200);
    }

    /**
     * GET /vidcellar/v1/hls/key/{id}/{label}?vc_tk=…
     *
     * Returns the 16-byte AES-128 key for one rendition. Checks, in order:
     * signed token (cheap), Origin/Referer, then the viewer's access again
     * (the token carries the user ID it was issued to), so a key is never
     * handed out after a membership ends.
     */
    public static function rest_key(WP_REST_Request $request)
    {
        $videoId = absint($request['id']);
        $label = (string) $request['label'];
        self::serve_key($videoId, $label, (string) $request->get_param(self::PARAM));
        return null; // serve_key() always exits.
    }

    /** Shared by the REST route and the clean /vcstream/key/ URL. */
    public static function serve_key(int $videoId, string $label, string $token): void
    {
        self::maybe_preflight();
        $claims = self::verify_token($token, $videoId);
        if (is_wp_error($claims)) {
            self::deny($claims);
        }
        $origin = self::check_origin();
        if (is_wp_error($origin)) {
            self::deny($origin);
        }
        $video = vidcellar_get_video($videoId, false);
        if (! $video || ! preg_match('/^\d{3,4}p$/', $label)) {
            self::deny(new WP_Error('vc_not_found', 'Unknown stream.', ['status' => 404]));
        }
        // Re-check access as the user the token was minted for.
        if ((int) $claims['user'] !== get_current_user_id()) {
            wp_set_current_user((int) $claims['user']);
        }
        $decision = self::authorize($video);
        if (! $decision['allowed']) {
            self::deny(new WP_Error('vc_locked', 'Access to this video has ended.', ['status' => 403]));
        }
        $key = VidCellar_HLS_Crypto::key_for($video, $label);
        if ('' === $key) {
            self::deny(new WP_Error('vc_no_key', 'This stream is not encrypted.', ['status' => 404]));
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header(200);
        self::send_cors_headers();
        header('Content-Type: application/octet-stream');
        header('Content-Length: 16');
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        echo $key; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 16 raw key bytes (application/octet-stream), not HTML.
        exit;
    }

    /**
     * GET /vidcellar/v1/stream/validate — for nginx `auth_request`.
     *
     * nginx passes the original URI in X-Original-URI (see the generated
     * rules). Accepts /vcstream/{id}/{label}/{file}?vc_tk=… and the query
     * form ?vc_hls=…&vc_r=…&vc_f=…&vc_tk=…
     */
    public static function rest_validate(WP_REST_Request $request)
    {
        $uri = (string) $request->get_header('x_original_uri');
        $parsed = self::parse_media_uri($uri);
        $status = 403;
        if ($parsed) {
            $claims = self::verify_token($parsed['token'], $parsed['video']);
            if (! is_wp_error($claims) && true === self::check_origin()) {
                $status = 204;
            }
        }
        $response = new WP_REST_Response(null, $status);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * @return array{video:int,label:string,file:string,token:string}|null
     */
    public static function parse_media_uri(string $uri): ?array
    {
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $query = [];
        wp_parse_str((string) wp_parse_url($uri, PHP_URL_QUERY), $query);
        $token = isset($query[self::PARAM]) ? (string) $query[self::PARAM] : '';
        if (preg_match('#/' . preg_quote(self::clean_base(), '#') . '/(\d+)/(\d{3,4}p)/(init\.mp4|seg_\d{5}\.m4s)$#', $path, $m)) {
            return ['video' => (int) $m[1], 'label' => $m[2], 'file' => $m[3], 'token' => $token];
        }
        if (! empty($query['vc_hls']) && ! empty($query['vc_r']) && ! empty($query['vc_f'])) {
            return ['video' => absint($query['vc_hls']), 'label' => (string) $query['vc_r'], 'file' => (string) $query['vc_f'], 'token' => $token];
        }
        return null;
    }

    private static function rate_limit_ok(): bool
    {
        $limit = (int) self::get('session_rate_limit');
        if ($limit < 1 || current_user_can('manage_options')) {
            return true;
        }
        $key = 'vc_rl_' . substr(md5(self::client_ip()), 0, 16) . '_' . (int) floor(time() / 60);
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return false;
        }
        set_transient($key, $count + 1, 90);
        return true;
    }

    // ------------------------------------------------------------------
    // Watermark identity
    // ------------------------------------------------------------------

    public static function watermark_enabled(array $video, array $decision): bool
    {
        $mode = (string) self::get('watermark_mode');
        if ('all' === $mode) {
            $on = true;
        } elseif ('logged_in' === $mode) {
            $on = is_user_logged_in();
        } elseif ('protected' === $mode) {
            /** Whether a video counts as "protected" (VidCellar Pro: members-only or paid). */
            $on = (bool) apply_filters('vidcellar_video_is_protected', false, $video);
        } else {
            $on = false;
        }
        return (bool) apply_filters('vidcellar_watermark_enabled', $on, $video, $decision);
    }

    /**
     * Identity and look of the dynamic watermark. Built per session on the
     * server (never in cached page HTML), so every viewer sees their own.
     */
    public static function watermark_payload(array $video, array $decision, string $code): ?array
    {
        if (! self::watermark_enabled($video, $decision)) {
            return null;
        }
        $s = self::settings();
        $user = wp_get_current_user();
        $fields = (array) $s['wm_fields'];
        $values = [
            'email'    => $user->exists() ? (string) $user->user_email : '',
            'username' => $user->exists() ? (string) $user->user_login : (string) $s['wm_guest_label'],
            'name'     => $user->exists() ? (string) $user->display_name : '',
            'ip'       => self::client_ip(),
            'code'     => $code,
            'site'     => (string) wp_parse_url(home_url(), PHP_URL_HOST),
        ];
        $lines = [];
        foreach (['email', 'username', 'name', 'ip', 'code', 'site'] as $field) {
            if (in_array($field, $fields, true) && '' !== $values[$field]) {
                $lines[] = 'code' === $field ? 'ID ' . $values[$field] : $values[$field];
            }
        }
        $payload = [
            'lines'       => array_values(array_unique($lines)),
            'time'        => in_array('time', $fields, true),
            'serverTime'  => time(),
            'intervalMin' => (int) $s['wm_interval_min'],
            'intervalMax' => (int) $s['wm_interval_max'],
            'opacityMin'  => (float) $s['wm_opacity_min'],
            'opacityMax'  => (float) $s['wm_opacity_max'],
            'size'        => (string) $s['wm_size'],
            'color'       => (string) $s['wm_color'],
            'tamperPause' => (bool) $s['wm_tamper_pause'],
        ];
        /**
         * Filter the watermark shown to the current viewer.
         *
         * @param array $payload Watermark configuration and text lines.
         * @param array $video   Video row.
         */
        return (array) apply_filters('vidcellar_watermark_payload', $payload, $video);
    }

    // ------------------------------------------------------------------
    // Forensic session log
    // ------------------------------------------------------------------

    public static function sessions_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'vidcellar_stream_sessions';
    }

    /**
     * Record one playback session and return its short code (shown in the
     * watermark as "ID XXXX-XXXX"). A leaked recording's code identifies
     * the account, IP and time it was watched from.
     */
    public static function log_session(int $videoId, int $userId): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        try {
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } catch (Exception $e) {
            $code = strtoupper(substr(wp_generate_password(8, false, false), 0, 8));
        }
        $code = substr($code, 0, 4) . '-' . substr($code, 4, 4);
        if (! self::get('log_sessions')) {
            return $code;
        }
        global $wpdb;
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '';
        $wpdb->insert(self::sessions_table(), [
            'code'       => $code,
            'video_id'   => $videoId,
            'user_id'    => $userId,
            'ip'         => self::client_ip(),
            'user_agent' => $ua,
            'created_at' => current_time('mysql', true),
        ]);
        return $code;
    }

    public static function find_sessions(string $search, int $limit = 50): array
    {
        global $wpdb;
        $search = trim($search);
        $table = self::sessions_table();
        if ('' === $search) {
            return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit), ARRAY_A);
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search));
        if (8 === strlen($code)) {
            $code = substr($code, 0, 4) . '-' . substr($code, 4, 4);
        }
        $like = '%' . $wpdb->esc_like($search) . '%';
        $userIds = get_users(['search' => '*' . $search . '*', 'search_columns' => ['user_login', 'user_email', 'display_name'], 'fields' => 'ID', 'number' => 20]);
        $userIds = array_map('intval', (array) $userIds);
        if (! $userIds) {
            return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE code = %s OR ip LIKE %s ORDER BY id DESC LIMIT %d', $table, $code, $like, $limit), ARRAY_A);
        }
        // Matching user ids travel as one prepared string ("12,57,301"; integers only).
        $idList = implode(',', $userIds);
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE code = %s OR ip LIKE %s OR FIND_IN_SET(user_id, %s) ORDER BY id DESC LIMIT %d', $table, $code, $like, $idList, $limit), ARRAY_A);
    }

    public static function cleanup_sessions(): void
    {
        global $wpdb;
        $days = max(1, (int) self::get('log_retention_days'));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < (UTC_TIMESTAMP() - INTERVAL %d DAY)', self::sessions_table(), $days));
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
