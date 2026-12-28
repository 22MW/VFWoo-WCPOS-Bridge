<?php
/**
 * Manifest of the "Propina" module: a tip charged with the sale and kept apart from it.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Propina', 'vfwoo-webkul-pos-bridge' ),
	'description' => __( 'Botón «Propina» en el cobro. Se guarda aparte: no lleva IVA ni entra en el total del pedido ni de la factura. Se ve en el ticket, en las notas del PDF, en el pedido y en el cierre de caja. Si se desactiva, al anular una venta antigua su propina no se descuenta del cajón.', 'vfwoo-webkul-pos-bridge' ),
	'default'     => true,
	'bootstrap'   => 'class-tips-module.php',
	'script'      => 'tips.js',
	'config'      => static function (): array {
		return \VFWoo_Webkul_POS_Bridge\Tips_Module::config();
	},
);
