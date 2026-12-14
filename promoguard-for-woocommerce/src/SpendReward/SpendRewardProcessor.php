<?php
/**
 * WooCommerce spend-reward evaluation service.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditRedemptionRepository;
use PromoGuard\Customer\CustomerPromotionPolicy;
use PromoGuard\Customer\IdentityResolver;
use RuntimeException;
use WC_Order;

/** Resolves an order to its immutable rule and reconciles authoritative state. */
final class SpendRewardProcessor {
	// Typed signatures and focused summaries document this evaluation service.
	// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.FunctionCommentThrowTag, Generic.Commenting.DocComment.MissingShort
	public function __construct(
		private readonly SpendRewardRuleRepository $rules,
		private readonly SpendRewardAccountingRepository $accounting,
		private readonly SpendRewardContribution $calculator,
		private readonly IdentityResolver $identities,
		private readonly CustomerPromotionPolicy $policy
	) {}

	public static function from_wordpress(): self {
		return new self(
			SpendRewardRuleRepository::from_wordpress(),
			SpendRewardAccountingRepository::from_wordpress(),
			new SpendRewardContribution( CreditRedemptionRepository::from_wordpress() ),
			IdentityResolver::from_wordpress(),
			new CustomerPromotionPolicy()
		);
	}

	/** Evaluate one order using WooCommerce CRUD only. */
	public function evaluate( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$attached_rule_id = $this->accounting->rule_id_for_order( $order_id );
		$rule             = null === $attached_rule_id ? $this->rules->active() : $this->rules->find( $attached_rule_id );
		if ( null === $rule ) {
			return;
		}

		$user_id = (int) $order->get_user_id();
		if ( null === $attached_rule_id && ! $this->new_order_customer_is_eligible( $user_id ) ) {
			return;
		}
		if ( $user_id < 1 ) {
			return;
		}

		$paid_at  = $order->get_date_paid();
		$paid_gmt = null === $paid_at ? null : gmdate( 'Y-m-d H:i:s', $paid_at->getTimestamp() );
		$eligible = in_array( $order->get_status(), array( 'processing', 'completed' ), true )
			&& null !== $paid_gmt
			&& $paid_gmt >= $rule->starts_at_gmt
			&& strtoupper( $order->get_currency() ) === $rule->currency;

		// Never attach a new order to a rule it did not qualify for. Existing rows
		// still reconcile to zero after refunds or status changes.
		if ( null === $attached_rule_id && ! $eligible ) {
			return;
		}

		$resolution = $this->identities->resolve( $user_id, $order->get_billing_email() );
		if ( null === $resolution->customer ) {
			throw new RuntimeException( 'Spend-reward customer identity could not be resolved.' );
		}

		$amounts = $this->calculator->calculate( $order );
		$notes   = $this->accounting->reconcile(
			$rule,
			$resolution->customer->id,
			$user_id,
			$order_id,
			$order->get_status(),
			$paid_gmt,
			$amounts,
			$eligible
		);
		foreach ( $notes as $note ) {
			$order->add_order_note( $note );
		}
	}

	/** Restrict new progress to explicitly configured customer roles. */
	private function new_order_customer_is_eligible( int $user_id ): bool {
		if ( $user_id < 1 || ! $this->policy->can_redeem_store_credit( $user_id ) ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return false;
		}
		/** @var string[] $allowed_roles Extensible customer roles; privileged/vendor roles are excluded by default. */
		$allowed_roles = apply_filters( 'promoguard_spend_reward_customer_roles', array( 'customer' ) );
		return array() !== array_intersect( array_values( $user->roles ), array_map( 'sanitize_key', $allowed_roles ) );
	}
}
