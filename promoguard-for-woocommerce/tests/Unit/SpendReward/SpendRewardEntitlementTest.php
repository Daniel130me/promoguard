<?php
/**
 * Spend-reward mode and cycle entitlement tests.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\SpendReward;

use PHPUnit\Framework\TestCase;
use PromoGuard\SpendReward\SpendRewardEntitlement;
use PromoGuard\SpendReward\SpendRewardRule;

/** Covers the four public qualification combinations at their boundaries. */
final class SpendRewardEntitlementTest extends TestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment
	public function test_cumulative_one_time_grants_at_threshold_only_once(): void {
		$policy = new SpendRewardEntitlement();
		$rule   = $this->rule( SpendRewardRule::MODE_CUMULATIVE, SpendRewardRule::CYCLE_ONE_TIME );
		self::assertSame( 0, $policy->calculate( $rule, '19.99', 0 ) );
		self::assertSame( 1, $policy->calculate( $rule, '20', 0 ) );
		self::assertSame( 1, $policy->calculate( $rule, '100', 0 ) );
	}

	public function test_cumulative_repeating_grants_every_complete_interval(): void {
		$rule = $this->rule( SpendRewardRule::MODE_CUMULATIVE, SpendRewardRule::CYCLE_REPEATING );
		self::assertSame( 3, ( new SpendRewardEntitlement() )->calculate( $rule, '60.99', 0 ) );
	}

	public function test_single_order_cycles_count_qualifying_orders_not_order_value(): void {
		$policy = new SpendRewardEntitlement();
		self::assertSame( 1, $policy->calculate( $this->rule( SpendRewardRule::MODE_SINGLE_ORDER, SpendRewardRule::CYCLE_ONE_TIME ), '1000', 3 ) );
		self::assertSame( 3, $policy->calculate( $this->rule( SpendRewardRule::MODE_SINGLE_ORDER, SpendRewardRule::CYCLE_REPEATING ), '1000', 3 ) );
	}

	private function rule( string $mode, string $cycle ): SpendRewardRule {
		return new SpendRewardRule( 1, '123e4567-e89b-42d3-a456-426614174000', 1, SpendRewardRule::STATUS_ACTIVE, $mode, $cycle, '20', '5', 'GBP', 'Test rule', 1, '2026-09-24 00:00:00', null );
	}
}
