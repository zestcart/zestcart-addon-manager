<?php
/**
 * Add-on Manager: loaded by ZestCart on `init` once its services exist.
 *
 * Fills ZestCart → Plugins and ZestCart → Themes with the zestcart.io catalog, keeps the store's
 * licence, and installs and updates our add-ons and themes after checking each download's size,
 * SHA-256 and Ed25519 signature. Without it, those screens point to zestcart.io instead.
 *
 * @package ZC_Addon_Manager
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Market.php';
require_once __DIR__ . '/Rest.php';

ZC_Addon_Manager\Market::init();
add_action( 'rest_api_init', array( new ZC_Addon_Manager\Rest(), 'register_routes' ) );

// Translations: PHP strings and the admin screen's (languages/).
load_textdomain( 'zestcart-addon-manager', dirname( __DIR__ ) . '/languages/zestcart-addon-manager-' . determine_locale() . '.mo' );
add_action(
	'admin_enqueue_scripts',
	static function (): void {
		wp_set_script_translations( 'zestcart-ext-addon-manager', 'zestcart-addon-manager', dirname( __DIR__ ) . '/languages' );
	},
	100
);
