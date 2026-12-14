<?php
/**
 * PromoGuard uninstall entry point.
 *
 * Data removal occurs only when the administrator explicitly enables PromoGuard's
 * delete-data-on-uninstall option. Deactivation always preserves data.
 *
 * @package PromoGuard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$promoguard_autoloader = __DIR__ . '/vendor/autoload.php';

// An incomplete package must preserve data rather than risk a partial cleanup.
if ( ! is_readable( $promoguard_autoloader ) ) {
	return;
}

require_once $promoguard_autoloader;

PromoGuard\Activation\Uninstaller::uninstall();
