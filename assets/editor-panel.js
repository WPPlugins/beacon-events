/* The "When" panel in the block editor sidebar — where a user actually looks. Uses the registered post meta over REST.
   The classic meta box remains as the fallback for the classic editor. No build step: vanilla wp.* globals. */
( function ( wp ) {
	var el = wp.element.createElement, F = wp.element.Fragment, __ = wp.i18n.__;
	var useSelect = wp.data.useSelect, useDispatch = wp.data.useDispatch;
	var useState = wp.element.useState, useEffect = wp.element.useEffect, apiFetch = wp.apiFetch;
	var Panel = wp.editPost.PluginDocumentSettingPanel, TextControl = wp.components.TextControl, SelectControl = wp.components.SelectControl, ToggleControl = wp.components.ToggleControl, CheckboxControl = wp.components.CheckboxControl, Flex = wp.components.Flex, FlexItem = wp.components.FlexItem;
	var DAYS = [ [ 'SU', 'Sun' ], [ 'MO', 'Mon' ], [ 'TU', 'Tue' ], [ 'WE', 'Wed' ], [ 'TH', 'Thu' ], [ 'FR', 'Fri' ], [ 'SA', 'Sat' ] ];
	var NAMES = { SU: 'Sunday', MO: 'Monday', TU: 'Tuesday', WE: 'Wednesday', TH: 'Thursday', FR: 'Friday', SA: 'Saturday' };

	function parse( rrule ) {
		var r = { FREQ: '', INTERVAL: 1, BYDAY: [], COUNT: '', UNTIL: '' };
		( rrule || '' ).toUpperCase().split( ';' ).forEach( function ( p ) {
			var kv = p.split( '=' ); if ( kv.length < 2 ) return;
			if ( kv[ 0 ] === 'FREQ' ) r.FREQ = kv[ 1 ];
			if ( kv[ 0 ] === 'INTERVAL' ) r.INTERVAL = parseInt( kv[ 1 ], 10 ) || 1;
			if ( kv[ 0 ] === 'BYDAY' ) r.BYDAY = kv[ 1 ].split( ',' ).filter( Boolean );
			if ( kv[ 0 ] === 'COUNT' ) r.COUNT = kv[ 1 ];
			if ( kv[ 0 ] === 'UNTIL' ) r.UNTIL = kv[ 1 ].slice( 0, 4 ) + '-' + kv[ 1 ].slice( 4, 6 ) + '-' + kv[ 1 ].slice( 6, 8 );
		} );
		return r;
	}
	function build( r ) {
		if ( ! r.FREQ ) return '';
		var s = 'FREQ=' + r.FREQ + ';INTERVAL=' + ( r.INTERVAL || 1 );
		if ( r.FREQ === 'WEEKLY' && r.BYDAY.length ) s += ';BYDAY=' + r.BYDAY.filter( function ( d ) { return NAMES[ d ]; } ).join( ',' );
		if ( r.FREQ === 'MONTHLY' && r.BYPOS ) s += ';BYDAY=' + r.BYPOS;
		if ( r.COUNT ) s += ';COUNT=' + parseInt( r.COUNT, 10 ); else if ( r.UNTIL ) s += ';UNTIL=' + r.UNTIL.replace( /-/g, '' );
		return s;
	}
	function describe( r ) {
		if ( ! r.FREQ ) return __( 'Does not repeat', 'beacon-events' );
		var unit = { DAILY: 'day', WEEKLY: 'week', MONTHLY: 'month', YEARLY: 'year' }[ r.FREQ ];
		var s = r.INTERVAL === 1 ? 'Every ' + unit : 'Every ' + r.INTERVAL + ' ' + unit + 's';
		var days = r.FREQ === 'WEEKLY' ? r.BYDAY.map( function ( d ) { return NAMES[ d ]; } ).filter( Boolean ) : [];
		if ( r.FREQ === 'MONTHLY' && r.BYPOS ) { var m = /^(-?\d)([A-Z]{2})$/.exec( r.BYPOS ); if ( m ) days = [ ( { '1': 'first', '2': 'second', '3': 'third', '4': 'fourth', '5': 'fifth', '-1': 'last' }[ m[ 1 ] ] || m[ 1 ] ) + ' ' + ( NAMES[ m[ 2 ] ] || m[ 2 ] ) ]; }
		if ( days.length ) s += ' on ' + ( days.length > 1 ? days.slice( 0, -1 ).join( ', ' ) + ' and ' + days[ days.length - 1 ] : days[ 0 ] );
		if ( r.COUNT ) s += ', ' + r.COUNT + ' times';
		if ( r.UNTIL && ! r.COUNT ) s += ', until ' + r.UNTIL;
		return s;
	}

	// Chrome and Edge show a US date and time as "10/06/2026, 06:00 --" until AM or PM is picked, and until every part
	// is filled the field's value is empty: what you typed stays on screen but nothing reaches the post. A user lost the
	// dates of 20 events that way (0.18.0 and earlier). Say so under the field and hold Save until it's complete.
	function DateField( props ) {
		var st = useState( false ), bad = st[ 0 ], setBad = st[ 1 ];
		var ed = useDispatch( 'core/editor' ), key = 'beacon-date-' + props.name;
		useEffect( function () {
			if ( bad ) { ed.lockPostSaving( key ); } else { ed.unlockPostSaving( key ); }
			return function () { ed.unlockPostSaving( key ); };
		}, [ bad ] );
		var check = function ( e ) { setBad( !! ( e.target.validity && e.target.validity.badInput ) ); };
		return el( F, {},
			el( TextControl, { label: props.label, type: props.type || 'datetime-local', value: props.value, onChange: props.onChange, onInput: check, onKeyUp: check, onBlur: check } ), // no input event fires while the value stays empty, so check on every key too
			bad ? el( 'p', { className: 'beacon-date-warning', role: 'alert', style: { color: '#cc1818', margin: '-8px 0 12px', fontSize: '12px' } }, props.type === 'date' ? __( 'Not saved yet: fill in the whole date.', 'beacon-events' ) : __( 'Not saved yet: fill in every part of the date and time, including AM or PM if it shows.', 'beacon-events' ) ) : null
		);
	}

	function WhenPanel() {
		var meta = useSelect( function ( sel ) { return sel( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {}; }, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;
		var set = function ( k, v ) { var m = {}; m[ k ] = v; editPost( { meta: m } ); };
		var r = parse( meta._beacon_rrule ); var posMatch = /^-?\d[A-Z]{2}$/.exec( r.BYDAY[ 0 ] || '' ); r.BYPOS = posMatch ? posMatch[ 0 ] : '';
		var setRule = function ( patch ) { var n = Object.assign( {}, r, patch ); set( '_beacon_rrule', build( n ) ); };
		// The "On" text is kept locally while it is being typed: a half-typed "2T" is not a valid BYDAY, and re-deriving
		// the field from the saved rule on every keystroke wiped it (0.2.3 and earlier). Written through once valid or blank.
		var byposState = useState( r.BYPOS ), bypos = byposState[ 0 ], setBypos = byposState[ 1 ];
		useEffect( function () { setBypos( r.BYPOS ); }, [ r.BYPOS ] );
		// Upcoming dates of a recurring event, from the last save, so one date can be cancelled or moved.
		var postId = useSelect( function ( sel ) { return sel( 'core/editor' ).getCurrentPostId(); }, [] );
		var occState = useState( null ), occ = occState[ 0 ], setOcc = occState[ 1 ];
		var savedRule = useSelect( function ( sel ) { var p = sel( 'core/editor' ).getCurrentPostAttribute( 'meta' ) || {}; return p._beacon_rrule || ''; }, [] );
		useEffect( function () {
			if ( ! postId || ! savedRule || ! apiFetch ) { setOcc( null ); return; }
			apiFetch( { path: '/beacon/v1/occurrences?post=' + postId } ).then( setOcc ).catch( function () { setOcc( [] ); } );
		}, [ postId, savedRule ] );
		var ov = {};
		try { ov = JSON.parse( meta._beacon_overrides || '{}' ) || {}; } catch ( e ) { ov = {}; }
		var setOv = function ( ymd, value ) { var n = Object.assign( {}, ov ); if ( value ) { n[ ymd ] = value; } else { delete n[ ymd ]; } set( '_beacon_overrides', Object.keys( n ).length ? JSON.stringify( n ) : '' ); };
		var ovStatus = function ( ymd ) { var o = ov[ ymd ]; if ( ! o ) return 'scheduled'; return o.status === 'cancelled' ? 'cancelled' : ( o.start ? 'moved' : 'scheduled' ); };
		var dateRows = occ && occ.length ? el( 'div', { className: 'beacon-dates-panel', style: { marginTop: '12px' } },
			el( 'p', { style: { fontWeight: 600, margin: '0 0 4px' } }, __( 'Upcoming dates', 'beacon-events' ) ),
			el( 'p', { style: { color: '#50575e', margin: '0 0 8px', fontSize: '12px' } }, __( 'Cancel one date (it stays listed as cancelled) or move it. Dates reflect the last save.', 'beacon-events' ) ),
			occ.map( function ( o ) {
				var st = ovStatus( o.orig ), cur = ov[ o.orig ] || {};
				return el( 'div', { key: o.orig, style: { borderTop: '1px solid #dcdcde', padding: '6px 0' } },
					el( SelectControl, { label: o.orig === o.start.slice( 0, 10 ) ? o.label : o.orig, value: st, options: [ { label: __( 'As scheduled', 'beacon-events' ), value: 'scheduled' }, { label: __( 'Cancelled', 'beacon-events' ), value: 'cancelled' }, { label: __( 'Moved', 'beacon-events' ), value: 'moved' } ], onChange: function ( v ) {
						if ( v === 'cancelled' ) setOv( o.orig, { status: 'cancelled' } );
						else if ( v === 'moved' ) setOv( o.orig, { start: cur.start || o.start, end: cur.end || o.end } );
						else setOv( o.orig, null );
					} } ),
					st === 'moved' ? el( F, {},
						el( DateField, { name: 'ov-start-' + o.orig, label: __( 'New start', 'beacon-events' ), value: ( cur.start || o.start ).replace( ' ', 'T' ), onChange: function ( v ) { setOv( o.orig, { start: v.replace( 'T', ' ' ).slice( 0, 16 ), end: cur.end || o.end } ); } } ),
						el( DateField, { name: 'ov-end-' + o.orig, label: __( 'New end', 'beacon-events' ), value: ( cur.end || o.end ).replace( ' ', 'T' ), onChange: function ( v ) { setOv( o.orig, { start: cur.start || o.start, end: v.replace( 'T', ' ' ).slice( 0, 16 ) } ); } } )
					) : null
				);
			} )
		) : null;
		var toLocal = function ( s ) { return ( s || '' ).replace( ' ', 'T' ); }, fromLocal = function ( s ) { return ( s || '' ).replace( 'T', ' ' ).slice( 0, 16 ); };
		var plusHour = function ( s ) { var d = new Date( s.replace( ' ', 'T' ) ); if ( isNaN( d ) ) return ''; d.setHours( d.getHours() + 1 ); var p = function ( n ) { return ( n < 10 ? '0' : '' ) + n; }; return d.getFullYear() + '-' + p( d.getMonth() + 1 ) + '-' + p( d.getDate() ) + ' ' + p( d.getHours() ) + ':' + p( d.getMinutes() ); };
		var setStart = function ( v ) { var start = fromLocal( v ), m = { _beacon_start: start }; if ( start && ( ! meta._beacon_end || meta._beacon_end <= start ) ) m._beacon_end = plusHour( start ); editPost( { meta: m } ); };
		return el( Panel, { name: 'beacon-when', title: __( 'When', 'beacon-events' ), initialOpen: true },
			el( DateField, { name: 'start', label: __( 'Starts', 'beacon-events' ), value: toLocal( meta._beacon_start ), onChange: setStart } ),
			el( DateField, { name: 'end', label: __( 'Ends', 'beacon-events' ), value: toLocal( meta._beacon_end ), onChange: function ( v ) { set( '_beacon_end', fromLocal( v ) ); } } ),
			el( ToggleControl, { label: __( 'All day', 'beacon-events' ), checked: meta._beacon_all_day === '1', onChange: function ( v ) { set( '_beacon_all_day', v ? '1' : '0' ); } } ),
			el( ToggleControl, { label: __( 'Online event', 'beacon-events' ), checked: meta._beacon_online === '1', onChange: function ( v ) { set( '_beacon_online', v ? '1' : '0' ); } } ),
			meta._beacon_online === '1' ? el( TextControl, { label: __( 'Meeting link', 'beacon-events' ), type: 'url', value: meta._beacon_online_url || '', placeholder: 'https://zoom.us/j/…', onChange: function ( v ) { set( '_beacon_online_url', v ); } } ) : null,
			el( TextControl, { label: __( 'Tickets & info link', 'beacon-events' ), help: __( 'Optional: a button to your Eventbrite, Square or other page.', 'beacon-events' ), type: 'url', value: meta._beacon_link || '', placeholder: 'https://', onChange: function ( v ) { set( '_beacon_link', v ); } } ),
			meta._beacon_link ? el( TextControl, { label: __( 'Button text', 'beacon-events' ), value: meta._beacon_link_label || '', placeholder: __( 'Tickets & info', 'beacon-events' ), onChange: function ( v ) { set( '_beacon_link_label', v ); } } ) : null,
			el( SelectControl, { label: __( 'Repeats', 'beacon-events' ), value: r.FREQ, options: [ { label: __( 'Does not repeat', 'beacon-events' ), value: '' }, { label: __( 'Daily', 'beacon-events' ), value: 'DAILY' }, { label: __( 'Weekly', 'beacon-events' ), value: 'WEEKLY' }, { label: __( 'Monthly', 'beacon-events' ), value: 'MONTHLY' }, { label: __( 'Yearly', 'beacon-events' ), value: 'YEARLY' } ], onChange: function ( v ) { setRule( { FREQ: v } ); } } ),
			r.FREQ ? el( F, {},
				el( TextControl, { label: __( 'Every (interval)', 'beacon-events' ), type: 'number', min: 1, max: 52, value: r.INTERVAL, onChange: function ( v ) { setRule( { INTERVAL: parseInt( v, 10 ) || 1 } ); } } ),
				r.FREQ === 'WEEKLY' ? el( Flex, { wrap: true, gap: 2 }, DAYS.map( function ( d ) { return el( FlexItem, { key: d[ 0 ] }, el( CheckboxControl, { label: d[ 1 ], checked: r.BYDAY.indexOf( d[ 0 ] ) !== -1, onChange: function ( on ) { var b = r.BYDAY.filter( function ( x ) { return x !== d[ 0 ]; } ); if ( on ) b.push( d[ 0 ] ); setRule( { BYDAY: b } ); } } ) ); } ) ) : null,
				r.FREQ === 'MONTHLY' ? el( TextControl, { label: __( 'On (e.g. 2TU = second Tuesday, -1FR = last Friday; blank = same day each month)', 'beacon-events' ), value: bypos, onChange: function ( v ) { var u = v.toUpperCase().trim(); setBypos( u ); if ( u === '' || /^-?\d[A-Z]{2}$/.test( u ) ) setRule( { BYPOS: u } ); } } ) : null,
				el( TextControl, { label: __( 'Ends after (times)', 'beacon-events' ), type: 'number', min: 1, value: r.COUNT, onChange: function ( v ) { setRule( { COUNT: v } ); } } ),
				el( DateField, { name: 'until', type: 'date', label: __( 'Or ends on', 'beacon-events' ), value: r.UNTIL, onChange: function ( v ) { setRule( { UNTIL: v, COUNT: '' } ); } } ),
				el( TextControl, { label: __( 'Skip these dates (comma-separated)', 'beacon-events' ), value: meta._beacon_exdates || '', onChange: function ( v ) { set( '_beacon_exdates', v ); } } )
			) : null,
			r.FREQ ? el( 'p', { style: { color: '#50575e', marginTop: '8px' } }, describe( r ) ) : null,
			dateRows
		);
	}
	wp.plugins.registerPlugin( 'beacon-when', { render: WhenPanel, icon: 'calendar-alt' } );
	// Without Pro: a collapsed panel where Pro's own ticket settings would sit. Closed by default, no notice anywhere.
	var cfg = window.beaconPanel || {};
	if ( ! cfg.pro && cfg.proUrl ) {
		wp.plugins.registerPlugin( 'beacon-tickets-info', {
			icon: 'tickets-alt',
			render: function () {
				return el( Panel, { name: 'beacon-tickets-info', title: __( 'Tickets & RSVP', 'beacon-events' ), initialOpen: false },
					el( 'p', { style: { margin: '0 0 8px' } }, __( 'Let people sign up for this event or buy tickets with Beacon Events Pro. Payments go through your own Stripe account or WooCommerce, with no per-ticket fee on top. Try it free for 14 days, no card needed.', 'beacon-events' ) ),
					el( 'a', { href: cfg.proUrl }, __( 'See what Pro adds', 'beacon-events' ) )
				);
			}
		} );
	}
	// Open the panel by default the first time; after that, respect whatever the user leaves it as.
	try {
		var sel = wp.data.select( 'core/edit-post' ), disp = wp.data.dispatch( 'core/edit-post' ), key = 'beacon-when/beacon-when';
		if ( sel && disp && ! sel.isEditorPanelOpened( key ) && ! window.localStorage.getItem( 'beacon-when-seen' ) ) { disp.toggleEditorPanelOpened( key ); window.localStorage.setItem( 'beacon-when-seen', '1' ); }
	} catch ( e ) {}
} )( window.wp );
