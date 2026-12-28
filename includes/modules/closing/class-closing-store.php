<?php
/**
 * Saved closings. A closing is written once, when its drawer is closed, and never changed or deleted.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table and Webkul's drawer tables.

final class Closing_Store {
	public const OPTION_DB    = 'vfwoo_webkul_closings_db';
	public const OPTION_SINCE = 'vfwoo_webkul_closings_since';

	private const DB_VERSION = '1';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'vfwoo_pos_closings';
	}

	/**
	 * Creates or updates the table when its version changes. Runs on init and not on activation, so it also works
	 * when the plugin is updated without being activated again.
	 */
	public static function maybe_install(): void {
		if ( self::DB_VERSION !== get_option( self::OPTION_DB ) ) {
			global $wpdb;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table = self::table();
			dbDelta(
				"CREATE TABLE {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					drawer_id bigint(20) unsigned NOT NULL,
					outlet_id bigint(20) unsigned NOT NULL DEFAULT 0,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					opened_at datetime NOT NULL,
					closed_at datetime NOT NULL,
					source varchar(20) NOT NULL DEFAULT 'register',
					format smallint(5) unsigned NOT NULL DEFAULT 1,
					data longtext NOT NULL,
					created_at datetime NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY drawer_id (drawer_id),
					KEY outlet_opened (outlet_id,opened_at),
					KEY user_opened (user_id,opened_at)
				) {$wpdb->get_charset_collate()};"
			);
			// Without the table the version is not saved: it is tried again on the next load.
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				return;
			}
			update_option( self::OPTION_DB, self::DB_VERSION );
		}
		if ( ! get_option( self::OPTION_SINCE ) ) {
			update_option( self::OPTION_SINCE, gmdate( 'Y-m-d H:i:s' ) );
		}
	}

	/**
	 * Calculates and saves the closing of a closed drawer. If two requests get here at once, the first one wins and
	 * the second gets the id of the saved one.
	 *
	 * @param array<string,mixed> $drawer  Row of drawer().
	 * @param string              $source  'register' (closed from the POS) or 'auto' (closed by the system, not counted).
	 * @param int|null            $counted Cash counted, in cents.
	 */
	public static function save( array $drawer, string $source, ?int $counted = null ): int {
		global $wpdb;
		$data  = Closing_Builder::build( $drawer, $source, $counted );
		$json  = wp_json_encode( $data );
		$table = self::table();
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'closing data cannot be encoded' );
		}
		$saved = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (drawer_id, outlet_id, user_id, opened_at, closed_at, source, format, data, created_at) VALUES (%d, %d, %d, %s, %s, %s, %d, %s, %s)",
				$drawer['id'],
				$drawer['outlet_id'],
				$drawer['opened_by'],
				$drawer['opened_at'],
				$drawer['closed_at'],
				$source,
				Closing_Builder::FORMAT,
				$json,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE drawer_id = %d", $drawer['id'] ) );
		if ( false === $saved || ! $id ) {
			throw new \RuntimeException( 'closing not saved: ' . $wpdb->last_error );
		}
		return $id;
	}

	/**
	 * @return array<string,mixed>|null Row with `data` decoded.
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Closings by opening date, newest first.
	 *
	 * @param array{from:string,to:string,outlet:int,user:int} $filter UTC dates; 0 = any.
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function find( array $filter, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$where = $wpdb->prepare( 'opened_at >= %s AND opened_at < %s', $filter['from'], $filter['to'] );
		if ( $filter['outlet'] ) {
			$where .= $wpdb->prepare( ' AND outlet_id = %d', $filter['outlet'] );
		}
		if ( $filter['user'] ) {
			$where .= $wpdb->prepare( ' AND user_id = %d', $filter['user'] );
		}
		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} " . $wpdb->prepare( 'ORDER BY opened_at DESC, id DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A );
		return array(
			'rows'  => array_map( array( __CLASS__, 'decode' ), $rows ? $rows : array() ),
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" ),
		);
	}

	/**
	 * Webkul's drawer. Amounts are read in cents: its FLOAT columns lose decimals when they are read as they are.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function drawer( int $id ): ?array {
		$rows = self::drawers( 'd.id = ' . $id );
		return $rows[0] ?? null;
	}

	/**
	 * Drawers not closed yet.
	 *
	 * @param array{from:string,to:string,outlet:int,user:int} $filter Same as find().
	 * @return array<int,array<string,mixed>>
	 */
	public static function open_drawers( array $filter ): array {
		global $wpdb;
		$where = $wpdb->prepare( "d.status IN ('open','later') AND d.opened_at >= %s AND d.opened_at < %s", $filter['from'], $filter['to'] );
		if ( $filter['outlet'] ) {
			$where .= $wpdb->prepare( ' AND d.outlet_id = %d', $filter['outlet'] );
		}
		if ( $filter['user'] ) {
			$where .= $wpdb->prepare( ' AND d.opened_by = %d', $filter['user'] );
		}
		return self::drawers( $where . ' ORDER BY d.id DESC LIMIT 50' );
	}

	/**
	 * The drawer this user has just closed and that has no closing yet.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function just_closed( int $user_id, int $since ): ?array {
		global $wpdb;
		$rows = self::drawers(
			$wpdb->prepare(
				"d.opened_by = %d AND d.status = 'closed' AND d.closed_at >= %s AND c.id IS NULL ORDER BY d.closed_at DESC, d.id DESC LIMIT 1",
				$user_id,
				gmdate( 'Y-m-d H:i:s', $since )
			)
		);
		return $rows[0] ?? null;
	}

	/**
	 * Drawers closed without going through the POS since the module is on. The last two minutes are left out: a
	 * cashier may be closing right now, and that closing carries the counted cash.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function without_closing( int $limit ): array {
		global $wpdb;
		return self::drawers(
			$wpdb->prepare(
				"d.status = 'closed' AND d.closed_at >= %s AND d.closed_at <= %s AND c.id IS NULL ORDER BY d.id LIMIT %d",
				(string) get_option( self::OPTION_SINCE ),
				gmdate( 'Y-m-d H:i:s', time() - 2 * MINUTE_IN_SECONDS ),
				$limit
			)
		);
	}

	/**
	 * @return int[]
	 */
	public static function cashier_ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT opened_by FROM {$wpdb->prefix}woocommerce_pos_drawer" ) );
	}

	/**
	 * @return array<int,string> Outlet names by id.
	 */
	public static function outlets(): array {
		global $wpdb;
		$names = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, outlet_name FROM {$wpdb->prefix}woocommerce_pos_outlets ORDER BY id" ) as $row ) {
			$names[ (int) $row->id ] = (string) $row->outlet_name;
		}
		return $names;
	}

	/**
	 * @param string $where Prepared condition.
	 * @return array<int,array<string,mixed>>
	 */
	private static function drawers( string $where ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT d.id, d.opened_by, d.outlet_id, d.opened_at, d.closed_at, d.status, d.opening_note, d.closing_note,
				CAST( ROUND( d.opening_amount * 100 ) AS SIGNED ) AS opening_cents
			FROM {$wpdb->prefix}woocommerce_pos_drawer d LEFT JOIN " . self::table() . " c ON c.drawer_id = d.id WHERE {$where}",
			ARRAY_A
		);
		return $rows ? $rows : array();
	}

	private static function decode( array $row ): array {
		$data        = json_decode( (string) $row['data'], true );
		$row['data'] = is_array( $data ) ? $data : array();
		return $row;
	}
}
