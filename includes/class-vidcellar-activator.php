<?php
/** VidCellar Lite activation and schema migration. GPLv2 or later. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// These direct queries are limited to plugin-owned schema creation/migration.
// All identifiers are derived from $wpdb->prefix and definitions are hard-coded.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class VidCellar_Activator {

    public static function activate(): void {
        self::create_tables();
        self::create_storage_dirs();
        self::create_pages();
        self::ensure_abr_options();
        update_option( 'vidcellar_db_version', VIDCELLAR_VERSION );
        flush_rewrite_rules();
    }

    public static function maybe_upgrade(): void {
        $v = get_option( 'vidcellar_db_version', '0.0.0' );
        if ( version_compare( $v, VIDCELLAR_VERSION, '<' ) ) {
            self::create_tables();
            self::create_storage_dirs();
            // This runs on plugins_loaded, before WordPress sets up $wp_rewrite.
            // wp_insert_post() builds a permalink, which fatals without it, so a
            // missing Videos / Watch page is recreated on init instead.
            if ( did_action( 'init' ) ) {
                self::create_pages();
            } else {
                add_action( 'init', [ __CLASS__, 'create_pages' ], 20 );
            }
            self::ensure_abr_options();
            update_option( 'vidcellar_db_version', VIDCELLAR_VERSION );
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook( 'vidcellar_sessions_cleanup' );
        wp_clear_scheduled_hook( 'vidcellar_notify_tick' );
        flush_rewrite_rules();
    }

    /**
     * Legacy-safe schema migration.
     *
     * Important: this intentionally does NOT use dbDelta(). dbDelta() can
     * generate malformed CHANGE COLUMN statements when it parses some legacy
     * schemas. Existing columns/data are never rewritten or dropped here.
     */
    private static function create_tables(): void {
        global $wpdb;

        $videos     = $wpdb->prefix . 'vidcellar_videos';
        $reviews    = $wpdb->prefix . 'vidcellar_reviews';
        $renditions = $wpdb->prefix . 'vidcellar_renditions';
        $sessions   = $wpdb->prefix . 'vidcellar_stream_sessions';
        $charset = $wpdb->get_charset_collate();

        self::ensure_table(
            $videos,
            "CREATE TABLE `$videos` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `creator_id` BIGINT UNSIGNED NOT NULL,
                `title` VARCHAR(200) NOT NULL,
                `description` TEXT NOT NULL,
                `price` DECIMAL(10,2) NOT NULL DEFAULT 0,
                `category` VARCHAR(50) NOT NULL DEFAULT '',
                `thumbnail` VARCHAR(255) NOT NULL DEFAULT '',
                `trailer_attachment_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `video_filename` VARCHAR(255) NOT NULL DEFAULT '',
                `storage_provider` VARCHAR(30) NOT NULL DEFAULT 'local',
                `storage_key` VARCHAR(500) NOT NULL DEFAULT '',
                `storage_url` TEXT NOT NULL,
                `storage_status` VARCHAR(30) NOT NULL DEFAULT 'stored',
                `streaming_filename` VARCHAR(255) NOT NULL DEFAULT '',
                `streaming_status` VARCHAR(30) NOT NULL DEFAULT 'not_started',
                `streaming_error` TEXT NOT NULL,
                `duration_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                `views` INT UNSIGNED NOT NULL DEFAULT 0,
                `purchase_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `rating` DECIMAL(3,2) NOT NULL DEFAULT 0,
                `num_reviews` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `creator_id` (`creator_id`),
                KEY `category` (`category`)
            ) $charset;"
        );

        self::ensure_table(
            $reviews,
            "CREATE TABLE `$reviews` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `video_id` BIGINT UNSIGNED NOT NULL,
                `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `guest_key` VARCHAR(64) NOT NULL DEFAULT '',
                `reviewer_key` VARCHAR(64) NOT NULL DEFAULT '',
                `rating` TINYINT UNSIGNED NOT NULL,
                `comment` TEXT NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `reviewer` (`video_id`,`user_id`,`guest_key`),
                KEY `video_id` (`video_id`),
                KEY `reviewer_key` (`video_id`,`reviewer_key`)
            ) $charset;"
        );

        // 1.2.0: one row per adaptive-bitrate rendition (e.g. 1080p / 720p /
        // 480p / 360p). `playlist` is a path relative to the private storage
        // dir for local FFmpeg output, or an absolute https URL when a cloud
        // provider produced the rendition. Peak/average bandwidth are measured
        // from the real segments after encoding, not guessed from the target.
        self::ensure_table(
            $renditions,
            "CREATE TABLE `$renditions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `video_id` BIGINT UNSIGNED NOT NULL,
                `protocol` VARCHAR(10) NOT NULL DEFAULT 'hls',
                `label` VARCHAR(20) NOT NULL,
                `width` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `height` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `target_kbps` INT UNSIGNED NOT NULL DEFAULT 0,
                `bandwidth` INT UNSIGNED NOT NULL DEFAULT 0,
                `avg_bandwidth` INT UNSIGNED NOT NULL DEFAULT 0,
                `codecs` VARCHAR(100) NOT NULL DEFAULT '',
                `playlist` VARCHAR(500) NOT NULL DEFAULT '',
                `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `pid` INT UNSIGNED NOT NULL DEFAULT 0,
                `error` TEXT NULL,
                `started_at` DATETIME NULL DEFAULT NULL,
                `finished_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `video_label` (`video_id`,`protocol`,`label`),
                KEY `status` (`status`)
            ) $charset;"
        );

        // 2.2.0: forensic playback-session log. The short code is printed in
        // the dynamic watermark, so a leaked recording can be traced to the
        // account, IP address and time it was watched.
        self::ensure_table(
            $sessions,
            "CREATE TABLE `$sessions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `code` VARCHAR(12) NOT NULL,
                `video_id` BIGINT UNSIGNED NOT NULL,
                `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `ip` VARCHAR(45) NOT NULL DEFAULT '',
                `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `code` (`code`),
                KEY `video_user` (`video_id`,`user_id`),
                KEY `created_at` (`created_at`)
            ) $charset;"
        );

        // Add only missing columns. Never CHANGE an existing id column.
        $video_columns = [
            'creator_id' => "BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'title' => "VARCHAR(200) NOT NULL DEFAULT ''",
            'description' => "TEXT NOT NULL",
            'price' => "DECIMAL(10,2) NOT NULL DEFAULT 0",
            'category' => "VARCHAR(50) NOT NULL DEFAULT ''",
            'thumbnail' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'trailer_attachment_id' => "BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'video_filename' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'storage_provider' => "VARCHAR(30) NOT NULL DEFAULT 'local'",
            'storage_key' => "VARCHAR(500) NOT NULL DEFAULT ''",
            'storage_url' => "TEXT NOT NULL",
            'storage_status' => "VARCHAR(30) NOT NULL DEFAULT 'stored'",
            'streaming_filename' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'streaming_status' => "VARCHAR(30) NOT NULL DEFAULT 'not_started'",
            'streaming_error' => "TEXT NOT NULL",
            'duration_seconds' => "INT UNSIGNED NOT NULL DEFAULT 0",
            'views' => "INT UNSIGNED NOT NULL DEFAULT 0",
            'purchase_count' => "INT UNSIGNED NOT NULL DEFAULT 0",
            'rating' => "DECIMAL(3,2) NOT NULL DEFAULT 0",
            'num_reviews' => "INT UNSIGNED NOT NULL DEFAULT 0",
            'created_at' => "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP",
            // 1.2.0 adaptive bitrate streaming.
            'abr_status' => "VARCHAR(30) NOT NULL DEFAULT 'not_started'",
            'abr_provider' => "VARCHAR(30) NOT NULL DEFAULT 'local'",
            'abr_manifest' => "VARCHAR(500) NOT NULL DEFAULT ''",
            'abr_error' => "TEXT NULL",
            'abr_updated_at' => "DATETIME NULL DEFAULT NULL",
            // 2.0.0 player: subtitles, audio languages and chapters (JSON).
            'player_tracks' => "LONGTEXT NULL",
            // 2.2.0 content protection: AES-128 key seed (hex, never sent to
            // browsers) and encryption flag. (Per-video access rules belong to
            // VidCellar Pro since Lite 2.3, which adds its own column.)
            'hls_key' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'hls_encrypted' => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
            // 2.4.0 viewer features: scheduled release (UTC), series / season / episode, new-video email sent.
            'release_at' => "DATETIME NULL DEFAULT NULL",
            'series_id' => "BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'season_no' => "SMALLINT UNSIGNED NOT NULL DEFAULT 0",
            'episode_no' => "SMALLINT UNSIGNED NOT NULL DEFAULT 0",
            'notified_at' => "DATETIME NULL DEFAULT NULL",
            // 2.5.0 unlisted videos: playable by link, left out of the library, search, sitemap and related videos.
            'unlisted' => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
        ];
        foreach ( $video_columns as $column => $definition ) {
            self::ensure_column( $videos, $column, $definition );
        }

        $review_columns = [
            'video_id' => "BIGINT UNSIGNED NOT NULL DEFAULT 0",
            'user_id' => "BIGINT UNSIGNED NULL DEFAULT NULL",
            'guest_key' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'reviewer_key' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'rating' => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
            'comment' => "TEXT NOT NULL",
            'created_at' => "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP",
            'updated_at' => "DATETIME NULL DEFAULT NULL",
        ];
        foreach ( $review_columns as $column => $definition ) {
            self::ensure_column( $reviews, $column, $definition );
        }

        self::ensure_index( $videos, 'creator_id', 'KEY `creator_id` (`creator_id`)' );
        self::ensure_index( $videos, 'category', 'KEY `category` (`category`)' );
        self::ensure_index( $videos, 'series', 'KEY `series` (`series_id`,`season_no`,`episode_no`)' );
        self::ensure_index( $videos, 'release_at', 'KEY `release_at` (`release_at`)' );
        // 2.4.0: videos that already exist are never announced by the new-video emails.
        if ( ! get_option( 'vidcellar_notify_seeded' ) ) {
            $wpdb_seed = $GLOBALS['wpdb'];
            $wpdb_seed->query( $wpdb_seed->prepare( 'UPDATE %i SET notified_at = UTC_TIMESTAMP() WHERE notified_at IS NULL', $videos ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration of the plugin's own table.
            update_option( 'vidcellar_notify_seeded', '1', false );
        }
        self::ensure_index( $reviews, 'video_id', 'KEY `video_id` (`video_id`)' );
        self::ensure_index( $reviews, 'reviewer_key', 'KEY `reviewer_key` (`video_id`,`reviewer_key`)' );
        self::backfill_reviewer_keys( $reviews );
        // Do not attempt to recreate the primary key or alter an existing id.
    }

    /**
     * Seed adaptive-bitrate options without overwriting admin choices.
     */
    private static function ensure_abr_options(): void {
        // 2.0.0: player appearance defaults (never overwrites saved choices).
        if ( class_exists( 'VidCellar_Player_Settings' ) ) {
            add_option( VidCellar_Player_Settings::OPTION, VidCellar_Player_Settings::defaults() );
        }
        add_option( 'vidcellar_abr_enabled', '1', '', false );
        add_option( 'vidcellar_abr_ladder', [ '1080p', '720p', '480p', '360p' ], '', false );
        if ( '' === (string) get_option( 'vidcellar_abr_webhook_secret', '' ) ) {
            update_option( 'vidcellar_abr_webhook_secret', wp_generate_password( 48, false, false ), false );
        }
        // 2.2.0 content protection defaults and the stream-signing secret.
        if ( class_exists( 'VidCellar_Security' ) ) {
            add_option( VidCellar_Security::OPTION, VidCellar_Security::defaults() );
            VidCellar_Security::secret();
        }
    }

    private static function ensure_table( string $table, string $create_sql ): void {
        global $wpdb;
        $exists = $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
        );
        if ( $exists !== $table ) {
            $wpdb->query( $create_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema SQL is assembled only from plugin-owned definitions and the WordPress charset string.
        }
    }

    private static function ensure_column( string $table, string $column, string $definition ): void {
        global $wpdb;
        if ( ! self::column_exists( $table, $column ) ) {
            // Controlled plugin-owned migration; schema changes are required only during activation/upgrade.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN %i $definition", $table, $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column definitions come only from the hard-coded migration map.
        }
    }

    private static function ensure_index( string $table, string $name, string $definition ): void {
        global $wpdb;
        if ( ! self::index_exists( $table, $name ) ) {
            // Controlled plugin-owned migration; schema changes are required only during activation/upgrade.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD $definition", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Index definitions come only from the hard-coded migration map.
        }
    }

    private static function column_exists( string $table, string $column ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare( "SHOW COLUMNS FROM %i LIKE %s", $table, $column )
        );
    }

    private static function index_exists( string $table, string $name ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = %s", $table, $name )
        );
    }

    /**
     * Populate reviewer_key for rows created before the column existed.
     */
    private static function backfill_reviewer_keys( string $table ): void {
        global $wpdb;
        if ( ! self::column_exists( $table, 'reviewer_key' ) ) {
            return;
        }
        if ( self::column_exists( $table, 'user_id' ) ) {
            $wpdb->query( $wpdb->prepare( "UPDATE %i SET reviewer_key = SHA2(CONCAT('user:', user_id), 256) WHERE reviewer_key = '' AND user_id IS NOT NULL AND user_id > 0", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time schema backfill for plugin-owned reviews.
        }
        if ( self::column_exists( $table, 'guest_key' ) ) {
            $wpdb->query( $wpdb->prepare( "UPDATE %i SET reviewer_key = SHA2(CONCAT('guest:', guest_key), 256) WHERE reviewer_key = '' AND guest_key <> ''", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time schema backfill for plugin-owned reviews.
        }
    }

    private static function create_storage_dirs(): void {
        foreach ( [ vidcellar_storage_dir(), vidcellar_hls_dir(), vidcellar_audio_dir(), vidcellar_thumbnail_dir(), vidcellar_upload_tmp_dir() ] as $dir ) {
            if ( ! is_dir( $dir ) ) {
                wp_mkdir_p( $dir );
            }
        }
        // Deny direct access to private media (Apache 2.2/2.4, LiteSpeed).
        // nginx needs the rule from VidCellar → Content Protection.
        VidCellar_Server_Rules::write_private_htaccess();
        $idx = trailingslashit( dirname( vidcellar_storage_dir() ) ) . 'index.php';
        if ( ! file_exists( $idx ) ) {
            file_put_contents( $idx, "<?php\n// Silence is golden.\n" );
        }
    }

    /** Public so it can run as an init callback during an upgrade. */
    public static function create_pages(): void {
        foreach ( [
            'vidcellar_browse_page_id' => [ 'title' => 'Videos', 'shortcode' => '[vidcellar_browse]' ],
            'vidcellar_watch_page_id'  => [ 'title' => 'Watch', 'shortcode' => '[vidcellar_video]' ],
        ] as $option => $def ) {
            $id = (int) get_option( $option, 0 );
            if ( $id && get_post( $id ) ) {
                continue;
            }
            $page = wp_insert_post( [
                'post_title'   => $def['title'],
                'post_content' => $def['shortcode'],
                'post_status'  => 'publish',
                'post_type'    => 'page',
            ] );
            if ( $page && ! is_wp_error( $page ) ) {
                update_option( $option, $page );
            }
        }
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
