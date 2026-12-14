<?php
/**
 * Validated business-report filters.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

use DateTimeImmutable;
use DomainException;

/** Carries one bounded, half-open GMT report period and optional dimensions. */
final class BusinessReportFilter {
	public const MAX_DAYS         = 366;
	private const SECONDS_PER_DAY = 86400;

	/**
	 * Create validated report filters.
	 *
	 * @param DateTimeImmutable $starts_at_gmt Inclusive period start.
	 * @param DateTimeImmutable $ends_at_gmt   Exclusive period end.
	 * @param string|null       $currency      Optional three-letter currency.
	 * @param int|null          $campaign_id   Optional PromoGuard campaign.
	 * @param int|null          $customer_id   Optional WordPress user ID.
	 * @throws DomainException When a dimension or date range is invalid.
	 */
	public function __construct(
		public readonly DateTimeImmutable $starts_at_gmt,
		public readonly DateTimeImmutable $ends_at_gmt,
		public readonly ?string $currency = null,
		public readonly ?int $campaign_id = null,
		public readonly ?int $customer_id = null
	) {
		if ( 0 !== $starts_at_gmt->getOffset() || 0 !== $ends_at_gmt->getOffset() ) {
			throw new DomainException( 'Report dates must use GMT.' );
		}
		if ( $ends_at_gmt <= $starts_at_gmt ) {
			throw new DomainException( 'The report end date must be later than its start date.' );
		}
		if ( $ends_at_gmt->getTimestamp() - $starts_at_gmt->getTimestamp() > self::MAX_DAYS * self::SECONDS_PER_DAY ) {
			throw new DomainException( 'Report date ranges cannot exceed 366 days.' );
		}
		if ( null !== $currency && 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new DomainException( 'Report currency must contain three uppercase letters.' );
		}
		if ( null !== $campaign_id && $campaign_id < 1 ) {
			throw new DomainException( 'Report campaign filters require a positive identifier.' );
		}
		if ( null !== $customer_id && $customer_id < 1 ) {
			throw new DomainException( 'Report customer filters require a positive identifier.' );
		}
	}

	/** Return the inclusive database timestamp. */
	public function database_start(): string {
		return $this->starts_at_gmt->format( 'Y-m-d H:i:s' );
	}

	/** Return the exclusive database timestamp. */
	public function database_end(): string {
		return $this->ends_at_gmt->format( 'Y-m-d H:i:s' );
	}

	/** Return the immediately preceding period with the same duration. */
	public function previous(): self {
		$seconds = $this->ends_at_gmt->getTimestamp() - $this->starts_at_gmt->getTimestamp();

		return new self(
			$this->starts_at_gmt->modify( '-' . $seconds . ' seconds' ),
			$this->starts_at_gmt,
			$this->currency,
			$this->campaign_id,
			$this->customer_id
		);
	}
}
