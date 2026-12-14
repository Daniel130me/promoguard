<?php
/**
 * Tests for site-specific PromoGuard table names.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use PromoGuard\Support\TableNames;

/** Covers site prefixing and transactional table selection. */
final class TableNamesTest extends TestCase {
	/** Table names include both the WordPress and plugin prefixes. */
	public function test_names_are_scoped_to_the_site_prefix(): void {
		$tables = new TableNames( 'tenant_7_' );

		self::assertSame( 'tenant_7_promoguard_campaigns', $tables->campaigns() );
		self::assertSame( 'tenant_7_promoguard_usages', $tables->usages() );
		self::assertSame( 'tenant_7_promoguard_credit_accounts', $tables->credit_accounts() );
		self::assertSame( 'tenant_7_promoguard_credit_transactions', $tables->credit_transactions() );
		self::assertSame( 'tenant_7_promoguard_credit_reservations', $tables->credit_reservations() );
		self::assertSame( 'tenant_7_promoguard_administration_actions', $tables->administration_actions() );
		self::assertSame( 'tenant_7_promoguard_spend_reward_rules', $tables->spend_reward_rules() );
		self::assertSame( 'tenant_7_promoguard_spend_reward_orders', $tables->spend_reward_orders() );
		self::assertSame( 'tenant_7_promoguard_affiliate_commissions', $tables->affiliate_commissions() );
		self::assertSame( 'tenant_7_promoguard_affiliate_withdrawals', $tables->affiliate_withdrawals() );
		self::assertSame( 'tenant_7_promoguard_affiliate_click_guards', $tables->affiliate_click_guards() );
		self::assertCount( 31, array_unique( $tables->all() ) );
	}

	/** Credit accounts and their ledger join checkout state in transactional storage. */
	public function test_transactional_tables_are_bounded(): void {
		$tables = new TableNames( 'wp_' );

		self::assertSame(
			array(
				'wp_promoguard_customer_campaign_state',
				'wp_promoguard_usages',
				'wp_promoguard_credit_accounts',
				'wp_promoguard_credit_transactions',
				'wp_promoguard_credit_reservations',
				'wp_promoguard_spend_reward_rules',
				'wp_promoguard_spend_reward_orders',
				'wp_promoguard_spend_reward_progress',
				'wp_promoguard_spend_reward_awards',
				'wp_promoguard_spend_reward_recoveries',
				'wp_promoguard_affiliate_accounts',
				'wp_promoguard_affiliate_ledger',
				'wp_promoguard_affiliate_purchase_claims',
				'wp_promoguard_affiliate_commissions',
				'wp_promoguard_affiliate_commission_items',
				'wp_promoguard_affiliate_withdrawals',
			),
			$tables->transactional()
		);
	}
}
