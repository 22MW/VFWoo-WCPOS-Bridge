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
		Admin_Settings::register_hooks();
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
	 * Every call without reloading starts here: nonce and permission, or 403 and nothing changes.
	 *
	 * @param string $action Action, which is also the name of its nonce.
	 * @param string $cap    Permission it needs; Funciones and Ajustes use the default one.
	 */
	public static function check_ajax( string $action, string $cap = self::SETTINGS_CAP ): void {
		check_ajax_referer( $action );
		if ( ! current_user_can( $cap ) || ! Requirements::are_met() ) {
			wp_send_json_error( array( 'message' => __( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ) ), 403 );
		}
	}

	/**
	 * Sections of the page, in order. Without WooCommerce or Webkul there is only Estado.
	 *
	 * `panel` is optional: `intro` and `help` of the kit's panel.
	 *
	 * @return array<string,array{label:string,cap:string,render:callable,panel?:array<string,string>}>
	 */
	private static function sections(): array {
		$sections = array();
		if ( Requirements::are_met() ) {
			$sections['cajeros'] = array(
				'label'  => __( 'Cajeros', 'vfwoo-webkul-pos-bridge' ),
				'cap'    => 'manage_woocommerce',
				'render' => array( Cashiers::class, 'render' ),
				'panel'  => array(
					'intro' => __( 'Las cuentas que entran en la caja.', 'vfwoo-webkul-pos-bridge' ),
					'help'  => __( 'Un cajero vende, cobra, anula y devuelve en su tienda, y no entra en el escritorio de WordPress. Un gestor, además, ve los informes, lleva productos, stock y clientes, y da de alta a los cajeros.', 'vfwoo-webkul-pos-bridge' ),
				),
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
					'panel'  => array(
						'intro' => __( 'La caja las aplica sola. En la tienda web no valen.', 'vfwoo-webkul-pos-bridge' ),
						'help'  => __( 'Son del tipo «lleva 3 y paga 2» y salen gratis las unidades más baratas. No cuentan los productos por peso, los productos libres ni los que tienen el precio cambiado a mano.', 'vfwoo-webkul-pos-bridge' ),
					),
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
				'render' => array( Admin_Settings::class, 'render' ),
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
			wp_safe_redirect( self::url( (string) array_key_first( self::sections() ) ) );
			exit;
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
			wp_die( esc_html__( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ), '', array( 'response' => 403 ) );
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
		wp_enqueue_script( 'vfwoo-webkul-admin-forms', VFWOO_WEBKUL_URL . 'assets/js/admin-forms.js', array(), VFWOO_WEBKUL_VERSION, true );
		\VF_Admin_Kit::panel_start( $sections[ $current ]['label'], $sections[ $current ]['panel'] ?? array() );
		call_user_func( $sections[ $current ]['render'] );
		\VF_Admin_Kit::panel_end();
		\VF_Admin_Kit::page_end();
	}
}
