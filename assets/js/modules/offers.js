/**
 * Offers: the register applies them on its own to the whole cart every time it changes. The server works them out again
 * and does not accept a sale with another discount.
 * Without active offers the cart and the order stay exactly as Webkul makes them.
 */

/**
 * How much each line gets off, in cents. The same rules are in class-offers-calc.php: both must give the same answer to
 * _dev/ofertas-casos.json.
 *
 * @param {Array}  offers Offers in order of priority.
 * @param {Array}  lines  Lines of the cart.
 * @param {number} now    Time in seconds.
 * @return {Object} { index: { discount, items: [ { id, discount } ] } }, only lines with a discount.
 */
function vfwooOffersCalc( offers, lines, now ) {
	'use strict';

	function cents( amount ) {
		return Math.floor( Number( amount ) * 100 + 0.5 );
	}

	// Left out: free products, products by weight, units that are not whole and lines with the price changed by hand.
	function counts( line ) {
		var price = parseFloat( line.uf );
		var quantity = Number( line.quantity );
		var original = parseFloat( line.special ) > 0 ? parseFloat( line.special ) : parseFloat( line.price ) || 0;
		return ! line.virtual && ! parseFloat( line.boughtWeight ) && line.type !== 'webkul_brs' &&
			cents( price ) > 0 && quantity > 0 && quantity < 1000000 && Math.floor( quantity ) === quantity && Math.abs( price - original ) < 0.005;
	}

	// Free units among the first ones of a group: in every `take`, the ones after `pay`.
	function free( units, take, pay ) {
		return Math.floor( units / take ) * ( take - pay ) + Math.max( 0, units % take - pay );
	}

	var prices = {};
	var left = {};
	var found = {};
	lines.forEach( function ( line, index ) {
		if ( counts( line ) ) {
			prices[ index ] = cents( line.uf );
			left[ index ] = Number( line.quantity );
		}
	} );

	offers.forEach( function ( offer ) {
		if ( offer.pay < 1 || offer.take <= offer.pay || offer.from > now || ( offer.to && offer.to <= now ) ) {
			return;
		}
		var groups = {};
		Object.keys( left ).map( Number ).forEach( function ( index ) {
			var product = parseInt( lines[ index ].product_id, 10 );
			if ( left[ index ] && offer.products.indexOf( product ) !== -1 ) {
				var key = offer.mode === 'mix' ? 0 : product;
				( groups[ key ] = groups[ key ] || [] ).push( index );
			}
		} );
		Object.keys( groups ).forEach( function ( key ) {
			// Most expensive first; with the same price, the order of the cart.
			var rows = groups[ key ].sort( function ( a, b ) {
				return prices[ b ] - prices[ a ] || a - b;
			} );
			var units = rows.reduce( function ( sum, index ) {
				return sum + left[ index ];
			}, 0 );
			var full = units - units % offer.take;
			var start = 0;
			rows.forEach( function ( index ) {
				var end = start + left[ index ];
				var from = Math.min( start, full );
				var until = Math.min( end, full );
				var gifts = free( until, offer.take, offer.pay ) - free( from, offer.take, offer.pay );
				start = end;
				left[ index ] -= until - from;
				if ( gifts ) {
					found[ index ] = found[ index ] || { discount: 0, items: [] };
					found[ index ].discount += gifts * prices[ index ];
					found[ index ].items.push( { id: offer.id, discount: gifts * prices[ index ] } );
				}
			} );
		} );
	} );

	// Prices with more than two decimals: never more than the line.
	Object.keys( found ).forEach( function ( index ) {
		var row = found[ index ];
		var over = row.discount - cents( lines[ index ].uf * lines[ index ].quantity );
		if ( over > 0 ) {
			row.discount -= over;
			row.items[ row.items.length - 1 ].discount -= over;
		}
	} );
	return found;
}

// The cases in _dev run this function outside the register.
if ( typeof module !== 'undefined' && module.exports ) {
	module.exports = vfwooOffersCalc;
}

( function () {
	'use strict';

	var core = typeof window !== 'undefined' && window.vfwooBridge;
	var element = core && window.wp && window.wp.element;
	if ( ! core || ! core.hooks || ! element ) {
		return;
	}
	var hooks = core.hooks;
	var config = core.moduleConfig( 'offers' );
	var NAME = 'vfwoo-webkul-pos-offers';
	var offers = Array.isArray( config.offers ) ? config.offers : [];
	// The clock that counts is the one of the server.
	var clock = ( Number( config.now ) || Date.now() / 1000 ) - Date.now() / 1000;

	function cents( value ) {
		return Math.floor( ( parseFloat( value ) || 0 ) * 100 + 0.5 );
	}

	function decimal( amount ) {
		return ( amount / 100 ).toFixed( 2 );
	}

	function setAmounts( line, total, tax ) {
		line.uf_total = line.total = total;
		line.tax = tax;
		if ( line.options && typeof line.options === 'object' ) {
			line.options = Object.assign( {}, line.options, { tax: tax } );
		}
	}

	// The line as it would be without offers. Webkul works out the tax of a line from the one it had, so the tax of one
	// unit is kept in the mark.
	function restore( line ) {
		var mark = line.vfwoo_offer;
		if ( ! mark ) {
			return line;
		}
		var clean = Object.assign( {}, line );
		delete clean.vfwoo_offer;
		setAmounts( clean, ( line.quantity * line.uf ).toFixed( 2 ), line.quantity * mark.tax * ( line.uf / mark.uf ) );
		return clean;
	}

	/**
	 * The whole cart with its offers. Always from the prices without them, never from the result before.
	 *
	 * @param {Array}  cart    Lines.
	 * @param {string} removed Line that is about to be taken out: it does not count.
	 */
	function apply( cart, removed ) {
		if ( ! Array.isArray( cart ) || ( ! offers.length && ! cart.some( function ( line ) {
			return line.vfwoo_offer;
		} ) ) ) {
			return cart;
		}
		var lines = cart.map( restore );
		var found = vfwooOffersCalc( offers, lines.map( function ( line ) {
			return removed && line.remove === removed ? {} : line;
		} ), Math.floor( Date.now() / 1000 + clock ) );

		return lines.map( function ( line, index ) {
			var row = found[ index ];
			if ( ! row ) {
				return line;
			}
			var full = cents( line.quantity * line.uf );
			var tax = parseFloat( line.tax ) || 0;
			var changed = Object.assign( {}, line, {
				vfwoo_offer: {
					rev: config.rev,
					name: row.items.map( function ( item ) {
						return ( offers.filter( function ( offer ) {
							return offer.id === item.id;
						} )[ 0 ] || {} ).name || config.offer;
					} ).join( ', ' ),
					discount: decimal( row.discount ),
					items: row.items,
					tax: tax / line.quantity,
					uf: line.uf
				}
			} );
			setAmounts( changed, decimal( full - row.discount ), full ? tax * ( full - row.discount ) / full : 0 );
			return changed;
		} );
	}

	function withOffers( data ) {
		var cart = data && apply( data.cart );
		return ! data || cart === data.cart ? data : Object.assign( {}, data, { cart: cart } );
	}
	hooks.addFilter( 'wkwcpos_modify_cart_data_before_put_on_cart', NAME, withOffers );
	hooks.addFilter( 'wkwcpos_modify_cart_data_before_put_on_re_cart', NAME, withOffers );
	hooks.addFilter( 'wkwcpos_filter_remove_cart_product', NAME, apply );

	function currentLines() {
		var state = window.posStore && window.posStore.getState ? window.posStore.getState() : null;
		var list = state && state.cart && Array.isArray( state.cart.list ) ? state.cart.list : [];
		var cart = list.filter( function ( item ) {
			return item.cart_id === state.current_cart;
		} )[ 0 ];
		return cart && Array.isArray( cart.cart ) ? cart.cart : [];
	}

	function summary( lines ) {
		return JSON.stringify( lines.map( function ( line ) {
			var mark = line.vfwoo_offer;
			return [ line.cartItemId, line.quantity, line.uf, String( line.uf_total ), mark ? [ mark.rev, mark.name, mark.items ] : 0 ];
		} ) );
	}

	// Whether the cart on the screen has other offers than the ones that belong: another cart, one that was on hold, an
	// offer that started, ended or changed.
	function outdated( lines ) {
		return summary( lines ) !== summary( apply( lines ) );
	}

	var row = null;
	var tried = '';
	var waiting = 0;

	// Asks Webkul to save the cart again without touching any line (no line has that id): the filter does the rest.
	function check() {
		waiting = 0;
		var lines = currentLines();
		var line = lines.filter( function ( item ) {
			return item.product_id && item.quantity > 0;
		} )[ 0 ];
		if ( ! row || typeof row.HandleUpdate !== 'function' || ! line || ! outdated( lines ) ) {
			return;
		}
		// Once for each situation: if it does not work, the server has the last word.
		var now = summary( lines ) + summary( apply( lines ) );
		if ( now !== tried ) {
			tried = now;
			row.HandleUpdate( line.quantity, Object.assign( {}, line, { cartItemId: NAME } ) );
		}
	}

	function soon() {
		if ( ! waiting ) {
			waiting = window.setTimeout( check, 50 );
		}
	}

	// It adds nothing: this filter gives the component of each line, and runs whenever the cart is drawn.
	hooks.addFilter( 'wkwcpos_add_extra_field_in_cart_product', NAME, function ( html, component ) {
		row = component || row;
		soon();
		return html;
	} );

	function label( html, line ) {
		var mark = line && line.vfwoo_offer;
		return mark ? element.createElement( element.Fragment, null, html, element.createElement( 'div', { className: 'pos-item-discount' }, mark.name ) ) : html;
	}
	hooks.addFilter( 'wkwcpos_add_extra_field_under_cart_product_quantity', NAME, label );
	hooks.addFilter( 'wkwcpos_add_extra_field_at_pay_under_cart_product_quantity', NAME, label );

	// On the payment screen the cart does not change: if its offers are no longer these, back to the cart.
	var stopped = false;
	hooks.addFilter( 'wkwcpos_stop_execution_payment_order', NAME, function ( stop ) {
		stopped = ! stop && outdated( currentLines() );
		return stop || stopped;
	} );
	hooks.addAction( 'wkwcpos_stop_order_execution_text', NAME, function () {
		if ( stopped ) {
			core.ui.error( config.changed, 'vfwoo-offers' );
		}
	} );

	var asked = Date.now();

	// Fails silently without connection: the register goes on with the offers it has.
	function refresh() {
		if ( ! config.url || Date.now() - asked < 5000 || window.navigator.onLine === false ) {
			return;
		}
		asked = Date.now();
		core.posPost( config.url, { hash: config.hash } ).then( function ( data ) {
			if ( ! data || ! data.success ) {
				return;
			}
			clock = data.now - Date.now() / 1000;
			if ( Array.isArray( data.offers ) ) {
				offers = data.offers;
				config.rev = data.rev;
				config.hash = data.hash;
			}
			soon();
		} ).catch( function () {} );
	}
	[ 'pushState', 'replaceState' ].forEach( function ( method ) {
		var original = window.history[ method ];
		window.history[ method ] = function () {
			var result = original.apply( this, arguments );
			window.setTimeout( refresh, 0 );
			return result;
		};
	} );
	window.addEventListener( 'popstate', refresh );
	window.setInterval( refresh, 300000 );

	function offersOf( order ) {
		var bridge = order && order.vfwoo_webkul_bridge;
		return bridge && Array.isArray( bridge.offers ) ? bridge.offers : [];
	}

	// Ticket: with the coupons, which is where Webkul puts what is taken off.
	hooks.addFilter( 'vfwoo_pos_ticket_html', NAME, function ( html, order ) {
		var list = offersOf( order );
		if ( ! list.length ) {
			return html;
		}
		var text = function ( value ) {
			return core.literalSafe( core.escapeHtml( value ) );
		};
		var names = list.map( function ( offer ) {
			return '<p>' + text( offer.name ) + '</p>';
		} ).join( '' );
		var amounts = list.map( function ( offer ) {
			return '<p> - ' + text( core.money( cents( offer.amount ) ) ) + '</p>';
		} ).join( '' );
		if ( html.indexOf( '${coupon_name}' ) !== -1 && html.indexOf( '${coupon_amount}' ) !== -1 ) {
			return html.split( '${coupon_name}' ).join( names + '${coupon_name}' ).split( '${coupon_amount}' ).join( amounts + '${coupon_amount}' );
		}
		return html + '<div style="text-align:center">' + list.map( function ( offer ) {
			return '<p>' + text( offer.name + ': -' + core.money( cents( offer.amount ) ) ) + '</p>';
		} ).join( '' ) + '</div>';
	} );

	// Orders of the register: same place and same marks as a coupon.
	hooks.addFilter( 'wkwcpos_modify_order_summary_coupon_list', NAME, function ( html, coupons, order ) {
		var list = offersOf( order );
		return list.length ? element.createElement( element.Fragment, null, html, list.map( function ( offer, index ) {
			return element.createElement( 'li', { key: index }, element.createElement( 'h4', null, offer.name ), element.createElement( 'span', null, '-' + core.money( cents( offer.amount ) ) ) );
		} ) ) : html;
	} );
}() );
