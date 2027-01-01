<?php
/**
 * Plugin Name:       FeedQuill Product Feeds for WooCommerce
 * Description:       Keeps Google Merchant Center and Meta catalog product feeds in sync with WooCommerce. Stable URL per channel, refreshed automatically.
 * Version:           1.0.3
 * Author:            FeedQuill
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       feedquill-product-feeds-for-woocommerce
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 *
 * FeedQuill is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation, either version 2 of the License, or (at your
 * option) any later version.
 *
 * This plugin is not affiliated with or endorsed by WooCommerce, Google
 * or Meta. WooCommerce, Google Merchant Center, Facebook and Instagram
 * are trademarks of their respective owners.
 *
 * @package FeedQuill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FEEDQUILL_VERSION', '1.0.3' );
define( 'FEEDQUILL_PLUGIN_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-feedquill-feed-builder.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-feedquill-generator.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-feedquill-admin.php';

/**
 * Declare HPOS (custom order tables) compatibility. The plugin only reads
 * products through WooCommerce APIs and never touches orders.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				FEEDQUILL_PLUGIN_FILE,
				true
			);
		}
	}
);

/**
 * Activation: defaults, token, schedule, first generation queued.
 */
function feedquill_activate() {
	if ( false === get_option( 'feedquill_settings', false ) ) {
		add_option( 'feedquill_settings', FeedQuill_Generator::default_settings() );
	}
	FeedQuill_Generator::get_token();
	FeedQuill_Generator::schedule();
	FeedQuill_Generator::schedule_soon();
}
register_activation_hook( __FILE__, 'feedquill_activate' );

/**
 * Deactivation: stop scheduled work. Settings and feed files stay, so
 * reactivating does not break feed URLs already given to Google/Meta.
 */
function feedquill_deactivate() {
	wp_clear_scheduled_hook( FeedQuill_Generator::CRON_HOOK );
	wp_clear_scheduled_hook( FeedQuill_Generator::SINGLE_HOOK );
}
register_deactivation_hook( __FILE__, 'feedquill_deactivate' );

/**
 * Boot: admin screen, cron handlers, product-change refresh.
 */
function feedquill_init() {
	// Translations load automatically from WordPress.org (WP 4.6+).
	if ( is_admin() ) {
		FeedQuill_Admin::init();
	}

	add_action( FeedQuill_Generator::CRON_HOOK, array( 'FeedQuill_Generator', 'generate' ) );
	add_action( FeedQuill_Generator::SINGLE_HOOK, array( 'FeedQuill_Generator', 'generate' ) );

	// Refresh shortly after catalog changes (debounced in schedule_soon()).
	add_action( 'woocommerce_update_product', array( 'FeedQuill_Generator', 'schedule_soon' ) );
	add_action( 'woocommerce_new_product', array( 'FeedQuill_Generator', 'schedule_soon' ) );
	add_action( 'woocommerce_delete_product', array( 'FeedQuill_Generator', 'schedule_soon' ) );
	add_action( 'woocommerce_product_set_stock_status', array( 'FeedQuill_Generator', 'schedule_soon' ) );
}
add_action( 'plugins_loaded', 'feedquill_init' );

/**
 * Settings link on the plugins list.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function feedquill_action_links( $links ) {
	$url = admin_url(
		( class_exists( 'WooCommerce' ) ? 'admin.php' : 'options-general.php' )
		. '?page=' . FeedQuill_Admin::PAGE_SLUG
	);
	array_unshift(
		$links,
		'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'feedquill-product-feeds-for-woocommerce' ) . '</a>'
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'feedquill_action_links' );
