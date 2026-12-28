<?php
/**
 * VFWoo variables for the Webkul invoice template editor and the ticket.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Invoice_Variables {
	/**
	 * Invoice types whose ticket carries the customer data. Extend here for rectificativas.
	 */
	private const CUSTOMER_TYPES = array( 'F1', 'F3' );

	private const EDITOR_PAGE = 'wc-pos-invoice-templates';

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_script' ) );
	}

	/**
	 * Variables offered in the template editor: tag => label.
	 *
	 * @return array<int,array{tag:string,label:string}>
	 */
	public static function definitions(): array {
		return array(
			array( 'tag' => '${vfwoo_company_name}', 'label' => __( 'Tienda: nombre o razón social (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_company_nif}', 'label' => __( 'Tienda: NIF (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_company_address}', 'label' => __( 'Tienda: dirección (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_company_phone}', 'label' => __( 'Tienda: teléfono (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_company_email}', 'label' => __( 'Tienda: email (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_company_logo}', 'label' => __( 'Tienda: logo (imagen, VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_pdf_footer}', 'label' => __( 'Tienda: pie del PDF (VFWoo)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_invoice_number}', 'label' => __( 'Factura: número', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_invoice_type}', 'label' => __( 'Factura: tipo (F1 factura, F2 ticket…)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_invoice_date}', 'label' => __( 'Factura: fecha de expedición', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_legal_legend}', 'label' => __( 'Factura: leyenda legal Veri*Factu', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_verification_url}', 'label' => __( 'Factura: URL de cotejo', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_qr}', 'label' => __( 'Factura: código QR (imagen)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_tip}', 'label' => __( 'Propina (aparte del total; vacía si no hay)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_customer_name}', 'label' => __( 'Cliente: nombre (solo en facturas, no en tickets)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_customer_nif}', 'label' => __( 'Cliente: NIF (solo en facturas, no en tickets)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_customer_address}', 'label' => __( 'Cliente: domicilio (solo en facturas, no en tickets)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_customer_email}', 'label' => __( 'Cliente: email (solo en facturas, no en tickets)', 'vfwoo-webkul-pos-bridge' ) ),
			array( 'tag' => '${vfwoo_customer_phone}', 'label' => __( 'Cliente: teléfono (solo en facturas, no en tickets)', 'vfwoo-webkul-pos-bridge' ) ),
		);
	}

	public function enqueue_editor_script(): void {
		// The screen id contains Webkul's translatable menu title, so the page slug is checked instead.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || self::EDITOR_PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}

		wp_enqueue_script(
			'vfwoo-webkul-invoice-editor',
			VFWOO_WEBKUL_URL . 'assets/js/invoice-editor.js',
			array( 'wp-hooks', 'wp-element' ),
			VFWOO_WEBKUL_VERSION,
			false
		);
		wp_add_inline_script(
			'vfwoo-webkul-invoice-editor',
			'window.vfwooWebkulInvoiceVars = ' . wp_json_encode( self::definitions() ) . ';',
			'before'
		);
	}

	/**
	 * Store data configured in VFWoo, read through its public shortcode.
	 *
	 * The tax ID is the exception: the VFWoo PDF prints the one from «Diseño PDF» (seller_nif),
	 * falling back to the licence one. The shortcode only returns the latter, so the ticket asks
	 * VFWoo for the same value the PDF uses.
	 *
	 * @return array<string,string>
	 */
	public static function store(): array {
		$store = array();
		foreach ( array( 'company_name', 'company_nif', 'company_address', 'company_phone', 'company_email', 'company_logo', 'pdf_footer' ) as $field ) {
			$value           = do_shortcode( '[verifacwoo_config return="' . $field . '"]' );
			$store[ $field ] = trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
		}

		if ( class_exists( '\\VFWoo\\Helpers\\Settings_Compat' ) && method_exists( '\\VFWoo\\Helpers\\Settings_Compat', 'get_seller_nif' ) ) {
			$seller_nif = trim( (string) \VFWoo\Helpers\Settings_Compat::get_seller_nif() );
			if ( '' !== $seller_nif ) {
				$store['company_nif'] = $seller_nif;
			}
		}

		return $store;
	}

	/**
	 * Customer data for the ticket. Only invoices addressed to a customer (F1/F3) carry it.
	 * Without an invoice yet, an order that has a tax ID is treated as complete (F1).
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  VFWoo ticket data.
	 */
	public static function customer_block( \WC_Order $order, array $data ): array {
		$type = strtoupper( (string) ( $data['invoice_type'] ?? '' ) );
		$nif  = trim( (string) $order->get_meta( '_billing_nif', true ) );

		if ( ! in_array( $type, self::CUSTOMER_TYPES, true ) && ! ( '' === $type && '' !== $nif ) ) {
			return array( 'visible' => false );
		}

		// A complete invoice made from a ticket (F3, or converted at the POS) belongs to the buyer written on the
		// order, and its contact and address come from the customer chosen then; the order's own customer was
		// usually the over-the-counter one.
		$chosen      = (int) $order->get_meta( Ticket_Invoice::ORDER_CUSTOMER_META, true );
		$is_f3       = 'F3' === $type || $chosen > 0;
		$customer_id = $is_f3 ? $chosen : (int) $order->get_customer_id();
		$customer    = $customer_id ? new \WC_Customer( $customer_id ) : null;

		if ( $is_f3 && '' !== trim( $order->get_billing_company() . $order->get_billing_first_name() . $order->get_billing_last_name() ) ) {
			$company = trim( $order->get_billing_company() );
			$name    = '' !== $company ? $company : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		} else {
			$first = $customer ? $customer->get_billing_first_name() : '';
			$last  = $customer ? $customer->get_billing_last_name() : '';
			if ( '' === trim( $first . $last ) ) {
				$first = $customer ? $customer->get_first_name() : $order->get_billing_first_name();
				$last  = $customer ? $customer->get_last_name() : $order->get_billing_last_name();
			}
			$name = trim( $first . ' ' . $last );
		}

		$street = $customer ? array( $customer->get_billing_address_1(), $customer->get_billing_address_2() ) : array();
		$town   = $customer ? trim( $customer->get_billing_postcode() . ' ' . $customer->get_billing_city() ) : '';
		$parts  = array_filter(
			array(
				implode( ' ', array_filter( $street ) ),
				$town,
				$customer ? $customer->get_billing_state() : '',
				$customer ? $customer->get_billing_country() : '',
			)
		);
		$email  = $customer && $customer->get_billing_email() ? $customer->get_billing_email() : ( $is_f3 ? '' : $order->get_billing_email() );
		$phone  = $customer && $customer->get_billing_phone() ? $customer->get_billing_phone() : ( $is_f3 ? '' : $order->get_billing_phone() );

		return array(
			'visible' => true,
			'name'    => $name,
			'nif'     => $nif,
			'address' => implode( ', ', $parts ),
			'email'   => $email,
			'phone'   => $phone,
		);
	}
}
