/**
 * "Cierres" screen: list of closings, one closing (or the day of the store) and its printing on 80 mm or A4.
 *
 * A closing is turned once into a list of sections (title, columns, rows) and that list is drawn twice: with the
 * POS report components on the screen and as a small document of its own for the printer.
 */
( function () {
	'use strict';

	var core = window.vfwooBridge;
	if ( ! core ) {
		return;
	}
	var config = core.moduleConfig( 'closing' );
	var L = config.labels;
	if ( ! config.url || ! L ) {
		return;
	}
	var ui = core.ui;
	var node = core.node;
	var PAPER_KEY = 'vfwoo_closing_paper';
	var pending = 0; // Closing to open as soon as the screen is drawn ("Ver cierre" after closing the drawer).
	var openClosing = null; // Set by the screen while it is on view.

	function money( cents, currency ) {
		var value = ( Number( cents ) || 0 ) / 100;
		try {
			return new Intl.NumberFormat( document.documentElement.lang || 'es-ES', { style: 'currency', currency: currency || 'EUR' } ).format( value );
		} catch ( error ) {
			return value.toFixed( 2 );
		}
	}

	function fill( text, values ) {
		return Object.keys( values ).reduce( function ( out, key ) {
			return out.split( '%' + key + '%' ).join( values[ key ] );
		}, text );
	}

	// PHP sends an empty map as [].
	function entries( map ) {
		return Object.keys( map || {} ).map( function ( key ) {
			return [ key, map[ key ] ];
		} );
	}

	function units( value ) {
		return String( Math.round( value * 1000 ) / 1000 );
	}

	/**
	 * The closing as sections: { title, head, rows, note }. head = [ text, … ]; a row = { cells: [ … ], strong }.
	 * Columns whose position is in `wide` are left out on the 80 mm paper, which has room for three.
	 */
	function sections( closing ) {
		var d = closing.data;
		var out = [];
		var m = function ( cents ) {
			return money( cents, d.currency );
		};

		function add( title, head, rows, options ) {
			rows = rows.filter( Boolean );
			if ( rows.length ) {
				out.push( { title: title, head: head, rows: rows, wide: ( options && options.wide ) || [], note: ( options && options.note ) || '' } );
			}
		}
		function line( text, cents, strong ) {
			return { cells: [ text, m( cents ) ], strong: !! strong };
		}
		// Only when there is something: no empty rows.
		function some( text, cents ) {
			return cents ? line( text, cents ) : null;
		}

		var s = d.sales;
		add( L.sales, [ L.sales, L.amount ], [
			{ cells: [ L.count, String( s.count ) ] },
			s.gross !== s.total ? line( L.gross, s.gross ) : null,
			some( L.offers, -s.offers ),
			some( L.coupons, -s.coupons ),
			some( L.lineDiscounts, -s.line_discounts ),
			some( L.generalDiscount, -s.general_discount ),
			some( L.surcharges, s.surcharges ),
			line( L.sold, s.total, true ),
			s.cancelled_count ? line( L.cancelled.replace( '%d', s.cancelled_count ), -s.cancelled ) : null,
			s.refunded_count ? line( L.refunded.replace( '%d', s.refunded_count ), -s.refunded ) : null,
			line( L.net, s.net, true ),
			line( L.average, s.average ),
			some( L.unmatched, s.unmatched )
		] );

		var c = d.cash;
		add( L.cash, [ L.cash, L.amount ], [
			line( L.openingAmount, c.opening ),
			line( L.cashSales, c.sales ),
			some( L.cashReturns, -c.returns ),
			some( L.cashIn, c[ 'in' ] ),
			some( L.cashOut, -c.out ),
			some( L.cashTips, c.tips ),
			line( L.expected, c.expected, true ),
			closing.source === 'preview' ? null : { cells: [ L.counted, c.counted === null ? L.notCounted : m( c.counted ) ] },
			closing.source === 'preview' || c.difference === null ? null : line( L.difference, c.difference, true )
		], { note: c.counted === null || closing.source === 'preview' ? '' : L.countNote } );

		var methods = entries( d.methods );
		var hasTips = methods.some( function ( item ) {
			return item[ 1 ].tips;
		} );
		var hasManual = methods.some( function ( item ) {
			return item[ 1 ][ 'in' ] || item[ 1 ].out;
		} );
		add(
			L.methods,
			[ L.method, L.sales, L.returned ].concat( hasManual ? [ L.manual ] : [], hasTips ? [ L.tips ] : [], [ L.total ] ),
			methods.map( function ( item ) {
				var r = item[ 1 ];
				var manual = r[ 'in' ] - r.out;
				return { cells: [ r.name, m( r.sales ), m( -r.returns ) ].concat( hasManual ? [ m( manual ) ] : [], hasTips ? [ m( r.tips ) ] : [], [ m( r.sales - r.returns + manual + r.tips ) ] ) };
			} ),
			{ wide: [ 1 ].concat( hasManual ? [ 3 ] : [], hasTips ? [ hasManual ? 4 : 3 ] : [] ) }
		);

		// Concepts without tax and rounding close both tables, so each one adds up to the net sales.
		var taxes = entries( d.tax );
		var hasExtra = taxes.some( function ( item ) {
			return item[ 1 ].sales.extra || item[ 1 ].returns.extra;
		} );
		var taxRows = [];
		var taxTotal = { base: 0, tax: 0, extra: 0 };
		function taxRow( text, r, sign, strong ) {
			return { cells: [ text, m( sign * r.base ), m( sign * r.tax ) ].concat( hasExtra ? [ m( sign * r.extra ) ] : [], [ m( sign * ( r.base + r.tax + r.extra ) ) ] ), strong: strong };
		}
		function count( r, sign ) {
			[ 'base', 'tax', 'extra' ].forEach( function ( key ) {
				taxTotal[ key ] += sign * r[ key ];
			} );
		}
		taxes.forEach( function ( item ) {
			var r = item[ 1 ];
			taxRows.push( taxRow( r.label, r.sales, 1 ) );
			count( r.sales, 1 );
			if ( r.returns.base || r.returns.tax || r.returns.extra ) {
				taxRows.push( taxRow( L.returnedOf.replace( '%s', r.label ), r.returns, -1 ) );
				count( r.returns, -1 );
			}
		} );
		var rest = [];
		entries( d.no_tax ).forEach( function ( item ) {
			var name = { products: L.products, discount: L.generalDiscount, unknown: L.unknown }[ item[ 0 ] ] || item[ 1 ].name;
			var plain = function ( cents ) {
				return { base: cents, tax: 0, extra: 0 };
			};
			name = item[ 0 ] === 'unknown' ? name : L.noTax.replace( '%s', name );
			taxRows.push( taxRow( name, plain( item[ 1 ].sales ), 1 ) );
			count( plain( item[ 1 ].sales ), 1 );
			if ( item[ 1 ].returns ) {
				taxRows.push( taxRow( L.returnedOf.replace( '%s', name ), plain( item[ 1 ].returns ), -1 ) );
				count( plain( item[ 1 ].returns ), -1 );
			}
			// Products without tax are already in their categories.
			if ( item[ 0 ] !== 'products' ) {
				rest.push( [ name, item[ 1 ].sales - item[ 1 ].returns ] );
			}
		} );
		var rounding = d.rounding.sales - d.rounding.returns;
		if ( rounding ) {
			rest.push( [ L.rounding, rounding ] );
			taxRows.push( taxRow( L.rounding, { base: rounding, tax: 0, extra: 0 }, 1 ) );
			taxTotal.base += rounding;
		}
		if ( taxRows.length ) {
			taxRows.push( taxRow( L.total, taxTotal, 1, true ) );
		}
		add( L.tax, [ L.rate, L.base, L.quota ].concat( hasExtra ? [ L.extra ] : [], [ L.total ] ), taxRows, { wide: hasExtra ? [ 3, 4 ] : [ 3 ] } );

		var sum = { units: 0, base: 0, tax: 0 };
		var categoryRows = entries( d.categories ).map( function ( item ) {
			var r = item[ 1 ];
			var net = {};
			[ 'units', 'base', 'tax' ].forEach( function ( key ) {
				net[ key ] = r.sales[ key ] - r.returns[ key ];
				sum[ key ] += net[ key ];
			} );
			var name = r.name || { none: L.noCategory, free: L.freeProduct, fees: L.surcharges }[ item[ 0 ] ] || L.unknown;
			return { cells: [ name, units( net.units ), m( net.base ), m( net.tax ), m( net.base + net.tax ) ] };
		} );
		rest.forEach( function ( item ) {
			categoryRows.push( { cells: [ item[ 0 ], '', m( item[ 1 ] ), m( 0 ), m( item[ 1 ] ) ] } );
			sum.base += item[ 1 ];
		} );
		if ( categoryRows.length ) {
			categoryRows.push( { cells: [ L.total, units( sum.units ), m( sum.base ), m( sum.tax ), m( sum.base + sum.tax ) ], strong: true } );
		}
		add( L.categories, [ L.category, L.units, L.base, L.tax, L.total ], categoryRows, { wide: [ 2, 3 ], note: s.cancelled || s.refunded ? L.netNote : '' } );

		var hours = entries( d.hours );
		var hasReturns = hours.some( function ( item ) {
			return item[ 1 ].returns;
		} );
		add( L.byHour, [ L.hour, L.sales, L.amount ].concat( hasReturns ? [ L.returned ] : [] ), hours.map( function ( item ) {
			var hour = item[ 0 ].slice( 1 );
			return { cells: [ hour + ':00–' + hour + ':59', String( item[ 1 ].count ), m( item[ 1 ].sales ) ].concat( hasReturns ? [ m( -item[ 1 ].returns ) ] : [] ) };
		} ), { wide: [ 3 ] } );

		add( L.staff, [ L.cashier, L.opened, L.closed, L.firstSale, L.lastSale, L.hoursOpen, L.net, L.difference ], ( d.staff || [] ).map( function ( row ) {
			var auto = row.source === 'auto';
			return { cells: [
				row.cashier,
				row.opened,
				auto ? L.auto : row.closed,
				row.first_sale || '—',
				row.last_sale || '—',
				row.hours + ( auto ? ' (' + L.untilLast + ')' : '' ),
				m( row.net ),
				row.difference === null ? L.notCounted : m( row.difference )
			] };
		} ), { wide: [ 1, 2, 3, 4, 7 ] } );

		add( L.otherDay, [ L.order, L.soldOn, L.amount ], ( d.other_day || [] ).map( function ( row ) {
			return { cells: [ '#' + row.order, row.date, m( row.kind === 'sale' ? row.amount : -row.amount ) ] };
		} ) );
		add( L.online, [ L.order, L.date, L.amount ], ( d.online || [] ).map( function ( row ) {
			return { cells: [ '#' + row.order, row.date, m( -row.amount ) ] };
		} ) );
		return out;
	}

	function warnings( data ) {
		return ( data.warnings || [] ).map( function ( item ) {
			return fill( L.warning[ item.code ] || item.code, {
				order: '#' + item.order,
				other: '#' + item.other,
				amount: money( item.amount, data.currency ),
				total: money( item.total, data.currency ),
				count: item.count
			} );
		} );
	}

	function heading( closing ) {
		var d = closing.data;
		if ( closing.source === 'day' ) {
			return { title: L.dayTitle, lines: [ [ L.outlet, d.outlet ], [ L.date, d.day ] ] };
		}
		var auto = closing.source === 'auto';
		return {
			title: closing.source === 'preview' ? L.preview : L.closing + ' ' + closing.id,
			lines: [
				[ L.outlet, d.outlet ],
				[ L.cashier, d.cashier ],
				[ L.opened, d.shift.opened ],
				closing.source === 'preview' ? null : [ L.closed, auto ? L.auto : d.shift.closed ],
				d.shift.first_sale ? [ L.firstSale, d.shift.first_sale ] : null,
				d.shift.last_sale ? [ L.lastSale, d.shift.last_sale ] : null,
				[ L.hoursOpen, d.shift.hours + ( auto ? ' (' + L.untilLast + ')' : '' ) ]
			].filter( Boolean )
		};
	}

	// ---- Printing: a document of its own in a hidden iframe, so neither the POS nor its styles take part ----

	var PRINT_CSS = '*{box-sizing:border-box}body{margin:0;color:#000;background:#fff;font-family:Arial,Helvetica,sans-serif}' +
		'h1{margin:0 0 6px;font-size:1.4em}h2{margin:0 0 2px;font-size:1.1em}p{margin:3px 0}ul{margin:0;padding-left:14px}' +
		'section{margin-top:10px;break-inside:avoid}table{width:100%;border-collapse:collapse}' +
		'th,td{padding:2px 0 2px 6px;text-align:right;vertical-align:top;font-weight:400}th:first-child,td:first-child{padding-left:0;text-align:left;overflow-wrap:anywhere}' +
		'td:not(:first-child){white-space:nowrap}thead th{border-bottom:1px solid #000}.strong td{font-weight:700}.note{font-size:.85em}' +
		'dl{display:grid;grid-template-columns:auto 1fr;gap:1px 8px;margin:0}dd{margin:0;text-align:right}';
	var PAPER_CSS = {
		// The size of the roll is set in the printer; a margin of 0 keeps the browser from adding its own lines.
		ticket: '@page{margin:0}body{width:72mm;padding:3mm 2mm;font-size:11px}',
		a4: '@page{size:A4;margin:12mm}body{font-size:12px}dl{max-width:110mm}' +
			'.list td:not(:first-child){white-space:normal}main{columns:2;column-gap:8mm}main .list{column-span:all}'
	};

	function printable( closing, paper ) {
		var esc = core.escapeHtml;
		var head = heading( closing );
		var isTicket = paper === 'ticket';
		var html = '<h1>' + esc( head.title ) + '</h1><dl>' + head.lines.map( function ( item ) {
			return '<dt>' + esc( item[ 0 ] ) + '</dt><dd>' + esc( item[ 1 ] ) + '</dd>';
		} ).join( '' ) + '</dl><main>';

		sections( closing ).forEach( function ( section ) {
			var show = function ( cell, index ) {
				return ! isTicket || section.wide.indexOf( index ) < 0;
			};
			html += '<section' + ( section.head.length > 5 ? ' class="list"' : '' ) + '><h2>' + esc( section.title ) + '</h2><table>';
			// A title of two columns says it all.
			if ( section.head.length > 2 ) {
				html += '<thead><tr>' + section.head.filter( show ).map( function ( text ) {
					return '<th>' + esc( text ) + '</th>';
				} ).join( '' ) + '</tr></thead>';
			}
			html += '<tbody>' + section.rows.map( function ( row ) {
				return '<tr' + ( row.strong ? ' class="strong"' : '' ) + '>' + row.cells.filter( show ).map( function ( text ) {
					return '<td>' + esc( text ) + '</td>';
				} ).join( '' ) + '</tr>';
			} ).join( '' ) + '</tbody></table>' + ( section.note ? '<p class="note">' + esc( section.note ) + '</p>' : '' ) + '</section>';
		} );

		var list = warnings( closing.data );
		if ( list.length ) {
			html += '<section><h2>' + esc( L.warnings ) + '</h2><ul>' + list.map( function ( text ) {
				return '<li>' + esc( text ) + '</li>';
			} ).join( '' ) + '</ul></section>';
		}
		if ( closing.data.note ) {
			html += '<section><h2>' + esc( L.note ) + '</h2><p>' + esc( closing.data.note ) + '</p></section>';
		}
		return '<!doctype html><html lang="' + core.escapeAttribute( document.documentElement.lang || 'es' ) + '"><head><meta charset="utf-8"><title>' + esc( head.title ) +
			'</title><style>' + PRINT_CSS + PAPER_CSS[ isTicket ? 'ticket' : 'a4' ] + '</style></head><body>' + html + '</main><p class="note">' + esc( L.legal ) + '</p></body></html>';
	}

	function print( closing, paper ) {
		var previous = document.querySelector( 'iframe.vfwoo-pdf-frame' );
		if ( previous ) {
			previous.remove();
		}
		var frame = node( 'iframe', 'vfwoo-pdf-frame' );
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.addEventListener( 'load', function () {
			frame.contentWindow.focus();
			frame.contentWindow.print();
		}, { once: true } );
		frame.srcdoc = printable( closing, paper );
		document.body.appendChild( frame );
	}

	function savedPaper() {
		try {
			return window.localStorage.getItem( PAPER_KEY ) === 'a4' ? 'a4' : 'ticket';
		} catch ( error ) {
			return 'ticket';
		}
	}

	// ---- Screen ----

	function drawTable( section ) {
		var table = ui.reportTable( section.title, section.head );
		section.rows.forEach( function ( row ) {
			var tr = node( 'tr' );
			row.cells.forEach( function ( text ) {
				var td = node( 'td' );
				td.appendChild( row.strong ? node( 'strong', '', text ) : document.createTextNode( text ) );
				tr.appendChild( td );
			} );
			table.body.appendChild( tr );
		} );
		if ( section.note ) {
			table.body.parentNode.parentNode.appendChild( ui.note( section.note ) );
		}
		return table.element;
	}

	function build( root ) {
		var loader = ui.loader( L.loading );
		var report = ui.report( root, L.title );
		var content = report.container;
		var list = null;
		var page = 1;

		var from = ui.input( 'date' );
		var to = ui.input( 'date' );
		var outlet = null;
		var cashier = null;
		report.fields.appendChild( ui.reportField( L.from, from ) );
		report.fields.appendChild( ui.reportField( L.to, to ) );
		var filter = ui.reportButton( L.filter );
		filter.addEventListener( 'click', function () {
			page = 1;
			loadList();
		} );
		report.footer.appendChild( filter );

		function message( text ) {
			content.textContent = '';
			content.appendChild( ui.noResult( text ) );
		}

		function request( path, payload, done ) {
			loader.show();
			core.posPost( config.url + path, payload )
				.then( function ( result ) {
					loader.hide();
					if ( ! result || ! result.success ) {
						message( ( result && result.message ) || L.error );
						return;
					}
					done( result.data );
				} )
				.catch( function () {
					loader.hide();
					message( L.error );
				} );
		}

		function button( text, onClick, primary ) {
			var element = node( 'button', primary ? 'primary' : '', text );
			element.type = 'button';
			element.addEventListener( 'click', onClick );
			return element;
		}

		// Store and cashier are only for whoever sees the closings of everybody.
		function managerFilters() {
			if ( outlet || ! list.manager ) {
				return;
			}
			outlet = ui.select( [ [ '0', L.allOutlets ] ].concat( entries( list.outlets ) ), '0' );
			cashier = ui.select( [ [ '0', L.allCashiers ] ].concat( entries( list.cashiers ) ), '0' );
			if ( entries( list.outlets ).length > 1 ) {
				report.fields.appendChild( ui.reportField( L.outlet, outlet ) );
			}
			report.fields.appendChild( ui.reportField( L.cashier, cashier ) );
		}

		function drawList() {
			content.textContent = '';
			if ( list.manager ) {
				var actions = node( 'div', 'vfwoo-closing-actions' );
				actions.appendChild( button( L.day.replace( '%s', list.to_text ), function () {
					request( '/day', { date: list.to, outlet: outlet.value }, drawClosing );
				} ) );
				content.appendChild( actions );
			}
			if ( ! list.rows.length && ! list.open.length ) {
				content.appendChild( ui.noResult( L.empty ) );
				return;
			}
			var table = ui.reportTable( L.title, [ L.opened, L.closed, L.cashier, L.outlet, L.sales, L.net, L.expected, L.difference, L.warnings ] );
			function row( cells, onClick ) {
				var tr = node( 'tr', 'vfwoo-closing-open' );
				cells.forEach( function ( text, index ) {
					var td = node( 'td' );
					td.appendChild( index ? document.createTextNode( text ) : node( 'strong', '', text ) );
					tr.appendChild( td );
				} );
				tr.addEventListener( 'click', onClick );
				table.body.appendChild( tr );
			}
			list.open.forEach( function ( item ) {
				row( [ item.opened, L.open, item.cashier, item.outlet, '—', '—', '—', '—', '—' ], function () {
					request( '/preview', { drawer: item.drawer }, drawClosing );
				} );
			} );
			list.rows.forEach( function ( item ) {
				row( [
					item.opened,
					item.source === 'auto' ? L.auto : item.closed,
					item.cashier,
					item.outlet,
					String( item.count ),
					money( item.net, item.currency ),
					money( item.expected, item.currency ),
					item.difference === null ? L.notCounted : money( item.difference, item.currency ),
					item.warnings ? String( item.warnings ) : '—'
				], function () {
					show( item.id );
				} );
			} );
			content.appendChild( table.element );
			var pager = node( 'div', 'wkpos-paginition-wrapper' );
			ui.pager( pager, list, L.pager, function ( wanted ) {
				page = wanted;
				loadList();
			} );
			content.appendChild( pager );
		}

		function loadList( done ) {
			request( '', { from: from.value, to: to.value, outlet: outlet ? outlet.value : 0, cashier: cashier ? cashier.value : 0, page: page }, function ( data ) {
				list = data;
				from.value = data.from;
				to.value = data.to;
				managerFilters();
				if ( typeof done === 'function' ) {
					done();
				} else {
					drawList();
				}
			} );
		}

		function show( id ) {
			request( '/' + id, {}, drawClosing );
		}

		function drawClosing( closing ) {
			var d = closing.data;
			var head = heading( closing );
			content.textContent = '';

			var actions = node( 'div', 'vfwoo-closing-actions' );
			var paper = ui.select( [ [ 'ticket', L.ticket ], [ 'a4', L.a4 ] ], savedPaper() );
			paper.setAttribute( 'aria-label', L.paper );
			paper.addEventListener( 'change', function () {
				try {
					window.localStorage.setItem( PAPER_KEY, paper.value );
				} catch ( error ) {
					// Without storage it is just not remembered.
				}
			} );
			actions.appendChild( button( L.back, drawList ) );
			actions.appendChild( paper );
			actions.appendChild( button( L.print, function () {
				print( closing, paper.value );
			}, true ) );
			content.appendChild( actions );

			content.appendChild( ui.reportCards( [
				[ L.net, money( d.sales.net, d.currency ) ],
				[ L.count, d.sales.count ],
				[ L.expected, money( d.cash.expected, d.currency ) ],
				[ L.difference, d.cash.difference === null || closing.source === 'preview' ? L.notCounted : money( d.cash.difference, d.currency ) ]
			] ) );

			warnings( d ).forEach( function ( text ) {
				content.appendChild( ui.note( text ) );
			} );

			var grid = node( 'div', 'vfwoo-closing-tables' );
			grid.appendChild( drawTable( { title: head.title, head: [ L.closing, '' ], rows: head.lines.map( function ( item ) {
				return { cells: item };
			} ) } ) );
			var lists = [];
			sections( closing ).forEach( function ( section ) {
				if ( section.head.length > 5 ) {
					lists.push( section );
				} else {
					grid.appendChild( drawTable( section ) );
				}
			} );
			content.appendChild( grid );
			lists.forEach( function ( section ) {
				content.appendChild( drawTable( section ) );
			} );
			if ( d.note ) {
				content.appendChild( ui.note( L.note + ': ' + d.note ) );
			}
			content.appendChild( ui.note( L.legal ) );
		}

		openClosing = function ( id ) {
			pending = 0;
			loadList( function () {
				show( id );
			} );
		};
		if ( pending ) {
			openClosing( pending );
		} else {
			loadList();
		}
	}

	core.addScreen( {
		id: 'closing',
		path: '/cierres',
		title: L.menu,
		// A receipt with its lines.
		iconPaths: [ 'M5 3v18l2.3-1.6L9.7 21l2.3-1.6 2.3 1.6 2.4-1.6L19 21V3z', 'M8.5 8h7', 'M8.5 12h7', 'M8.5 16h4' ],
		build: build
	} );

	// After closing the drawer, offers its closing. Webkul sends here its own answer, with the id the bridge added.
	if ( core.hooks ) {
		core.hooks.addAction( 'wkwcpos_show_after_drawer_closed', 'vfwoo-webkul-pos-closing', function ( answer ) {
			var id = answer && Number( answer.vfwoo_closing );
			if ( ! id || ! window.jQuery || typeof window.jQuery.confirm !== 'function' ) {
				return;
			}
			window.jQuery.confirm( {
				title: L.askTitle,
				content: core.escapeHtml( L.askText ),
				buttons: {
					view: {
						text: L.askView,
						btnClass: 'pos-btn-primary',
						action: function () {
							var link = Array.prototype.filter.call( document.querySelectorAll( 'a.wkwcpos-menu-list' ), function ( item ) {
								return /\/cierres\/?$/.test( item.getAttribute( 'href' ) || '' );
							} )[ 0 ];
							if ( openClosing && document.querySelector( '.vfwoo-screen-closing' ) ) {
								openClosing( id );
							} else if ( link ) {
								pending = id;
								link.click();
							}
						}
					},
					skip: { text: L.askSkip, btnClass: 'btn-default', action: function () {} }
				}
			} );
		} );
	}
}() );
