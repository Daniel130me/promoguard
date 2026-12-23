<?php
/**
 * WooCommerce affiliate commission orchestration.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use Throwable;

/** Defers repeated WooCommerce lifecycle signals to one idempotent worker. */
final class CommissionHooks {
	private const EVALUATE_ACTION = 'promoguard_evaluate_affiliate_commission';

	public function __construct( private readonly CommissionService $commissions ) {}
	public static function from_wordpress(): self {
		return new self( CommissionService::from_wordpress() ); }

	public function register(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'enqueue' ), 50 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'after_status' ), 50, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'after_refund' ), 50, 2 );
		add_action( self::EVALUATE_ACTION, array( $this, 'run' ) );
		add_action( CommissionService::RELEASE_ACTION, array( $this, 'run' ) );
		add_action( 'promoguard_affiliate_commission_available', array( $this, 'to_wallet' ), 10, 2 );
	}

	/** Wallet mode: newly available earnings go straight into store credit. */
	public function to_wallet( int $commission_id, int $affiliate_id ): void {
		unset( $commission_id );
		if ( ! Settings::wallet_mode() ) {
			return; }
		try {
			WithdrawalService::from_wordpress()->sweep_to_wallet( $affiliate_id );
		} catch ( Throwable $exception ) {
			// The earnings stay safely available; the next release or settings save retries.
			do_action( 'promoguard_affiliate_commission_error', $exception, 0 );
		}
	}

	public function enqueue( int $order_id ): void {
		if ( $order_id < 1 ) {
			return; }
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::EVALUATE_ACTION, array( $order_id ), CommissionService::ACTION_GROUP, true );
		} else {
			$this->run( $order_id );
		}
	}

	public function after_status( int $order_id, string $from, string $to, mixed $order ): void {
		unset( $from, $to, $order );
		$this->enqueue( $order_id );
	}

	public function after_refund( int $order_id, int $refund_id ): void {
		unset( $refund_id );
		$this->enqueue( $order_id );
	}

	public function run( int $order_id ): void {
		try {
			$this->commissions->sync( $order_id ); } catch ( Throwable $exception ) {
			do_action( 'promoguard_affiliate_commission_error', $exception, $order_id );
			throw $exception;
			}
	}
}
