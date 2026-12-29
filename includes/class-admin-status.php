<?php
/**
 * The "Estado" section of the bridge page: what is installed, what works and the button to reload the catalog.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Admin_Status {
	private const BUMP = 'vfwoo_webkul_bump_catalog';

	public static function register_hooks(): void {
		add_action( 'wp_ajax_' . self::BUMP, array( __CLASS__, 'bump_catalog' ) );
	}

	/**
	 * Raises the catalog version: every register tells its cashier to reload the products.
	 */
	public static function bump_catalog(): void {
		check_ajax_referer( self::BUMP );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Requirements::are_met() ) {
			wp_send_json_error( array( 'message' => __( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ) ), 403 );
		}

		Catalog_Integration::bump_catalog_version();

		wp_send_json_success(
			array(
				/* translators: %d: version of the catalog. */
				'message' => sprintf( __( 'Hecho: versión %d del catálogo. Cada caja avisará para recargar sus productos.', 'vfwoo-webkul-pos-bridge' ), Catalog_Integration::catalog_version() ),
			)
		);
	}

	public static function render(): void {
		$missing = Requirements::missing();
		if ( $missing ) {
			/* translators: %s: list of plugins. */
			\VF_Admin_Kit::note( esc_html( sprintf( __( 'Dependencias pendientes: %s', 'vfwoo-webkul-pos-bridge' ), implode( ', ', $missing ) ) ), 'danger' );
		}
		/**
		 * Warnings of the active modules in "Estado". They print kit pieces.
		 */
		do_action( 'vfwoo_webkul_bridge_status' );

		$columns = array(
			'name'   => array(
				'label' => __( 'Función', 'vfwoo-webkul-pos-bridge' ),
				'grow'  => true,
			),
			'status' => __( 'Estado', 'vfwoo-webkul-pos-bridge' ),
			'detail' => __( 'Detalle', 'vfwoo-webkul-pos-bridge' ),
		);
		\VF_Admin_Kit::table_start( $columns );
		foreach ( self::rows() as $row ) {
			\VF_Admin_Kit::table_row(
				$columns,
				array(
					'name'   => esc_html( $row['name'] ),
					'status' => static function () use ( $row ): void {
						\VF_Admin_Kit::badge( $row['status'], $row['tone'] );
					},
					'detail' => esc_html( '' !== $row['detail'] ? $row['detail'] : '—' ),
				)
			);
		}
		\VF_Admin_Kit::table_end();

		if ( $missing ) {
			return;
		}
		\VF_Admin_Kit::card_start(
			__( 'Catálogo de las cajas', 'vfwoo-webkul-pos-bridge' ),
			__( 'Cada caja guarda una copia de los productos. Si se queda antigua, pulsa el botón: cada caja avisará al cajero de que use Resync → Products. No se borra nada.', 'vfwoo-webkul-pos-bridge' )
		);
		\VF_Admin_Kit::actions_start();
		\VF_Admin_Kit::button(
			__( 'Recargar catálogo en las cajas', 'vfwoo-webkul-pos-bridge' ),
			array(
				'variant' => 'primary',
				'attrs'   => \VF_Admin_Kit::ajax_attrs( self::BUMP, self::BUMP ),
			)
		);
		\VF_Admin_Kit::actions_end();
		\VF_Admin_Kit::card_end();
	}

	/**
	 * The plugins the bridge works with and, after them, what each one switches on.
	 *
	 * @return array<int,array{name:string,status:string,tone:string,detail:string}>
	 */
	private static function rows(): array {
		$found    = __( 'Detectado', 'vfwoo-webkul-pos-bridge' );
		$optional = __( 'Opcional', 'vfwoo-webkul-pos-bridge' );
		$rows     = array(
			self::required_row( __( 'WooCommerce', 'vfwoo-webkul-pos-bridge' ), class_exists( 'WooCommerce' ), defined( 'WC_VERSION' ) ? WC_VERSION : '' ),
			self::required_row( __( 'Webkul POS', 'vfwoo-webkul-pos-bridge' ), defined( 'WK_WC_POS_VERSION' ), defined( 'WK_WC_POS_VERSION' ) ? WK_WC_POS_VERSION : '' ),
		);

		$invoices = Capabilities::invoices();
		$rows[]   = array(
			'name'   => __( 'Facturas y PDF (VFWoo Invoices)', 'vfwoo-webkul-pos-bridge' ),
			'status' => $invoices ? $found : __( 'No detectado', 'vfwoo-webkul-pos-bridge' ),
			'tone'   => $invoices ? 'success' : 'soft',
			'detail' => $invoices ? '' : $optional,
		);

		$verifactu = Capabilities::verifactu();
		$installed = Capabilities::verifactu_installed();
		$rows[]    = array(
			'name'   => __( 'Verifactu', 'vfwoo-webkul-pos-bridge' ),
			'status' => $verifactu ? $found : ( $installed ? __( 'Módulo apagado', 'vfwoo-webkul-pos-bridge' ) : __( 'No detectado', 'vfwoo-webkul-pos-bridge' ) ),
			'tone'   => $verifactu ? 'success' : 'soft',
			'detail' => $verifactu ? '' : ( $installed ? __( 'El plugin está activo, pero su módulo está desactivado en VFWoo.', 'vfwoo-webkul-pos-bridge' ) : $optional ),
		);

		foreach ( Capabilities::overview() as $item ) {
			$rows[] = array(
				'name'   => (string) $item['label'],
				'status' => $item['active'] ? __( 'Activo', 'vfwoo-webkul-pos-bridge' ) : __( 'Desactivado', 'vfwoo-webkul-pos-bridge' ),
				'tone'   => $item['active'] ? 'success' : 'soft',
				/* translators: %s: what the function needs. */
				'detail' => $item['active'] ? '' : sprintf( __( 'Requiere %s', 'vfwoo-webkul-pos-bridge' ), $item['needs'] ),
			);
		}
		return $rows;
	}

	/**
	 * @return array{name:string,status:string,tone:string,detail:string}
	 */
	private static function required_row( string $name, bool $present, string $version ): array {
		return array(
			'name'   => $name,
			'status' => $present ? __( 'Detectado', 'vfwoo-webkul-pos-bridge' ) : __( 'Falta', 'vfwoo-webkul-pos-bridge' ),
			'tone'   => $present ? 'success' : 'danger',
			/* translators: %s: version number. */
			'detail' => $present && '' !== $version ? sprintf( __( 'Versión %s', 'vfwoo-webkul-pos-bridge' ), $version ) : '',
		);
	}
}
