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

// Job files are plugin-owned scratch files inside private storage.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

/**
 * Creates a browser-friendly H.264/AAC MP4 copy. This is intentionally a
 * separate file so the original upload is never destroyed. The optimized
 * copy uses fast-start MP4 metadata and a sane streaming bitrate, allowing
 * the browser to buffer ahead instead of trying to deliver a very high-bitrate
 * source file at real-time speed.
 *
 * 2.1.0 performance pass
 * ----------------------
 * - Runs DETACHED. The old version held a WP-Cron PHP request open for the
 *   whole encode (and could be killed by max_execution_time). Now the
 *   `vidcellar_optimize_video` event only launches FFmpeg and returns; a
 *   short `vidcellar_optimize_video_tick` polls until it is finished.
 * - Fast path: a source that is already H.264 (8-bit 4:2:0) + AAC, ≤1920px
 *   wide and within the streaming bitrate is just REMUXED with +faststart
 *   (`-c copy`) — seconds instead of minutes, and no quality loss.
 * - Otherwise: libx264 -preset veryfast, single-pass capped CRF, -threads 0,
 *   or a hardware encoder when one is available (see VidCellar_FFmpeg).
 * - A failed copy or GPU encode is retried once as a plain libx264 encode.
 */
class VidCellar_Transcoder
{
    public const LAUNCH_HOOK   = 'vidcellar_optimize_video';
    public const TICK_HOOK     = 'vidcellar_optimize_video_tick';
    public const POLL_SECONDS  = 15;
    public const STALL_SECONDS = 300;
    public const MAX_RUNTIME   = 21600;
    public const MAX_KBPS      = 8000; // Peak bitrate of the streaming copy.

    public static function init(): void
    {
        add_action(self::LAUNCH_HOOK, [__CLASS__, 'process'], 10, 1);
        add_action(self::TICK_HOOK, [__CLASS__, 'tick'], 10, 1);
    }

    public static function schedule(int $videoId): void
    {
        if ($videoId < 1) return;

        vidcellar_update_video($videoId, ['streaming_status' => 'queued']);
        VidCellar_FFmpeg::schedule(self::LAUNCH_HOOK, [$videoId], 5);
    }

    /**
     * Start optimizing a video. Returns as soon as FFmpeg is running in the
     * background; completion is handled by tick().
     */
    public static function process($videoId): void
    {
        $videoId = absint($videoId);
        if ($videoId < 1 || ! self::acquire_lock($videoId)) return;
        try {
            $result = self::launch($videoId, 1);
        } finally {
            self::release_lock($videoId);
        }
        if ('running' === $result) {
            VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], self::POLL_SECONDS);
            return;
        }
        self::finished($videoId);
    }

    /** Admin "Optimize" button: start now, in the background. */
    public static function run_now(int $videoId): void
    {
        self::process($videoId);
    }

    /**
     * @return string running | done (finished synchronously, any outcome)
     */
    private static function launch(int $videoId, int $attempt): string
    {
        $video = vidcellar_get_video($videoId, false);
        if (!$video || empty($video['video_filename'])) return 'done';

        $source = trailingslashit(vidcellar_storage_dir()) . basename((string) $video['video_filename']);
        if (!is_file($source)) {
            do_action('vidcellar_ensure_local_source', $video, $source);
            clearstatcache(true, $source);
        }
        if (!is_file($source)) {
            vidcellar_update_video($videoId, [
                'streaming_status' => 'error',
                'streaming_error' => 'The original local video file could not be found.',
            ]);
            return 'done';
        }

        if (!self::ffmpeg_available()) {
            vidcellar_update_video($videoId, [
                'streaming_status' => 'unavailable',
                'streaming_error' => 'FFmpeg is not available on this server.',
            ]);
            return 'done';
        }

        $output = self::output_path($video);
        if (1 === $attempt && is_file($output) && filesize($output) > 0) {
            vidcellar_update_video($videoId, [
                'streaming_filename' => basename($output),
                'streaming_status' => 'optimized',
                'streaming_error' => '',
            ]);
            return 'done';
        }

        $tmpOutput = $output . '.tmp.mp4';
        wp_delete_file($tmpOutput);

        $probe = VidCellar_ABR::probe($source);
        $mode = 1 === $attempt && ! is_wp_error($probe) && self::can_stream_copy($probe) ? 'copy' : 'encode';
        $encoder = 'copy' === $mode ? 'copy' : VidCellar_FFmpeg::resolve_encoder($attempt);
        $jobDir = self::job_dir($videoId);
        self::delete_job_dir($videoId);

        if (! is_wp_error($probe) && (int) ($video['duration_seconds'] ?? 0) < 1 && $probe['duration'] > 0) {
            vidcellar_update_video($videoId, ['duration_seconds' => (int) round($probe['duration'])]);
        }

        $common = [
            escapeshellarg(VidCellar_FFmpeg::ffmpeg_path()),
            '-hide_banner -nostdin -loglevel error -y',
            '-progress', escapeshellarg(trailingslashit($jobDir) . 'progress.txt'),
        ];
        if ('copy' === $mode) {
            $args = array_merge($common, [
                '-i', escapeshellarg($source),
                '-map 0:v:0 -map 0:a:0?',
                '-c copy',
                '-movflags +faststart',
                '-f mp4',
                escapeshellarg($tmpOutput),
            ]);
        } else {
            $fps = is_wp_error($probe) ? 30.0 : (float) $probe['fps'];
            $args = array_merge($common, [
                VidCellar_FFmpeg::hw_input_args($encoder),
                '-i', escapeshellarg($source),
                '-map 0:v:0 -map 0:a?',
                '-vf', escapeshellarg('scale=if(gt(iw\,1920)\,1920\,iw):-2,' . VidCellar_FFmpeg::pixel_filter($encoder)),
                VidCellar_FFmpeg::video_codec_args($encoder, [
                    'quality' => VidCellar_FFmpeg::settings()['crf'],
                    'kbps'    => (int) round(self::MAX_KBPS / 1.07),
                    'profile' => 'high',
                    'level'   => '',
                    'gop'     => max(1, (int) round($fps * 2)),
                ]),
                '-c:a aac -b:a 128k',
                '-threads', (string) VidCellar_FFmpeg::threads(),
                '-movflags +faststart',
                '-f mp4',
                escapeshellarg($tmpOutput),
            ]);
        }
        $command = implode(' ', array_filter($args, 'strlen'));

        $launched = VidCellar_FFmpeg::launch_detached($command, vidcellar_storage_dir(), $jobDir);
        if (is_wp_error($launched)) {
            vidcellar_update_video($videoId, [
                'streaming_status' => 'error',
                'streaming_error' => $launched->get_error_message(),
            ]);
            return 'done';
        }
        file_put_contents(trailingslashit($jobDir) . 'job.json', (string) wp_json_encode([
            'attempt' => $attempt,
            'mode'    => $mode,
            'encoder' => $encoder,
            'started' => time(),
        ]));

        vidcellar_update_video($videoId, ['streaming_status' => 'processing', 'streaming_error' => '']);
        return 'running';
    }

    /**
     * Poll a running optimization. Safe to call any time.
     */
    public static function tick($videoId): void
    {
        $videoId = absint($videoId);
        if ($videoId < 1 || ! self::acquire_lock($videoId)) return;
        $finished = false;
        try {
            $finished = self::step($videoId);
        } finally {
            self::release_lock($videoId);
        }
        if ($finished) {
            self::finished($videoId);
        }
    }

    /** @return bool True when the job reached a final state. */
    private static function step(int $videoId): bool
    {
        $video = vidcellar_get_video($videoId, false);
        $jobDir = self::job_dir($videoId);
        $metaFile = trailingslashit($jobDir) . 'job.json';
        if (!$video || !is_file($metaFile)) {
            self::delete_job_dir($videoId); // Stale tick: nothing is running.
            return false;
        }
        $meta = json_decode((string) file_get_contents($metaFile), true);
        $meta = is_array($meta) ? $meta : [];
        $attempt = (int) ($meta['attempt'] ?? 1);

        $state = VidCellar_FFmpeg::check_process($jobDir, 0, (int) ($meta['started'] ?? 0), self::STALL_SECONDS, self::MAX_RUNTIME);
        if ('running' === $state['state']) {
            VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], self::POLL_SECONDS);
            return false;
        }

        $output = self::output_path($video);
        $tmpOutput = $output . '.tmp.mp4';
        clearstatcache(true, $tmpOutput);
        $ok = 'exited' === $state['state'] && 0 === (int) $state['code'] && is_file($tmpOutput) && filesize($tmpOutput) >= 1024;

        if (! $ok) {
            wp_delete_file($tmpOutput);
            $message = 'exited' === $state['state']
                ? VidCellar_FFmpeg::exit_message((int) $state['code'], (string) $state['log'])
                : (string) ($state['message'] ?? 'FFmpeg could not create a streaming-optimized copy.');
            self::delete_job_dir($videoId);

            // A stream copy or GPU encode that failed gets one plain x264 retry.
            if (1 === $attempt && ('copy' === ($meta['mode'] ?? '') || 'x264' !== ($meta['encoder'] ?? 'x264')) && empty($state['fatal'])) {
                if ('running' === self::launch($videoId, 2)) {
                    VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], self::POLL_SECONDS);
                    return false;
                }
                return true;
            }
            vidcellar_update_video($videoId, [
                'streaming_status' => 'error',
                'streaming_error' => substr($message, 0, 1000),
            ]);
            return true;
        }

        self::delete_job_dir($videoId);
        if ( ! self::move_file( $tmpOutput, $output ) ) {
            wp_delete_file($tmpOutput);
            vidcellar_update_video($videoId, [
                'streaming_status' => 'error',
                'streaming_error' => 'The optimized video was created but could not be saved.',
            ]);
            return true;
        }

        vidcellar_update_video($videoId, [
            'streaming_filename' => basename($output),
            'streaming_status' => 'optimized',
            'streaming_error' => '',
        ]);
        return true;
    }

    /**
     * Hand off to the adaptive-bitrate (HLS) pipeline. It runs after the MP4
     * so the always-compatible fallback exists first.
     */
    private static function finished(int $videoId): void
    {
        $video = vidcellar_get_video($videoId, false);
        if ($video) {
            do_action('vidcellar_video_optimize_finished', $videoId, (string) $video['streaming_status']);
        }
    }

    /**
     * Can the source simply be remuxed (no re-encode) into a streaming MP4?
     */
    private static function can_stream_copy(array $probe): bool
    {
        $kbps = (int) ($probe['bit_rate'] ?? 0) / 1000;
        $ok = 'h264' === $probe['vcodec']
            && in_array($probe['pix_fmt'], ['yuv420p', 'yuvj420p'], true)
            && (! $probe['has_audio'] || 'aac' === $probe['acodec'])
            && (int) $probe['width'] <= 1920
            && $kbps > 0 && $kbps <= self::MAX_KBPS + 500;
        return (bool) apply_filters('vidcellar_mp4_allow_stream_copy', $ok, $probe);
    }

    private static function output_path(array $video): string
    {
        $base = pathinfo((string) $video['video_filename'], PATHINFO_FILENAME);
        return trailingslashit(vidcellar_storage_dir()) . sanitize_file_name($base . '-stream.mp4');
    }

    /**
     * Live progress of a running MP4 optimization (for the admin poller).
     *
     * @return array{percent:int,known:bool,speed:float}
     */
    public static function progress(array $video): array
    {
        $dir = self::job_dir((int) $video['id']);
        $info = VidCellar_FFmpeg::progress_info($dir . '/progress.txt');
        $duration = (int) ($video['duration_seconds'] ?? 0);
        if ($duration < 1) {
            return ['percent' => 0, 'known' => false, 'speed' => $info['speed']];
        }
        return [
            'percent' => (int) max(0, min(99, floor($info['seconds'] / $duration * 100))),
            'known'   => true,
            'speed'   => $info['speed'],
        ];
    }

    /** Poll a running MP4 job from the admin screen (WP-Cron may be idle). */
    public static function nudge(int $videoId): void
    {
        $video = vidcellar_get_video($videoId, false);
        if ($video && 'processing' === ($video['streaming_status'] ?? '')) {
            self::tick($videoId);
        }
    }

    private static function job_dir(int $videoId): string
    {
        return trailingslashit(vidcellar_storage_dir()) . 'jobs/mp4-' . absint($videoId);
    }

    private static function delete_job_dir(int $videoId): void
    {
        VidCellar_FFmpeg::delete_dir_within(self::job_dir($videoId), trailingslashit(vidcellar_storage_dir()) . 'jobs');
    }

    private static function acquire_lock(int $videoId): bool
    {
        $key = 'vidcellar_mp4_lock_' . $videoId;
        if (add_option($key, time(), '', false)) {
            return true;
        }
        $since = (int) get_option($key, 0);
        if ($since && time() - $since > 120) {
            delete_option($key);
            return add_option($key, time(), '', false);
        }
        return false;
    }

    private static function release_lock(int $videoId): void
    {
        delete_option('vidcellar_mp4_lock_' . $videoId);
    }

    private static function move_file( string $source, string $destination ): bool {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $filesystem = new WP_Filesystem_Direct( false );
        if ( $filesystem->move( $source, $destination, true ) ) {
            return true;
        }
        if ( @copy( $source, $destination ) ) {
            wp_delete_file( $source );
            return true;
        }
        return false;
    }

    private static function ffmpeg_available(): bool
    {
        // proc_open is frequently listed in disable_functions on shared hosts,
        // and detached jobs need a POSIX shell.
        return VidCellar_FFmpeg::ffmpeg_path() !== '' && VidCellar_FFmpeg::proc_open_available() && VidCellar_FFmpeg::can_detach();
    }
}

// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
