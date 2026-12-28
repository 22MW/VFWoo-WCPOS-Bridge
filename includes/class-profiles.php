<?php
/**
 * Profiles of the POS: administrator, store manager and cashier.
 *
 * There is no role of its own: the profile comes from the WordPress roles the account already has.
 * - Administrator: `manage_options`.
 * - Manager: `manage_woocommerce` without `manage_options`. To sell, it also needs Webkul's `pos_user` role.
 * - Cashier: `pos_user` role without `manage_woocommerce`.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Profiles {
	/**
	 * Role of the guest customers of Webkul's QR add-on: they use the POS API but are nobody's staff.
	 */
	private const GUEST_ROLE = 'customer_qr';

	public static function is_admin( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	public static function is_manager( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_woocommerce' ) && ! user_can( $user_id, 'manage_options' );
	}

	public static function is_cashier( int $user_id ): bool {
		return in_array( 'pos_user', self::roles( $user_id ), true ) && ! self::can_manage( $user_id );
	}

	/**
	 * Manager or administrator: whoever runs the store.
	 */
	public static function can_manage( int $user_id ): bool {
		return $user_id > 0 && ( user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, 'manage_options' ) );
	}

	/**
	 * Whether the cashier limits apply to this POS session: everybody who does not run the store,
	 * so an account with an unexpected role never gets more than a cashier.
	 */
	public static function is_limited( int $user_id ): bool {
		return ! self::can_manage( $user_id ) && ! in_array( self::GUEST_ROLE, self::roles( $user_id ), true );
	}

	/**
	 * Active outlet of a POS user, 0 when there is none.
	 */
	public static function outlet_id( int $user_id ): int {
		if ( $user_id < 1 || ! class_exists( 'WKWC_POS\\Api\\Helper\\WKWCPOS_API_User_Outlet_Helper' ) ) {
			return 0;
		}
		$helper = new \WKWC_POS\Api\Helper\WKWCPOS_API_User_Outlet_Helper();
		return absint( $helper->get_pos_user_outlet_with_status( $user_id ) );
	}

	/**
	 * Whether the order was sold at the outlet of this POS user.
	 *
	 * @param mixed $order Order.
	 */
	public static function order_in_outlet( $order, int $user_id ): bool {
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		$outlet = self::outlet_id( $user_id );
		return $outlet > 0 && (string) $outlet === (string) $order->get_meta( '_wk_wc_pos_outlet', true );
	}

	/**
	 * Whether the account is only a customer: it can do nothing a customer or a subscriber cannot do.
	 * Looks at the permissions and not at the role names, so the customer roles of other plugins count as customers.
	 */
	public static function is_only_customer( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || is_super_admin( $user_id ) ) {
			return false;
		}

		$allowed = array_fill_keys( (array) $user->roles, true );
		foreach ( array( 'customer', 'subscriber' ) as $name ) {
			$role     = get_role( $name );
			$allowed += $role ? array_filter( $role->capabilities ) : array();
		}
		return array() === array_diff_key( array_filter( $user->allcaps ), $allowed );
	}

	/**
	 * POS accounts that can also run the store (they work as managers).
	 *
	 * @return \WP_User[]
	 */
	public static function pos_managers(): array {
		return array_values(
			array_filter(
				get_users(
					array(
						'role'    => 'pos_user',
						'orderby' => 'login',
					)
				),
				static function ( $user ): bool {
					return self::can_manage( (int) $user->ID );
				}
			)
		);
	}

	/**
	 * @return string[]
	 */
	private static function roles( int $user_id ): array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		return $user ? (array) $user->roles : array();
	}
}
