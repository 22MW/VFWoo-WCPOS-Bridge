<?php
/**
 * Offers on the bridge page: list, create, edit, switch on and off, and delete. Only for whoever runs the store.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

namespace VFWoo_Webkul_POS_Bridge;

defined( 'ABSPATH' ) || exit;

final class Offers_Admin {
	private const ANCHOR = 'vfwoo-ofertas';
	private const FORM   = 'vfwoo_offer_form_';

	public function __construct() {
		add_action( 'vfwoo_webkul_bridge_page', array( $this, 'render' ) );
		add_action( 'admin_post_vfwoo_webkul_save_offer', array( $this, 'save' ) );
		add_action( 'admin_post_vfwoo_webkul_offer_action', array( $this, 'change' ) );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => 'vfwoo-webkul-pos-bridge' ) + $args, admin_url( 'admin.php' ) ) . '#' . self::ANCHOR;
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
			// Never an id that was used before: orders keep it.
			$offer['id'] = (int) get_option( 'vfwoo_webkul_offers_last_id', 0 ) + 1;
			update_option( 'vfwoo_webkul_offers_last_id', $offer['id'], false );
		}
		$items[ $place ] = $offer;
		Offers_Store::save( $items );
		self::leave( 'saved' );
	}

	/**
	 * Switches an offer on or off, or deletes it.
	 */
	public function change(): void {
		$id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line.
		$this->check_request( 'vfwoo_webkul_offer_' . $id );
		$do    = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$items = Offers_Store::current()['items'];
		$place = array_search( $id, array_map( 'intval', array_column( $items, 'id' ) ), true );
		if ( false === $place || ! in_array( $do, array( 'on', 'off', 'delete' ), true ) ) {
			self::leave( 'gone' );
		}
		if ( 'delete' === $do ) {
			unset( $items[ $place ] );
		} else {
			$items[ $place ]['active'] = 'on' === $do;
		}
		Offers_Store::save( $items );
		self::leave( 'delete' === $do ? 'deleted' : 'saved' );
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
	 * @return array<string,array{0:string,1:string}> Kind of notice and text, by result.
	 */
	private static function messages(): array {
		return array(
			'saved'   => array( 'success', __( 'Guardado. Las cajas abiertas lo reciben solas en unos minutos.', 'vfwoo-webkul-pos-bridge' ) ),
			'deleted' => array( 'success', __( 'Oferta borrada. Las ventas ya hechas no cambian.', 'vfwoo-webkul-pos-bridge' ) ),
			'gone'    => array( 'error', __( 'Esa oferta ya no existe.', 'vfwoo-webkul-pos-bridge' ) ),
			'name'    => array( 'error', __( 'Escribe el nombre de la oferta.', 'vfwoo-webkul-pos-bridge' ) ),
			'units'   => array( 'error', __( 'Las unidades que se llevan tienen que ser más que las que se pagan, y como mucho 100.', 'vfwoo-webkul-pos-bridge' ) ),
			'scope'   => array( 'error', __( 'Elige al menos un producto o una categoría.', 'vfwoo-webkul-pos-bridge' ) ),
			'dates'   => array( 'error', __( 'Revisa las fechas: la última no puede ser anterior a la primera.', 'vfwoo-webkul-pos-bridge' ) ),
		);
	}

	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only decides what to show; nothing is saved.
		$code    = isset( $_GET['vfwoo_offer_result'] ) ? sanitize_key( wp_unslash( $_GET['vfwoo_offer_result'] ) ) : '';
		$edit_id = isset( $_GET['vfwoo_offer'] ) ? absint( $_GET['vfwoo_offer'] ) : 0;
		// phpcs:enable
		$message = self::messages()[ $code ] ?? null;
		$items   = Offers_Store::current()['items'];
		$edit    = null;
		foreach ( $items as $item ) {
			$edit = $edit_id && $edit_id === (int) $item['id'] ? $item : $edit;
		}
		// Search boxes of WooCommerce.
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		?>
		<h2 id="<?php echo esc_attr( self::ANCHOR ); ?>"><?php esc_html_e( 'Ofertas', 'vfwoo-webkul-pos-bridge' ); ?></h2>
		<?php if ( $message ) : ?>
			<div class="notice notice-<?php echo esc_attr( $message[0] ); ?> inline"><p><?php echo esc_html( $message[1] ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'Ofertas del tipo «lleva 3 y paga 2». La caja las aplica sola y descuenta las unidades más baratas. Solo valen en la caja, no en la tienda web. No cuentan los productos por peso, los productos libres ni los que tienen el precio cambiado a mano.', 'vfwoo-webkul-pos-bridge' ); ?></p>
		<?php
		if ( ! $edit ) {
			self::render_list( $items );
		}
		self::render_form( $edit, $message && 'error' === $message[0] );
	}

	private static function render_list( array $items ): void {
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'Todavía no hay ofertas.', 'vfwoo-webkul-pos-bridge' ) . '</p>';
			return;
		}
		usort(
			$items,
			static function ( array $a, array $b ): int {
				return array( $a['priority'], $a['id'] ) <=> array( $b['priority'], $b['id'] );
			}
		);
		?>
		<table class="widefat striped" style="max-width:960px">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Oferta', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Vale para', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Fechas', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Estado', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Acciones', 'vfwoo-webkul-pos-bridge' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( $item['name'] ); ?></strong><br />
							<?php
							/* translators: 1: units taken, 2: units paid. */
							echo esc_html( sprintf( __( 'Lleva %1$d, paga %2$d', 'vfwoo-webkul-pos-bridge' ), $item['take'], $item['pay'] ) );
							?>
						</td>
						<td>
							<?php echo 'mix' === $item['mode'] ? esc_html__( 'Mezclando productos', 'vfwoo-webkul-pos-bridge' ) : esc_html__( 'El mismo producto', 'vfwoo-webkul-pos-bridge' ); ?>
							<br /><span class="description"><?php echo esc_html( self::scope_text( $item ) ); ?></span>
							<?php if ( 'mix' === $item['mode'] && self::mixes_taxes( $item ) ) : ?>
								<br /><span class="description"><strong><?php esc_html_e( 'Atención:', 'vfwoo-webkul-pos-bridge' ); ?></strong> <?php esc_html_e( 'mezcla productos con IVA distinto. El descuento va entero al producto que sale gratis; confírmalo con tu gestoría.', 'vfwoo-webkul-pos-bridge' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( self::dates_text( $item ) ); ?></td>
						<td><?php echo esc_html( self::status_text( $item ) ); ?></td>
						<td>
							<a class="button button-small" href="<?php echo esc_url( self::url( array( 'vfwoo_offer' => $item['id'] ) ) ); ?>"><?php esc_html_e( 'Editar', 'vfwoo-webkul-pos-bridge' ); ?></a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="action" value="vfwoo_webkul_offer_action" />
								<input type="hidden" name="offer_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
								<?php wp_nonce_field( 'vfwoo_webkul_offer_' . $item['id'] ); ?>
								<button type="submit" name="do" value="<?php echo $item['active'] ? 'off' : 'on'; ?>" class="button button-small"><?php echo $item['active'] ? esc_html__( 'Desactivar', 'vfwoo-webkul-pos-bridge' ) : esc_html__( 'Activar', 'vfwoo-webkul-pos-bridge' ); ?></button>
								<button type="submit" name="do" value="delete" class="button button-small" onclick="return confirm( '<?php echo esc_js( __( '¿Borrar esta oferta?', 'vfwoo-webkul-pos-bridge' ) ); ?>' );"><?php esc_html_e( 'Borrar', 'vfwoo-webkul-pos-bridge' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * @param array|null $edit      Offer to edit, or null for a new one.
	 * @param bool       $has_error Whether the last attempt was rejected and its data has to come back.
	 */
	private static function render_form( ?array $edit, bool $has_error ): void {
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
		if ( $has_error ) {
			$typed = get_transient( self::FORM . get_current_user_id() );
			$offer = is_array( $typed ) && (int) $typed['id'] === (int) $offer['id'] ? $typed : $offer;
			delete_transient( self::FORM . get_current_user_id() );
		}
		$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		?>
		<h3>
			<?php
			/* translators: %s: name of the offer. */
			echo esc_html( $edit ? sprintf( __( 'Editar «%s»', 'vfwoo-webkul-pos-bridge' ), $edit['name'] ) : __( 'Nueva oferta', 'vfwoo-webkul-pos-bridge' ) );
			?>
		</h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="vfwoo_webkul_save_offer" />
			<input type="hidden" name="offer_id" value="<?php echo esc_attr( (string) $offer['id'] ); ?>" />
			<?php wp_nonce_field( 'vfwoo_webkul_save_offer' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="vfwoo_offer_name"><?php esc_html_e( 'Nombre', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="vfwoo_offer_name" name="name" maxlength="60" value="<?php echo esc_attr( $offer['name'] ); ?>" placeholder="<?php esc_attr_e( '3x2 en calcetines', 'vfwoo-webkul-pos-bridge' ); ?>" required />
						<p class="description"><?php esc_html_e( 'Se ve en la caja y en el ticket.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Oferta', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Lleva', 'vfwoo-webkul-pos-bridge' ); ?> <input type="number" class="small-text" name="take" min="2" max="100" value="<?php echo esc_attr( (string) $offer['take'] ); ?>" required /></label>
						<label><?php esc_html_e( 'y paga', 'vfwoo-webkul-pos-bridge' ); ?> <input type="number" class="small-text" name="pay" min="1" max="99" value="<?php echo esc_attr( (string) $offer['pay'] ); ?>" required /></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Vale para', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td>
						<p><label><input type="radio" name="mode" value="same" <?php checked( $offer['mode'], 'same' ); ?> /> <?php esc_html_e( 'El mismo producto: todas las unidades tienen que ser iguales (tallas y colores cuentan juntos)', 'vfwoo-webkul-pos-bridge' ); ?></label></p>
						<p><label><input type="radio" name="mode" value="mix" <?php checked( $offer['mode'], 'mix' ); ?> /> <?php esc_html_e( 'Mezclando productos: se pueden combinar los elegidos abajo; sale gratis el más barato', 'vfwoo-webkul-pos-bridge' ); ?></label></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="vfwoo_offer_categories"><?php esc_html_e( 'Categorías', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td>
						<select id="vfwoo_offer_categories" name="categories[]" class="wc-enhanced-select" multiple style="width:400px" data-placeholder="<?php esc_attr_e( 'Elige categorías', 'vfwoo-webkul-pos-bridge' ); ?>">
							<?php foreach ( is_array( $categories ) ? $categories : array() as $category ) : ?>
								<option value="<?php echo esc_attr( (string) $category->term_id ); ?>" <?php selected( in_array( (int) $category->term_id, $offer['categories'], true ) ); ?>><?php echo esc_html( $category->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Incluye sus subcategorías.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="vfwoo_offer_products"><?php esc_html_e( 'Productos', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td>
						<select id="vfwoo_offer_products" name="products[]" class="wc-product-search" multiple style="width:400px" data-action="woocommerce_json_search_products" data-placeholder="<?php esc_attr_e( 'Busca un producto', 'vfwoo-webkul-pos-bridge' ); ?>">
							<?php foreach ( $offer['products'] as $product_id ) : ?>
								<?php $product = wc_get_product( $product_id ); ?>
								<?php if ( $product ) : ?>
									<option value="<?php echo esc_attr( (string) $product_id ); ?>" selected><?php echo esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ); ?></option>
								<?php endif; ?>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Productos, categorías o las dos cosas: se suman.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Fechas (opcional)', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Desde', 'vfwoo-webkul-pos-bridge' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $offer['from'] ); ?>" /></label>
						<label><?php esc_html_e( 'hasta', 'vfwoo-webkul-pos-bridge' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $offer['to'] ); ?>" /></label>
						<p class="description"><?php esc_html_e( 'Los dos días incluidos. Vacío, sin límite.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="vfwoo_offer_priority"><?php esc_html_e( 'Prioridad', 'vfwoo-webkul-pos-bridge' ); ?></label></th>
					<td>
						<input type="number" class="small-text" id="vfwoo_offer_priority" name="priority" min="1" max="999" value="<?php echo esc_attr( (string) $offer['priority'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Solo importa si un producto entra en varias ofertas: va primero el número más bajo. Una unidad nunca cuenta en dos ofertas.', 'vfwoo-webkul-pos-bridge' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Estado', 'vfwoo-webkul-pos-bridge' ); ?></th>
					<td><label><input type="checkbox" name="active" value="1" <?php checked( $offer['active'] ); ?> /> <?php esc_html_e( 'Activa', 'vfwoo-webkul-pos-bridge' ); ?></label></td>
				</tr>
			</table>
			<p class="submit">
				<button type="submit" class="button button-primary"><?php echo $edit ? esc_html__( 'Guardar cambios', 'vfwoo-webkul-pos-bridge' ) : esc_html__( 'Crear oferta', 'vfwoo-webkul-pos-bridge' ); ?></button>
				<?php if ( $edit ) : ?>
					<a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Cancelar', 'vfwoo-webkul-pos-bridge' ); ?></a>
				<?php endif; ?>
			</p>
		</form>
		<?php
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

	private static function status_text( array $item ): string {
		$today = wp_date( 'Y-m-d' );
		if ( empty( $item['active'] ) ) {
			return __( 'Desactivada', 'vfwoo-webkul-pos-bridge' );
		}
		if ( '' !== $item['to'] && $item['to'] < $today ) {
			return __( 'Terminada', 'vfwoo-webkul-pos-bridge' );
		}
		return '' !== $item['from'] && $item['from'] > $today ? __( 'Programada', 'vfwoo-webkul-pos-bridge' ) : __( 'Activa', 'vfwoo-webkul-pos-bridge' );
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
