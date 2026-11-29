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
 * Per-video subtitles, alternate audio and chapters (VidCellar → Captions & Chapters).
 *
 * Stored as JSON in the `player_tracks` column of {prefix}vidcellar_videos
 * (VidCellar videos are rows, not posts, so post meta is not available):
 *
 *   {
 *     "chapters_mode": "none|text|vtt|description",
 *     "chapters_text": "0:00 Intro\n1:35 Setup",
 *     "chapters_vtt":  123,                      // attachment ID
 *     "subtitles": [ {"lang":"en","label":"English","kind":"subtitles","attachment_id":45,"default":1} ],
 *     "audio":     [ {"lang":"es","label":"Español","file":"audio/12/es-k3j9x2.mp3","mime":"audio/mpeg","size":123} ],
 *     "original_audio_label": "English"
 *   }
 *
 * Subtitle and chapter files live in the Media Library (public URLs; they
 * are rarely sensitive). Alternate audio is different: when saved, the chosen
 * Media Library file is MOVED into private storage (vidcellar-private/videos/
 * audio/{id}/) and its attachment removed, and the player receives only
 * expiring, access-checked URLs from VidCellar_Audio_Stream.
 */
class VidCellar_Player_Tracks
{
    public const PAGE = 'vidcellar-tracks';

    public static function init(): void
    {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 21 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_assets' ] );
        add_action( 'admin_post_vidcellar_save_tracks', [ __CLASS__, 'handle_save' ] );
        add_action( 'vidcellar_admin_video_status', [ __CLASS__, 'video_list_link' ] );
        add_filter( 'upload_mimes', [ __CLASS__, 'allow_vtt' ] );
    }

    /**
     * WordPress usually allows .vtt already; make sure admins can upload it.
     */
    public static function allow_vtt( array $mimes ): array
    {
        if ( current_user_can( 'manage_options' ) && ! isset( $mimes['vtt'] ) ) {
            $mimes['vtt'] = 'text/vtt';
        }
        return $mimes;
    }

    // ------------------------------------------------------------------
    // Data
    // ------------------------------------------------------------------

    public static function empty_data(): array
    {
        return [
            'chapters_mode'        => 'none',
            'chapters_text'        => '',
            'chapters_vtt'         => 0,
            'subtitles'            => [],
            'audio'                => [],
            'original_audio_label' => '',
        ];
    }

    /**
     * Stored data for a video row (array from vidcellar_get_video(, false)).
     */
    public static function get( array $video ): array
    {
        $raw = isset( $video['player_tracks'] ) ? (string) $video['player_tracks'] : '';
        $data = '' !== $raw ? json_decode( $raw, true ) : null;
        return self::normalize( is_array( $data ) ? $data : [] );
    }

    private static function lang( $value ): string
    {
        // BCP 47-ish: "en", "pt-BR", "zh-Hant". Max 35 chars per RFC 5646.
        $value = is_string( $value ) ? trim( $value ) : '';
        return preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $value ) ? $value : '';
    }

    public static function normalize( array $in ): array
    {
        $out = self::empty_data();
        $mode = isset( $in['chapters_mode'] ) ? sanitize_key( (string) $in['chapters_mode'] ) : 'none';
        $out['chapters_mode'] = in_array( $mode, [ 'none', 'text', 'vtt', 'description' ], true ) ? $mode : 'none';
        $out['chapters_text'] = isset( $in['chapters_text'] ) ? sanitize_textarea_field( (string) $in['chapters_text'] ) : '';
        $out['chapters_vtt'] = absint( $in['chapters_vtt'] ?? 0 );
        $out['original_audio_label'] = isset( $in['original_audio_label'] ) ? sanitize_text_field( (string) $in['original_audio_label'] ) : '';

        $has_default = false;
        foreach ( ( isset( $in['subtitles'] ) && is_array( $in['subtitles'] ) ? $in['subtitles'] : [] ) as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $id = absint( $row['attachment_id'] ?? 0 );
            $lang = self::lang( $row['lang'] ?? '' );
            if ( ! $id || '' === $lang ) {
                continue;
            }
            $default = ! empty( $row['default'] ) && ! $has_default;
            $has_default = $has_default || $default;
            $out['subtitles'][] = [
                'lang'          => $lang,
                'label'         => sanitize_text_field( (string) ( $row['label'] ?? '' ) ) ?: $lang,
                'kind'          => ( isset( $row['kind'] ) && 'captions' === $row['kind'] ) ? 'captions' : 'subtitles',
                'attachment_id' => $id,
                'default'       => $default ? 1 : 0,
            ];
            if ( count( $out['subtitles'] ) >= 20 ) {
                break;
            }
        }

        $seen_langs = [];
        foreach ( ( isset( $in['audio'] ) && is_array( $in['audio'] ) ? $in['audio'] : [] ) as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $lang = self::lang( $row['lang'] ?? '' );
            $id   = absint( $row['attachment_id'] ?? 0 );
            $file = isset( $row['file'] ) ? (string) $row['file'] : '';
            // A private file (2.0 storage) and/or a newly picked attachment
            // that handle_save() moves into private storage.
            if ( '' === $lang || ( ! $id && ! preg_match( '#^audio/\d+/[a-z0-9-]+\.[a-z0-9]{2,5}$#', $file ) ) ) {
                continue;
            }
            if ( isset( $seen_langs[ strtolower( $lang ) ] ) ) {
                continue; // one file per language: the language is the URL key
            }
            $seen_langs[ strtolower( $lang ) ] = true;
            $out['audio'][] = [
                'lang'          => $lang,
                'label'         => sanitize_text_field( (string) ( $row['label'] ?? '' ) ) ?: $lang,
                'attachment_id' => $id,
                'file'          => $file,
                'mime'          => isset( $row['mime'] ) ? sanitize_mime_type( (string) $row['mime'] ) : '',
                'size'          => absint( $row['size'] ?? 0 ),
            ];
            if ( count( $out['audio'] ) >= 10 ) {
                break;
            }
        }
        return $out;
    }

    private static function is_vtt_attachment( int $id ): bool
    {
        if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
            return false;
        }
        $file = (string) get_attached_file( $id );
        $mime = (string) get_post_mime_type( $id );
        return 'vtt' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) || 'text/vtt' === $mime;
    }

    private static function is_audio_attachment( int $id ): bool
    {
        return $id > 0 && 0 === strpos( (string) get_post_mime_type( $id ), 'audio/' );
    }

    /**
     * Parse "0:00 Intro", "01:02:03 - Part two", "[12:30] Q&A" lines.
     *
     * @return array<int,array{start:float,title:string}>
     */
    public static function parse_timestamps( string $text ): array
    {
        $chapters = [];
        foreach ( preg_split( '/\R/', $text ) as $line ) {
            if ( ! preg_match( '/^\s*[\[(]?((?:\d{1,2}:)?\d{1,2}:\d{2})[\])]?\s*(?:[-–—:|.]\s*)?(.+?)\s*$/u', $line, $m ) ) {
                continue;
            }
            $parts = array_map( 'intval', explode( ':', $m[1] ) );
            $seconds = 0;
            foreach ( $parts as $p ) {
                $seconds = $seconds * 60 + $p;
            }
            $chapters[ $seconds ] = [ 'start' => (float) $seconds, 'title' => wp_strip_all_tags( $m[2] ) ];
        }
        ksort( $chapters );
        return array_values( $chapters );
    }

    /**
     * What the JS player receives for a video.
     */
    public static function client_data( array $video ): array
    {
        $d = self::get( $video );
        $out = [
            'chapters'    => [],
            'chaptersUrl' => '',
            'subtitles'   => [],
            'audio'       => [],
            'originalAudioLabel' => $d['original_audio_label'],
        ];

        if ( 'text' === $d['chapters_mode'] ) {
            $out['chapters'] = self::parse_timestamps( $d['chapters_text'] );
        } elseif ( 'description' === $d['chapters_mode'] ) {
            // YouTube-style: timestamps typed into the video description.
            $out['chapters'] = self::parse_timestamps( (string) ( $video['description'] ?? '' ) );
        } elseif ( 'vtt' === $d['chapters_mode'] && self::is_vtt_attachment( $d['chapters_vtt'] ) ) {
            $out['chaptersUrl'] = esc_url_raw( (string) wp_get_attachment_url( $d['chapters_vtt'] ) );
        }

        foreach ( $d['subtitles'] as $t ) {
            if ( ! self::is_vtt_attachment( (int) $t['attachment_id'] ) ) {
                continue;
            }
            $out['subtitles'][] = [
                'lang'    => $t['lang'],
                'label'   => $t['label'],
                'kind'    => $t['kind'],
                'src'     => esc_url_raw( (string) wp_get_attachment_url( (int) $t['attachment_id'] ) ),
                'default' => (bool) $t['default'],
            ];
        }
        $video_id = (int) ( $video['id'] ?? 0 );
        foreach ( $d['audio'] as $a ) {
            if ( '' !== $a['file'] ) {
                // Protected: expiring, access-checked URL (VidCellar_Audio_Stream).
                if ( '' === VidCellar_Audio_Stream::path( $video_id, $a['file'] ) ) {
                    continue;
                }
                $signed = VidCellar_Audio_Stream::signed( $video_id, $a['lang'] );
                $out['audio'][] = [
                    'lang'    => $a['lang'],
                    'label'   => $a['label'],
                    'src'     => esc_url_raw( $signed['url'] ),
                    'expires' => $signed['expires'],
                    'refresh' => esc_url_raw( $signed['refresh'] ),
                ];
            }
            // Rows still pointing at a Media Library attachment (not yet
            // migrated) are not sent: they would expose a public URL.
        }

        /**
         * Filter the tracks sent to the player (e.g. to add signed CDN URLs
         * or chapters from another source).
         *
         * @param array $out   chapters, chaptersUrl, subtitles, audio, originalAudioLabel.
         * @param array $video Video row.
         */
        return (array) apply_filters( 'vidcellar_player_tracks', $out, $video );
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    public static function menu(): void
    {
        add_submenu_page(
            'vidcellar',
            __( 'Captions & Chapters', 'vidcellar-lite' ),
            __( 'Captions & Chapters', 'vidcellar-lite' ),
            'manage_options',
            self::PAGE,
            [ __CLASS__, 'render_page' ]
        );
    }

    public static function admin_assets( string $hook ): void
    {
        if ( 'vidcellar_page_' . self::PAGE !== $hook ) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style( 'vidcellar-admin-player', VIDCELLAR_PLUGIN_URL . 'assets/css/admin-player.css', [], VIDCELLAR_VERSION );
        wp_enqueue_script( 'vidcellar-admin-tracks', VIDCELLAR_PLUGIN_URL . 'assets/js/admin-tracks.js', [ 'jquery' ], VIDCELLAR_VERSION, true );
        wp_localize_script(
            'vidcellar-admin-tracks',
            'vidcellarTracksAdmin',
            [
                'chooseVtt'   => __( 'Choose a WebVTT (.vtt) file', 'vidcellar-lite' ),
                'chooseAudio' => __( 'Choose an audio file', 'vidcellar-lite' ),
                'use'         => __( 'Use this file', 'vidcellar-lite' ),
                'noFile'      => __( 'No file selected', 'vidcellar-lite' ),
            ]
        );
    }

    public static function video_list_link( array $video ): void
    {
        $d = self::get( $video );
        $count = count( $d['subtitles'] ) + count( $d['audio'] ) + ( 'none' === $d['chapters_mode'] ? 0 : 1 );
        printf(
            '<br><a href="%s">%s</a>',
            esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&video_id=' . (int) $video['id'] ) ),
            esc_html( $count ? sprintf( /* translators: %d: number of configured tracks */ __( 'Captions & chapters (%d)', 'vidcellar-lite' ), $count ) : __( 'Add captions & chapters', 'vidcellar-lite' ) )
        );
    }

    /**
     * Move newly picked Media Library audio into private storage, keep
     * existing private files, and delete files that were removed or replaced.
     *
     * @param int   $video_id
     * @param array $rows     Normalized rows from the form.
     * @param array $old_rows Rows stored before this save.
     * @param array $warnings Collected admin warnings (by reference).
     * @return array Rows to store (file/mime/size only, no attachment IDs).
     */
    private static function store_audio( int $video_id, array $rows, array $old_rows, array &$warnings ): array
    {
        $old_by_file = [];
        foreach ( $old_rows as $old ) {
            if ( '' !== $old['file'] ) {
                $old_by_file[ $old['file'] ] = $old;
            }
        }
        $kept = [];
        $out  = [];
        foreach ( $rows as $row ) {
            if ( $row['attachment_id'] ) {
                // New or replacement file picked from the Media Library.
                $stored = self::move_attachment_to_private( $video_id, $row['attachment_id'], $row['lang'] );
                if ( is_wp_error( $stored ) ) {
                    $warnings[] = sprintf( /* translators: 1: track label, 2: reason */ __( '"%1$s" was not saved: %2$s', 'vidcellar-lite' ), $row['label'], $stored->get_error_message() );
                    // Keep the previous private file for this row, if any.
                    if ( '' !== $row['file'] && isset( $old_by_file[ $row['file'] ] ) ) {
                        $kept[ $row['file'] ] = true;
                        $out[] = array_merge( $old_by_file[ $row['file'] ], [ 'lang' => $row['lang'], 'label' => $row['label'] ] );
                    }
                    continue;
                }
                $out[] = [ 'lang' => $row['lang'], 'label' => $row['label'], 'attachment_id' => 0 ] + $stored;
                continue;
            }
            // Existing private file: only trust what we stored (never the
            // posted mime/size/path), and only for this video.
            if ( isset( $old_by_file[ $row['file'] ] ) && VidCellar_Audio_Stream::valid_file( $video_id, $row['file'] ) ) {
                $kept[ $row['file'] ] = true;
                $out[] = array_merge( $old_by_file[ $row['file'] ], [ 'lang' => $row['lang'], 'label' => $row['label'], 'attachment_id' => 0 ] );
            }
        }
        // Delete private files no row uses any more (removed or replaced).
        foreach ( $old_by_file as $file => $old ) {
            if ( ! isset( $kept[ $file ] ) ) {
                $path = VidCellar_Audio_Stream::path( $video_id, $file );
                if ( '' !== $path ) {
                    wp_delete_file( $path );
                }
            }
        }
        return $out;
    }

    /**
     * Move an audio attachment's file out of the public uploads folder into
     * vidcellar-private/videos/audio/{video_id}/ and delete the attachment, so
     * no public URL to it remains.
     *
     * @return array{file:string,mime:string,size:int}|WP_Error
     */
    private static function move_attachment_to_private( int $video_id, int $attachment_id, string $lang )
    {
        if ( ! self::is_audio_attachment( $attachment_id ) ) {
            return new WP_Error( 'vidcellar_not_audio', __( 'the selected file is not an audio file.', 'vidcellar-lite' ) );
        }
        $source = (string) get_attached_file( $attachment_id );
        if ( '' === $source || ! is_file( $source ) ) {
            return new WP_Error( 'vidcellar_missing', __( 'the file could not be found on the server.', 'vidcellar-lite' ) );
        }
        $ext = strtolower( (string) pathinfo( $source, PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, [ 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wav', 'weba', 'webm', 'flac' ], true ) ) {
            return new WP_Error( 'vidcellar_ext', __( 'use MP3, M4A/AAC, OGG/Opus, WAV, WebM or FLAC.', 'vidcellar-lite' ) );
        }
        $dir = vidcellar_audio_video_dir( $video_id );
        if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
            return new WP_Error( 'vidcellar_dir', __( 'the private audio folder is not writable.', 'vidcellar-lite' ) );
        }
        // Block directory listings on servers that ignore .htaccess (nginx
        // with autoindex on, PHP's built-in server…).
        foreach ( [ vidcellar_audio_dir(), $dir ] as $index_dir ) {
            if ( ! file_exists( trailingslashit( $index_dir ) . 'index.php' ) ) {
                file_put_contents( trailingslashit( $index_dir ) . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tiny guard file in a plugin-owned folder.
            }
        }
        // Unguessable name: even the private path reveals nothing useful.
        $name = strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $lang ) ) . '-' . strtolower( wp_generate_password( 12, false, false ) ) . '.' . $ext;
        $dest = trailingslashit( $dir ) . $name;
        $mime = (string) get_post_mime_type( $attachment_id );

        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $fs = new WP_Filesystem_Direct( false );
        if ( ! $fs->move( $source, $dest, true ) ) {
            if ( ! $fs->copy( $source, $dest, true ) ) {
                return new WP_Error( 'vidcellar_move', __( 'the file could not be moved into private storage.', 'vidcellar-lite' ) );
            }
            wp_delete_file( $source );
        }
        // The file is gone from uploads; remove the attachment record too.
        wp_delete_attachment( $attachment_id, true );

        return [
            'file' => 'audio/' . $video_id . '/' . $name,
            'mime' => 0 === strpos( $mime, 'audio/' ) ? $mime : 'audio/mpeg',
            'size' => (int) filesize( $dest ),
        ];
    }

    public static function handle_save(): void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Forbidden', 'vidcellar-lite' ), 403 );
        }
        $video_id = isset( $_POST['video_id'] ) ? absint( $_POST['video_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line.
        check_admin_referer( 'vidcellar_save_tracks_' . $video_id );
        $video = $video_id ? vidcellar_get_video( $video_id , false) : null;
        if ( ! $video ) {
            wp_die( esc_html__( 'Video not found.', 'vidcellar-lite' ), 404 );
        }

        $raw = isset( $_POST['vcp_tracks'] ) && is_array( $_POST['vcp_tracks'] ) ? wp_unslash( $_POST['vcp_tracks'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every field is sanitized in normalize().
        // The "default" subtitle is a single radio outside the rows.
        $default_index = isset( $raw['subtitle_default'] ) ? (int) $raw['subtitle_default'] : -1;
        if ( isset( $raw['subtitles'] ) && is_array( $raw['subtitles'] ) ) {
            foreach ( $raw['subtitles'] as $key => $row ) {
                if ( is_array( $row ) ) {
                    $raw['subtitles'][ $key ]['default'] = ( (int) $key === $default_index ) ? 1 : 0;
                }
            }
        }
        $data = self::normalize( $raw );

        $warnings = [];
        foreach ( $data['subtitles'] as $i => $t ) {
            if ( ! self::is_vtt_attachment( (int) $t['attachment_id'] ) ) {
                $warnings[] = sprintf( /* translators: %s: track label */ __( '"%s" is not a .vtt file and was removed.', 'vidcellar-lite' ), $t['label'] );
                unset( $data['subtitles'][ $i ] );
            }
        }
        $data['subtitles'] = array_values( $data['subtitles'] );
        $data['audio'] = self::store_audio( $video_id, $data['audio'], self::get( $video )['audio'], $warnings );
        $data['audio'] = array_values( $data['audio'] );
        if ( 'vtt' === $data['chapters_mode'] && ! self::is_vtt_attachment( $data['chapters_vtt'] ) ) {
            $warnings[] = __( 'The chapters file must be a .vtt file. Chapters were turned off.', 'vidcellar-lite' );
            $data['chapters_mode'] = 'none';
        }
        if ( 'text' === $data['chapters_mode'] && '' !== trim( $data['chapters_text'] ) && ! self::parse_timestamps( $data['chapters_text'] ) ) {
            $warnings[] = __( 'No timestamps were recognised in the chapter list. Use one chapter per line, like "1:35 Setup".', 'vidcellar-lite' );
        }

        vidcellar_update_video( $video_id, [ 'player_tracks' => wp_json_encode( $data ) ] );

        set_transient( 'vidcellar_tracks_notice_' . get_current_user_id(), $warnings, 60 );
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&video_id=' . $video_id . '&saved=1' ) );
        exit;
    }

    private static function file_label( int $id ): string
    {
        if ( ! $id ) {
            return __( 'No file selected', 'vidcellar-lite' );
        }
        $file = get_attached_file( $id );
        return $file ? wp_basename( $file ) : ( get_the_title( $id ) ?: '#' . $id );
    }

    private static function subtitle_row( $index, array $row, bool $is_default ): void
    {
        $name = 'vcp_tracks[subtitles][' . $index . ']';
        ?>
        <tr class="vcp-track-row">
            <td><input type="text" name="<?php echo esc_attr( $name ); ?>[lang]" value="<?php echo esc_attr( $row['lang'] ?? '' ); ?>" placeholder="en" class="small-text" pattern="[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}" aria-label="<?php esc_attr_e( 'Language code', 'vidcellar-lite' ); ?>"></td>
            <td><input type="text" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $row['label'] ?? '' ); ?>" placeholder="English" aria-label="<?php esc_attr_e( 'Menu label', 'vidcellar-lite' ); ?>"></td>
            <td><select name="<?php echo esc_attr( $name ); ?>[kind]" aria-label="<?php esc_attr_e( 'Kind', 'vidcellar-lite' ); ?>">
                <option value="subtitles" <?php selected( $row['kind'] ?? 'subtitles', 'subtitles' ); ?>><?php esc_html_e( 'Subtitles', 'vidcellar-lite' ); ?></option>
                <option value="captions" <?php selected( $row['kind'] ?? '', 'captions' ); ?>><?php esc_html_e( 'Captions (SDH)', 'vidcellar-lite' ); ?></option>
            </select></td>
            <td class="vcp-file-cell">
                <input type="hidden" class="vcp-file-id" name="<?php echo esc_attr( $name ); ?>[attachment_id]" value="<?php echo (int) ( $row['attachment_id'] ?? 0 ); ?>">
                <button type="button" class="button vcp-pick" data-type="vtt"><?php esc_html_e( 'Choose .vtt', 'vidcellar-lite' ); ?></button>
                <span class="vcp-file-name"><?php echo esc_html( self::file_label( (int) ( $row['attachment_id'] ?? 0 ) ) ); ?></span>
            </td>
            <td><input type="radio" name="vcp_tracks[subtitle_default]" value="<?php echo esc_attr( (string) $index ); ?>" <?php checked( $is_default ); ?> aria-label="<?php esc_attr_e( 'Default track', 'vidcellar-lite' ); ?>"></td>
            <td><button type="button" class="button-link-delete vcp-remove-row"><?php esc_html_e( 'Remove', 'vidcellar-lite' ); ?></button></td>
        </tr>
        <?php
    }

    private static function audio_row( $index, array $row ): void
    {
        $name = 'vcp_tracks[audio][' . $index . ']';
        $file = (string) ( $row['file'] ?? '' );
        $legacy = '' === $file && ! empty( $row['attachment_id'] );
        if ( '' !== $file ) {
            $status = sprintf( /* translators: %s: file size */ __( 'Private file (%s)', 'vidcellar-lite' ), size_format( (int) ( $row['size'] ?? 0 ) ) );
        } elseif ( $legacy ) {
            $status = sprintf( /* translators: %s: file name */ __( '%s — will move to private storage on save', 'vidcellar-lite' ), self::file_label( (int) $row['attachment_id'] ) );
        } else {
            $status = __( 'No file selected', 'vidcellar-lite' );
        }
        ?>
        <tr class="vcp-track-row">
            <td><input type="text" name="<?php echo esc_attr( $name ); ?>[lang]" value="<?php echo esc_attr( $row['lang'] ?? '' ); ?>" placeholder="es" class="small-text" pattern="[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}" aria-label="<?php esc_attr_e( 'Language code', 'vidcellar-lite' ); ?>"></td>
            <td><input type="text" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $row['label'] ?? '' ); ?>" placeholder="Español" aria-label="<?php esc_attr_e( 'Menu label', 'vidcellar-lite' ); ?>"></td>
            <td class="vcp-file-cell">
                <input type="hidden" name="<?php echo esc_attr( $name ); ?>[file]" value="<?php echo esc_attr( $file ); ?>">
                <input type="hidden" class="vcp-file-id" name="<?php echo esc_attr( $name ); ?>[attachment_id]" value="<?php echo (int) ( $legacy ? $row['attachment_id'] : 0 ); ?>">
                <button type="button" class="button vcp-pick" data-type="audio"><?php echo esc_html( '' !== $file ? __( 'Replace audio', 'vidcellar-lite' ) : __( 'Choose audio', 'vidcellar-lite' ) ); ?></button>
                <span class="vcp-file-name"><?php if ( '' !== $file ) : ?><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php endif; ?><?php echo esc_html( $status ); ?></span>
            </td>
            <td><button type="button" class="button-link-delete vcp-remove-row"><?php esc_html_e( 'Remove', 'vidcellar-lite' ); ?></button></td>
        </tr>
        <?php
    }

    public static function render_page(): void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Forbidden', 'vidcellar-lite' ) );
        }
        $video_id = isset( $_GET['video_id'] ) ? absint( $_GET['video_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection.
        $videos = vidcellar_list_videos( '', '', 1, 500 )['videos'];
        $video = $video_id ? vidcellar_get_video( $video_id , false) : null;
        ?>
        <div class="wrap vcp-admin">
            <h1><?php esc_html_e( 'Captions & Chapters', 'vidcellar-lite' ); ?></h1>
            <p class="description"><?php esc_html_e( 'Add WebVTT subtitles in several languages, alternate audio languages and chapter markers to a video. The first subtitle track (or the one marked default) also powers the searchable transcript.', 'vidcellar-lite' ); ?></p>

            <form method="get" class="vcp-video-picker">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <label for="vcp-video-select"><strong><?php esc_html_e( 'Video', 'vidcellar-lite' ); ?></strong></label>
                <select id="vcp-video-select" name="video_id" onchange="this.form.submit()">
                    <option value="0"><?php esc_html_e( '— Select a video —', 'vidcellar-lite' ); ?></option>
                    <?php foreach ( $videos as $v ) : ?>
                        <option value="<?php echo (int) $v['id']; ?>" <?php selected( $video_id, (int) $v['id'] ); ?>><?php echo esc_html( $v['title'] . ' (#' . (int) $v['id'] . ')' ); ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="button"><?php esc_html_e( 'Open', 'vidcellar-lite' ); ?></button></noscript>
            </form>

            <?php
            if ( ! $video ) {
                echo '</div>';
                return;
            }
            $d = self::get( $video );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after a nonce-checked save.
            if ( isset( $_GET['saved'] ) ) {
                $warnings = get_transient( 'vidcellar_tracks_notice_' . get_current_user_id() );
                delete_transient( 'vidcellar_tracks_notice_' . get_current_user_id() );
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Tracks saved.', 'vidcellar-lite' ) . '</p></div>';
                foreach ( is_array( $warnings ) ? $warnings : [] as $w ) {
                    echo '<div class="notice notice-warning"><p>' . esc_html( $w ) . '</p></div>';
                }
            }
            $legacy_audio = array_filter( $d['audio'], static function ( $row ) { return '' === $row['file'] && ! empty( $row['attachment_id'] ); } );
            if ( $legacy_audio ) {
                echo '<div class="notice notice-warning"><p>' . esc_html__( 'Some audio languages are still public Media Library files. They are not offered to viewers until you press "Save tracks", which moves them into private storage.', 'vidcellar-lite' ) . '</p></div>';
            }
            $default_index = -1;
            foreach ( $d['subtitles'] as $i => $t ) {
                if ( $t['default'] ) {
                    $default_index = $i;
                }
            }
            ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vcp-tracks-form">
                <input type="hidden" name="action" value="vidcellar_save_tracks">
                <input type="hidden" name="video_id" value="<?php echo (int) $video_id; ?>">
                <?php wp_nonce_field( 'vidcellar_save_tracks_' . $video_id ); ?>

                <h2><?php esc_html_e( 'Subtitles & captions', 'vidcellar-lite' ); ?></h2>
                <table class="widefat vcp-tracks-table" data-kind="subtitles">
                    <thead><tr><th><?php esc_html_e( 'Language', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'Label', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'Kind', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'WebVTT file', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'Default', 'vidcellar-lite' ); ?></th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ( $d['subtitles'] as $i => $row ) { self::subtitle_row( $i, $row, $i === $default_index ); } ?>
                    </tbody>
                </table>
                <template class="vcp-row-template" data-kind="subtitles"><?php self::subtitle_row( '__i__', [], false ); ?></template>
                <p><button type="button" class="button vcp-add-row" data-kind="subtitles"><?php esc_html_e( 'Add subtitle language', 'vidcellar-lite' ); ?></button></p>

                <h2><?php esc_html_e( 'Audio languages', 'vidcellar-lite' ); ?></h2>
                <p class="description"><?php esc_html_e( 'Alternate audio files (MP3, M4A/AAC, OGG/Opus) play in sync with the video and replace its soundtrack while selected. Pick or upload the file in the Media Library; when you save, VidCellar moves it out of the Media Library into private storage, so it has no public link. Viewers only get links that expire and are checked on every request (with VidCellar Pro: buyers only). Removing or replacing a language deletes its private file. HLS streams that already contain several audio languages are detected automatically and need nothing here.', 'vidcellar-lite' ); ?></p>
                <p><label for="vcp-original-audio"><?php esc_html_e( 'Name of the original soundtrack', 'vidcellar-lite' ); ?></label>
                    <input type="text" id="vcp-original-audio" name="vcp_tracks[original_audio_label]" value="<?php echo esc_attr( $d['original_audio_label'] ); ?>" placeholder="<?php esc_attr_e( 'Original', 'vidcellar-lite' ); ?>"></p>
                <table class="widefat vcp-tracks-table" data-kind="audio">
                    <thead><tr><th><?php esc_html_e( 'Language', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'Label', 'vidcellar-lite' ); ?></th><th><?php esc_html_e( 'Audio file', 'vidcellar-lite' ); ?></th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ( $d['audio'] as $i => $row ) { self::audio_row( $i, $row ); } ?>
                    </tbody>
                </table>
                <template class="vcp-row-template" data-kind="audio"><?php self::audio_row( '__i__', [] ); ?></template>
                <p><button type="button" class="button vcp-add-row" data-kind="audio"><?php esc_html_e( 'Add audio language', 'vidcellar-lite' ); ?></button></p>

                <h2><?php esc_html_e( 'Chapters', 'vidcellar-lite' ); ?></h2>
                <fieldset class="vcp-chapter-modes">
                    <label><input type="radio" name="vcp_tracks[chapters_mode]" value="none" <?php checked( $d['chapters_mode'], 'none' ); ?>> <?php esc_html_e( 'No chapters', 'vidcellar-lite' ); ?></label>
                    <label><input type="radio" name="vcp_tracks[chapters_mode]" value="text" <?php checked( $d['chapters_mode'], 'text' ); ?>> <?php esc_html_e( 'Timestamp list', 'vidcellar-lite' ); ?></label>
                    <label><input type="radio" name="vcp_tracks[chapters_mode]" value="description" <?php checked( $d['chapters_mode'], 'description' ); ?>> <?php esc_html_e( 'Timestamps from the video description', 'vidcellar-lite' ); ?></label>
                    <label><input type="radio" name="vcp_tracks[chapters_mode]" value="vtt" <?php checked( $d['chapters_mode'], 'vtt' ); ?>> <?php esc_html_e( 'WebVTT chapters file', 'vidcellar-lite' ); ?></label>
                </fieldset>
                <div class="vcp-chapter-panel" data-mode="text">
                    <textarea name="vcp_tracks[chapters_text]" rows="8" class="large-text code" placeholder="0:00 Introduction&#10;1:35 Setting up&#10;12:04 Q&amp;A"><?php echo esc_textarea( $d['chapters_text'] ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'One chapter per line: a timestamp (M:SS or H:MM:SS) followed by the title.', 'vidcellar-lite' ); ?></p>
                </div>
                <div class="vcp-chapter-panel" data-mode="vtt">
                    <span class="vcp-file-cell">
                        <input type="hidden" class="vcp-file-id" name="vcp_tracks[chapters_vtt]" value="<?php echo (int) $d['chapters_vtt']; ?>">
                        <button type="button" class="button vcp-pick" data-type="vtt"><?php esc_html_e( 'Choose .vtt', 'vidcellar-lite' ); ?></button>
                        <span class="vcp-file-name"><?php echo esc_html( self::file_label( (int) $d['chapters_vtt'] ) ); ?></span>
                    </span>
                    <p class="description"><?php esc_html_e( 'Each cue is one chapter: its start time is the marker and its text is the title.', 'vidcellar-lite' ); ?></p>
                </div>
                <?php if ( 'description' === $d['chapters_mode'] ) : ?>
                    <p class="description"><?php echo esc_html( sprintf( /* translators: %d: chapter count */ _n( '%d chapter found in the description.', '%d chapters found in the description.', count( self::parse_timestamps( (string) $video['description'] ) ), 'vidcellar-lite' ), count( self::parse_timestamps( (string) $video['description'] ) ) ) ); ?></p>
                <?php endif; ?>

                <?php submit_button( __( 'Save tracks', 'vidcellar-lite' ) ); ?>
            </form>
        </div>
        <?php
    }
}
