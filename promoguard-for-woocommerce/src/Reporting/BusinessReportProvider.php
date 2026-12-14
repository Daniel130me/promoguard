<?php
/**
 * Business-report summary contract.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

/** Allows the authoritative summary service to be wrapped by a cache. */
interface BusinessReportProvider {
	/**
	 * Build a complete business-report summary.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 * @return array<string,mixed>
	 */
	public function summary( BusinessReportFilter $filter ): array;
}
