<?php
/**
 * Plugin Name:      ZestCart Add-on Manager
 * Plugin URI:       https://zestcart.io
 * Description:      Install and update ZestCart add-ons and themes from zestcart.io in one click, with your zestcart.io licence key. Every download's signature is checked first.
 * Version:          1.1.0
 * Requires PHP:     8.1
 * Requires Plugins: zestcart
 * Author:           ZestCart
 * License:          GPL-2.0-or-later
 * Text Domain:      zestcart-addon-manager
 *
 * ZestCart loads src/bootstrap.php (see zestcart.json).
 *
 * @package ZC_Addon_Manager
 */

defined( 'ABSPATH' ) || exit;

// Stop the daily licence and update check when the manager is turned off.
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'zestcart_market_check' );
	}
);
