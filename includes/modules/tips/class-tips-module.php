<?php
/**
 * "Propina" module: the tip of a sale, always apart from it.
 *
 * It is never a line, a fee or a tax: the order, its tax and its invoice are the same with or without a tip. It lives in
 * two metas of the order and in its own movement of the drawer.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Tips_Module {
	public const AMOUNT_META = '_vfwoo_pos_tip';
	public const METHOD_META = '_vfwoo_pos_tip_method';
	/**
	 * Set when a tip that was already charged did not pass the checks: the closing shows a notice.
	 */
	public const REVIEW_META = '_vfwoo_pos_tip_review';

	/**
	 * `transaction_for` of the drawer movement. The closing adds these apart from the sales.
	 */
	private const MOVEMENT = 'tip';

	public function __construct() {
		add_filter( 'wkwcpos_change_order_data_for_process', array( $this, 'read' ), 10, 2 );
		add_filter( 'wkwcpos_validate_pos_order_stock', array( $this, 'validate' ), 10, 2 );
		add_filter( 'wkwcpos_modify_creating_pos_order', array( $this, 'save' ), 10, 2 );
		add_filter( 'wkwcpos_modify_order_create_transaction', array( $this, 'drawer' ), 10, 5 );
		add_filter( 'vfwoo_webkul_order_block', array( $this, 'order_block' ), 10, 2 );
		add_filter( 'vfwoo_pdf_notes', array( $this, 'pdf_note' ), 10, 2 );
		add_action( 'woocommerce_admin_order_totals_after_total', array( $this, 'admin_row' ) );
	}

	/**
	 * Takes the tip out of what the register sent. `cents` is null when the amount is not valid.
	 *
	 * @param mixed $order_data Data Webkul creates the order with.
	 * @param mixed $sent       Order as sent by the register.
	 */
	public function read( $order_data, $sent = null ) {
		if ( ! is_array( $order_data ) || ! is_object( $sent ) || empty( $sent->vfwoo_tip ) ) {
			return $order_data;
		}
		$tip    = (array) $sent->vfwoo_tip;
		$amount = $tip['amount'] ?? '';
		$method = $tip['method'] ?? '';
		$total  = $tip['total'] ?? '';

		$order_data['vfwoo_tip'] = array(
			'cents'  => is_scalar( $amount ) && preg_match( '/^\d{1,7}(\.\d{1,2})?$/', (string) $amount ) ? self::cents( $amount ) : null,
			'method' => is_string( $method ) ? sanitize_text_field( $method ) : '',
			'total'  => is_numeric( $total ) ? self::cents( $total ) : null,
		);
		return $order_data;
	}

	/**
	 * Sales with connection: a wrong tip stops the sale before the order exists. Webkul does not run this filter for the
	 * sales made without connection, which are already charged.
	 *
	 * @param mixed $valid      True or WP_Error.
	 * @param mixed $order_data Data of read().
	 */
	public function validate( $valid, $order_data = null ) {
		$tip = is_array( $order_data ) ? ( $order_data['vfwoo_tip'] ?? null ) : null;
		if ( is_wp_error( $valid ) || ! $tip || 0 === $tip['cents'] ) {
			return $valid;
		}
		// The order has no total yet: neither what the register says it is, nor what was paid for it, can be less.
		$limits = array_filter( array( $tip['total'], self::cents( $order_data['tendered'] ?? 0 ) ), 'is_int' );
		if ( null === $tip['cents'] || $tip['cents'] > min( $limits ) ) {
			return new \WP_Error( 'vfwoo_tip_amount', __( 'El importe de la propina no es válido: no puede ser mayor que la venta. Vuelve al cobro y revísalo.', 'vfwoo-webkul-pos-bridge' ) );
		}
		if ( ! self::method_exists( $tip['method'] ) ) {
			return new \WP_Error( 'vfwoo_tip_method', __( 'La forma de pago de la propina no existe. Vuelve al cobro y revísala.', 'vfwoo-webkul-pos-bridge' ) );
		}
		return $valid;
	}

	/**
	 * Before the order is completed, so the ticket and the invoice PDF already have it. What is wrong at this point is
	 * already charged: it is saved and marked.
	 *
	 * @param mixed $order      Order being created; Webkul saves it next.
	 * @param mixed $order_data Data of read().
	 */
	public function save( $order, $order_data = null ) {
		$tip = is_array( $order_data ) ? ( $order_data['vfwoo_tip'] ?? null ) : null;
		if ( ! $order instanceof \WC_Order || ! $tip || 0 === $tip['cents'] ) {
			return $order;
		}
		$known = self::method_exists( $tip['method'] );
		if ( null !== $tip['cents'] ) {
			$order->update_meta_data( self::AMOUNT_META, wc_format_decimal( $tip['cents'] / 100, 2 ) );
			$order->update_meta_data( self::METHOD_META, $known ? $tip['method'] : 'cash' );
		}
		if ( null === $tip['cents'] || ! $known || $tip['cents'] > self::cents( $order->get_total() ) ) {
			$order->update_meta_data( self::REVIEW_META, '1' );
		}
		return $order;
	}

	/**
	 * Adds the tip to the movements Webkul writes in the drawer. A cancelled sale gives it back and a refunded one does
	 * not. It looks at what is already written, so changing the status many times never counts it twice.
	 *
	 * @param mixed $rows       Movements of the order.
	 * @param mixed $order_id   Order id.
	 * @param mixed $old_status Status before; empty for a new sale.
	 * @param mixed $new_status Status now.
	 * @param mixed $order      Order.
	 */
	public function drawer( $rows, $order_id, $old_status = '', $new_status = '', $order = null ) {
		$tip = $order instanceof \WC_Order ? self::of( $order ) : null;
		if ( ! is_array( $rows ) || ! $tip || 'refunded' === $new_status ) {
			return $rows;
		}
		$written = self::written( (int) $order_id );
		$undone  = in_array( $new_status, array( 'pending', 'failed', 'cancelled', 'draft' ), true );
		$cents   = ( $undone ? 0 : $tip['cents'] ) - $written;
		if ( ! $cents ) {
			return $rows;
		}

		// Same person, store and drawer as the movements of the sale (0: Webkul looks for the open drawer).
		$first  = $rows ? reset( $rows ) : array();
		$rows[] = array(
			'user_id'                => $first['user_id'] ?? get_current_user_id(),
			'outlet_id'              => $first['outlet_id'] ?? absint( $order->get_meta( '_wk_wc_pos_outlet', true ) ),
			'opening_drawer_id'      => $first['opening_drawer_id'] ?? 0,
			'order_transaction_id'   => (int) $order_id,
			'payment_transaction_id' => $first['payment_transaction_id'] ?? '',
			'payment_method'         => $tip['method'],
			'amount'                 => abs( $cents ) / 100,
			'transaction_type'       => $cents > 0 ? 'credit' : 'debit',
			'transaction_for'        => self::MOVEMENT,
			/* translators: %d: order number. */
			'note'                   => sprintf( $cents > 0 ? __( 'Propina del pedido %d', 'vfwoo-webkul-pos-bridge' ) : __( 'Propina devuelta del pedido %d', 'vfwoo-webkul-pos-bridge' ), (int) $order_id ),
		);
		return $rows;
	}

	/**
	 * Data for the ticket, in the sale and when it is printed again.
	 *
	 * @param mixed $block Block of the bridge.
	 * @param mixed $order Order.
	 */
	public function order_block( $block, $order = null ) {
		$tip = $order instanceof \WC_Order ? self::of( $order ) : null;
		if ( is_array( $block ) && $tip ) {
			$block['tip'] = array(
				'amount' => number_format( $tip['cents'] / 100, 2, '.', '' ),
				'method' => $tip['method'],
			);
		}
		return $block;
	}

	/**
	 * Notes of the invoice PDF. The note of the customer, if any, stays first. Credit notes do not carry the tip.
	 *
	 * @param mixed $notes    Notes.
	 * @param mixed $order_id Order or refund.
	 */
	public function pdf_note( $notes, $order_id = 0 ) {
		$order = wc_get_order( absint( $order_id ) );
		$tip   = $order instanceof \WC_Order ? self::of( $order ) : null;
		if ( ! $tip ) {
			return $notes;
		}
		/* translators: %s: amount of the tip. */
		$line = sprintf( __( 'Propina: %s (no incluida en el total de la factura)', 'vfwoo-webkul-pos-bridge' ), self::price( $tip['cents'], $order ) );
		return '' === trim( (string) $notes ) ? $line : $notes . "\n" . $line;
	}

	/**
	 * Row under the total of the order in the dashboard.
	 *
	 * @param mixed $order_id Order id.
	 */
	public function admin_row( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		$tip   = $order instanceof \WC_Order ? self::of( $order ) : null;
		if ( ! $tip ) {
			return;
		}
		echo '<tr><td class="label">' . esc_html__( 'Propina (aparte, sin IVA):', 'vfwoo-webkul-pos-bridge' ) . '</td><td width="1%"></td><td class="total">' . esc_html( self::price( $tip['cents'], $order ) ) . '</td></tr>';
	}

	/**
	 * @return array{cents:int,method:string}|null Tip of an order, or null.
	 */
	private static function of( \WC_Order $order ): ?array {
		$cents = self::cents( $order->get_meta( self::AMOUNT_META, true ) );
		return $cents > 0 ? array(
			'cents'  => $cents,
			'method' => (string) $order->get_meta( self::METHOD_META, true ),
		) : null;
	}

	/**
	 * Tip of an order already in the drawer movements, in cents: what came in minus what was given back.
	 */
	private static function written( int $order_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Webkul's table; its FLOAT amounts are read in cents.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT CAST( SUM( IF( transaction_type = 'credit', 1, -1 ) * ROUND( amount * 100 ) ) AS SIGNED ) FROM {$wpdb->prefix}woocommerce_pos_drawer_transactions WHERE order_transaction_id = %s AND transaction_for = %s", (string) $order_id, self::MOVEMENT ) );
	}

	/**
	 * Webkul always has "cash" and "card"; the rest are in its table.
	 */
	private static function method_exists( string $method ): bool {
		global $wpdb;
		if ( in_array( $method, array( 'cash', 'card' ), true ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Webkul's table.
		return '' !== $method && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}woocommerce_pos_payments WHERE payment_slug = %s LIMIT 1", $method ) );
	}

	private static function price( int $cents, \WC_Order $order ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $cents / 100, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * @param mixed $amount Amount.
	 */
	private static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Data for assets/js/modules/tips.js.
	 */
	public static function config(): array {
		return array(
			'tip'         => __( 'Propina', 'vfwoo-webkul-pos-bridge' ),
			'toCharge'    => __( 'A cobrar', 'vfwoo-webkul-pos-bridge' ),
			'amount'      => __( 'Importe', 'vfwoo-webkul-pos-bridge' ),
			'placeholder' => __( 'Importe de la propina', 'vfwoo-webkul-pos-bridge' ),
			'method'      => __( 'Forma de pago', 'vfwoo-webkul-pos-bridge' ),
			'auto'        => __( 'Como la venta', 'vfwoo-webkul-pos-bridge' ),
			'cash'        => __( 'Efectivo', 'vfwoo-webkul-pos-bridge' ),
			'close'       => __( 'Cerrar', 'vfwoo-webkul-pos-bridge' ),
			'remove'      => __( 'Quitar', 'vfwoo-webkul-pos-bridge' ),
			'apply'       => __( 'Aplicar', 'vfwoo-webkul-pos-bridge' ),
			'empty'       => __( 'Escribe el importe de la propina.', 'vfwoo-webkul-pos-bridge' ),
			/* translators: %s: total of the sale. */
			'tooBig'      => __( 'La propina no puede ser mayor que la venta (%s).', 'vfwoo-webkul-pos-bridge' ),
			/* translators: %s: amount left to pay. */
			'missing'     => __( 'Con la propina, faltan %s por cobrar.', 'vfwoo-webkul-pos-bridge' ),
			/* translators: 1: payment method, 2: amount. */
			'wrongMethod' => __( 'La propina se paga con «%1$s», pero ahí faltan %2$s.', 'vfwoo-webkul-pos-bridge' ),
			'onCancel'    => __( 'Si hay propina, también se devuelve.', 'vfwoo-webkul-pos-bridge' ),
			'onRefund'    => __( 'Si hay propina, no se devuelve.', 'vfwoo-webkul-pos-bridge' ),
		);
	}
}

new Tips_Module();
