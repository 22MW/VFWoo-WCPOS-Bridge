/**
 * Split payment: a button on the payment screen that puts what is left to pay on the other method.
 * It leans on the internals of Webkul's payment component (state and updateScreen): without them it only says how
 * much is missing, or nothing.
 */
( function () {
	'use strict';

	var core = window.vfwooBridge;
	var element = window.wp && window.wp.element;
	if ( ! core || ! core.hooks || ! element ) {
		return;
	}

	// What is still to be paid after the cash, in cents, never negative. The only place that adds up what is due: other
	// modules (the tip) add theirs with the filter.
	function restCents( state ) {
		var due = core.hooks.applyFilters( 'vfwoo_pos_amount_due', Math.round( ( parseFloat( state.cart_total ) || 0 ) * 100 ), state );
		var cash = Math.round( ( parseFloat( state.cashEntry ) || 0 ) * 100 );
		return Math.max( 0, due - cash );
	}

	function render( html, component ) {
		var labels = core.moduleConfig( 'split-pay' );
		var state = component && component.state;
		if ( ! state || ! labels.rest ) {
			return html;
		}
		var rest = restCents( state );
		var method = core.otherMethod( state );
		if ( ! rest || ! method ) {
			return html;
		}
		var amount = ( rest / 100 ).toFixed( 2 );

		if ( typeof component.updateScreen !== 'function' ) {
			var symbol = ( window.apif_script && window.apif_script.currency_format_symbol ) || '';
			return element.createElement( element.Fragment, null, html, element.createElement( 'p', null, labels.missing.replace( '%s', amount + ' ' + symbol ) ) );
		}

		var button = element.createElement( 'button', {
			type: 'button',
			className: 'primary',
			name: 'vfwoo-split-rest',
			onClick: function () {
				component.updateScreen( { cash: component.state.cashEntry || '0', card: amount } );
				// Webkul only reads the method list while the "other payments" tab is open: without this, paying from
				// the cash tab would create the order with no method.
				component.setState( { other_payments: method.payment_slug } );
			}
		}, labels.rest.replace( '%s', method.payment_name ) );

		return element.createElement( element.Fragment, null, html, button );
	}

	core.hooks.addFilter( 'wkwcpos_before_payment_keypad', 'vfwoo-webkul-pos-split-pay', render );
}() );
