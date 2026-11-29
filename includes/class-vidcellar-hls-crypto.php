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

// Segment encryption reads and writes plugin-owned private media files.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename

/**
 * AES-128 HLS encryption (2.2.0).
 *
 * Every media segment of every rendition is encrypted with AES-128-CBC and
 * PKCS#7 padding — HLS `METHOD=AES-128`, which Safari/iOS play natively and
 * hls.js decrypts (WebCrypto, software fallback). Segment files on disk, on
 * a CDN and in the browser's network log are ciphertext; the key is only
 * handed out by the key endpoint to a viewer holding a valid stream token.
 *
 * Keys
 *   videos.hls_key holds a random 256-bit seed per video. The key of each
 *   rendition is HMAC-SHA256(seed, "hls-key|720p")[0..16], so renditions
 *   never share a key. The IV of each segment is its media sequence number
 *   (the HLS default when EXT-X-KEY has no IV attribute), so no two segments
 *   of a rendition share an IV. Rebuilding HLS rotates the seed.
 *
 * Init segment
 *   init.mp4 (fMP4 header: codec parameters, no media samples) stays clear.
 *   EXT-X-KEY is written *after* EXT-X-MAP, which by the HLS spec means the
 *   map is not encrypted, so no IV is required for it.
 *
 * Process
 *   Runs in short, resumable steps (a time budget per tick). Encrypted
 *   copies are written to hls/{id}/_enc/{label}/ and swapped in only when
 *   every rendition is complete, so viewers never see a half-encrypted
 *   ladder. New encodes are encrypted before the master playlist is
 *   published; existing libraries are converted with "Encrypt HLS".
 */
class VidCellar_HLS_Crypto
{
    public const TICK_HOOK = 'vidcellar_hls_encrypt_tick';
    private const STAGE = '_enc';

    public static function init(): void
    {
        add_action(self::TICK_HOOK, [__CLASS__, 'tick'], 10, 1);
        // Rebuilding or deleting HLS throws the old keys away.
        add_action('vidcellar_abr_purged', [__CLASS__, 'forget_keys'], 5, 1);
    }

    /** Encrypt new HLS ladders? */
    public static function wanted(): bool
    {
        return (bool) VidCellar_Security::get('hls_encryption') && function_exists('openssl_encrypt');
    }

    public static function is_encrypted(array $video): bool
    {
        return ! empty($video['hls_encrypted']) && 64 === strlen((string) ($video['hls_key'] ?? ''));
    }

    /** 16-byte key for one rendition, or '' when the video is not encrypted. */
    public static function key_for(array $video, string $label): string
    {
        if (! self::is_encrypted($video) || ! preg_match('/^\d{3,4}p$/', $label)) {
            return '';
        }
        return self::derive((string) $video['hls_key'], $label);
    }

    private static function derive(string $seedHex, string $label): string
    {
        $seed = (string) hex2bin($seedHex);
        return substr(hash_hmac('sha256', 'hls-key|' . $label, $seed, true), 0, 16);
    }

    /** IV for a media sequence number: 128-bit big-endian (HLS default). */
    public static function iv(int $sequence): string
    {
        return str_repeat("\0", 8) . pack('N2', ($sequence >> 32) & 0xFFFFFFFF, $sequence & 0xFFFFFFFF);
    }

    public static function forget_keys(int $videoId): void
    {
        if (vidcellar_get_video($videoId, false)) {
            vidcellar_update_video($videoId, ['hls_key' => '', 'hls_encrypted' => 0]);
        }
        VidCellar_FFmpeg::unschedule(self::TICK_HOOK, [$videoId]);
        delete_option('vidcellar_hls_encrypt_lock_' . $videoId);
    }

    // ------------------------------------------------------------------
    // Scheduling (existing ladders)
    // ------------------------------------------------------------------

    /**
     * Queue encryption of an already published, unencrypted local ladder.
     *
     * @return true|WP_Error
     */
    public static function schedule(int $videoId)
    {
        $video = vidcellar_get_video($videoId, false);
        if (! $video || 'ready' !== ($video['abr_status'] ?? '') || 'local' !== ($video['abr_provider'] ?? 'local')) {
            return new WP_Error('vc_enc_state', 'Only ready, locally built HLS ladders can be encrypted.');
        }
        if (self::is_encrypted($video)) {
            return new WP_Error('vc_enc_done', 'This video is already encrypted.');
        }
        $missing = self::missing_segments($videoId);
        if ($missing) {
            return new WP_Error('vc_enc_offloaded', sprintf('%d segment files are no longer on this server (offloaded to cloud storage). Use "Rebuild HLS" to produce a new, encrypted ladder.', $missing));
        }
        if (! function_exists('openssl_encrypt')) {
            return new WP_Error('vc_enc_openssl', 'The PHP OpenSSL extension is required for HLS encryption.');
        }
        wp_mkdir_p(self::stage_dir($videoId));
        VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], 2);
        return true;
    }

    public static function in_progress(int $videoId): bool
    {
        return is_dir(self::stage_dir($videoId));
    }

    /** Background step for existing ladders. */
    public static function tick($videoId, float $budget = 20.0): void
    {
        $videoId = absint($videoId);
        $lock = 'vidcellar_hls_encrypt_lock_' . $videoId;
        if (! add_option($lock, time(), '', false)) {
            if (time() - (int) get_option($lock, 0) < 120) {
                return;
            }
            delete_option($lock);
            if (! add_option($lock, time(), '', false)) {
                return;
            }
        }
        try {
            $video = vidcellar_get_video($videoId, false);
            if (! $video || 'ready' !== ($video['abr_status'] ?? '') || ! self::in_progress($videoId)) {
                return;
            }
            $result = self::step($videoId, $budget);
            if ('continue' === $result) {
                VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], 2);
            } elseif (is_wp_error($result)) {
                VidCellar_ABR::set_video_state($videoId, 'ready', 'Encryption failed: ' . $result->get_error_message());
                self::delete_stage($videoId);
            }
        } finally {
            delete_option($lock);
        }
    }

    // ------------------------------------------------------------------
    // Work
    // ------------------------------------------------------------------

    private static function stage_dir(int $videoId): string
    {
        return trailingslashit(vidcellar_hls_video_dir($videoId)) . self::STAGE;
    }

    private static function delete_stage(int $videoId): void
    {
        VidCellar_FFmpeg::delete_dir_within(self::stage_dir($videoId), vidcellar_hls_dir());
    }

    /** Rendition folders of a ladder (only NNNp names). */
    private static function labels(int $videoId): array
    {
        $labels = [];
        foreach ((array) glob(vidcellar_hls_video_dir($videoId) . '/*', GLOB_ONLYDIR) as $dir) {
            $label = basename((string) $dir);
            if (preg_match('/^\d{3,4}p$/', $label) && is_file($dir . '/index.m3u8')) {
                $labels[] = $label;
            }
        }
        return $labels;
    }

    /**
     * Parse a rendition playlist.
     *
     * @return array{sequence:int,segments:string[],encrypted:bool,lines:string[]}
     */
    private static function parse_playlist(string $path): array
    {
        $lines = preg_split('/\r?\n/', (string) file_get_contents($path));
        $out = ['sequence' => 0, 'segments' => [], 'encrypted' => false, 'lines' => $lines];
        foreach ($lines as $line) {
            if (0 === strpos($line, '#EXT-X-MEDIA-SEQUENCE:')) {
                $out['sequence'] = (int) substr($line, 22);
            } elseif (0 === strpos($line, '#EXT-X-KEY:') && false === strpos($line, 'METHOD=NONE')) {
                $out['encrypted'] = true;
            } elseif ('' !== $line && '#' !== $line[0]) {
                $out['segments'][] = basename($line);
            }
        }
        return $out;
    }

    private static function missing_segments(int $videoId): int
    {
        $missing = 0;
        foreach (self::labels($videoId) as $label) {
            $dir = vidcellar_hls_video_dir($videoId) . '/' . $label;
            foreach (self::parse_playlist($dir . '/index.m3u8')['segments'] as $seg) {
                if (! is_file($dir . '/' . $seg)) {
                    $missing++;
                }
            }
        }
        return $missing;
    }

    /**
     * Progress of a running encryption (0–100), or null when none runs.
     */
    public static function progress(int $videoId): ?int
    {
        $stage = self::stage_dir($videoId);
        if (! is_dir($stage)) {
            return null;
        }
        $total = 0;
        $done = 0;
        foreach (self::labels($videoId) as $label) {
            $total += count(self::parse_playlist(vidcellar_hls_video_dir($videoId) . '/' . $label . '/index.m3u8')['segments']);
            $done += count((array) glob($stage . '/' . $label . '/seg_*.m4s'));
        }
        return $total > 0 ? (int) min(99, floor($done / $total * 100)) : 0;
    }

    /**
     * Encrypt as much as fits in $budget seconds.
     *
     * @return string|WP_Error 'done' | 'continue'
     */
    public static function step(int $videoId, float $budget = 15.0)
    {
        $deadline = microtime(true) + $budget;
        $video = vidcellar_get_video($videoId, false);
        if (! $video) {
            return new WP_Error('vc_enc_missing', 'Video not found.');
        }
        if (! function_exists('openssl_encrypt')) {
            return new WP_Error('vc_enc_openssl', 'The PHP OpenSSL extension is required for HLS encryption.');
        }
        $seed = (string) ($video['hls_key'] ?? '');
        if (64 !== strlen($seed) || ! ctype_xdigit($seed)) {
            $seed = bin2hex(random_bytes(32));
            vidcellar_update_video($videoId, ['hls_key' => $seed, 'hls_encrypted' => 0]);
        }

        $base = vidcellar_hls_video_dir($videoId);
        $stage = self::stage_dir($videoId);
        if (! wp_mkdir_p($stage)) {
            return new WP_Error('vc_enc_dir', 'Could not create the encryption work folder.');
        }

        $labels = self::labels($videoId);
        if (! $labels) {
            return new WP_Error('vc_enc_empty', 'No renditions to encrypt.');
        }

        $done = 0; // segments encrypted in this call: always make progress
        foreach ($labels as $label) {
            $src = $base . '/' . $label;
            $dst = $stage . '/' . $label;
            $pl = self::parse_playlist($src . '/index.m3u8');
            if ($pl['encrypted']) {
                return new WP_Error('vc_enc_already', $label . ' is already encrypted.');
            }
            if (is_file($dst . '/index.m3u8')) {
                continue; // This rendition is finished.
            }
            if (! wp_mkdir_p($dst)) {
                return new WP_Error('vc_enc_dir', 'Could not create the encryption work folder.');
            }
            $key = self::derive($seed, $label);

            if (is_file($src . '/init.mp4') && ! is_file($dst . '/init.mp4') && ! copy($src . '/init.mp4', $dst . '/init.mp4')) {
                return new WP_Error('vc_enc_copy', 'Could not copy the init segment of ' . $label . '.');
            }
            foreach ($pl['segments'] as $i => $seg) {
                if (! preg_match('/^seg_\d{5}\.m4s$/', $seg)) {
                    return new WP_Error('vc_enc_name', 'Unexpected segment name in ' . $label . '.');
                }
                if (is_file($dst . '/' . $seg)) {
                    continue;
                }
                if ($done > 0 && microtime(true) > $deadline) {
                    return 'continue';
                }
                $plain = @file_get_contents($src . '/' . $seg);
                if (false === $plain) {
                    return new WP_Error('vc_enc_read', 'Segment ' . $label . '/' . $seg . ' is missing on this server.');
                }
                $cipher = openssl_encrypt($plain, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, self::iv($pl['sequence'] + $i));
                if (false === $cipher) {
                    return new WP_Error('vc_enc_cipher', 'OpenSSL could not encrypt ' . $label . '/' . $seg . '.');
                }
                $tmp = $dst . '/' . $seg . '.tmp';
                if (false === file_put_contents($tmp, $cipher) || ! rename($tmp, $dst . '/' . $seg)) {
                    wp_delete_file($tmp);
                    return new WP_Error('vc_enc_write', 'Could not write encrypted segments (disk full?).');
                }
                $done++;
            }

            // Playlist last: its presence marks the rendition complete.
            $out = [];
            $keyLine = '#EXT-X-KEY:METHOD=AES-128,URI="key"';
            $inserted = false;
            foreach ($pl['lines'] as $line) {
                $out[] = $line;
                if (! $inserted && 0 === strpos($line, '#EXT-X-MAP:')) {
                    $out[] = $keyLine;
                    $inserted = true;
                }
            }
            if (! $inserted) {
                // No init segment (MPEG-TS): the key goes before the first segment.
                $out = [];
                foreach ($pl['lines'] as $line) {
                    if (! $inserted && 0 === strpos($line, '#EXTINF:')) {
                        $out[] = $keyLine;
                        $inserted = true;
                    }
                    $out[] = $line;
                }
            }
            if (false === file_put_contents($dst . '/index.m3u8.tmp', implode("\n", $out)) || ! rename($dst . '/index.m3u8.tmp', $dst . '/index.m3u8')) {
                return new WP_Error('vc_enc_write', 'Could not write the encrypted playlist of ' . $label . '.');
            }
        }

        return self::swap($videoId, $labels) ? 'done' : new WP_Error('vc_enc_swap', 'Could not move the encrypted renditions into place.');
    }

    /**
     * Replace every clear rendition folder with its encrypted twin, then
     * mark the video encrypted. Folder renames are atomic on one filesystem.
     */
    private static function swap(int $videoId, array $labels): bool
    {
        $base = vidcellar_hls_video_dir($videoId);
        $stage = self::stage_dir($videoId);
        $moved = [];
        foreach ($labels as $label) {
            $old = $base . '/_clear_' . $label;
            VidCellar_FFmpeg::delete_dir_within($old, vidcellar_hls_dir());
            if (! @rename($base . '/' . $label, $old)) {
                // Roll back what already moved.
                foreach ($moved as $l) {
                    @rename($base . '/' . $l, $stage . '/' . $l);
                    @rename($base . '/_clear_' . $l, $base . '/' . $l);
                }
                return false;
            }
            if (! @rename($stage . '/' . $label, $base . '/' . $label)) {
                @rename($old, $base . '/' . $label);
                foreach ($moved as $l) {
                    @rename($base . '/' . $l, $stage . '/' . $l);
                    @rename($base . '/_clear_' . $l, $base . '/' . $l);
                }
                return false;
            }
            $moved[] = $label;
        }
        vidcellar_update_video($videoId, ['hls_encrypted' => 1]);
        foreach ($labels as $label) {
            VidCellar_FFmpeg::delete_dir_within($base . '/_clear_' . $label, vidcellar_hls_dir());
        }
        self::delete_stage($videoId);
        // Measured BANDWIDTH stays valid: padding adds at most 16 bytes per segment.
        /**
         * Fires when a ladder has been replaced by its encrypted version, so
         * storage add-ons can re-upload the changed segments.
         */
        do_action('vidcellar_hls_encrypted', $videoId);
        return true;
    }
}

// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
