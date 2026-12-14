<?php
/**
 * Versioned business-report cache.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

use PromoGuard\Support\Options;

/** Keeps repeated dashboard reads fast while sharing the existing bounded cache namespace. */
final class CachedBusinessReportProvider implements BusinessReportProvider {
	private const CACHE_SECONDS = 300;
	private const KEY_PREFIX    = 'promoguard_business_report_';

	/**
	 * Configure the authoritative provider.
	 *
	 * @param BusinessReportProvider $reports Authoritative report provider.
	 */
	public function __construct( private readonly BusinessReportProvider $reports ) {}

	/**
	 * Return a cached or freshly calculated report.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	public function summary( BusinessReportFilter $filter ): array {
		$key    = $this->key( $filter );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['period'], $cached['currencies'], $cached['trend'] ) ) {
			return $cached;
		}

		$summary = $this->reports->summary( $filter );
		set_transient( $key, $summary, self::CACHE_SECONDS );

		return $summary;
	}

	/**
	 * Build a deterministic key inside the shared analytics cache namespace.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	private function key( BusinessReportFilter $filter ): string {
		$parts = array(
			(string) max( 1, (int) get_option( Options::ANALYTICS_CACHE_VERSION, 1 ) ),
			$filter->database_start(),
			$filter->database_end(),
			(string) ( $filter->currency ?? '' ),
			(string) ( $filter->campaign_id ?? 0 ),
			(string) ( $filter->customer_id ?? 0 ),
		);

		return self::KEY_PREFIX . md5( implode( '|', $parts ) );
	}
}
