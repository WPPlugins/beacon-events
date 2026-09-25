<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Front-end: list and month views as shortcodes and blocks. Server-rendered, so there is no build step and the
 * markup inherits the theme. Our CSS does layout only — no colours, no fonts — and every element carries a
 * `beacon-*` class so a site owner can restyle anything without fighting us.
 */
final class Views {
	public static function init(): void {
		add_shortcode( 'beacon_events', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'init', array( __CLASS__, 'register_templates' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_filter( 'the_content', array( __CLASS__, 'single_details' ) );
		add_filter( 'the_excerpt', array( __CLASS__, 'archive_details' ) );
		add_filter( 'render_block_core/post-date', array( __CLASS__, 'archive_date_block' ), 10, 3 );
		add_action( 'pre_get_posts', array( __CLASS__, 'archive_query' ) );
		add_filter( 'get_the_date', array( __CLASS__, 'event_date' ), 10, 3 );
		add_filter( 'get_the_time', array( __CLASS__, 'event_time' ), 10, 3 );
	}

	/** The events archive lists UPCOMING events in date order, not posts in publish order. */
	public static function archive_query( \WP_Query $q ): void {
		if ( is_admin() || ! $q->is_main_query() || ! $q->is_post_type_archive( Events::CPT ) ) {
			return; }
		$q->set( 'meta_key', Events::META['start'] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- archive ordering by event start
		$q->set( 'orderby', 'meta_value' );
		$q->set( 'order', 'ASC' );
		$q->set(
			'meta_query',
			array(
				array(
					'key'     => Events::META['start'],
					'value'   => current_time( 'Y-m-d' ),
					'compare' => '>=',
					'type'    => 'CHAR',
				),
			)
		); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	/** Themes print the post date under a title; for an event that should be the event's date. */
	public static function event_date( $date, $format, $post ) {
		if ( is_admin() || ! $post || get_post_type( $post ) !== Events::CPT ) {
			return $date; }
		$e = Events::get( $post->ID );
		if ( ! $e['start'] ) {
			return $date; }
		try {
			$s = new \DateTimeImmutable( $e['start'], new \DateTimeZone( $e['tz'] ) );
		} catch ( \Exception $x ) {
			return $date; }
		return wp_date( $format ? $format : get_option( 'date_format' ), $s->getTimestamp(), $s->getTimezone() );
	}

	public static function event_time( $time, $format, $post ) {
		if ( is_admin() || ! $post || get_post_type( $post ) !== Events::CPT ) {
			return $time; }
		$e = Events::get( $post->ID );
		if ( ! $e['start'] || $e['all_day'] ) {
			return $time; }
		try {
			$s = new \DateTimeImmutable( $e['start'], new \DateTimeZone( $e['tz'] ) );
		} catch ( \Exception $x ) {
			return $time; }
		return wp_date( $format ? $format : get_option( 'time_format' ), $s->getTimestamp(), $s->getTimezone() );
	}

	/** Posts whose When/Where already rendered in this request, so a theme showing both a date block and an excerpt gets it once. */
	private static $shown = array();

	/** On archive/list templates that show excerpts, put When/Where above the excerpt. */
	public static function archive_details( string $excerpt ): string {
		if ( is_singular() || ! in_the_loop() || get_post_type() !== Events::CPT || isset( self::$shown[ get_the_ID() ] ) ) {
			return $excerpt; }
		self::$shown[ get_the_ID() ] = true;
		return self::details_block( get_the_ID() ) . $excerpt;
	}

	/**
	 * Block themes (Twenty Twenty-Four/Five and most others) list posts as title + Post Date block, no excerpt.
	 * For an event, "September 24, 2026" alone is useless — add the time, venue and repeat rule under it, inside the
	 * block so it inherits the block's font size and alignment. Skipped on the event's own page (the content has it).
	 */
	public static function archive_date_block( string $html, array $block, \WP_Block $instance ): string {
		$id = (int) ( $instance->context['postId'] ?? get_the_ID() );
		if ( ! $id || get_post_type( $id ) !== Events::CPT || ( is_singular() && get_queried_object_id() === $id ) || isset( self::$shown[ $id ] ) ) {
			return $html; }
		$line = self::summary_line( $id );
		if ( ! $line ) {
			return $html; }
		self::$shown[ $id ] = true;
		wp_enqueue_style( 'beacon-events' );
		$line = '<div class="beacon-archive-meta">' . $line . '</div>';
		return preg_match( '#</div>\s*$#', $html ) ? preg_replace( '#</div>\s*$#', $line . '</div>', $html, 1 ) : $html . $line;
	}

	/** One line: "7:00 pm – 9:00 pm · Community Hall · Every week on Tuesday". Escaped. */
	public static function summary_line( int $id ): string {
		$e = Events::get( $id );
		if ( ! $e['start'] ) {
			return ''; }
		try {
			$tz = new \DateTimeZone( $e['tz'] );
		} catch ( \Exception $x ) {
			$tz = self::tz(); }
		$s     = new \DateTimeImmutable( $e['start'], $tz );
		$parts = array();
		if ( $e['all_day'] ) {
			$parts[] = esc_html__( 'All day', 'beacon-events' );
		} else {
			$t = wp_date( get_option( 'time_format' ), $s->getTimestamp(), $tz );
			if ( $e['end'] ) {
				$en = new \DateTimeImmutable( $e['end'], $tz );
				$t .= ' – ' . wp_date( ( $en->format( 'Y-m-d' ) === $s->format( 'Y-m-d' ) ? '' : get_option( 'date_format' ) . ', ' ) . get_option( 'time_format' ), $en->getTimestamp(), $tz ); }
			$parts[] = esc_html( $t );
		}
		$venue = self::venue( $id );
		if ( $venue ) {
			$parts[] = $venue; }
		if ( $e['rrule'] ) {
			$parts[] = esc_html( Recurrence::describe( $e['rrule'] ) ); }
		return implode( ' <span class="beacon-sep">·</span> ', $parts );
	}

	/**
	 * Block themes fall back to single.html / archive.html for our post type, which prints blog furniture that makes
	 * no sense on an event ("Written by … in …", publish date, post categories). Give the theme proper event
	 * templates instead: its own header and footer parts around the title, When/Where and content. Site owners can
	 * edit these in the Site Editor like any other template. WordPress 6.7+; older versions keep the theme's fallback.
	 */
	public static function register_templates(): void {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return; }
		$wrap = '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header"} /-->' .
			'<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"2.5rem","bottom":"3rem"}}},"layout":{"type":"constrained"}} --><main class="wp-block-group" style="padding-top:2.5rem;padding-bottom:3rem">%s</main><!-- /wp:group -->' .
			'<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer"} /-->';
		register_block_template(
			'beacon-events//single-' . Events::CPT,
			array(
				'title'       => __( 'Single Event', 'beacon-events' ),
				'description' => __( 'One event: title, when and where, details, and the .ics link.', 'beacon-events' ),
				'post_types'  => array( Events::CPT ),
				'content'     => sprintf(
					$wrap,
					'<!-- wp:post-title {"level":1} /-->' .
					'<!-- wp:post-featured-image {"style":{"spacing":{"margin":{"top":"1.5rem"}}}} /-->' .
					'<!-- wp:post-content {"layout":{"type":"constrained"}} /-->' .
					'<!-- wp:post-terms {"term":"beacon_category","prefix":"' . esc_attr__( 'Categories: ', 'beacon-events' ) . '","style":{"spacing":{"margin":{"top":"1.5rem"}}}} /-->'
				),
			)
		);
		register_block_template(
			'beacon-events//archive-' . Events::CPT,
			array(
				'title'       => __( 'Events Archive', 'beacon-events' ),
				'description' => __( 'The /events/ page: upcoming events grouped by day.', 'beacon-events' ),
				'content'     => sprintf(
					$wrap,
					'<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . esc_html__( 'Upcoming events', 'beacon-events' ) . '</h1><!-- /wp:heading -->' .
					'<!-- wp:beacon/events {"view":"list","days":365,"limit":100} /-->'
				),
			)
		);
	}

	public static function register_assets(): void {
		wp_register_style( 'beacon-events', BEACON_URL . 'assets/beacon.css', array(), BEACON_VERSION );   // enqueued only when a view renders
	}

	public static function register_blocks(): void {
		$attrs = array(
			'view'     => array(
				'type'    => 'string',
				'default' => 'list',
			),
			'days'     => array(
				'type'    => 'number',
				'default' => 60,
			),
			'limit'    => array(
				'type'    => 'number',
				'default' => 20,
			),
			'category' => array(
				'type'    => 'string',
				'default' => '',
			),
		);
		wp_register_script( 'beacon-events-editor', BEACON_URL . 'assets/editor.js', array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ), BEACON_VERSION, true );
		register_block_type(
			'beacon/events',
			array(
				'api_version'     => 3,
				'editor_script'   => 'beacon-events-editor',
				'attributes'      => $attrs,
				'render_callback' => fn( $a ) => self::render( $a ),
			)
		);
	}

	public static function shortcode( $atts ): string {
		return self::render(
			shortcode_atts(
				array(
					'view'     => 'list',
					'days'     => 60,
					'limit'    => 20,
					'category' => '',
					'month'    => '',
				),
				$atts,
				'beacon_events'
			)
		);
	}

	public static function render( array $a ): string {
		wp_enqueue_style( 'beacon-events' );
		$view = ( $a['view'] ?? 'list' ) === 'month' ? 'month' : 'list';
		return $view === 'month' ? self::month( $a ) : self::list( $a );
	}

	private static function tz(): \DateTimeZone {
		return wp_timezone(); }
	private static function utc( \DateTimeImmutable $d ): string {
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ); }
	private static function local( string $utc ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( self::tz() ); }

	/** `category` accepts one slug or several separated by commas; an event matching any of them is shown. */
	private static function filter_category( array $rows, string $cat ): array {
		$slugs = array_values( array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( ',', $cat ) ) ) ) );
		if ( ! $slugs ) {
			return $rows; }
		return array_values( array_filter( $rows, fn( $r ) => has_term( $slugs, 'beacon_category', (int) $r['event_id'] ) ) );
	}

	private static function when( array $r ): string {
		$s = self::local( $r['start_utc'] );
		$e = self::local( $r['end_utc'] );
		if ( (int) $r['all_day'] ) {
			return esc_html__( 'All day', 'beacon-events' ); }
		$t = wp_date( get_option( 'time_format' ), $s->getTimestamp() );
		if ( $e > $s && $e->format( 'Y-m-d' ) === $s->format( 'Y-m-d' ) ) {
			$t .= ' – ' . wp_date( get_option( 'time_format' ), $e->getTimestamp() ); }
		return esc_html( $t );
	}

	/** An event saved without a title still needs something to click. */
	private static function title( array $r ): string {
		return esc_html( trim( (string) $r['post_title'] ) !== '' ? $r['post_title'] : __( '(Untitled event)', 'beacon-events' ) );
	}

	private static function venue( int $id ): string {
		$v = get_the_terms( $id, 'beacon_venue' );
		return $v && ! is_wp_error( $v ) ? esc_html( $v[0]->name ) : '';
	}

	/** Venue name and address as one plain string ("Community Hall, 123 Main St"), for calendar apps. */
	public static function location( int $id ): string {
		$v = get_the_terms( $id, 'beacon_venue' );
		if ( ! $v || is_wp_error( $v ) ) {
			return ''; }
		$addr = (string) get_term_meta( $v[0]->term_id, 'beacon_address', true );
		return $v[0]->name . ( $addr ? ', ' . $addr : '' );
	}

	/** The "Where" value: name, address, and a map link — no API key, no embed, nothing loaded from third parties. */
	private static function where( int $id ): string {
		$v = get_the_terms( $id, 'beacon_venue' );
		if ( ! $v || is_wp_error( $v ) ) {
			return ''; }
		$addr = (string) get_term_meta( $v[0]->term_id, 'beacon_address', true );
		$out  = esc_html( $v[0]->name );
		if ( $addr ) {
			$out .= '<span class="beacon-address">' . esc_html( $addr ) . '</span> <a class="beacon-map" href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $v[0]->name . ', ' . $addr ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Map', 'beacon-events' ) . '</a>'; }
		return $out;
	}

	/** "Add to Google Calendar" URL for an event: first occurrence in UTC, plus the repeat rule when there is one. */
	public static function google_url( int $id ): string {
		$e = Events::get( $id );
		if ( ! $e['start'] ) {
			return ''; }
		try {
			$tz = new \DateTimeZone( $e['tz'] );
		} catch ( \Exception $x ) {
			$tz = self::tz(); }
		$s   = new \DateTimeImmutable( $e['start'], $tz );
		$en  = $e['end'] ? new \DateTimeImmutable( $e['end'], $tz ) : $s->modify( '+1 hour' );
		$utc = new \DateTimeZone( 'UTC' );
		$dt  = $e['all_day'] ? $s->format( 'Ymd' ) . '/' . $en->modify( '+1 day' )->format( 'Ymd' ) : $s->setTimezone( $utc )->format( 'Ymd\THis\Z' ) . '/' . $en->setTimezone( $utc )->format( 'Ymd\THis\Z' );
		$q   = array(
			'action'   => 'TEMPLATE',
			'text'     => get_the_title( $id ),
			'dates'    => $dt,
			'details'  => get_permalink( $id ),
			'location' => self::location( $id ),
		);
		if ( $e['rrule'] ) {
			$q['recur'] = 'RRULE:' . $e['rrule']; }
		return 'https://calendar.google.com/calendar/render?' . http_build_query( array_filter( $q ), '', '&', PHP_QUERY_RFC3986 );
	}

	/** Upcoming list, grouped by day. */
	public static function list( array $a ): string {
		$now  = new \DateTimeImmutable( 'today', self::tz() );
		$rows = self::filter_category( Events::upcoming( self::utc( $now ), self::utc( $now->modify( '+' . max( 1, (int) $a['days'] ) . ' days' ) ), max( 1, (int) $a['limit'] ) * 3 ), (string) $a['category'] );
		$rows = array_slice( $rows, 0, max( 1, (int) $a['limit'] ) );
		if ( ! $rows ) {
			return '<div class="beacon-list beacon-empty">' . esc_html__( 'No upcoming events.', 'beacon-events' ) . '</div>'; }
		$out = '<div class="beacon-list">';
		$day = '';
		foreach ( $rows as $r ) {
			$s = self::local( $r['start_utc'] );
			$d = $s->format( 'Y-m-d' );
			if ( $d !== $day ) {
				if ( $day ) {
					$out .= '</ul></section>';
				} $day = $d;
				$out  .= '<section class="beacon-day"><h3 class="beacon-day-heading">' . esc_html( wp_date( 'l, F j', $s->getTimestamp() ) ) . '</h3><ul class="beacon-day-events">'; }
			$id    = (int) $r['event_id'];
			$venue = self::venue( $id );
			$out  .= '<li class="beacon-event"><span class="beacon-time">' . self::when( $r ) . '</span> <a class="beacon-title" href="' . esc_url( get_permalink( $id ) ) . '">' . self::title( $r ) . '</a>' . ( $venue ? ' <span class="beacon-venue">' . $venue . '</span>' : '' ) . '</li>';
		}
		return $out . '</ul></section></div>';
	}

	/** Month grid. ?beacon_month=YYYY-MM navigates; no JS required. */
	public static function month( array $a ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only month navigation; no state changes.
		$req   = isset( $_GET['beacon_month'] ) ? sanitize_text_field( wp_unslash( $_GET['beacon_month'] ) ) : (string) ( $a['month'] ?? '' );
		$first = preg_match( '/^\d{4}-\d{2}$/', $req ) ? new \DateTimeImmutable( $req . '-01', self::tz() ) : new \DateTimeImmutable( 'first day of this month', self::tz() );
		// phpcs:enable
		$first = $first->setTime( 0, 0 );
		$next  = $first->modify( '+1 month' );
		$prev  = $first->modify( '-1 month' );
		$rows  = self::filter_category( Events::upcoming( self::utc( $first ), self::utc( $next ), 500 ), (string) $a['category'] );
		$by    = array();
		foreach ( $rows as $r ) {
			$by[ self::local( $r['start_utc'] )->format( 'Y-m-d' ) ][] = $r; }
		$start_dow  = (int) get_option( 'start_of_week', 0 );
		$grid_start = $first->modify( '-' . ( ( (int) $first->format( 'w' ) - $start_dow + 7 ) % 7 ) . ' days' );
		$nav        = fn( $d ) => esc_url( add_query_arg( 'beacon_month', $d->format( 'Y-m' ) ) );
		$out        = '<div class="beacon-month"><header class="beacon-month-nav"><a class="beacon-prev" href="' . $nav( $prev ) . '" aria-label="' . esc_attr__( 'Previous month', 'beacon-events' ) . '">‹</a><h3 class="beacon-month-title">' . esc_html( wp_date( 'F Y', $first->getTimestamp() ) ) . '</h3><a class="beacon-next" href="' . $nav( $next ) . '" aria-label="' . esc_attr__( 'Next month', 'beacon-events' ) . '">›</a></header>';
		$out       .= '<table class="beacon-grid"><thead><tr>';
		for ( $i = 0; $i < 7; $i++ ) {
			$out .= '<th scope="col">' . esc_html( wp_date( 'D', $grid_start->modify( "+$i days" )->getTimestamp() ) ) . '</th>'; }
		$out  .= '</tr></thead><tbody>';
		$d     = $grid_start;
		$today = ( new \DateTimeImmutable( 'today', self::tz() ) )->format( 'Y-m-d' );
		for ( $w = 0; $w < 6; $w++ ) {
			if ( $w >= 4 && $d >= $next ) {
				break; }
			$out .= '<tr>';
			for ( $i = 0; $i < 7; $i++ ) {
				$ymd  = $d->format( 'Y-m-d' );
				$cls  = 'beacon-cell' . ( $d < $first || $d >= $next ? ' beacon-other-month' : '' ) . ( $ymd === $today ? ' beacon-today' : '' );
				$out .= '<td class="' . $cls . '"><span class="beacon-daynum">' . esc_html( $d->format( 'j' ) ) . '</span>';
				foreach ( $by[ $ymd ] ?? array() as $r ) {
					$out .= '<a class="beacon-cell-event" href="' . esc_url( get_permalink( (int) $r['event_id'] ) ) . '"><span class="beacon-cell-title">' . self::title( $r ) . '</span>' . ( (int) $r['all_day'] ? '' : '<span class="beacon-cell-time">' . esc_html( wp_date( get_option( 'time_format' ), self::local( $r['start_utc'] )->getTimestamp() ) ) . '</span>' ) . '</a>'; }
				$out .= '</td>';
				$d    = $d->modify( '+1 day' );
			}
			$out .= '</tr>';
		}
		return $out . '</tbody></table></div>';
	}

	/** On a single event page, prepend when/where — theme-agnostic, no template override needed. */
	public static function single_details( string $content ): string {
		if ( ! is_singular( Events::CPT ) || ! in_the_loop() || ! is_main_query() ) {
			return $content; }
		return self::details_block( get_the_ID() ) . $content;
	}

	/** The When / Repeats / Where block, or '' if the event has no start. */
	public static function details_block( int $id ): string {
		$e = Events::get( $id );
		if ( ! $e['start'] ) {
			return ''; }
		try {
			$tz = new \DateTimeZone( $e['tz'] );
		} catch ( \Exception $x ) {
			$tz = self::tz(); }
		$s    = new \DateTimeImmutable( $e['start'], $tz );
		$en   = $e['end'] ? new \DateTimeImmutable( $e['end'], $tz ) : null;
		$when = $e['all_day'] ? wp_date( get_option( 'date_format' ), $s->getTimestamp() ) : wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $s->getTimestamp() ) . ( $en ? ' – ' . wp_date( $en->format( 'Y-m-d' ) === $s->format( 'Y-m-d' ) ? get_option( 'time_format' ) : get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $en->getTimestamp() ) : '' );
		$rows = '<div class="beacon-detail"><span class="beacon-detail-label">' . esc_html__( 'When', 'beacon-events' ) . '</span> <span class="beacon-detail-value">' . esc_html( $when ) . '</span></div>';
		if ( $e['rrule'] ) {
			$rows .= '<div class="beacon-detail"><span class="beacon-detail-label">' . esc_html__( 'Repeats', 'beacon-events' ) . '</span> <span class="beacon-detail-value">' . esc_html( Recurrence::describe( $e['rrule'] ) ) . '</span></div>'; }
		$where = self::where( $id );
		if ( $where ) {
			$rows .= '<div class="beacon-detail"><span class="beacon-detail-label">' . esc_html__( 'Where', 'beacon-events' ) . '</span> <span class="beacon-detail-value">' . $where . '</span></div>'; }
		$rows .= '<div class="beacon-detail beacon-add"><a class="beacon-ical" href="' . esc_url( add_query_arg( array( 'beacon_ical' => $id ), home_url( '/' ) ) ) . '">' . esc_html__( 'Add to calendar (.ics)', 'beacon-events' ) . '</a> <a class="beacon-google" href="' . esc_url( self::google_url( $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Add to Google Calendar', 'beacon-events' ) . '</a></div>';
		wp_enqueue_style( 'beacon-events' );
		return '<div class="beacon-single">' . $rows . '</div>';
	}
}
