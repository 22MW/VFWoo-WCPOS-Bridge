<?php
/**
 * Manifest of the "Ofertas" module: offers such as 3 for 2 that the register applies on its own.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Ofertas', 'vfwoo-webkul-pos-bridge' ),
	'description' => __( 'Ofertas del tipo «lleva 3 y paga 2» que la caja aplica sola. Se crean en el apartado «Ofertas» de esta página. Solo valen en la caja: la tienda web no cambia. Sin ofertas activas no hace nada.', 'vfwoo-webkul-pos-bridge' ),
	'default'     => true,
	'bootstrap'   => 'class-offers-module.php',
	'script'      => 'offers.js',
	'config'      => static function (): array {
		return \VFWoo_Webkul_POS_Bridge\Offers_Module::config();
	},
);
