<?php
/** Runs only when the user deletes the plugin from the Plugins screen. Off by default: nothing is removed unless they opted in. */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit; }
wp_clear_scheduled_hook( 'beacon_sync_feeds' );
if ( get_option( 'beacon_delete_on_uninstall' ) !== '1' ) {
	return; }
global $wpdb;
foreach ( get_posts(
	array(
		'post_type'      => 'beacon_event',
		'post_status'    => 'any',
		'fields'         => 'ids',
		'posts_per_page' => -1,
	)
) as $beacon_post_id ) {
	wp_delete_post( $beacon_post_id, true ); }
foreach ( array( 'beacon_category', 'beacon_venue', 'beacon_organizer' ) as $beacon_tax ) {
	foreach ( get_terms(
		array(
			'taxonomy'   => $beacon_tax,
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	) as $beacon_term_id ) {
		wp_delete_term( $beacon_term_id, $beacon_tax ); }
}
foreach ( array( 'beacon_feeds', 'beacon_sync_log', 'beacon_delete_on_uninstall', 'beacon_schema_version', 'beacon_flush_rewrites' ) as $beacon_option ) {
	delete_option( $beacon_option ); }
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}beacon_occurrences" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
