<?php
/**
 * Main plugin coordinator.
 *
 * @package PromoGuard
 */

namespace PromoGuard;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use PromoGuard\Affiliate\AffiliateAccount;
use PromoGuard\Affiliate\AffiliatePrivacy;
use PromoGuard\Affiliate\CommissionHooks;
use PromoGuard\Affiliate\EmailNotifications;
use PromoGuard\Affiliate\ProductFields;
use PromoGuard\Affiliate\Tracking;
use PromoGuard\Activation\Installer;
use PromoGuard\Activation\Migrator;
use PromoGuard\Admin\CampaignPage;
use PromoGuard\Admin\AffiliatePage;
use PromoGuard\Api\AdministrationController;
use PromoGuard\Api\AdministrationToolController;
use PromoGuard\Api\AnalyticsController;
use PromoGuard\Api\BusinessReportController;
use PromoGuard\Api\CampaignController;
use PromoGuard\Api\CustomerPromotionController;
use PromoGuard\Api\SpendRewardController;
use PromoGuard\Credit\StoreCreditAccount;
use PromoGuard\Credit\StoreCreditCheckout;
use PromoGuard\Credit\StoreCreditOrderLifecycle;
use PromoGuard\Credit\StoreCreditRefundLifecycle;
use PromoGuard\Analytics\CachedAnalyticsStore;
use PromoGuard\Checkout\WooCommerceCheckout;
use PromoGuard\Indexing\HistoricalIndexingCommand;
use PromoGuard\Indexing\WooCommerceHistoricalIndexing;
use PromoGuard\Privacy\PrivacyService;
use PromoGuard\Privacy\WooCommerceRetention;
use PromoGuard\Reconciliation\WooCommerceReconciliation;
use PromoGuard\Refund\WooCommerceRefundLifecycle;
use PromoGuard\Reservation\WooCommerceOrderLifecycle;
use PromoGuard\Reservation\WooCommerceUsageExpiration;
use PromoGuard\Support\Capabilities;
use PromoGuard\Support\Options;
use PromoGuard\Support\Requirements;
use PromoGuard\SignupBonus\SignupBonusHooks;
use PromoGuard\SpendReward\SpendRewardHooks;

/**
 * Registers the minimum hooks needed to start PromoGuard safely.
 */
final class Plugin {
	/**
	 * Register bootstrap hooks.
	 */
	public static function register(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );
		add_action( 'plugins_loaded', array( self::class, 'boot' ), 20 );
	}

	/**
	 * Start the plugin only when its runtime requirements are satisfied.
	 */
	public static function boot(): void {
		$requirements = Requirements::from_environment();

		if ( ! $requirements->is_satisfied() ) {
			add_action(
				'admin_notices',
				static function () use ( $requirements ): void {
					self::render_requirement_notice( $requirements );
				}
			);

			return;
		}

		// WooCommerce may create its Shop Manager role after PromoGuard activates.
		Capabilities::install();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Installer::maybe_upgrade();
		}
		if ( is_admin() ) {
			add_action( 'admin_init', array( Installer::class, 'maybe_upgrade' ), 5 );
			add_action( 'admin_init', array( Installer::class, 'maybe_verify_storage' ), 6 );
			add_action( 'admin_notices', array( self::class, 'render_storage_notice' ) );
		}

		// A new plugin build may introduce tables before an administrator visits.
		// Upgrade once when the stored health check covers an older schema, then
		// enforce the verified result for every runtime entry point.
		if ( Migrator::CURRENT_VERSION !== Options::storage_schema_version() ) {
			Installer::maybe_upgrade();
		}
		if ( ! Options::storage_is_supported( Migrator::CURRENT_VERSION ) ) {
			/** Fires when transaction-dependent runtime services are disabled. */
			do_action( 'promoguard_storage_unavailable' );
			return;
		}

		CachedAnalyticsStore::register_invalidation();
		PrivacyService::from_wordpress()->register();
		WooCommerceRetention::from_wordpress()->register();

		/**
		 * Fires after PromoGuard has passed dependency checks.
		 *
		 * @param string $version Active PromoGuard version.
		 */
		do_action( 'promoguard_loaded', PROMOGUARD_VERSION );
		add_action( 'rest_api_init', array( AdministrationController::from_wordpress(), 'register_routes' ) );
		add_action( 'rest_api_init', array( AnalyticsController::from_wordpress(), 'register_routes' ) );
		add_action( 'rest_api_init', array( BusinessReportController::from_wordpress(), 'register_routes' ) );
		add_action( 'rest_api_init', array( CampaignController::from_wordpress(), 'register_routes' ) );
		add_action( 'rest_api_init', array( CustomerPromotionController::from_wordpress(), 'register_routes' ) );
		add_action( 'rest_api_init', array( SpendRewardController::from_wordpress(), 'register_routes' ) );
		WooCommerceCheckout::from_wordpress()->register();
		StoreCreditAccount::from_wordpress()->register();
		StoreCreditCheckout::from_wordpress()->register();
		StoreCreditOrderLifecycle::from_wordpress()->register();
		StoreCreditRefundLifecycle::from_wordpress()->register();
		$historical_indexing = WooCommerceHistoricalIndexing::from_wordpress();
		$historical_indexing->register();
		add_action( 'rest_api_init', array( AdministrationToolController::from_wordpress( $historical_indexing ), 'register_routes' ) );
		HistoricalIndexingCommand::register( $historical_indexing );
		WooCommerceOrderLifecycle::from_wordpress()->register();
		WooCommerceReconciliation::from_wordpress()->register();
		WooCommerceRefundLifecycle::from_wordpress()->register();
		WooCommerceUsageExpiration::from_wordpress()->register();
		SignupBonusHooks::from_wordpress()->register();
		SpendRewardHooks::from_wordpress()->register();
		AffiliateAccount::from_wordpress()->register();
		AffiliatePrivacy::from_wordpress()->register();
		CommissionHooks::from_wordpress()->register();
		EmailNotifications::from_wordpress()->register();
		Tracking::from_wordpress()->register();

		if ( is_admin() ) {
			CampaignPage::register();
			AffiliatePage::register();
			ProductFields::register();
		}
	}

	/**
	 * Declare compatibility through WooCommerce's public feature API.
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}

		FeaturesUtil::declare_compatibility( 'custom_order_tables', PROMOGUARD_PLUGIN_FILE, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PROMOGUARD_PLUGIN_FILE, true );
	}

	/** Show a critical notice when lock-safe checkout storage is unavailable. */
	public static function render_storage_notice(): void {
		if ( Options::storage_is_supported( Migrator::CURRENT_VERSION ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'PromoGuard requires all plugin tables and InnoDB transactional storage. Checkout protection, store credit, rewards, affiliate accounting, and withdrawals are disabled until storage is repaired and rechecked.', 'promoguard-for-woocommerce' )
		);
	}
	/**
	 * Show a concise dependency error to users who can manage plugins.
	 *
	 * @param Requirements $requirements Evaluated runtime requirements.
	 */
	private static function render_requirement_notice( Requirements $requirements ): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html( $requirements->get_admin_message() )
		);
	}
}
