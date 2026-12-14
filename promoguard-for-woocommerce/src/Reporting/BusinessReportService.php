<?php
/**
 * Complete business-report orchestration.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

/** Combines ledger, liability, reach, trend, comparison, and order facts. */
final class BusinessReportService implements BusinessReportProvider {
	/**
	 * Configure ledger and order-revenue sources.
	 *
	 * @param BusinessReportStore            $store   Indexed reporting store.
	 * @param BusinessOrderRevenueCalculator $revenue Assisted-order calculator.
	 */
	public function __construct(
		private readonly BusinessReportStore $store,
		private readonly BusinessOrderRevenueCalculator $revenue
	) {}

	/**
	 * Build one complete current and comparison report.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<string,mixed>
	 */
	public function summary( BusinessReportFilter $filter ): array {
		$current  = $this->currency_rows( $this->store->financials( $filter ) );
		$previous = $this->currency_rows( $this->store->financials( $filter->previous() ) );

		$this->merge_rows( $current, $this->store->liabilities( $filter ) );
		$this->merge_rows( $current, $this->store->reach( $filter ) );
		$this->merge_rows( $current, $this->revenue->totals( $filter ) );
		$this->merge_rows( $previous, $this->store->reach( $filter->previous() ) );
		$this->merge_rows( $previous, $this->revenue->totals( $filter->previous() ) );

		foreach ( $current as $currency => &$row ) {
			$row             = $this->complete( $row );
			$row['previous'] = $this->complete( $previous[ $currency ] ?? array( 'currency' => $currency ) );
		}
		unset( $row );

		return array(
			'period'     => array(
				'starts_at_gmt' => $filter->starts_at_gmt->format( DATE_ATOM ),
				'ends_at_gmt'   => $filter->ends_at_gmt->format( DATE_ATOM ),
			),
			'currencies' => array_values( $current ),
			'trend'      => $this->store->trend( $filter ),
		);
	}

	/**
	 * Index arbitrary report rows by currency.
	 *
	 * @param array<int,array<string,mixed>> $rows Unindexed currency rows.
	 * @return array<string,array<string,mixed>>
	 */
	private function currency_rows( array $rows ): array {
		$result = array();
		foreach ( $rows as $row ) {
			$currency = strtoupper( (string) ( $row['currency'] ?? '' ) );
			if ( '' !== $currency ) {
				$result[ $currency ] = $row;
			}
		}

		return $result;
	}

	/**
	 * Merge currency rows into a shared result map.
	 *
	 * @param array<string,array<string,mixed>>     $target Destination map.
	 * @param array<int|string,array<string,mixed>> $rows   Rows to merge.
	 */
	private function merge_rows( array &$target, array $rows ): void {
		foreach ( $rows as $key => $row ) {
			$currency = is_string( $key ) ? strtoupper( $key ) : strtoupper( (string) ( $row['currency'] ?? '' ) );
			if ( '' === $currency ) {
				continue;
			}
			$target[ $currency ] = array_merge( $target[ $currency ] ?? array( 'currency' => $currency ), $row );
		}
		ksort( $target );
	}

	/**
	 * Fill absent currency facts with explicit zero values.
	 *
	 * @param array<string,mixed> $row Partial currency row.
	 * @return array<string,mixed>
	 */
	private function complete( array $row ): array {
		$money = array(
			'credit_issued',
			'credit_used',
			'credit_refunded',
			'credit_withdrawn',
			'coupon_cost',
			'coupon_refunded',
			'outstanding_credit',
			'reserved_credit',
			'available_credit',
			'gross_revenue',
			'refunded_revenue',
			'net_revenue',
			'net_coupon_cost',
			'net_credit_cost',
			'total_promotion_cost',
		);
		foreach ( $money as $key ) {
			$row[ $key ] = (string) ( $row[ $key ] ?? '0' );
		}
		foreach ( array( 'coupon_redemptions', 'unique_customers', 'assisted_orders', 'order_count' ) as $key ) {
			$row[ $key ] = (int) ( $row[ $key ] ?? 0 );
		}
		$revenue                    = (float) $row['net_revenue'];
		$total                      = (float) $row['total_promotion_cost'];
		$row['promotion_cost_rate'] = $revenue > 0 ? round( ( $total / $revenue ) * 100, 2 ) : null;

		return $row;
	}
}
