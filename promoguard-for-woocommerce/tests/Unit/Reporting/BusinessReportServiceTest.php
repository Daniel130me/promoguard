<?php
/**
 * Business-report orchestration tests.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Reporting;

// Test-local doubles keep the orchestration scenario readable in one file.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound,Squiz.Commenting.FunctionComment.Missing

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PromoGuard\Analytics\OrderProvider;
use PromoGuard\Analytics\OrderSnapshot;
use PromoGuard\Reporting\BusinessOrderRevenueCalculator;
use PromoGuard\Reporting\BusinessReportFilter;
use PromoGuard\Reporting\BusinessReportService;
use PromoGuard\Reporting\BusinessReportStore;

/** Verifies merged cost, liability, reach, revenue, and comparison output. */
final class BusinessReportServiceTest extends TestCase {
	/** Mixed-currency facts remain separate and refunds reduce assisted revenue. */
	public function test_summary_keeps_currencies_separate_and_uses_net_revenue(): void {
		$store   = new ReportStoreStub();
		$service = new BusinessReportService( $store, new BusinessOrderRevenueCalculator( $store, new ReportOrderProviderStub() ) );
		$filter  = new BusinessReportFilter(
			new DateTimeImmutable( '2026-08-01', new DateTimeZone( 'UTC' ) ),
			new DateTimeImmutable( '2026-09-01', new DateTimeZone( 'UTC' ) )
		);

		$result = $service->summary( $filter );

		self::assertCount( 2, $result['currencies'] );
		$currencies = array_column( $result['currencies'], null, 'currency' );
		self::assertSame( '28.00', $currencies['GBP']['total_promotion_cost'] );
		self::assertSame( '75', $currencies['GBP']['net_revenue'] );
		self::assertSame( 2, $currencies['GBP']['assisted_orders'] );
		self::assertArrayHasKey( 'EUR', $currencies );
	}
}

/** Minimal deterministic reporting store for orchestration tests. */
final class ReportStoreStub implements BusinessReportStore {
	public function financials( BusinessReportFilter $filter ): array {
		return array(
			array(
				'currency'             => 'GBP',
				'credit_issued'        => '20',
				'credit_used'          => '17',
				'credit_refunded'      => '2',
				'credit_withdrawn'     => '0',
				'coupon_cost'          => '15',
				'coupon_refunded'      => '2',
				'net_coupon_cost'      => '13.00',
				'net_credit_cost'      => '15.00',
				'total_promotion_cost' => '28.00',
				'coupon_redemptions'   => 2,
			),
			array(
				'currency'             => 'EUR',
				'credit_issued'        => '5',
				'credit_used'          => '0',
				'credit_refunded'      => '0',
				'credit_withdrawn'     => '0',
				'coupon_cost'          => '0',
				'coupon_refunded'      => '0',
				'net_coupon_cost'      => '0',
				'net_credit_cost'      => '0',
				'total_promotion_cost' => '0',
				'coupon_redemptions'   => 0,
			),
		);
	}

	public function liabilities( BusinessReportFilter $filter ): array {
		return array(
			array(
				'currency'           => 'GBP',
				'outstanding_credit' => '24',
				'reserved_credit'    => '4',
				'available_credit'   => '20',
			),
		);
	}

	public function trend( BusinessReportFilter $filter ): array {
		return array(); }
	public function reach( BusinessReportFilter $filter ): array {
		return array(
			array(
				'currency'         => 'GBP',
				'unique_customers' => 1,
				'assisted_orders'  => 2,
			),
		); }
	public function order_ids_after( BusinessReportFilter $filter, int $after_order_id, int $limit ): array {
		return 0 === $after_order_id ? array( 10, 11 ) : array(); }
	public function customers( BusinessReportFilter $filter, int $page, int $per_page ): array {
		return array(
			'items'        => array(),
			'page'         => 1,
			'has_previous' => false,
			'has_next'     => false,
		); }
	public function activity( BusinessReportFilter $filter, ?array $cursor, int $limit ): array {
		return array(
			'items'    => array(),
			'has_more' => false,
			'cursor'   => null,
		); }
	public function health(): array {
		return array(); }
}

/** Returns two GBP orders including a partial refund. */
final class ReportOrderProviderStub implements OrderProvider {
	public function find_by_ids( array $order_ids ): array {
		return array( new OrderSnapshot( 'GBP', '50', '10' ), new OrderSnapshot( 'GBP', '35', '0' ) );
	}
}
