<?php
/**
 * Module registry: finds the bridge modules, decides which are active and loads their code and POS assets.
 *
 * A module is a folder `includes/modules/{id}/` with a `module.php` manifest that returns an array. The registry
 * knows nothing about what a module does: it only checks it is switched on and that what it needs is present.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Module_Registry {
	public const OPTION      = 'vfwoo_webkul_modules';
	public const CORE_HANDLE = 'vfwoo-webkul-pos-bridge-core';
	private const SAVE       = 'vfwoo_webkul_save_modules';

	/**
	 * Manifests found on disk, by module id.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static ?array $found = null;

	public static function register_hooks(): void {
		// After the invoicing modules (init, 1): a module may ask Capabilities whether a piece exists.
		add_action( 'init', array( __CLASS__, 'boot' ), 2 );
		// After POS_Script (10), which registers the core script every module script depends on.
		add_action( 'wkwcpos_enqueue_pos_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_filter( 'wkwcpos_add_custom_css', array( __CLASS__, 'allow_styles' ) );
		add_action( 'wp_ajax_' . self::SAVE, array( __CLASS__, 'save' ) );
	}

	/**
	 * Every module found, active or not.
	 *
	 * Manifest keys: label, description (one short sentence), help (the rest, behind the "?"), default (bool, on when
	 * the admin never chose), requires (callable returning bool), requires_label (what it needs, for the admin),
	 * bootstrap (PHP file in the module folder), script (file in assets/js/modules), style (file in
	 * assets/css/modules), config (callable returning the data the script reads),
	 * on_enable (callable that runs when the admin switches it from off to on).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		if ( null !== self::$found ) {
			return self::$found;
		}

		self::$found = array();
		$files       = glob( VFWOO_WEBKUL_PATH . 'includes/modules/*/module.php' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$id = basename( dirname( $file ) );
			if ( ! preg_match( '/^[a-z0-9-]+$/', $id ) ) {
				continue;
			}
			$manifest = include $file;
			if ( ! is_array( $manifest ) ) {
				continue;
			}
			self::$found[ $id ] = array_merge(
				array(
					'label'          => $id,
					'description'    => '',
					'help'           => '',
					'default'        => false,
					'requires'       => null,
					'requires_label' => '',
					'bootstrap'      => '',
					'script'         => '',
					'style'          => '',
					'config'         => null,
					'on_enable'      => null,
				),
				$manifest,
				array(
					'id'  => $id,
					'dir' => dirname( $file ),
				)
			);
		}
		ksort( self::$found );

		return self::$found;
	}

	/**
	 * The admin's choices: module id => bool. A module the admin never touched is not in the list.
	 *
	 * @return array<string,bool>
	 */
	public static function choices(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$choices = array();
		foreach ( $stored as $id => $on ) {
			$choices[ sanitize_key( (string) $id ) ] = '1' === (string) $on || true === $on;
		}
		return $choices;
	}

	public static function is_switched_on( string $id ): bool {
		$modules = self::all();
		if ( ! isset( $modules[ $id ] ) ) {
			return false;
		}
		$choices = self::choices();
		return array_key_exists( $id, $choices ) ? $choices[ $id ] : (bool) $modules[ $id ]['default'];
	}

	public static function requirements_met( string $id ): bool {
		$modules = self::all();
		if ( ! isset( $modules[ $id ] ) ) {
			return false;
		}
		$requires = $modules[ $id ]['requires'];
		return is_callable( $requires ) ? (bool) call_user_func( $requires ) : true;
	}

	/**
	 * Switched on and with what it needs present.
	 */
	public static function is_active( string $id ): bool {
		return self::is_switched_on( $id ) && self::requirements_met( $id );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function active(): array {
		return array_filter(
			self::all(),
			static function ( array $module ): bool {
				return self::is_active( $module['id'] );
			}
		);
	}

	/**
	 * Loads the PHP of every active module.
	 */
	public static function boot(): void {
		foreach ( self::active() as $module ) {
			$file = self::inside( $module['dir'], (string) $module['bootstrap'] );
			if ( $file ) {
				require_once $file;
			}
		}
	}

	/**
	 * Adds the script and style of every active module to the POS.
	 */
	public static function enqueue(): void {
		foreach ( self::active() as $module ) {
			$handle = self::handle( $module['id'] );

			$script = self::inside( VFWOO_WEBKUL_PATH . 'assets/js/modules', (string) $module['script'] );
			if ( $script ) {
				wp_enqueue_script(
					$handle,
					VFWOO_WEBKUL_URL . 'assets/js/modules/' . $module['script'],
					array( self::CORE_HANDLE ),
					VFWOO_WEBKUL_VERSION,
					false
				);
				$config = is_callable( $module['config'] ) ? call_user_func( $module['config'] ) : array();
				wp_add_inline_script(
					$handle,
					'window.vfwooBridgeModules = window.vfwooBridgeModules || {}; window.vfwooBridgeModules[' . wp_json_encode( $module['id'] ) . '] = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
					'before'
				);
			}

			$style = self::inside( VFWOO_WEBKUL_PATH . 'assets/css/modules', (string) $module['style'] );
			if ( $style ) {
				wp_enqueue_style( $handle, VFWOO_WEBKUL_URL . 'assets/css/modules/' . $module['style'], array(), VFWOO_WEBKUL_VERSION );
			}
		}
	}

	/**
	 * Webkul deregisters every POS style that is not whitelisted.
	 *
	 * @param mixed $styles Whitelisted style handles.
	 */
	public static function allow_styles( $styles ): array {
		$styles = is_array( $styles ) ? $styles : array();
		foreach ( self::active() as $module ) {
			$styles[] = self::handle( $module['id'] );
		}
		return $styles;
	}

	public static function handle( string $id ): string {
		return 'vfwoo-webkul-pos-module-' . $id;
	}

	/**
	 * Saves the admin's choices, without reloading. Only known modules are stored. A module that does not come in the
	 * request, or that lacks what it needs, keeps the choice it had (none, if nobody ever chose).
	 */
	public static function save(): void {
		Admin::check_ajax( self::SAVE );

		$posted = isset( $_POST['vfwoo_modules'] ) && is_array( $_POST['vfwoo_modules'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
			? array_map( 'sanitize_key', wp_unslash( $_POST['vfwoo_modules'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
			: array();

		$choices = array();
		foreach ( self::choices() as $id => $on ) {
			$choices[ $id ] = $on ? '1' : '0';
		}
		$choices = array_intersect_key( $choices, self::all() );
		foreach ( self::all() as $id => $module ) {
			if ( ! isset( $posted[ $id ] ) || ! self::requirements_met( $id ) ) {
				continue;
			}
			$on             = '1' === $posted[ $id ];
			$choices[ $id ] = $on ? '1' : '0';
			if ( $on && ! self::is_switched_on( $id ) && is_callable( $module['on_enable'] ) ) {
				call_user_func( $module['on_enable'] );
			}
		}
		update_option( self::OPTION, $choices, false );

		wp_send_json_success( array( 'message' => __( 'Guardado. Recarga la caja para ver los cambios.', 'vfwoo-webkul-pos-bridge' ) ) );
	}

	/**
	 * The "Funciones" section of the bridge page.
	 */
	public static function render_admin_section(): void {
		\VF_Admin_Kit::text( esc_html__( 'Enciende solo lo que uses. Lo apagado no sale en la caja.', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::ajax_form_start( self::SAVE, self::SAVE );
		\VF_Admin_Kit::card_start();
		foreach ( self::all() as $id => $module ) {
			$met   = self::requirements_met( $id );
			$field = 'vfwoo_module_' . $id;
			\VF_Admin_Kit::row_start(
				$field,
				(string) $module['label'],
				array(
					'help'     => (string) $module['help'],
					'disabled' => ! $met,
					/* translators: %s: what the module needs. */
					'badge'    => $met ? '' : sprintf( __( 'Requiere %s', 'vfwoo-webkul-pos-bridge' ), (string) $module['requires_label'] ),
				)
			);
			\VF_Admin_Kit::toggle(
				array(
					'id'       => $field,
					'name'     => 'vfwoo_modules[' . $id . ']',
					'value'    => '1',
					'off'      => '0',
					'checked'  => self::is_switched_on( $id ),
					'disabled' => ! $met,
					'hint'     => (string) $module['description'],
				)
			);
			\VF_Admin_Kit::row_end();
		}
		\VF_Admin_Kit::card_end();
		\VF_Admin_Kit::savebar( __( 'Hay cambios sin guardar.', 'vfwoo-webkul-pos-bridge' ), __( 'Guardar funciones', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::ajax_form_end();
	}

	/**
	 * Absolute path of a file that really lives inside a folder, or empty. A manifest cannot point outside its folder.
	 */
	private static function inside( string $dir, string $relative ): string {
		if ( '' === $relative ) {
			return '';
		}
		$base = realpath( $dir );
		$file = realpath( trailingslashit( $dir ) . $relative );
		if ( false === $base || false === $file || 0 !== strpos( $file, $base . DIRECTORY_SEPARATOR ) || ! is_file( $file ) ) {
			return '';
		}
		return $file;
	}
}
