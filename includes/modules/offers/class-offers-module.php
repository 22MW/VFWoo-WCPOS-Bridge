<?php
/**
 * "Ofertas" module: offers such as 3 for 2 that the register applies on its own.
 *
 * The register shows the discount in the cart, but the one that counts is worked out here again. It goes in the total of
 * the line, never as one of Webkul's line discounts (they save the line as 0 when they are very big).
 * Without active offers, and with a cart that has none, nothing of the order is touched.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-offers-calc.php';
require_once __DIR__ . '/class-offers-store.php';
require_once __DIR__ . '/class-offers-admin.php';

final class Offers_Module {
	/**
	 * On the line: id, name, discount (with tax) and items, the same by offer. The closing reads the discount.
	 */
	public const LINE_META  = '_vfwoo_offer';
	public const ORDER_META = '_vfwoo_offers';
	/**
	 * Set when a sale without connection was charged with a discount that is not the one of its offers.
	 */
	public const REVIEW_META = '_vfwoo_offers_review';

	/**
	 * Lines of the order being created that have a discount, with its data. It is not kept in the line itself, which
	 * comes from the register.
	 */
	private \SplObjectStorage $lines;

	/**
	 * Data for the order line WooCommerce saves next.
	 */
	private ?array $next = null;

	public function __construct() {
		$this->lines = new \SplObjectStorage();

		add_filter( 'wkwcpos_change_order_data_for_process', array( $this, 'read' ), 20, 2 );
		add_filter( 'wkwcpos_validate_pos_order_stock', array( $this, 'validate' ), 10, 2 );
		add_filter( 'wkwcpos_modify_args_in_add_product', array( $this, 'reduce' ), 10, 2 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'mark' ) );
		add_filter( 'wkwcpos_modify_creating_pos_order', array( $this, 'save' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'coupon_prices' ), 10, 3 );
		add_filter( 'vfwoo_webkul_order_block', array( $this, 'order_block' ), 10, 2 );
		add_filter( 'get_order_item_meta_data', array( $this, 'line_text' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		new Offers_Admin();
	}

	/**
	 * Works out the offers again and gives every line its amount without them: Webkul would take a lower one for a price
	 * changed by the cashier.
	 *
	 * @param mixed $order_data Data Webkul creates the order with.
	 * @param mixed $sent       Order as sent by the register.
	 */
	public function read( $order_data, $sent = null ) {
		$this->lines = new \SplObjectStorage();
		$this->next  = null;
		if ( ! is_array( $order_data ) || empty( $order_data['cart'] ) || ! ( is_array( $order_data['cart'] ) || is_object( $order_data['cart'] ) ) ) {
			return $order_data;
		}
		$lines = array_filter( (array) $order_data['cart'], 'is_object' );
		$rev   = 0;
		foreach ( $lines as $line ) {
			$mark = isset( $line->vfwoo_offer ) ? (array) $line->vfwoo_offer : null;
			$rev  = $mark ? max( $rev, absint( $mark['rev'] ?? 0 ), 1 ) : $rev;
		}
		$offline = ! empty( $order_data['offline_id'] );
		$offers  = $offline ? ( $rev ? Offers_Store::active( $rev ) : array() ) : Offers_Store::active();
		if ( ! $rev && ! $offers ) {
			return $order_data;
		}

		$wrong  = false;
		$names  = array_column( (array) $offers, 'name', 'id' );
		$wanted = Offers_Calc::run( (array) $offers, $lines, $offline ? self::sold_at( $sent ) : time() );
		foreach ( $lines as $index => $line ) {
			$row = $wanted[ $index ] ?? array( 'discount' => 0, 'items' => array() );
			if ( ! $row['discount'] && ! isset( $line->vfwoo_offer ) ) {
				continue;
			}
			$full = Offers_Calc::cents( self::number( $line->uf ?? 0 ) * self::number( $line->quantity ?? 0 ) );
			$took = $full - Offers_Calc::cents( self::number( $line->uf_total ?? 0 ) );
			if ( abs( $took - $row['discount'] ) > 1 ) {
				$wrong = true;
				// Without connection the customer already paid that; never less than nothing nor more than the line.
				$row = array( 'discount' => max( 0, min( $took, $full ) ), 'items' => array() );
			}
			$line->uf_total = number_format( $full / 100, 2, '.', '' );
			if ( $row['discount'] ) {
				$this->lines[ $line ] = self::line_data( $row, $names ) + array( 'cents' => $row['discount'], 'full' => $full );
			}
		}
		$order_data['vfwoo_offers'] = array( 'wrong' => $wrong );
		return $order_data;
	}

	/**
	 * Sales with connection: the offers changed, or the discount is not the one that belongs. Webkul does not run this
	 * filter for the sales made without connection, which are already charged.
	 *
	 * @param mixed $valid      True or WP_Error.
	 * @param mixed $order_data Data of read().
	 */
	public function validate( $valid, $order_data = null ) {
		if ( is_wp_error( $valid ) || ! is_array( $order_data ) || empty( $order_data['vfwoo_offers']['wrong'] ) ) {
			return $valid;
		}
		return new \WP_Error( 'vfwoo_offers_changed', self::changed_text() );
	}

	/**
	 * Takes the discount off the total of the line; its subtotal stays, and WooCommerce works out the tax.
	 *
	 * @param mixed $argument Product, quantity and amounts of the order line.
	 * @param mixed $line     Line of the cart.
	 */
	public function reduce( $argument, $line = null ) {
		$this->next = null;
		if ( ! is_object( $line ) || ! isset( $this->lines[ $line ] ) || ! isset( $argument['args']['subtotal'] ) ) {
			return $argument;
		}
		$data     = $this->lines[ $line ];
		$quantity = self::number( $line->quantity );
		// The price Webkul has just used, which can be the one of the store instead of the one of the register.
		$price = self::number( $line->special ?? 0 );
		$price = $price > 0 ? $price : self::number( $line->price ?? 0 );
		$price = $price > 0 ? $price : self::number( $line->uf ?? 0 );
		$full  = $price * $quantity;
		if ( $full <= 0 ) {
			return $argument;
		}
		$argument['args']['total'] = max( 0, $argument['args']['subtotal'] * ( 1 - $data['cents'] / 100 / $full ) );
		// Webkul works out the coupons with this price: 10 % of what is left, not of the price without the offer.
		$line->uf   = ( $data['full'] - $data['cents'] ) / 100 / $quantity;
		$this->next = array_diff_key( $data, array( 'cents' => 0, 'full' => 0 ) );
		return $argument;
	}

	/**
	 * Right after reduce(), when WooCommerce saves that line.
	 *
	 * @param mixed $item Order item.
	 */
	public function mark( $item ): void {
		if ( $this->next && $item instanceof \WC_Order_Item_Product ) {
			$item->update_meta_data( self::LINE_META, $this->next );
			$this->next = null;
		}
	}

	/**
	 * Before the order is completed.
	 *
	 * @param mixed $order      Order being created; Webkul saves it next.
	 * @param mixed $order_data Data of read().
	 */
	public function save( $order, $order_data = null ) {
		$this->next = null;
		if ( ! $order instanceof \WC_Order || ! is_array( $order_data ) || ! isset( $order_data['vfwoo_offers'] ) ) {
			return $order;
		}
		$with_tax = 'incl' === get_option( 'woocommerce_tax_display_cart' );
		$found    = array();
		foreach ( $order->get_items() as $item ) {
			$data = $item->get_meta( self::LINE_META, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			// A register that shows its prices without tax gives the discount without it too.
			if ( ! $with_tax && (float) $item->get_subtotal() > 0 ) {
				$factor           = 1 + (float) $item->get_subtotal_tax() / (float) $item->get_subtotal();
				$data['discount'] = self::decimal( Offers_Calc::cents( $data['discount'] * $factor ) );
				foreach ( $data['items'] as $key => $row ) {
					$data['items'][ $key ]['discount'] = self::decimal( Offers_Calc::cents( $row['discount'] * $factor ) );
				}
				$item->update_meta_data( self::LINE_META, $data );
				$item->save();
			}
			foreach ( $data['items'] as $row ) {
				$cents               = Offers_Calc::cents( $found[ $row['id'] ]['discount'] ?? 0 ) + Offers_Calc::cents( $row['discount'] );
				$found[ $row['id'] ] = array( 'discount' => self::decimal( $cents ) ) + $row;
			}
		}
		if ( $found ) {
			$order->update_meta_data( self::ORDER_META, array_values( $found ) );
		}
		if ( $order_data['vfwoo_offers']['wrong'] ) {
			$order->update_meta_data( self::REVIEW_META, '1' );
			$order->add_order_note( __( 'Ofertas: esta venta se cobró sin conexión con un descuento que no coincide con las ofertas de ese momento. Se ha guardado lo cobrado.', 'vfwoo-webkul-pos-bridge' ) );
		}
		return $order;
	}

	/**
	 * Webkul checks a coupon with the price of each product. With an offer, the coupon goes on what is left.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Handler.
	 * @param mixed $request  Request.
	 */
	public function coupon_prices( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || '/pos/v1/check-coupon' !== strtolower( untrailingslashit( $request->get_route() ) ) || ! is_array( $request->get_param( 'cart' ) ) ) {
			return $response;
		}
		$cart    = $request->get_param( 'cart' );
		$changed = false;
		foreach ( $cart as $index => $line ) {
			$quantity = is_array( $line ) && ! empty( $line['vfwoo_offer'] ) ? self::number( $line['quantity'] ?? 0 ) : 0;
			$total    = $quantity > 0 ? self::number( $line['uf_total'] ?? 0 ) : 0;
			if ( $quantity > 0 && $total >= 0 && $total < self::number( $line['uf'] ?? 0 ) * $quantity ) {
				$cart[ $index ]['uf'] = $total / $quantity;
				$changed              = true;
			}
		}
		if ( $changed ) {
			$request->set_param( 'cart', $cart );
		}
		return $response;
	}

	/**
	 * Data for the ticket. The amounts go without tax, like the lines and the coupons of Webkul's ticket.
	 *
	 * @param mixed $block Block of the bridge.
	 * @param mixed $order Order.
	 */
	public function order_block( $block, $order = null ) {
		if ( ! is_array( $block ) || ! $order instanceof \WC_Order || ! $order->get_meta( self::ORDER_META, true ) ) {
			return $block;
		}
		$found = array();
		foreach ( $order->get_items() as $item ) {
			$data = $item->get_meta( self::LINE_META, true );
			$full = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
			foreach ( is_array( $data ) && $full > 0 ? $data['items'] : array() as $row ) {
				$found[ $row['name'] ] = ( $found[ $row['name'] ] ?? 0 ) + $row['discount'] * (float) $item->get_subtotal() / $full;
			}
		}
		foreach ( $found as $name => $amount ) {
			$block['offers'][] = array( 'name' => (string) $name, 'amount' => self::decimal( Offers_Calc::cents( $amount ) ) );
		}
		return $block;
	}

	/**
	 * Name of the offer under its product, on the ticket and in the orders of the register.
	 *
	 * @param mixed $meta  Texts of the line.
	 * @param mixed $data  Data of the line.
	 * @param mixed $order Order.
	 * @param mixed $item  Line.
	 */
	public function line_text( $meta, $data = null, $order = null, $item = null ) {
		$offer = $item instanceof \WC_Order_Item_Product ? $item->get_meta( self::LINE_META, true ) : null;
		if ( is_array( $offer ) ) {
			$meta = is_array( $meta ) ? $meta : array();

			$meta[ __( 'Oferta', 'vfwoo-webkul-pos-bridge' ) ] = $offer['name'];
		}
		return $meta;
	}

	public function register_route(): void {
		register_rest_route(
			'vfwoo-webkul/v1',
			'/offers',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Authenticated inside with Webkul's POS session.
				'callback'            => static function ( \WP_REST_Request $request ) {
					if ( ! Pos_Auth::is_valid( $request->get_param( 'logged_in_user_id' ) ) ) {
						return Pos_Auth::unauthorized();
					}
					$data = self::for_register();
					if ( $data['hash'] === $request->get_param( 'hash' ) ) {
						unset( $data['offers'] );
					}
					return array( 'success' => true ) + $data;
				},
			)
		);
	}

	/**
	 * What a register needs to apply the offers. The products are already listed, so it does not depend on the categories
	 * of its own copy of the catalogue.
	 */
	private static function for_register(): array {
		$rev    = Offers_Store::current()['rev'];
		$offers = (array) Offers_Store::active();
		return array(
			'rev'    => $rev,
			'now'    => time(),
			'hash'   => md5( $rev . wp_json_encode( $offers ) ),
			'offers' => $offers,
		);
	}

	/**
	 * Data for assets/js/modules/offers.js.
	 */
	public static function config(): array {
		return self::for_register() + array(
			'url'     => esc_url_raw( rest_url( 'vfwoo-webkul/v1/offers' ) ),
			'offer'   => __( 'Oferta', 'vfwoo-webkul-pos-bridge' ),
			'changed' => self::changed_text(),
		);
	}

	private static function changed_text(): string {
		return __( 'Las ofertas han cambiado. Vuelve al carrito para actualizarlas; si el aviso se repite, recarga la caja.', 'vfwoo-webkul-pos-bridge' );
	}

	/**
	 * @param array $row   Row of Offers_Calc::run().
	 * @param array $names Names by offer id.
	 */
	private static function line_data( array $row, array $names ): array {
		$items = array();
		foreach ( $row['items'] ? $row['items'] : array( array( 'id' => 0, 'discount' => $row['discount'] ) ) as $item ) {
			$items[] = array(
				'id'       => $item['id'],
				'name'     => $names[ $item['id'] ] ?? __( 'Oferta', 'vfwoo-webkul-pos-bridge' ),
				'discount' => self::decimal( $item['discount'] ),
			);
		}
		return array(
			'id'       => $items[0]['id'],
			'name'     => implode( ', ', array_column( $items, 'name' ) ),
			'discount' => self::decimal( $row['discount'] ),
			'items'    => $items,
		);
	}

	/**
	 * Time of a sale made without connection. The clock of the device may be wrong: nothing in the future or older than a
	 * month.
	 *
	 * @param mixed $sent Order as sent by the register.
	 */
	private static function sold_at( $sent ): int {
		$time = is_object( $sent ) && isset( $sent->order_date ) && is_string( $sent->order_date ) ? strtotime( $sent->order_date ) : false;
		return $time && $time <= time() && $time >= time() - 30 * DAY_IN_SECONDS ? $time : time();
	}

	/**
	 * @param mixed $value Value sent by the register.
	 */
	private static function number( $value ): float {
		return is_numeric( $value ) ? (float) $value : 0.0;
	}

	private static function decimal( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}
}

new Offers_Module();
