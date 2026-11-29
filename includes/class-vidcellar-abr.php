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
// The renditions table is plugin-owned and has no WordPress content API.
// phpcs:disable Generic.PHP.ForbiddenFunctions.Found, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Adaptive Bitrate Streaming (HLS) pipeline.
 *
 * Design (2.1.0 — performance pass)
 * ---------------------------------
 * - SINGLE PASS: by default ONE FFmpeg process decodes the source once,
 *   splits it with -filter_complex and encodes every selected rendition in
 *   parallel. The old design decoded the source once per rendition and waited
 *   for a cron tick between renditions, which is where most of the time went.
 *   Admins on small servers can switch to "one rendition at a time".
 * - Speed: libx264 -preset veryfast (or superfast), single-pass capped CRF
 *   (-crf 23 -maxrate/-bufsize, never 2-pass), -threads 0 (all cores).
 *   NVENC / Quick Sync / VAAPI / VideoToolbox are used when available.
 * - Ladder: 4K, 1080p, 720p, 480p, 360p — admin picks which; anything larger
 *   than the source is skipped (no upscaling).
 * - FFmpeg is launched DETACHED (backgrounded shell). No PHP worker is held
 *   open for the length of an encode, so PHP max_execution_time, PHP-FPM
 *   request_terminate_timeout and memory_limit never apply to the encode.
 * - A short "tick" job (Action Scheduler when available, WP-Cron otherwise)
 *   polls the job folder every ~20s: exit_code file → done/failed,
 *   progress.txt heartbeat → still alive, stale heartbeat → stalled → killed.
 * - If the single-pass job fails, each unfinished rendition is retried on its
 *   own with libx264 (max 3 attempts; the last uses -threads 1 to survive OOM
 *   kills). One bad rendition never blocks the others; the master playlist
 *   is published from whatever renditions succeeded.
 * - The master playlist is written LAST and atomically, so players never see
 *   a half-built ladder. Until it exists, playback uses the MP4 fallback.
 * - Cloud transcoding (Bunny Stream, Cloudflare Stream, AWS MediaConvert, …)
 *   plugs in through the `vidcellar_abr_dispatch` filter and reports back via
 *   the signed REST webhook in this class.
 */
class VidCellar_ABR
{
    public const TICK_HOOK     = 'vidcellar_abr_tick';
    public const GROUP         = 'vidcellar';
    public const MAX_ATTEMPTS  = 3;
    public const POLL_SECONDS  = 20;
    public const STALL_SECONDS = 300;      // No FFmpeg heartbeat for 5 minutes = stalled.
    public const MAX_RUNTIME   = 21600;    // Hard ceiling of 6 hours per rendition.

    /** Statuses for which a video already has (or is getting) a ladder. */
    private const ACTIVE_STATUSES = [ 'queued', 'processing', 'ready', 'remote_processing' ];

    public static function init(): void
    {
        add_action(self::TICK_HOOK, [__CLASS__, 'tick'], 10, 1);
        add_action('vidcellar_video_optimize_finished', [__CLASS__, 'after_mp4_optimize'], 10, 2);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    // ------------------------------------------------------------------
    // Configuration
    // ------------------------------------------------------------------

    /**
     * Resolutions an admin may choose from: short side => display name.
     */
    public static function allowed_resolutions(): array
    {
        return (array) apply_filters('vidcellar_abr_allowed_resolutions', [
            2160 => '4K',
            1080 => '1080p',
            720  => '720p',
            480  => '480p',
            360  => '360p',
        ]);
    }

    /**
     * Rendition ladder, highest first. `rung` is the SHORT side of the frame,
     * so a portrait phone video gets 1080x1920 for "1080p" rather than a tiny
     * 608x1080. `kbps` is the peak cap for capped-CRF encoding (≤30fps;
     * high-frame-rate sources get ×1.5). Keys are folder names on disk and
     * must stay in the `NNNp` form the HLS stream endpoint accepts.
     */
    public static function ladder(): array
    {
        $all = [
            '2160p' => ['rung' => 2160, 'kbps' => 14000, 'audio' => 160, 'profile' => 'high', 'level' => '5.1', 'avc' => 'avc1.640033'],
            '1080p' => ['rung' => 1080, 'kbps' => 5000,  'audio' => 128, 'profile' => 'high', 'level' => '4.2', 'avc' => 'avc1.64002a'],
            '720p'  => ['rung' => 720,  'kbps' => 2800,  'audio' => 128, 'profile' => 'high', 'level' => '4.0', 'avc' => 'avc1.640028'],
            '480p'  => ['rung' => 480,  'kbps' => 1400,  'audio' => 96,  'profile' => 'main', 'level' => '3.1', 'avc' => 'avc1.4d401f'],
            '360p'  => ['rung' => 360,  'kbps' => 800,   'audio' => 96,  'profile' => 'main', 'level' => '3.1', 'avc' => 'avc1.4d401f'],
        ];
        $allowed = self::allowed_resolutions();
        $ladder = [];
        foreach ($all as $label => $def) {
            if (isset($allowed[$def['rung']])) {
                $ladder[$label] = $def + ['name' => (string) $allowed[$def['rung']]];
            }
        }
        return (array) apply_filters('vidcellar_abr_ladder_definitions', $ladder);
    }

    /** Human name for a rendition key ('2160p' → '4K'). */
    public static function display_name(string $label): string
    {
        $ladder = self::ladder();
        return (string) ($ladder[$label]['name'] ?? $label);
    }

    public static function enabled(): bool
    {
        return '1' === (string) get_option('vidcellar_abr_enabled', '1');
    }

    public static function selected_labels(): array
    {
        $saved = get_option('vidcellar_abr_ladder', ['1080p', '720p', '480p', '360p']);
        $saved = is_array($saved) ? array_map('strval', $saved) : [];
        $valid = array_values(array_intersect(array_keys(self::ladder()), $saved));
        return $valid ?: ['720p', '360p'];
    }

    public static function ffmpeg_path(): string
    {
        return VidCellar_FFmpeg::ffmpeg_path();
    }

    public static function ffprobe_path(): string
    {
        return VidCellar_FFmpeg::ffprobe_path();
    }

    /**
     * Local HLS needs FFmpeg + ffprobe, proc_open (often disabled on shared
     * hosts via disable_functions) and a POSIX shell for detached jobs.
     */
    public static function local_requirements(): array
    {
        return [
            'ffmpeg'    => '' !== self::ffmpeg_path(),
            'ffprobe'   => '' !== self::ffprobe_path(),
            'proc_open' => VidCellar_FFmpeg::proc_open_available(),
            'posix_sh'  => VidCellar_FFmpeg::can_detach(),
        ];
    }

    public static function local_available(): bool
    {
        return ! in_array(false, self::local_requirements(), true);
    }

    // ------------------------------------------------------------------
    // Scheduling
    // ------------------------------------------------------------------

    /**
     * Fires after the single-file MP4 optimization finishes (success or not).
     */
    public static function after_mp4_optimize(int $videoId, string $status): void
    {
        if ('unavailable' === $status || ! self::enabled()) {
            return;
        }
        self::schedule($videoId);
    }

    /**
     * Queue (or re-queue with $force) an HLS ladder for a video.
     *
     * @return string Resulting abr_status.
     */
    public static function schedule(int $videoId, bool $force = false): string
    {
        $video = vidcellar_get_video($videoId, false);
        if (! $video || empty($video['video_filename'])) {
            return 'error';
        }

        $current = (string) ($video['abr_status'] ?? 'not_started');
        if (! $force && in_array($current, self::ACTIVE_STATUSES, true)) {
            return $current;
        }

        if ($force) {
            self::purge($videoId, false);
        }

        /**
         * Let a cloud integration take over transcoding.
         *
         * Return true after you have submitted the source to your provider
         * (Bunny Stream, Cloudflare Stream, MediaConvert…). The provider must
         * then POST to the webhook (see register_routes()) when it is done.
         *
         * @param bool  $handled Whether a provider accepted the job.
         * @param array $video   Video row.
         */
        if (apply_filters('vidcellar_abr_dispatch', false, $video)) {
            self::set_video_state($videoId, 'remote_processing', '');
            return 'remote_processing';
        }

        if (! self::local_available()) {
            $missing = array_keys(array_filter(self::local_requirements(), static function ($ok) { return ! $ok; }));
            self::set_video_state($videoId, 'unavailable', 'Adaptive streaming needs: ' . implode(', ', $missing) . '.');
            return 'unavailable';
        }

        $source = self::source_path($video);
        if (! is_file($source)) {
            /** Lets a storage add-on download an offloaded original back. */
            do_action('vidcellar_ensure_local_source', $video, $source);
            clearstatcache(true, $source);
        }
        if (! is_file($source)) {
            self::set_video_state($videoId, 'error', 'The original video file could not be found.');
            return 'error';
        }

        $probe = self::probe($source);
        if (is_wp_error($probe)) {
            self::set_video_state($videoId, 'error', $probe->get_error_message());
            return 'error';
        }

        if ((int) ($video['duration_seconds'] ?? 0) < 1 && $probe['duration'] > 0) {
            vidcellar_update_video($videoId, ['duration_seconds' => (int) round($probe['duration'])]);
        }

        global $wpdb;
        $table = self::table();
        foreach (self::plan($probe) as $label => $r) {
            $wpdb->replace($table, [
                'video_id'    => $videoId,
                'protocol'    => 'hls',
                'label'       => $label,
                'width'       => $r['width'],
                'height'      => $r['height'],
                'target_kbps' => $r['kbps'],
                'codecs'      => $r['codecs'],
                'playlist'    => 'hls/' . $videoId . '/' . $label . '/index.m3u8',
                'status'      => 'pending',
                'attempts'    => 0,
                'pid'         => 0,
                'error'       => null,
            ]);
        }

        $wpdb->update(vidcellar_videos_table(), ['abr_provider' => 'local', 'abr_manifest' => ''], ['id' => $videoId]);
        self::set_video_state($videoId, 'queued', '');
        self::enqueue_tick($videoId, 2);
        return 'queued';
    }

    public static function enqueue_tick(int $videoId, int $delay = self::POLL_SECONDS): void
    {
        // Action Scheduler (bundled with WooCommerce and many plugins) is
        // preferred: it has its own queue runner, logging and retries.
        VidCellar_FFmpeg::schedule(self::TICK_HOOK, [$videoId], $delay, self::GROUP);
    }

    /**
     * Advance a video's pipeline by one step. Safe to call at any time and
     * from anywhere (cron, Action Scheduler, admin page load): a per-video
     * lock prevents two requests from launching duplicate encodes.
     */
    public static function tick($videoId): void
    {
        $videoId = absint($videoId);
        if ($videoId < 1 || ! self::acquire_lock($videoId)) {
            return;
        }
        try {
            self::step($videoId);
        } finally {
            self::release_lock($videoId);
        }
    }

    /**
     * Called from the admin Videos screen so progress moves even on sites
     * where WP-Cron only runs on visitor traffic.
     */
    public static function nudge_active(): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i WHERE abr_status IN ('queued','processing') ORDER BY id ASC LIMIT 5",
            vidcellar_videos_table()
        ));
        foreach ((array) $ids as $id) {
            self::tick((int) $id);
        }
    }

    private static function step(int $videoId): void
    {
        $video = vidcellar_get_video($videoId, false);
        if (! $video) {
            self::purge($videoId, false);
            return;
        }
        if (! in_array((string) $video['abr_status'], ['queued', 'processing'], true)) {
            return;
        }

        $rows = self::get_renditions($videoId);

        // 1a) A single-pass job (all renditions in one FFmpeg) is running.
        $batch = self::batch_dir($videoId);
        if (is_dir($batch)) {
            $processing = array_values(array_filter($rows, static function ($r) { return 'processing' === $r['status']; }));
            if (! $processing) {
                self::delete_dir($batch); // Orphan from an interrupted run.
            } else {
                $started = $processing[0]['started_at'] ? (int) strtotime($processing[0]['started_at'] . ' UTC') : 0;
                $state = VidCellar_FFmpeg::check_process($batch, (int) $processing[0]['pid'], $started, self::STALL_SECONDS, self::MAX_RUNTIME);
                if ('running' === $state['state']) {
                    self::remember_pid($processing, (int) $state['pid']);
                    self::enqueue_tick($videoId, self::POLL_SECONDS);
                    return;
                }
                self::finish_batch($processing, $state);
                self::delete_dir($batch);
                $rows = self::get_renditions($videoId);
            }
        }

        // 1b) Check a one-rendition job, if any.
        foreach ($rows as $row) {
            if ('processing' !== $row['status']) {
                continue;
            }
            $state = self::check_job($row);
            if ('running' === $state['state']) {
                self::enqueue_tick($videoId, self::POLL_SECONDS);
                return;
            }
            if ('done' === $state['state']) {
                self::complete_rendition($row);
            } else {
                self::fail_rendition($row, $state['message'], ! empty($state['fatal']));
            }
            $rows = self::get_renditions($videoId);
            break;
        }

        // 2) Launch pending work.
        $pending = array_values(array_filter($rows, static function ($r) { return 'pending' === $r['status']; }));
        if ($pending) {
            $maxConcurrent = max(1, (int) apply_filters('vidcellar_abr_max_concurrent_jobs', 1));
            if (self::running_job_count() >= $maxConcurrent) {
                // Another video is encoding. Wait our turn rather than
                // doubling CPU/RAM load on the server.
                self::set_video_state($videoId, 'queued', '');
                self::enqueue_tick($videoId, 60);
                return;
            }

            // First attempt: every rendition in ONE FFmpeg pass (decode once).
            // Retries, and the "sequential" setting, go one rendition at a time.
            $fresh = array_values(array_filter($pending, static function ($r) { return 0 === (int) $r['attempts']; }));
            $single = 'single' === VidCellar_FFmpeg::settings()['abr_mode'];
            if ($single && count($fresh) > 1 && count($fresh) === count($pending)) {
                $launched = self::launch($video, $pending, true);
                if (is_wp_error($launched)) {
                    foreach ($pending as $row) {
                        self::fail_rendition($row, $launched->get_error_message(), 'vc_fatal' === $launched->get_error_code(), true);
                    }
                    self::enqueue_tick($videoId, 5);
                    return;
                }
            } else {
                $row = $pending[0];
                $launched = self::launch($video, [$row], false);
                if (is_wp_error($launched)) {
                    self::fail_rendition($row, $launched->get_error_message(), 'vc_fatal' === $launched->get_error_code());
                    self::enqueue_tick($videoId, 5);
                    return;
                }
            }
            self::set_video_state($videoId, 'processing', '');
            self::enqueue_tick($videoId, self::POLL_SECONDS);
            return;
        }

        // 3) Nothing running, nothing pending. With content protection on,
        //    encrypt every segment (AES-128) BEFORE the master playlist is
        //    published, so a clear segment is never served or offloaded.
        $hasReady = (bool) array_filter($rows, static function ($r) { return 'ready' === $r['status']; });
        if ($hasReady && class_exists('VidCellar_HLS_Crypto') && VidCellar_HLS_Crypto::wanted() && ! VidCellar_HLS_Crypto::is_encrypted($video)) {
            $encrypted = VidCellar_HLS_Crypto::step($videoId, (float) apply_filters('vidcellar_hls_encrypt_budget', 15.0));
            if ('continue' === $encrypted) {
                self::set_video_state($videoId, 'processing', '');
                self::enqueue_tick($videoId, 2);
                return;
            }
            if (is_wp_error($encrypted)) {
                // Fail closed: never publish a clear ladder when encryption is required.
                self::set_video_state($videoId, 'error', 'HLS encryption failed: ' . $encrypted->get_error_message());
                return;
            }
        }
        self::publish($videoId, $rows);
    }

    // ------------------------------------------------------------------
    // Probe & plan
    // ------------------------------------------------------------------

    /**
     * @return array|WP_Error {width,height,duration,fps,has_audio}
     */
    public static function probe(string $source)
    {
        $cmd = implode(' ', [
            escapeshellarg(self::ffprobe_path()),
            '-v error',
            '-show_entries', escapeshellarg('stream=codec_type,codec_name,pix_fmt,width,height,avg_frame_rate,duration:stream_tags=rotate,DURATION:stream_side_data=rotation:format=duration,bit_rate'),
            '-of json',
            escapeshellarg($source),
        ]);
        $result = VidCellar_FFmpeg::run_blocking($cmd, 60);
        if (0 !== $result['code']) {
            return new WP_Error('vc_probe', 'ffprobe could not read the video: ' . self::short_error($result['stderr']));
        }
        $json = json_decode($result['stdout'], true);
        if (! is_array($json) || empty($json['streams'])) {
            return new WP_Error('vc_probe', 'ffprobe returned no stream information.');
        }

        $video = null;
        $hasAudio = false;
        $audioCodec = '';
        foreach ($json['streams'] as $stream) {
            $type = $stream['codec_type'] ?? '';
            if ('video' === $type && null === $video && ! empty($stream['width'])) {
                $video = $stream;
            } elseif ('audio' === $type && ! $hasAudio) {
                $hasAudio = true;
                $audioCodec = (string) ($stream['codec_name'] ?? '');
            }
        }
        if (! $video) {
            return new WP_Error('vc_probe', 'The file does not contain a video stream.');
        }

        $w = (int) $video['width'];
        $h = (int) $video['height'];
        $rotation = 0;
        if (isset($video['tags']['rotate'])) {
            $rotation = (int) $video['tags']['rotate'];
        }
        foreach ((array) ($video['side_data_list'] ?? []) as $side) {
            if (isset($side['rotation'])) {
                $rotation = (int) $side['rotation'];
            }
        }
        // FFmpeg auto-rotates on decode, so plan with display dimensions.
        if (90 === abs($rotation % 180)) {
            [$w, $h] = [$h, $w];
        }

        $fps = 30.0;
        if (! empty($video['avg_frame_rate']) && false !== strpos($video['avg_frame_rate'], '/')) {
            [$num, $den] = array_map('floatval', explode('/', $video['avg_frame_rate'], 2));
            if ($den > 0 && $num > 0) {
                $fps = $num / $den;
            }
        }

        return [
            'width'     => $w,
            'height'    => $h,
            'duration'  => self::probe_duration($json, $video),
            'fps'       => $fps,
            'has_audio' => $hasAudio,
            'vcodec'    => (string) ($video['codec_name'] ?? ''),
            'pix_fmt'   => (string) ($video['pix_fmt'] ?? ''),
            'acodec'    => $audioCodec,
            'bit_rate'  => (int) ($json['format']['bit_rate'] ?? 0),
            'rotation'  => $rotation,
        ];
    }

    /**
     * Container duration, falling back to the video stream's own duration and
     * then the Matroska/WebM DURATION tag ("00:01:23.456000000"). Browser
     * recordings (MediaRecorder WebM) often have no container duration; with
     * no duration the encode progress could never be shown as a percentage.
     */
    private static function probe_duration(array $json, array $videoStream): float
    {
        $candidates = [
            $json['format']['duration'] ?? null,
            $videoStream['duration'] ?? null,
            $videoStream['tags']['DURATION'] ?? null,
        ];
        foreach ((array) ($json['streams'] ?? []) as $stream) {
            $candidates[] = $stream['duration'] ?? null;
            $candidates[] = $stream['tags']['DURATION'] ?? null;
        }
        foreach ($candidates as $value) {
            if (null === $value || '' === $value || 'N/A' === $value) {
                continue;
            }
            if (preg_match('/^(\d+):(\d{2}):(\d{2}(?:\.\d+)?)$/', (string) $value, $m)) {
                $seconds = (int) $m[1] * 3600 + (int) $m[2] * 60 + (float) $m[3];
            } else {
                $seconds = (float) $value;
            }
            if ($seconds > 0) {
                return $seconds;
            }
        }
        return 0.0;
    }

    /**
     * Pick renditions that do not upscale the source.
     */
    public static function plan(array $probe): array
    {
        $ladder = self::ladder();
        $short = min($probe['width'], $probe['height']);
        $portrait = $probe['height'] > $probe['width'];
        $hfr = $probe['fps'] > 31;
        $plan = [];

        foreach (self::selected_labels() as $label) {
            $def = $ladder[$label];
            // Allow a little slack so a 1072-line source still gets "1080p".
            if ($def['rung'] > $short + 16) {
                continue;
            }
            $plan[$label] = $def;
        }

        if (! $plan) {
            // Source smaller than every selected rung (e.g. 240p): encode a
            // single rendition at its native size rather than upscaling.
            $labels = array_keys($ladder);
            $label = end($labels);
            $plan[$label] = $ladder[$label];
            $plan[$label]['rung'] = self::even($short);
        }

        foreach ($plan as $label => $def) {
            $rung = min($def['rung'], self::even($short));
            if ($portrait) {
                $width = $rung;
                $height = self::even($probe['height'] * $rung / max(1, $probe['width']));
            } else {
                $height = $rung;
                $width = self::even($probe['width'] * $rung / max(1, $probe['height']));
            }
            $codecs = $def['avc'] . ($probe['has_audio'] ? ',mp4a.40.2' : '');
            $plan[$label] = array_merge($def, [
                'width'     => $width,
                'height'    => $height,
                'kbps'      => (int) round($def['kbps'] * ($hfr ? 1.5 : 1)),
                'codecs'    => $codecs,
                'has_audio' => $probe['has_audio'],
            ]);
        }
        return $plan;
    }

    private static function even(float $n): int
    {
        return max(2, (int) (2 * round($n / 2)));
    }

    // ------------------------------------------------------------------
    // Jobs
    // ------------------------------------------------------------------

    private static function rendition_dir(array $row): string
    {
        return trailingslashit(vidcellar_hls_video_dir((int) $row['video_id'])) . sanitize_file_name($row['label']);
    }

    /** Job folder (pid, exit_code, log, progress) of a single-pass encode. */
    private static function batch_dir(int $videoId): string
    {
        return trailingslashit(vidcellar_hls_video_dir($videoId)) . '_job';
    }

    /** Where the job files for a processing rendition live. */
    private static function job_dir(array $row): string
    {
        $batch = self::batch_dir((int) $row['video_id']);
        return is_dir($batch) ? $batch : self::rendition_dir($row);
    }

    private static function remember_pid(array $rows, int $pid): void
    {
        if ($pid < 1 || ! $rows || (int) $rows[0]['pid'] === $pid) {
            return;
        }
        global $wpdb;
        foreach ($rows as $row) {
            $wpdb->update(self::table(), ['pid' => $pid], ['id' => (int) $row['id']]);
        }
    }

    private static function playlist_complete(array $row): bool
    {
        $playlist = self::rendition_dir($row) . '/index.m3u8';
        return is_file($playlist) && false !== strpos((string) file_get_contents($playlist), '#EXT-X-ENDLIST');
    }

    /**
     * Start ONE detached FFmpeg process that encodes every row in $rows.
     *
     * The source is decoded once; -filter_complex splits the frames and
     * scales each branch, and every rendition gets its own encoder + HLS
     * muxer. With a single row this is simply a one-rendition encode.
     *
     * @param array $rows  Rendition rows to encode (all pending).
     * @param bool  $batch True for the single-pass, all-renditions job.
     * @return true|WP_Error
     */
    private static function launch(array $video, array $rows, bool $batch)
    {
        $videoId = (int) $video['id'];
        $source = self::source_path($video);
        if (! is_file($source)) {
            return new WP_Error('vc_fatal', 'The original video file could not be found.');
        }

        // Rough worst-case disk need: every rendition's peak bitrate × duration
        // plus 20% headroom. Fail fast instead of filling the disk mid-encode.
        $duration = max(1, (int) $video['duration_seconds']);
        $needed = 0;
        foreach ($rows as $row) {
            $needed += (int) ((((int) $row['target_kbps'] + 160) * 1000 / 8) * $duration * 1.2);
        }
        $free = @disk_free_space(vidcellar_storage_dir());
        if (false !== $free && $free < $needed) {
            return new WP_Error('vc_fatal', sprintf('Not enough disk space for %s (needs ~%s, %s free).', implode(', ', wp_list_pluck($rows, 'label')), size_format($needed), size_format($free)));
        }

        $ladder = self::ladder();
        $attempt = 1;
        foreach ($rows as $row) {
            if (! isset($ladder[$row['label']])) {
                return new WP_Error('vc_fatal', 'Unknown rendition ' . $row['label'] . '.');
            }
            $dir = self::rendition_dir($row);
            self::delete_dir($dir);
            if (! wp_mkdir_p($dir)) {
                return new WP_Error('vc_fatal', 'Could not create the HLS output folder.');
            }
            $attempt = max($attempt, (int) $row['attempts'] + 1);
        }

        // First attempt may use a GPU encoder; every retry uses libx264.
        // The final retry runs single-threaded: the most common silent
        // failure on small servers is the OOM-killer ending a big x264 job.
        $encoder = VidCellar_FFmpeg::resolve_encoder($attempt);
        $threads = $attempt >= self::MAX_ATTEMPTS ? 1 : VidCellar_FFmpeg::threads();
        $quality = VidCellar_FFmpeg::settings()['crf'];

        // GOP = 2 seconds, identical in every rendition, so segment
        // boundaries line up and players can switch cleanly.
        $probe = self::probe($source);
        $fps = is_wp_error($probe) ? 30.0 : (float) $probe['fps'];
        $gop = max(1, (int) round($fps * 2));

        $pix = VidCellar_FFmpeg::pixel_filter($encoder);
        $count = count($rows);
        $chains = [];
        if ($count > 1) {
            $chains[] = '[0:v:0]split=' . $count . implode('', array_map(static function ($i) { return '[s' . $i . ']'; }, range(0, $count - 1)));
        }
        foreach (array_values($rows) as $i => $row) {
            $in = $count > 1 ? '[s' . $i . ']' : '[0:v:0]';
            $chains[] = sprintf('%sscale=%d:%d:flags=bicubic,%s[v%d]', $in, (int) $row['width'], (int) $row['height'], $pix, $i);
        }

        $jobDir = $batch ? self::batch_dir($videoId) : self::rendition_dir($rows[0]);
        if ($batch) {
            self::delete_dir($jobDir);
        }

        $args = [
            escapeshellarg(self::ffmpeg_path()),
            '-hide_banner -nostdin -y -loglevel error',
            '-progress', escapeshellarg(trailingslashit($jobDir) . 'progress.txt'),
            VidCellar_FFmpeg::hw_input_args($encoder),
            '-i', escapeshellarg($source),
            '-filter_complex', escapeshellarg(implode(';', $chains)),
        ];
        foreach (array_values($rows) as $i => $row) {
            $def = $ladder[$row['label']];
            $label = sanitize_file_name($row['label']);
            $hasAudio = false !== strpos((string) $row['codecs'], 'mp4a');
            $args[] = implode(' ', array_filter([
                '-map', escapeshellarg('[v' . $i . ']'),
                $hasAudio ? '-map 0:a:0' : '',
                '-sn -dn',
                VidCellar_FFmpeg::video_codec_args($encoder, [
                    'quality' => $quality,
                    'kbps'    => (int) $row['target_kbps'],
                    'profile' => $def['profile'],
                    'level'   => $def['level'],
                    'gop'     => $gop,
                ]),
                '-force_key_frames', escapeshellarg('expr:gte(t,n_forced*2)'),
                $hasAudio ? '-c:a aac -ac 2 -ar 48000 -b:a ' . (int) $def['audio'] . 'k' : '-an',
                '-threads', (string) $threads,
                '-max_muxing_queue_size 1024',
                '-f hls -hls_time 6 -hls_playlist_type vod',
                // fMP4/CMAF segments: playable by HLS today and reusable by a
                // DASH manifest later without re-encoding.
                '-hls_segment_type fmp4 -hls_fmp4_init_filename init.mp4',
                '-hls_segment_filename', escapeshellarg($label . '/seg_%05d.m4s'),
                '-hls_flags independent_segments',
                escapeshellarg($label . '/index.m3u8'),
            ], 'strlen'));
        }
        $command = implode(' ', array_filter($args, 'strlen'));

        $launched = VidCellar_FFmpeg::launch_detached($command, vidcellar_hls_video_dir($videoId), $jobDir);
        if (is_wp_error($launched)) {
            return $launched;
        }
        file_put_contents(trailingslashit($jobDir) . 'encoder', $encoder); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin-owned private job folder.
        // Remember the real source duration next to the job, so progress can
        // be shown as a percentage even when the video row has no duration.
        $probeDuration = is_wp_error($probe) ? 0.0 : (float) $probe['duration'];
        if ($probeDuration > 0) {
            file_put_contents(trailingslashit($jobDir) . 'duration', (string) $probeDuration); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plugin-owned private job folder.
            if ((int) $video['duration_seconds'] < 1) {
                vidcellar_update_video($videoId, ['duration_seconds' => (int) round($probeDuration)]);
            }
        }

        global $wpdb;
        foreach ($rows as $row) {
            $wpdb->update(self::table(), [
                'status'      => 'processing',
                'attempts'    => (int) $row['attempts'] + 1,
                'pid'         => 0,
                'error'       => null,
                'started_at'  => current_time('mysql', true),
                'finished_at' => null,
            ], ['id' => (int) $row['id']]);
        }

        return true;
    }

    /**
     * @return array{state:string,message?:string,fatal?:bool}
     */
    private static function check_job(array $row): array
    {
        $started = $row['started_at'] ? (int) strtotime($row['started_at'] . ' UTC') : 0;
        $state = VidCellar_FFmpeg::check_process(self::rendition_dir($row), (int) $row['pid'], $started, self::STALL_SECONDS, self::MAX_RUNTIME);
        if ('running' === $state['state']) {
            self::remember_pid([$row], (int) $state['pid']);
            return ['state' => 'running'];
        }
        if ('exited' === $state['state']) {
            if (0 === (int) $state['code'] && self::playlist_complete($row)) {
                return ['state' => 'done'];
            }
            return ['state' => 'failed', 'message' => VidCellar_FFmpeg::exit_message((int) $state['code'], (string) $state['log'])];
        }
        return $state;
    }

    /**
     * Settle every rendition of a finished single-pass job. Renditions whose
     * playlist is complete are kept; the rest are queued for a solo retry.
     */
    private static function finish_batch(array $processing, array $state): void
    {
        if ('exited' === $state['state']) {
            $message = 0 === (int) $state['code']
                ? 'The rendition output was incomplete.'
                : VidCellar_FFmpeg::exit_message((int) $state['code'], (string) $state['log']);
            foreach ($processing as $row) {
                if (self::playlist_complete($row)) {
                    self::complete_rendition($row);
                } else {
                    self::fail_rendition($row, $message, false, true);
                }
            }
            return;
        }
        foreach ($processing as $row) {
            self::fail_rendition($row, (string) ($state['message'] ?? 'Encoding failed.'), ! empty($state['fatal']), true);
        }
    }

    private static function complete_rendition(array $row): void
    {
        $dir = self::rendition_dir($row);
        $bw = self::measure_bandwidth($dir . '/index.m3u8');
        foreach (['pid', 'exit_code', 'progress.txt', 'ffmpeg.log', 'encoder', 'duration'] as $tmp) {
            wp_delete_file($dir . '/' . $tmp);
        }
        global $wpdb;
        $wpdb->update(self::table(), [
            'status'        => 'ready',
            'bandwidth'     => $bw['peak'],
            'avg_bandwidth' => $bw['average'],
            'pid'           => 0,
            'error'         => null,
            'finished_at'   => current_time('mysql', true),
        ], ['id' => (int) $row['id']]);
    }

    /**
     * @param bool $batch The failure came from the shared single-pass job:
     *                    count it as attempt 1 so the retry runs alone.
     */
    private static function fail_rendition(array $row, string $message, bool $fatal = false, bool $batch = false): void
    {
        $attempts = max($batch ? 1 : 0, (int) $row['attempts']);
        $retry = ! $fatal && $attempts < self::MAX_ATTEMPTS;
        global $wpdb;
        $wpdb->update(self::table(), [
            'status'      => $retry ? 'pending' : 'error',
            'attempts'    => $attempts,
            'pid'         => 0,
            'error'       => substr($message, 0, 1000),
            'finished_at' => current_time('mysql', true),
        ], ['id' => (int) $row['id']]);
        if (! $retry) {
            self::delete_dir(self::rendition_dir($row));
        }
    }

    /**
     * BANDWIDTH in a master playlist must be the PEAK segment bitrate, or
     * Safari/AVPlayer may pick a rendition the connection cannot sustain.
     * Measure real segment sizes instead of trusting the target bitrate.
     */
    public static function measure_bandwidth(string $playlist): array
    {
        $peak = 0.0;
        $bits = 0.0;
        $seconds = 0.0;
        $lines = is_file($playlist) ? file($playlist, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $dir = dirname($playlist);
        $duration = 0.0;
        foreach ((array) $lines as $line) {
            if (0 === strpos($line, '#EXTINF:')) {
                $duration = (float) substr($line, 8);
                continue;
            }
            if ('' === $line || '#' === $line[0] || $duration <= 0) {
                continue;
            }
            $size = @filesize($dir . '/' . basename($line));
            if ($size) {
                $segmentBits = $size * 8;
                $peak = max($peak, $segmentBits / $duration);
                $bits += $segmentBits;
                $seconds += $duration;
            }
            $duration = 0.0;
        }
        return [
            'peak'    => (int) ceil($peak),
            'average' => $seconds > 0 ? (int) ceil($bits / $seconds) : 0,
        ];
    }

    private static function publish(int $videoId, array $rows): void
    {
        $ready = array_values(array_filter($rows, static function ($r) { return 'ready' === $r['status']; }));
        $failed = array_values(array_filter($rows, static function ($r) { return 'error' === $r['status']; }));

        if (! $ready) {
            $first = $failed ? (string) $failed[0]['error'] : 'No renditions were produced.';
            self::set_video_state($videoId, 'error', $first);
            return;
        }

        $master = self::build_master_playlist($ready);
        $dir = vidcellar_hls_video_dir($videoId);
        $tmp = $dir . '/master.m3u8.tmp';
        if (false === file_put_contents($tmp, $master) || ! @rename($tmp, $dir . '/master.m3u8')) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publish inside plugin-owned private storage.
            wp_delete_file($tmp);
            self::set_video_state($videoId, 'error', 'Could not write the master playlist.');
            return;
        }

        global $wpdb;
        $wpdb->update(vidcellar_videos_table(), [
            'abr_manifest' => 'hls/' . $videoId . '/master.m3u8',
            'abr_provider' => 'local',
        ], ['id' => $videoId]);
        $note = $failed ? 'Published without: ' . implode(', ', wp_list_pluck($failed, 'label')) . '.' : '';
        self::set_video_state($videoId, 'ready', $note);
        do_action('vidcellar_abr_ready', $videoId);
    }

    /**
     * Variant order matters: Safari starts with the FIRST listed variant.
     * Put a mid-quality rendition (≤720p) first for a fast, sharp start,
     * then the rest from highest to lowest.
     */
    public static function build_master_playlist(array $ready): string
    {
        usort($ready, static function ($a, $b) { return (int) $b['bandwidth'] <=> (int) $a['bandwidth']; });
        $startIndex = 0;
        foreach ($ready as $i => $r) {
            if ((int) min($r['width'], $r['height']) <= 720) {
                $startIndex = $i;
                break;
            }
        }
        $start = $ready[$startIndex];
        unset($ready[$startIndex]);
        array_unshift($ready, $start);

        $out = ["#EXTM3U", "#EXT-X-VERSION:7", "#EXT-X-INDEPENDENT-SEGMENTS"];
        foreach ($ready as $r) {
            $bandwidth = max(1, (int) $r['bandwidth'] ?: (int) $r['target_kbps'] * 1000);
            $attrs = 'BANDWIDTH=' . $bandwidth;
            if ((int) $r['avg_bandwidth'] > 0) {
                $attrs .= ',AVERAGE-BANDWIDTH=' . (int) $r['avg_bandwidth'];
            }
            $attrs .= ',RESOLUTION=' . (int) $r['width'] . 'x' . (int) $r['height'];
            $attrs .= ',CODECS="' . preg_replace('/[^A-Za-z0-9.,]/', '', (string) $r['codecs']) . '"';
            $out[] = '#EXT-X-STREAM-INF:' . $attrs;
            $out[] = sanitize_file_name($r['label']) . '/index.m3u8';
        }
        return implode("\n", $out) . "\n";
    }

    // ------------------------------------------------------------------
    // Cleanup & state
    // ------------------------------------------------------------------

    /**
     * Remove all derived HLS output for a video (never the original upload).
     */
    public static function purge(int $videoId, bool $resetVideo = true): void
    {
        /** Fires before local HLS output is removed (rebuild or delete). */
        do_action('vidcellar_abr_purged', $videoId);
        $batchPid = self::batch_dir($videoId) . '/pid';
        if (is_file($batchPid)) {
            VidCellar_FFmpeg::kill((int) trim((string) file_get_contents($batchPid)));
        }
        foreach (self::get_renditions($videoId) as $row) {
            if ('processing' === $row['status']) {
                $pid = (int) $row['pid'];
                if ($pid < 1 && is_file(self::rendition_dir($row) . '/pid')) {
                    $pid = (int) trim((string) file_get_contents(self::rendition_dir($row) . '/pid'));
                }
                VidCellar_FFmpeg::kill($pid);
            }
        }
        global $wpdb;
        $wpdb->delete(self::table(), ['video_id' => $videoId]);
        self::delete_dir(vidcellar_hls_video_dir($videoId));
        if ($resetVideo && vidcellar_get_video($videoId, false)) {
            $wpdb->update(vidcellar_videos_table(), ['abr_manifest' => '', 'abr_provider' => 'local'], ['id' => $videoId]);
            self::set_video_state($videoId, 'not_started', '');
        }
        VidCellar_FFmpeg::unschedule(self::TICK_HOOK, [$videoId], self::GROUP);
    }

    public static function set_video_state(int $videoId, string $status, string $error): void
    {
        global $wpdb;
        $wpdb->update(vidcellar_videos_table(), [
            'abr_status'     => $status,
            'abr_error'      => '' === $error ? null : substr($error, 0, 1000),
            'abr_updated_at' => current_time('mysql', true),
        ], ['id' => $videoId]);
    }

    public static function get_renditions(int $videoId): array
    {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE video_id = %d ORDER BY height DESC, id ASC',
            self::table(),
            $videoId
        ), ARRAY_A);
    }

    private static function running_job_count(): int
    {
        global $wpdb;
        // A single-pass job marks all of its renditions 'processing'; count
        // encoding VIDEOS, not rows.
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT video_id) FROM %i WHERE status = 'processing'", self::table()));
    }

    /**
     * Human summary for the admin list (and the live progress poller).
     *
     * percent  progress of the rendition(s) encoding right now (0–100)
     * overall  progress of the whole ladder, counting finished renditions
     * phase    queued | encoding | encrypting | ready | error | …
     */
    public static function summary(array $video): array
    {
        $rows = self::get_renditions((int) $video['id']);
        $summary = [
            'status'   => (string) ($video['abr_status'] ?? 'not_started'),
            'phase'    => (string) ($video['abr_status'] ?? 'not_started'),
            'error'    => (string) ($video['abr_error'] ?? ''),
            'ready'    => 0,
            'total'    => count($rows),
            'current'  => '',
            'percent'  => 0,
            'overall'  => 0,
            'encoded'  => 0,
            'duration' => (int) ($video['duration_seconds'] ?? 0),
            'speed'    => 0.0,
            'eta'      => 0,
            'known'    => true,
            'labels'   => [],
            'encoder'  => '',
            'encrypted'=> class_exists('VidCellar_HLS_Crypto') ? VidCellar_HLS_Crypto::is_encrypted($video) : false,
        ];
        $current = [];
        $processingRows = [];
        foreach ($rows as $row) {
            if ('ready' === $row['status']) {
                $summary['ready']++;
                $summary['labels'][] = self::display_name((string) $row['label']);
            }
            if ('processing' === $row['status']) {
                $current[] = self::display_name((string) $row['label']);
                $processingRows[] = $row;
            }
        }
        if ($processingRows) {
            $p = self::progress($processingRows[0], (int) $video['duration_seconds']);
            $summary['percent']  = $p['percent'];
            $summary['encoded']  = $p['encoded'];
            $summary['duration'] = $p['duration'];
            $summary['speed']    = $p['speed'];
            $summary['eta']      = $p['eta'];
            $summary['known']    = $p['known'];
            $summary['encoder']  = self::job_encoder($processingRows[0]);
            $summary['phase']    = 'encoding';
        }
        $summary['current'] = implode(' + ', $current);

        // A single-pass job encodes every processing rendition at the same
        // time, so they all share one percentage.
        if ($summary['total'] > 0) {
            $inFlight = count($processingRows);
            $done = $summary['ready'] + ($inFlight * $summary['percent'] / 100);
            $summary['overall'] = (int) max(0, min(100, floor($done / $summary['total'] * 100)));
        }
        if (in_array($summary['status'], ['queued', 'processing', 'ready'], true) && ! $processingRows && class_exists('VidCellar_HLS_Crypto')) {
            $enc = VidCellar_HLS_Crypto::progress((int) $video['id']);
            if (null !== $enc) {
                $summary['phase'] = 'encrypting';
                $summary['percent'] = $enc;
                $summary['overall'] = $enc;
                $summary['known'] = true;
            }
        }
        if ('ready' === $summary['status'] && 'encrypting' !== $summary['phase']) {
            $summary['percent'] = 100;
            $summary['overall'] = 100;
        }
        return $summary;
    }

    /**
     * Progress of a running rendition job.
     *
     * @return array{percent:int,encoded:int,duration:int,speed:float,eta:int,known:bool}
     */
    public static function progress(array $row, int $duration): array
    {
        $dir = self::job_dir($row);
        $info = VidCellar_FFmpeg::progress_info($dir . '/progress.txt');
        if ($duration < 1 && is_file($dir . '/duration')) {
            $duration = (int) round((float) file_get_contents($dir . '/duration'));
        }
        $encoded = $info['seconds'];
        if ($encoded <= 0) {
            // No usable -progress output (very old FFmpeg, or a job started
            // by an earlier version): estimate from the segments written so
            // far. Every segment is ~6 s (hls_time).
            $segments = glob(self::rendition_dir($row) . '/seg_*.m4s');
            $encoded = max(0, (count((array) $segments) - 1) * 6);
        }
        $out = [
            'percent'  => 0,
            'encoded'  => (int) floor($encoded),
            'duration' => max(0, $duration),
            'speed'    => round($info['speed'], 2),
            'eta'      => 0,
            'known'    => $duration > 0,
        ];
        if ($duration > 0) {
            $out['percent'] = (int) max(0, min(99, floor($encoded / $duration * 100)));
            if ($info['speed'] > 0) {
                $out['eta'] = (int) max(0, round(($duration - $encoded) / $info['speed']));
            }
        }
        return $out;
    }

    private static function job_encoder(array $row): string
    {
        $file = self::job_dir($row) . '/encoder';
        return is_file($file) ? VidCellar_FFmpeg::encoder_name(trim((string) file_get_contents($file))) : '';
    }

    // ------------------------------------------------------------------
    // Cloud webhook
    // ------------------------------------------------------------------

    public static function register_routes(): void
    {
        register_rest_route('vidcellar/v1', '/abr/webhook', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_webhook'],
            'permission_callback' => [__CLASS__, 'verify_webhook'],
        ]);
    }

    public static function webhook_url(): string
    {
        return rest_url('vidcellar/v1/abr/webhook');
    }

    /**
     * Signed webhooks: X-VidCellar-Timestamp + X-VidCellar-Signature where
     * signature = hex(HMAC-SHA256(secret, timestamp + "." + raw_body)).
     * Rejects anything older than 5 minutes to stop replays.
     */
    public static function verify_webhook(WP_REST_Request $request): bool
    {
        $secret = (string) get_option('vidcellar_abr_webhook_secret', '');
        $timestamp = (int) $request->get_header('x_vidcellar_timestamp');
        $signature = strtolower((string) $request->get_header('x_vidcellar_signature'));
        if ('' === $secret || '' === $signature || abs(time() - $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $request->get_body(), $secret);
        return hash_equals($expected, $signature);
    }

    /**
     * Body (JSON):
     * {
     *   "video_id": 12, "provider": "bunny", "status": "ready|processing|error",
     *   "manifest_url": "https://cdn.example.com/…/playlist.m3u8",
     *   "renditions": [{"label":"720p","width":1280,"height":720,"bandwidth":3100000,"codecs":"avc1.640028,mp4a.40.2"}],
     *   "error": ""
     * }
     */
    public static function handle_webhook(WP_REST_Request $request)
    {
        $body = json_decode($request->get_body(), true);
        if (! is_array($body)) {
            return new WP_Error('vc_bad_json', 'Invalid JSON body.', ['status' => 400]);
        }
        $videoId = absint($body['video_id'] ?? 0);
        if (! $videoId || ! vidcellar_get_video($videoId, false)) {
            return new WP_Error('vc_not_found', 'Unknown video.', ['status' => 404]);
        }
        $status = sanitize_key((string) ($body['status'] ?? ''));
        $provider = sanitize_key((string) ($body['provider'] ?? 'remote')) ?: 'remote';

        if ('error' === $status) {
            self::set_video_state($videoId, 'error', sanitize_text_field((string) ($body['error'] ?? 'The provider reported an error.')));
            return new WP_REST_Response(['ok' => true], 200);
        }
        if ('ready' !== $status) {
            self::set_video_state($videoId, 'remote_processing', '');
            return new WP_REST_Response(['ok' => true], 200);
        }

        $manifest = esc_url_raw((string) ($body['manifest_url'] ?? ''), ['https']);
        if ('' === $manifest || ! wp_http_validate_url($manifest)) {
            return new WP_Error('vc_bad_manifest', 'manifest_url must be a public https URL.', ['status' => 400]);
        }

        global $wpdb;
        $wpdb->delete(self::table(), ['video_id' => $videoId]);
        foreach ((array) ($body['renditions'] ?? []) as $r) {
            if (! is_array($r) || empty($r['label'])) {
                continue;
            }
            $wpdb->insert(self::table(), [
                'video_id'  => $videoId,
                'protocol'  => 'hls',
                'label'     => substr(sanitize_key((string) $r['label']), 0, 20),
                'width'     => absint($r['width'] ?? 0),
                'height'    => absint($r['height'] ?? 0),
                'bandwidth' => absint($r['bandwidth'] ?? 0),
                'codecs'    => substr(preg_replace('/[^A-Za-z0-9.,]/', '', (string) ($r['codecs'] ?? '')), 0, 100),
                'playlist'  => esc_url_raw((string) ($r['playlist'] ?? ''), ['https']),
                'status'    => 'ready',
            ]);
        }
        $wpdb->update(vidcellar_videos_table(), ['abr_manifest' => $manifest, 'abr_provider' => $provider], ['id' => $videoId]);
        self::set_video_state($videoId, 'ready', '');
        do_action('vidcellar_abr_ready', $videoId);
        return new WP_REST_Response(['ok' => true], 200);
    }

    // ------------------------------------------------------------------
    // Utilities
    // ------------------------------------------------------------------

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'vidcellar_renditions';
    }

    private static function source_path(array $video): string
    {
        return trailingslashit(vidcellar_storage_dir()) . basename((string) $video['video_filename']);
    }

    private static function acquire_lock(int $videoId): bool
    {
        $key = 'vidcellar_abr_lock_' . $videoId;
        // add_option() is atomic: it fails if the row already exists.
        if (add_option($key, time(), '', false)) {
            return true;
        }
        $since = (int) get_option($key, 0);
        if ($since && time() - $since > 120) {
            // A previous tick died mid-step (fatal error, timeout).
            delete_option($key);
            return add_option($key, time(), '', false);
        }
        return false;
    }

    private static function release_lock(int $videoId): void
    {
        delete_option('vidcellar_abr_lock_' . $videoId);
    }

    private static function short_error(string $text): string
    {
        return VidCellar_FFmpeg::short_error($text);
    }

    private static function delete_dir(string $dir): void
    {
        // Only ever delete inside the plugin's HLS folder.
        VidCellar_FFmpeg::delete_dir_within($dir, vidcellar_hls_dir());
    }
}

// phpcs:enable Generic.PHP.ForbiddenFunctions.Found, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
