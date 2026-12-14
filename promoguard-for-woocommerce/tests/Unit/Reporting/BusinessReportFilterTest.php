<?php
/**
 * Business-report filter tests.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\TestCase;
use PromoGuard\Reporting\BusinessReportFilter;

/** Covers the bounded UTC period and immediately preceding comparison period. */
final class BusinessReportFilterTest extends TestCase {
	/** The comparison period keeps the same duration and dimensions. */
	public function test_previous_period_preserves_dimensions_and_duration(): void {
		$gmt      = new DateTimeZone( 'UTC' );
		$filter   = new BusinessReportFilter(
			new DateTimeImmutable( '2026-08-01', $gmt ),
			new DateTimeImmutable( '2026-08-31', $gmt ),
			'GBP',
			14,
			27
		);
		$previous = $filter->previous();

		self::assertSame( '2026-07-02 00:00:00', $previous->database_start() );
		self::assertSame( '2026-08-01 00:00:00', $previous->database_end() );
		self::assertSame( 'GBP', $previous->currency );
		self::assertSame( 14, $previous->campaign_id );
		self::assertSame( 27, $previous->customer_id );
	}

	/** Invalid dimensions and oversized periods fail before querying data. */
	public function test_invalid_currency_and_oversized_period_are_rejected(): void {
		$gmt = new DateTimeZone( 'UTC' );
		foreach (
			array(
				array( '2026-01-01', '2026-02-01', 'gbp' ),
				array( '2025-01-01', '2026-02-01', 'GBP' ),
			) as $case
		) {
			try {
				new BusinessReportFilter( new DateTimeImmutable( $case[0], $gmt ), new DateTimeImmutable( $case[1], $gmt ), $case[2] );
				self::fail( 'Expected an invalid report filter.' );
			} catch ( DomainException $exception ) {
				self::assertNotSame( '', $exception->getMessage() );
			}
		}
	}
}
