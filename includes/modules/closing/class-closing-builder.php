<?php
/**
 * Calculates a closing from the movements of one drawer and the orders behind them.
 *
 * Money comes from Webkul's drawer movements (what was really taken); taxes, categories and discounts, from the
 * orders. Everything is added in whole cents, and what does not match is shown, never hidden.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Closing_Builder {
	/**
	 * Version of the shape of `data`.
	 */
	public const FORMAT = 1;

	/**
	 * Rounding differences bigger than this many cents are not rounding: they are shown as "no breakdown".
	 */
	private const ROUNDING = 5;

	/**
	 * Seconds between the pieces of one operation (order, refund and drawer movement).
	 */
	private const MARGIN = 120;

	private array $data;
	private int $start = 0;
	private string $day;
	private array $category_of = array();
	private array $sold        = array();

	/**
	 * @param array<string,mixed> $drawer  Row of Closing_Store::drawer().
	 * @param string              $source  'register', 'auto' or 'preview'.
	 * @param int|null            $counted Cash counted, in cents.
	 */
	public static function build( array $drawer, string $source, ?int $counted = null ): array {
		$builder       = new self();
		$builder->data = self::blank();
		return $builder->run( $drawer, $source, $counted );
	}

	/**
	 * Adds several closings into one (the day of the store).
	 *
	 * @param array<int,array<string,mixed>> $closings `data` of each closing.
	 */
	public static function merge( array $closings ): array {
		$total = self::blank();
		foreach ( $closings as $data ) {
			foreach ( array( 'cash', 'methods', 'sales', 'tax', 'no_tax', 'rounding', 'categories', 'hours' ) as $block ) {
				$total[ $block ] = self::add_up( $total[ $block ], $data[ $block ] ?? array() );
			}
			$total['other_day'] = array_merge( $total['other_day'], $data['other_day'] ?? array() );
			$total['warnings']  = array_merge( $total['warnings'], $data['warnings'] ?? array() );
		}
		return self::finish( $total, array_column( $closings, 'shift' ) );
	}

	private static function blank(): array {
		return array(
			'currency'   => get_woocommerce_currency(),
			'cashier'    => '',
			'outlet'     => '',
			'cash'       => array(
				'opening'    => 0,
				'sales'      => 0,
				'returns'    => 0,
				'in'         => 0,
				'out'        => 0,
				'tips'       => 0,
				'expected'   => 0,
				'counted'    => 0,
				'difference' => 0,
			),
			'methods'    => array(),
			'sales'      => array(
				'count'            => 0,
				'gross'            => 0,
				'offers'           => 0,
				'coupons'          => 0,
				'line_discounts'   => 0,
				'general_discount' => 0,
				'surcharges'       => 0,
				'total'            => 0,
				'cancelled_count'  => 0,
				'cancelled'        => 0,
				'refunded_count'   => 0,
				'refunded'         => 0,
				'net'              => 0,
				'valid_count'      => 0,
				'valid'            => 0,
				'average'          => 0,
				'unmatched'        => 0,
			),
			'tax'        => array(),
			'no_tax'     => array(),
			'rounding'   => self::two_sides(),
			'categories' => array(),
			'hours'      => array(),
			'shift'      => array(),
			'other_day'  => array(),
			'warnings'   => array(),
			'note'       => '',
		);
	}

	/**
	 * Amount sold and amount given back (cancelled or refunded), both positive.
	 */
	private static function two_sides(): array {
		return array(
			'sales'   => 0,
			'returns' => 0,
		);
	}

	private function run( array $drawer, string $source, ?int $counted ): array {
		$user_id = (int) $drawer['opened_by'];
		$user    = get_userdata( $user_id );
		$outlets = Closing_Store::outlets();
		$opened  = self::timestamp( $drawer['opened_at'] );
		$closed  = 'preview' === $source ? time() : self::timestamp( $drawer['closed_at'] );

		$this->data['cashier'] = $user ? $user->display_name : '#' . $user_id;
		$this->data['outlet']  = $outlets[ (int) $drawer['outlet_id'] ] ?? '#' . (int) $drawer['outlet_id'];
		$this->data['note']    = 'register' === $source ? (string) $drawer['closing_note'] : '';
		$this->day             = wp_date( 'Y-m-d', $opened );

		$movements = $this->movements( (int) $drawer['id'] );
		// "Later" drawers get their opening time when the amount is entered, maybe after the first sale.
		$this->start = $movements ? min( $opened, self::timestamp( $movements[0]['created_at'] ) ) : $opened;

		$operations = array_merge( $this->operations( $movements ), $this->free_sales( $user_id, $closed ) );
		$first      = null;
		$last       = null;
		foreach ( $operations as $operation ) {
			$at = $this->add_operation( $operation );
			if ( null !== $at && 'sale' === $operation['kind'] ) {
				$first = null === $first ? $at : min( $first, $at );
				$last  = null === $last ? $at : max( $last, $at );
			}
		}

		$cash             = $this->data['methods']['cash'] ?? self::method_row( '' );
		$opening          = (int) $drawer['opening_cents'];
		$expected         = $opening + $cash['sales'] - $cash['returns'] + $cash['in'] - $cash['out'] + $cash['tips'];
		$this->data['cash'] = array(
			'opening'    => $opening,
			'sales'      => $cash['sales'],
			'returns'    => $cash['returns'],
			'in'         => $cash['in'],
			'out'        => $cash['out'],
			'tips'       => $cash['tips'],
			'expected'   => $expected,
			'counted'    => $counted,
			'difference' => null === $counted ? null : $counted - $expected,
		);
		if ( 0 === $opening ) {
			$this->warn( 'no_opening' );
		}

		// Nobody knows when the cashier left if the system closed the drawer: the last sale is all there is.
		$end                 = 'auto' === $source ? max( $this->start, (int) $last ) : $closed;
		$this->data['shift'] = array(
			'opened'     => gmdate( 'Y-m-d H:i:s', $opened ),
			'closed'     => 'preview' === $source ? '' : gmdate( 'Y-m-d H:i:s', $closed ),
			'first_sale' => null === $first ? '' : gmdate( 'Y-m-d H:i:s', $first ),
			'last_sale'  => null === $last ? '' : gmdate( 'Y-m-d H:i:s', $last ),
			'seconds'    => max( 0, $end - $this->start ),
		);

		foreach ( $this->sold as $amount ) {
			++$this->data['sales']['valid_count'];
			$this->data['sales']['valid'] += $amount;
		}
		return self::finish( $this->data, array( $this->data['shift'] ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function movements( int $drawer_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Webkul's table; its FLOAT amounts are read in cents.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, order_transaction_id, payment_method, CAST( ROUND( amount * 100 ) AS SIGNED ) AS cents, transaction_type, transaction_for, note, created_at FROM {$wpdb->prefix}woocommerce_pos_drawer_transactions WHERE opening_drawer_id = %d ORDER BY id", $drawer_id ), ARRAY_A );
		if ( null === $rows || $wpdb->last_error ) {
			throw new \RuntimeException( 'drawer movements cannot be read' );
		}
		return $rows;
	}

	/**
	 * Groups the movements of each sale, cancellation or refund: with a shared payment or change there are several.
	 * Tips and manual movements go straight to their payment method.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function operations( array $movements ): array {
		$operations = array();
		$last       = array();
		foreach ( $movements as $row ) {
			$cents    = (int) $row['cents'];
			$credit   = 'credit' === $row['transaction_type'];
			$method   = (string) $row['payment_method'];
			$order_id = absint( $row['order_transaction_id'] );

			if ( 'tip' === $row['transaction_for'] ) {
				$this->add_money( $method, 'tips', $credit ? $cents : -$cents, null );
				continue;
			}
			if ( 'order' !== $row['transaction_for'] || ! $order_id ) {
				$this->add_money( $method, $credit ? 'in' : 'out', $cents, null );
				continue;
			}

			$at    = self::timestamp( $row['created_at'] );
			$piece = $method . '|' . $row['transaction_type'];
			$index = $last[ $order_id ] ?? null;
			if ( null === $index || $operations[ $index ]['note'] !== $row['note'] || $at - $operations[ $index ]['at'] > 5 || isset( $operations[ $index ]['pieces'][ $piece ] ) ) {
				$index             = count( $operations );
				$last[ $order_id ] = $index;
				$operations[]      = array(
					'order_id' => $order_id,
					'kind'     => $credit ? 'sale' : 'return',
					'note'     => $row['note'],
					'at'       => $at,
					'first_id' => (int) $row['id'],
					'money'    => array(),
					'pieces'   => array(),
				);
			}
			$sign = ( 'sale' === $operations[ $index ]['kind'] ) === $credit ? 1 : -1;
			$operations[ $index ]['pieces'][ $piece ] = true;
			$operations[ $index ]['money'][ $method ] = ( $operations[ $index ]['money'][ $method ] ?? 0 ) + $sign * $cents;
		}

		// The first movement of an order is its sale; a later one is an order completed again.
		$first_ids = $this->first_movements( array_column( $operations, 'order_id' ) );
		foreach ( $operations as $index => $operation ) {
			$operations[ $index ]['is_first'] = $operation['first_id'] === ( $first_ids[ $operation['order_id'] ] ?? 0 );
		}
		return $operations;
	}

	/**
	 * @param int[] $order_ids Orders.
	 * @return array<int,int> First movement of each order, in any drawer.
	 */
	private function first_movements( array $order_ids ): array {
		global $wpdb;
		$first = array();
		foreach ( array_chunk( array_unique( array_map( 'intval', $order_ids ) ), 500 ) as $chunk ) {
			$in = "'" . implode( "','", $chunk ) . "'"; // The column is text: quoted, so the comparison is exact.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
			foreach ( (array) $wpdb->get_results( "SELECT order_transaction_id AS order_id, MIN(id) AS id FROM {$wpdb->prefix}woocommerce_pos_drawer_transactions WHERE transaction_for = 'order' AND order_transaction_id IN ({$in}) GROUP BY order_transaction_id" ) as $row ) {
				$first[ (int) $row->order_id ] = (int) $row->id;
			}
		}
		return $first;
	}

	/**
	 * Sales of this cashier with no movement: Webkul writes none for a sale of 0 €. A paid order that should have one
	 * also comes in, and shows up as a difference.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function free_sales( int $user_id, int $closed ): array {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'limit'        => -1,
				'return'       => 'ids',
				'status'       => array( 'completed', 'processing', 'cancelled', 'refunded' ),
				'date_created' => $this->start . '...' . $closed,
				'meta_key'     => '_wk_wc_pos_order_cashier', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => (string) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$operations = array();
		foreach ( array_diff( array_map( 'intval', $ids ), array_keys( $this->first_movements( $ids ) ) ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || ! $order->get_date_created() ) {
				continue;
			}
			$undone = $order->has_status( array( 'cancelled', 'refunded' ) );
			if ( $undone && self::cents( $order->get_total() ) ) {
				continue;
			}
			$operation    = array(
				'order_id' => $order_id,
				'kind'     => 'sale',
				'note'     => '',
				'at'       => $order->get_date_created()->getTimestamp(),
				'money'    => array(),
				'is_first' => true,
			);
			$operations[] = $operation;
			if ( $undone ) {
				$operations[] = array( 'kind' => 'return' ) + $operation;
			}
		}
		return $operations;
	}

	/**
	 * Adds one sale, cancellation or refund. Returns its time, or null when it is not part of the cashier's shift
	 * (left out, or sold before the drawer was opened and sent later).
	 */
	private function add_operation( array $operation ): ?int {
		$sale  = 'sale' === $operation['kind'];
		$side  = $sale ? 'sales' : 'returns';
		$order = wc_get_order( $operation['order_id'] );
		$order = $order instanceof \WC_Order ? $order : null;
		$money = array_sum( $operation['money'] );
		$name  = $order ? $order->get_order_number() : (string) $operation['order_id'];

		if ( $order && $order->get_currency() !== $this->data['currency'] ) {
			$this->warn( 'currency', array( 'order' => $name ) );
			return null;
		}

		foreach ( $operation['money'] as $method => $cents ) {
			$this->add_money( (string) $method, $side, $cents, $order );
		}

		$at   = $operation['at'];
		$late = false;
		if ( $order ) {
			$sold_at = self::sold_at( $order );
			$at      = $sale && $operation['is_first'] ? $sold_at : $at;
			$parts   = $this->breakdown( $order, $sale ? null : $operation['at'] );
			$late    = $sale && $at < $this->start - self::MARGIN;
			if ( $late || wp_date( 'Y-m-d', $sold_at ) !== $this->day ) {
				$this->data['other_day'][] = array(
					'kind'   => $operation['kind'],
					'order'  => $name,
					'date'   => gmdate( 'Y-m-d H:i:s', $sold_at ),
					'amount' => $parts['total'],
				);
			}
			if ( $sale ) {
				$this->add_discounts( $order, $parts['total'] );
				$this->check_order( $order, $operation['is_first'] );
			}
		} else {
			$parts           = self::empty_parts( $money );
			$parts['no_tax'] = array(
				'unknown' => array(
					'name'   => '',
					'amount' => $money,
				),
			);
			$this->warn( 'missing', array( 'order' => $name, 'amount' => $money ) );
			if ( $sale ) {
				$this->data['sales']['gross'] += $money;
			}
		}

		if ( $money !== $parts['total'] ) {
			$this->warn( 'unmatched', array( 'order' => $name, 'amount' => $money, 'total' => $parts['total'] ) );
			$this->data['sales']['unmatched'] += ( $sale ? 1 : -1 ) * ( $money - $parts['total'] );
		}

		$this->add_parts( $parts, $side );
		$this->add_totals( $operation, $order, $parts['total'], $at );
		return $late ? null : $at;
	}

	private function add_totals( array $operation, ?\WC_Order $order, int $total, int $at ): void {
		$sales = &$this->data['sales'];
		$hour  = 'h' . wp_date( 'H', $at );
		$row   = $this->data['hours'][ $hour ] ?? array( 'count' => 0 ) + self::two_sides();

		if ( 'sale' === $operation['kind'] ) {
			++$sales['count'];
			$sales['total'] += $total;
			++$row['count'];
			$row['sales']                         += $total;
			$this->sold[ $operation['order_id'] ] = $total;
		} else {
			// The note of the movement ends with the status it was changed to; the order may have changed again since.
			$refund = false !== strpos( (string) $operation['note'], 'refunded' );
			$cancel = false !== strpos( (string) $operation['note'], 'cancelled' );
			$kind   = $refund || ( ! $cancel && $order && $order->has_status( 'refunded' ) ) ? 'refunded' : 'cancelled';
			++$sales[ $kind . '_count' ];
			$sales[ $kind ] += $total;
			$row['returns'] += $total;
			unset( $this->sold[ $operation['order_id'] ] );
		}
		$this->data['hours'][ $hour ] = $row;
	}

	/**
	 * When the sale was made: for sales without connection, the time of the register (saved by the bridge).
	 */
	private static function sold_at( \WC_Order $order ): int {
		$saved = absint( $order->get_meta( Closing_Module::SOLD_AT_META, true ) );
		return $saved ? $saved : ( $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time() );
	}

	/**
	 * Splits an order by tax and category, in cents. With a date it is what was left to give back at that moment: the
	 * original lines minus the refunds made before (the refund WooCommerce creates for this same return is not one).
	 *
	 * @param int|null $returned_at Time of the cancellation or refund; null for a sale.
	 */
	private function breakdown( \WC_Order $order, ?int $returned_at ): array {
		$minus = array();
		$total = self::cents( $order->get_total() );
		if ( null !== $returned_at ) {
			foreach ( $order->get_refunds() as $refund ) {
				$date = $refund->get_date_created();
				if ( ! $date || $date->getTimestamp() > $returned_at - self::MARGIN ) {
					continue;
				}
				$total -= self::cents( $refund->get_amount() );
				foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
					$minus[ absint( $item->get_meta( '_refunded_item_id', true ) ) ][] = $item;
				}
			}
		}

		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$percent                       = $tax->get_rate_percent();
			$rates[ $tax->get_rate_id() ] = array(
				'label'   => (string) $tax->get_label(),
				'percent' => (float) ( null === $percent ? \WC_Tax::get_rate_percent_value( $tax->get_rate_id() ) : $percent ),
			);
		}

		$parts = self::empty_parts( $total );
		$lines = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			$line = array(
				'category' => $this->category( $item ),
				'units'    => $item instanceof \WC_Order_Item_Product ? (float) $item->get_quantity() : 0.0,
				'base'     => (float) $item->get_total(),
				'taxes'    => self::item_taxes( $item ),
			);
			foreach ( $minus[ $item_id ] ?? array() as $refunded ) {
				$line['base']  += (float) $refunded->get_total(); // Already negative.
				$line['units'] += $refunded instanceof \WC_Order_Item_Product ? (float) $refunded->get_quantity() : 0.0;
				foreach ( self::item_taxes( $refunded ) as $rate_id => $amount ) {
					$line['taxes'][ $rate_id ] = ( $line['taxes'][ $rate_id ] ?? 0 ) + $amount;
				}
			}

			if ( ! $line['taxes'] ) {
				$cents = self::cents( $line['base'] );
				if ( $item instanceof \WC_Order_Item_Product ) {
					$key  = 'products';
					$name = '';
					$this->add_line( $parts, $line, $cents, 0 );
				} else {
					$key  = (float) $item->get_total() < 0 ? 'discount' : 'fee:' . $item->get_name();
					$name = 'discount' === $key ? '' : $item->get_name();
				}
				if ( ! $cents ) {
					continue; // Webkul adds a "POS Discount" of 0 € to every sale made without connection.
				}
				$parts['no_tax'][ $key ] = array(
					'name'   => $name,
					'amount' => ( $parts['no_tax'][ $key ]['amount'] ?? 0 ) + $cents,
				);
				continue;
			}

			// With several taxes on a line (IVA and "recargo de equivalencia"), one row: the base is not counted twice.
			$ids = array_keys( $line['taxes'] );
			usort(
				$ids,
				static function ( $a, $b ) use ( $rates ): int {
					return ( $rates[ $b ]['percent'] ?? 0 ) <=> ( $rates[ $a ]['percent'] ?? 0 );
				}
			);
			$labels = array();
			foreach ( $ids as $rate_id ) {
				$labels[] = $rates[ $rate_id ]['label'] ?? '#' . $rate_id;
			}
			$line['main']  = (float) $line['taxes'][ $ids[0] ];
			$line['extra'] = array_sum( $line['taxes'] ) - $line['main'];
			$percent       = (string) ( $rates[ $ids[0] ]['percent'] ?? 0 );
			$key           = implode( ' + ', $labels ) . '|' . $percent;
			$lines[ $key ][] = $line;
			$parts['tax'][ $key ] = array(
				'label'   => implode( ' + ', $labels ),
				'percent' => $percent,
			);
		}

		$left = $total - array_sum( array_column( $parts['no_tax'], 'amount' ) );
		foreach ( $lines as $key => $group ) {
			$base  = array_column( $group, 'base' );
			$main  = array_column( $group, 'main' );
			$extra = array_column( $group, 'extra' );
			$sum   = self::cents( array_sum( $base ) + array_sum( $main ) + array_sum( $extra ) );
			$tax   = self::cents( array_sum( $main ) );
			$plus  = self::cents( array_sum( $extra ) );
			$parts['tax'][ $key ] += array(
				'base'  => $sum - $tax - $plus,
				'tax'   => $tax,
				'extra' => $plus,
			);
			$left -= $sum;

			// The cents of the group are shared out among its lines, so categories add up exactly the same.
			$bases = self::share( $base, $sum - $tax - $plus );
			$taxes = self::share( array_map( 'array_sum', array_map( null, $main, $extra ) ), $tax + $plus );
			foreach ( $group as $index => $line ) {
				$this->add_line( $parts, $line, $bases[ $index ], $taxes[ $index ] );
			}
		}

		if ( abs( $left ) <= self::ROUNDING ) {
			$parts['rounding'] = $left;
		} else {
			$parts['no_tax']['unknown'] = array(
				'name'   => '',
				'amount' => $left,
			);
		}
		return $parts;
	}

	private static function empty_parts( int $total ): array {
		return array(
			'total'      => $total,
			'tax'        => array(),
			'no_tax'     => array(),
			'categories' => array(),
			'rounding'   => 0,
		);
	}

	private function add_line( array &$parts, array $line, int $base, int $tax ): void {
		$key = $line['category']['key'];
		$row = $parts['categories'][ $key ] ?? array(
			'name'  => $line['category']['name'],
			'units' => 0.0,
			'base'  => 0,
			'tax'   => 0,
		);

		$row['units']              += $line['units'];
		$row['base']               += $base;
		$row['tax']                += $tax;
		$parts['categories'][ $key ] = $row;
	}

	private function add_parts( array $parts, string $side ): void {
		foreach ( $parts['tax'] as $key => $row ) {
			$this->data['tax'][ $key ] = self::add_up(
				$this->data['tax'][ $key ] ?? array(),
				array(
					'label'   => $row['label'],
					'percent' => $row['percent'],
					'sales'   => array( 'base' => 0, 'tax' => 0, 'extra' => 0 ),
					'returns' => array( 'base' => 0, 'tax' => 0, 'extra' => 0 ),
				)
			);
			foreach ( array( 'base', 'tax', 'extra' ) as $field ) {
				$this->data['tax'][ $key ][ $side ][ $field ] += $row[ $field ];
			}
		}
		foreach ( $parts['categories'] as $key => $row ) {
			$blank                            = array( 'units' => 0.0, 'base' => 0, 'tax' => 0 );
			$this->data['categories'][ $key ] = $this->data['categories'][ $key ] ?? array(
				'name'    => $row['name'],
				'sales'   => $blank,
				'returns' => $blank,
			);
			foreach ( array_keys( $blank ) as $field ) {
				$this->data['categories'][ $key ][ $side ][ $field ] += $row[ $field ];
			}
		}
		foreach ( $parts['no_tax'] as $key => $row ) {
			$this->data['no_tax'][ $key ]           = $this->data['no_tax'][ $key ] ?? array( 'name' => $row['name'] ) + self::two_sides();
			$this->data['no_tax'][ $key ][ $side ] += $row['amount'];
		}
		$this->data['rounding'][ $side ] += $parts['rounding'];
	}

	/**
	 * Discounts and surcharges of a sale. The gross amount is worked out from the total, so the block always adds up.
	 */
	private function add_discounts( \WC_Order $order, int $total ): void {
		$found = array(
			'offers'           => 0,
			'coupons'          => 0,
			'line_discounts'   => 0,
			'general_discount' => 0,
			'surcharges'       => 0,
		);

		$reduced = 0.0;
		foreach ( $order->get_items() as $item ) {
			$reduced += (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() - (float) $item->get_total() - (float) $item->get_total_tax();
			$offer    = $item->get_meta( '_vfwoo_offer', true );
			if ( is_array( $offer ) ) {
				$found['offers'] += self::cents( $offer['discount'] ?? 0 );
			}
		}
		// Webkul keeps the price a cashier lowers on a line as a coupon with a mark, with its exact amount. The amount it
		// writes on real coupons is not what it takes off when there is tax: theirs is the rest of what was taken off.
		$coupons = false;
		$by_line = 0;
		foreach ( $order->get_items( 'coupon' ) as $coupon ) {
			if ( $coupon->get_meta( '_wkwcpos_product_discount', true ) ) {
				$by_line += self::cents( (float) $coupon->get_discount() + (float) $coupon->get_discount_tax() );
			} else {
				$coupons = true;
			}
		}
		$rest = max( 0, self::cents( $reduced ) - $found['offers'] );
		if ( $coupons ) {
			$found['line_discounts'] = min( $by_line, $rest );
			$found['coupons']        = $rest - $found['line_discounts'];
		} elseif ( $by_line ) {
			$found['line_discounts'] = $rest;
		}
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$cents = self::cents( (float) $fee->get_total() + (float) $fee->get_total_tax() );
			if ( $cents < 0 ) {
				$found['general_discount'] -= $cents;
			} else {
				$found['surcharges'] += $cents;
			}
		}

		$found['gross'] = $total - $found['surcharges'] + $found['offers'] + $found['coupons'] + $found['line_discounts'] + $found['general_discount'];
		foreach ( $found as $key => $cents ) {
			$this->data['sales'][ $key ] += $cents;
		}
	}

	/**
	 * Things of a sale somebody should look at.
	 */
	private function check_order( \WC_Order $order, bool $is_first ): void {
		$name = $order->get_order_number();

		// With a very big line discount Webkul saves the line as 0, but the register asked for what was left of it.
		foreach ( $order->get_items( 'coupon' ) as $coupon ) {
			$product_id = absint( $coupon->get_meta( '_wkwcpos_product_discount', true ) );
			foreach ( $product_id ? $order->get_items() : array() as $item ) {
				if ( ! in_array( $product_id, array( $item->get_product_id(), $item->get_variation_id() ), true ) || self::cents( $item->get_total() ) ) {
					continue;
				}
				$left = self::cents( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) - self::cents( (float) $coupon->get_discount() + (float) $coupon->get_discount_tax() );
				if ( $left > 1 ) {
					$this->warn( 'line_lost', array( 'order' => $name, 'amount' => $left ) );
				}
			}
		}

		// Tip already charged that did not pass the checks (Tips_Module, which may be off).
		if ( $is_first && $order->get_meta( '_vfwoo_pos_tip_review', true ) ) {
			$this->warn( 'tip_review', array( 'order' => $name, 'amount' => self::cents( $order->get_meta( '_vfwoo_pos_tip', true ) ) ) );
		}

		// Sale without connection charged with a discount that is not the one of its offers (Offers_Module).
		if ( $is_first && $order->get_meta( '_vfwoo_offers_review', true ) ) {
			$this->warn( 'offer_review', array( 'order' => $name ) );
		}

		// Webkul does not notice a sale without connection sent twice.
		$offline_id = (string) $order->get_meta( '_offline_id', true );
		if ( '' === $offline_id || ! $is_first ) {
			return;
		}
		$same = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 5,
				'exclude'    => array( $order->get_id() ),
				'meta_key'   => '_offline_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $offline_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $same as $other ) {
			if ( (string) $other->get_meta( '_wk_wc_pos_order_cashier', true ) === (string) $order->get_meta( '_wk_wc_pos_order_cashier', true ) ) {
				$this->warn( 'duplicate', array( 'order' => $name, 'other' => $other->get_order_number() ) );
			}
		}
	}

	private function add_money( string $method, string $field, int $cents, ?\WC_Order $order ): void {
		if ( ! isset( $this->data['methods'][ $method ] ) ) {
			$this->data['methods'][ $method ] = self::method_row( self::method_name( $method, $order ) );
		}
		$this->data['methods'][ $method ][ $field ] += $cents;
	}

	private static function method_row( string $name ): array {
		return array( 'name' => $name ) + self::two_sides() + array(
			'in'   => 0,
			'out'  => 0,
			'tips' => 0,
		);
	}

	private static function method_name( string $slug, ?\WC_Order $order ): string {
		global $wpdb;
		static $names = null;
		if ( 'cash' === $slug ) {
			return __( 'Efectivo', 'vfwoo-webkul-pos-bridge' );
		}
		if ( null === $names ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Webkul's table.
			$names = array_column( (array) $wpdb->get_results( "SELECT payment_slug, payment_name FROM {$wpdb->prefix}woocommerce_pos_payments", ARRAY_A ), 'payment_name', 'payment_slug' );
		}
		$title = $order ? trim( (string) $order->get_meta( 'other_payment_title', true ) ) : '';
		if ( isset( $names[ $slug ] ) ) {
			return (string) $names[ $slug ];
		}
		return '' !== $title ? $title : ucfirst( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	/**
	 * One category for each line, so the sum matches: the main one of the SEO plugin or the first one, taken to its top
	 * level.
	 *
	 * @param \WC_Order_Item $item Item.
	 * @return array{key:string,name:string}
	 */
	private function category( \WC_Order_Item $item ): array {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return array( 'key' => 'fees', 'name' => '' );
		}
		$product_id = $item->get_product_id();
		if ( ! $product_id ) {
			return array( 'key' => 'free', 'name' => '' );
		}
		if ( isset( $this->category_of[ $product_id ] ) ) {
			return $this->category_of[ $product_id ];
		}

		$found = array( 'key' => 'none', 'name' => '' );
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( is_array( $terms ) && $terms ) {
			$main = absint( get_post_meta( $product_id, '_yoast_wpseo_primary_product_cat', true ) );
			$main = $main ? $main : absint( get_post_meta( $product_id, 'rank_math_primary_product_cat', true ) );
			$rank = static function ( \WP_Term $term ) use ( $main ): array {
				return array( $term->term_id === $main ? 0 : 1, (int) get_term_meta( $term->term_id, 'order', true ), $term->term_id );
			};
			usort(
				$terms,
				static function ( $a, $b ) use ( $rank ): int {
					return $rank( $a ) <=> $rank( $b );
				}
			);
			$parents = get_ancestors( $terms[0]->term_id, 'product_cat', 'taxonomy' );
			$top     = $parents ? get_term( end( $parents ), 'product_cat' ) : $terms[0];
			$top     = $top instanceof \WP_Term ? $top : $terms[0];
			$found   = array(
				'key'  => 'c' . $top->term_id,
				'name' => html_entity_decode( $top->name, ENT_QUOTES, 'UTF-8' ),
			);
		}
		$this->category_of[ $product_id ] = $found;
		return $found;
	}

	/**
	 * @param \WC_Order_Item $item Item.
	 * @return array<int,float> Tax of the item by rate id.
	 */
	private static function item_taxes( \WC_Order_Item $item ): array {
		$taxes = method_exists( $item, 'get_taxes' ) ? $item->get_taxes() : array();
		return array_map( 'floatval', array_filter( (array) ( $taxes['total'] ?? array() ), 'is_numeric' ) );
	}

	/**
	 * Shares out whole cents among amounts, carrying the rounding from one to the next.
	 *
	 * @param float[] $amounts Amounts.
	 * @return int[]
	 */
	private static function share( array $amounts, int $cents ): array {
		$out  = array();
		$run  = 0.0;
		$done = 0;
		$last = count( $amounts ) - 1;
		foreach ( array_values( $amounts ) as $index => $amount ) {
			$run  += $amount;
			$until = $index === $last ? $cents : self::cents( $run );
			$out[] = $until - $done;
			$done  = $until;
		}
		return $out;
	}

	/**
	 * Adds two blocks of the closing: numbers are added, texts are kept, and "not counted" (null) stays not counted.
	 */
	private static function add_up( array $a, array $b ): array {
		foreach ( $b as $key => $value ) {
			if ( is_array( $value ) ) {
				$a[ $key ] = self::add_up( $a[ $key ] ?? array(), $value );
			} elseif ( ! array_key_exists( $key, $a ) ) {
				$a[ $key ] = $value;
			} elseif ( null === $value || null === $a[ $key ] ) {
				$a[ $key ] = null;
			} elseif ( ! is_string( $value ) ) {
				$a[ $key ] += $value;
			}
		}
		return $a;
	}

	/**
	 * Totals that depend on others, and the order of the lists.
	 *
	 * @param array<int,array<string,mixed>> $shifts `shift` of each closing in `data`.
	 */
	private static function finish( array $data, array $shifts ): array {
		$sales            = &$data['sales'];
		$sales['net']     = $sales['total'] - $sales['cancelled'] - $sales['refunded'];
		$sales['average'] = $sales['valid_count'] ? (int) round( $sales['valid'] / $sales['valid_count'] ) : 0;

		uasort(
			$data['tax'],
			static function ( $a, $b ): int {
				return (float) $b['percent'] <=> (float) $a['percent'];
			}
		);
		uasort(
			$data['categories'],
			static function ( $a, $b ): int {
				return $b['sales']['base'] + $b['sales']['tax'] <=> $a['sales']['base'] + $a['sales']['tax'];
			}
		);
		uksort(
			$data['methods'],
			static function ( $a, $b ): int {
				return array( 'cash' !== $a, $a ) <=> array( 'cash' !== $b, $b );
			}
		);
		$data['hours'] = self::sort_hours( $data['hours'], $shifts );
		unset( $sales );
		return $data;
	}

	/**
	 * Hours in the order they happened: in a shift that goes past midnight, 23 h comes before 00 h.
	 *
	 * @param array<string,array<string,int>>  $hours  Rows by hour ('h23').
	 * @param array<int,array<string,mixed>>   $shifts Shifts they belong to.
	 */
	private static function sort_hours( array $hours, array $shifts ): array {
		$start    = 24;
		$midnight = false;
		foreach ( $shifts as $shift ) {
			$from     = self::timestamp( min( array_filter( array( $shift['opened'], $shift['first_sale'] ) ) ) );
			$to       = '' === $shift['closed'] ? time() : self::timestamp( $shift['closed'] );
			$start    = min( $start, (int) wp_date( 'G', $from ) );
			$midnight = $midnight || wp_date( 'Y-m-d', $from ) !== wp_date( 'Y-m-d', $to );
		}
		ksort( $hours );
		if ( ! $midnight ) {
			return $hours;
		}
		$next_day = array_filter(
			$hours,
			static function ( string $hour ) use ( $start ): bool {
				return (int) substr( $hour, 1 ) < $start;
			},
			ARRAY_FILTER_USE_KEY
		);
		return array_diff_key( $hours, $next_day ) + $next_day;
	}

	private function warn( string $code, array $detail = array() ): void {
		$this->data['warnings'][] = array( 'code' => $code ) + $detail;
	}

	private static function timestamp( string $utc ): int {
		return (int) strtotime( $utc . ' UTC' );
	}

	/**
	 * @param mixed $amount Amount.
	 */
	private static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}
}
