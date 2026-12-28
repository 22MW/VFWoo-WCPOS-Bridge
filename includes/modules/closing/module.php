<?php
/**
 * Manifest of the "Cierres" module: the full closing of each drawer, kept as it was when it was closed.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Cierres de caja', 'vfwoo-webkul-pos-bridge' ),
	'description' => __( 'Pantalla «Cierres» en la caja: al cerrar guarda efectivo, formas de pago, IVA, categorías, ventas por hora y horas del cajero, y se imprime en 80 mm o A4. El cajero ve los suyos; el gestor, todos y el día de la tienda.', 'vfwoo-webkul-pos-bridge' ),
	'default'     => true,
	'bootstrap'   => 'class-closing-module.php',
	'script'      => 'closing.js',
	'style'       => 'closing.css',
	'config'      => static function (): array {
		return \VFWoo_Webkul_POS_Bridge\Closing_Module::config();
	},
	// Drawers closed while the module was off are not rebuilt: it counts again from now on.
	'on_enable'   => static function (): void {
		delete_option( 'vfwoo_webkul_closings_since' );
	},
);
