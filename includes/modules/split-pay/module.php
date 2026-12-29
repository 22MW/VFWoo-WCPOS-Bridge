<?php
/**
 * Manifest of the "Pago compartido" module: a button that puts what is left to pay on the other payment method.
 * It only fills the amounts of Webkul's payment screen: the order is created by Webkul as always.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Pago compartido', 'vfwoo-webkul-pos-bridge' ),
	'description' => __( 'Un botón para cobrar una parte en efectivo y el resto con otro método.', 'vfwoo-webkul-pos-bridge' ),
	'help'        => __( 'Al cobrar, pone en el otro método de pago lo que falta después del efectivo.', 'vfwoo-webkul-pos-bridge' ),
	'default'     => true,
	'script'      => 'split-pay.js',
	'style'       => 'split-pay.css',
	'config'      => static function (): array {
		return array(
			/* translators: %s: name of the payment method. */
			'rest'    => __( 'Resto con %s', 'vfwoo-webkul-pos-bridge' ),
			/* translators: %s: amount left to pay, with its currency. */
			'missing' => __( 'Faltan %s', 'vfwoo-webkul-pos-bridge' ),
		);
	},
);
