<?php
/**
 * REST routes of the "Cierres" screen. A cashier reads their own closings; managers and administrators, all of them.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Closing_Rest {
	private const PER_PAGE = 20;
	private const MAX_DAYS = 366;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$routes = array(
			'/closings'               => 'index',
			'/closings/preview'       => 'preview',
			'/closings/day'           => 'day',
			'/closings/(?P<id>\d+)' => 'show',
		);
		foreach ( $routes as $route => $method ) {
			register_rest_route(
				'vfwoo-webkul/v1',
				$route,
				array(
					'methods'             => 'POST',
					'permission_callback' => '__return_true', // Authenticated inside with Webkul's POS session.
					'callback'            => function ( \WP_REST_Request $request ) use ( $method ) {
						if ( ! Pos_Auth::is_valid( $request->get_param( 'logged_in_user_id' ) ) ) {
							return Pos_Auth::unauthorized();
						}
						return $this->$method( $request, absint( $request->get_param( 'logged_in_user_id' ) ) );
					},
				)
			);
		}
	}

	private function index( \WP_REST_Request $request, int $user_id ) {
		$all    = Profiles::can_manage( $user_id );
		$today  = wp_date( 'Y-m-d' );
		$from   = $request->get_param( 'from' );
		$to     = $request->get_param( 'to' );
		$from   = $from ? $from : wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS );
		$to     = $to ? $to : $today;
		$filter = $this->range( $from, $to );
		if ( ! $filter ) {
			return self::error( 400, __( 'Fechas no válidas. El periodo máximo es de un año.', 'vfwoo-webkul-pos-bridge' ) );
		}
		$filter['outlet'] = $all ? absint( $request->get_param( 'outlet' ) ) : 0;
		$filter['user']   = $all ? absint( $request->get_param( 'cashier' ) ) : $user_id;

		Closing_Module::catch_up( 5 );

		$page  = max( 1, absint( $request->get_param( 'page' ) ) );
		$found = Closing_Store::find( $filter, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$open  = 1 === $page ? Closing_Store::open_drawers( $filter ) : array();
		$names = Closing_Store::outlets();

		return self::ok(
			array(
				'from'     => $from,
				'to'       => $to,
				'to_text'  => $this->text( $filter['to'], 'd/m/Y', -1 ),
				'manager'  => $all,
				'outlets'  => $all ? $names : array(),
				'cashiers' => $all ? $this->cashiers() : array(),
				'open'     => array_map(
					function ( array $drawer ) use ( $names ): array {
						return array(
							'drawer'  => (int) $drawer['id'],
							'opened'  => $this->text( $drawer['opened_at'] ),
							'cashier' => $this->user_name( (int) $drawer['opened_by'] ),
							'outlet'  => $names[ (int) $drawer['outlet_id'] ] ?? '',
						);
					},
					$open
				),
				'rows'     => array_map( array( $this, 'summary' ), $found['rows'] ),
				'page'     => $page,
				'pages'    => (int) ceil( $found['total'] / self::PER_PAGE ),
				'total'    => $found['total'],
			)
		);
	}

	private function show( \WP_REST_Request $request, int $user_id ) {
		$row = Closing_Store::get( absint( $request->get_param( 'id' ) ) );
		if ( ! Profiles::can_manage( $user_id ) && ( ! $row || (int) $row['user_id'] !== $user_id ) ) {
			return self::denied();
		}
		if ( ! $row ) {
			return self::error( 404, __( 'Ese cierre no existe.', 'vfwoo-webkul-pos-bridge' ) );
		}
		return self::ok( array( 'id' => (int) $row['id'], 'source' => $row['source'], 'data' => $this->with_texts( $row['data'] ) ) );
	}

	/**
	 * What an open drawer adds up to so far. It is not saved.
	 */
	private function preview( \WP_REST_Request $request, int $user_id ) {
		$drawer = Closing_Store::drawer( absint( $request->get_param( 'drawer' ) ) );
		if ( ! Profiles::can_manage( $user_id ) && ( ! $drawer || (int) $drawer['opened_by'] !== $user_id ) ) {
			return self::denied();
		}
		if ( ! $drawer || 'closed' === $drawer['status'] ) {
			return self::error( 404, __( 'Esa caja ya está cerrada. Vuelve a la lista para ver su cierre.', 'vfwoo-webkul-pos-bridge' ) );
		}
		return self::ok( array( 'id' => 0, 'source' => 'preview', 'data' => $this->with_texts( Closing_Builder::build( $drawer, 'preview' ) ) ) );
	}

	/**
	 * The day of the store: the sum of the closings of the drawers opened that day.
	 */
	private function day( \WP_REST_Request $request, int $user_id ) {
		if ( ! Profiles::can_manage( $user_id ) ) {
			return self::denied();
		}
		$date   = $request->get_param( 'date' );
		$filter = $this->range( $date, $date );
		if ( ! $filter ) {
			return self::error( 400, __( 'Fecha no válida.', 'vfwoo-webkul-pos-bridge' ) );
		}
		$filter['outlet'] = absint( $request->get_param( 'outlet' ) );
		$filter['user']   = 0;

		Closing_Module::catch_up( 5 );

		$rows = array_reverse( Closing_Store::find( $filter, 200 )['rows'] );
		$open = Closing_Store::open_drawers( $filter );
		$data = Closing_Builder::merge( array_column( $rows, 'data' ) );
		if ( $open ) {
			$data['warnings'][] = array( 'code' => 'still_open', 'count' => count( $open ) );
		}
		$names          = Closing_Store::outlets();
		$data['outlet'] = $filter['outlet'] ? ( $names[ $filter['outlet'] ] ?? '' ) : __( 'Todas las tiendas', 'vfwoo-webkul-pos-bridge' );
		$data['day']    = $this->text( $filter['from'], 'd/m/Y' );
		$data['staff']  = array_map( array( $this, 'summary' ), $rows );
		$data['online'] = $this->online_refunds( $filter );

		return self::ok( array( 'id' => 0, 'source' => 'day', 'data' => $this->with_texts( $data ) ) );
	}

	/**
	 * Refunds of POS sales made from WooCommerce and not from the POS: they do not touch the drawer.
	 */
	private function online_refunds( array $filter ): array {
		global $wpdb;
		$refunds = wc_get_orders(
			array(
				'type'         => 'shop_order_refund',
				'limit'        => 200,
				'date_created' => strtotime( $filter['from'] . ' UTC' ) . '...' . ( strtotime( $filter['to'] . ' UTC' ) - 1 ),
			)
		);
		$out     = array();
		foreach ( $refunds as $refund ) {
			$order  = wc_get_order( $refund->get_parent_id() );
			$outlet = $order instanceof \WC_Order ? absint( $order->get_meta( '_wk_wc_pos_outlet', true ) ) : 0;
			if ( ! $outlet || ( $filter['outlet'] && $filter['outlet'] !== $outlet ) ) {
				continue;
			}
			$at = $refund->get_date_created()->getTimestamp();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Webkul's table.
			$in_pos = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}woocommerce_pos_drawer_transactions WHERE order_transaction_id = %s AND transaction_for = 'order' AND transaction_type = 'debit' AND created_at BETWEEN %s AND %s LIMIT 1", $order->get_id(), gmdate( 'Y-m-d H:i:s', $at - 5 ), gmdate( 'Y-m-d H:i:s', $at + 2 * MINUTE_IN_SECONDS ) ) );
			if ( ! $in_pos ) {
				$out[] = array(
					'order'  => $order->get_order_number(),
					'date'   => gmdate( 'Y-m-d H:i:s', $at ),
					'amount' => (int) round( (float) $refund->get_amount() * 100 ),
				);
			}
		}
		return $out;
	}

	/**
	 * One line of the list and of the table of cashiers.
	 */
	private function summary( array $row ): array {
		$data = $row['data'];
		return array(
			'id'         => (int) $row['id'],
			'source'     => $row['source'],
			'opened'     => $this->text( $row['opened_at'] ),
			'closed'     => $this->text( $row['closed_at'] ),
			'first_sale' => $this->text( $data['shift']['first_sale'] ?? '', 'H:i' ),
			'last_sale'  => $this->text( $data['shift']['last_sale'] ?? '', 'H:i' ),
			'hours'      => $this->hours( (int) ( $data['shift']['seconds'] ?? 0 ) ),
			'cashier'    => (string) ( $data['cashier'] ?? '' ),
			'outlet'     => (string) ( $data['outlet'] ?? '' ),
			'currency'   => (string) ( $data['currency'] ?? '' ),
			'count'      => (int) ( $data['sales']['count'] ?? 0 ),
			'net'        => (int) ( $data['sales']['net'] ?? 0 ),
			'expected'   => (int) ( $data['cash']['expected'] ?? 0 ),
			'counted'    => $data['cash']['counted'] ?? null,
			'difference' => $data['cash']['difference'] ?? null,
			'warnings'   => count( $data['warnings'] ?? array() ),
		);
	}

	/**
	 * The dates are saved in UTC: they are sent also as text in the time zone of the site.
	 */
	private function with_texts( array $data ): array {
		foreach ( array( 'opened', 'closed', 'first_sale', 'last_sale' ) as $key ) {
			if ( isset( $data['shift'][ $key ] ) ) {
				$data['shift'][ $key ] = $this->text( $data['shift'][ $key ] );
			}
		}
		if ( isset( $data['shift']['seconds'] ) ) {
			$data['shift']['hours'] = $this->hours( (int) $data['shift']['seconds'] );
		}
		foreach ( array( 'other_day', 'online' ) as $list ) {
			foreach ( $data[ $list ] ?? array() as $index => $row ) {
				$data[ $list ][ $index ]['date'] = $this->text( $row['date'] );
			}
		}
		return $data;
	}

	private function text( string $utc, string $format = 'd/m/Y H:i', int $shift = 0 ): string {
		$time = '' === $utc ? false : strtotime( $utc . ' UTC' );
		return $time ? (string) wp_date( $format, $time + $shift ) : '';
	}

	private function hours( int $seconds ): string {
		$minutes = (int) round( $seconds / MINUTE_IN_SECONDS );
		/* translators: 1: hours, 2: minutes. */
		return sprintf( __( '%1$d h %2$02d min', 'vfwoo-webkul-pos-bridge' ), intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * @param mixed $from First day (Y-m-d) in the time zone of the site.
	 * @param mixed $to   Last day.
	 * @return array{from:string,to:string,outlet:int,user:int}|null UTC, `to` not included.
	 */
	private function range( $from, $to ): ?array {
		$days = array();
		foreach ( array( $from, $to ) as $day ) {
			$date = is_string( $day ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() ) : false;
			if ( ! $date || $date->format( 'Y-m-d' ) !== $day ) {
				return null;
			}
			$days[] = $date;
		}
		$end = $days[1]->modify( '+1 day' );
		if ( $end <= $days[0] || $days[0]->modify( '+' . self::MAX_DAYS . ' days' ) < $days[1] ) {
			return null;
		}
		return array(
			'from'   => gmdate( 'Y-m-d H:i:s', $days[0]->getTimestamp() ),
			'to'     => gmdate( 'Y-m-d H:i:s', $end->getTimestamp() ),
			'outlet' => 0,
			'user'   => 0,
		);
	}

	private function cashiers(): array {
		$names = array();
		foreach ( Closing_Store::cashier_ids() as $id ) {
			$names[ $id ] = $this->user_name( $id );
		}
		return $names;
	}

	private function user_name( int $id ): string {
		$user = get_userdata( $id );
		return $user ? $user->display_name : '#' . $id;
	}

	private static function ok( array $data ): array {
		return array( 'success' => true, 'data' => $data );
	}

	private static function denied(): \WP_REST_Response {
		return self::error( 403, __( 'Tu perfil no permite ver este cierre.', 'vfwoo-webkul-pos-bridge' ) );
	}

	private static function error( int $status, string $message ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'success' => false, 'status' => $status, 'message' => $message ), $status );
	}
}
