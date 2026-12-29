<?php
/**
 * "Cierres" module: saves the closing of each drawer when it is closed and shows it in the POS.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-closing-store.php';
require_once __DIR__ . '/class-closing-builder.php';
require_once __DIR__ . '/class-closing-rest.php';

final class Closing_Module {
	/**
	 * Order meta: when the register made a sale without connection (Unix time).
	 */
	public const SOLD_AT_META = '_vfwoo_pos_sold_at';
	public const CRON         = 'vfwoo_webkul_closings';

	public function __construct() {
		Closing_Store::maybe_install();

		add_filter( 'rest_request_after_callbacks', array( $this, 'after_close' ), 20, 3 );
		add_filter( 'wkwcpos_change_order_data_for_process', array( $this, 'read_sold_at' ), 10, 2 );
		add_filter( 'wkwcpos_modify_creating_pos_order', array( $this, 'save_sold_at' ), 10, 2 );
		add_action( self::CRON, array( __CLASS__, 'catch_up' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		}
		new Closing_Rest();
	}

	/**
	 * After Webkul closes a drawer from the POS, saves its closing. If it fails, Webkul's closing is not affected: the
	 * error is logged and catch_up() tries again later.
	 *
	 * @param mixed            $response Webkul's answer.
	 * @param mixed            $handler  Handler.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function after_close( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $response;
		}
		$route = strtolower( untrailingslashit( $request->get_route() ) );
		if ( '/pos/v1/create-drawer-perday' !== $route && ( '/pos/v1/drawer' !== $route || 'closed' !== $request->get_param( 'type' ) ) ) {
			return $response;
		}
		$answer = $response instanceof \WP_REST_Response ? $response->get_data() : $response;
		if ( ! is_array( $answer ) || empty( $answer['success'] ) ) {
			return $response;
		}

		$form = array();
		if ( is_string( $request->get_param( 'drawer' ) ) ) {
			parse_str( $request->get_param( 'drawer' ), $form );
		}
		$counted = $form['actual_closing_amount'] ?? null;
		$counted = is_numeric( $counted ) ? (int) round( (float) $counted * 100 ) : null;

		try {
			$drawer = Closing_Store::just_closed( absint( $request->get_param( 'logged_in_user_id' ) ), time() - 2 * MINUTE_IN_SECONDS );
			if ( $drawer ) {
				$answer['vfwoo_closing'] = Closing_Store::save( $drawer, 'register', $counted );
				if ( $response instanceof \WP_REST_Response ) {
					$response->set_data( $answer );
				} else {
					$response = $answer;
				}
			}
		} catch ( \Throwable $error ) {
			self::log( $error );
		}
		return $response;
	}

	/**
	 * Saves the closings of the drawers the system closed on its own.
	 */
	public static function catch_up( $limit = 20 ): void {
		foreach ( Closing_Store::without_closing( absint( $limit ) ? absint( $limit ) : 20 ) as $drawer ) {
			try {
				Closing_Store::save( $drawer, 'auto' );
			} catch ( \Throwable $error ) {
				self::log( $error, (int) $drawer['id'] );
			}
		}
	}

	/**
	 * A sale without connection reaches the server later, with the time of the register in `order_date`.
	 *
	 * @param mixed $order_data Data Webkul creates the order with.
	 * @param mixed $sent       Order as sent by the register.
	 */
	public function read_sold_at( $order_data, $sent = null ) {
		if ( is_array( $order_data ) && ! empty( $order_data['offline_id'] ) && is_object( $sent ) && isset( $sent->order_date ) && is_string( $sent->order_date ) ) {
			$time = strtotime( $sent->order_date );
			// The clock of the device may be wrong: nothing in the future or older than a month.
			if ( $time && $time <= time() + 5 * MINUTE_IN_SECONDS && $time >= time() - 30 * DAY_IN_SECONDS ) {
				$order_data['vfwoo_sold_at'] = $time;
			}
		}
		return $order_data;
	}

	/**
	 * @param mixed $order      Order being created; Webkul saves it next.
	 * @param mixed $order_data Data of read_sold_at().
	 */
	public function save_sold_at( $order, $order_data = null ) {
		if ( $order instanceof \WC_Order && is_array( $order_data ) && ! empty( $order_data['vfwoo_sold_at'] ) ) {
			$order->update_meta_data( self::SOLD_AT_META, (string) absint( $order_data['vfwoo_sold_at'] ) );
		}
		return $order;
	}

	/**
	 * Webkul's "orders" way of closing does not count everything the drawer moves.
	 */
	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'vfwoo-webkul-pos-bridge' !== $page || ! current_user_can( 'manage_woocommerce' ) || 'orders' !== get_option( '_pos_drawer_close_type', 'orders' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Cierre de caja: Webkul calcula el efectivo esperado a partir de los pedidos y solo deja cerrar si hay ventas. Para que cuente todos los movimientos del cajón (entradas, salidas y propinas), cambia en los ajustes de la caja el tipo de cierre a «transacciones». El cierre del bridge ya los cuenta.', 'vfwoo-webkul-pos-bridge' ) . '</p></div>';
	}

	private static function log( \Throwable $error, int $drawer_id = 0 ): void {
		wc_get_logger()->error( sprintf( 'Closing of drawer %d: %s (%s:%d)', $drawer_id, $error->getMessage(), basename( $error->getFile() ), $error->getLine() ), array( 'source' => 'vfwoo-webkul-pos-bridge' ) );
	}

	/**
	 * Data for assets/js/modules/closing.js.
	 */
	public static function config(): array {
		return array(
			'url'    => esc_url_raw( rest_url( 'vfwoo-webkul/v1/closings' ) ),
			'labels' => array(
				'menu'            => __( 'Cierres', 'vfwoo-webkul-pos-bridge' ),
				'title'           => __( 'Cierres de caja', 'vfwoo-webkul-pos-bridge' ),
				'from'            => __( 'Desde', 'vfwoo-webkul-pos-bridge' ),
				'to'              => __( 'Hasta', 'vfwoo-webkul-pos-bridge' ),
				'outlet'          => __( 'Tienda', 'vfwoo-webkul-pos-bridge' ),
				'allOutlets'      => __( 'Todas las tiendas', 'vfwoo-webkul-pos-bridge' ),
				'cashier'         => __( 'Cajero', 'vfwoo-webkul-pos-bridge' ),
				'allCashiers'     => __( 'Todos los cajeros', 'vfwoo-webkul-pos-bridge' ),
				'filter'          => __( 'Filtrar', 'vfwoo-webkul-pos-bridge' ),
				'loading'         => __( 'Cargando…', 'vfwoo-webkul-pos-bridge' ),
				'error'           => __( 'No se han podido cargar los datos.', 'vfwoo-webkul-pos-bridge' ),
				'empty'           => __( 'No hay cierres en este periodo.', 'vfwoo-webkul-pos-bridge' ),
				'back'            => __( 'Volver a la lista', 'vfwoo-webkul-pos-bridge' ),
				/* translators: %s: date. */
				'day'             => __( 'Día de la tienda: %s', 'vfwoo-webkul-pos-bridge' ),
				'print'           => __( 'Imprimir', 'vfwoo-webkul-pos-bridge' ),
				'paper'           => __( 'Papel', 'vfwoo-webkul-pos-bridge' ),
				'ticket'          => __( 'Ticket (80 mm)', 'vfwoo-webkul-pos-bridge' ),
				'a4'              => __( 'A4', 'vfwoo-webkul-pos-bridge' ),
				'closing'         => __( 'Cierre de caja', 'vfwoo-webkul-pos-bridge' ),
				'dayTitle'        => __( 'Cierre del día', 'vfwoo-webkul-pos-bridge' ),
				'preview'         => __( 'Hasta ahora (provisional)', 'vfwoo-webkul-pos-bridge' ),
				'open'            => __( 'Abierta', 'vfwoo-webkul-pos-bridge' ),
				'auto'            => __( 'Cerrada automáticamente, sin recuento', 'vfwoo-webkul-pos-bridge' ),
				'opened'          => __( 'Apertura', 'vfwoo-webkul-pos-bridge' ),
				'closed'          => __( 'Cierre', 'vfwoo-webkul-pos-bridge' ),
				'firstSale'       => __( 'Primera venta', 'vfwoo-webkul-pos-bridge' ),
				'lastSale'        => __( 'Última venta', 'vfwoo-webkul-pos-bridge' ),
				'hoursOpen'       => __( 'Horas de caja', 'vfwoo-webkul-pos-bridge' ),
				'untilLast'       => __( 'hasta la última venta', 'vfwoo-webkul-pos-bridge' ),
				'sales'           => __( 'Ventas', 'vfwoo-webkul-pos-bridge' ),
				'count'           => __( 'Número de ventas', 'vfwoo-webkul-pos-bridge' ),
				'gross'           => __( 'Ventas antes de descuentos', 'vfwoo-webkul-pos-bridge' ),
				'offers'          => __( 'Ofertas', 'vfwoo-webkul-pos-bridge' ),
				'coupons'         => __( 'Cupones', 'vfwoo-webkul-pos-bridge' ),
				'lineDiscounts'   => __( 'Descuentos en productos', 'vfwoo-webkul-pos-bridge' ),
				'generalDiscount' => __( 'Descuento general', 'vfwoo-webkul-pos-bridge' ),
				'surcharges'      => __( 'Recargos', 'vfwoo-webkul-pos-bridge' ),
				'sold'            => __( 'Total vendido', 'vfwoo-webkul-pos-bridge' ),
				/* translators: %d: number of orders. */
				'cancelled'       => __( 'Anulado (%d)', 'vfwoo-webkul-pos-bridge' ),
				/* translators: %d: number of orders. */
				'refunded'        => __( 'Devuelto (%d)', 'vfwoo-webkul-pos-bridge' ),
				'net'             => __( 'Ventas netas', 'vfwoo-webkul-pos-bridge' ),
				'average'         => __( 'Venta media', 'vfwoo-webkul-pos-bridge' ),
				'unmatched'       => __( 'Diferencia entre pedidos y cobros', 'vfwoo-webkul-pos-bridge' ),
				'cash'            => __( 'Efectivo', 'vfwoo-webkul-pos-bridge' ),
				'openingAmount'   => __( 'Importe de apertura', 'vfwoo-webkul-pos-bridge' ),
				'cashSales'       => __( 'Ventas en efectivo', 'vfwoo-webkul-pos-bridge' ),
				'cashReturns'     => __( 'Anulado y devuelto en efectivo', 'vfwoo-webkul-pos-bridge' ),
				'cashIn'          => __( 'Entradas de efectivo', 'vfwoo-webkul-pos-bridge' ),
				'cashOut'         => __( 'Salidas de efectivo', 'vfwoo-webkul-pos-bridge' ),
				'cashTips'        => __( 'Propinas en efectivo', 'vfwoo-webkul-pos-bridge' ),
				'expected'        => __( 'Efectivo esperado', 'vfwoo-webkul-pos-bridge' ),
				'counted'         => __( 'Efectivo contado', 'vfwoo-webkul-pos-bridge' ),
				'difference'      => __( 'Diferencia', 'vfwoo-webkul-pos-bridge' ),
				'notCounted'      => __( 'Sin recuento', 'vfwoo-webkul-pos-bridge' ),
				'methods'         => __( 'Formas de pago', 'vfwoo-webkul-pos-bridge' ),
				'method'          => __( 'Forma de pago', 'vfwoo-webkul-pos-bridge' ),
				'returned'        => __( 'Devuelto', 'vfwoo-webkul-pos-bridge' ),
				'manual'          => __( 'Entradas y salidas', 'vfwoo-webkul-pos-bridge' ),
				'tips'            => __( 'Propinas', 'vfwoo-webkul-pos-bridge' ),
				'total'           => __( 'Total', 'vfwoo-webkul-pos-bridge' ),
				'tax'             => __( 'IVA', 'vfwoo-webkul-pos-bridge' ),
				'rate'            => __( 'Tipo', 'vfwoo-webkul-pos-bridge' ),
				'base'            => __( 'Base', 'vfwoo-webkul-pos-bridge' ),
				'quota'           => __( 'Cuota', 'vfwoo-webkul-pos-bridge' ),
				'extra'           => __( 'Recargo equiv.', 'vfwoo-webkul-pos-bridge' ),
				/* translators: %s: name of a tax or of a concept without tax. */
				'returnedOf'      => __( '%s · devuelto', 'vfwoo-webkul-pos-bridge' ),
				/* translators: %s: name of a concept. */
				'noTax'           => __( '%s (sin IVA)', 'vfwoo-webkul-pos-bridge' ),
				'products'        => __( 'Productos', 'vfwoo-webkul-pos-bridge' ),
				'unknown'         => __( 'Sin datos', 'vfwoo-webkul-pos-bridge' ),
				'rounding'        => __( 'Redondeo', 'vfwoo-webkul-pos-bridge' ),
				'categories'      => __( 'Tipos de producto', 'vfwoo-webkul-pos-bridge' ),
				'category'        => __( 'Categoría', 'vfwoo-webkul-pos-bridge' ),
				'noCategory'      => __( 'Sin categoría', 'vfwoo-webkul-pos-bridge' ),
				'freeProduct'     => __( 'Producto libre', 'vfwoo-webkul-pos-bridge' ),
				'units'           => __( 'Uds.', 'vfwoo-webkul-pos-bridge' ),
				'byHour'          => __( 'Ventas por hora', 'vfwoo-webkul-pos-bridge' ),
				'hour'            => __( 'Hora', 'vfwoo-webkul-pos-bridge' ),
				'amount'          => __( 'Importe', 'vfwoo-webkul-pos-bridge' ),
				'staff'           => __( 'Horas de cada cajero', 'vfwoo-webkul-pos-bridge' ),
				'otherDay'        => __( 'Ventas y devoluciones de otro momento', 'vfwoo-webkul-pos-bridge' ),
				'order'           => __( 'Pedido', 'vfwoo-webkul-pos-bridge' ),
				'soldOn'          => __( 'Fecha de la venta', 'vfwoo-webkul-pos-bridge' ),
				'online'          => __( 'Devoluciones hechas fuera de la caja (no están en el cierre)', 'vfwoo-webkul-pos-bridge' ),
				'date'            => __( 'Fecha', 'vfwoo-webkul-pos-bridge' ),
				'warnings'        => __( 'Avisos', 'vfwoo-webkul-pos-bridge' ),
				'note'            => __( 'Nota de cierre', 'vfwoo-webkul-pos-bridge' ),
				'netNote'         => __( 'Lo anulado y lo devuelto ya está restado.', 'vfwoo-webkul-pos-bridge' ),
				'countNote'       => __( 'Al cerrar, la caja ya trae un importe escrito, que puede no ser el correcto. La diferencia solo vale si se ha contado el efectivo.', 'vfwoo-webkul-pos-bridge' ),
				'legal'           => __( 'Documento interno de control. No es una factura ni sustituye a las facturas ni a su registro.', 'vfwoo-webkul-pos-bridge' ),
				'askTitle'        => __( 'Caja cerrada', 'vfwoo-webkul-pos-bridge' ),
				'askText'         => __( 'El cierre completo está guardado.', 'vfwoo-webkul-pos-bridge' ),
				'askView'         => __( 'Ver cierre', 'vfwoo-webkul-pos-bridge' ),
				'askSkip'         => __( 'Ahora no', 'vfwoo-webkul-pos-bridge' ),
				'pager'           => array(
					/* translators: 1: page, 2: number of pages, 3: number of closings. */
					'summary' => __( 'Página %1$s de %2$s · %3$s cierres', 'vfwoo-webkul-pos-bridge' ),
					'first'   => __( 'Primera página', 'vfwoo-webkul-pos-bridge' ),
					'prev'    => __( 'Anterior', 'vfwoo-webkul-pos-bridge' ),
					'next'    => __( 'Siguiente', 'vfwoo-webkul-pos-bridge' ),
					'last'    => __( 'Última página', 'vfwoo-webkul-pos-bridge' ),
				),
				// Texts of the warnings, by code. %order%, %other%, %amount%, %total% and %count% are replaced.
				'warning'         => array(
					'no_opening' => __( 'La caja se abrió sin importe de apertura.', 'vfwoo-webkul-pos-bridge' ),
					'currency'   => __( 'El pedido %order% está en otra moneda y no se ha sumado.', 'vfwoo-webkul-pos-bridge' ),
					'missing'    => __( 'El pedido %order% ya no existe. Su cobro (%amount%) está sumado, pero sin desglose.', 'vfwoo-webkul-pos-bridge' ),
					'unmatched'  => __( 'Pedido %order%: en la caja se apuntaron %amount% y el pedido es de %total%.', 'vfwoo-webkul-pos-bridge' ),
					'line_lost'  => __( 'Pedido %order%: un producto con un descuento muy grande se guardó a 0. La caja pudo cobrar %amount% más de lo que dice el pedido.', 'vfwoo-webkul-pos-bridge' ),
					'tip_review' => __( 'Pedido %order%: revisa la propina (%amount%). Se cobró sin conexión con un importe o una forma de pago que no cuadran.', 'vfwoo-webkul-pos-bridge' ),
					'offer_review' => __( 'Pedido %order%: revisa las ofertas. Se cobró sin conexión con un descuento que no coincide con las ofertas de ese momento.', 'vfwoo-webkul-pos-bridge' ),
					'duplicate'  => __( 'Los pedidos %order% y %other% parecen la misma venta sin conexión, enviada dos veces.', 'vfwoo-webkul-pos-bridge' ),
					'still_open' => __( 'Hay cajas de este día sin cerrar: %count%. Sus ventas no están sumadas.', 'vfwoo-webkul-pos-bridge' ),
				),
			),
		);
	}
}

new Closing_Module();
