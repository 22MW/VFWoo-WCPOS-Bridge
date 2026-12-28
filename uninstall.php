<?php
/**
 * Uninstall handler.
 *
 * The bridge owns no fiscal records or Webkul templates.
 *
 * The closings of the store ({prefix}vfwoo_pos_closings) are documents of the shop: they are NOT deleted here, and
 * neither are the options that go with them, so they are still there if the plugin comes back. Whoever wants them gone
 * has to drop that table by hand.
 *
 * @package VFWoo_Webkul_POS_Bridge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'vfwoo_webkul_closings' );
