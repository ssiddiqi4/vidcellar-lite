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
 * Web-server rules for protected streaming, generated with this site's real
 * paths and domains (VidCellar → Content Protection → Server rules).
 *
 * The plugin is secure without them: every stream URL is validated in PHP.
 * The rules add defence in depth and speed:
 *   - deny direct access to the private media folder (required on nginx,
 *     where the .htaccess the plugin writes is ignored);
 *   - route /vcstream/ URLs straight to WordPress;
 *   - refuse foreign Referers at the edge, before PHP starts;
 *   - X-Accel-Redirect / X-Sendfile: PHP validates, the web server streams;
 *   - nginx auth_request: segments served from disk after a token check.
 */
class VidCellar_Server_Rules
{
    public static function private_root_dir(): string
    {
        return dirname(vidcellar_storage_dir()); // …/uploads/vidcellar-private
    }

    /** URL path of the private folder, e.g. /wp-content/uploads/vidcellar-private/ */
    private static function private_url_path(): string
    {
        $uploads = wp_upload_dir();
        return trailingslashit((string) wp_parse_url(trailingslashit($uploads['baseurl']) . 'vidcellar-private', PHP_URL_PATH));
    }

    private static function home_path(): string
    {
        return trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
    }

    private static function referer_regex(): string
    {
        $hosts = array_map(static function ($h) {
            return 0 === strpos($h, '*.') ? '([a-z0-9-]+\.)*' . preg_quote(substr($h, 2), '/') : '(www\.)?' . preg_quote(preg_replace('/^www\./', '', $h), '/');
        }, VidCellar_Security::allowed_hosts());
        return '^https?://(' . implode('|', array_unique($hosts)) . ')(:[0-9]+)?/';
    }

    public static function text(string $server): string
    {
        return 'apache' === $server ? self::apache() : self::nginx();
    }

    public static function apache(): string
    {
        $home = self::home_path();
        $private = ltrim(self::private_url_path(), '/');
        $homeRel = ltrim($home, '/');
        if ('' !== $homeRel && 0 === strpos($private, $homeRel)) {
            $private = substr($private, strlen($homeRel));
        }
        $clean = VidCellar_Security::clean_base();
        $videos = wp_normalize_path(vidcellar_storage_dir());
        $ref = self::referer_regex();
        $emptyRef = VidCellar_Security::get('allow_empty_referrer') ? '' : "\n# Refuse requests without a Referer as well (the plugin setting is OFF):\n# (uncomment if you also want it at the edge)\n# RewriteCond %{HTTP_REFERER} ^$\n# RewriteRule ^{$clean}/ - [F,L]\n";

        return implode(
            "\n",
            [
                '# ---------------------------------------------------------------------------',
                '# VidCellar content protection — Apache 2.4 (.htaccess in the WordPress root,',
                '# ABOVE the "# BEGIN WordPress" block). Generated for this site.',
                '# ---------------------------------------------------------------------------',
                '# BEGIN VidCellar',
                '<IfModule mod_rewrite.c>',
                'RewriteEngine On',
                'RewriteBase ' . $home,
                '',
                '# 1) Private media (originals, MP4s, HLS segments, keys material) is never',
                '#    served directly — only through the token-checked VidCellar endpoints.',
                'RewriteRule ^' . $private . ' - [F,L,NC]',
                '',
                '# 2) Anti-hotlinking at the edge: refuse stream requests whose Referer is a',
                '#    foreign site. (Empty Referers pass through to PHP, which applies the',
                '#    "Allow requests without a referrer" setting.)',
                'RewriteCond %{HTTP_REFERER} !^$',
                'RewriteCond %{HTTP_REFERER} !' . $ref . ' [NC]',
                'RewriteRule ^' . $clean . '/ - [F,L]',
                $emptyRef,
                '# 3) Clean stream URLs go straight to WordPress\' front controller',
                '#    (REQUEST_URI is preserved; VidCellar answers on init, before themes).',
                'RewriteRule ^' . $clean . '/ index.php [L,QSA]',
                '</IfModule>',
                '',
                '# Stream responses must never be compressed (it breaks byte ranges).',
                '<IfModule mod_deflate.c>',
                '  SetEnvIfNoCase Request_URI "/' . $clean . '/" no-gzip dont-vary',
                '</IfModule>',
                '# END VidCellar',
                '',
                '# ---------------------------------------------------------------------------',
                '# Optional: accelerated delivery with mod_xsendfile ("Accelerated delivery:',
                '# Apache X-Sendfile" in the plugin). These two directives are only allowed',
                '# in the server / <VirtualHost> configuration, not in .htaccess:',
                '#',
                '#   XSendFile On',
                '#   XSendFilePath ' . $videos,
                '# ---------------------------------------------------------------------------',
            ]
        );
    }

    public static function nginx(): string
    {
        $home = self::home_path();
        $private = self::private_url_path();
        $clean = VidCellar_Security::clean_base();
        $videos = trailingslashit(wp_normalize_path(vidcellar_storage_dir()));
        $hls = trailingslashit(wp_normalize_path(vidcellar_hls_dir()));
        $accel = (string) VidCellar_Security::get('accel_prefix');
        // Explicit host list (not `server_names`: repeating a server name
        // after that keyword is a fatal "conflicting parameter" error).
        $list = [];
        foreach (VidCellar_Security::allowed_hosts() as $h) {
            if (0 === strpos($h, '*.')) {
                $list[] = '*.' . substr($h, 2);
                $list[] = substr($h, 2);
            } elseif (filter_var($h, FILTER_VALIDATE_IP)) {
                $list[] = $h;
            } else {
                $bare = preg_replace('/^www\./', '', $h);
                $list[] = $bare;
                $list[] = 'www.' . $bare;
            }
        }
        $hosts = implode(' ', array_values(array_unique($list)));
        $blocked = VidCellar_Security::get('allow_empty_referrer') ? 'none ' : '';

        return implode(
            "\n",
            [
                '# ---------------------------------------------------------------------------',
                '# VidCellar content protection — nginx (inside your site\'s `server { }`).',
                '# Generated for this site. Reload nginx after editing: nginx -t && nginx -s reload',
                '# ---------------------------------------------------------------------------',
                '',
                '# 1) REQUIRED on nginx: private media is never served directly',
                '#    (nginx ignores the .htaccess file the plugin writes there).',
                'location ^~ ' . $private . ' {',
                '    deny all;',
                '    return 404;',
                '}',
                '',
                '# 2) Clean stream URLs → WordPress (VidCellar answers on init, before the theme).',
                '#    Anti-hotlinking at the edge: foreign Referers are refused before PHP runs.',
                'location ' . $home . $clean . '/ {',
                '    valid_referers ' . $blocked . $hosts . ';',
                '    if ($invalid_referer) { return 403; }',
                '    gzip off;',
                '    try_files /nonexistent ' . $home . 'index.php?$args;',
                '}',
                '',
                '# 3) Accelerated delivery ("Accelerated delivery: nginx X-Accel-Redirect").',
                '#    PHP validates the token, referrer and access, then hands the file to',
                '#    nginx, which streams it with Range support and frees the PHP worker.',
                'location ^~ ' . $accel . ' {',
                '    internal;',
                '    alias ' . $videos . ';',
                '    types { video/mp4 mp4 m4s; }',
                '    gzip off;',
                '}',
                '',
                '# 4) OPTIONAL — fastest: serve HLS segments from disk after an auth',
                '#    subrequest (PHP only checks the HMAC token, no file I/O in PHP).',
                '#    Requires --with-http_auth_request_module (included in most builds)',
                '#    and "Clean stream URLs" ON in the plugin. Adjust `fastcgi_pass` to your',
                '#    PHP-FPM socket/upstream. Place it ABOVE location 2.',
                '#',
                '# location ~ "^' . $home . $clean . '/(?<vc_id>[0-9]+)/(?<vc_label>[0-9]{3,4}p)/(?<vc_file>init\\.mp4|seg_[0-9]{5}\\.m4s)$" {',
                '#     valid_referers ' . $blocked . $hosts . ';',
                '#     if ($invalid_referer) { return 403; }',
                '#     auth_request /_vidcellar_auth;',
                '#     alias ' . $hls . '$vc_id/$vc_label/$vc_file;',
                '#     types { video/mp4 mp4 m4s; }',
                '#     add_header Cache-Control "private, max-age=86400" always;',
                '#     add_header Cross-Origin-Resource-Policy "same-site" always;',
                '#     gzip off;',
                '# }',
                '#',
                '# location = /_vidcellar_auth {',
                '#     internal;',
                '#     include fastcgi_params;',
                '#     fastcgi_pass unix:/run/php/php-fpm.sock;',
                '#     fastcgi_param SCRIPT_FILENAME $document_root' . $home . 'index.php;',
                '#     fastcgi_param REQUEST_URI ' . $home . 'wp-json/vidcellar/v1/stream/validate;',
                '#     fastcgi_param QUERY_STRING "";',
                '#     fastcgi_param REQUEST_METHOD GET;',
                '#     fastcgi_param CONTENT_LENGTH "";',
                '#     fastcgi_param HTTP_X_ORIGINAL_URI $request_uri;',
                '#     fastcgi_param HTTP_REFERER $http_referer;',
                '#     fastcgi_param HTTP_ORIGIN $http_origin;',
                '#     fastcgi_pass_request_body off;',
                '# }',
            ]
        );
    }

    /**
     * Deny file for the private folder (Apache 2.2 and 2.4, plus LiteSpeed).
     * Rewritten on upgrade only if it still has the plugin's old content.
     */
    public static function write_private_htaccess(): void
    {
        $dir = self::private_root_dir();
        if (! is_dir($dir)) {
            return;
        }
        $file = trailingslashit($dir) . '.htaccess';
        $wanted = "# VidCellar: private media is served only through signed, access-checked endpoints.\n"
            . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n"
            . "Options -Indexes\n";
        $current = is_file($file) ? (string) file_get_contents($file) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Small plugin-owned file.
        if ('' === $current || "Require all denied\n" === $current) {
            file_put_contents($file, $wanted); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin-owned deny file.
        }
    }

    /**
     * Is the private folder reachable over HTTP? Requests a file that the
     * plugin keeps there and reports the status code.
     *
     * @return array{status:string,code:int,url:string}
     */
    public static function probe_private_folder(): array
    {
        $dir = self::private_root_dir();
        $probe = trailingslashit($dir) . 'vc-probe.txt';
        if (! is_file($probe)) {
            file_put_contents($probe, "VidCellar private-folder probe. If you can read this in a browser, the folder is NOT protected.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin-owned probe file.
        }
        $uploads = wp_upload_dir();
        $url = trailingslashit($uploads['baseurl']) . 'vidcellar-private/vc-probe.txt';
        $res = wp_remote_get($url, ['timeout' => 8, 'sslverify' => false, 'redirection' => 0]);
        if (is_wp_error($res)) {
            return ['status' => 'unknown', 'code' => 0, 'url' => $url];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $exposed = 200 === $code && false !== strpos((string) wp_remote_retrieve_body($res), 'VidCellar private-folder probe');
        return ['status' => ($exposed ? 'exposed' : 'protected'), 'code' => $code, 'url' => $url];
    }
}
