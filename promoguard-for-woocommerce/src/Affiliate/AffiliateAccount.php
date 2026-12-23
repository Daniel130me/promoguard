<?php
/**
 * WooCommerce My Account affiliate area.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use RuntimeException;
use Throwable;

/** Registers the affiliate endpoint, renders owned data, and handles account forms. */
final class AffiliateAccount {
	public function __construct(
		private readonly AffiliateRepository $affiliates,
		private readonly AffiliateReadRepository $read,
		private readonly BankAccountRepository $banks,
		private readonly WithdrawalService $withdrawals
	) {}

	public static function from_wordpress(): self {
		return new self( AffiliateRepository::from_wordpress(), AffiliateReadRepository::from_wordpress(), BankAccountRepository::from_wordpress(), WithdrawalService::from_wordpress() );
	}

	public function register(): void {
		add_action( 'init', array( self::class, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ) );
		add_action( 'template_redirect', array( $this, 'submit' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'woocommerce_account_' . self::endpoint_key() . '_endpoint', array( $this, 'render' ) );
	}

	public static function add_endpoint(): void {
		add_rewrite_endpoint( self::endpoint_key(), EP_ROOT | EP_PAGES ); }
	/**
	 * Register the endpoint with WooCommerce so is_wc_endpoint_url() and
	 * endpoint titles recognize it.
	 *
	 * @param array<string, string> $vars WooCommerce endpoint query vars.
	 * @return array<string, string>
	 */
	public static function query_vars( array $vars ): array {
		$vars[ self::endpoint_key() ] = self::endpoint_key();
		return $vars;
	}

	/** Whether the current request is the affiliate My Account endpoint. */
	private static function on_endpoint(): bool {
		global $wp;
		return function_exists( 'is_account_page' ) && is_account_page()
			&& $wp instanceof \WP && isset( $wp->query_vars[ self::endpoint_key() ] );
	}

	private static function endpoint_key(): string {
		return (string) Settings::current()['tracking']['account_slug']; }

	/**
	 * Add the affiliate endpoint for eligible account holders.
	 *
	 * @param array<string, string> $items Existing account menu items.
	 * @return array<string, string>
	 */
	public function menu_items( array $items ): array {
		if ( ! Settings::enabled() && ! $this->affiliates->by_user( get_current_user_id() ) ) {
			return $items; }
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items[ self::endpoint_key() ] = __( 'Affiliate area', 'promoguard-for-woocommerce' );
		if ( is_string( $logout ) ) {
			$items['customer-logout'] = $logout; }
		return $items;
	}

	public function assets(): void {
		if ( ! self::on_endpoint() ) {
			return; }
		$url   = plugin_dir_url( PROMOGUARD_PLUGIN_FILE ) . 'assets/build/';
		$asset = plugin_dir_path( PROMOGUARD_PLUGIN_FILE ) . 'assets/build/affiliate-account.asset.php';
		$built = is_readable( $asset ) ? include $asset : array();
		// The build hash changes with the files, so browsers fetch fresh copies even within one release.
		$version = PROMOGUARD_VERSION . ( is_array( $built ) && is_string( $built['version'] ?? null ) ? '.' . $built['version'] : '' );
		wp_enqueue_style( 'promoguard-affiliate-account', $url . 'affiliate-account.css', array(), $version );
		$appearance = Settings::current()['appearance'];
		$variables  = sprintf( '#promoguard-affiliate-area{--pg-affiliate-primary:%1$s;--pg-affiliate-accent:%2$s}', $appearance['primary_color'], $appearance['accent_color'] );
		wp_add_inline_style( 'promoguard-affiliate-account', $variables . (string) $appearance['custom_css'] );
		wp_enqueue_script( 'promoguard-affiliate-account', $url . 'affiliate-account.js', array(), $version, true );
	}

	public function submit(): void {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( ! self::on_endpoint() || 'POST' !== $request_method ) {
			return; }
		$action = isset( $_POST['promoguard_affiliate_action'] ) && is_scalar( $_POST['promoguard_affiliate_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['promoguard_affiliate_action'] ) ) : '';
		if ( '' === $action ) {
			return; }
		$nonce = isset( $_POST['_wpnonce'] ) && is_scalar( $_POST['_wpnonce'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'promoguard_affiliate_account' ) ) {
			wc_add_notice( __( 'Your session expired. Refresh the page and try again.', 'promoguard-for-woocommerce' ), 'error' );
			return; }
		$user_id = get_current_user_id();
		try {
			switch ( $action ) {
				case 'apply':
					$joined = $this->affiliates->apply( $user_id, self::post_string( 'website_url' ), self::post_string( 'promotion_plan' ), 'yes' === self::post_string( 'accept_terms' ) );
					wc_add_notice(
						'approved' === ( $joined['status'] ?? '' )
							? __( 'Welcome to the affiliate program! Your referral link is ready below.', 'promoguard-for-woocommerce' )
							: __( 'Thanks for joining. The store will review your request and let you know by email.', 'promoguard-for-woocommerce' ),
						'success'
					);
					break;
				case 'bank_profile':
					$affiliate = $this->require_affiliate( $user_id );
					$this->banks->save(
						(int) $affiliate['id'],
						array(
							'country'            => self::post_string( 'country' ),
							'bank_name'          => self::post_string( 'bank_name' ),
							'beneficiary_name'   => self::post_string( 'beneficiary_name' ),
							'account_identifier' => self::post_string( 'account_identifier' ),
							'routing_code'       => self::post_string( 'routing_code' ),
							'swift_bic'          => self::post_string( 'swift_bic' ),
							'note'               => self::post_string( 'bank_note' ),
						)
					);
					$this->affiliates->event( (int) $affiliate['id'], $user_id, 'bank_profile', null, 'bank_profile_changed', 'bank-profile:' . $affiliate['id'] . ':' . wp_generate_uuid4() );
					wc_add_notice( __( 'Payout details saved securely.', 'promoguard-for-woocommerce' ), 'success' );
					break;
				case 'withdraw':
					$this->withdrawals->request( $user_id, sanitize_key( self::post_string( 'method' ) ), self::post_string( 'amount' ), self::post_string( 'currency' ) );
					wc_add_notice( __( 'Payout requested. We will let you know once it has been sent.', 'promoguard-for-woocommerce' ), 'success' );
					break;
				case 'cancel_withdrawal':
					$this->withdrawals->cancel( $user_id, self::post_string( 'withdrawal_uuid' ), absint( self::post_string( 'version' ) ) );
					wc_add_notice( __( 'Payout request cancelled. The amount is back in your balance.', 'promoguard-for-woocommerce' ), 'success' );
					break;
				default:
					throw new RuntimeException( 'Affiliate account action is unsupported.' );
			}
		} catch ( Throwable $exception ) {
			wc_add_notice( $exception->getMessage(), 'error' );
		}
		wp_safe_redirect( wc_get_account_endpoint_url( self::endpoint_key() ) );
		exit;
	}

	public function render(): void {
		$user_id   = get_current_user_id();
		$affiliate = $this->affiliates->by_user( $user_id );
		$settings  = Settings::current();
		$pages     = array(
			'commissions' => isset( $_GET['affiliate-commissions-page'] ) ? absint( wp_unslash( $_GET['affiliate-commissions-page'] ) ) : 1, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'withdrawals' => isset( $_GET['affiliate-withdrawals-page'] ) ? absint( wp_unslash( $_GET['affiliate-withdrawals-page'] ) ) : 1, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'customers'   => isset( $_GET['affiliate-customers-page'] ) ? absint( wp_unslash( $_GET['affiliate-customers-page'] ) ) : 1, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
		$model     = $affiliate && in_array( $affiliate['status'], array( 'approved', 'suspended' ), true ) ? $this->read->dashboard( $affiliate, $pages ) : null;
		$wallet    = array();
		if ( is_array( $model ) ) {
			$credit       = \PromoGuard\Credit\CreditRepository::from_wordpress();
			$currencies   = array_map( static fn ( $account ): string => (string) $account['currency'], $model['accounts'] );
			$currencies[] = strtoupper( (string) get_woocommerce_currency() );
			foreach ( array_unique( $currencies ) as $code ) {
				$wallet[ $code ] = $credit->balance( $user_id, $code );
			}
		}
		$promotion = null;
		if ( $affiliate && 'approved' === $affiliate['status'] && ! empty( $affiliate['public_code'] ) && Settings::enabled() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only product search.
			$search    = isset( $_GET[ ProductPromotion::SEARCH_PARAMETER ] ) && is_scalar( $_GET[ ProductPromotion::SEARCH_PARAMETER ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ ProductPromotion::SEARCH_PARAMETER ] ) ) : '';
			$promotion = ProductPromotion::from_wordpress()->products( $search, $settings, $affiliate );
		}
		wc_get_template(
			'myaccount/affiliate-area.php',
			array(
				'affiliate'    => $affiliate,
				'settings'     => $settings,
				'dashboard'    => $model,
				'wallet'       => $wallet,
				'bank_profile' => $affiliate ? $this->banks->masked( (int) $affiliate['id'] ) : null,
				'was_rejected' => $affiliate && 'pending' === $affiliate['status'] && $this->affiliates->previously_rejected( (int) $affiliate['id'] ),
				'referral_url' => $affiliate && ! empty( $affiliate['public_code'] ) ? add_query_arg( $settings['tracking']['parameter'], $affiliate['public_code'], home_url( '/' ) ) : '',
				'endpoint_url' => wc_get_account_endpoint_url( self::endpoint_key() ),
				'promotion'    => $promotion,
			),
			'',
			plugin_dir_path( PROMOGUARD_PLUGIN_FILE ) . 'templates/'
		);
	}

	/** @return array<string, mixed> */
	private function require_affiliate( int $user_id ): array {
		$affiliate = $this->affiliates->by_user( $user_id );
		if ( ! $affiliate || 'approved' !== $affiliate['status'] ) {
			throw new RuntimeException( 'An approved affiliate account is required.' ); }
		return $affiliate;
	}

	private static function post_string( string $key ): string {
		// The submit() entry point verifies the account-form nonce before this helper is called.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
	}
}
