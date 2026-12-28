/**
 * Tip: a button on the payment screen. The tip lives in the state of Webkul's payment component, so it disappears with
 * the screen (sale done, back to the cart) and the next sale never inherits it.
 * The order goes out without the tip in its payments: Webkul works out the change and the cash as in any other sale.
 */
( function () {
	'use strict';

	var core = window.vfwooBridge;
	var element = window.wp && window.wp.element;
	if ( ! core || ! core.hooks || ! element ) {
		return;
	}
	var hooks = core.hooks;
	var labels = core.moduleConfig( 'tips' );
	var NAME = 'vfwoo-webkul-pos-tips';

	function cents( value ) {
		return Math.round( ( parseFloat( value ) || 0 ) * 100 );
	}

	function decimal( amount ) {
		return ( amount / 100 ).toFixed( 2 );
	}

	function currentCart() {
		return window.posStore && window.posStore.getState ? window.posStore.getState().current_cart : null;
	}

	// The tip of the sale on the screen: { cents, method ('auto', 'cash' or 'other'), cart }, or null.
	function tipOf( state ) {
		var tip = state && state.vfwooTip;
		return tip && tip.cart === currentCart() && cents( state.cart_total ) > 0 ? tip : null;
	}

	// Takes the tip out of the payments. By default it goes with the payment of the sale and, if it is shared, with the cash.
	function split( state, tip ) {
		var cash = cents( state.cashEntry );
		var card = cents( state.cardEntry );
		var method = tip.method;
		if ( method === 'auto' ) {
			method = cash > 0 && ( ! card || cash >= tip.cents ) ? 'cash' : 'other';
		}
		return { method: method, cash: method === 'cash' ? cash - tip.cents : cash, card: method === 'cash' ? card : card - tip.cents };
	}

	// Why the sale cannot be charged yet, or an empty text.
	function problem( state ) {
		var tip = tipOf( state );
		if ( ! tip ) {
			return '';
		}
		var total = cents( state.cart_total );
		if ( tip.cents > total ) {
			return labels.tooBig.replace( '%s', core.money( total ) );
		}
		var missing = total + tip.cents - cents( state.cashEntry ) - cents( state.cardEntry );
		if ( missing > 0 ) {
			return labels.missing.replace( '%s', core.money( missing ) );
		}
		var paid = split( state, tip );
		var left = Math.min( paid.cash, paid.card );
		if ( left < 0 ) {
			var other = core.otherMethod( state );
			return labels.wrongMethod
				.replace( '%1$s', paid.method === 'cash' ? labels.cash : ( other ? other.payment_name : '' ) )
				.replace( '%2$s', core.money( -left ) );
		}
		return '';
	}

	function openWindow( component ) {
		var tip = tipOf( component.state );
		var method = tip ? tip.method : 'auto';
		var modal = core.ui.modal( labels.tip, labels.close );

		var input = core.ui.input( 'text', tip ? decimal( tip.cents ) : '' );
		input.className = 'form-control';
		input.inputMode = 'decimal';
		input.placeholder = labels.placeholder;
		input.addEventListener( 'input', function () {
			var clean = input.value.replace( ',', '.' ).match( /\d{0,7}(\.\d{0,2})?/ );
			input.value = clean ? clean[ 0 ] : '';
		} );
		modal.amount( labels.amount, input );

		var other = core.otherMethod( component.state );
		modal.tabs( labels.method, [ [ 'auto', labels.auto ], [ 'cash', labels.cash ] ].concat( other ? [ [ 'other', other.payment_name ] ] : [] ), method, function ( chosen ) {
			method = chosen;
		} );

		function apply() {
			var amount = cents( input.value );
			var total = cents( component.state.cart_total );
			if ( ! amount || amount > total ) {
				core.ui.error( amount ? labels.tooBig.replace( '%s', core.money( total ) ) : labels.empty, 'vfwoo-tip' );
				input.focus();
				return;
			}
			component.setState( { vfwooTip: { cents: amount, method: method, cart: currentCart() } } );
			modal.close();
		}
		input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				apply();
			}
		} );
		modal.button( 'pos-btn-delete', labels.remove, function () {
			component.setState( { vfwooTip: null } );
			modal.close();
		} );
		modal.button( 'pos-btn-apply', labels.apply, apply );
		input.focus();
	}

	function icon( size, paths ) {
		return element.createElement(
			'svg',
			{ width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round', className: 'pos-svg-icon' },
			paths.map( function ( d, index ) {
				return element.createElement( 'path', { d: d, key: index } );
			} )
		);
	}

	// Same button as "Apply Coupon", "Apply Discount" and "Take Fee". Nothing to add a tip to in a sale of 0.
	hooks.addFilter( 'wkwcpos_add_custom_data_to_pay_features', NAME, function ( html, component ) {
		if ( ! labels.tip || ! component || ! component.state || cents( component.state.cart_total ) <= 0 ) {
			return html;
		}
		return element.createElement( element.Fragment, null, html, element.createElement( 'button', {
			type: 'button',
			className: 'fee-btn',
			name: 'vfwoo-tip',
			onClick: function () {
				openWindow( component );
			}
		}, icon( 15, [ 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z', 'M12 7v10', 'M8 12h8' ] ), ' ', labels.tip ) );
	} );

	// Rows under the total: the tip, as Webkul draws a fee, and what there is to charge.
	hooks.addFilter( 'wkwcpos_add_data_after_total_html_in_pay_page', NAME, function ( html, component, format ) {
		var tip = component && tipOf( component.state );
		if ( ! tip ) {
			return html;
		}
		var symbol = ( window.apif_script && window.apif_script.currency_format_symbol ) || '';
		var price = function ( amount ) {
			return typeof format === 'function' ? format( amount / 100, symbol ) : core.money( amount );
		};
		var el = element.createElement;
		return el( element.Fragment, null, html,
			el( 'tr', { className: 'fee-row' },
				el( 'th', null, el( 'div', { className: 'applied-item-name-wrap' },
					el( 'span', { style: { fontWeight: '500' } }, labels.tip ),
					el( 'button', { type: 'button', className: 'pos-btn-remove-applied', name: 'vfwoo-tip-remove', 'aria-label': labels.remove, onClick: function () {
						component.setState( { vfwooTip: null } );
					} }, icon( 14, [ 'M3 6h18', 'M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6', 'M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2' ] ) ) ) ),
				el( 'td', { colSpan: '3' }, '+', price( tip.cents ) ) ),
			el( 'tr', { id: 'payment-total' },
				el( 'th', null, el( 'strong', null, labels.toCharge ) ),
				el( 'td', { colSpan: '3' }, el( 'strong', null, price( cents( component.state.cart_total ) + tip.cents ) ) ) ) );
	} );

	hooks.addFilter( 'wkpos_calculate_change', NAME, function ( change, state ) {
		var tip = tipOf( state );
		return tip ? decimal( Math.max( 0, cents( state.cashEntry ) + cents( state.cardEntry ) - cents( state.cart_total ) - tip.cents ) ) : change;
	} );

	// "Pago compartido" asks what there is to charge.
	hooks.addFilter( 'vfwoo_pos_amount_due', NAME, function ( due, state ) {
		var tip = tipOf( state );
		return tip ? due + tip.cents : due;
	} );

	var message = '';
	hooks.addFilter( 'wkwcpos_stop_execution_payment_order', NAME, function ( stop, component ) {
		message = stop || ! component ? '' : problem( component.state );
		return stop || !! message;
	} );
	hooks.addAction( 'wkwcpos_stop_order_execution_text', NAME, function () {
		if ( message ) {
			core.ui.error( message, 'vfwoo-tip' );
		}
	} );

	// The order that is sent and the one that is kept without connection both go through here.
	hooks.addFilter( 'wkwcpos_add_custom_order_details', NAME, function ( data, customers, cart, state ) {
		var tip = tipOf( state );
		if ( ! tip || problem( state ) ) {
			return data;
		}
		var paid = split( state, tip );
		var changed = {
			cashPay: decimal( paid.cash ),
			cardPay: decimal( paid.card ),
			tendered: decimal( paid.cash + paid.card ),
			vfwoo_tip: { amount: decimal( tip.cents ), method: paid.method === 'cash' ? 'cash' : data.payment_mode, total: decimal( cents( state.cart_total ) ) }
		};
		if ( data.order_type === 'offline' ) {
			changed.cashPay_html = changed.cashPay;
			changed.cardPay_html = changed.cardPay;
		}
		// The other method only paid the tip: the sale itself is a cash sale.
		if ( ! paid.card && paid.cash > 0 ) {
			changed.payment_mode = changed.payment_title = 'cash';
		}
		return Object.assign( {}, data, changed );
	} );

	// Ticket. The payments show what the customer handed over, tip included, so they match the change.
	hooks.addFilter( 'vfwoo_pos_ticket_html', NAME, function ( html, order ) {
		var tip = order && ( order.vfwoo_tip || ( order.vfwoo_webkul_bridge && order.vfwoo_webkul_bridge.tip ) );
		var amount = tip ? cents( tip.amount ) : 0;
		if ( ! amount ) {
			return html;
		}
		var text = function ( value ) {
			return core.literalSafe( core.escapeHtml( value ) );
		};
		var put = function ( tag, value ) {
			html = html.split( '${' + tag + '}' ).join( value );
		};
		if ( tip.method === 'cash' ) {
			put( 'cashpay_amount', text( core.money( cents( order.cashPay ) + amount ) ) );
		} else {
			put( 'otherpay_amount', text( core.money( cents( order.cardPay ) + amount ) ) );
		}
		if ( html.indexOf( '${vfwoo_tip}' ) !== -1 ) {
			put( 'vfwoo_tip', text( core.money( amount ) ) );
			return html;
		}

		// A template that does not place the tip: a copy of the row of the total goes under it.
		var found = false;
		html = html.replace( /<tr\b(?:(?!<tr\b)[\s\S])*?\$\{order_total\}[\s\S]*?<\/tr>/, function ( row ) {
			var cells = ( row.match( /<\/t[dh]>/g ) || [] ).length;
			var index = 0;
			found = cells > 1;
			return found ? row + row.replace( /(<t[dh]\b[^>]*>)[\s\S]*?(<\/t[dh]>)/g, function ( cell, open, close ) {
				index++;
				return open + ( index === cells ? text( core.money( amount ) ) : ( index === cells - 1 ? text( labels.tip ) : '' ) ) + close;
			} ) : row;
		} );
		return found ? html : html + '<p style="text-align:center">' + text( labels.tip + ': ' + core.money( amount ) ) + '</p>';
	} );

	// The question before cancelling or refunding also says what happens to the tip.
	var questions = core.config && core.config.orderStatus;
	if ( questions && labels.onCancel ) {
		questions.confirmCancel += ' ' + labels.onCancel;
		questions.confirmRefund += ' ' + labels.onRefund;
	}
}() );
