<?php
/**
 * Offers on the bridge page: list, create, edit, switch on and off, and delete. Only for whoever runs the store.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Offers_Admin {
	private const FORM   = 'vfwoo_offer_form_';
	private const DELETE = 'vfwoo_webkul_delete_offer';
	private const SWITCH = 'vfwoo_webkul_switch_offer';
	private const SEARCH = 'vfwoo_webkul_search_offer_scope';
	private const FOUND  = 20;

	public function __construct() {
		add_action( 'vfwoo_webkul_bridge_offers', array( $this, 'render' ) );
		add_action( 'admin_post_vfwoo_webkul_save_offer', array( $this, 'save' ) );
		add_action( 'admin_post_' . self::DELETE, array( $this, 'delete' ) );
		add_action( 'wp_ajax_' . self::SWITCH, array( $this, 'switch_active' ) );
		add_action( 'wp_ajax_' . self::SEARCH, array( $this, 'search' ) );
	}

	private static function url( array $args = array() ): string {
		return Admin::url( 'ofertas', $args );
	}

	public function save(): void {
		$this->check_request( 'vfwoo_webkul_save_offer' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$ids   = static function ( string $key ): array {
			return isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST[ $key ] ) ) ) ) ) : array();
		};
		$text  = static function ( string $key ): string {
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		// phpcs:enable
		$offer = array(
			'id'         => absint( $text( 'offer_id' ) ),
			'name'       => mb_substr( $text( 'name' ), 0, 60 ),
			'active'     => '' !== $text( 'active' ),
			'from'       => $text( 'from' ),
			'to'         => $text( 'to' ),
			'take'       => absint( $text( 'take' ) ),
			'pay'        => absint( $text( 'pay' ) ),
			'mode'       => 'mix' === $text( 'mode' ) ? 'mix' : 'same',
			'products'   => array_values( array_filter( $ids( 'products' ), static function ( int $id ): bool {
				return 'product' === get_post_type( $id );
			} ) ),
			'categories' => array_values( array_filter( $ids( 'categories' ), static function ( int $id ): bool {
				return (bool) term_exists( $id, 'product_cat' );
			} ) ),
			'priority'   => min( 999, max( 1, absint( $text( 'priority' ) ) ) ),
		);

		// One save at a time, so that the check below sees the offer of the first send. It is freed at the end of the request.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', 'vfwoo_offers_' . md5( DB_NAME . $wpdb->prefix ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$items = Offers_Store::current()['items'];
		$place = $offer['id'] ? array_search( $offer['id'], array_map( 'intval', array_column( $items, 'id' ) ), true ) : count( $items );
		if ( false === $place ) {
			self::leave( 'gone' );
		}
		$error = self::validate( $offer );
		if ( $error ) {
			set_transient( self::FORM . get_current_user_id(), $offer, 5 * MINUTE_IN_SECONDS );
			self::leave( $error, $offer['id'] ? array( 'vfwoo_offer' => $offer['id'] ) : array() );
		}
		if ( ! $offer['id'] ) {
			// Sent twice: it is already there. Two offers with everything the same are never of use.
			foreach ( $items as $item ) {
				if ( array( 'id' => 0 ) + $item === array( 'id' => 0 ) + $offer ) {
					self::leave( 'saved' );
				}
			}
			// Never an id that was used before: orders keep it.
			$offer['id'] = (int) get_option( 'vfwoo_webkul_offers_last_id', 0 ) + 1;
			update_option( 'vfwoo_webkul_offers_last_id', $offer['id'], false );
		}
		$items[ $place ] = $offer;
		Offers_Store::save( $items );
		self::leave( 'saved' );
	}

	public function delete(): void {
		$id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		$this->check_request( self::DELETE . $id );
		$items = Offers_Store::current()['items'];
		$place = self::place( $items, $id );
		if ( null === $place ) {
			self::leave( 'gone' );
		}
		unset( $items[ $place ] );
		Offers_Store::save( $items );
		self::leave( 'deleted' );
	}

	/**
	 * Switches an offer on or off from the list, without reloading. Answers with its new state, already painted.
	 */
	public function switch_active(): void {
		Admin::check_ajax( self::SWITCH, 'manage_woocommerce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$id     = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0;
		$active = isset( $_POST['active'] ) && '1' === $_POST['active'];
		// phpcs:enable
		$items  = Offers_Store::current()['items'];
		$place  = self::place( $items, $id );
		if ( null === $place ) {
			wp_send_json_error( array( 'message' => self::messages()['gone'][1] ), 404 );
		}
		// Every save makes a new version of the offers: not without a change.
		if ( $active !== (bool) $items[ $place ]['active'] ) {
			$items[ $place ]['active'] = $active;
			Offers_Store::save( $items );
		}
		wp_send_json_success(
			array(
				'message' => $active ? __( 'Oferta encendida. Las cajas abiertas la reciben en unos minutos.', 'vfwoo-webkul-pos-bridge' ) : __( 'Oferta apagada. Las cajas abiertas dejan de aplicarla en unos minutos.', 'vfwoo-webkul-pos-bridge' ),
				'status'  => \VF_Admin_Kit::capture(
					static function () use ( $items, $place ): void {
						self::render_status( $items[ $place ] );
					}
				),
			)
		);
	}

	/**
	 * Products or categories whose name (or SKU) has what is being typed: only id and name, and whether there are more.
	 */
	public function search(): void {
		Admin::check_ajax( self::SEARCH, 'manage_woocommerce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$term       = isset( $_POST['term'] ) && is_string( $_POST['term'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['term'] ) ) ) : '';
		$categories = isset( $_POST['field'] ) && 'categories' === $_POST['field'];
		// phpcs:enable
		$found = array();
		if ( $categories ) {
			$ids = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'search'     => $term,
					'number'     => self::FOUND + 1,
					'fields'     => 'ids',
				)
			);
		} else {
			$ids = '' === $term ? array() : \WC_Data_Store::load( 'product' )->search_products( $term, '', false, false, self::FOUND + 1 );
		}
		$ids = is_array( $ids ) ? array_filter( array_map( 'intval', $ids ) ) : array();
		foreach ( array_slice( $ids, 0, self::FOUND ) as $id ) {
			$name = $categories ? self::category_name( $id ) : self::product_name( $id );
			if ( '' !== $name ) {
				$found[] = array(
					'id'   => $id,
					'name' => $name,
				);
			}
		}
		wp_send_json_success(
			array(
				'found' => $found,
				'more'  => count( $ids ) > self::FOUND,
			)
		);
	}

	/**
	 * Position of an offer in the list, or null.
	 *
	 * @param array[] $items Offers.
	 */
	private static function place( array $items, int $id ): ?int {
		$place = array_search( $id, array_map( 'intval', array_column( $items, 'id' ) ), true );
		return false === $place ? null : $place;
	}

	private static function product_name( int $id ): string {
		$product = 'product' === get_post_type( $id ) ? wc_get_product( $id ) : null;
		return $product ? html_entity_decode( wp_strip_all_tags( $product->get_formatted_name() ), ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Name of a category behind the ones above it: two can be called the same.
	 */
	private static function category_name( int $id ): string {
		$names = array();
		foreach ( array_merge( array_reverse( get_ancestors( $id, 'product_cat', 'taxonomy' ) ), array( $id ) ) as $step ) {
			$term    = get_term( $step, 'product_cat' );
			$names[] = $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '';
		}
		return '' === end( $names ) ? '' : implode( ' › ', array_filter( $names ) );
	}

	private static function validate( array $offer ): string {
		if ( '' === $offer['name'] ) {
			return 'name';
		}
		if ( $offer['pay'] < 1 || $offer['take'] <= $offer['pay'] || $offer['take'] > 100 ) {
			return 'units';
		}
		if ( ! $offer['products'] && ! $offer['categories'] ) {
			return 'scope';
		}
		foreach ( array( $offer['from'], $offer['to'] ) as $date ) {
			if ( '' !== $date && ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $date, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ) ) {
				return 'dates';
			}
		}
		return '' !== $offer['from'] && '' !== $offer['to'] && $offer['to'] < $offer['from'] ? 'dates' : '';
	}

	/**
	 * Results shown above the list: kind of notice and text.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function messages(): array {
		return array(
			'saved'   => array( 'success', __( 'Guardado. Las cajas abiertas lo reciben solas en unos minutos.', 'vfwoo-webkul-pos-bridge' ) ),
			'deleted' => array( 'success', __( 'Oferta borrada. Las ventas ya hechas no cambian.', 'vfwoo-webkul-pos-bridge' ) ),
			'gone'    => array( 'danger', __( 'Esa oferta ya no existe.', 'vfwoo-webkul-pos-bridge' ) ),
		);
	}

	/**
	 * Rejections of the form, by the code of validate().
	 *
	 * @return array<string,string>
	 */
	private static function field_errors(): array {
		return array(
			'name'  => __( 'Escribe el nombre de la oferta.', 'vfwoo-webkul-pos-bridge' ),
			'units' => __( 'Se tienen que llevar más unidades de las que se pagan, y como mucho 100.', 'vfwoo-webkul-pos-bridge' ),
			'scope' => __( 'Elige al menos un producto o una categoría.', 'vfwoo-webkul-pos-bridge' ),
			'dates' => __( 'Revisa las fechas: la última no puede ser anterior a la primera.', 'vfwoo-webkul-pos-bridge' ),
		);
	}

	/**
	 * The "Ofertas" section: the list or the form.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only decides what to show; nothing is saved.
		$code    = isset( $_GET['vfwoo_offer_result'] ) ? sanitize_key( wp_unslash( $_GET['vfwoo_offer_result'] ) ) : '';
		$edit_id = isset( $_GET['vfwoo_offer'] ) ? absint( $_GET['vfwoo_offer'] ) : 0;
		$new     = isset( $_GET['vfwoo_new'] );
		// phpcs:enable
		$items = Offers_Store::current()['items'];
		$place = $edit_id ? self::place( $items, $edit_id ) : null;

		wp_enqueue_script( 'vfwoo-webkul-offers-admin', VFWOO_WEBKUL_URL . 'assets/js/offers-admin.js', array( \VF_Admin_Kit::HANDLE ), VFWOO_WEBKUL_VERSION, true );
		if ( null !== $place || $new || isset( self::field_errors()[ $code ] ) ) {
			self::render_form( null !== $place ? $items[ $place ] : null, $code );
			return;
		}
		$message = self::messages()[ $code ] ?? null;
		if ( $message ) {
			\VF_Admin_Kit::note( esc_html( $message[1] ), $message[0] );
		}
		self::render_list( $items );
	}

	/**
	 * @param array[] $items Offers.
	 */
	private static function render_list( array $items ): void {
		$new = array(
			'label'   => __( 'Nueva oferta', 'vfwoo-webkul-pos-bridge' ),
			'variant' => 'primary',
			'url'     => self::url( array( 'vfwoo_new' => 1 ) ),
		);
		if ( ! $items ) {
			\VF_Admin_Kit::empty_state( __( 'Todavía no hay ofertas', 'vfwoo-webkul-pos-bridge' ), __( 'Crea la primera, por ejemplo un 3x2 en una categoría.', 'vfwoo-webkul-pos-bridge' ), $new );
			return;
		}
		\VF_Admin_Kit::actions_start();
		\VF_Admin_Kit::button( $new['label'], $new );
		\VF_Admin_Kit::actions_end();

		usort(
			$items,
			static function ( array $a, array $b ): int {
				return array( $a['priority'], $a['id'] ) <=> array( $b['priority'], $b['id'] );
			}
		);
		$columns = array(
			'name'    => __( 'Oferta', 'vfwoo-webkul-pos-bridge' ),
			'scope'   => __( 'Vale para', 'vfwoo-webkul-pos-bridge' ),
			'dates'   => __( 'Fechas', 'vfwoo-webkul-pos-bridge' ),
			'status'  => __( 'Estado', 'vfwoo-webkul-pos-bridge' ),
			'active'  => __( 'Encendida', 'vfwoo-webkul-pos-bridge' ),
			'actions' => __( 'Acciones', 'vfwoo-webkul-pos-bridge' ),
		);
		\VF_Admin_Kit::table_start( $columns );
		foreach ( $items as $item ) {
			/* translators: 1: units taken, 2: units paid. */
			$units = sprintf( __( 'Lleva %1$d, paga %2$d', 'vfwoo-webkul-pos-bridge' ), $item['take'], $item['pay'] );
			$mode  = 'mix' === $item['mode'] ? __( 'Mezclando productos', 'vfwoo-webkul-pos-bridge' ) : __( 'El mismo producto', 'vfwoo-webkul-pos-bridge' );
			\VF_Admin_Kit::table_row(
				$columns,
				array(
					'name'    => '<strong>' . esc_html( $item['name'] ) . '</strong><br>' . esc_html( $units ),
					'scope'   => esc_html( $mode ) . '<br>' . esc_html( self::scope_text( $item ) ),
					'dates'   => esc_html( self::dates_text( $item ) ),
					'status'  => static function () use ( $item ): void {
						self::render_status( $item );
					},
					'active'  => static function () use ( $item ): void {
						self::render_switch( $item );
					},
					'actions' => static function () use ( $item ): void {
						self::render_row_actions( $item );
					},
				),
				'mix' === $item['mode'] && self::mixes_taxes( $item ) ? array( 'wide' => '<strong>' . esc_html__( 'Atención:', 'vfwoo-webkul-pos-bridge' ) . '</strong> ' . esc_html__( 'mezcla productos con IVA distinto. El descuento va entero al producto que sale gratis; confírmalo con tu gestoría.', 'vfwoo-webkul-pos-bridge' ) ) : array()
			);
		}
		\VF_Admin_Kit::table_end();
	}

	private static function render_status( array $item ): void {
		list( $label, $variant ) = self::status( $item );
		\VF_Admin_Kit::badge( $label, $variant );
	}

	private static function render_switch( array $item ): void {
		\VF_Admin_Kit::toggle(
			array(
				'value'   => '1',
				'checked' => ! empty( $item['active'] ),
				'attrs'   => array(
					'data-offer-switch' => self::SWITCH,
					'data-offer-id'     => (int) $item['id'],
					'data-nonce'        => wp_create_nonce( self::SWITCH ),
					/* translators: %s: name of the offer. */
					'aria-label'        => sprintf( __( 'Encendida: %s', 'vfwoo-webkul-pos-bridge' ), $item['name'] ),
				),
			)
		);
	}

	private static function render_row_actions( array $item ): void {
		\VF_Admin_Kit::button(
			__( 'Editar', 'vfwoo-webkul-pos-bridge' ),
			array(
				'small' => true,
				'url'   => self::url( array( 'vfwoo_offer' => $item['id'] ) ),
			)
		);
		\VF_Admin_Kit::post_button(
			__( 'Borrar', 'vfwoo-webkul-pos-bridge' ),
			array(
				'small'          => true,
				'url'            => admin_url( 'admin-post.php' ),
				'nonce'          => self::DELETE . $item['id'],
				'fields'         => array(
					'action'   => self::DELETE,
					'offer_id' => $item['id'],
				),
				/* translators: %s: name of the offer. */
				'confirm'        => sprintf( __( '¿Borrar «%s»? No se puede deshacer. Las ventas ya hechas no cambian.', 'vfwoo-webkul-pos-bridge' ), $item['name'] ),
				'confirm_ok'     => __( 'Borrar', 'vfwoo-webkul-pos-bridge' ),
				'confirm_danger' => true,
			)
		);
	}

	/**
	 * @param array|null $edit Offer to edit, or null for a new one.
	 * @param string     $code Result of the last attempt. If it was rejected, what was typed comes back.
	 */
	private static function render_form( ?array $edit, string $code ): void {
		$offer = $edit ? $edit : array(
			'id'         => 0,
			'name'       => '',
			'active'     => true,
			'from'       => '',
			'to'         => '',
			'take'       => 3,
			'pay'        => 2,
			'mode'       => 'same',
			'products'   => array(),
			'categories' => array(),
			'priority'   => 10,
		);
		$error = array_intersect_key( self::field_errors(), array( $code => '' ) );
		if ( $error ) {
			$typed = get_transient( self::FORM . get_current_user_id() );
			$offer = is_array( $typed ) && (int) $typed['id'] === (int) $offer['id'] ? $typed : $offer;
			delete_transient( self::FORM . get_current_user_id() );
			\VF_Admin_Kit::note( esc_html__( 'No se ha guardado. Revisa lo que está marcado en rojo.', 'vfwoo-webkul-pos-bridge' ), 'danger' );
		}
		$field = static function ( string $key, string $label, array $args, string $help = '' ) use ( $offer ): void {
			$required = isset( $args['attrs']['required'] );
			\VF_Admin_Kit::row_start(
				'vfwoo_offer_' . $key,
				$label,
				array(
					'required' => $required,
					'help'     => $help,
				)
			);
			\VF_Admin_Kit::input(
				$args + array(
					'id'    => 'vfwoo_offer_' . $key,
					'name'  => $key,
					'value' => (string) $offer[ $key ],
				)
			);
			\VF_Admin_Kit::row_end();
		};

		\VF_Admin_Kit::form_start(
			array(
				'action'  => admin_url( 'admin-post.php' ),
				'savebar' => false,
			)
		);
		\VF_Admin_Kit::hidden( 'action', 'vfwoo_webkul_save_offer' );
		\VF_Admin_Kit::hidden( 'offer_id', (string) $offer['id'] );
		wp_nonce_field( 'vfwoo_webkul_save_offer' );

		/* translators: %s: name of the offer. */
		\VF_Admin_Kit::card_start( $edit ? sprintf( __( 'Editar «%s»', 'vfwoo-webkul-pos-bridge' ), $edit['name'] ) : __( 'Nueva oferta', 'vfwoo-webkul-pos-bridge' ) );
		$field(
			'name',
			__( 'Nombre', 'vfwoo-webkul-pos-bridge' ),
			array(
				'placeholder' => __( '3x2 en calcetines', 'vfwoo-webkul-pos-bridge' ),
				'hint'        => __( 'Se ve en la caja y en el ticket.', 'vfwoo-webkul-pos-bridge' ),
				'error'       => $error['name'] ?? '',
				'full'        => true,
				'attrs'       => array(
					'maxlength' => 60,
					'required'  => 'required',
				),
			)
		);
		$field(
			'take',
			__( 'Se lleva', 'vfwoo-webkul-pos-bridge' ),
			array(
				'type'  => 'number',
				'unit'  => __( 'unidades', 'vfwoo-webkul-pos-bridge' ),
				'error' => $error['units'] ?? '',
				'attrs' => array(
					'min'      => 2,
					'max'      => 100,
					'required' => 'required',
				),
			)
		);
		$field(
			'pay',
			__( 'Y paga', 'vfwoo-webkul-pos-bridge' ),
			array(
				'type'  => 'number',
				'unit'  => __( 'unidades', 'vfwoo-webkul-pos-bridge' ),
				'attrs' => array(
					'min'      => 1,
					'max'      => 99,
					'required' => 'required',
				),
			)
		);
		\VF_Admin_Kit::row_start( 'vfwoo_offer_active', __( 'Encendida', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::toggle(
			array(
				'id'      => 'vfwoo_offer_active',
				'name'    => 'active',
				'value'   => '1',
				'checked' => ! empty( $offer['active'] ),
				'hint'    => __( 'Apagada, la caja no la aplica.', 'vfwoo-webkul-pos-bridge' ),
			)
		);
		\VF_Admin_Kit::row_end();
		\VF_Admin_Kit::card_end();

		\VF_Admin_Kit::card_start( __( 'Vale para', 'vfwoo-webkul-pos-bridge' ), __( 'Productos, categorías o las dos cosas: se suman.', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::cols_start();
		$categories = array();
		foreach ( $offer['categories'] as $id ) {
			$categories[ $id ] = self::category_name( (int) $id );
		}
		$products = array();
		foreach ( $offer['products'] as $id ) {
			$products[ $id ] = self::product_name( (int) $id );
		}
		self::render_picker( 'categories', __( 'Categorías', 'vfwoo-webkul-pos-bridge' ), __( 'Busca una categoría', 'vfwoo-webkul-pos-bridge' ), $categories, __( 'Incluye sus subcategorías.', 'vfwoo-webkul-pos-bridge' ) );
		self::render_picker( 'products', __( 'Productos', 'vfwoo-webkul-pos-bridge' ), __( 'Busca un producto', 'vfwoo-webkul-pos-bridge' ), $products, __( 'Por nombre o SKU. Las tallas y colores van incluidos.', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::cols_end();
		if ( isset( $error['scope'] ) ) {
			\VF_Admin_Kit::hint( $error['scope'], array( 'error' => true ) );
		}
		\VF_Admin_Kit::stack_start( '', __( 'Cómo se cuentan', 'vfwoo-webkul-pos-bridge' ) );
		\VF_Admin_Kit::options(
			array(
				'name'    => 'mode',
				'value'   => $offer['mode'],
				'options' => array(
					'same' => array(
						'label' => __( 'El mismo producto', 'vfwoo-webkul-pos-bridge' ),
						'text'  => __( 'todas las unidades iguales; tallas y colores cuentan juntos.', 'vfwoo-webkul-pos-bridge' ),
					),
					'mix'  => array(
						'label' => __( 'Mezclando productos', 'vfwoo-webkul-pos-bridge' ),
						'text'  => __( 'se combinan los elegidos arriba y sale gratis el más barato.', 'vfwoo-webkul-pos-bridge' ),
					),
				),
			)
		);
		\VF_Admin_Kit::stack_end();
		\VF_Admin_Kit::card_end();

		\VF_Admin_Kit::card_start( __( 'Fechas', 'vfwoo-webkul-pos-bridge' ), __( 'Opcional. Vacías, vale siempre.', 'vfwoo-webkul-pos-bridge' ) );
		$field( 'from', __( 'Primer día', 'vfwoo-webkul-pos-bridge' ), array( 'type' => 'date' ) );
		$field(
			'to',
			__( 'Último día', 'vfwoo-webkul-pos-bridge' ),
			array(
				'type'  => 'date',
				'hint'  => __( 'También cuenta.', 'vfwoo-webkul-pos-bridge' ),
				'error' => $error['dates'] ?? '',
			)
		);
		\VF_Admin_Kit::card_end();

		\VF_Admin_Kit::fold_start( __( 'Más opciones', 'vfwoo-webkul-pos-bridge' ) );
		$field(
			'priority',
			__( 'Prioridad', 'vfwoo-webkul-pos-bridge' ),
			array(
				'type'  => 'number',
				'hint'  => __( 'Si un producto entra en varias ofertas, va primero el número más bajo.', 'vfwoo-webkul-pos-bridge' ),
				'attrs' => array(
					'min' => 1,
					'max' => 999,
				),
			),
			__( 'Lo normal es 10. Una unidad nunca cuenta en dos ofertas.', 'vfwoo-webkul-pos-bridge' )
		);
		\VF_Admin_Kit::fold_end();

		\VF_Admin_Kit::actions_start();
		\VF_Admin_Kit::button(
			$edit ? __( 'Guardar cambios', 'vfwoo-webkul-pos-bridge' ) : __( 'Crear oferta', 'vfwoo-webkul-pos-bridge' ),
			array(
				'variant' => 'primary',
				'type'    => 'submit',
			)
		);
		\VF_Admin_Kit::button( __( 'Cancelar', 'vfwoo-webkul-pos-bridge' ), array( 'url' => self::url() ) );
		\VF_Admin_Kit::actions_end();
		\VF_Admin_Kit::ajax_form_end();
	}

	/**
	 * Search box with its chosen ones. What is sent are the hidden fields, one for each; assets/js/offers-admin.js keeps
	 * them and the chips together.
	 *
	 * @param string            $field  Name of the field: `categories` or `products`.
	 * @param array<int,string> $chosen Name by id. One without name no longer exists.
	 */
	private static function render_picker( string $field, string $label, string $placeholder, array $chosen, string $hint ): void {
		$chosen = array_filter( $chosen, 'strlen' );
		$picker = array(
			'label'       => $label,
			'placeholder' => $placeholder,
			'field'       => $field,
			'remove'      => __( 'Quitar', 'vfwoo-webkul-pos-bridge' ),
		);
		\VF_Admin_Kit::group_start();
		foreach ( array_keys( $chosen ) as $id ) {
			\VF_Admin_Kit::hidden( $field . '[]', (string) $id );
		}
		\VF_Admin_Kit::picker(
			$picker + array(
				'chips' => $chosen,
				'attrs' => array(
					'data-action' => self::SEARCH,
					'data-nonce'  => wp_create_nonce( self::SEARCH ),
					'data-none'   => __( 'No hay resultados', 'vfwoo-webkul-pos-bridge' ),
					'data-more'   => __( 'Escribe para ver más', 'vfwoo-webkul-pos-bridge' ),
				),
			)
		);
		\VF_Admin_Kit::hint( $hint );
		// An empty chip, to copy when one is chosen.
		\VF_Admin_Kit::template_start( array( 'data-offer-chip' => $field ) );
		\VF_Admin_Kit::picker( $picker + array( 'chips' => array( 0 => '' ) ) );
		\VF_Admin_Kit::template_end();
		\VF_Admin_Kit::group_end();
	}

	private static function scope_text( array $item ): string {
		$names = array();
		foreach ( $item['categories'] as $category ) {
			$term    = get_term( $category, 'product_cat' );
			$names[] = $term instanceof \WP_Term ? $term->name : '';
		}
		foreach ( $item['products'] as $product ) {
			$names[] = get_the_title( $product );
		}
		$names = array_values( array_filter( $names ) );
		$more  = count( $names ) - 4;
		$text  = html_entity_decode( implode( ', ', array_slice( $names, 0, 4 ) ), ENT_QUOTES, 'UTF-8' );
		/* translators: 1: list of names, 2: how many more. */
		return $more > 0 ? sprintf( __( '%1$s y %2$d más', 'vfwoo-webkul-pos-bridge' ), $text, $more ) : $text;
	}

	private static function dates_text( array $item ): string {
		$day = static function ( string $date ): string {
			return implode( '/', array_reverse( explode( '-', $date ) ) );
		};
		if ( '' === $item['from'] && '' === $item['to'] ) {
			return __( 'Siempre', 'vfwoo-webkul-pos-bridge' );
		}
		if ( '' === $item['to'] ) {
			/* translators: %s: date. */
			return sprintf( __( 'Desde el %s', 'vfwoo-webkul-pos-bridge' ), $day( $item['from'] ) );
		}
		/* translators: %s: date. */
		return '' === $item['from'] ? sprintf( __( 'Hasta el %s', 'vfwoo-webkul-pos-bridge' ), $day( $item['to'] ) ) : $day( $item['from'] ) . ' – ' . $day( $item['to'] );
	}

	/**
	 * @return array{0:string,1:string} Text and colour of the state.
	 */
	private static function status( array $item ): array {
		$today = wp_date( 'Y-m-d' );
		if ( empty( $item['active'] ) ) {
			return array( __( 'Apagada', 'vfwoo-webkul-pos-bridge' ), 'soft' );
		}
		if ( '' !== $item['to'] && $item['to'] < $today ) {
			return array( __( 'Terminada', 'vfwoo-webkul-pos-bridge' ), 'warning' );
		}
		return '' !== $item['from'] && $item['from'] > $today ? array( __( 'Programada', 'vfwoo-webkul-pos-bridge' ), '' ) : array( __( 'Activa', 'vfwoo-webkul-pos-bridge' ), 'success' );
	}

	/**
	 * Whether the products of an offer have more than one tax class.
	 */
	private static function mixes_taxes( array $item ): bool {
		global $wpdb;
		$products = Offers_Store::products( $item );
		if ( ! $products || ! wc_tax_enabled() ) {
			return false;
		}
		$list = implode( ',', array_map( 'absint', $products ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lookup table of WooCommerce; the ids are integers.
		return 1 < (int) $wpdb->get_var( "SELECT COUNT( DISTINCT IF( tax_status = 'taxable', CONCAT( 'class-', IFNULL( tax_class, '' ) ), 'none' ) ) FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id IN ({$list})" );
	}

	private function check_request( string $nonce ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Requirements::are_met() ) {
			wp_die( esc_html__( 'No tienes permisos para hacer esto.', 'vfwoo-webkul-pos-bridge' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	private static function leave( string $code, array $args = array() ): void {
		wp_safe_redirect( self::url( array( 'vfwoo_offer_result' => $code ) + $args ) );
		exit;
	}
}
