<?php
/**
 * What each profile can do in the POS, checked on the server.
 *
 * Applies the difference between cashier, manager and administrator (see Profiles) to Webkul's REST
 * routes, its AJAX actions and the admin area, before Webkul's own code runs.
 *
 * Rules:
 * - The identity is the validated POS session. Without it, nothing is allowed.
 * - `create-order` is never touched: a sale does not depend on this class.
 * - A rejection uses status 403. The POS reads a 401 as an expired session and closes it.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Pos_Guard {
	/**
	 * Webkul's REST routes with a rule, as they are registered.
	 */
	private const ROUTES = array(
		'/adminpos/v1/get-setup-wizard-data'               => 'admin_only',
		'/adminpos/v1/save-setup-wizard-data'              => 'admin_only',
		'/adminpos/v1/get-reports'                         => 'reports',
		'/adminpos/v1/get-search-reports'                  => 'reports',
		'/pos/v1/get-reports'                              => 'reports',
		'/pos/v1/get-search-reports'                       => 'reports',
		'/pos/v1/create-customer'                          => 'save_customer',
		'/pos/v1/delete-customer'                          => 'delete_customer',
		'/pos/v1/update-product-gtin'                      => 'store_only',
		'/pos/v1/update-manager'                           => 'user_settings',
		'/pos/v1/get-orders'                               => 'orders',
		'/pos/v1/get-orders-count'                         => 'orders',
		'/pos/v1/get-single-order'                         => 'orders',
		'/pos/v1/update-order-status'                      => 'order_status',
		'/pos/v1/custom_emails'                            => 'order_message',
		'/possrgw/v1/wkpossrgw-send-whatsapp-order-receipt' => 'order_message',
		'/possrgw/v1/wkpossrgw-get-whatsapp-templates'     => 'session_only',
		'/possrgw/v1/wkpossrgw-send-bulk-message'          => 'session_only',
		'/possrgw/v1/wkpossrgw-send-message'               => 'session_only',
		'/pos/v1/drawer'                                   => 'drawer',
		'/pos/v1/drawer-reports'                           => 'drawer_reports',
		'/pos/v1/drawer-reports/details'                   => 'drawer_report',
		'/pos/v1/drawer-transaction'                       => 'drawer_transactions',
		'/pos/v1/sync-hold-cart'                           => 'hold_cart',
	);

	/**
	 * Webkul's AJAX actions (all of them of its admin screens) and the permission each one needs.
	 */
	private const AJAX = array(
		'wk_pos_get_setup_wizard_data'  => 'manage_options',
		'wk_pos_save_setup_wizard_data' => 'manage_options',
		'wp_pcc_save_purchase_code'     => 'manage_options',
		'wkpcc_set_renew_click'         => 'manage_options',
		'wkpcc_sync_support'            => 'manage_options',
		'wc-pos-node-server-connect'    => 'manage_woocommerce',
		'assign_pos_master_stock'       => 'manage_woocommerce',
		'sync_all_variable_product'     => 'manage_woocommerce',
		'get_all_products'              => 'manage_woocommerce',
		'wcpos_get_outlet_all_products' => 'manage_woocommerce',
		'wcpos_get_enable_products'     => 'manage_woocommerce',
		'wkwcpos_do_ajax_outlet_import' => 'manage_woocommerce',
		'wkwcpos_save_invoice'          => 'manage_woocommerce',
		'wk_pdr_get_report_details'     => 'manage_woocommerce',
		'wkwcpos_refresh_printers'      => 'manage_woocommerce',
		'wkwcpos_print_pdf'             => 'manage_woocommerce',
		'wkwcpos_print_barcode'         => 'manage_woocommerce',
	);

	private const GTIN_META = '_wkwcpos_gtin_visibility';

	public function __construct() {
		add_filter( 'rest_dispatch_request', array( $this, 'check_route' ), 5, 3 );
		foreach ( array_keys( self::AJAX ) as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'check_ajax' ), 0 );
			add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'check_ajax' ), 0 );
		}
		add_action( 'admin_init', array( $this, 'check_admin_area' ), 0 );
		add_filter( 'get_user_metadata', array( $this, 'hide_gtin_button' ), 10, 3 );
	}

	/**
	 * @param mixed            $result  Response already decided by another filter (null to go on).
	 * @param \WP_REST_Request $request Request.
	 * @param mixed            $route   Route as registered.
	 */
	public function check_route( $result, $request, $route ) {
		$rule = self::ROUTES[ (string) $route ] ?? '';
		if ( null !== $result || '' === $rule || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		if ( 'admin_only' === $rule ) {
			return current_user_can( 'manage_options' ) ? null : self::denied();
		}

		// The reports carry the user in `user_id`; the rest of the API, in `logged_in_user_id`.
		$user_id = $request->get_param( 'reports' === $rule ? 'user_id' : 'logged_in_user_id' );
		if ( ! Pos_Auth::is_valid( $user_id ) ) {
			// Webkul gives its own answer to an expired session; in the message routes it is given here.
			return in_array( $rule, array( 'order_message', 'session_only' ), true ) ? Pos_Auth::unauthorized() : null;
		}
		$user_id = absint( $user_id );

		switch ( $rule ) {
			case 'save_customer':
				return $this->check_saved_customer( $request );
			case 'delete_customer':
				// The answer is `false`: with any other, the POS takes the customer off its own list.
				return Profiles::is_limited( $user_id ) || self::is_staff( self::int_param( $request, 'customer' ) )
					? new \WP_REST_Response( false, 403 )
					: null;
		}

		if ( ! Profiles::is_limited( $user_id ) ) {
			return null;
		}

		switch ( $rule ) {
			case 'reports':
			case 'store_only':
				return self::denied();
			case 'user_settings':
				// The rest of the form (name, photo, password, sounds) is the cashier's own.
				unset( $request['display_stock'] );
				return null;
			case 'orders':
				return $this->limit_orders( $request, $user_id );
			case 'order_status':
				return self::own_order( $request->get_param( 'order_id' ), $user_id ) ? null : self::denied( self::order_text() );
			case 'order_message':
				$order = $request->get_param( 'order' );
				$order = is_array( $order ) ? ( $order['order_id'] ?? 0 ) : 0;
				return self::own_order( $order, $user_id ) ? null : self::denied( self::order_text() );
			case 'drawer':
				$drawer = self::int_param( $request, 'drawer_id' );
				return 'POST' === $request->get_method() || ! $drawer || self::drawer_owner( $drawer ) === $user_id ? null : self::denied();
			case 'drawer_reports':
				return $this->limit_drawer_reports( $request, $user_id );
			case 'drawer_report':
				return self::own_report( self::int_param( $request, 'report_id' ), $user_id ) ? null : self::denied();
			case 'drawer_transactions':
				return $this->limit_drawer_transactions( $request, $user_id );
			case 'hold_cart':
				return $this->limit_hold_cart( $request, $user_id );
		}
		return null;
	}

	/**
	 * The customer form only edits accounts that are just customers, whoever sends it.
	 */
	private function check_saved_customer( \WP_REST_Request $request ) {
		$fields = $request->get_param( 'pos' );
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			if ( ! is_array( $field ) || 'pos_customer_id' !== ( $field['name'] ?? '' ) || empty( $field['value'] ) ) {
				continue;
			}
			if ( self::is_staff( self::to_int( $field['value'] ) ) ) {
				return self::denied( __( 'Esta cuenta no es solo de cliente: no se puede cambiar desde la caja.', 'vfwoo-webkul-pos-bridge' ) );
			}
		}
		return null;
	}

	/**
	 * A cashier sees the orders of their outlet: the list, the search and the counter leave out the online ones.
	 */
	private function limit_orders( \WP_REST_Request $request, int $user_id ) {
		if ( ! empty( $request['order_id'] ) ) {
			return self::own_order( self::int_param( $request, 'order_id' ), $user_id ) ? null : self::denied( self::order_text() );
		}

		$only_outlet = static function (): string {
			return 'disable';
		};
		add_filter( 'pre_option__pos_load_woo_orders_on_outlet', $only_outlet );
		self::after(
			$request,
			static function ( $response ) use ( $only_outlet ) {
				remove_filter( 'pre_option__pos_load_woo_orders_on_outlet', $only_outlet );
				return $response;
			}
		);
		return null;
	}

	/**
	 * Closing reports: a cashier reads and saves the ones of their own drawers.
	 */
	private function limit_drawer_reports( \WP_REST_Request $request, int $user_id ) {
		if ( 'POST' === $request->get_method() ) {
			// A drawer opened without connection does not exist here yet: Webkul decides on it.
			$owner = self::drawer_owner( self::int_param( $request, 'drawer_id' ) );
			return null === $owner || $owner === $user_id ? null : self::denied();
		}

		$outlet = Profiles::outlet_id( $user_id );
		if ( ! $outlet ) {
			return self::denied();
		}
		$request->set_param( 'outlet_id', $outlet );
		self::after(
			$request,
			static function ( $response ) use ( $user_id ) {
				if ( is_array( $response ) && isset( $response['data'] ) && is_array( $response['data'] ) ) {
					$response['data'] = array_values(
						array_filter(
							$response['data'],
							static function ( $row ) use ( $user_id ): bool {
								return self::drawer_owner( absint( $row['drawer_id'] ?? 0 ) ) === $user_id;
							}
						)
					);
				}
				return $response;
			}
		);
		return null;
	}

	/**
	 * Drawer transactions: the ones of an own drawer or, without a drawer, the cashier's own ones.
	 */
	private function limit_drawer_transactions( \WP_REST_Request $request, int $user_id ) {
		if ( 'POST' === $request->get_method() ) {
			return null;
		}

		$transaction = self::int_param( $request, 'transaction_id' );
		if ( $transaction > 0 ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, opening_drawer_id FROM {$wpdb->prefix}woocommerce_pos_drawer_transactions WHERE id = %d", $transaction ) );
			return $row && ( (int) $row->user_id === $user_id || self::drawer_owner( (int) $row->opening_drawer_id ) === $user_id ) ? null : self::denied();
		}

		$drawer = self::int_param( $request, 'drawer_id' );
		if ( $drawer > 0 ) {
			return self::drawer_owner( $drawer ) === $user_id ? null : self::denied();
		}
		$request->set_param( 'user_id', $user_id );
		return null;
	}

	/**
	 * Carts on hold: always the cashier's own ones.
	 */
	private function limit_hold_cart( \WP_REST_Request $request, int $user_id ) {
		$cart = $request->get_param( 'hold_cart' );
		if ( ! is_array( $cart ) ) {
			return null;
		}

		if ( 'delete' === $request->get_param( 'action' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
			$owner = $wpdb->get_var( $wpdb->prepare( "SELECT cashier_id FROM {$wpdb->prefix}woocommerce_pos_hold_carts WHERE id = %d", self::to_int( $cart['database_id'] ?? 0 ) ) );
			return null === $owner || (int) $owner === $user_id ? null : self::denied();
		}

		if ( ! empty( $cart['cashier'] ) ) {
			$cart['cashier'] = $user_id;
			$request->set_param( 'hold_cart', $cart );
		}
		return null;
	}

	/**
	 * AJAX actions of Webkul's admin screens, by profile.
	 */
	public function check_ajax(): void {
		$action     = preg_replace( '/^wp_ajax_(nopriv_)?/', '', (string) current_action() );
		$capability = self::AJAX[ $action ] ?? 'manage_options';
		if ( current_user_can( $capability ) || current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_send_json(
			array(
				'success' => false,
				'message' => self::text(),
			),
			403
		);
	}

	/**
	 * The admin area is not for cashiers, and Webkul's users screen only creates or changes accounts for administrators.
	 */
	public function check_admin_area(): void {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow ) {
			return;
		}

		if ( Profiles::is_cashier( get_current_user_id() ) ) {
			wp_safe_redirect( Admin_Bar::pos_url() );
			exit;
		}

		// phpcs:disable WordPress.Security.NonceVerification -- Only decides whether to leave the screen; nothing is saved.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'admin.php' !== $pagenow || 'pos-system' !== $page || current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! empty( $_POST ) || ! empty( $_REQUEST['action'] ) || ! empty( $_REQUEST['action2'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=vfwoo-webkul-pos-bridge&vfwoo_users=1' ) );
			exit;
		}
		// phpcs:enable
	}

	/**
	 * A cashier cannot save barcodes on products, so Webkul's button for it stays off in their POS.
	 *
	 * @param mixed $value   Value so far (null to go on).
	 * @param mixed $user_id User.
	 * @param mixed $key     Meta key.
	 */
	public function hide_gtin_button( $value, $user_id, $key ) {
		if ( self::GTIN_META === $key && Profiles::is_cashier( (int) $user_id ) ) {
			return array( 'disable' );
		}
		return $value;
	}

	/**
	 * Runs once on Webkul's answer to this same request.
	 */
	private static function after( \WP_REST_Request $request, callable $callback ): void {
		$once = static function ( $response, $handler, $current ) use ( &$once, $request, $callback ) {
			if ( $current !== $request ) {
				return $response;
			}
			remove_filter( 'rest_request_after_callbacks', $once, 10 );
			return $callback( $response );
		};
		add_filter( 'rest_request_after_callbacks', $once, 10, 3 );
	}

	/**
	 * Whether the account exists and is more than a customer.
	 */
	private static function is_staff( int $user_id ): bool {
		return (bool) get_userdata( $user_id ) && ! Profiles::is_only_customer( $user_id );
	}

	/**
	 * @param mixed $order_id Order id as sent.
	 */
	private static function own_order( $order_id, int $user_id ): bool {
		return is_scalar( $order_id ) && $order_id && Profiles::order_in_outlet( wc_get_order( $order_id ), $user_id );
	}

	/**
	 * Cashier who opened a drawer; null when the drawer does not exist.
	 */
	private static function drawer_owner( int $drawer_id ): ?int {
		static $owners = array();
		if ( $drawer_id < 1 ) {
			return null;
		}
		if ( ! array_key_exists( $drawer_id, $owners ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
			$owner                = $wpdb->get_var( $wpdb->prepare( "SELECT opened_by FROM {$wpdb->prefix}woocommerce_pos_drawer WHERE id = %d", $drawer_id ) );
			$owners[ $drawer_id ] = null === $owner ? null : (int) $owner;
		}
		return $owners[ $drawer_id ];
	}

	/**
	 * A closing report belongs to whoever opened its drawer; if the drawer is unknown, to whoever printed it.
	 */
	private static function own_report( int $report_id, int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT drawer_id, printed_by FROM {$wpdb->prefix}wk_pos_drawer_reports WHERE id = %d", $report_id ) );
		return $row && ( self::drawer_owner( (int) $row->drawer_id ) ?? (int) $row->printed_by ) === $user_id;
	}

	private static function int_param( \WP_REST_Request $request, string $name ): int {
		return self::to_int( $request->get_param( $name ) );
	}

	/**
	 * Same conversion Webkul does with the ids it receives, so both look at the same record.
	 *
	 * @param mixed $value Value as sent.
	 */
	private static function to_int( $value ): int {
		return intval( $value );
	}

	private static function denied( string $message = '' ): \WP_REST_Response {
		$message = '' !== $message ? $message : self::text();
		return new \WP_REST_Response(
			array(
				'success'    => false,
				'status'     => 403,
				'session_id' => false,
				'error'      => 1,
				'msg'        => $message,
				'message'    => $message,
			),
			403
		);
	}

	private static function text(): string {
		return __( 'Tu perfil no permite hacer esto.', 'vfwoo-webkul-pos-bridge' );
	}

	private static function order_text(): string {
		return __( 'Este pedido no es de tu tienda.', 'vfwoo-webkul-pos-bridge' );
	}
}
