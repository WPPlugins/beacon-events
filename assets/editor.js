( function ( wp ) {
	var el = wp.element.createElement, __ = wp.i18n.__, useBlockProps = wp.blockEditor.useBlockProps, InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody, SelectControl = wp.components.SelectControl, RangeControl = wp.components.RangeControl, TextControl = wp.components.TextControl;
	wp.blocks.registerBlockType( 'beacon/events', {
		title: __( 'Events', 'beacon-events' ), icon: 'calendar-alt', category: 'widgets', description: __( 'Upcoming events as a list or a month grid.', 'beacon-events' ),
		edit: function ( props ) {
			var a = props.attributes, set = props.setAttributes;
			return el( wp.element.Fragment, {},
				el( InspectorControls, {}, el( PanelBody, { title: __( 'Events', 'beacon-events' ) },
					el( SelectControl, { label: __( 'View', 'beacon-events' ), value: a.view, options: [ { label: __( 'List', 'beacon-events' ), value: 'list' }, { label: __( 'Month', 'beacon-events' ), value: 'month' } ], onChange: function ( v ) { set( { view: v } ); } } ),
					el( RangeControl, { label: __( 'Days ahead (list)', 'beacon-events' ), value: a.days, min: 7, max: 365, onChange: function ( v ) { set( { days: v } ); } } ),
					el( RangeControl, { label: __( 'Max events (list)', 'beacon-events' ), value: a.limit, min: 1, max: 100, onChange: function ( v ) { set( { limit: v } ); } } ),
					el( TextControl, { label: __( 'Category slugs, comma-separated (optional)', 'beacon-events' ), value: a.category, onChange: function ( v ) { set( { category: v } ); } } ),
					el( TextControl, { label: __( 'Venue slugs, comma-separated (optional)', 'beacon-events' ), value: a.venue, onChange: function ( v ) { set( { venue: v } ); } } ),
					el( TextControl, { label: __( 'Organizer slugs, comma-separated (optional)', 'beacon-events' ), value: a.organizer, onChange: function ( v ) { set( { organizer: v } ); } } ) ) ),
				el( 'div', useBlockProps(), el( wp.serverSideRender, { block: 'beacon/events', attributes: a } ) ) );
		},
		save: function () { return null; }
	} );
	wp.blocks.registerBlockType( 'beacon/term-details', {
		title: __( 'Venue / category details', 'beacon-events' ), icon: 'location', category: 'widgets', description: __( 'On a venue, organizer or category page: address and map link, description, subscribe link. Empty elsewhere.', 'beacon-events' ),
		edit: function () { return el( 'div', useBlockProps(), el( 'p', { style: { opacity: .7 } }, __( 'Venue / category details (shown on venue, organizer and category pages)', 'beacon-events' ) ) ); },
		save: function () { return null; }
	} );
} )( window.wp );
