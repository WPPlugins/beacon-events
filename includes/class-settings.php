<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Events → Settings: feeds, sync log, and the "delete everything on uninstall" switch. One page, no tabs. */
final class Settings {
	const OPT_DELETE = 'beacon_delete_on_uninstall';

	public static function init(): void {
		add_action( 'admin_menu', fn() => add_submenu_page( 'edit.php?post_type=' . Events::CPT, __( 'Beacon Settings', 'beacon-events' ), __( 'Settings', 'beacon-events' ), 'manage_options', 'beacon-settings', array( __CLASS__, 'page' ) ) );
		add_action( 'admin_post_beacon_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_beacon_sync_now', array( __CLASS__, 'sync_now' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return; }
		$feeds = Ics::feeds();
		$log   = get_option( Ics::OPT_LOG, array() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Beacon Events', 'beacon-events' ) . '</h1>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'beacon-events' ) . '</p></div>'; }
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'beacon_settings' );
		echo '<input type="hidden" name="action" value="beacon_save_settings">';
		echo '<h2>' . esc_html__( 'Calendar feeds', 'beacon-events' ) . '</h2><p class="description">' . esc_html__( 'One per line: an ICS URL, optionally followed by a space and a category slug. Google Calendar: Settings → your calendar → "Public address in iCal format". Synced hourly; every sync is logged below.', 'beacon-events' ) . '</p>';
		echo '<textarea name="feeds" rows="5" class="large-text code">' . esc_textarea( implode( "\n", array_map( fn( $f ) => trim( ( $f['url'] ?? '' ) . ' ' . ( $f['category'] ?? '' ) ), $feeds ) ) ) . '</textarea>';
		echo '<h2>' . esc_html__( 'Uninstall', 'beacon-events' ) . '</h2><label><input type="checkbox" name="delete_on_uninstall" value="1" ' . checked( get_option( self::OPT_DELETE ), '1', false ) . '> ' . esc_html__( 'Delete all events, venues, categories, settings and the occurrence table when the plugin is uninstalled. Off by default so an accidental uninstall loses nothing.', 'beacon-events' ) . '</label>';
		echo '<h2>' . esc_html__( 'Export', 'beacon-events' ) . '</h2><p><code>' . esc_html( add_query_arg( 'beacon_ical', 'all', home_url( '/' ) ) ) . '</code> — ' . esc_html__( 'subscribe to this in any calendar app.', 'beacon-events' ) . ' ' . esc_html__( 'Add &beacon_category=slug, &beacon_venue=slug or &beacon_organizer=slug for one category, venue or organizer; every venue, organizer and category page also links to its own feed.', 'beacon-events' ) . '</p>';
		submit_button();
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:-10px">';
		wp_nonce_field( 'beacon_sync' );
		echo '<input type="hidden" name="action" value="beacon_sync_now">';
		submit_button( __( 'Sync feeds now', 'beacon-events' ), 'secondary' );
		echo '</form>';
		echo '<h2>' . esc_html__( 'Sync log', 'beacon-events' ) . '</h2>';
		if ( ! $log ) {
			echo '<p class="description">' . esc_html__( 'No syncs yet.', 'beacon-events' ) . '</p>'; } else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'beacon-events' ) . '</th><th>' . esc_html__( 'Feed', 'beacon-events' ) . '</th><th>' . esc_html__( 'Created', 'beacon-events' ) . '</th><th>' . esc_html__( 'Updated', 'beacon-events' ) . '</th><th>' . esc_html__( 'Removed → draft', 'beacon-events' ) . '</th><th>' . esc_html__( 'Errors', 'beacon-events' ) . '</th></tr></thead><tbody>';
			foreach ( $log as $e ) {
				echo '<tr><td>' . esc_html( $e['time'] ) . '</td><td>' . esc_html( $e['url'] ) . '</td><td>' . (int) $e['created'] . '</td><td>' . (int) $e['updated'] . '</td><td>' . (int) $e['removed'] . '</td><td>' . esc_html( implode( '; ', $e['errors'] ?? array() ) ) . '</td></tr>'; }
			echo '</tbody></table>'; }
			echo '</div>';
	}

	public static function save(): void {
		check_admin_referer( 'beacon_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(); }
		$feeds = array();
		foreach ( explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['feeds'] ?? '' ) ) ) as $line ) {
			$parts = preg_split( '/\s+/', trim( $line ) );
			$url   = esc_url_raw( $parts[0] ?? '' );
			if ( $url && preg_match( '#^https?://#', $url ) ) {
				$feeds[] = array(
					'url'      => $url,
					'category' => sanitize_title( $parts[1] ?? '' ),
				); }
		}
		update_option( Ics::OPT_FEEDS, $feeds, false );
		update_option( self::OPT_DELETE, empty( $_POST['delete_on_uninstall'] ) ? '0' : '1', false );
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type' => Events::CPT,
					'page'      => 'beacon-settings',
					'saved'     => 1,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	public static function sync_now(): void {
		check_admin_referer( 'beacon_sync' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(); }
		Ics::sync_all();
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type' => Events::CPT,
					'page'      => 'beacon-settings',
					'saved'     => 1,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}
}
