<?php
/**
 * Tests for eligibility decision outcomes.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Eligibility;

use PHPUnit\Framework\TestCase;
use PromoGuard\Eligibility\EligibilityDecision;

/** Covers staff-controlled customer promotion suspension. */
final class EligibilityDecisionTest extends TestCase {
	/** A customer suspension is a supported final denial reason. */
	public function test_customer_promotion_suspension_is_supported(): void {
		$decision = new EligibilityDecision(
			false,
			false,
			EligibilityDecision::CUSTOMER_PROMOTIONS_BLOCKED,
			'Promotions are unavailable.',
			'Staff suspended promotions.'
		);

		self::assertFalse( $decision->allowed );
		self::assertSame( EligibilityDecision::CUSTOMER_PROMOTIONS_BLOCKED, $decision->reason );
	}
}
