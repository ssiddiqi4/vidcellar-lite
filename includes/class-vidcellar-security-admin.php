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

// The admin page reads plugin-owned tables for counts.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * VidCellar → Content Protection.
 */
class VidCellar_Security_Admin
{
    public const SLUG = 'vidcellar-protection';

    public static function init(): void
    {
        add_action('admin_menu', [__CLASS__, 'menu'], 20);
    }

    public static function menu(): void
    {
        add_submenu_page('vidcellar', 'Content Protection', 'Content Protection', 'manage_options', self::SLUG, [__CLASS__, 'render']);
    }

    private static function handle(): ?array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Each branch verifies its nonce first.
        if (isset($_POST['vidcellar_save_protection'])) {
            check_admin_referer('vidcellar_save_protection');
            $in = isset($_POST['vcs']) && is_array($_POST['vcs']) ? wp_unslash($_POST['vcs']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every key is sanitized by VidCellar_Security::sanitize().
            VidCellar_Security::save((array) $in);
            return ['success', 'Content protection settings saved.'];
        }
        if (isset($_POST['vidcellar_rotate_secret'])) {
            check_admin_referer('vidcellar_rotate_secret');
            VidCellar_Security::rotate_secret();
            return ['success', 'Signing secret rotated. Every stream link, playlist and key URL issued before now has stopped working; viewers who are watching reconnect automatically.'];
        }
        if (isset($_POST['vidcellar_encrypt_all'])) {
            check_admin_referer('vidcellar_encrypt_all');
            global $wpdb;
            $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE abr_status = 'ready' AND abr_provider = 'local' AND hls_encrypted = 0 ORDER BY id ASC LIMIT 500", vidcellar_videos_table()));
            $ok = 0;
            $skipped = [];
            foreach ((array) $ids as $i => $id) {
                $r = VidCellar_HLS_Crypto::schedule((int) $id);
                if (is_wp_error($r)) {
                    $skipped[] = '#' . (int) $id . ' (' . $r->get_error_message() . ')';
                } else {
                    $ok++;
                }
            }
            $msg = sprintf('Encryption queued for %d video(s). Progress is shown on VidCellar → Videos.', $ok);
            if ($skipped) {
                $msg .= ' Skipped: ' . implode('; ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? ' …' : '');
            }
            return [$skipped && ! $ok ? 'warning' : 'success', $msg];
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return null;
    }

    public static function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Forbidden');
        }
        $notice = self::handle();
        $s = VidCellar_Security::settings();
        global $wpdb;
        $table = vidcellar_videos_table();
        $counts = $wpdb->get_row($wpdb->prepare("SELECT SUM(abr_status = 'ready' AND abr_provider = 'local') AS hls, SUM(abr_status = 'ready' AND abr_provider = 'local' AND hls_encrypted = 1) AS enc FROM %i", $table), ARRAY_A);
        $hlsCount = (int) ($counts['hls'] ?? 0);
        $encCount = (int) ($counts['enc'] ?? 0);
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab switch only.
        $base = admin_url('admin.php?page=' . self::SLUG);
        $f = static function ($key) { return 'vcs[' . $key . ']'; };
        ?>
        <div class="wrap">
            <h1>Content Protection</h1>
            <?php if ($notice) : ?>
                <div class="notice notice-<?php echo esc_attr($notice[0]); ?> is-dismissible"><p><?php echo esc_html($notice[1]); ?></p></div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper" style="max-width:980px;">
                <?php foreach (['settings' => 'Settings', 'server' => 'Server rules', 'sessions' => 'Viewer sessions'] as $key => $label) : ?>
                    <a href="<?php echo esc_url(add_query_arg('tab', $key, $base)); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ('settings' === $tab) : ?>
                <?php self::status_card($s, $hlsCount, $encCount); ?>
                <form method="post">
                    <?php wp_nonce_field('vidcellar_save_protection'); ?>
                    <?php self::hidden_except($s, ['hls_encryption', 'block_mp4_when_encrypted', 'require_token', 'token_ttl', 'bind_ip', 'ip_header', 'referrer_check', 'allow_empty_referrer', 'allowed_domains', 'session_rate_limit', 'clean_urls', 'accel', 'accel_prefix', 'watermark_mode', 'wm_fields', 'wm_interval_min', 'wm_interval_max', 'wm_opacity_min', 'wm_opacity_max', 'wm_size', 'wm_color', 'wm_guest_label', 'wm_disable_pip', 'wm_tamper_pause', 'log_sessions', 'log_retention_days']); ?>

                    <div class="vc-sec-card">
                        <h2>1. Encrypted HLS (AES-128)</h2>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($f('hls_encryption')); ?>" value="1" <?php checked($s['hls_encryption']); ?>> Encrypt every HLS segment with AES-128</label></p>
                        <p class="description">New uploads are encrypted before they are published. Segment files on disk, in your CDN and in the browser's network panel are ciphertext; download extensions that grab .m3u8/.ts/.m4s files get unplayable data. Keys are issued only to a viewer holding a valid signed link, and every rendition has its own key.</p>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($f('block_mp4_when_encrypted')); ?>" value="1" <?php checked($s['block_mp4_when_encrypted']); ?>> Encrypted stream only — refuse the progressive MP4 for videos with an encrypted ladder</label></p>
                        <p class="description">Recommended. Otherwise the MP4 fallback is a plain file a downloader can save. Browsers without HLS support (very rare today) then cannot play encrypted videos.</p>
                        <?php if ($hlsCount > $encCount) : ?>
                            <p><strong><?php echo (int) ($hlsCount - $encCount); ?></strong> of <?php echo (int) $hlsCount; ?> HLS videos are not encrypted yet.</p>
                        <?php endif; ?>
                    </div>

                    <div class="vc-sec-card">
                        <h2>2. Signed, short-lived links</h2>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($f('require_token')); ?>" value="1" <?php checked($s['require_token']); ?>> Require signed links for every playlist, segment, key and MP4 request</label></p>
                        <p class="description">The page itself contains no video URL. When a viewer presses play, the player asks the site for a session; it receives HMAC-SHA256-signed URLs that expire and refreshes them in the background (which re-checks access each time).</p>
                        <table class="form-table" role="presentation">
                            <tr><th scope="row"><label for="vcs-ttl">Link lifetime</label></th>
                                <td><input id="vcs-ttl" type="number" min="60" max="21600" step="30" name="<?php echo esc_attr($f('token_ttl')); ?>" value="<?php echo esc_attr((string) $s['token_ttl']); ?>" class="small-text"> seconds
                                <p class="description">Default 600 (10 minutes). Safari/iOS native playback cannot swap links mid-stream, so it gets a lifetime that covers the video (1.5× its length + 10 min, max 6 h).</p></td></tr>
                            <tr><th scope="row">Network binding</th>
                                <td><label><input type="checkbox" name="<?php echo esc_attr($f('bind_ip')); ?>" value="1" <?php checked($s['bind_ip']); ?>> Bind links to the viewer's network (/24 IPv4, /64 IPv6)</label>
                                <p class="description">A copied link stops working from another network. Viewers whose phone hops between Wi-Fi and mobile data reconnect automatically.</p></td></tr>
                            <tr><th scope="row"><label for="vcs-iph">Client IP source</label></th>
                                <td><select id="vcs-iph" name="<?php echo esc_attr($f('ip_header')); ?>">
                                    <?php foreach (['' => 'REMOTE_ADDR (direct connection — default)', 'HTTP_CF_CONNECTING_IP' => 'Cloudflare: CF-Connecting-IP', 'HTTP_X_FORWARDED_FOR' => 'Load balancer: X-Forwarded-For', 'HTTP_X_REAL_IP' => 'Reverse proxy: X-Real-IP', 'HTTP_TRUE_CLIENT_IP' => 'Akamai / Cloudflare Enterprise: True-Client-IP'] as $val => $label) : ?>
                                        <option value="<?php echo esc_attr($val); ?>" <?php selected($s['ip_header'], $val); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Only choose a header your proxy always sets — clients can forge it otherwise. Used for network binding, the watermark and the session log. Detected now: <code><?php echo esc_html(VidCellar_Security::client_ip() ?: 'unknown'); ?></code></p></td></tr>
                        </table>
                    </div>

                    <div class="vc-sec-card">
                        <h2>3. Domain &amp; referrer restrictions (anti-hotlinking)</h2>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($f('referrer_check')); ?>" value="1" <?php checked($s['referrer_check']); ?>> Only answer stream requests from allowed websites (Origin / Referer check, CORS)</label></p>
                        <p><label><input type="checkbox" name="<?php echo esc_attr($f('allow_empty_referrer')); ?>" value="1" <?php checked($s['allow_empty_referrer']); ?>> Allow requests without a referrer</label></p>
                        <p class="description">Keep on unless you are sure: Safari's native player, privacy extensions and some company proxies strip the header. Signed links still protect these requests.</p>
                        <table class="form-table" role="presentation">
                            <tr><th scope="row"><label for="vcs-domains">Additional allowed domains</label></th>
                                <td><textarea id="vcs-domains" name="<?php echo esc_attr($f('allowed_domains')); ?>" rows="3" class="large-text code" placeholder="partner.example.com&#10;*.example.org"><?php echo esc_textarea((string) $s['allowed_domains']); ?></textarea>
                                <p class="description">One per line; <code>*.example.com</code> allows every subdomain. This site (<code><?php echo esc_html(implode(', ', array_slice(VidCellar_Security::allowed_hosts(), 0, 2))); ?></code>) is always allowed. With no extra domains, responses also carry <code>Cross-Origin-Resource-Policy: same-site</code>, which stops other sites from embedding the media at all.</p></td></tr>
                            <tr><th scope="row"><label for="vcs-rl">Session rate limit</label></th>
                                <td><input id="vcs-rl" type="number" min="10" max="5000" name="<?php echo esc_attr($f('session_rate_limit')); ?>" value="<?php echo esc_attr((string) $s['session_rate_limit']); ?>" class="small-text"> playback sessions per IP per minute</td></tr>
                        </table>
                    </div>

                    <div class="vc-sec-card">
                        <h2>4. Dynamic watermark</h2>
                        <table class="form-table" role="presentation">
                            <tr><th scope="row"><label for="vcs-wm">Show on</label></th>
                                <td><select id="vcs-wm" name="<?php echo esc_attr($f('watermark_mode')); ?>">
                                    <option value="protected" <?php selected($s['watermark_mode'], 'protected'); ?>>Protected videos (members-only or paid — VidCellar Pro)</option>
                                    <option value="logged_in" <?php selected($s['watermark_mode'], 'logged_in'); ?>>Every video, for logged-in viewers</option>
                                    <option value="all" <?php selected($s['watermark_mode'], 'all'); ?>>Every video, for everyone</option>
                                    <option value="off" <?php selected($s['watermark_mode'], 'off'); ?>>Off</option>
                                </select></td></tr>
                            <tr><th scope="row">Text</th>
                                <td><div class="vc-sec-grid">
                                    <?php foreach (['email' => 'Email address', 'username' => 'Username', 'name' => 'Display name', 'ip' => 'IP address', 'time' => 'Live date & time', 'code' => 'Session ID (traceable)', 'site' => 'Site domain'] as $key => $label) : ?>
                                        <label><input type="checkbox" name="<?php echo esc_attr($f('wm_fields')); ?>[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, (array) $s['wm_fields'], true)); ?>> <?php echo esc_html($label); ?></label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description">Rendered on a canvas over the video, inside fullscreen too. Guests are labelled <input type="text" name="<?php echo esc_attr($f('wm_guest_label')); ?>" value="<?php echo esc_attr((string) $s['wm_guest_label']); ?>" class="small-text" style="width:90px;">.</p></td></tr>
                            <tr><th scope="row">Movement</th>
                                <td>Jump to a random position every <input type="number" min="2" max="120" name="<?php echo esc_attr($f('wm_interval_min')); ?>" value="<?php echo esc_attr((string) $s['wm_interval_min']); ?>" class="small-text"> – <input type="number" min="2" max="300" name="<?php echo esc_attr($f('wm_interval_max')); ?>" value="<?php echo esc_attr((string) $s['wm_interval_max']); ?>" class="small-text"> seconds,
                                with an opacity between <input type="number" min="0.05" max="1" step="0.05" name="<?php echo esc_attr($f('wm_opacity_min')); ?>" value="<?php echo esc_attr((string) $s['wm_opacity_min']); ?>" class="small-text"> and <input type="number" min="0.05" max="1" step="0.05" name="<?php echo esc_attr($f('wm_opacity_max')); ?>" value="<?php echo esc_attr((string) $s['wm_opacity_max']); ?>" class="small-text">.</td></tr>
                            <tr><th scope="row">Look</th>
                                <td><label>Size <select name="<?php echo esc_attr($f('wm_size')); ?>"><?php foreach (['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large'] as $k => $l) : ?><option value="<?php echo esc_attr($k); ?>" <?php selected($s['wm_size'], $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select></label>
                                &nbsp; <label>Colour <input type="color" name="<?php echo esc_attr($f('wm_color')); ?>" value="<?php echo esc_attr((string) $s['wm_color']); ?>"></label></td></tr>
                            <tr><th scope="row">Hardening</th>
                                <td><label><input type="checkbox" name="<?php echo esc_attr($f('wm_disable_pip')); ?>" value="1" <?php checked($s['wm_disable_pip']); ?>> Disable Picture-in-Picture on watermarked videos (the PiP window cannot show overlays)</label><br>
                                <label><input type="checkbox" name="<?php echo esc_attr($f('wm_tamper_pause')); ?>" value="1" <?php checked($s['wm_tamper_pause']); ?>> Pause playback if the watermark is removed or hidden with developer tools</label>
                                <p class="description">On iPhone, fullscreen uses a full-window player instead of the system player, because the system player cannot show the watermark.</p></td></tr>
                        </table>
                    </div>

                    <div class="vc-sec-card">
                        <h2>5. Delivery</h2>
                        <table class="form-table" role="presentation">
                            <tr><th scope="row">Clean stream URLs</th>
                                <td><label><input type="checkbox" name="<?php echo esc_attr($f('clean_urls')); ?>" value="1" <?php checked($s['clean_urls']); ?>> Use <code><?php echo esc_html(home_url('/' . VidCellar_Security::clean_base() . '/12/720p/seg_00001.m4s')); ?></code> style URLs</label>
                                <p class="description">Works with standard WordPress permalinks. Needed for the nginx auth_request rule and makes CDN/WAF rules simpler.</p></td></tr>
                            <tr><th scope="row"><label for="vcs-accel">Accelerated delivery</label></th>
                                <td><select id="vcs-accel" name="<?php echo esc_attr($f('accel')); ?>">
                                    <option value="off" <?php selected($s['accel'], 'off'); ?>>Off — PHP streams the bytes (works everywhere)</option>
                                    <option value="nginx" <?php selected($s['accel'], 'nginx'); ?>>nginx X-Accel-Redirect</option>
                                    <option value="apache" <?php selected($s['accel'], 'apache'); ?>>Apache mod_xsendfile (X-Sendfile)</option>
                                    <option value="litespeed" <?php selected($s['accel'], 'litespeed'); ?>>LiteSpeed X-LiteSpeed-Location</option>
                                </select>
                                &nbsp;<label>Internal prefix <input type="text" name="<?php echo esc_attr($f('accel_prefix')); ?>" value="<?php echo esc_attr((string) $s['accel_prefix']); ?>" class="regular-text code" style="max-width:180px;"></label>
                                <p class="description">PHP validates the token, referrer and access, then hands the file to the web server. Turn on only after adding the matching rule from the <a href="<?php echo esc_url(add_query_arg('tab', 'server', $base)); ?>">Server rules</a> tab — otherwise segments return 404.</p></td></tr>
                            <tr><th scope="row">Session log</th>
                                <td><label><input type="checkbox" name="<?php echo esc_attr($f('log_sessions')); ?>" value="1" <?php checked($s['log_sessions']); ?>> Log playback sessions (session ID, account, IP, time) for</label> <input type="number" min="1" max="365" name="<?php echo esc_attr($f('log_retention_days')); ?>" value="<?php echo esc_attr((string) $s['log_retention_days']); ?>" class="small-text"> days
                                <p class="description">Lets you trace a leaked recording from the session ID in its watermark. Mention this log in your privacy policy.</p></td></tr>
                        </table>
                    </div>
                    <?php submit_button('Save Content Protection Settings', 'primary', 'vidcellar_save_protection'); ?>
                </form>

                <div class="vc-sec-card">
                    <h2>Maintenance</h2>
                    <form method="post" style="display:inline-block;margin-right:12px;">
                        <?php wp_nonce_field('vidcellar_encrypt_all'); ?>
                        <?php submit_button(sprintf('Encrypt all existing HLS videos (%d)', max(0, $hlsCount - $encCount)), 'secondary', 'vidcellar_encrypt_all', false, $hlsCount > $encCount ? [] : ['disabled' => 'disabled']); ?>
                    </form>
                    <form method="post" style="display:inline-block;" onsubmit="return window.confirm('Revoke every stream link in circulation? Viewers who are watching reconnect automatically.');">
                        <?php wp_nonce_field('vidcellar_rotate_secret'); ?>
                        <?php submit_button('Revoke all links (rotate signing secret)', 'delete', 'vidcellar_rotate_secret', false); ?>
                    </form>
                    <p class="description">Encryption runs in the background, a few seconds at a time; viewers keep watching the current version until each video's encrypted ladder is complete. Videos whose segments were offloaded to cloud storage need "Rebuild HLS".</p>
                </div>

            <?php elseif ('server' === $tab) : ?>
                <?php $probe = VidCellar_Server_Rules::probe_private_folder(); ?>
                <div class="vc-sec-card">
                    <h2>Private folder check</h2>
                    <?php if ('exposed' === $probe['status']) : ?>
                        <p class="vc-sec-bad"><strong>✗ Exposed.</strong> <code><?php echo esc_html($probe['url']); ?></code> is readable over HTTP. On nginx, add rule 1 below and reload nginx. Until then, uploaded originals and MP4s could be downloaded by anyone who guesses a file name.</p>
                    <?php elseif ('protected' === $probe['status']) : ?>
                        <p class="vc-sec-ok"><strong>✓ Protected.</strong> Direct requests to the private media folder are refused (HTTP <?php echo (int) $probe['code']; ?>).</p>
                    <?php else : ?>
                        <p class="vc-sec-warn"><strong>?</strong> The site could not request <code><?php echo esc_html($probe['url']); ?></code> from itself (loopback blocked). Open it in a private browser window: you should get 403 or 404.</p>
                    <?php endif; ?>
                </div>
                <div class="vc-sec-card">
                    <h2>nginx</h2>
                    <p>Add inside this site's <code>server { }</code> block, then <code>nginx -t &amp;&amp; nginx -s reload</code>. Rule 1 is required on nginx; the rest are optional speed and defence-in-depth.</p>
                    <pre><?php echo esc_html(VidCellar_Server_Rules::nginx()); ?></pre>
                </div>
                <div class="vc-sec-card">
                    <h2>Apache / LiteSpeed (.htaccess)</h2>
                    <p>The plugin already protects the private folder with its own <code>.htaccess</code>. Add these rules to the <code>.htaccess</code> in the WordPress root, above <code># BEGIN WordPress</code>, for edge anti-hotlinking and faster routing.</p>
                    <pre><?php echo esc_html(VidCellar_Server_Rules::apache()); ?></pre>
                </div>
                <div class="vc-sec-card">
                    <h2>REST endpoints</h2>
                    <table class="widefat striped">
                        <tbody>
                            <tr><td><code>POST <?php echo esc_html(rest_url('vidcellar/v1/stream/session')); ?></code></td><td>Access check → short-lived signed URLs, watermark identity. Body: <code>{"video_id":12}</code>. 401/403 returns the paywall card.</td></tr>
                            <tr><td><code>GET <?php echo esc_html(rest_url('vidcellar/v1/hls/key/{id}/{720p}?vc_tk=…')); ?></code></td><td>AES-128 key exchange (16 bytes). Token + referrer + access re-check.</td></tr>
                            <tr><td><code>GET <?php echo esc_html(rest_url('vidcellar/v1/stream/validate')); ?></code></td><td>Fragment validation for nginx <code>auth_request</code> (header <code>X-Original-URI</code>): 204 allow / 403 deny.</td></tr>
                            <tr><td><code>GET <?php echo esc_html(rest_url('vidcellar/v1/stream/server-rules?server=nginx|apache')); ?></code></td><td>These rules as JSON (administrators only).</td></tr>
                        </tbody>
                    </table>
                </div>

            <?php elseif ('sessions' === $tab) : ?>
                <?php
                $q = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
                $rows = VidCellar_Security::find_sessions($q, 100);
                ?>
                <div class="vc-sec-card">
                    <h2>Viewer sessions</h2>
                    <p>Every playback session gets a short ID that the watermark shows as <code>ID ABCD-1234</code>. Paste the ID from a leaked recording to see who watched it, from which IP, and when. You can also search by username, email or IP.</p>
                    <form method="get">
                        <input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>">
                        <input type="hidden" name="tab" value="sessions">
                        <input type="search" name="q" value="<?php echo esc_attr($q); ?>" class="regular-text" placeholder="ABCD-1234, user, email or IP">
                        <?php submit_button('Search', 'secondary', '', false); ?>
                    </form>
                    <table class="widefat striped" style="margin-top:12px;">
                        <thead><tr><th>Session ID</th><th>Video</th><th>Viewer</th><th>IP</th><th>Started (UTC)</th><th>Browser</th></tr></thead>
                        <tbody>
                        <?php if (! $rows) : ?>
                            <tr><td colspan="6">No sessions found.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $row) :
                            $u = (int) $row['user_id'] ? get_userdata((int) $row['user_id']) : null;
                            $v = vidcellar_get_video((int) $row['video_id'], false);
                            ?>
                            <tr>
                                <td><code><?php echo esc_html($row['code']); ?></code></td>
                                <td><?php echo esc_html($v ? $v['title'] : '#' . (int) $row['video_id']); ?></td>
                                <td><?php echo $u ? esc_html($u->user_login . ' <' . $u->user_email . '>') : 'Guest'; ?></td>
                                <td><code><?php echo esc_html($row['ip']); ?></code></td>
                                <td><?php echo esc_html($row['created_at']); ?></td>
                                <td><small><?php echo esc_html(wp_trim_words((string) $row['user_agent'], 8, '…')); ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /** Status overview at the top of the settings tab. */
    private static function status_card(array $s, int $hlsCount, int $encCount): void
    {
        $items = [
            ['AES-128 encryption', $s['hls_encryption'] ? ($hlsCount && $encCount < $hlsCount ? 'warn' : 'ok') : 'bad', $s['hls_encryption'] ? sprintf('%d / %d HLS videos encrypted', $encCount, $hlsCount) : 'Off'],
            ['Signed links', $s['require_token'] ? 'ok' : 'bad', $s['require_token'] ? sprintf('On · %s lifetime', human_time_diff(0, (int) $s['token_ttl'])) : 'Off — playlists are reachable by plain URL'],
            ['Anti-hotlinking', $s['referrer_check'] ? 'ok' : 'warn', $s['referrer_check'] ? 'Origin/Referer allow-list' . ($s['allow_empty_referrer'] ? ' (empty referrer allowed)' : ' (strict)') : 'Off'],
            ['MP4 fallback', $s['block_mp4_when_encrypted'] ? 'ok' : 'warn', $s['block_mp4_when_encrypted'] ? 'Blocked for encrypted videos' : 'Available — downloadable by authorised viewers'],
            ['Watermark', 'off' === $s['watermark_mode'] ? 'warn' : 'ok', ucfirst(str_replace('_', ' ', (string) $s['watermark_mode']))],
            ['OpenSSL', function_exists('openssl_encrypt') ? 'ok' : 'bad', function_exists('openssl_encrypt') ? 'Available' : 'Missing — encryption cannot run'],
        ];
        ?>
        <div class="vc-sec-card">
            <h2>Status</h2>
            <table class="widefat striped" style="max-width:760px;">
                <tbody>
                <?php foreach ($items as $it) : ?>
                    <tr>
                        <td style="width:200px;"><strong><?php echo esc_html($it[0]); ?></strong></td>
                        <td class="vc-sec-<?php echo esc_attr($it[1]); ?>"><?php echo esc_html(('ok' === $it[1] ? '✓ ' : ('warn' === $it[1] ? '! ' : '✗ ')) . $it[2]); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description" style="margin-top:10px;">This is strong access control and forensic tracing, not studio DRM (Widevine / FairPlay): no web technology can stop someone from filming their own screen. The watermark makes such recordings traceable to the account and session.</p>
        </div>
        <?php
    }

    /**
     * Each tab saves the whole settings array; keep the values of fields
     * that live on other tabs.
     */
    private static function hidden_except(array $s, array $visible): void
    {
        foreach ($s as $key => $value) {
            if (in_array($key, $visible, true)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    echo '<input type="hidden" name="vcs[' . esc_attr($key) . '][]" value="' . esc_attr((string) $item) . '">';
                }
            } else {
                echo '<input type="hidden" name="vcs[' . esc_attr($key) . ']" value="' . esc_attr((string) $value) . '">';
            }
        }
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
