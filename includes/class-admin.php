<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** The one meta box: when, how often, where. Plain fields; the recurrence sentence updates live. */
final class Admin {
	public static function init(): void {
		// Classic editor gets the meta box; the block editor gets a proper sidebar panel instead (editor-panel.js).
		add_action( 'add_meta_boxes', fn() => add_meta_box( 'beacon_when', __( 'When', 'beacon-events' ), array( __CLASS__, 'box' ), Events::CPT, 'normal', 'high', array( '__back_compat_meta_box' => true ) ) );
		add_action(
			'enqueue_block_editor_assets',
			function () {
				if ( get_current_screen() && get_current_screen()->post_type === Events::CPT ) {
					wp_enqueue_script( 'beacon-events-panel', BEACON_URL . 'assets/editor-panel.js', array( 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ), BEACON_VERSION, true );
				}
			}
		);
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		// The plugin's only ask, and only on its own screens: the footer line (never an admin notice — the whole
		// category is hated for notices). New plugins live or die on early reviews.
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ) );
		add_action( 'save_post_' . Events::CPT, array( __CLASS__, 'save' ), 10, 1 );
		// Venues carry a street address (Events → Venues). Shown under "Where" with a map link; exported as LOCATION.
		add_action( 'beacon_venue_add_form_fields', fn() => self::venue_field( '' ) );
		add_action( 'beacon_venue_edit_form_fields', fn( $term ) => self::venue_field( (string) get_term_meta( $term->term_id, 'beacon_address', true ), true ) );
		add_action( 'created_beacon_venue', array( __CLASS__, 'save_venue' ) );
		add_action( 'edited_beacon_venue', array( __CLASS__, 'save_venue' ) );
		add_filter(
			'manage_' . Events::CPT . '_posts_columns',
			fn( $c ) => array_merge(
				array_slice( $c, 0, 2 ),
				array(
					'beacon_when'   => __( 'When', 'beacon-events' ),
					'beacon_repeat' => __( 'Repeats', 'beacon-events' ),
				),
				array_slice( $c, 2 )
			)
		);
		add_action(
			'manage_' . Events::CPT . '_posts_custom_column',
			function ( $col, $id ) {
				$e = Events::get( $id );
				if ( $col === 'beacon_when' ) {
					echo esc_html( $e['start'] ? $e['start'] . ( $e['end'] ? ' → ' . $e['end'] : '' ) : '—' ); }
				if ( $col === 'beacon_repeat' ) {
					echo esc_html( Recurrence::describe( $e['rrule'] ) ); }
			},
			10,
			2
		);
	}

	/** Replace "Thank you for creating with WordPress" with a review ask on Beacon's own screens only. */
	public static function footer_text( $text ) {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== Events::CPT ) {
			return $text; }
		return sprintf(
			/* translators: %s: link to the wordpress.org review form */
			esc_html__( 'Enjoying Beacon Events? A quick %s helps a new plugin more than you would think.', 'beacon-events' ),
			'<a href="https://wordpress.org/support/plugin/beacon-events/reviews/#new-post" target="_blank" rel="noopener">' . esc_html__( 'review', 'beacon-events' ) . '</a>'
		);
	}

	/**
	 * The meta box's handful of rules. Enqueued rather than echoed as a <style> tag, and only on the
	 * event editor — the rest of the dashboard must not be restyled by this plugin.
	 */
	public static function admin_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return; }
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== Events::CPT ) {
			return; }
		wp_register_style( 'beacon-events-admin', false, array(), BEACON_VERSION );
		wp_enqueue_style( 'beacon-events-admin' );
		wp_add_inline_style( 'beacon-events-admin', '.beacon-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 16px;max-width:760px}.beacon-grid label{display:block;font-weight:600;margin-bottom:3px}.beacon-grid input,.beacon-grid select{width:100%}.beacon-sentence{margin-top:10px;color:#50575e}.beacon-days label{font-weight:400;display:inline-block;margin-right:10px}.beacon-days>label:first-child{font-weight:600;display:block}.beacon-full{grid-column:1/-1}' );
	}

	public static function box( \WP_Post $post ): void {
		$e = Events::get( $post->ID );
		wp_nonce_field( 'beacon_when', 'beacon_when_nonce' );
		$r = Recurrence::parse( $e['rrule'] );
		echo '<div class="beacon-grid">';
		echo '<div><label>' . esc_html__( 'Starts', 'beacon-events' ) . '</label><input type="datetime-local" name="beacon[start]" value="' . esc_attr( str_replace( ' ', 'T', $e['start'] ) ) . '"></div>';
		echo '<div><label>' . esc_html__( 'Ends', 'beacon-events' ) . '</label><input type="datetime-local" name="beacon[end]" value="' . esc_attr( str_replace( ' ', 'T', $e['end'] ) ) . '"></div>';
		echo '<div><label><input type="checkbox" name="beacon[all_day]" value="1" ' . checked( $e['all_day'], true, false ) . '> ' . esc_html__( 'All day', 'beacon-events' ) . '</label></div>';
		echo '<div><label>' . esc_html__( 'Timezone', 'beacon-events' ) . '</label><select name="beacon[tz]">' . wp_timezone_choice( $e['tz'] ) . '</select></div>';
		echo '<div><label>' . esc_html__( 'Repeats', 'beacon-events' ) . '</label><select name="beacon[freq]" id="beacon-freq">';
		foreach ( array(
			''        => __( 'Does not repeat', 'beacon-events' ),
			'DAILY'   => __( 'Daily', 'beacon-events' ),
			'WEEKLY'  => __( 'Weekly', 'beacon-events' ),
			'MONTHLY' => __( 'Monthly', 'beacon-events' ),
			'YEARLY'  => __( 'Yearly', 'beacon-events' ),
		) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $r['FREQ'] ?? '', $k, false ) . '>' . esc_html( $l ) . '</option>'; }
		echo '</select></div>';
		echo '<div><label>' . esc_html__( 'Every', 'beacon-events' ) . '</label><input type="number" min="1" max="52" name="beacon[interval]" value="' . esc_attr( $r['INTERVAL'] ) . '"> <span class="description">' . esc_html__( 'day(s) / week(s) / month(s) / year(s)', 'beacon-events' ) . '</span></div>';
		echo '<div class="beacon-days"><label>' . esc_html__( 'On (weekly)', 'beacon-events' ) . '</label>';
		foreach ( array(
			'SU' => 'Sun',
			'MO' => 'Mon',
			'TU' => 'Tue',
			'WE' => 'Wed',
			'TH' => 'Thu',
			'FR' => 'Fri',
			'SA' => 'Sat',
		) as $k => $l ) {
			echo '<label><input type="checkbox" name="beacon[byday][]" value="' . esc_attr( $k ) . '" ' . checked( in_array( $k, $r['BYDAY'], true ), true, false ) . '> ' . esc_html( $l ) . '</label>'; }
		echo '</div>';
		echo '<div><label>' . esc_html__( 'Monthly on', 'beacon-events' ) . '</label><input type="text" name="beacon[bypos]" placeholder="' . esc_attr__( 'e.g. 2TU = second Tuesday, -1FR = last Friday', 'beacon-events' ) . '" value="' . esc_attr( ( $r['BYDAY'] && preg_match( '/^-?\d[A-Z]{2}$/', $r['BYDAY'][0] ) ) ? $r['BYDAY'][0] : '' ) . '"></div>';
		echo '<div><label>' . esc_html__( 'Ends after (times)', 'beacon-events' ) . '</label><input type="number" min="1" name="beacon[count]" value="' . esc_attr( $r['COUNT'] ?? '' ) . '"></div>';
		echo '<div><label>' . esc_html__( 'Or ends on', 'beacon-events' ) . '</label><input type="date" name="beacon[until]" value="' . esc_attr( $r['UNTIL'] ?? '' ) . '"></div>';
		echo '<div class="beacon-full"><label>' . esc_html__( 'Skip these dates', 'beacon-events' ) . '</label><input type="text" name="beacon[exdates]" value="' . esc_attr( $e['exdates'] ) . '" placeholder="2026-12-25, 2027-01-01"></div>';
		echo '</div><p class="beacon-sentence">' . esc_html( Recurrence::describe( $e['rrule'] ) ) . '</p>';
	}

	public static function venue_field( string $value, bool $edit = false ): void {
		$label = esc_html__( 'Address', 'beacon-events' );
		$input = '<input type="text" name="beacon_address" id="beacon_address" class="regular-text" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr__( '123 Main St, Springfield', 'beacon-events' ) . '">';
		$help  = '<p class="description">' . esc_html__( 'Shown on the event page with a map link, and sent to calendar apps.', 'beacon-events' ) . '</p>';
		if ( $edit ) {
			echo '<tr class="form-field"><th scope="row"><label for="beacon_address">' . $label . '</label></th><td>' . $input . $help . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above
		} else {
			echo '<div class="form-field"><label for="beacon_address">' . $label . '</label>' . $input . $help . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above
		}
	}

	public static function save_venue( int $term_id ): void {
		// WordPress verifies the term form nonce and capability before firing created_/edited_ hooks.
		if ( ! isset( $_POST['beacon_address'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return; }
		update_term_meta( $term_id, 'beacon_address', sanitize_text_field( wp_unslash( $_POST['beacon_address'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	public static function save( int $post_id ): void {
		if ( ! isset( $_POST['beacon_when_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['beacon_when_nonce'] ) ), 'beacon_when' ) ) {
			return; }
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return; }
		$in = isset( $_POST['beacon'] ) && is_array( $_POST['beacon'] ) ? map_deep( wp_unslash( $_POST['beacon'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized via map_deep
		$dt = fn( $s ) => preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', (string) $s ) ? str_replace( 'T', ' ', substr( $s, 0, 16 ) ) : '';
		update_post_meta( $post_id, Events::META['start'], $dt( $in['start'] ?? '' ) );
		update_post_meta( $post_id, Events::META['end'], $dt( $in['end'] ?? '' ) );
		update_post_meta( $post_id, Events::META['all_day'], empty( $in['all_day'] ) ? '0' : '1' );
		$tz = sanitize_text_field( $in['tz'] ?? '' );
		update_post_meta( $post_id, Events::META['tz'], in_array( $tz, timezone_identifiers_list(), true ) ? $tz : wp_timezone_string() );
		$freq = strtoupper( sanitize_text_field( $in['freq'] ?? '' ) );
		$rule = '';
		if ( in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			$rule = "FREQ=$freq;INTERVAL=" . max( 1, (int) ( $in['interval'] ?? 1 ) );
			$days = array_values( array_intersect( array_map( 'strtoupper', (array) ( $in['byday'] ?? array() ) ), array( 'SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA' ) ) );
			$pos  = strtoupper( sanitize_text_field( $in['bypos'] ?? '' ) );
			if ( $freq === 'WEEKLY' && $days ) {
				$rule .= ';BYDAY=' . implode( ',', $days ); }
			if ( $freq === 'MONTHLY' && preg_match( '/^-?[1-5][A-Z]{2}$/', $pos ) ) {
				$rule .= ';BYDAY=' . $pos; }
			if ( ! empty( $in['count'] ) ) {
				$rule .= ';COUNT=' . max( 1, (int) $in['count'] ); } elseif ( ! empty( $in['until'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $in['until'] ) ) {
				$rule .= ';UNTIL=' . str_replace( '-', '', $in['until'] ); }
		}
		update_post_meta( $post_id, Events::META['rrule'], $rule );
		$ex = implode( ',', array_filter( array_map( fn( $d ) => preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $d ) ) ? trim( $d ) : '', explode( ',', (string) ( $in['exdates'] ?? '' ) ) ) ) );
		update_post_meta( $post_id, Events::META['exdates'], $ex );
	}
}
