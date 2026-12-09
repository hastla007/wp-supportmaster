/**
 * Support Captain – inserts a saved reply into the reply box at the cursor.
 */
( function () {
	'use strict';
	document.addEventListener( 'change', function ( event ) {
		var select = event.target;
		if ( ! select.matches || ! select.matches( '[data-sc-saved-reply]' ) || ! select.value ) {
			return;
		}
		var option = select.options[ select.selectedIndex ];
		var box = document.getElementById( select.getAttribute( 'data-target' ) );
		var text = option ? option.getAttribute( 'data-text' ) || '' : '';
		if ( box && text ) {
			var start = box.selectionStart || 0;
			var end = box.selectionEnd || 0;
			var before = box.value.slice( 0, start );
			var after = box.value.slice( end );
			var glue = before && ! /\n$/.test( before ) ? '\n' : '';
			box.value = before + glue + text + after;
			var pos = ( before + glue + text ).length;
			box.focus();
			box.setSelectionRange( pos, pos );
			box.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}
		select.value = '';
	} );
}() );
