<?php
namespace Beacon;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Eventbrite sync. The organizer's events are read through Eventbrite's API with their private token and written out as
 * an ICS string, which Ics::sync_feed() consumes like any other feed: same upsert by UID, same log, same "vanished →
 * draft, never deleted" safety.
 */
final class Eventbrite {
	const OPT   = 'beacon_eventbrite';   // array( 'token' => '', 'category' => '' )
	const INDEX = -1;                    // the pseudo feed index kept in _beacon_feed (ICS feeds are 0..n)
	const API   = 'https://www.eventbriteapi.com/v3';

	/** The saved settings merged over the defaults. */
	public static function settings(): array {
		$s = get_option( self::OPT, array() );
		return array_merge(
			array(
				'token'    => '',
				'category' => '',
			),
			is_array( $s ) ? $s : array()
		);
	}

	/** One API call: the decoded answer, or a WP_Error that never contains the token. */
	private static function get( string $path, string $token ) {
		$res = wp_remote_get(
			self::API . $path,
			array(
				'timeout'    => 20,
				'headers'    => array( 'Authorization' => 'Bearer ' . $token ),
				'user-agent' => 'Beacon Events/' . BEACON_VERSION,
			)
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'beacon_eventbrite', __( 'Eventbrite could not be reached; the next sync will try again.', 'beacon-events' ) ); }
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code ) {
			return new \WP_Error( 'beacon_eventbrite', __( 'Eventbrite did not accept the private token. Copy it again from Eventbrite (Account settings → Developer links → API keys).', 'beacon-events' ) ); }
		if ( 429 === $code ) {
			return new \WP_Error( 'beacon_eventbrite', __( 'Eventbrite says the hourly limit was reached; the next sync will try again.', 'beacon-events' ) ); }
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return new \WP_Error( 'beacon_eventbrite', 'Eventbrite: HTTP ' . $code ); }
		return $data;
	}

	/** Every live and current-or-future event of every organization the token can see, as an ICS calendar (or a WP_Error). */
	public static function calendar( string $token ) {
		$orgs = array();
		$cont = '';
		for ( $n = 0; $n < 20; $n++ ) {
			$data = self::get( '/users/me/organizations/' . ( '' !== $cont ? '?continuation=' . rawurlencode( $cont ) : '' ), $token );
			if ( is_wp_error( $data ) ) {
				return $data; }
			foreach ( (array) ( $data['organizations'] ?? array() ) as $o ) {
				if ( ! empty( $o['id'] ) ) {
					$orgs[] = rawurlencode( (string) $o['id'] ); }
			}
			$cont = ! empty( $data['pagination']['has_more_items'] ) ? (string) ( $data['pagination']['continuation'] ?? '' ) : '';
			if ( '' === $cont ) {
				break; }
		}
		$status = rawurlencode( (string) apply_filters( 'beacon_eventbrite_status', 'live,started' ) );
		$events = array();
		foreach ( $orgs as $org ) {
			$cont = '';
			for ( $page = 0; $page < 20; $page++ ) {
				$path = '/organizations/' . $org . '/events/?status=' . $status . '&time_filter=current_future&expand=venue,logo&page_size=50' . ( '' !== $cont ? '&continuation=' . rawurlencode( $cont ) : '' );
				$data = self::get( $path, $token );
				if ( is_wp_error( $data ) ) {
					return $data; }
				foreach ( (array) ( $data['events'] ?? array() ) as $e ) {
					$events[] = (array) $e; }
				$cont = ! empty( $data['pagination']['has_more_items'] ) ? (string) ( $data['pagination']['continuation'] ?? '' ) : '';
				if ( '' === $cont ) {
					break; }
			}
		}
		$out = array( 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Beacon Events//Eventbrite//EN' );
		foreach ( $events as $e ) {
			$id = (string) ( $e['id'] ?? '' );
			$sl = (string) ( $e['start']['local'] ?? '' );
			$st = (string) ( $e['start']['timezone'] ?? '' );
			if ( '' === $id || '' === $sl || '' === $st ) {
				continue; }
			$el  = (string) ( $e['end']['local'] ?? '' );
			$et  = (string) ( $e['end']['timezone'] ?? '' );
			$desc = (string) ( $e['description']['html'] ?? '' );
			if ( '' === trim( $desc ) ) {
				$desc = (string) ( $e['summary'] ?? '' ); }
			$online = ! empty( $e['online_event'] );
			$venue  = (array) ( $e['venue'] ?? array() );
			$vname  = (string) ( $venue['name'] ?? '' );
			$addr   = (string) ( $venue['address']['localized_address_display'] ?? '' );
			$logo   = (array) ( $e['logo'] ?? array() );
			$image  = (string) ( $logo['original']['url'] ?? ( $logo['url'] ?? '' ) );
			$out[]  = 'BEGIN:VEVENT';
			$out[]  = 'UID:eventbrite-' . $id;
			$out[]  = 'DTSTART;TZID=' . $st . ':' . self::stamp( $sl );
			if ( '' !== $el ) {
				$out[] = 'DTEND;TZID=' . ( '' !== $et ? $et : $st ) . ':' . self::stamp( $el ); }
			$out[] = 'SUMMARY:' . self::esc( (string) ( $e['name']['text'] ?? '' ) );
			$out[] = 'DESCRIPTION:' . self::esc( $desc );
			if ( ! $online && '' !== $vname ) {
				$out[] = 'LOCATION:' . self::esc( '' !== $addr ? $vname . ', ' . $addr : $vname ); }
			if ( ! empty( $e['url'] ) ) {
				$out[] = 'URL:' . self::esc( (string) $e['url'] ); }
			if ( $online ) {
				$out[] = 'X-BEACON-ONLINE:1'; }
			if ( preg_match( '#^https?://#i', $image ) ) {
				$out[] = 'X-BEACON-IMAGE:' . self::esc( $image ); }
			if ( 'canceled' === ( $e['status'] ?? '' ) ) {
				$out[] = 'STATUS:CANCELLED'; }
			$out[] = 'END:VEVENT';
		}
		$out[] = 'END:VCALENDAR';
		return implode( "\r\n", $out ) . "\r\n";
	}

	/** 2026-12-11T18:30:00 → 20261211T183000 */
	private static function stamp( string $local ): string {
		return str_replace( array( '-', ':' ), '', $local ); }

	/** ICS text escaping. */
	private static function esc( string $s ): string {
		$s = preg_replace( '/\r\n|\r|\n/', "\n", $s );
		return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\;', '\\,', '\\n' ), $s );
	}
}
