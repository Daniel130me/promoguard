<?php
/**
 * Immutable spend-reward rule version.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use InvalidArgumentException;
use PromoGuard\Credit\CreditAmount;

/** Represents one historical or currently active spend-reward rule. */
final class SpendRewardRule {
	// Immutable typed properties document the complete versioned rule contract.
	// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.FunctionCommentThrowTag, Generic.Commenting.DocComment.MissingShort
	public const MODE_CUMULATIVE   = 'cumulative';
	public const MODE_SINGLE_ORDER = 'single_order';
	public const CYCLE_ONE_TIME    = 'one_time';
	public const CYCLE_REPEATING   = 'repeating';
	public const STATUS_ACTIVE     = 'active';
	public const STATUS_CLOSED     = 'closed';
	public const STATUS_DISABLED   = 'disabled';

	/**
	 * Capture a validated immutable version.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly int $version,
		public readonly string $status,
		public readonly string $mode,
		public readonly string $cycle,
		public readonly string $threshold,
		public readonly string $reward,
		public readonly string $currency,
		public readonly string $reason,
		public readonly int $created_by,
		public readonly string $starts_at_gmt,
		public readonly ?string $ends_at_gmt
	) {
		if ( $id < 1 || $version < 1 || $created_by < 1 || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid ) ) {
			throw new InvalidArgumentException( 'Spend-reward rule identity is invalid.' );
		}
		if ( ! in_array( $status, array( self::STATUS_ACTIVE, self::STATUS_CLOSED, self::STATUS_DISABLED ), true ) ) {
			throw new InvalidArgumentException( 'Spend-reward rule status is invalid.' );
		}
		self::validate_configuration( $mode, $cycle, $threshold, $reward, $currency, $reason );
	}

	/** Validate mutable input before it becomes an immutable version. */
	public static function validate_configuration(
		string $mode,
		string $cycle,
		string $threshold,
		string $reward,
		string $currency,
		string $reason
	): void {
		if ( ! in_array( $mode, array( self::MODE_CUMULATIVE, self::MODE_SINGLE_ORDER ), true ) ) {
			throw new InvalidArgumentException( 'Spend-reward qualification mode is invalid.' );
		}
		if ( ! in_array( $cycle, array( self::CYCLE_ONE_TIME, self::CYCLE_REPEATING ), true ) ) {
			throw new InvalidArgumentException( 'Spend-reward cycle is invalid.' );
		}
		if ( ! CreditAmount::is_positive( $threshold ) || ! CreditAmount::is_positive( $reward ) ) {
			throw new InvalidArgumentException( 'Spend-reward threshold and reward must be greater than zero.' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new InvalidArgumentException( 'Spend-reward currency must be a three-letter code.' );
		}
		if ( '' === trim( $reason ) || strlen( trim( $reason ) ) > 255 ) {
			throw new InvalidArgumentException( 'A spend-reward change reason is required and must not exceed 255 characters.' );
		}
	}

	/** @return array<string,mixed> Administration settings representation. */
	public function to_settings(): array {
		return array(
			'enabled'            => self::STATUS_ACTIVE === $this->status,
			'minimum_spend'      => CreditAmount::normalize( $this->threshold ),
			'reward_amount'      => CreditAmount::normalize( $this->reward ),
			'qualification_mode' => $this->mode,
			'reward_cycle'       => $this->cycle,
			'currency'           => $this->currency,
			'rule_id'            => $this->uuid,
			'version'            => $this->version,
			'activated_at_gmt'   => $this->starts_at_gmt,
		);
	}
}
