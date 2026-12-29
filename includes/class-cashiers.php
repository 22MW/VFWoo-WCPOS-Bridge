<?php
/**
 * Cashier accounts, managed from the bridge page: create, edit, deactivate and reactivate.
 *
 * Rules:
 * - Only from the admin area, for whoever runs the store. Never from the POS.
 * - The roles of the account are read again before every action; what the form says about them is not trusted.
 *   A manager only touches accounts whose single role is `pos_user`; an administrator, also the ones that are
 *   `pos_user` and `shop_manager`. Nobody touches here an administrator, themselves or any other account.
 * - Accounts are deactivated, never deleted: orders, drawers and closings keep their id.
 * - The password is only handed to WordPress. It is not stored, sent, logged or put in an address.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Cashiers {
	private const DISABLED_META = '_vfwoo_pos_disabled';
	private const POS_TOKENS    = '_wkwcpos_last_logged_in_token';
	private const FORM          = 'vfwoo_cashier_form_';

	public function __construct() {
		add_action( 'admin_post_vfwoo_webkul_save_cashier', array( $this, 'save' ) );
		add_action( 'admin_post_vfwoo_webkul_cashier_status', array( $this, 'change_status' ) );

		// A deactivated account does not log in, does not use the POS API and has no application passwords.
		add_filter( 'wp_authenticate_user', array( $this, 'block_login' ), 99, 2 );
		add_filter( 'wkwcpos_allow_user_roles_to_acess_pos_api', array( $this, 'block_api' ), 99, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'block_application_passwords' ), 99, 2 );
	}

	/**
	 * Address of the section, optionally with something to show in it.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return Admin::url( 'cajeros', $args );
	}

	/**
	 * Whether the account is deactivated for the POS. Webkul's own status counts too: its users screen
	 * shows it, and an administrator can deactivate or reactivate from there.
	 *
	 * @param mixed $user User.
	 */
	public static function is_disabled( $user ): bool {
		return $user instanceof \WP_User && 1 === (int) $user->user_status
			&& ( metadata_exists( 'user', $user->ID, self::DISABLED_META ) || array( 'pos_user' ) === self::granted( $user ) );
	}

	/**
	 * @param mixed $user     User, or an error from another filter.
	 * @param mixed $password Password as typed.
	 */
	public function block_login( $user, $password = '' ) {
		// With a wrong password WordPress gives its usual error, so the status of an account is not revealed.
		if ( ! self::is_disabled( $user ) || ! wp_check_password( (string) $password, $user->user_pass, $user->ID ) ) {
			return $user;
		}
		return new \WP_Error( 'vfwoo_pos_disabled', __( 'Esta cuenta está de baja. Habla con el gestor de la tienda.', 'vfwoo-webkul-pos-bridge' ) );
	}

	/**
	 * @param mixed $roles   Roles that can use the POS API.
	 * @param mixed $user_id User, as Webkul reads it.
	 */
	public function block_api( $roles, $user_id = 0 ) {
		return self::is_disabled( get_userdata( $user_id ) ) ? array() : $roles;
	}

	/**
	 * @param mixed $available Whether they are available.
	 * @param mixed $user      User.
	 */
	public function block_application_passwords( $available, $user = null ) {
		return self::is_disabled( $user ) ? false : $available;
	}

	/**
	 * Creates or edits an account.
	 */
	public function save(): void {
		$this->check_request( 'vfwoo_webkul_save_cashier' );

		$id     = absint( self::posted( 'cashier_id' ) );
		$target = $id ? get_userdata( $id ) : null;
		if ( $id && ! self::can_touch( $target ) ) {
			self::leave( 'forbidden' );
		}

		$fields   = array(
			'id'         => $id,
			'first_name' => sanitize_text_field( self::posted( 'first_name' ) ),
			'last_name'  => sanitize_text_field( self::posted( 'last_name' ) ),
			'email'      => trim( self::posted( 'email' ) ),
			'phone'      => sanitize_text_field( self::posted( 'phone' ) ),
			'outlet'     => absint( self::posted( 'outlet' ) ),
			'profile'    => $target && in_array( 'shop_manager', $target->roles, true ) ? 'manager' : 'cashier',
		);
		$password = self::posted( 'password' );

		// Only an administrator chooses the profile; for a manager it is always a cashier.
		if ( current_user_can( 'manage_options' ) && in_array( self::posted( 'profile' ), array( 'cashier', 'manager' ), true ) ) {
			$fields['profile'] = self::posted( 'profile' );
		}

		$outlets        = self::active_outlets();
		$current_outlet = $id ? self::outlet_of( $id ) : 0;
		if ( 1 === count( $outlets ) ) {
			$fields['outlet'] = (int) key( $outlets );
		} elseif ( ! $outlets ) {
			$fields['outlet'] = $current_outlet;
		}

		$error = self::validate( $fields, $password, $outlets, $current_outlet );
		if ( '' !== $error ) {
			set_transient( self::FORM . get_current_user_id(), $fields, MINUTE_IN_SECONDS );
			self::leave( $error, $id ? array( 'vfwoo_edit' => $id ) : array() );
		}

		$name = trim( $fields['first_name'] . ' ' . $fields['last_name'] );
		$data = wp_slash(
			array(
				'first_name'   => $fields['first_name'],
				'last_name'    => $fields['last_name'],
				'nickname'     => $name,
				'display_name' => $name,
				'user_email'   => $fields['email'],
			)
		);
		if ( '' !== $password ) {
			$data['user_pass'] = $password;
		}

		if ( $id ) {
			$user_id = wp_update_user( array( 'ID' => $id ) + $data );
		} else {
			$user_id = wp_insert_user(
				array(
					'user_login' => self::new_login( $fields['email'] ),
					'role'       => 'pos_user',
				) + $data
			);
		}
		if ( is_wp_error( $user_id ) ) {
			self::leave( 'failed' );
		}

		if ( $fields['outlet'] && $fields['outlet'] !== $current_outlet && ! self::assign_outlet( $user_id, $fields['outlet'] ) ) {
			if ( ! $id ) {
				wp_delete_user( $user_id );
			}
			self::leave( 'failed' );
		}
		update_user_meta( $user_id, 'billing_phone', $fields['phone'] );

		$user       = new \WP_User( $user_id );
		$is_manager = in_array( 'shop_manager', $user->roles, true );
		$changed    = ( 'manager' === $fields['profile'] ) !== $is_manager;
		if ( $changed ) {
			$is_manager ? $user->remove_role( 'shop_manager' ) : $user->add_role( 'shop_manager' );
		}

		if ( $id && ( $changed || '' !== $password ) ) {
			self::end_sessions( $id );
		}
		if ( $id && '' !== $password ) {
			// Copy of the old password that Webkul's own form keeps; nothing reads it.
			delete_user_meta( $id, 'wp_login_pass' );
		}
		self::leave( $id ? 'updated' : 'created' );
	}

	/**
	 * Deactivates or reactivates an account.
	 */
	public function change_status(): void {
		$id = absint( self::posted( 'cashier_id' ) );
		$this->check_request( 'vfwoo_webkul_cashier_status_' . $id );

		$user = get_userdata( $id );
		if ( ! self::can_touch( $user ) ) {
			self::leave( 'forbidden' );
		}

		if ( 'on' === self::posted( 'status' ) ) {
			self::set_status( $id, 0 );
			delete_user_meta( $id, self::DISABLED_META );
			self::leave( 'on' );
		}

		$drawers = self::open_drawers( $id );
		if ( $drawers && '1' !== self::posted( 'close_drawer' ) ) {
			self::leave( 'drawer_open', array( 'vfwoo_off' => $id ) );
		}

		update_user_meta(
			$id,
			self::DISABLED_META,
			array(
				'at' => time(),
				'by' => get_current_user_id(),
			)
		);
		self::set_status( $id, 1 );
		self::end_sessions( $id );
		self::leave( self::close_drawers( $id, $drawers ) ? 'off' : 'off_drawer' );
	}

	/**
	 * Section of the bridge page. One thing at a time: the list, the form or the notice before a deactivation.
	 */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only decides what to show; nothing is saved.
		$code = isset( $_GET['vfwoo_cashier'] ) ? sanitize_key( wp_unslash( $_GET['vfwoo_cashier'] ) ) : '';
		$edit = isset( $_GET['vfwoo_edit'] ) ? get_userdata( absint( $_GET['vfwoo_edit'] ) ) : false;
		$off  = isset( $_GET['vfwoo_off'] ) ? get_userdata( absint( $_GET['vfwoo_off'] ) ) : false;
		$new  = isset( $_GET['vfwoo_new'] );
		// phpcs:enable
		$edit    = self::can_touch( $edit ) ? $edit : null;
		$off     = self::can_touch( $off ) && ! self::is_disabled( $off ) ? $off : null;
		$outlets = self::active_outlets();

		if ( $off ) {
			self::render_deactivation( $off );
			return;
		}
		if ( $edit || ( $outlets && ( $new || isset( self::field_errors()[ $code ] ) ) ) ) {
			self::render_form( $edit, $outlets, $code );
			return;
		}
		$message = self::messages()[ $code ] ?? null;
		if ( $message ) {
			\VF_Admin_Kit::note( esc_html( $message[1] ), $message[0] );
		}
		self::render_list( (bool) $outlets );
	}

	/**
	 * @param bool $can_create Whether there is an active outlet for a new account.
	 */
	private static function render_list( bool $can_create ): void {
		$users = get_users(
			array(
				'role'    => 'pos_user',
				'orderby' => 'display_name',
			)
		);
		$new   = array(
			'label'   => __( 'Nuevo cajero', 'vfwoo-webkul-pos-bridge' ),
			'variant' => 'primary',
			'url'     => self::url( array( 'vfwoo_new' => 1 ) ),
		);

		\VF_Admin_Kit::hint(
			__( 'Las cuentas que entran en la caja.', 'vfwoo-webkul-pos-bridge' ),
			array( 'help' => __( 'Un cajero vende, cobra, anula y devuelve en su tienda, y no entra en el escritorio de WordPress. Un gestor, además, ve los informes, lleva productos, stock y clientes, y da de alta a los cajeros.', 'vfwoo-webkul-pos-bridge' ) )
		);
		if ( ! $can_create ) {
			\VF_Admin_Kit::note( esc_html__( 'La caja no tiene ninguna tienda activa. Hace falta una para dar de alta a un cajero.', 'vfwoo-webkul-pos-bridge' ), 'warning' );
		}
		if ( ! $users ) {
			\VF_Admin_Kit::empty_state( __( 'Todavía no hay cajeros', 'vfwoo-webkul-pos-bridge' ), __( 'Da de alta al primero con su nombre, su correo y una contraseña.', 'vfwoo-webkul-pos-bridge' ), $can_create ? $new : array() );
			return;
		}
		if ( $can_create ) {
			\VF_Admin_Kit::actions_start();
			\VF_Admin_Kit::button( $new['label'], $new );
			\VF_Admin_Kit::actions_end();
		}

		$outlets = self::outlet_names();
		$columns = array(
			'name'    => array(
				'label' => __( 'Nombre', 'vfwoo-webkul-pos-bridge' ),
				'grow'  => true,
			),
			'email'   => __( 'Correo', 'vfwoo-webkul-pos-bridge' ),
			'outlet'  => __( 'Tienda', 'vfwoo-webkul-pos-bridge' ),
			'profile' => __( 'Perfil', 'vfwoo-webkul-pos-bridge' ),
			'status'  => __( 'Estado', 'vfwoo-webkul-pos-bridge' ),
			'actions' => __( 'Acciones', 'vfwoo-webkul-pos-bridge' ),
		);
		\VF_Admin_Kit::table_start( $columns );
		foreach ( $users as $user ) {
			$can      = self::can_touch( $user );
			$disabled = self::is_disabled( $user );
			\VF_Admin_Kit::table_row(
				$columns,
				array(
					'name'    => '<strong>' . esc_html( $user->display_name ) . '</strong><br>' . esc_html( $user->user_login ),
					'email'   => $can ? esc_html( $user->user_email ) : '—',
					'outlet'  => esc_html( $outlets[ $user->ID ] ?? __( 'Sin tienda activa', 'vfwoo-webkul-pos-bridge' ) ),
					'profile' => esc_html( self::profile_name( (int) $user->ID ) ),
					'status'  => static function () use ( $disabled ): void {
						\VF_Admin_Kit::badge( $disabled ? __( 'De baja', 'vfwoo-webkul-pos-bridge' ) : __( 'Activo', 'vfwoo-webkul-pos-bridge' ), $disabled ? 'soft' : 'success' );
					},
					'actions' => $can ? static function () use ( $user, $disabled ): void {
						self::render_row_actions( (int) $user->ID, $disabled );
					} : '—',
				)
			);
		}
		\VF_Admin_Kit::table_end();
		if ( ! current_user_can( 'manage_options' ) ) {
			\VF_Admin_Kit::hint( __( 'Las cuentas de gestores y administradores solo las cambia un administrador.', 'vfwoo-webkul-pos-bridge' ) );
		}
	}

	private static function render_row_actions( int $user_id, bool $disabled ): void {
		\VF_Admin_Kit::button(
			__( 'Editar', 'vfwoo-webkul-pos-bridge' ),
			array(
				'small' => true,
				'url'   => self::url( array( 'vfwoo_edit' => $user_id ) ),
			)
		);
		if ( $disabled ) {
			self::status_button( __( 'Reactivar', 'vfwoo-webkul-pos-bridge' ), $user_id, array( 'status' => 'on' ), array( 'small' => true ) );
		} else {
			\VF_Admin_Kit::button(
				__( 'Dar de baja', 'vfwoo-webkul-pos-bridge' ),
				array(
					'small' => true,
					'url'   => self::url( array( 'vfwoo_off' => $user_id ) ),
				)
			);
		}
	}

	/**
	 * @param \WP_User|null     $edit    Account to edit, or null for a new one.
	 * @param array<int,string> $outlets Active outlets.
	 * @param string            $code    Result of the last attempt. If it was rejected, what was typed comes back.
	 */
	private static function render_form( ?\WP_User $edit, array $outlets, string $code ): void {
		$id     = $edit ? (int) $edit->ID : 0;
		$fields = array(
			'first_name' => $edit ? $edit->first_name : '',
			'last_name'  => $edit ? $edit->last_name : '',
			'email'      => $edit ? $edit->user_email : '',
			'phone'      => $edit ? (string) get_user_meta( $id, 'billing_phone', true ) : '',
			'outlet'     => $id ? self::outlet_of( $id ) : 0,
			'profile'    => $edit && in_array( 'shop_manager', $edit->roles, true ) ? 'manager' : 'cashier',
		);
		$error  = self::field_errors()[ $code ] ?? null;
		if ( $error ) {
			$typed = get_transient( self::FORM . get_current_user_id() );
			if ( is_array( $typed ) && ( $typed['id'] ?? -1 ) === $id ) {
				$fields = array_merge( $fields, $typed );
			}
			delete_transient( self::FORM . get_current_user_id() );

			// Next to its field; above only if that field is not in the form.
			$shown = 'outlet' !== $error[0] || count( $outlets ) > 1;
			\VF_Admin_Kit::note( esc_html( $shown ? __( 'No se ha guardado. Revisa el campo marcado y escribe otra vez la contraseña si la habías puesto.', 'vfwoo-webkul-pos-bridge' ) : $error[1] ), 'danger' );
		}
		$text = static function ( string $key, string $label, string $type, bool $required, string $hint = '' ) use ( $fields, $error ): void {
			$failed = $error && $key === $error[0];
			$attrs  = array( 'autocomplete' => 'password' === $type ? 'new-password' : 'off' );
			$attrs += $required ? array( 'required' => 'required' ) : array();
			$attrs += $failed ? array( 'autofocus' => 'autofocus' ) : array();
			\VF_Admin_Kit::row_start( 'vfwoo_cashier_' . $key, $label, array( 'required' => $required ) );
			\VF_Admin_Kit::input(
				array(
					'id'    => 'vfwoo_cashier_' . $key,
					'name'  => $key,
					'type'  => $type,
					'value' => $fields[ $key ] ?? '',
					'hint'  => $hint,
					'error' => $failed ? $error[1] : '',
					'full'  => true,
					'attrs' => $attrs,
				)
			);
			\VF_Admin_Kit::row_end();
		};

		\VF_Admin_Kit::form_start(
			array(
				'action'  => admin_url( 'admin-post.php' ),
				'savebar' => false,
				'attrs'   => array( 'autocomplete' => 'off' ),
			)
		);
		\VF_Admin_Kit::hidden( 'action', 'vfwoo_webkul_save_cashier' );
		\VF_Admin_Kit::hidden( 'cashier_id', (string) $id );
		wp_nonce_field( 'vfwoo_webkul_save_cashier' );

		/* translators: %s: name of the account. */
		\VF_Admin_Kit::card_start( $edit ? sprintf( __( 'Editar a %s', 'vfwoo-webkul-pos-bridge' ), $edit->display_name ) : __( 'Nuevo cajero', 'vfwoo-webkul-pos-bridge' ) );
		$text( 'first_name', __( 'Nombre', 'vfwoo-webkul-pos-bridge' ), 'text', true );
		$text( 'email', __( 'Correo', 'vfwoo-webkul-pos-bridge' ), 'email', true, __( 'Con él entra en la caja.', 'vfwoo-webkul-pos-bridge' ) );
		// Not the password field of the kit: that one lets the browser fill in the password of whoever is editing.
		$text(
			'password',
			__( 'Contraseña', 'vfwoo-webkul-pos-bridge' ),
			'password',
			! $edit,
			( $edit ? __( 'Vacía, no cambia. Si la cambias, se cierran sus sesiones.', 'vfwoo-webkul-pos-bridge' ) : __( 'Dásela tú: no se envía por correo.', 'vfwoo-webkul-pos-bridge' ) ) . ' ' . self::password_rule()
		);
		if ( count( $outlets ) > 1 ) {
			\VF_Admin_Kit::row_start( 'vfwoo_cashier_outlet', __( 'Tienda', 'vfwoo-webkul-pos-bridge' ), array( 'required' => true ) );
			\VF_Admin_Kit::select(
				array(
					'id'      => 'vfwoo_cashier_outlet',
					'name'    => 'outlet',
					'options' => array( '' => __( 'Elige una tienda', 'vfwoo-webkul-pos-bridge' ) ) + $outlets,
					'value'   => $fields['outlet'] ? (string) $fields['outlet'] : '',
					'error'   => $error && 'outlet' === $error[0] ? $error[1] : '',
					'attrs'   => array( 'required' => 'required' ),
				)
			);
			\VF_Admin_Kit::row_end();
		}
		\VF_Admin_Kit::card_end();

		\VF_Admin_Kit::fold_start( __( 'Más datos (opcional)', 'vfwoo-webkul-pos-bridge' ), array( 'open' => $edit || $error ) );
		$text( 'last_name', __( 'Apellidos', 'vfwoo-webkul-pos-bridge' ), 'text', false );
		$text( 'phone', __( 'Teléfono', 'vfwoo-webkul-pos-bridge' ), 'tel', false );
		if ( current_user_can( 'manage_options' ) ) {
			\VF_Admin_Kit::row_start( 'vfwoo_cashier_profile', __( 'Perfil', 'vfwoo-webkul-pos-bridge' ) );
			\VF_Admin_Kit::select(
				array(
					'id'      => 'vfwoo_cashier_profile',
					'name'    => 'profile',
					'options' => array(
						'cashier' => __( 'Cajero', 'vfwoo-webkul-pos-bridge' ),
						'manager' => __( 'Gestor', 'vfwoo-webkul-pos-bridge' ),
					),
					'value'   => $fields['profile'],
					'hint'    => __( 'Un gestor entra en WordPress y lleva la tienda. Solo un administrador puede elegirlo.', 'vfwoo-webkul-pos-bridge' ),
				)
			);
			\VF_Admin_Kit::row_end();
		}
		\VF_Admin_Kit::fold_end();

		\VF_Admin_Kit::actions_start();
		\VF_Admin_Kit::button(
			$edit ? __( 'Guardar cambios', 'vfwoo-webkul-pos-bridge' ) : __( 'Dar de alta', 'vfwoo-webkul-pos-bridge' ),
			array(
				'variant' => 'primary',
				'type'    => 'submit',
			)
		);
		\VF_Admin_Kit::button( __( 'Cancelar', 'vfwoo-webkul-pos-bridge' ), array( 'url' => self::url() ) );
		\VF_Admin_Kit::actions_end();
		\VF_Admin_Kit::ajax_form_end();
	}

	private static function render_deactivation( \WP_User $user ): void {
		$drawers = self::open_drawers( (int) $user->ID );

		/* translators: %s: name of the account. */
		\VF_Admin_Kit::card_start( sprintf( __( 'Dar de baja a %s', 'vfwoo-webkul-pos-bridge' ), $user->display_name ) );
		if ( $drawers ) {
			\VF_Admin_Kit::note( esc_html__( 'Tiene la caja abierta. Al darle de baja se cierra sola, sin contar el efectivo.', 'vfwoo-webkul-pos-bridge' ), 'warning' );
		}
		\VF_Admin_Kit::bullets(
			array(
				__( 'Sale de la caja en todos sus dispositivos y no puede volver a entrar.', 'vfwoo-webkul-pos-bridge' ),
				__( 'Sus ventas y cierres se conservan. Puedes reactivarle cuando quieras.', 'vfwoo-webkul-pos-bridge' ),
				__( 'Mira antes si tiene ventas sin conexión por enviar: se quedarían en su dispositivo hasta que le reactives.', 'vfwoo-webkul-pos-bridge' ),
			)
		);
		\VF_Admin_Kit::actions_start();
		self::status_button(
			$drawers ? __( 'Cerrar su caja y dar de baja', 'vfwoo-webkul-pos-bridge' ) : __( 'Dar de baja', 'vfwoo-webkul-pos-bridge' ),
			(int) $user->ID,
			array(
				'status'       => 'off',
				'close_drawer' => $drawers ? '1' : '0',
			),
			array( 'variant' => 'danger' )
		);
		\VF_Admin_Kit::button( __( 'Cancelar', 'vfwoo-webkul-pos-bridge' ), array( 'url' => self::url() ) );
		\VF_Admin_Kit::actions_end();
		\VF_Admin_Kit::card_end();
	}

	/**
	 * Button that deactivates or reactivates.
	 *
	 * @param array<string,string> $fields What change_status() reads.
	 * @param array<string,mixed>  $args   Look of the button.
	 */
	private static function status_button( string $label, int $user_id, array $fields, array $args ): void {
		\VF_Admin_Kit::post_button(
			$label,
			$args + array(
				'url'    => admin_url( 'admin-post.php' ),
				'nonce'  => 'vfwoo_webkul_cashier_status_' . $user_id,
				'form'   => true,
				'fields' => $fields + array(
					'action'     => 'vfwoo_webkul_cashier_status',
					'cashier_id' => $user_id,
				),
			)
		);
	}

	/**
	 * Results shown above the list: kind of notice and text.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function messages(): array {
		return array(
			'here'       => array( '', __( 'Los usuarios de la caja se gestionan aquí.', 'vfwoo-webkul-pos-bridge' ) ),
			'created'    => array( 'success', __( 'Cajero creado. Ya puede entrar en la caja con su correo y su contraseña.', 'vfwoo-webkul-pos-bridge' ) ),
			'updated'    => array( 'success', __( 'Cambios guardados.', 'vfwoo-webkul-pos-bridge' ) ),
			'off'        => array( 'success', __( 'Cuenta de baja. Ya no puede entrar en la caja.', 'vfwoo-webkul-pos-bridge' ) ),
			'off_drawer' => array( 'warning', __( 'Cuenta de baja, pero su caja no se ha podido cerrar y sigue abierta.', 'vfwoo-webkul-pos-bridge' ) ),
			'on'         => array( 'success', __( 'Cuenta reactivada. Entra con su contraseña de siempre.', 'vfwoo-webkul-pos-bridge' ) ),
			'forbidden'  => array( 'danger', __( 'No puedes cambiar esa cuenta.', 'vfwoo-webkul-pos-bridge' ) ),
			'failed'     => array( 'danger', __( 'No se ha podido guardar. Inténtalo de nuevo.', 'vfwoo-webkul-pos-bridge' ) ),
		);
	}

	/**
	 * Rejections of the form: field and text.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function field_errors(): array {
		return array(
			'name'        => array( 'first_name', __( 'Falta el nombre.', 'vfwoo-webkul-pos-bridge' ) ),
			'email'       => array( 'email', __( 'El correo no es válido.', 'vfwoo-webkul-pos-bridge' ) ),
			'email_used'  => array( 'email', __( 'Ya hay una cuenta con ese correo. Usa otro.', 'vfwoo-webkul-pos-bridge' ) ),
			'phone'       => array( 'phone', __( 'El teléfono no es válido.', 'vfwoo-webkul-pos-bridge' ) ),
			'password'    => array( 'password', __( 'La contraseña no vale.', 'vfwoo-webkul-pos-bridge' ) ),
			'outlet'      => array( 'outlet', __( 'Elige una tienda activa.', 'vfwoo-webkul-pos-bridge' ) ),
			'outlet_busy' => array( 'outlet', __( 'Tiene la caja abierta. Debe cerrarla antes de cambiar de tienda.', 'vfwoo-webkul-pos-bridge' ) ),
		);
	}

	private static function password_rule(): string {
		return __( 'De 8 a 128 caracteres, sin comillas, barras invertidas, «<», «%» ni espacios al principio, al final o seguidos.', 'vfwoo-webkul-pos-bridge' );
	}

	/**
	 * Code of the first problem in the form, or an empty string.
	 *
	 * @param array<string,mixed> $fields         Form.
	 * @param string              $password       Password as typed.
	 * @param array<int,string>   $outlets        Active outlets.
	 * @param int                 $current_outlet Active outlet the account has now.
	 */
	private static function validate( array $fields, string $password, array $outlets, int $current_outlet ): string {
		if ( '' === $fields['first_name'] ) {
			return 'name';
		}
		if ( ! is_email( $fields['email'] ) || sanitize_email( $fields['email'] ) !== $fields['email'] || strlen( $fields['email'] ) > 100 ) {
			return 'email';
		}
		foreach ( array( email_exists( $fields['email'] ), username_exists( $fields['email'] ) ) as $owner ) {
			if ( $owner && (int) $owner !== $fields['id'] ) {
				return 'email_used';
			}
		}
		// WordPress, WooCommerce and Webkul clean passwords in different ways: the characters they disagree on are left out.
		if ( ( ! $fields['id'] || '' !== $password )
			&& ( mb_strlen( $password ) < 8 || strlen( $password ) > 128 || preg_match( '/[\'"\\\\<%]/', $password ) || sanitize_text_field( $password ) !== $password ) ) {
			return 'password';
		}
		if ( '' !== $fields['phone'] && ! \WC_Validation::is_phone( $fields['phone'] ) ) {
			return 'phone';
		}
		if ( ! isset( $outlets[ $fields['outlet'] ] ) && ( $outlets || ! $fields['id'] ) ) {
			return 'outlet';
		}
		if ( $fields['id'] && $current_outlet && $fields['outlet'] !== $current_outlet && self::open_drawers( $fields['id'] ) ) {
			return 'outlet_busy';
		}
		return '';
	}

	/**
	 * Whether the current user can manage this account here, from the roles it has right now.
	 *
	 * @param mixed $user Account.
	 */
	private static function can_touch( $user ): bool {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'manage_woocommerce' ) || get_current_user_id() === (int) $user->ID || Profiles::is_admin( (int) $user->ID ) ) {
			return false;
		}
		$granted = self::granted( $user );
		if ( array( 'pos_user' ) === $granted && Profiles::is_cashier( (int) $user->ID ) ) {
			return true;
		}
		return array( 'pos_user', 'shop_manager' ) === $granted && current_user_can( 'manage_options' );
	}

	/**
	 * Roles and separate permissions given to an account, sorted.
	 *
	 * @return string[]
	 */
	private static function granted( \WP_User $user ): array {
		$granted = array_map( 'strval', array_keys( array_filter( (array) $user->caps ) ) );
		sort( $granted );
		return $granted;
	}

	private static function profile_name( int $user_id ): string {
		if ( Profiles::is_admin( $user_id ) ) {
			return __( 'Administrador', 'vfwoo-webkul-pos-bridge' );
		}
		return Profiles::is_manager( $user_id ) ? __( 'Gestor', 'vfwoo-webkul-pos-bridge' ) : __( 'Cajero', 'vfwoo-webkul-pos-bridge' );
	}

	/**
	 * Free user name taken from the email.
	 */
	private static function new_login( string $email ): string {
		$base  = substr( sanitize_user( strtok( $email, '@' ), true ), 0, 45 );
		$base  = '' !== $base ? $base : 'cajero';
		$login = $base;
		for ( $i = 2; username_exists( $login ); $i++ ) {
			$login = $base . $i;
		}
		return $login;
	}

	/**
	 * @return array<int,string> Name by id.
	 */
	private static function active_outlets(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
		$rows = $wpdb->get_results( "SELECT id, outlet_name FROM {$wpdb->prefix}woocommerce_pos_outlets WHERE outlet_status = 0 ORDER BY outlet_name" );
		return array_map( 'strval', array_column( (array) $rows, 'outlet_name', 'id' ) );
	}

	/**
	 * @return array<int,string> Name of the active outlet by user id.
	 */
	private static function outlet_names(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own tables.
		$rows = $wpdb->get_results( "SELECT map.user_id, outlet.outlet_name FROM {$wpdb->prefix}woocommerce_pos_outlet_map map JOIN {$wpdb->prefix}woocommerce_pos_outlets outlet ON outlet.id = map.outlet_id WHERE outlet.outlet_status = 0" );
		return array_map( 'strval', array_column( (array) $rows, 'outlet_name', 'user_id' ) );
	}

	private static function outlet_of( int $user_id ): int {
		return Profiles::outlet_id( $user_id );
	}

	private static function assign_outlet( int $user_id, int $outlet_id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_pos_outlet_map';
		$data  = array( 'outlet_id' => $outlet_id );
		$where = array( 'user_id' => $user_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Webkul's own table.
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d LIMIT 1", $user_id ) );
		$result = $exists ? $wpdb->update( $table, $data, $where, '%d', '%d' ) : $wpdb->insert( $table, $data + $where, '%d' );
		// phpcs:enable
		return false !== $result;
	}

	/**
	 * Drawers this account has open. Webkul's `later` is an open drawer without an opening amount.
	 *
	 * @return int[]
	 */
	private static function open_drawers( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Webkul's own table.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}woocommerce_pos_drawer WHERE opened_by = %d AND status IN ('open', 'later')", $user_id ) ) );
	}

	/**
	 * Closes drawers as Webkul does on its own: with the expected amount and its own note, which marks them as automatic.
	 *
	 * @param int[] $drawers Drawers.
	 */
	private static function close_drawers( int $user_id, array $drawers ): bool {
		if ( ! $drawers ) {
			return true;
		}
		if ( ! class_exists( 'WKWC_POS\\Api\\Includes\\Drawer\\WKWCPOS_API_Manage_Drawer' ) ) {
			return false;
		}
		$manager = new \WKWC_POS\Api\Includes\Drawer\WKWCPOS_API_Manage_Drawer();
		$closed  = true;
		foreach ( $drawers as $drawer ) {
			// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Webkul compares the note with its own text.
			$response = $manager->close_open_drawer( $user_id, esc_html__( 'Auto drawer closed by system.', 'wc_pos' ), $drawer );
			$closed   = ! empty( $response['success'] ) && $closed;
		}
		return $closed;
	}

	private static function set_status( int $user_id, int $status ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no function for this column; Webkul reads it.
		$wpdb->update( $wpdb->users, array( 'user_status' => $status ), array( 'ID' => $user_id ), '%d', '%d' );
		clean_user_cache( $user_id );
	}

	/**
	 * Closes every session of the account, in WordPress and in the POS.
	 */
	private static function end_sessions( int $user_id ): void {
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		delete_user_meta( $user_id, self::POS_TOKENS );
	}

	private function check_request( string $nonce ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Requirements::are_met() ) {
			wp_die( esc_html__( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is cleaned where it is used; the nonce is checked first.
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
	}

	/**
	 * @param string              $code Result to show.
	 * @param array<string,mixed> $args More arguments of the address.
	 */
	private static function leave( string $code, array $args = array() ): void {
		wp_safe_redirect( self::url( array( 'vfwoo_cashier' => $code ) + $args ) );
		exit;
	}
}
