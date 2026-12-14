<?php
/**
 * PromoGuard deactivation cleanup.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Activation;

use PromoGuard\Affiliate\AffiliatePrivacy;

/** Removes recurring work without deleting configuration or financial data. */
final class Deactivator {
	/** Clear plugin-owned recurring events. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( AffiliatePrivacy::RETENTION_ACTION );
	}
}
