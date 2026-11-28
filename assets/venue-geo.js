( function () {
	'use strict';
	var t = window.beaconGeo || {};
	var btn = document.getElementById( 'beacon_geo_find' );
	if ( ! btn ) { return; }
	var addr = document.getElementById( 'beacon_address' ), lat = document.getElementById( 'beacon_lat' ), lng = document.getElementById( 'beacon_lng' ), out = document.getElementById( 'beacon_geo_status' );
	function say( text ) { out.textContent = text; }
	// Nothing runs on page load or on save: the one request to OpenStreetMap's Nominatim happens on this click.
	btn.addEventListener( 'click', function () {
		var q = addr.value.trim();
		if ( ! q ) { say( t.noAddress || '' ); return; }
		say( t.looking || '' );
		btn.disabled = true;
		fetch( 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=' + encodeURIComponent( q ), { headers: { Accept: 'application/json' } } )
			.then( function ( r ) { if ( ! r.ok ) { throw new Error( 'http' ); } return r.json(); } )
			.then( function ( list ) {
				if ( ! list || ! list.length ) { say( t.notFound || '' ); return; }
				lat.value = String( parseFloat( list[ 0 ].lat ) );
				lng.value = String( parseFloat( list[ 0 ].lon ) );
				say( ( t.found || 'Found: %s' ).replace( '%s', list[ 0 ].display_name || '' ) );
			} )
			.catch( function () { say( t.notFound || '' ); } )
			.then( function () { btn.disabled = false; } );
	} );
}() );
