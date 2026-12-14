<?php
/**
 * Revenue for orders assisted by a PromoGuard promotion.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

use PromoGuard\Analytics\OrderProvider;
use PromoGuard\Analytics\OrderRevenueCalculator;
use RuntimeException;

/** Loads distinct order pages and returns current WooCommerce revenue facts. */
final class BusinessOrderRevenueCalculator {
	private const PAGE_SIZE = 100;

	/**
	 * Configure the indexed order source and WooCommerce reader.
	 *
	 * @param BusinessReportStore $reports Indexed report source.
	 * @param OrderProvider       $orders  Bounded WooCommerce order reader.
	 */
	public function __construct(
		private readonly BusinessReportStore $reports,
		private readonly OrderProvider $orders
	) {}

	/**
	 * Calculate assisted-order revenue by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<string,array{order_count:int,gross_revenue:string,refunded_revenue:string,net_revenue:string}>
	 */
	public function totals( BusinessReportFilter $filter ): array {
		$cursor = 0;
		$totals = array();

		do {
			$order_ids = $this->reports->order_ids_after( $filter, $cursor, self::PAGE_SIZE );
			$this->assert_page( $order_ids, $cursor );
			foreach ( $this->orders->find_by_ids( $order_ids ) as $order ) {
				$currency = strtoupper( $order->currency );
				if ( '' === $currency ) {
					continue;
				}
				$totals[ $currency ] ??= array(
					'order_count' => 0,
					'gross'       => 0.0,
					'refunded'    => 0.0,
				);
				++$totals[ $currency ]['order_count'];
				$totals[ $currency ]['gross']    += (float) $order->total;
				$totals[ $currency ]['refunded'] += (float) $order->refunded;
			}
			$count  = count( $order_ids );
			$cursor = array() === $order_ids ? $cursor : max( $order_ids );
		} while ( self::PAGE_SIZE === $count );

		ksort( $totals );
		$result = array();
		foreach ( $totals as $currency => $row ) {
			$result[ $currency ] = array(
				'order_count'      => $row['order_count'],
				'gross_revenue'    => OrderRevenueCalculator::decimal( $row['gross'] ),
				'refunded_revenue' => OrderRevenueCalculator::decimal( $row['refunded'] ),
				'net_revenue'      => OrderRevenueCalculator::decimal( max( 0.0, $row['gross'] - $row['refunded'] ) ),
			);
		}

		return $result;
	}

	/**
	 * Verify that an order page can advance the cursor safely.
	 *
	 * @param int[] $order_ids Ascending order identifiers.
	 * @param int   $cursor    Previous exclusive cursor.
	 * @throws RuntimeException When the page is oversized or unordered.
	 */
	private function assert_page( array $order_ids, int $cursor ): void {
		if ( count( $order_ids ) > self::PAGE_SIZE ) {
			throw new RuntimeException( 'Business report order page exceeded its bounded size.' );
		}
		$previous = $cursor;
		foreach ( $order_ids as $order_id ) {
			if ( $order_id <= $previous ) {
				throw new RuntimeException( 'Business report order pages must be ascending and unique.' );
			}
			$previous = $order_id;
		}
	}
}
