<?php
/**
 * Plugin Name:       PromoGuard for WooCommerce
 * Description:       Govern WooCommerce promotions, store credit, spend rewards, and affiliate commissions.
 * Version:           0.6.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.8
 * WC tested up to:   10.9
 * Author:            PromoGuard Contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       promoguard-for-woocommerce
 *
 * @package PromoGuard
 */

defined( 'ABSPATH' ) || exit;

define( 'PROMOGUARD_VERSION', '0.6.0' );
define( 'PROMOGUARD_PLUGIN_FILE', __FILE__ );
define( 'PROMOGUARD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Composer enforces the same requirement, but checking first prevents a hard
// failure when an active plugin is replaced on a server that still uses PHP 8.0.
$promoguard_runtime_php = phpversion();
if ( version_compare( $promoguard_runtime_php, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s is the active PHP version. */
						__( 'PromoGuard requires PHP 8.1 or newer. This server is running PHP %s. Ask your hosting provider to update PHP before activating PromoGuard.', 'promoguard-for-woocommerce' ),
						PHP_VERSION
					)
				)
			);
		}
	);

	return;
}

$promoguard_autoloader = PROMOGUARD_PLUGIN_DIR . 'vendor/autoload.php';

if ( ! is_readable( $promoguard_autoloader ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'PromoGuard cannot start because its Composer dependencies are missing. Install a complete plugin build or run Composer install.', 'promoguard-for-woocommerce' )
			);
		}
	);

	return;
}

require_once $promoguard_autoloader;

register_activation_hook( __FILE__, array( PromoGuard\Activation\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( PromoGuard\Activation\Deactivator::class, 'deactivate' ) );

PromoGuard\Plugin::register();
