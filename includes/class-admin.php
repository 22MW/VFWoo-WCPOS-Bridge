<?php
/**
 * The bridge page in the admin area: one page, with its sections in `&section=`, made with the 22MW Admin Kit.
 *
 * Whoever runs the store sees Cajeros, Ofertas and Estado. Funciones and Ajustes are only for an administrator, to
 * look at them and to save them: the server checks it in both cases.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Admin {
	public const PAGE = 'vfwoo-webkul-pos-bridge';

	/**
	 * Permission to look at Funciones and Ajustes and to save them.
	 */
	private const SETTINGS_CAP = 'manage_options';

	public function __construct() {
		// Webkul adds its menu at 99.
		add_action( 'admin_menu', array( $this, 'add_menu' ), 100 );
		add_filter( 'wkwcpos_modify_settings_tabs', array( $this, 'add_pos_settings_tab' ) );
		add_action( 'admin_init', array( $this, 'leave_pos_settings_tab' ) );
		// After the other plugins that carry the kit: its texts are shared and the last one wins.
		add_action( 'admin_init', array( $this, 'setup_kit' ), 20 );
		add_action( 'admin_post_vfwoo_webkul_save_filters', array( $this, 'save_filters' ) );
		add_action( 'admin_post_vfwoo_webkul_save_login', array( $this, 'save_login' ) );
		add_action( 'admin_post_vfwoo_webkul_save_notices', array( $this, 'save_notices' ) );
		add_action( 'admin_post_vfwoo_webkul_save_template', array( $this, 'save_template' ) );
		add_action( 'admin_post_vfwoo_webkul_save_email_pdf', array( $this, 'save_email_pdf' ) );
		Admin_Status::register_hooks();
	}

	/**
	 * Address of a section of the page.
	 *
	 * @param string              $section Section id (see sections()).
	 * @param array<string,mixed> $args    More query arguments.
	 */
	public static function url( string $section, array $args = array() ): string {
		return add_query_arg(
			array(
				'page'    => self::PAGE,
				'section' => $section,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Ends a save: goes back to the section it belongs to, never to the address the browser says it comes from.
	 *
	 * @param string              $section Section id.
	 * @param array<string,mixed> $args    More query arguments.
	 */
	public static function leave( string $section, array $args = array() ): void {
		wp_safe_redirect( self::url( $section, $args ) );
		exit;
	}

	/**
	 * Every save of Funciones and Ajustes starts here: permission and nonce, or 403 and nothing changes.
	 *
	 * @param string $nonce Nonce action.
	 */
	public static function check_settings_request( string $nonce ): void {
		if ( ! current_user_can( self::SETTINGS_CAP ) || ! Requirements::are_met() ) {
			self::forbid();
		}
		check_admin_referer( $nonce );
	}

	private static function forbid(): void {
		wp_die( esc_html__( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Sections of the page, in order. Without WooCommerce or Webkul there is only Estado.
	 *
	 * @return array<string,array{label:string,cap:string,render:callable}>
	 */
	private static function sections(): array {
		$sections = array();
		if ( Requirements::are_met() ) {
			$sections['cajeros'] = array(
				'label'  => __( 'Cajeros', 'vfwoo-webkul-pos-bridge' ),
				'cap'    => 'manage_woocommerce',
				'render' => array( Cashiers::class, 'render' ),
			);
			// Only when its module is active.
			if ( has_action( 'vfwoo_webkul_bridge_offers' ) ) {
				$sections['ofertas'] = array(
					'label'  => __( 'Ofertas', 'vfwoo-webkul-pos-bridge' ),
					'cap'    => 'manage_woocommerce',
					'render' => static function (): void {
						/**
						 * The "Ofertas" section, painted by its module.
						 */
						do_action( 'vfwoo_webkul_bridge_offers' );
					},
				);
			}
			$sections['funciones'] = array(
				'label'  => __( 'Funciones', 'vfwoo-webkul-pos-bridge' ),
				'cap'    => self::SETTINGS_CAP,
				'render' => array( Module_Registry::class, 'render_admin_section' ),
			);
			$sections['ajustes']   = array(
				'label'  => __( 'Ajustes', 'vfwoo-webkul-pos-bridge' ),
				'cap'    => self::SETTINGS_CAP,
				'render' => array( self::class, 'render_settings' ),
			);
		}
		$sections['estado'] = array(
			'label'  => __( 'Estado', 'vfwoo-webkul-pos-bridge' ),
			'cap'    => 'manage_woocommerce',
			'render' => array( Admin_Status::class, 'render' ),
		);
		return $sections;
	}

	/**
	 * The section asked for in the address; the first one if it says nothing or something unknown.
	 */
	private static function current_section(): string {
		$sections = self::sections();
		$asked    = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides what to show.
		return isset( $sections[ $asked ] ) ? $asked : (string) array_key_first( $sections );
	}

	private static function is_page( string $slug ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		return isset( $_GET['page'] ) && $slug === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	public function add_pos_settings_tab( $tabs ): array {
		$tabs['vfwoo-bridge'] = '<span class="dashicons dashicons-shield"></span>' . esc_html__( 'VFWoo Bridge', 'vfwoo-webkul-pos-bridge' );
		return $tabs;
	}

	/**
	 * The tab in Webkul's settings only leads to the bridge page: the kit would also dress Webkul's screen.
	 */
	public function leave_pos_settings_tab(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides where to go.
		if ( 'vfwoo-bridge' === $tab && self::is_page( 'wc-pos-settings' ) && current_user_can( 'manage_woocommerce' ) ) {
			self::leave( (string) array_key_first( self::sections() ) );
		}
	}

	/**
	 * Under Webkul's "Punto de venta"; under WooCommerce only if that menu does not exist.
	 */
	public function add_menu(): void {
		$hook = add_submenu_page(
			isset( $GLOBALS['admin_page_hooks']['pos-system'] ) ? 'pos-system' : 'woocommerce',
			__( 'VFWoo Webkul POS Bridge', 'vfwoo-webkul-pos-bridge' ),
			__( 'VFWoo Bridge', 'vfwoo-webkul-pos-bridge' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'check_section' ) );
		}
	}

	/**
	 * Before anything is printed: a section that is not for this account answers 403.
	 */
	public function check_section(): void {
		if ( ! current_user_can( self::sections()[ self::current_section() ]['cap'] ) ) {
			self::forbid();
		}
	}

	/**
	 * Loads the kit only on the bridge page. `theme` is not set: it is shared with VFWoo Invoices, which sets its own.
	 */
	public function setup_kit(): void {
		if ( ! self::is_page( self::PAGE ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		\VF_Admin_Kit::setup(
			array(
				'base_url' => VFWOO_WEBKUL_URL . '22mw-admin-kit/',
				'pages'    => array( self::PAGE ),
				'labels'   => array(
					'menu'       => __( 'Menú', 'vfwoo-webkul-pos-bridge' ),
					'help'       => __( 'Ayuda', 'vfwoo-webkul-pos-bridge' ),
					'close'      => __( 'Cerrar', 'vfwoo-webkul-pos-bridge' ),
					'ok'         => __( 'Aceptar', 'vfwoo-webkul-pos-bridge' ),
					'cancel'     => __( 'Cancelar', 'vfwoo-webkul-pos-bridge' ),
					'copied'     => __( 'Copiado.', 'vfwoo-webkul-pos-bridge' ),
					'show'       => __( 'Mostrar', 'vfwoo-webkul-pos-bridge' ),
					'hide'       => __( 'Ocultar', 'vfwoo-webkul-pos-bridge' ),
					'remove'     => __( 'Quitar', 'vfwoo-webkul-pos-bridge' ),
					'error'      => __( 'Algo ha fallado. Inténtalo de nuevo.', 'vfwoo-webkul-pos-bridge' ),
					'theme'      => __( 'Modo día o noche', 'vfwoo-webkul-pos-bridge' ),
					'select_all' => __( 'Seleccionar todo', 'vfwoo-webkul-pos-bridge' ),
					'select'     => __( 'Seleccionar', 'vfwoo-webkul-pos-bridge' ),
					'bulk'       => __( 'Acciones en lote', 'vfwoo-webkul-pos-bridge' ),
					'apply'      => __( 'Aplicar', 'vfwoo-webkul-pos-bridge' ),
					'loading'    => __( 'Cargando…', 'vfwoo-webkul-pos-bridge' ),
					'details'    => __( 'Detalles', 'vfwoo-webkul-pos-bridge' ),
					'previous'   => __( 'Anterior', 'vfwoo-webkul-pos-bridge' ),
					'next'       => __( 'Siguiente', 'vfwoo-webkul-pos-bridge' ),
				),
			)
		);
	}

	public function save_filters(): void {
		self::check_settings_request( 'vfwoo_webkul_save_filters' );

		$posted = isset( $_POST['vfwoo_filter_taxonomies'] ) && is_array( $_POST['vfwoo_filter_taxonomies'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['vfwoo_filter_taxonomies'] ) )
			: array();
		update_option( Catalog_Integration::OPTION, array_values( array_intersect( $posted, array_keys( Catalog_Integration::available_taxonomies() ) ) ) );
		Catalog_Integration::bump_catalog_version();

		self::leave( 'ajustes', array( 'vfwoo_saved' => 'catalog' ) );
	}

	public function save_login(): void {
		self::check_settings_request( 'vfwoo_webkul_save_login' );

		$text = static function ( string $key ): string {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		};

		update_option(
			Login_Screen::OPTION,
			array(
				'heading'      => $text( 'vfwoo_login_heading' ),
				'footer'       => $text( 'vfwoo_login_footer' ),
				'hide_version' => ! empty( $_POST['vfwoo_login_hide_version'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
				'demo'         => ! empty( $_POST['vfwoo_login_demo'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
				'user'         => $text( 'vfwoo_login_user' ),
				'pass'         => $text( 'vfwoo_login_pass' ),
			),
			false
		);

		self::leave( 'ajustes', array( 'vfwoo_saved' => '1' ) );
	}

	public function save_template(): void {
		self::check_settings_request( 'vfwoo_webkul_save_template' );

		update_option( Own_Template::OPTION, ! empty( $_POST['vfwoo_own_template'] ) ? '1' : '0', false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		self::leave( 'ajustes', array( 'vfwoo_saved' => '1' ) );
	}

	public function save_email_pdf(): void {
		self::check_settings_request( 'vfwoo_webkul_save_email_pdf' );

		update_option( Pdf_Actions::OPTION_EMAIL, ! empty( $_POST['vfwoo_email_pdf'] ) ? '1' : '0', false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		self::leave( 'ajustes', array( 'vfwoo_saved' => '1' ) );
	}

	public function save_notices(): void {
		self::check_settings_request( 'vfwoo_webkul_save_notices' );

		update_option( Admin_Notices::OPTION_HIDE_COMPAT, ! empty( $_POST['vfwoo_hide_compat'] ) ? '1' : '0', false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.

		self::leave( 'ajustes', array( 'vfwoo_saved' => '1' ) );
	}

	public function render(): void {
		$sections = self::sections();
		$current  = self::current_section();
		if ( ! current_user_can( $sections[ $current ]['cap'] ) ) {
			return;
		}

		$nav = array();
		foreach ( $sections as $id => $section ) {
			if ( current_user_can( $section['cap'] ) ) {
				$nav[] = array(
					'label'  => $section['label'],
					'url'    => self::url( $id ),
					'active' => $id === $current,
				);
			}
		}

		\VF_Admin_Kit::page_start(
			array(
				'title'     => $sections[ $current ]['label'] . ' · ' . __( 'VFWoo Bridge', 'vfwoo-webkul-pos-bridge' ),
				'brand'     => __( 'VFWoo Bridge', 'vfwoo-webkul-pos-bridge' ),
				'state'     => Requirements::are_met() ? 'ok' : 'error',
				'version'   => VFWOO_WEBKUL_VERSION,
				'nav_style' => 'header',
				'nav'       => $nav,
			)
		);
		\VF_Admin_Kit::panel_start( $sections[ $current ]['label'] );
		call_user_func( $sections[ $current ]['render'] );
		\VF_Admin_Kit::panel_end();
		\VF_Admin_Kit::page_end();
	}

	/**
	 * The "Ajustes" section.
	 */
	public static function render_settings(): void {
		$fiscal = Capabilities::invoices();
		$saved  = isset( $_GET['vfwoo_saved'] ) ? sanitize_key( wp_unslash( $_GET['vfwoo_saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides what to show.
		if ( 'catalog' === $saved ) {
			\VF_Admin_Kit::note( esc_html__( 'Guardado. Cada caja mostrará un aviso para recargar su catálogo (Resync → Products).', 'vfwoo-webkul-pos-bridge' ), 'success' );
		} elseif ( '' !== $saved ) {
			\VF_Admin_Kit::note( esc_html__( 'Cambios guardados.', 'vfwoo-webkul-pos-bridge' ), 'success' );
		}
		?>
		<h2><?php esc_html_e( 'Ticket', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_template" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_template' ); ?>
			<p><label>
				<input type="checkbox" name="vfwoo_own_template" value="1" <?php checked( '1' === get_option( Own_Template::OPTION, '0' ) ); ?> <?php disabled( ! $fiscal ); ?> />
				<?php esc_html_e( 'Usar la plantilla de ticket del bridge', 'vfwoo-webkul-pos-bridge' ); ?>
			</label></p>
			<p class="description"><?php esc_html_e( 'Activada, el ticket sale siempre con la plantilla del bridge y se ignoran las plantillas de factura de Webkul. Logo, razón social, NIF (el mismo del PDF), dirección, teléfono, email y pie salen del plugin de facturas, y el ticket lleva el número de factura, el QR (solo con Verifactu) y los datos del cliente en facturas completas. Se aplica al recargar la caja. Desactivada, todo sigue como siempre: cada plantilla de Webkul puede usar las variables ${vfwoo_*} desde su editor.', 'vfwoo-webkul-pos-bridge' ); ?></p>
			<?php if ( ! $fiscal ) : ?>
				<p class="description"><?php esc_html_e( 'Requiere un plugin de facturas (VFWoo Invoices).', 'vfwoo-webkul-pos-bridge' ); ?></p>
			<?php endif; ?>
			<?php submit_button( __( 'Guardar ticket', 'vfwoo-webkul-pos-bridge' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Correo del pedido', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_email_pdf" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_email_pdf' ); ?>
			<p><label>
				<input type="checkbox" name="vfwoo_email_pdf" value="1" <?php checked( Pdf_Actions::email_enabled() ); ?> <?php disabled( ! $fiscal ); ?> />
				<?php esc_html_e( 'Adjuntar el PDF de la factura al correo del botón «Send order email» del POS', 'vfwoo-webkul-pos-bridge' ); ?>
			</label></p>
			<p class="description"><?php esc_html_e( 'Se adjunta siempre que se pulsa el botón (el plugin de facturas, por su cuenta, no lo adjunta en el canal VERI*FACTU y en el local solo una vez por pedido), cuando la factura tiene número y se puede imprimir. Va solo al cliente y solo en el correo que envía ese botón; el correo propio de VFWoo tras la aceptación de la AEAT no cambia.', 'vfwoo-webkul-pos-bridge' ); ?></p>
			<?php if ( ! $fiscal ) : ?>
				<p class="description"><?php esc_html_e( 'Requiere un plugin de facturas (VFWoo Invoices).', 'vfwoo-webkul-pos-bridge' ); ?></p>
			<?php endif; ?>
			<?php submit_button( __( 'Guardar correo', 'vfwoo-webkul-pos-bridge' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Pantalla de login del POS', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<?php $login = Login_Screen::settings(); ?>
		<p><?php esc_html_e( 'Cambia los textos de la pantalla de acceso del POS sin tocar el plugin de Webkul. Los campos vacíos dejan el valor de Webkul.', 'vfwoo-webkul-pos-bridge' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_login" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_login' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="vfwoo_login_heading"><?php esc_html_e( 'Titular', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td><input type="text" class="regular-text" id="vfwoo_login_heading" name="vfwoo_login_heading" value="<?php echo esc_attr( $login['heading'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="vfwoo_login_footer"><?php esc_html_e( 'Texto del pie', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="vfwoo_login_footer" name="vfwoo_login_footer" value="<?php echo esc_attr( $login['footer'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Sustituye a «Un producto de Webkul».', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Versión', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td><label><input type="checkbox" name="vfwoo_login_hide_version" value="1" <?php checked( $login['hide_version'] ); ?> /> <?php esc_html_e( 'Ocultar la línea «versión - … - Webkul»', 'vfwoo-webkul-pos-bridge' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Modo demo', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td>
						<label><input type="checkbox" name="vfwoo_login_demo" value="1" <?php checked( $login['demo'] ); ?> /> <?php esc_html_e( 'Rellenar usuario y contraseña en el formulario', 'vfwoo-webkul-pos-bridge' ); ?></label>
						<p><input type="text" class="regular-text" name="vfwoo_login_user" value="<?php echo esc_attr( $login['user'] ); ?>" placeholder="<?php esc_attr_e( 'Usuario', 'vfwoo-webkul-pos-bridge' ); ?>" autocomplete="off" /></p>
						<p><input type="text" class="regular-text" name="vfwoo_login_pass" value="<?php echo esc_attr( $login['pass'] ); ?>" placeholder="<?php esc_attr_e( 'Contraseña', 'vfwoo-webkul-pos-bridge' ); ?>" autocomplete="off" /></p>
						<p class="description"><strong><?php esc_html_e( 'Atención:', 'vfwoo-webkul-pos-bridge' ); ?></strong> <?php esc_html_e( 'con el modo demo activo, el usuario y la contraseña son visibles para cualquiera que abra la pantalla de acceso. Úsalo solo con una cuenta de demostración, sin datos reales y con una contraseña que no uses en ningún otro sitio.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Guardar pantalla de login', 'vfwoo-webkul-pos-bridge' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Avisos del admin', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<p><?php esc_html_e( 'En el editor de plantillas de factura de Webkul no se muestran avisos del admin, para que no se guarden dentro del ticket. Esto no se puede desactivar.', 'vfwoo-webkul-pos-bridge' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_notices" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_notices' ); ?>
			<p><label>
				<input type="checkbox" name="vfwoo_hide_compat" value="1" <?php checked( Admin_Notices::hide_compat_notice() ); ?> />
				<?php esc_html_e( 'Ocultar el aviso de WooCommerce sobre plugins que no declaran compatibilidad con sus funciones', 'vfwoo-webkul-pos-bridge' ); ?>
			</label></p>
			<p class="description"><?php esc_html_e( 'Los plugins que se declaran incompatibles siguen avisando. Pensado para sitios donde el aviso viene de plugins que simplemente no declaran nada.', 'vfwoo-webkul-pos-bridge' ); ?></p>
			<?php submit_button( __( 'Guardar avisos', 'vfwoo-webkul-pos-bridge' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Filtros del catálogo POS', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<p><?php esc_html_e( 'Elige qué taxonomías de producto aparecerán en el panel de filtros del POS. Las categorías y los atributos ya los muestra Webkul.', 'vfwoo-webkul-pos-bridge' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_filters" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_filters' ); ?>
			<?php $selected = Catalog_Integration::selected_taxonomies(); ?>
			<?php foreach ( Catalog_Integration::available_taxonomies() as $slug => $taxonomy ) : ?>
				<p><label>
					<input type="checkbox" name="vfwoo_filter_taxonomies[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $selected, true ) ); ?> />
					<?php echo esc_html( $taxonomy->labels->name ); ?> <code><?php echo esc_html( $slug ); ?></code>
				</label></p>
			<?php endforeach; ?>
			<?php submit_button( __( 'Guardar filtros', 'vfwoo-webkul-pos-bridge' ) ); ?>
		</form>
		<?php
	}
}
