/**
 * Bridge page: a form with a normal send goes only once, however many times its button is pressed. The browser drops
 * the first send of a double click, but the server does both.
 *
 * The browser only tells of a send when every field is right, so a rejected field does not count. The forms saved
 * without reloading are the 22MW Admin Kit's.
 */
( function () {
	'use strict';

	var sent = new WeakSet();

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( event.defaultPrevented || 'post' !== form.method || form.hasAttribute( 'data-vf-ajax' ) ) {
			return;
		}
		if ( sent.has( form ) ) {
			event.preventDefault();
			return;
		}
		sent.add( form );
	} );

	// Back in the browser can bring the page as it was left: it can be sent again.
	window.addEventListener( 'pageshow', function () {
		sent = new WeakSet();
	} );
}() );
