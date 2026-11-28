( function () {
	'use strict';
	var cfg = window.beaconMap || {};
	if ( ! window.L ) { return; }
	var L = window.L;
	if ( cfg.images ) { L.Icon.Default.imagePath = cfg.images; } // the bundled marker images, not a guess from the stylesheet's URL
	function build( el ) {
		var data;
		try { data = JSON.parse( el.getAttribute( 'data-beacon-map' ) || '[]' ); } catch ( e ) { return; }
		if ( ! data.length || el.getAttribute( 'data-beacon-ready' ) ) { return; }
		el.setAttribute( 'data-beacon-ready', '1' );
		var map = L.map( el, { scrollWheelZoom: false } ), points = [];
		L.tileLayer( cfg.tiles || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: cfg.attr || '', maxZoom: cfg.maxZoom || 19 } ).addTo( map );
		data.forEach( function ( m ) {
			var p = [ m.lat, m.lng ];
			points.push( p );
			L.marker( p, { title: m.title, alt: m.title } ).addTo( map ).bindPopup( m.html ); // m.html is escaped on the server
		} );
		if ( points.length === 1 ) {
			map.setView( points[ 0 ], 14 );
		} else {
			map.fitBounds( points, { padding: [ 30, 30 ] } );
		}
	}
	Array.prototype.forEach.call( document.querySelectorAll( '.beacon-map[data-beacon-map]' ), build );
}() );
