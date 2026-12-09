/**
 * Support Captain blocks in the editor: server-side preview with a few settings.
 * Plain JavaScript without a build step (wp.element.createElement).
 */
( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var RangeControl = wp.components.RangeControl;
	var ToggleControl = wp.components.ToggleControl;
	var TextControl = wp.components.TextControl;
	var Disabled = wp.components.Disabled;
	var ServerSideRender = wp.serverSideRender;

	function preview( name, attributes ) {
		return el( Disabled, null, el( ServerSideRender, { block: name, attributes: attributes } ) );
	}

	wp.blocks.registerBlockType( 'support-captain/kb', {
		edit: function ( props ) {
			var a = props.attributes;
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Settings', 'support-captain' ) },
						el( ToggleControl, {
							label: __( 'Show search box', 'support-captain' ),
							checked: a.showSearch,
							onChange: function ( v ) {
								props.setAttributes( { showSearch: v } );
							},
						} ),
						el( RangeControl, {
							label: __( 'Articles per category', 'support-captain' ),
							value: a.articles,
							min: 0,
							max: 20,
							onChange: function ( v ) {
								props.setAttributes( { articles: v } );
							},
						} )
					)
				),
				preview( 'support-captain/kb', a )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'support-captain/kb-search', {
		edit: function ( props ) {
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Settings', 'support-captain' ) },
						el( TextControl, {
							label: __( 'Placeholder', 'support-captain' ),
							value: props.attributes.placeholder,
							onChange: function ( v ) {
								props.setAttributes( { placeholder: v } );
							},
						} )
					)
				),
				preview( 'support-captain/kb-search', props.attributes )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'support-captain/portal', {
		edit: function () {
			return el(
				'div',
				useBlockProps( { className: 'sc-block-placeholder' } ),
				el( 'strong', null, __( 'Ticket portal', 'support-captain' ) ),
				el( 'p', null, __( 'Customers see their tickets, open new ones and answer here. Select this page as portal page in Support Captain → Settings.', 'support-captain' ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
