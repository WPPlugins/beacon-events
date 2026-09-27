<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * ICS / Google Calendar import with scheduled sync and a visible drift log, plus iCal export.
 * The leader's most-repeated sync complaint is "it went out of sync silently" — so every sync writes what it did.
 * Google: paste the calendar's public ICS address (Settings → Integrate calendar → "Public address in iCal format").
 */
final class Ics {
	const OPT_FEEDS = 'beacon_feeds';       // array of ['url'=>..., 'category'=>slug]
	const OPT_LOG   = 'beacon_sync_log';    // last 30 sync entries
	const CRON      = 'beacon_sync_feeds';

	public static function init(): void {
		add_action( self::CRON, array( __CLASS__, 'sync_all' ) );
		add_action(
			'init',
			function () {
				if ( ! wp_next_scheduled( self::CRON ) ) {
					wp_schedule_event( time() + 300, 'hourly', self::CRON );
				} }
		);
		// Before redirect_canonical (priority 10): a ?beacon_category=slug feed URL must not be bounced to the pretty term URL.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_export' ), 1 );
	}

	/* ---------------- parsing ---------------- */

	/** Unfold RFC 5545 line continuations and split into VEVENT arrays of [PROP => [params, value]]. */
	public static function parse( string $ics ): array {
		$ics    = preg_replace( "/\r\n[ \t]|\n[ \t]/", '', str_replace( "\r\n", "\n", $ics ) );
		$events = array();
		$cur    = null;
		$cal_tz = null;
		foreach ( explode( "\n", $ics ) as $line ) {
			$line = rtrim( $line );
			if ( $line === 'BEGIN:VEVENT' ) {
				$cur = array();
				continue; }
			if ( $line === 'END:VEVENT' ) {
				if ( $cur !== null ) {
					$events[] = $cur;
				} $cur = null;
				continue; }
			if ( strpos( $line, ':' ) === false ) {
				continue; }
			[ $left, $value ] = explode( ':', $line, 2 );
			$parts            = explode( ';', $left );
			$prop             = strtoupper( array_shift( $parts ) );
			$params           = array();
			foreach ( $parts as $p ) {
				if ( strpos( $p, '=' ) !== false ) {
					[ $k, $v ]                  = explode( '=', $p, 2 );
					$params[ strtoupper( $k ) ] = trim( $v, '"' ); }
			}
			if ( $cur === null ) {
				if ( $prop === 'X-WR-TIMEZONE' ) {
					$cal_tz = $value;
				} continue; }
			$cur[ $prop ] = array(
				'params' => $params,
				'value'  => $value,
			);
		}
		return array(
			'tz'     => $cal_tz,
			'events' => $events,
		);
	}

	/** DTSTART/DTEND → [Y-m-d H:i local, tz name, all_day]. */
	private static function dt( array $p, ?string $cal_tz ): ?array {
		$v  = $p['value'];
		$tz = $p['params']['TZID'] ?? null;
		if ( ( $p['params']['VALUE'] ?? '' ) === 'DATE' || preg_match( '/^\d{8}$/', $v ) ) {
			return array( substr( $v, 0, 4 ) . '-' . substr( $v, 4, 2 ) . '-' . substr( $v, 6, 2 ) . ' 00:00', $tz ?: ( $cal_tz ?: wp_timezone_string() ), true ); }
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z?)$/', $v, $m ) ) {
			return null; }
		$local = "$m[1]-$m[2]-$m[3] $m[4]:$m[5]";
		if ( $m[7] === 'Z' ) {   // UTC → convert to the site's timezone for storage
			$d    = new \DateTimeImmutable( $local, new \DateTimeZone( 'UTC' ) );
			$site = wp_timezone_string();
			return array( $d->setTimezone( new \DateTimeZone( $site ) )->format( 'Y-m-d H:i' ), $site, false );
		}
		return array( $local, $tz ?: ( $cal_tz ?: wp_timezone_string() ), false );
	}

	/* ---------------- sync ---------------- */

	public static function feeds(): array {
		$f = get_option( self::OPT_FEEDS, array() );
		return is_array( $f ) ? $f : array(); }

	public static function sync_all(): void {
		foreach ( self::feeds() as $i => $f ) {
			self::sync_feed( $i, $f ); } }

	/** Upsert by UID; events that vanished from the feed are set to draft (never silently deleted) and logged. */
	public static function sync_feed( int $index, array $feed ): array {
		$url   = esc_url_raw( $feed['url'] ?? '' );
		$entry = array(
			'time'    => current_time( 'mysql' ),
			'url'     => $url,
			'created' => 0,
			'updated' => 0,
			'removed' => 0,
			'errors'  => array(),
		);
		if ( ! $url ) {
			$entry['errors'][] = 'empty url';
			return self::log( $entry ); }
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 20,
				'user-agent' => 'Beacon Events/' . BEACON_VERSION,
			)
		);
		if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
			$entry['errors'][] = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res );
			return self::log( $entry ); }
		$parsed = self::parse( wp_remote_retrieve_body( $res ) );
		$seen   = array();
		foreach ( $parsed['events'] as $ev ) {
			$uid = $ev['UID']['value'] ?? '';
			if ( ! $uid || empty( $ev['DTSTART'] ) ) {
				continue; }
			$start = self::dt( $ev['DTSTART'], $parsed['tz'] );
			if ( ! $start ) {
				continue; }
			$end = ! empty( $ev['DTEND'] ) ? self::dt( $ev['DTEND'], $parsed['tz'] ) : null;
			if ( $start[2] && $end ) {
				$end[0] = ( new \DateTimeImmutable( $end[0] ) )->modify( '-1 day' )->format( 'Y-m-d 23:59' ); }   // ICS all-day DTEND is exclusive
			$title = self::unescape( $ev['SUMMARY']['value'] ?? __( '(untitled)', 'beacon-events' ) );
			$desc  = self::unescape( $ev['DESCRIPTION']['value'] ?? '' );
			$rrule = $ev['RRULE']['value'] ?? '';
			$ex    = array();
			foreach ( $ev as $k => $p ) {
				if ( strpos( $k, 'EXDATE' ) === 0 ) {
					foreach ( explode( ',', $p['value'] ) as $x ) {
						if ( preg_match( '/^(\d{4})(\d{2})(\d{2})/', $x, $m ) ) {
									$ex[] = "$m[1]-$m[2]-$m[3]"; }
					}
				}
			}
			$seen[ $uid ] = true;
			// phpcs:disable WordPress.DB.SlowDBQuery -- UID lookup; feeds are small and this runs hourly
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
				'post_type'    => Events::CPT,
				'post_status'  => 'publish',
				'post_title'   => wp_strip_all_tags( $title ),
				'post_content' => wp_kses_post( nl2br( $desc ) ),
			);
			if ( $existing ) {
				$data['ID'] = (int) $existing[0];
				$id         = wp_update_post( $data, true );
				++$entry['updated'];
			} else {
				$id = wp_insert_post( $data, true );
				++$entry['created']; }
			if ( is_wp_error( $id ) ) {
				$entry['errors'][] = $id->get_error_message();
				continue; }
			update_post_meta( $id, '_beacon_uid', $uid );
			update_post_meta( $id, '_beacon_feed', $index );
			update_post_meta( $id, Events::META['start'], $start[0] );
			update_post_meta( $id, Events::META['end'], $end ? $end[0] : '' );
			update_post_meta( $id, Events::META['tz'], in_array( $start[1], timezone_identifiers_list(), true ) ? $start[1] : wp_timezone_string() );
			update_post_meta( $id, Events::META['all_day'], $start[2] ? '1' : '0' );
			update_post_meta( $id, Events::META['rrule'], $rrule );
			update_post_meta( $id, Events::META['exdates'], implode( ',', $ex ) );
			if ( ! empty( $ev['LOCATION']['value'] ) ) {
				// "Community Hall, 410 Oak St, Springfield" → venue "Community Hall" with the rest as its address.
				$parts = array_map( 'trim', explode( ',', self::unescape( $ev['LOCATION']['value'] ), 2 ) );
				$set   = wp_set_object_terms( $id, $parts[0], 'beacon_venue' );
				if ( ! empty( $parts[1] ) && is_array( $set ) && $set && ! get_term_meta( (int) $set[0], 'beacon_address', true ) ) {
					update_term_meta( (int) $set[0], 'beacon_address', sanitize_text_field( $parts[1] ) ); }
			}
			if ( ! empty( $feed['category'] ) ) {
				wp_set_object_terms( $id, sanitize_title( $feed['category'] ), 'beacon_category' ); }
			Events::materialize( $id );
		}
		// vanished from feed → draft + log (a silent delete is exactly the complaint we are here to fix)
		// phpcs:disable WordPress.DB.SlowDBQuery -- per-feed lookup; hourly
		$mine = get_posts(
			array(
				'post_type'      => Events::CPT,
				'post_status'    => 'publish',
				'meta_key'       => '_beacon_feed',
				'meta_value'     => $index,
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		// phpcs:enable
		foreach ( $mine as $pid ) {
			if ( ! isset( $seen[ get_post_meta( $pid, '_beacon_uid', true ) ] ) ) {
				wp_update_post(
					array(
						'ID'          => $pid,
						'post_status' => 'draft',
					)
				);
				++$entry['removed']; }
		}
		return self::log( $entry );
	}

	private static function unescape( string $s ): string {
		return str_replace( array( '\\n', '\\N', '\\,', '\\;', '\\\\' ), array( "\n", "\n", ',', ';', '\\' ), $s ); }

	private static function log( array $entry ): array {
		$log = get_option( self::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array(); }
		array_unshift( $log, $entry );
		update_option( self::OPT_LOG, array_slice( $log, 0, 30 ), false );
		return $entry;
	}

	/* ---------------- export ---------------- */

	/** ?beacon_ical=all → next 12 months of occurrences; ?beacon_ical=<id> → that event's occurrences. */
	public static function maybe_export(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only export; no state changes.
		if ( ! isset( $_GET['beacon_ical'] ) ) {
			return; }
		$which = sanitize_text_field( wp_unslash( $_GET['beacon_ical'] ) );
		// phpcs:enable
		$now  = gmdate( 'Y-m-d H:i:s' );
		$rows = Events::upcoming( $now, gmdate( 'Y-m-d H:i:s', strtotime( '+12 months' ) ), 1000 );
		$rows = array_values( array_filter( $rows, fn( $r ) => ( $r['status'] ?? 'scheduled' ) !== 'cancelled' ) );   // a cancelled date should leave the subscriber's calendar
		if ( $which !== 'all' ) {
			$rows = array_values( array_filter( $rows, fn( $r ) => (int) $r['event_id'] === (int) $which ) ); }
		// ?beacon_category=slug (or beacon_venue / beacon_organizer): one term's feed, as linked from its page.
		foreach ( Views::TAX_ATTR as $tax => $attr ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only export
			$slug = isset( $_GET[ 'beacon_' . $attr ] ) ? sanitize_title( wp_unslash( $_GET[ 'beacon_' . $attr ] ) ) : '';
			// phpcs:enable
			if ( $slug ) {
				$rows = array_values( array_filter( $rows, fn( $r ) => has_term( $slug, $tax, (int) $r['event_id'] ) ) ); }
		}
		// RFC 5545 §3.3.11: normalise every line break to \n and escape it. A bare CR would otherwise
		// end the content line, letting a site name or venue inject arbitrary ICS properties.
		$esc = static function ( $s ) {
			$s = preg_replace( '/\r\n|\r/', "\n", (string) $s );
			$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s );
			return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', '\\n' ), $s );
		};
		$out = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Beacon Events//EN\r\nCALSCALE:GREGORIAN\r\nX-WR-CALNAME:" . $esc( get_bloginfo( 'name' ) ) . "\r\n";
		foreach ( $rows as $r ) {
			$id   = (int) $r['event_id'];
			$fmt  = fn( $u ) => gmdate( 'Ymd\THis\Z', strtotime( $u . ' UTC' ) );
			$out .= "BEGIN:VEVENT\r\nUID:beacon-$id-" . gmdate( 'Ymd', strtotime( $r['start_utc'] . ' UTC' ) ) . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) . "\r\nDTSTAMP:" . gmdate( 'Ymd\THis\Z' ) . "\r\n";
			$out .= (int) $r['all_day'] ? 'DTSTART;VALUE=DATE:' . gmdate( 'Ymd', strtotime( $r['start_utc'] . ' UTC' ) ) . "\r\n" : 'DTSTART:' . $fmt( $r['start_utc'] ) . "\r\nDTEND:" . $fmt( $r['end_utc'] ) . "\r\n";
			$loc  = Views::location( $id );
			$join = get_post_meta( $id, Events::META['online'], true ) === '1' ? (string) get_post_meta( $id, Events::META['online_url'], true ) : '';
			$out .= 'SUMMARY:' . $esc( $r['post_title'] ) . "\r\n" . ( $loc ? 'LOCATION:' . $esc( $loc ) . "\r\n" : '' ) . ( $join ? 'DESCRIPTION:' . $esc( __( 'Join online:', 'beacon-events' ) . ' ' . $join ) . "\r\n" : '' ) . 'URL:' . esc_url_raw( get_permalink( $id ) ) . "\r\nEND:VEVENT\r\n";
		}
		$out .= "END:VCALENDAR\r\n";
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="events.ics"' );
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput -- ICS payload, escaped above
		exit;
	}
}
