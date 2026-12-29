<?php
/**
 * Offers of the store, in one option. Every change makes a new version, and the old ones are kept for a month: a sale
 * without connection is checked against the offers its register had.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Offers_Store {
	private const OPTION  = 'vfwoo_webkul_offers';
	private const HISTORY = 'vfwoo_webkul_offers_history';
	private const KEEP    = 30 * DAY_IN_SECONDS;

	/**
	 * @return array{rev:int,items:array[]} Current version.
	 */
	public static function current(): array {
		$stored = get_option( self::OPTION, array() );
		return array(
			'rev'   => is_array( $stored ) ? absint( $stored['rev'] ?? 0 ) : 0,
			'items' => is_array( $stored ) && is_array( $stored['items'] ?? null ) ? $stored['items'] : array(),
		);
	}

	/**
	 * @param array[] $items Offers.
	 */
	public static function save( array $items ): void {
		$old     = self::current();
		$history = get_option( self::HISTORY, array() );
		$history = array_filter(
			is_array( $history ) ? $history : array(),
			static function ( $version ): bool {
				return is_array( $version ) && ( $version['until'] ?? 0 ) > time() - self::KEEP;
			}
		);
		if ( $old['items'] ) {
			$history[] = $old + array( 'until' => time() );
		}
		update_option( self::HISTORY, array_values( $history ), false );
		update_option( self::OPTION, array( 'rev' => $old['rev'] + 1, 'items' => array_values( $items ) ), false );
	}

	/**
	 * Active offers that have not ended, in order of priority, with the products they include.
	 *
	 * @param int $rev Version; 0 for the current one.
	 *
	 * @return array[]|null Null when that version is not kept.
	 */
	public static function active( int $rev = 0 ): ?array {
		$version = self::current();
		if ( $rev && $rev !== $version['rev'] ) {
			$version = null;
			foreach ( (array) get_option( self::HISTORY, array() ) as $old ) {
				if ( is_array( $old ) && $rev === (int) ( $old['rev'] ?? 0 ) ) {
					$version = $old;
				}
			}
			if ( ! $version ) {
				return null;
			}
		}

		$offers = array();
		foreach ( $version['items'] as $item ) {
			$to = self::day( $item['to'], 1 );
			// An old version is only asked for a sale already made: it says itself when it was.
			if ( empty( $item['active'] ) || ( ! $rev && $to && $to <= time() ) ) {
				continue;
			}
			$offers[] = array(
				'id'       => (int) $item['id'],
				'name'     => (string) $item['name'],
				'take'     => (int) $item['take'],
				'pay'      => (int) $item['pay'],
				'mode'     => 'mix' === $item['mode'] ? 'mix' : 'same',
				'products' => self::products( $item ),
				'from'     => self::day( $item['from'], 0 ),
				'to'       => $to,
				'priority' => (int) $item['priority'],
			);
		}
		// usort() keeps the order of equal ones only since PHP 8.
		$order = array_keys( $offers );
		usort(
			$order,
			static function ( int $a, int $b ) use ( $offers ): int {
				return $offers[ $a ]['priority'] <=> $offers[ $b ]['priority'] ? $offers[ $a ]['priority'] <=> $offers[ $b ]['priority'] : $offers[ $a ]['id'] <=> $offers[ $b ]['id'];
			}
		);
		return array_map(
			static function ( int $index ) use ( $offers ): array {
				unset( $offers[ $index ]['priority'] );
				return $offers[ $index ];
			},
			$order
		);
	}

	/**
	 * Products of an offer: the chosen ones and those of its categories and their subcategories. Variations count as
	 * their product.
	 *
	 * @param array $item Offer.
	 *
	 * @return int[]
	 */
	public static function products( array $item ): array {
		$products   = array_map( 'intval', (array) $item['products'] );
		$categories = array();
		foreach ( (array) $item['categories'] as $category ) {
			$children   = get_term_children( (int) $category, 'product_cat' );
			$categories = array_merge( $categories, array( (int) $category ), is_wp_error( $children ) ? array() : $children );
		}
		if ( $categories ) {
			$inside   = get_objects_in_term( array_unique( $categories ), 'product_cat' );
			$products = array_merge( $products, is_wp_error( $inside ) ? array() : array_map( 'intval', $inside ) );
		}
		$products = array_values( array_unique( $products ) );
		sort( $products );
		return $products;
	}

	/**
	 * Start of a day in the time zone of the site, or 0 without a date.
	 *
	 * @param string $date Date (Y-m-d) or empty.
	 * @param int    $plus Days to add: an offer ends when its last day does.
	 */
	private static function day( string $date, int $plus ): int {
		if ( '' === $date ) {
			return 0;
		}
		$day = date_create_immutable( $date . ' 00:00:00', wp_timezone() );
		return $day ? $day->modify( '+' . $plus . ' day' )->getTimestamp() : 0;
	}
}
