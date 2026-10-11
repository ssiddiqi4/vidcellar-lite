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

// FFmpeg/ffprobe are external processes; their pipes are native PHP streams.
// phpcs:disable Generic.PHP.ForbiddenFunctions.Found, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

/**
 * Shared FFmpeg plumbing for the MP4 optimizer and the HLS (ABR) pipeline.
 *
 * Performance defaults (2.1.0)
 * ----------------------------
 * - libx264 `-preset veryfast` (admin can pick `superfast`), never medium/slow.
 * - Single-pass, capped-CRF rate control: `-crf 23 -maxrate … -bufsize …`.
 *   No 2-pass encoding anywhere.
 * - `-threads 0`: FFmpeg/x264 use every CPU core.
 * - Optional hardware H.264 encoders (NVIDIA NVENC, Intel Quick Sync, VAAPI,
 *   Apple VideoToolbox). "Auto" runs a tiny real test encode for each one and
 *   caches what works, because an encoder compiled into FFmpeg does not mean
 *   the GPU/driver is actually present.
 * - Every long encode runs DETACHED (setsid + background shell), so no PHP
 *   worker, max_execution_time or browser request waits on it.
 */
class VidCellar_FFmpeg
{
    public const OPTION        = 'vidcellar_encoding_settings';
    public const HW_CACHE      = 'vidcellar_hw_encoder_cache';
    public const HW_CACHE_TTL  = DAY_IN_SECONDS;

    /** x264 presets offered in settings (fast ones only). */
    public const PRESETS = [ 'superfast', 'veryfast' ];

    /** Hardware encoders, in "auto" preference order. */
    public const HW_ENCODERS = [
        'nvenc'        => [ 'codec' => 'h264_nvenc',        'name' => 'NVIDIA NVENC' ],
        'qsv'          => [ 'codec' => 'h264_qsv',          'name' => 'Intel Quick Sync (QSV)' ],
        'vaapi'        => [ 'codec' => 'h264_vaapi',        'name' => 'VAAPI (Intel/AMD on Linux)' ],
        'videotoolbox' => [ 'codec' => 'h264_videotoolbox', 'name' => 'Apple VideoToolbox' ],
    ];

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public static function defaults(): array
    {
        return [
            'preset'   => 'veryfast', // libx264 speed preset.
            'crf'      => 23,         // Quality target (lower = better/larger). 18–28.
            'hwaccel'  => 'auto',     // auto | off | nvenc | qsv | vaapi | videotoolbox
            'abr_mode' => 'single',   // single = one FFmpeg pass for all renditions; sequential = one at a time.
            'vaapi_device' => '/dev/dri/renderD128',
        ];
    }

    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);
        $s = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $s['preset'] = in_array($s['preset'], self::PRESETS, true) ? $s['preset'] : 'veryfast';
        $s['crf'] = max(18, min(28, (int) $s['crf']));
        $s['hwaccel'] = in_array($s['hwaccel'], array_merge(['auto', 'off'], array_keys(self::HW_ENCODERS)), true) ? $s['hwaccel'] : 'auto';
        $s['abr_mode'] = in_array($s['abr_mode'], ['single', 'sequential'], true) ? $s['abr_mode'] : 'single';
        $s['vaapi_device'] = preg_match('#^/dev/dri/[A-Za-z0-9_]+$#', (string) $s['vaapi_device']) ? (string) $s['vaapi_device'] : '/dev/dri/renderD128';
        return (array) apply_filters('vidcellar_encoding_settings', $s);
    }

    public static function sanitize_settings(array $input): array
    {
        $d = self::defaults();
        $out = [
            'preset'   => in_array($input['preset'] ?? '', self::PRESETS, true) ? $input['preset'] : $d['preset'],
            'crf'      => max(18, min(28, absint($input['crf'] ?? $d['crf']))),
            'hwaccel'  => in_array($input['hwaccel'] ?? '', array_merge(['auto', 'off'], array_keys(self::HW_ENCODERS)), true) ? $input['hwaccel'] : $d['hwaccel'],
            'abr_mode' => in_array($input['abr_mode'] ?? '', ['single', 'sequential'], true) ? $input['abr_mode'] : $d['abr_mode'],
            'vaapi_device' => preg_match('#^/dev/dri/[A-Za-z0-9_]+$#', (string) ($input['vaapi_device'] ?? '')) ? (string) $input['vaapi_device'] : $d['vaapi_device'],
        ];
        return $out;
    }

    /** FFmpeg `-threads` value. 0 = use all available CPU cores. */
    public static function threads(): int
    {
        return max(0, (int) apply_filters('vidcellar_ffmpeg_threads', 0));
    }

    // ------------------------------------------------------------------
    // Binaries & environment
    // ------------------------------------------------------------------

    public static function ffmpeg_path(): string
    {
        return self::find_binary('ffmpeg');
    }

    public static function ffprobe_path(): string
    {
        return self::find_binary('ffprobe');
    }

    public static function find_binary(string $name): string
    {
        $candidates = (array) apply_filters('vidcellar_' . $name . '_paths', [
            '/usr/bin/' . $name,
            '/usr/local/bin/' . $name,
            '/opt/homebrew/bin/' . $name,
            '/opt/local/bin/' . $name,
        ]);
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && '' !== $candidate && @is_executable($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    public static function proc_open_available(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    public static function can_detach(): bool
    {
        return 'Windows' !== PHP_OS_FAMILY;
    }

    // ------------------------------------------------------------------
    // Hardware encoder detection
    // ------------------------------------------------------------------

    /**
     * Which hardware encoders actually work on this server.
     *
     * @return string[] Keys of self::HW_ENCODERS, in preference order.
     */
    public static function working_hw_encoders(bool $refresh = false): array
    {
        $ffmpeg = self::ffmpeg_path();
        if ('' === $ffmpeg || ! self::proc_open_available()) {
            return [];
        }
        $cache = get_option(self::HW_CACHE, []);
        if (! $refresh && is_array($cache) && ($cache['ffmpeg'] ?? '') === $ffmpeg && (int) ($cache['time'] ?? 0) > time() - self::HW_CACHE_TTL && isset($cache['working'])) {
            return (array) $cache['working'];
        }

        $working = [];
        $list = self::run_blocking(escapeshellarg($ffmpeg) . ' -hide_banner -encoders', 15);
        foreach (self::HW_ENCODERS as $key => $enc) {
            if (false === strpos($list['stdout'], $enc['codec'])) {
                continue; // Not compiled into this FFmpeg build.
            }
            if (self::test_encoder($key)) {
                $working[] = $key;
            }
        }
        update_option(self::HW_CACHE, ['ffmpeg' => $ffmpeg, 'time' => time(), 'working' => $working], false);
        return $working;
    }

    /**
     * Encode half a second of a synthetic test pattern with the exact
     * arguments a real job would use. Proves the GPU, driver and device
     * permissions are all usable by the web server user.
     */
    private static function test_encoder(string $key): bool
    {
        $rc = ['quality' => 23, 'kbps' => 1000, 'profile' => 'main', 'level' => '3.1', 'gop' => 30];
        $cmd = implode(' ', array_filter([
            escapeshellarg(self::ffmpeg_path()),
            '-hide_banner -nostdin -loglevel error',
            self::hw_input_args($key),
            '-f lavfi -i', escapeshellarg('testsrc2=s=640x360:r=30:d=0.5'),
            '-vf', escapeshellarg('scale=640:360,' . self::pixel_filter($key)),
            self::video_codec_args($key, $rc),
            '-f null -',
        ], 'strlen'));
        $result = self::run_blocking($cmd, 20);
        return 0 === $result['code'];
    }

    /**
     * Encoder to use for a job: 'x264' or a key of HW_ENCODERS.
     *
     * @param int $attempt Retries always fall back to libx264, so a flaky
     *                     GPU/driver can never block a video forever.
     */
    public static function resolve_encoder(int $attempt = 1): string
    {
        $s = self::settings();
        if ($attempt > 1 || 'off' === $s['hwaccel']) {
            return 'x264';
        }
        $working = self::working_hw_encoders();
        if ('auto' === $s['hwaccel']) {
            return $working ? (string) reset($working) : 'x264';
        }
        return in_array($s['hwaccel'], $working, true) ? $s['hwaccel'] : 'x264';
    }

    public static function encoder_name(string $key): string
    {
        return 'x264' === $key ? 'libx264 (CPU)' : (self::HW_ENCODERS[$key]['name'] ?? $key);
    }

    // ------------------------------------------------------------------
    // Argument builders
    // ------------------------------------------------------------------

    /** Global args that must appear BEFORE -i (hardware device setup). */
    public static function hw_input_args(string $encoder): string
    {
        if ('vaapi' === $encoder) {
            return '-init_hw_device ' . escapeshellarg('vaapi=vc:' . self::settings()['vaapi_device']) . ' -filter_hw_device vc';
        }
        return '';
    }

    /** Last link of the video filter chain: the pixel format the encoder wants. */
    public static function pixel_filter(string $encoder): string
    {
        switch ($encoder) {
            case 'vaapi':
                return 'format=nv12,hwupload';
            case 'qsv':
                return 'format=nv12';
            default:
                return 'format=yuv420p';
        }
    }

    /**
     * Single-pass video encoder arguments.
     *
     * x264 uses capped CRF: constant quality, but never above `maxrate`, so
     * each HLS rung still fits its bandwidth budget. Hardware encoders use
     * their own constant-quality or VBR modes with the same cap.
     *
     * @param array $rc {quality:int, kbps:int, profile:string, level:string, gop:int}
     */
    public static function video_codec_args(string $encoder, array $rc): string
    {
        $q       = (int) $rc['quality'];
        $kbps    = max(100, (int) $rc['kbps']);
        $maxrate = (int) round($kbps * 1.07) . 'k';
        $bufsize = (int) round($kbps * 1.5) . 'k';
        $avgrate = (int) round($kbps * 0.8) . 'k';
        $profile = escapeshellarg((string) $rc['profile']);
        $gop     = max(1, (int) $rc['gop']);
        $preset  = self::settings()['preset'];

        switch ($encoder) {
            case 'nvenc':
                return implode(' ', [
                    '-c:v h264_nvenc',
                    '-preset', 'superfast' === $preset ? 'p2' : 'p3',
                    '-rc vbr -cq', (string) $q, '-b:v 0',
                    '-maxrate', $maxrate, '-bufsize', $bufsize,
                    '-profile:v', $profile,
                    '-g', (string) $gop, '-no-scenecut 1 -forced-idr 1',
                ]);
            case 'qsv':
                return implode(' ', [
                    '-c:v h264_qsv -preset veryfast',
                    '-b:v', $avgrate, '-maxrate', $maxrate, '-bufsize', $bufsize,
                    '-profile:v', $profile,
                    '-g', (string) $gop, '-forced_idr 1',
                ]);
            case 'vaapi':
                return implode(' ', [
                    '-c:v h264_vaapi -rc_mode VBR',
                    '-b:v', $avgrate, '-maxrate', $maxrate, '-bufsize', $bufsize,
                    '-profile:v', $profile,
                    '-g', (string) $gop,
                ]);
            case 'videotoolbox':
                return implode(' ', [
                    '-c:v h264_videotoolbox -realtime 0',
                    '-b:v', $avgrate, '-maxrate', $maxrate, '-bufsize', $bufsize,
                    '-profile:v', $profile,
                    '-g', (string) $gop,
                ]);
            default:
                return implode(' ', [
                    '-c:v libx264',
                    '-preset', escapeshellarg($preset),
                    '-crf', (string) $q,
                    '-maxrate', $maxrate, '-bufsize', $bufsize,
                    '-profile:v', $profile,
                    '' !== (string) ($rc['level'] ?? '') ? '-level:v ' . escapeshellarg((string) $rc['level']) : '',
                    '-g', (string) $gop, '-keyint_min', (string) $gop, '-sc_threshold 0',
                ]);
        }
    }

    // ------------------------------------------------------------------
    // Detached jobs
    // ------------------------------------------------------------------

    /**
     * Start a long FFmpeg command fully in the background and return at once.
     *
     * The wrapper shell writes `pid` immediately and `exit_code` when FFmpeg
     * ends; stderr goes to `ffmpeg.log`. All three land in $jobDir, which a
     * later tick inspects with check_process(). setsid puts the job in its
     * own session so a PHP-FPM worker recycle cannot take it down.
     *
     * @param string $command Fully shell-escaped FFmpeg command.
     * @param string $cwd     Working directory for relative output paths.
     * @param string $jobDir  Folder for pid / exit_code / ffmpeg.log.
     * @return true|WP_Error
     */
    public static function launch_detached(string $command, string $cwd, string $jobDir)
    {
        if (! wp_mkdir_p($jobDir)) {
            return new WP_Error('vc_fatal', 'Could not create the encoder job folder.');
        }
        foreach (['pid', 'exit_code', 'ffmpeg.log', 'progress.txt'] as $stale) {
            wp_delete_file(trailingslashit($jobDir) . $stale);
        }

        $nice = '';
        if (apply_filters('vidcellar_abr_nice', true)) {
            // Lower priority only yields CPU to web requests when they need
            // it; on an otherwise idle server FFmpeg still gets every core.
            foreach (['/usr/bin/nice', '/bin/nice'] as $candidate) {
                if (@is_executable($candidate)) {
                    $nice = $candidate . ' -n 10 ';
                    break;
                }
            }
        }

        $j = rtrim($jobDir, '/');
        $inner = $nice . $command
            . ' > /dev/null 2> ' . escapeshellarg($j . '/ffmpeg.log')
            . ' & echo $! > ' . escapeshellarg($j . '/pid')
            . '; wait $!; echo $? > ' . escapeshellarg($j . '/exit_code');
        $setsid = @is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        $script = $setsid . 'sh -c ' . escapeshellarg($inner) . ' < /dev/null > /dev/null 2>&1 &';

        $proc = @proc_open($script, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd); // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Optional local FFmpeg with fully shell-escaped arguments.
        if (! is_resource($proc)) {
            return new WP_Error('vc_launch', 'The server could not start FFmpeg.');
        }
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc); // Returns immediately: the shell backgrounded itself.
        return true;
    }

    /**
     * Inspect a detached job.
     *
     * @return array{state:string,code?:int,pid:int,message?:string,fatal?:bool,log?:string}
     *         state: running | exited | failed
     */
    public static function check_process(string $jobDir, int $pid, int $startedTs, int $stallSeconds, int $maxRuntime): array
    {
        $j = rtrim($jobDir, '/');
        clearstatcache();

        if ($pid < 1 && is_file($j . '/pid')) {
            $pid = (int) trim((string) file_get_contents($j . '/pid'));
        }

        if (is_file($j . '/exit_code')) {
            $code = (int) trim((string) file_get_contents($j . '/exit_code'));
            $log = is_file($j . '/ffmpeg.log') ? (string) file_get_contents($j . '/ffmpeg.log') : '';
            return ['state' => 'exited', 'code' => $code, 'pid' => $pid, 'log' => $log];
        }

        $started = $startedTs > 0 ? $startedTs : time();
        $age = time() - $started;
        $heartbeat = is_file($j . '/progress.txt') ? (int) filemtime($j . '/progress.txt') : 0;
        $alive = self::pid_alive($pid);

        if (false === $alive && $age > 15) {
            // Tiny race: ffmpeg just exited and the wrapper is about to write
            // exit_code. Give it a moment before declaring the job dead.
            usleep(500000);
            clearstatcache();
            if (is_file($j . '/exit_code')) {
                return ['state' => 'running', 'pid' => $pid];
            }
            return ['state' => 'failed', 'pid' => $pid, 'message' => 'The encoder process stopped unexpectedly (server restart or memory limit).'];
        }
        if ($age > $maxRuntime) {
            self::kill($pid);
            return ['state' => 'failed', 'pid' => $pid, 'message' => 'Encoding exceeded the maximum allowed time.', 'fatal' => true];
        }
        $lastSign = $heartbeat ?: $started;
        if (time() - $lastSign > $stallSeconds) {
            self::kill($pid);
            return ['state' => 'failed', 'pid' => $pid, 'message' => 'Encoding stalled (no progress for ' . (int) round($stallSeconds / 60) . ' minutes).'];
        }
        return ['state' => 'running', 'pid' => $pid];
    }

    public static function exit_message(int $code, string $log): string
    {
        return 137 === $code || 9 === $code
            ? 'FFmpeg was killed by the server (usually out of memory).'
            : 'FFmpeg exited with code ' . $code . '. ' . self::short_error($log);
    }

    /** Seconds of output encoded so far, from an FFmpeg -progress file. */
    public static function progress_seconds(string $progressFile): float
    {
        return self::progress_info($progressFile)['seconds'];
    }

    /**
     * Parse the newest block of an FFmpeg `-progress` file.
     *
     * Only the tail of the file is read (it grows by ~200 bytes every half
     * second, so a long encode produces megabytes). Accepts every format
     * FFmpeg has used: out_time_us / out_time_ms (both microseconds) and the
     * clock form out_time=HH:MM:SS.micro, which is the only one some builds
     * fill in while the others say "N/A".
     *
     * @return array{seconds:float,speed:float,ended:bool,updated:int}
     */
    public static function progress_info(string $progressFile): array
    {
        $info = ['seconds' => 0.0, 'speed' => 0.0, 'ended' => false, 'updated' => 0];
        clearstatcache(true, $progressFile);
        if (! is_file($progressFile)) {
            return $info;
        }
        $size = (int) @filesize($progressFile);
        $info['updated'] = (int) @filemtime($progressFile);
        $tail = '';
        $fh = @fopen($progressFile, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reading the tail of a private job file.
        if ($fh) {
            if ($size > 8192) {
                fseek($fh, -8192, SEEK_END);
            }
            $tail = (string) stream_get_contents($fh);
            fclose($fh);
        }
        if ('' === $tail) {
            return $info;
        }
        $seconds = 0.0;
        if (preg_match_all('/^out_time_(?:us|ms)=(\d+)\s*$/m', $tail, $m) && $m[1]) {
            $seconds = ((int) end($m[1])) / 1000000;
        }
        if ($seconds <= 0 && preg_match_all('/^out_time=(\d+):(\d{2}):(\d{2}(?:\.\d+)?)\s*$/m', $tail, $m) && $m[1]) {
            $i = count($m[1]) - 1;
            $seconds = (int) $m[1][$i] * 3600 + (int) $m[2][$i] * 60 + (float) $m[3][$i];
        }
        $info['seconds'] = max(0.0, $seconds);
        if (preg_match_all('/^speed=\s*([\d.]+)x/m', $tail, $m) && $m[1]) {
            $info['speed'] = (float) end($m[1]);
        }
        $info['ended'] = (bool) preg_match('/progress=end\s*$/', rtrim($tail) . "\n");
        return $info;
    }

    /** @return bool|null null when liveness cannot be determined. */
    public static function pid_alive(int $pid): ?bool
    {
        if ($pid < 1) {
            return null;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        if (@is_dir('/proc/1')) {
            return @is_dir('/proc/' . $pid);
        }
        return null;
    }

    public static function kill(int $pid): void
    {
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill($pid, 15);
        }
    }

    /**
     * Short blocking command (ffprobe, encoder test) with a timeout.
     */
    public static function run_blocking(string $command, int $timeout): array
    {
        if (! self::proc_open_available()) {
            return ['code' => -1, 'stdout' => '', 'stderr' => 'proc_open is disabled'];
        }
        $proc = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Optional local ffprobe/ffmpeg with fully shell-escaped arguments.
        if (! is_resource($proc)) {
            return ['code' => -1, 'stdout' => '', 'stderr' => 'proc_open failed'];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $code = -1;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (! $status['running']) {
                $code = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc);
                $stderr .= ' (timed out)';
                break;
            }
            usleep(50000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public static function short_error(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        return '' === $text ? 'No details were reported.' : substr($text, -400);
    }

    /**
     * Recursively delete a folder, but only when it sits strictly inside $root.
     */
    public static function delete_dir_within(string $dir, string $root): void
    {
        $root = wp_normalize_path(trailingslashit($root));
        $dir = wp_normalize_path($dir);
        if ('' === $dir || 0 !== strpos($dir, $root) || untrailingslashit($dir) === untrailingslashit($root) || false !== strpos($dir, '..') || ! is_dir($dir)) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $fs = new WP_Filesystem_Direct(false);
        $fs->rmdir($dir, true);
        // The folder is often recreated right away (wp_mkdir_p checks
        // file_exists first), so never let a stale stat cache hide the delete.
        clearstatcache();
    }

    /**
     * Schedule a background hook: Action Scheduler when present (own queue
     * runner, logging), WP-Cron otherwise.
     */
    public static function schedule(string $hook, array $args, int $delay, string $group = 'vidcellar'): void
    {
        if (function_exists('as_schedule_single_action') && function_exists('as_has_scheduled_action')) {
            if (! as_has_scheduled_action($hook, $args, $group)) {
                as_schedule_single_action(time() + $delay, $hook, $args, $group);
            }
            return;
        }
        if (! wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event(time() + $delay, $hook, $args);
        }
    }

    public static function unschedule(string $hook, array $args, string $group = 'vidcellar'): void
    {
        wp_clear_scheduled_hook($hook, $args);
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($hook, $args, $group);
        }
    }
}

// phpcs:enable Generic.PHP.ForbiddenFunctions.Found, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
