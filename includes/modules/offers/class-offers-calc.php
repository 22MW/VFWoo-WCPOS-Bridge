<?php
/**
 * How much each line of a cart gets off with the offers.
 *
 * The same rules are in assets/js/modules/offers.js, function calc(): both must give the same answer to
 * _dev/ofertas-casos.json. It does not use WordPress, so the cases can be run on their own.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Offers_Calc {
	/**
	 * Offers come in order of priority. A unit is only used by one of them.
	 *
	 * @param array[] $offers Offers: id, take, pay, mode ('same' or 'mix'), products (ids), from and to (times; 0, no limit).
	 * @param array   $lines  Lines of the cart as the register has them.
	 * @param int     $now    Time of the sale.
	 *
	 * @return array<int|string,array{discount:int,items:array<int,array{id:int,discount:int}>}> By line, in cents. Only lines with a discount.
	 */
	public static function run( array $offers, array $lines, int $now ): array {
		$prices = array();
		$left   = array();
		foreach ( $lines as $index => $line ) {
			$line = (array) $line;
			if ( self::counts( $line ) ) {
				$prices[ $index ] = self::cents( $line['uf'] );
				$left[ $index ]   = (int) $line['quantity'];
			}
		}

		$found = array();
		foreach ( $offers as $offer ) {
			$take = (int) $offer['take'];
			$pay  = (int) $offer['pay'];
			if ( $pay < 1 || $take <= $pay || $offer['from'] > $now || ( $offer['to'] && $offer['to'] <= $now ) ) {
				continue;
			}
			$scope  = array_flip( $offer['products'] );
			$groups = array();
			foreach ( $left as $index => $units ) {
				$product = (int) ( (array) $lines[ $index ] )['product_id'];
				if ( $units && isset( $scope[ $product ] ) ) {
					$groups[ 'mix' === $offer['mode'] ? 0 : $product ][] = $index;
				}
			}
			foreach ( $groups as $rows ) {
				// Most expensive first; with the same price, the order of the cart.
				usort(
					$rows,
					static function ( $a, $b ) use ( $prices ): int {
						return $prices[ $b ] <=> $prices[ $a ] ? $prices[ $b ] <=> $prices[ $a ] : $a <=> $b;
					}
				);
				$units = 0;
				foreach ( $rows as $index ) {
					$units += $left[ $index ];
				}
				$full  = $units - $units % $take;
				$start = 0;
				foreach ( $rows as $index ) {
					$end   = $start + $left[ $index ];
					$from  = min( $start, $full );
					$until = min( $end, $full );
					$free  = self::free( $until, $take, $pay ) - self::free( $from, $take, $pay );
					$start = $end;

					$left[ $index ] -= $until - $from;
					if ( $free ) {
						$found[ $index ]             = $found[ $index ] ?? array( 'discount' => 0, 'items' => array() );
						$found[ $index ]['discount'] += $free * $prices[ $index ];
						$found[ $index ]['items'][]  = array( 'id' => (int) $offer['id'], 'discount' => $free * $prices[ $index ] );
					}
				}
			}
		}

		// Prices with more than two decimals: never more than the line.
		foreach ( $found as $index => $row ) {
			$over = $row['discount'] - self::cents( ( (array) $lines[ $index ] )['uf'] * ( (array) $lines[ $index ] )['quantity'] );
			if ( $over > 0 ) {
				$found[ $index ]['discount'] -= $over;
				$found[ $index ]['items'][ count( $row['items'] ) - 1 ]['discount'] -= $over;
			}
		}
		return $found;
	}

	/**
	 * Free units among the first $units of a group: in every $take, the ones after $pay.
	 */
	private static function free( int $units, int $take, int $pay ): int {
		return intdiv( $units, $take ) * ( $take - $pay ) + max( 0, $units % $take - $pay );
	}

	/**
	 * Left out: free products, products by weight, units that are not whole and lines with the price changed by hand.
	 */
	private static function counts( array $line ): bool {
		$price    = $line['uf'] ?? 0;
		$quantity = $line['quantity'] ?? 0;
		if ( ! is_numeric( $price ) || ! is_numeric( $quantity ) || ! empty( $line['virtual'] ) || ! empty( $line['boughtWeight'] ) || 'webkul_brs' === ( $line['type'] ?? '' ) ) {
			return false;
		}
		$original = (float) ( $line['special'] ?? 0 );
		$original = $original > 0 ? $original : (float) ( $line['price'] ?? 0 );
		return self::cents( $price ) > 0 && $quantity > 0 && $quantity < 1000000 && floor( (float) $quantity ) === (float) $quantity && abs( $price - $original ) < 0.005;
	}

	/**
	 * Rounds as Math.round() does in the register: round() of PHP is not the same in every version.
	 *
	 * @param mixed $amount Amount.
	 */
	public static function cents( $amount ): int {
		return (int) floor( (float) $amount * 100 + 0.5 );
	}
}
