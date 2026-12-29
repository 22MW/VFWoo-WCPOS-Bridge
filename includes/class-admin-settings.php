<?php
/**
 * The "Ajustes" section of the bridge page: one form, saved without reloading.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Admin_Settings {
	private const ACTION = 'vfwoo_webkul_save_settings';

	public static function register_hooks(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/**
	 * Saves the form. A setting that does not come in the request, or that cannot be used now, stays as it was.
	 * The answer only carries a message, never what was saved.
	 */
	public static function save(): void {
		Admin::check_ajax( self::ACTION );

		if ( Capabilities::invoices() ) {
			self::save_switch( Own_Template::OPTION, 'vfwoo_own_template' );
			self::save_switch( Pdf_Actions::OPTION_EMAIL, 'vfwoo_email_pdf' );
		}
		self::save_switch( Admin_Notices::OPTION_HIDE_COMPAT, 'vfwoo_hide_compat' );
		self::save_login();
		$catalog = self::save_filters();

		wp_send_json_success(
			array(
				'message' => $catalog
					? __( 'Guardado. Cada caja avisará para recargar sus productos.', 'vfwoo-webkul-pos-bridge' )
					: __( 'Cambios guardados.', 'vfwoo-webkul-pos-bridge' ),
			)
		);
	}

	private static function save_switch( string $option, string $field ): void {
		$value = self::posted( $field );
		if ( null !== $value ) {
			update_option( $option, '1' === $value ? '1' : '0', false );
		}
	}

	private static function save_login(): void {
		$login = Login_Screen::settings();
		foreach ( $login as $key => $old ) {
			$value = self::posted( 'vfwoo_login_' . $key );
			if ( null !== $value ) {
				$login[ $key ] = is_bool( $old ) ? '1' === $value : $value;
			}
		}
		if ( Login_Screen::settings() !== $login ) {
			update_option( Login_Screen::OPTION, $login, false );
		}
	}

	/**
	 * Saves the filters of the catalog and, only if they are others, asks the registers to reload.
	 *
	 * @return bool Whether they changed.
	 */
	private static function save_filters(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in save().
		if ( ! isset( $_POST['vfwoo_filter_taxonomies'] ) || ! is_array( $_POST['vfwoo_filter_taxonomies'] ) ) {
			return false;
		}
		$available = array_keys( Catalog_Integration::available_taxonomies() );
		$chosen    = array_values( array_intersect( $available, array_map( 'sanitize_key', wp_unslash( $_POST['vfwoo_filter_taxonomies'] ) ) ) );
		// phpcs:enable
		$before    = Catalog_Integration::selected_taxonomies();
		if ( ! array_diff( $chosen, $before ) && ! array_diff( $before, $chosen ) ) {
			return false;
		}

		// The ones of a plugin that is off now are kept for when it comes back.
		$stored = get_option( Catalog_Integration::OPTION, array() );
		$absent = is_array( $stored ) ? array_diff( array_map( 'sanitize_key', $stored ), $available ) : array();
		update_option( Catalog_Integration::OPTION, array_values( array_merge( $chosen, $absent ) ) );
		Catalog_Integration::bump_catalog_version();
		return true;
	}

	/**
	 * A text of the form, or null if it does not come.
	 */
	private static function posted( string $field ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in save().
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : null;
	}

	public static function render(): void {
		$login = Login_Screen::settings();

		\VF_Admin_Kit::ajax_form_start( self::ACTION, self::ACTION );
		self::render_documents( Capabilities::invoices() );
		self::render_catalog();

		\VF_Admin_Kit::fold_start( __( 'Pantalla de acceso', 'vfwoo-webkul-pos-bridge' ) );
		self::text_row(
			'vfwoo_login_heading',
			__( 'Título', 'vfwoo-webkul-pos-bridge' ),
			$login['heading'],
			__( 'Lo que se lee arriba al entrar en la caja. Vacío, sale el de Webkul.', 'vfwoo-webkul-pos-bridge' )
		);
		self::text_row(
			'vfwoo_login_footer',
			__( 'Texto de abajo', 'vfwoo-webkul-pos-bridge' ),
			$login['footer'],
			__( 'Sustituye a «Un producto de Webkul». Vacío, no cambia.', 'vfwoo-webkul-pos-bridge' )
		);
		self::toggle_row(
			'vfwoo_login_hide_version',
			__( 'Ocultar la versión de Webkul', 'vfwoo-webkul-pos-bridge' ),
			$login['hide_version'],
			__( 'Quita la línea con el número de versión.', 'vfwoo-webkul-pos-bridge' )
		);
		\VF_Admin_Kit::fold_end();

		\VF_Admin_Kit::fold_start( __( 'Demostración', 'vfwoo-webkul-pos-bridge' ) );
		self::toggle_row(
			'vfwoo_login_demo',
			__( 'Entrar con una cuenta de prueba', 'vfwoo-webkul-pos-bridge' ),
			$login['demo'],
			__( 'Deja el usuario y la contraseña ya escritos en la pantalla de acceso.', 'vfwoo-webkul-pos-bridge' ),
			__( 'Pensado para enseñar la caja a otras personas. En una tienda de verdad, déjalo apagado.', 'vfwoo-webkul-pos-bridge' )
		);
		\VF_Admin_Kit::group_start(
			array(
				'show_if' => 'vfwoo_login_demo',
				'hidden'  => ! $login['demo'],
			)
		);
		\VF_Admin_Kit::note(
			wp_kses( __( '<strong>Atención:</strong> cualquiera que abra la pantalla de acceso verá este usuario y esta contraseña. Usa solo una cuenta de prueba, sin datos reales y con una contraseña que no uses en ningún otro sitio.', 'vfwoo-webkul-pos-bridge' ), array( 'strong' => array() ) ),
			'warning'
		);
		// Plain text on purpose, also the password: it is public in the login screen, and in a password field the browser
		// could fill in the administrator's own one.
		self::text_row( 'vfwoo_login_user', __( 'Usuario', 'vfwoo-webkul-pos-bridge' ), $login['user'] );
		self::text_row( 'vfwoo_login_pass', __( 'Contraseña', 'vfwoo-webkul-pos-bridge' ), $login['pass'] );
		\VF_Admin_Kit::group_end();
		\VF_Admin_Kit::fold_end();

		\VF_Admin_Kit::fold_start( __( 'Avanzado', 'vfwoo-webkul-pos-bridge' ) );
		self::toggle_row(
			'vfwoo_hide_compat',
			__( 'Ocultar el aviso de compatibilidad de WooCommerce', 'vfwoo-webkul-pos-bridge' ),
			Admin_Notices::hide_compat_notice(),
			__( 'No avisa de los plugins que no dicen si son compatibles.', 'vfwoo-webkul-pos-bridge' ),
			__( 'Los plugins que se declaran incompatibles siguen avisando. Aparte de esto, en el editor de plantillas de factura de Webkul nunca salen avisos, para que no se guarden dentro del ticket.', 'vfwoo-webkul-pos-bridge' )
		);
		\VF_Admin_Kit::fold_end();

		\VF_Admin_Kit::savebar( __( 'Hay cambios sin guardar.', 'vfwoo-webkul-pos-bridge' ), __( 'Guardar ajustes', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::ajax_form_end();
	}

	/**
	 * @param bool $invoices Whether the invoicing plugin is here. Without it the choice is shown but cannot be changed.
	 */
	private static function render_documents( bool $invoices ): void {
		\VF_Admin_Kit::card_start( __( 'Ticket y correo', 'vfwoo-webkul-pos-bridge' ) );
		if ( ! $invoices ) {
			\VF_Admin_Kit::note( esc_html__( 'Estos dos ajustes necesitan VFWoo Invoices. Se conserva lo que habías elegido.', 'vfwoo-webkul-pos-bridge' ) );
		}
		self::toggle_row(
			'vfwoo_own_template',
			__( 'Usar el ticket del bridge', 'vfwoo-webkul-pos-bridge' ),
			'1' === get_option( Own_Template::OPTION, '0' ),
			__( 'Un ticket ya preparado, con los datos de tu tienda y el número de factura.', 'vfwoo-webkul-pos-bridge' ),
			__( 'El logo, el nombre, el NIF, la dirección, el teléfono, el correo y el pie salen de VFWoo Invoices. Lleva el QR si usas Verifactu y los datos del cliente en las facturas completas. Con él no se usan las plantillas de Webkul. Apagado, cada plantilla de Webkul puede llevar las variables ${vfwoo_*} desde su editor. Se nota al recargar la caja.', 'vfwoo-webkul-pos-bridge' ),
			! $invoices
		);
		self::toggle_row(
			'vfwoo_email_pdf',
			__( 'Enviar la factura en PDF', 'vfwoo-webkul-pos-bridge' ),
			Pdf_Actions::email_enabled(),
			__( 'Va adjunta en el correo del botón «Send order email» de la caja.', 'vfwoo-webkul-pos-bridge' ),
			__( 'Se adjunta cada vez que se pulsa ese botón, si la factura ya tiene número y se puede imprimir. Solo la recibe el cliente. Los demás correos de VFWoo no cambian.', 'vfwoo-webkul-pos-bridge' ),
			! $invoices
		);
		\VF_Admin_Kit::card_end();
	}

	private static function render_catalog(): void {
		$options = array();
		$names   = array();
		foreach ( Catalog_Integration::available_taxonomies() as $slug => $taxonomy ) {
			$options[ $slug ] = (string) $taxonomy->labels->name;
			$names[]          = $options[ $slug ];
		}
		$times = array_count_values( $names );
		foreach ( $options as $slug => $name ) {
			// Two plugins can call theirs the same, for example "Marcas".
			$options[ $slug ] = $times[ $name ] > 1 ? $name . ' (' . $slug . ')' : $name;
		}

		\VF_Admin_Kit::card_start( __( 'Catálogo', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::row_start(
			'',
			__( 'Filtros en la caja', 'vfwoo-webkul-pos-bridge' ),
			array( 'help' => __( 'Las categorías y los atributos ya los pone Webkul. Al cambiar los filtros, cada caja avisa al cajero de que recargue sus productos (Resync → Products).', 'vfwoo-webkul-pos-bridge' ) )
		);
		\VF_Admin_Kit::hidden( 'vfwoo_filter_taxonomies[]', '' ); // So that "none" also travels.
		\VF_Admin_Kit::checks(
			array(
				'name'    => 'vfwoo_filter_taxonomies',
				'options' => $options,
				'value'   => Catalog_Integration::selected_taxonomies(),
				'hint'    => __( 'Por qué puede filtrar el cajero los productos.', 'vfwoo-webkul-pos-bridge' ),
			)
		);
		\VF_Admin_Kit::row_end();
		\VF_Admin_Kit::card_end();
	}

	private static function toggle_row( string $id, string $label, bool $checked, string $hint, string $help = '', bool $disabled = false ): void {
		\VF_Admin_Kit::row_start(
			$id,
			$label,
			array(
				'help'     => $help,
				'disabled' => $disabled,
			)
		);
		\VF_Admin_Kit::toggle(
			array(
				'id'       => $id,
				'name'     => $id,
				'value'    => '1',
				'off'      => '0',
				'checked'  => $checked,
				'disabled' => $disabled,
				'hint'     => $hint,
			)
		);
		\VF_Admin_Kit::row_end();
	}

	private static function text_row( string $id, string $label, string $value, string $hint = '' ): void {
		\VF_Admin_Kit::row_start( $id, $label );
		\VF_Admin_Kit::input(
			array(
				'id'    => $id,
				'name'  => $id,
				'value' => $value,
				'hint'  => $hint,
				'full'  => true,
				'attrs' => array( 'autocomplete' => 'off' ),
			)
		);
		\VF_Admin_Kit::row_end();
	}
}
