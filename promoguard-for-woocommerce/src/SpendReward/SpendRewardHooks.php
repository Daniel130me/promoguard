<?php
/**
 * Action Scheduler-backed spend-reward WooCommerce hooks.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use Throwable;

/** Keeps gateway hooks fast and makes repeated payment/refund signals idempotent. */
final class SpendRewardHooks {
	// Typed hooks and focused summaries document this WooCommerce adapter.
	// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.FunctionCommentThrowTag, Generic.Commenting.DocComment.MissingShort
	private const ACTION = 'promoguard_evaluate_spend_reward_order';
	private const GROUP  = 'promoguard-spend-reward';

	public function __construct( private readonly SpendRewardProcessor $processor ) {}

	public static function from_wordpress(): self {
		return new self( SpendRewardProcessor::from_wordpress() );
	}

	/** Register payment, status, refund, and worker hooks. */
	public function register(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'enqueue' ), 40 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'enqueue' ), 40 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'enqueue' ), 40 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'enqueue_after_status_change' ), 40, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'enqueue_after_refund' ), 40, 2 );
		add_action( self::ACTION, array( $this, 'run' ) );
	}

	/** Enqueue one unique order evaluation. */
	public function enqueue( int $order_id ): void {
		if ( $order_id < 1 || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		as_enqueue_async_action( self::ACTION, array( $order_id ), self::GROUP, true );
	}

	/** Refund priority 40 runs after PromoGuard credit restoration at priority 30. */
	public function enqueue_after_refund( int $order_id, int $refund_id ): void {
		unset( $refund_id );
		$this->enqueue( $order_id );
	}

	/**
	 * Reconcile existing contributions when an order leaves an eligible status.
	 *
	 * Enqueuing every transition is safe because the Action Scheduler job and
	 * accounting operation are both idempotent. This also covers extensions that
	 * introduce custom order-status transitions.
	 */
	public function enqueue_after_status_change( int $order_id, string $from, string $to, mixed $order ): void {
		unset( $from, $to, $order );
		$this->enqueue( $order_id );
	}

	/** Run the retryable idempotent worker. Exceptions remain visible to Action Scheduler. */
	public function run( int $order_id ): void {
		try {
			$this->processor->evaluate( $order_id );
		} catch ( Throwable $exception ) {
			do_action( 'promoguard_spend_reward_error', $exception, $order_id );
			throw $exception;
		}
	}
}
