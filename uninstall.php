<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

// Uninstall intentionally performs schema deletion only when the administrator
// explicitly enabled data deletion. The table names are plugin-owned.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
if ( '1' !== get_option( 'vidcellar_delete_data_on_uninstall' ) ) { return; }
global $wpdb;
$vidcellar_reviews_table = $wpdb->prefix . 'vidcellar_reviews';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit administrator-requested uninstall cleanup of a plugin-owned table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $vidcellar_reviews_table ) );
$vidcellar_renditions_table = $wpdb->prefix . 'vidcellar_renditions';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit administrator-requested uninstall cleanup of a plugin-owned table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $vidcellar_renditions_table ) );
$vidcellar_sessions_table = $wpdb->prefix . 'vidcellar_stream_sessions';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit administrator-requested uninstall cleanup of a plugin-owned table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $vidcellar_sessions_table ) );
$vidcellar_videos_table = $wpdb->prefix . 'vidcellar_videos';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit administrator-requested uninstall cleanup of a plugin-owned table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $vidcellar_videos_table ) );
foreach ( [ 'vidcellar_db_version', 'vidcellar_browse_page_id', 'vidcellar_watch_page_id', 'vidcellar_delete_data_on_uninstall', 'vidcellar_video_categories', 'vidcellar_abr_enabled', 'vidcellar_abr_ladder', 'vidcellar_abr_webhook_secret', 'vidcellar_player_settings', 'vidcellar_encoding_settings', 'vidcellar_hw_encoder_cache', 'vidcellar_security_settings', 'vidcellar_stream_secret', 'vidcellar_series', 'vidcellar_notify_state', 'vidcellar_notify_seeded' ] as $vidcellar_option_name ) { delete_option( $vidcellar_option_name ); }

wp_unschedule_hook( 'vidcellar_abr_tick' );
wp_unschedule_hook( 'vidcellar_optimize_video' );
wp_unschedule_hook( 'vidcellar_optimize_video_tick' );
wp_unschedule_hook( 'vidcellar_hls_encrypt_tick' );
wp_unschedule_hook( 'vidcellar_sessions_cleanup' );

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

// Viewer preferences (resume position, watchlist, email opt-in) go with the plugin's data.
delete_metadata( 'user', 0, 'vidcellar_progress', '', true );
delete_metadata( 'user', 0, 'vidcellar_watchlist', '', true );
delete_metadata( 'user', 0, 'vidcellar_notify', '', true );
