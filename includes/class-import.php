<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Events → Import: move a site off The Events Calendar in one click.
 *
 * Reads TEC's events, venues, organizers and categories straight from the database (so it works whether TEC is
 * still active or already deactivated), creates the matching Beacon items, carries featured images, timezones and
 * recurrence rules across, and never deletes or edits anything of TEC's. Re-running updates what it created before
 * instead of duplicating. Runs in batches so a big calendar doesn't hit a PHP time limit.
 */
final class Import {
	const PAGE    = 'beacon-import';
	const OPT_LOG = 'beacon_import_log';
	const UID     = 'tec-';
	const SRC     = 'tribe_events';

	public static function init(): void {
		add_action( 'admin_menu', fn() => add_submenu_page( 'edit.php?post_type=' . Events::CPT, __( 'Import', 'beacon-events' ), __( 'Import', 'beacon-events' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) ) );
		add_action( 'admin_post_beacon_import_tec', array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'legacy_redirects' ) );
	}

	public static function batch_size(): int {
		return max( 1, (int) apply_filters( 'beacon_import_batch', 40 ) );
	}

	/* ---------------- detection ---------------- */

	/** What The Events Calendar left in this database. TEC's post types need not be registered to be counted. */
	public static function detect(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counting another plugin's rows by post type; nothing is cached for these
		$count = fn( string $type ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') AND post_parent = 0", $type ) );
		$out   = array(
			'events'     => $count( self::SRC ),
			'children'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'tribe_events' AND post_parent > 0 AND post_status NOT IN ('trash','auto-draft')" ),
			'venues'     => $count( 'tribe_venue' ),
			'organizers' => $count( 'tribe_organizer' ),
			'categories' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'tribe_events_cat'" ),
			'imported'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_beacon_tec_id'" ),
			'active'     => class_exists( 'Tribe__Events__Main' ),
		);
		// phpcs:enable
		return $out;
	}

	/* ---------------- admin page ---------------- */

	public static function assets( string $hook ): void {
		if ( $hook !== Events::CPT . '_page_' . self::PAGE ) {
			return; }
		wp_register_script( 'beacon-events-import', false, array(), BEACON_VERSION, true );
		wp_enqueue_script( 'beacon-events-import' );
		// The batch form re-submits itself; the visible "Continue" button is the no-JavaScript fallback.
		// prototype call: a form's own submit() is shadowed when it contains a control named "submit"
		wp_add_inline_script( 'beacon-events-import', 'setTimeout(function(){var f=document.getElementById("beacon-import-continue");if(f){HTMLFormElement.prototype.submit.call(f);}},400);' );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return; }
		$d = self::detect();
		echo '<div class="wrap"><h1>' . esc_html__( 'Import', 'beacon-events' ) . '</h1>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags only; the work happens in handle() behind a nonce
		$offset = isset( $_GET['offset'] ) ? max( 0, (int) $_GET['offset'] ) : null;
		$done   = isset( $_GET['done'] );
		// phpcs:enable
		$state = get_transient( self::state_key() );
		if ( $offset !== null && is_array( $state ) && $state['next'] !== null ) {
			$total = max( 1, (int) $state['total'] );
			$pct   = min( 100, (int) round( 100 * $state['processed'] / $total ) );
			echo '<h2>' . esc_html__( 'Importing from The Events Calendar…', 'beacon-events' ) . '</h2>';
			echo '<p>' . esc_html( sprintf( /* translators: 1: events done, 2: total events */ __( '%1$d of %2$d events', 'beacon-events' ), $state['processed'], $total ) ) . '</p>';
			echo '<div style="max-width:40em;background:#dcdcde;height:14px;border-radius:7px"><div style="width:' . (int) $pct . '%;background:#2271b1;height:14px;border-radius:7px"></div></div>';
			echo '<form id="beacon-import-continue" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'beacon_import_tec' );
			echo '<input type="hidden" name="action" value="beacon_import_tec"><input type="hidden" name="offset" value="' . (int) $state['next'] . '">';
			submit_button( __( 'Continue', 'beacon-events' ), 'secondary', 'beacon_continue' );
			echo '</form></div>';
			return;
		}
		$log = get_option( self::OPT_LOG, array() );
		if ( $done && $log ) {
			self::report( $log[0] ); }
		echo '<h2>' . esc_html__( 'From The Events Calendar', 'beacon-events' ) . '</h2>';
		if ( ! $d['events'] && ! $d['venues'] && ! $d['organizers'] ) {
			echo '<p>' . esc_html__( 'No events, venues or organizers from The Events Calendar were found in this database.', 'beacon-events' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:40em"><tbody>';
			foreach ( array(
				__( 'Events', 'beacon-events' )     => $d['events'],
				__( 'Venues', 'beacon-events' )     => $d['venues'],
				__( 'Organizers', 'beacon-events' ) => $d['organizers'],
				__( 'Categories', 'beacon-events' ) => $d['categories'],
			) as $label => $n ) {
				echo '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) $n . '</td></tr>'; }
			if ( $d['imported'] ) {
				echo '<tr><td>' . esc_html__( 'Already imported', 'beacon-events' ) . '</td><td>' . (int) $d['imported'] . '</td></tr>'; }
			echo '</tbody></table>';
			echo '<p class="description" style="max-width:46em">' . esc_html__( 'Nothing in The Events Calendar is changed or deleted. Events, venues, organizers, categories, featured images, timezones and recurrence rules are copied over; events imported earlier are updated, not duplicated. Both plugins can stay active while you check the result; deactivate The Events Calendar when you are happy — event, venue and organizer links keep the same addresses, and old category links are redirected.', 'beacon-events' ) . '</p>';
			if ( $d['children'] ) {
				echo '<p class="description">' . esc_html( sprintf( /* translators: %d: number of child posts */ __( '%d occurrence posts from an older recurring-events format will be skipped; their parent events are imported with the rule.', 'beacon-events' ), $d['children'] ) ) . '</p>'; }
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'beacon_import_tec' );
			echo '<input type="hidden" name="action" value="beacon_import_tec"><input type="hidden" name="offset" value="0">';
			submit_button( $d['imported'] ? __( 'Import again (update)', 'beacon-events' ) : sprintf( /* translators: %d: event count */ __( 'Import %d events', 'beacon-events' ), $d['events'] ), 'primary' );
			echo '</form>';
		}
		if ( ! $done && $log ) {
			echo '<h2>' . esc_html__( 'Last import', 'beacon-events' ) . '</h2>';
			self::report( $log[0] ); }
		echo '</div>';
	}

	private static function report( array $r ): void {
		echo '<div class="notice notice-success inline" style="margin:0 0 1em"><p>' . esc_html(
			sprintf(
				/* translators: 1: created, 2: updated, 3: skipped, 4: venues, 5: organizers, 6: categories, 7: time */
				__( 'Imported %1$d new events and updated %2$d (%3$d skipped); %4$d venues, %5$d organizers and %6$d categories created. Finished %7$s.', 'beacon-events' ),
				$r['created'],
				$r['updated'],
				$r['skipped'],
				$r['venues'],
				$r['organizers'],
				$r['categories'],
				$r['finished']
			)
		) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=' . Events::CPT ) ) . '">' . esc_html__( 'See the events', 'beacon-events' ) . '</a></p></div>';
		$lines = array_merge( array_map( fn( $e ) => __( 'Error:', 'beacon-events' ) . ' ' . $e, $r['errors'] ), $r['notes'] );
		if ( $r['extras'] ) {
			$lines[] = sprintf( /* translators: %d: count */ __( '%d events had a cost or website field; Beacon has no such fields yet, so those values were kept in hidden meta (_beacon_tec_extra) and not shown.', 'beacon-events' ), $r['extras'] ); }
		if ( $r['tz_fallbacks'] ) {
			$lines[] = sprintf( /* translators: %d: count */ __( '%d events used a manual UTC offset instead of a named timezone; they were set to the site timezone.', 'beacon-events' ), $r['tz_fallbacks'] ); }
		if ( $lines ) {
			echo '<ul style="list-style:disc;margin-left:1.4em;max-width:60em">';
			foreach ( array_slice( $lines, 0, 60 ) as $l ) {
				echo '<li>' . esc_html( $l ) . '</li>'; }
			echo '</ul>'; }
	}

	/* ---------------- batch runner ---------------- */

	private static function state_key(): string {
		return 'beacon_tec_import_' . get_current_user_id();
	}

	public static function fresh_state(): array {
		return array(
			'created'      => 0,
			'updated'      => 0,
			'skipped'      => 0,
			'venues'       => 0,
			'organizers'   => 0,
			'categories'   => 0,
			'extras'       => 0,
			'tz_fallbacks' => 0,
			'processed'    => 0,
			'total'        => null,
			'next'         => 0,
			'errors'       => array(),
			'notes'        => array(),
			'started'      => current_time( 'mysql' ),
		);
	}

	public static function handle(): void {
		check_admin_referer( 'beacon_import_tec' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(); }
		$offset = isset( $_POST['offset'] ) ? max( 0, (int) $_POST['offset'] ) : 0;
		$state  = $offset ? get_transient( self::state_key() ) : false;
		if ( ! is_array( $state ) ) {
			$state = self::fresh_state(); }
		$state = self::run_batch( $state, $offset, self::batch_size() );
		$args  = array(
			'post_type' => Events::CPT,
			'page'      => self::PAGE,
		);
		if ( $state['next'] === null ) {
			self::finish( $state );
			delete_transient( self::state_key() );
			$args['done'] = 1;
		} else {
			set_transient( self::state_key(), $state, HOUR_IN_SECONDS );
			$args['offset'] = $state['next'];
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}

	/** Import up to $limit source events starting at $offset (ordered by ID). Sets next=null when finished. */
	public static function run_batch( array $state, int $offset, int $limit ): array {
		global $wpdb;
		if ( $state['total'] === null ) {
			$state['total'] = self::detect()['events']; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- paging another plugin's posts by type; a one-off migration
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') AND post_parent = 0 ORDER BY ID ASC LIMIT %d OFFSET %d", self::SRC, $limit, $offset ) );
		wp_defer_term_counting( true );
		foreach ( $ids as $id ) {
			try {
				self::import_event( (int) $id, $state );
			} catch ( \Throwable $t ) {
				$state['errors'][] = '#' . (int) $id . ': ' . $t->getMessage();
			}
			++$state['processed'];
		}
		wp_defer_term_counting( false );
		$state['next'] = count( $ids ) < $limit ? null : $offset + $limit;
		return $state;
	}

	public static function finish( array $state ): void {
		$state['finished'] = current_time( 'mysql' );
		$state['errors']   = array_slice( $state['errors'], 0, 50 );
		$state['notes']    = array_slice( $state['notes'], 0, 50 );
		$log               = get_option( self::OPT_LOG, array() );
		array_unshift( $log, $state );
		update_option( self::OPT_LOG, array_slice( is_array( $log ) ? $log : array(), 0, 5 ), false );
	}

	/* ---------------- one event ---------------- */

	public static function import_event( int $tec_id, array &$state ): void {
		$src = get_post( $tec_id );
		if ( ! $src || $src->post_type !== self::SRC ) {
			return; }
		$m     = fn( string $k ) => (string) get_post_meta( $tec_id, $k, true );
		$start = self::minute( $m( '_EventStartDate' ) );
		if ( ! $start ) {
			++$state['skipped'];
			$state['notes'][] = sprintf( /* translators: 1: title, 2: id */ __( 'Skipped "%1$s" (#%2$d): it has no start date.', 'beacon-events' ), $src->post_title, $tec_id );
			return;
		}
		$end     = self::minute( $m( '_EventEndDate' ) );
		$all_day = in_array( $m( '_EventAllDay' ), array( 'yes', '1' ), true );
		$tz      = self::timezone( $m( '_EventTimezone' ), $state );
		[$rrule, $exdates, $note] = self::recurrence( $tec_id, $state );
		$uid                      = self::UID . $tec_id;
		// phpcs:disable WordPress.DB.SlowDBQuery -- one lookup per imported event, in a one-off migration
		$existing = get_posts(
			array(
				'post_type'      => Events::CPT,
				'post_status'    => 'any',
				'meta_key'       => '_beacon_uid',
				'meta_value'     => $uid,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		// phpcs:enable
		$data = array(
			'post_type'      => Events::CPT,
			'post_status'    => in_array( $src->post_status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ? $src->post_status : 'draft',
			'post_title'     => $src->post_title,
			'post_content'   => self::clean_content( $src->post_content ),
			'post_excerpt'   => $src->post_excerpt,
			'post_author'    => $src->post_author,
			'post_date'      => $src->post_date,
			'post_date_gmt'  => $src->post_date_gmt,
			'post_name'      => $src->post_name,
			'comment_status' => $src->comment_status,
		);
		if ( $existing ) {
			$data['ID'] = (int) $existing[0];
			$id         = wp_update_post( wp_slash( $data ), true );
			++$state['updated'];
		} else {
			$id = wp_insert_post( wp_slash( $data ), true );
			++$state['created'];
		}
		if ( is_wp_error( $id ) ) {
			$state['errors'][] = '#' . $tec_id . ' ' . $src->post_title . ': ' . $id->get_error_message();
			return;
		}
		update_post_meta( $id, '_beacon_uid', $uid );
		update_post_meta( $id, '_beacon_tec_id', $tec_id );
		update_post_meta( $id, Events::META['start'], $start );
		update_post_meta( $id, Events::META['end'], $end );
		update_post_meta( $id, Events::META['tz'], $tz );
		update_post_meta( $id, Events::META['all_day'], $all_day ? '1' : '0' );
		update_post_meta( $id, Events::META['rrule'], $rrule );
		update_post_meta( $id, Events::META['exdates'], $exdates );
		$thumb = (int) get_post_thumbnail_id( $tec_id );
		if ( $thumb ) {
			set_post_thumbnail( $id, $thumb ); }
		$venues = array();
		foreach ( array_filter( array_map( 'intval', (array) get_post_meta( $tec_id, '_EventVenueID', false ) ) ) as $vid ) {
			$t = self::venue_term( $vid, $state );
			if ( $t ) {
				$venues[] = $t; }
		}
		wp_set_object_terms( $id, $venues, 'beacon_venue' );
		$orgs = array();
		foreach ( array_filter( array_map( 'intval', (array) get_post_meta( $tec_id, '_EventOrganizerID', false ) ) ) as $oid ) {
			$t = self::organizer_term( $oid, $state );
			if ( $t ) {
				$orgs[] = $t; }
		}
		wp_set_object_terms( $id, $orgs, 'beacon_organizer' );
		$cats = array();
		foreach ( self::source_terms( $tec_id, 'tribe_events_cat' ) as $tid ) {
			$t = self::category_term( $tid, $state );
			if ( $t ) {
				$cats[] = $t; }
		}
		wp_set_object_terms( $id, $cats, 'beacon_category' );
		$extra = array_filter(
			array(
				'cost' => $m( '_EventCost' ),
				'url'  => $m( '_EventURL' ),
			)
		);
		if ( $extra ) {
			update_post_meta( $id, '_beacon_tec_extra', $extra );
			++$state['extras'];
		}
		if ( $note ) {
			$state['notes'][] = sprintf( '"%s" (#%d): %s', $src->post_title, $tec_id, $note ); }
		if ( $data['post_status'] === 'publish' ) {
			Events::materialize( $id ); }
	}

	/** "2026-10-06 18:00:00" → "2026-10-06 18:00"; anything else → "". */
	private static function minute( string $s ): string {
		return preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/', $s, $m ) ? "$m[1] $m[2]" : '';
	}

	private static function timezone( string $tz, array &$state ): string {
		if ( $tz && in_array( $tz, timezone_identifiers_list(), true ) ) {
			return $tz; }
		if ( $tz ) {
			++$state['tz_fallbacks']; } // TEC allows "UTC+2"; Beacon expands rules in a named zone so DST is right
		return wp_timezone_string();
	}

	/** Term ids of one taxonomy attached to a source post, read directly (the taxonomy may not be registered). */
	private static function source_terms( int $post_id, string $taxonomy ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the source taxonomy may be unregistered, so the API cannot read it
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s", $post_id, $taxonomy ) ) );
	}

	/* ---------------- recurrence ---------------- */

	/** TEC 6 Pro stores recurrence as an iCalendar rule set in {prefix}tec_events.rset; Free has the table but not the column. */
	private static function has_rset_column(): bool {
		static $has = null;
		if ( $has === null ) {
			global $wpdb;
			$table = $wpdb->prefix . 'tec_events';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- schema probe of another plugin's table, once per request
			$has = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table
				&& (bool) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'rset' ) );
			// phpcs:enable
		}
		return $has;
	}

	/** Returns [rrule, exdates csv, note|null]. TEC 6 keeps an iCalendar rule set in its own table; TEC 5 kept a serialized array in meta. */
	private static function recurrence( int $tec_id, array &$state ): array {
		global $wpdb;
		$rrule = '';
		$ex    = array();
		$note  = null;
		$rset  = '';
		if ( self::has_rset_column() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading The Events Calendar's own table; one-off migration
			$rset = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT rset FROM %i WHERE post_id = %d', $wpdb->prefix . 'tec_events', $tec_id ) );
		}
		if ( $rset ) {
			foreach ( preg_split( '/\r?\n/', $rset ) as $line ) {
				$line = trim( $line );
				if ( stripos( $line, 'RRULE' ) === 0 ) {
					if ( $rrule ) {
						$note = __( 'had more than one recurrence rule; only the first was carried over.', 'beacon-events' );
					} else {
						$rrule = substr( $line, strpos( $line, ':' ) + 1 ); }
				} elseif ( stripos( $line, 'EXDATE' ) === 0 ) {
					foreach ( explode( ',', substr( $line, strpos( $line, ':' ) + 1 ) ) as $d ) {
						if ( preg_match( '/^(\d{4})(\d{2})(\d{2})/', trim( $d ), $m ) ) {
							$ex[] = "$m[1]-$m[2]-$m[3]"; }
					}
				} elseif ( stripos( $line, 'RDATE' ) === 0 || stripos( $line, 'EXRULE' ) === 0 ) {
					$note = __( 'had extra dates or exclusion rules; those are not supported and were not carried over.', 'beacon-events' );
				}
			}
		} else {
			$legacy = get_post_meta( $tec_id, '_EventRecurrence', true );
			if ( is_array( $legacy ) && ! empty( $legacy['rules'] ) && is_array( $legacy['rules'] ) ) {
				[$rrule, $ex, $note] = self::legacy_rule( $legacy ); }
		}
		if ( $rrule ) {
			$rrule = self::normalize( $rrule, $note ); }
		return array( $rrule, implode( ',', array_unique( $ex ) ), $note );
	}

	/** Keep only what Beacon expands; say so when something was dropped. */
	private static function normalize( string $rrule, ?string &$note ): string {
		$r     = Recurrence::parse( $rrule );
		$keys  = array();
		foreach ( explode( ';', strtoupper( $rrule ) ) as $p ) {
			$keys[] = strtok( $p, '=' ); }
		$extra = array_diff( array_filter( $keys ), array( 'FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY', 'COUNT', 'UNTIL', 'WKST' ) );
		if ( ! $r['FREQ'] ) {
			$note = __( 'recurrence rule could not be read; imported as a single event.', 'beacon-events' );
			return '';
		}
		$parts = array( 'FREQ=' . $r['FREQ'], 'INTERVAL=' . $r['INTERVAL'] );
		if ( $r['FREQ'] === 'WEEKLY' && $r['BYDAY'] ) {
			$days = array_values( array_intersect( $r['BYDAY'], array( 'SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA' ) ) );
			if ( $days ) {
				$parts[] = 'BYDAY=' . implode( ',', $days ); }
		} elseif ( $r['FREQ'] === 'MONTHLY' && $r['BYDAY'] ) {
			if ( preg_match( '/^-?[1-5][A-Z]{2}$/', $r['BYDAY'][0] ) ) {
				$parts[] = 'BYDAY=' . $r['BYDAY'][0];
				if ( count( $r['BYDAY'] ) > 1 ) {
					$extra[] = 'BYDAY'; }
			} else {
				$extra[] = 'BYDAY'; }
		} elseif ( $r['BYMONTHDAY'] ) {
			$parts[] = 'BYMONTHDAY=' . $r['BYMONTHDAY']; }
		if ( $r['COUNT'] ) {
			$parts[] = 'COUNT=' . $r['COUNT']; } elseif ( $r['UNTIL'] ) {
			$parts[] = 'UNTIL=' . str_replace( '-', '', $r['UNTIL'] ); }
		if ( $extra ) {
			$note = sprintf( /* translators: %s: rule parts */ __( 'recurrence rule was simplified (%s not supported); check its dates.', 'beacon-events' ), implode( ', ', array_unique( $extra ) ) ); }
		return implode( ';', $parts );
	}

	/** TEC 5's serialized rules → RRULE. Returns [rrule, exdates[], note|null]. */
	private static function legacy_rule( array $legacy ): array {
		$rule   = $legacy['rules'][0];
		$custom = is_array( $rule['custom'] ?? null ) ? $rule['custom'] : array();
		$map    = array(
			'Every Day'   => 'DAILY',
			'Every Week'  => 'WEEKLY',
			'Every Month' => 'MONTHLY',
			'Every Year'  => 'YEARLY',
			'Daily'       => 'DAILY',
			'Weekly'      => 'WEEKLY',
			'Monthly'     => 'MONTHLY',
			'Yearly'      => 'YEARLY',
		);
		$freq   = $map[ $rule['type'] ?? '' ] ?? $map[ $custom['type'] ?? '' ] ?? null;
		if ( ! $freq ) {
			return array( '', array(), __( 'recurrence rule type is not supported; imported as a single event.', 'beacon-events' ) ); }
		$iso   = array(
			1 => 'MO',
			2 => 'TU',
			3 => 'WE',
			4 => 'TH',
			5 => 'FR',
			6 => 'SA',
			7 => 'SU',
		);
		$parts = array( "FREQ=$freq", 'INTERVAL=' . max( 1, (int) ( $custom['interval'] ?? 1 ) ) );
		if ( $freq === 'WEEKLY' && ! empty( $custom['week']['day'] ) ) {
			$days = array_filter( array_map( fn( $d ) => $iso[ (int) $d ] ?? '', (array) $custom['week']['day'] ) );
			if ( $days ) {
				$parts[] = 'BYDAY=' . implode( ',', $days ); }
		}
		if ( $freq === 'MONTHLY' && ! empty( $custom['month']['number'] ) ) {
			$pos = array(
				'First'  => 1,
				'Second' => 2,
				'Third'  => 3,
				'Fourth' => 4,
				'Fifth'  => 5,
				'Last'   => -1,
			);
			if ( isset( $pos[ $custom['month']['number'] ] ) && isset( $iso[ (int) ( $custom['month']['day'] ?? 0 ) ] ) ) {
				$parts[] = 'BYDAY=' . $pos[ $custom['month']['number'] ] . $iso[ (int) $custom['month']['day'] ];
			} elseif ( is_numeric( $custom['month']['number'] ) ) {
				$parts[] = 'BYMONTHDAY=' . (int) $custom['month']['number']; }
		}
		$end = $rule['end-type'] ?? 'Never';
		if ( $end === 'After' && ! empty( $rule['end-count'] ) ) {
			$parts[] = 'COUNT=' . max( 1, (int) $rule['end-count'] );
		} elseif ( $end === 'On' && preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) ( $rule['end'] ?? '' ) ) ) {
			$parts[] = 'UNTIL=' . str_replace( '-', '', substr( $rule['end'], 0, 10 ) ); }
		$ex   = array();
		$note = null;
		foreach ( (array) ( $legacy['exclusions'] ?? array() ) as $x ) {
			$d = $x['custom']['date']['date'] ?? '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) $d ) ) {
				$ex[] = substr( $d, 0, 10 );
			} else {
				$note = __( 'some exclusions were rules rather than dates; those were not carried over.', 'beacon-events' ); }
		}
		if ( count( $legacy['rules'] ) > 1 ) {
			$note = __( 'had more than one recurrence rule; only the first was carried over.', 'beacon-events' ); }
		return array( implode( ';', $parts ), $ex, $note );
	}

	/* ---------------- content, venues, organizers, categories ---------------- */

	/** Drop TEC's own blocks and shortcodes from the body; they render nothing once TEC is gone. */
	public static function clean_content( string $c ): string {
		if ( has_blocks( $c ) ) {
			$keep = array();
			foreach ( parse_blocks( $c ) as $b ) {
				if ( ! empty( $b['blockName'] ) && strpos( $b['blockName'], 'tribe/' ) === 0 ) {
					continue; }
				$keep[] = $b;
			}
			$c = serialize_blocks( $keep );
		}
		$c = (string) preg_replace( '/\[\/?tribe[_-][^\]]*\]/i', '', $c );
		return trim( $c );
	}

	private static function venue_term( int $vid, array &$state ): int {
		$v = get_post( $vid );
		if ( ! $v || $v->post_type !== 'tribe_venue' || trim( $v->post_title ) === '' ) {
			return 0; }
		$name = trim( $v->post_title );
		$term = get_term_by( 'name', $name, 'beacon_venue' );
		if ( $term ) {
			$term_id = (int) $term->term_id;
		} else {
			$r = wp_insert_term( $name, 'beacon_venue' );
			if ( is_wp_error( $r ) ) {
				$state['errors'][] = 'venue "' . $name . '": ' . $r->get_error_message();
				return 0;
			}
			$term_id = (int) $r['term_id'];
			++$state['venues'];
		}
		$g     = fn( string $k ) => trim( (string) get_post_meta( $vid, $k, true ) );
		$state_ = $g( '_VenueState' ) ?: $g( '_VenueProvince' );
		$addr  = implode( ', ', array_filter( array( $g( '_VenueAddress' ), $g( '_VenueCity' ), trim( $state_ . ' ' . $g( '_VenueZip' ) ), $g( '_VenueCountry' ) ) ) );
		if ( $addr && ! get_term_meta( $term_id, 'beacon_address', true ) ) {
			update_term_meta( $term_id, 'beacon_address', sanitize_text_field( $addr ) ); }
		update_term_meta( $term_id, '_beacon_tec_id', $vid );
		return $term_id;
	}

	private static function organizer_term( int $oid, array &$state ): int {
		$o = get_post( $oid );
		if ( ! $o || $o->post_type !== 'tribe_organizer' || trim( $o->post_title ) === '' ) {
			return 0; }
		$name = trim( $o->post_title );
		$term = get_term_by( 'name', $name, 'beacon_organizer' );
		if ( $term ) {
			$term_id = (int) $term->term_id;
		} else {
			$r = wp_insert_term( $name, 'beacon_organizer' );
			if ( is_wp_error( $r ) ) {
				$state['errors'][] = 'organizer "' . $name . '": ' . $r->get_error_message();
				return 0;
			}
			$term_id = (int) $r['term_id'];
			++$state['organizers'];
		}
		update_term_meta( $term_id, '_beacon_tec_id', $oid );
		return $term_id;
	}

	/** tribe_events_cat term → beacon_category term, parents first. */
	private static function category_term( int $tec_term, array &$state, int $depth = 0 ): int {
		global $wpdb;
		static $cache = array();
		if ( isset( $cache[ $tec_term ] ) ) {
			return $cache[ $tec_term ]; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the source taxonomy may be unregistered, so the API cannot read it
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT t.name, t.slug, tt.parent, tt.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'tribe_events_cat' AND t.term_id = %d", $tec_term ), ARRAY_A );
		if ( ! $row ) {
			return 0; }
		$parent   = ( (int) $row['parent'] && $depth < 10 ) ? self::category_term( (int) $row['parent'], $state, $depth + 1 ) : 0;
		$existing = term_exists( $row['name'], 'beacon_category', $parent ?: null );
		if ( $existing ) {
			$id = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
		} else {
			$r = wp_insert_term(
				$row['name'],
				'beacon_category',
				array(
					'parent'      => $parent,
					'description' => (string) $row['description'],
				)
			);
			if ( is_wp_error( $r ) ) {
				$state['errors'][] = 'category "' . $row['name'] . '": ' . $r->get_error_message();
				return 0;
			}
			$id = (int) $r['term_id'];
			++$state['categories'];
		}
		update_term_meta( $id, '_beacon_tec_slug', (string) $row['slug'] );
		$cache[ $tec_term ] = $id;
		return $id;
	}

	/* ---------------- old links ---------------- */

	/**
	 * Event, venue and organizer links already match (/event/, /venue/, /organizer/). Category archives and TEC's
	 * view URLs (/events/month/ …) do not; send those to ours once they 404, so bookmarks and search results survive.
	 */
	public static function legacy_redirects(): void {
		if ( ! is_404() || class_exists( 'Tribe__Events__Main' ) ) {
			return; }
		$path = trim( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- path only, matched against fixed patterns below
		if ( preg_match( '#^events/category/([^/]+)#', $path, $m ) ) {
			$term = get_term_by( 'slug', sanitize_title( $m[1] ), 'beacon_category' );
			if ( ! $term ) {
				$found = get_terms(
					array(
						'taxonomy'   => 'beacon_category',
						'hide_empty' => false,
						'meta_key'   => '_beacon_tec_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only on a 404 of an old category URL
						'meta_value' => sanitize_title( $m[1] ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'number'     => 1,
					)
				);
				$term  = is_array( $found ) && $found ? $found[0] : null;
			}
			if ( $term && ! is_wp_error( $term ) ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					wp_safe_redirect( $link, 301 );
					exit;
				}
			}
		} elseif ( preg_match( '#^events/(month|list|today|day|week|photo|map|upcoming|past)(/|$)#', $path ) ) {
			$archive = get_post_type_archive_link( Events::CPT );
			if ( $archive ) {
				wp_safe_redirect( $archive, 301 );
				exit;
			}
		}
	}
}
