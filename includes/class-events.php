<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/** Event post type, taxonomies, meta, and occurrence materialisation. */
final class Events {
	const CPT  = 'beacon_event';
	const META = array(
		'start'   => '_beacon_start',
		'end'     => '_beacon_end',
		'all_day' => '_beacon_all_day',
		'tz'      => '_beacon_tz',
		'rrule'   => '_beacon_rrule',
		'exdates' => '_beacon_exdates',
	);

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'on_save' ), 20, 2 );
		// The block editor saves meta over REST AFTER save_post fires; rebuild occurrences once the meta is actually written.
		add_action( 'rest_after_insert_' . self::CPT, fn( $post ) => self::on_save( $post->ID, $post ), 20, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
	}

	public static function register(): void {
		register_post_type(
			self::CPT,
			array(
				'labels'        => array(
					'name'          => __( 'Events', 'beacon-events' ),
					'singular_name' => __( 'Event', 'beacon-events' ),
					'add_new_item'  => __( 'Add New Event', 'beacon-events' ),
					'edit_item'     => __( 'Edit Event', 'beacon-events' ),
					'menu_name'     => __( 'Events', 'beacon-events' ),
				),
				'public'        => true,
				'has_archive'   => 'events',
				'rewrite'       => array(
					'slug'       => 'event',
					'with_front' => false,
				),
				'menu_icon'     => 'dashicons-calendar-alt',
				'menu_position' => 20,
				'show_in_rest'  => true,
				'supports'      => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields' ),
			)
		);
		register_taxonomy(
			'beacon_category',
			self::CPT,
			array(
				'label'        => __( 'Event Categories', 'beacon-events' ),
				'hierarchical' => true,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'event-category' ),
			)
		);
		register_taxonomy(
			'beacon_venue',
			self::CPT,
			array(
				'label'        => __( 'Venues', 'beacon-events' ),
				'hierarchical' => false,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'venue' ),
			)
		);
		register_taxonomy(
			'beacon_organizer',
			self::CPT,
			array(
				'label'        => __( 'Organizers', 'beacon-events' ),
				'hierarchical' => false,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'organizer' ),
			)
		);
		register_term_meta(
			'beacon_venue',
			'beacon_address',
			array(
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		foreach ( self::META as $key ) {
			register_post_meta(
				self::CPT,
				$key,
				array(
					'show_in_rest'  => true,
					'single'        => true,
					'type'          => 'string',
					'auth_callback' => fn() => current_user_can( 'edit_posts' ),
				)
			);
		}
	}

	/** Read event meta with safe defaults. Times are stored as site-local "Y-m-d H:i" plus a timezone name. */
	public static function get( int $event_id ): array {
		$m = fn( $k ) => (string) get_post_meta( $event_id, self::META[ $k ], true );
		return array(
			'start'   => $m( 'start' ),
			'end'     => $m( 'end' ),
			'all_day' => $m( 'all_day' ) === '1',
			'tz'      => $m( 'tz' ) ?: wp_timezone_string(),
			'rrule'   => $m( 'rrule' ),
			'exdates' => $m( 'exdates' ),
		);
	}

	/** Rebuild this event's occurrence rows from its rule. Bounded to a 2-year window from the start. */
	public static function materialize( int $event_id ): int {
		global $wpdb;
		$e = self::get( $event_id );
		$t = Schema::table();
		$wpdb->delete( $t, array( 'event_id' => $event_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table
		if ( ! $e['start'] ) {
			return 0; }
		try {
			$tz = new \DateTimeZone( $e['tz'] );
		} catch ( \Exception $x ) {
			$tz = new \DateTimeZone( 'UTC' ); }
		$start = new \DateTimeImmutable( $e['start'], $tz );
		$end   = $e['end'] ? new \DateTimeImmutable( $e['end'], $tz ) : $start->modify( '+1 hour' );
		if ( $end < $start ) {
			$end = $start; }
		$duration = $end->getTimestamp() - $start->getTimestamp();
		$rule     = $e['rrule'];
		if ( $e['exdates'] ) {
			$rule .= ( $rule ? ';' : 'FREQ=;' ) . 'EXDATE=' . str_replace( '-', '', $e['exdates'] ); }
		$dates = Recurrence::expand( $rule, $start->format( 'Y-m-d' ), $start->modify( '+2 years' )->format( 'Y-m-d' ), $tz );
		$n     = 0;
		foreach ( $dates as $ymd ) {
			$s = new \DateTimeImmutable( $ymd . ' ' . $start->format( 'H:i:s' ), $tz );   // same local wall-clock time each occurrence (DST-safe)
			$f = $s->setTimestamp( $s->getTimestamp() + $duration );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own occurrence table; rebuilt only on save
			$wpdb->insert(
				$t,
				array(
					'event_id'  => $event_id,
					'start_utc' => $s->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
					'end_utc'   => $f->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
					'all_day'   => $e['all_day'] ? 1 : 0,
				),
				array( '%d', '%s', '%s', '%d' )
			);
			// phpcs:enable
			++$n;
		}
		return $n;
	}

	public static function on_save( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return; }
		if ( $post->post_status === 'publish' ) {
			self::materialize( $post_id ); } else {
			global $wpdb;
			$wpdb->delete( Schema::table(), array( 'event_id' => $post_id ), array( '%d' ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table
	}

	public static function on_delete( int $post_id ): void {
		if ( get_post_type( $post_id ) === self::CPT ) {
			global $wpdb;
			$wpdb->delete( Schema::table(), array( 'event_id' => $post_id ), array( '%d' ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table
	}

	/** Upcoming occurrences joined to their events, for views. */
	public static function upcoming( string $from_utc, string $to_utc, int $limit = 200, array $tax = array() ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own occurrence table; results are per-request and cheap (indexed by start_utc).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.event_id, o.start_utc, o.end_utc, o.all_day, p.post_title FROM %i o JOIN %i p ON p.ID = o.event_id WHERE p.post_status = %s AND o.start_utc >= %s AND o.start_utc < %s ORDER BY o.start_utc ASC LIMIT %d',
				Schema::table(),
				$wpdb->posts,
				'publish',
				$from_utc,
				$to_utc,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable
		return $rows ?: array();
	}
}
