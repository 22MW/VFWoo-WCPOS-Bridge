<?php
/**
 * Manifest of the "Cierres" module: the full closing of each drawer, kept as it was when it was closed.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Cierres de caja', 'vfwoo-webkul-pos-bridge' ),
	'description' => __( 'Al cerrar la caja guarda un resumen que se puede consultar e imprimir.', 'vfwoo-webkul-pos-bridge' ),
	'help'        => __( 'Pestaña «Cierres» en la caja. Guarda el efectivo, las formas de pago, el IVA, las categorías, las ventas por hora y las horas del cajero, y se imprime en ticket de 80 mm o en A4. El cajero ve los suyos; el gestor, todos y el día de la tienda. Lo que se cierre con esto apagado no se guarda.', 'vfwoo-webkul-pos-bridge' ),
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
