<?php
/**
 * Per-customer promotion access policy.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Customer;

/** Stores small customer access flags in WordPress user meta. */
final class CustomerPromotionPolicy {
	// Typed signatures and focused summaries document the small user-meta policy API.
	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.FunctionCommentThrowTag.Missing
	public const META_STORE_CREDIT_BLOCKED = '_promoguard_store_credit_blocked';
	public const META_CAMPAIGNS_BLOCKED    = '_promoguard_campaigns_blocked';
	public const META_BLOCK_REASON         = '_promoguard_promotion_block_reason';
	public const META_UPDATED_BY           = '_promoguard_promotion_updated_by';
	public const META_UPDATED_AT_GMT       = '_promoguard_promotion_updated_at_gmt';

	/** Whether a WordPress user may redeem store credit. */
	public function can_redeem_store_credit( int $user_id ): bool {
		return $user_id > 0 && ! $this->flag( $user_id, self::META_STORE_CREDIT_BLOCKED );
	}

	/** Whether a WordPress user may redeem PromoGuard campaign coupons. */
	public function can_redeem_campaigns( int $user_id ): bool {
		return $user_id > 0 && ! $this->flag( $user_id, self::META_CAMPAIGNS_BLOCKED );
	}

	/**
	 * Return the current administration-facing policy snapshot.
	 *
	 * @return array{store_credit_blocked:bool,campaigns_blocked:bool,reason:string,updated_by:int,updated_at_gmt:string}
	 */
	public function snapshot( int $user_id ): array {
		return array(
			'store_credit_blocked' => $this->flag( $user_id, self::META_STORE_CREDIT_BLOCKED ),
			'campaigns_blocked'    => $this->flag( $user_id, self::META_CAMPAIGNS_BLOCKED ),
			'reason'               => (string) get_user_meta( $user_id, self::META_BLOCK_REASON, true ),
			'updated_by'           => (int) get_user_meta( $user_id, self::META_UPDATED_BY, true ),
			'updated_at_gmt'       => (string) get_user_meta( $user_id, self::META_UPDATED_AT_GMT, true ),
		);
	}

	/**
	 * Persist both access flags as one coherent administrative change.
	 *
	 * @return array{store_credit_blocked:bool,campaigns_blocked:bool,reason:string,updated_by:int,updated_at_gmt:string}
	 */
	public function update(
		int $user_id,
		bool $store_credit_blocked,
		bool $campaigns_blocked,
		string $reason,
		int $actor_user_id
	): array {
		if ( $user_id < 1 || $actor_user_id < 1 ) {
			throw new \InvalidArgumentException( 'Customer promotion controls require valid users.' );
		}

		$reason = trim( $reason );
		if ( strlen( $reason ) > 255 ) {
			throw new \InvalidArgumentException( 'The control reason must not exceed 255 characters.' );
		}

		update_user_meta( $user_id, self::META_STORE_CREDIT_BLOCKED, $store_credit_blocked ? '1' : '0' );
		update_user_meta( $user_id, self::META_CAMPAIGNS_BLOCKED, $campaigns_blocked ? '1' : '0' );
		update_user_meta( $user_id, self::META_BLOCK_REASON, $reason );
		update_user_meta( $user_id, self::META_UPDATED_BY, $actor_user_id );
		update_user_meta( $user_id, self::META_UPDATED_AT_GMT, current_time( 'mysql', true ) );

		return $this->snapshot( $user_id );
	}

	/** Read one strict boolean user-meta flag. */
	private function flag( int $user_id, string $key ): bool {
		return '1' === (string) get_user_meta( $user_id, $key, true );
	}
}
