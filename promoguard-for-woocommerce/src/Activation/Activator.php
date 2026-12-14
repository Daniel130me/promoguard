<?php
/**
 * PromoGuard activation callback.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Activation;

use PromoGuard\Affiliate\AffiliateAccount;
use PromoGuard\Credit\StoreCreditAccount;


/** Installs plugin-owned foundations without WooCommerce internals. */
final class Activator {
	/**
	 * Run the idempotent installer during per-site activation.
	 *
	 * @param bool $network_wide Whether WordPress requested network activation.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			wp_die(
				esc_html__( 'PromoGuard stores site-specific financial and promotion data. Activate it separately on each multisite site; network-wide activation is not supported.', 'promoguard-for-woocommerce' ),
				esc_html__( 'PromoGuard network activation blocked', 'promoguard-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		Installer::install();
		AffiliateAccount::add_endpoint();
		StoreCreditAccount::add_endpoint();
		flush_rewrite_rules( false );
	}
}
