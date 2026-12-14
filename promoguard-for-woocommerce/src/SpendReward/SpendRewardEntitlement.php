<?php
/**
 * Spend-reward entitlement calculation.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditAmount;

/** Pure exact-arithmetic policy for all mode and cycle combinations. */
final class SpendRewardEntitlement {
	// phpcs:disable Squiz.Commenting.FunctionComment
	public function calculate( SpendRewardRule $rule, string $spend, int $qualifying_orders ): int {
		if ( SpendRewardRule::MODE_SINGLE_ORDER === $rule->mode ) {
			return SpendRewardRule::CYCLE_ONE_TIME === $rule->cycle ? min( 1, $qualifying_orders ) : $qualifying_orders;
		}

		$intervals = CreditAmount::quotient( $spend, $rule->threshold );
		return SpendRewardRule::CYCLE_ONE_TIME === $rule->cycle ? min( 1, $intervals ) : $intervals;
	}
}
