<?php
/**
 * Tests for PromoGuard role capabilities.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use PromoGuard\Support\Capabilities;

/** Covers least-privilege capability assignments. */
final class CapabilitiesTest extends TestCase {
	/** Administrators receive the complete unique capability set. */
	public function test_administrator_capabilities_are_complete(): void {
		self::assertCount( 10, array_unique( Capabilities::administrator() ) );
		self::assertContains( Capabilities::MANAGE_SETTINGS, Capabilities::administrator() );
		self::assertContains( Capabilities::MANAGE_CUSTOMER_PROMOTIONS, Capabilities::administrator() );
		self::assertContains( Capabilities::VIEW_BANK_DETAILS, Capabilities::administrator() );
		self::assertContains( Capabilities::SETTLE_BANK_WITHDRAWALS, Capabilities::administrator() );
	}

	/** Shop Managers receive the complete unique capability set. */
	public function test_shop_manager_capabilities_are_complete(): void {
		self::assertCount( 8, array_unique( Capabilities::shop_manager() ) );
		self::assertContains( Capabilities::MANAGE_SETTINGS, Capabilities::shop_manager() );
		self::assertContains( Capabilities::MANAGE_CAMPAIGNS, Capabilities::shop_manager() );
		self::assertContains( Capabilities::VIEW_REPORTS, Capabilities::shop_manager() );
		self::assertContains( Capabilities::RUN_TOOLS, Capabilities::shop_manager() );
		self::assertContains( Capabilities::MANAGE_CUSTOMER_PROMOTIONS, Capabilities::shop_manager() );
		self::assertContains( Capabilities::MANAGE_AFFILIATES, Capabilities::shop_manager() );
		self::assertNotContains( Capabilities::VIEW_BANK_DETAILS, Capabilities::shop_manager() );
		self::assertNotContains( Capabilities::SETTLE_BANK_WITHDRAWALS, Capabilities::shop_manager() );
	}
}
