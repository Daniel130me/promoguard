<?php
/**
 * Administrative store-credit adjustment result.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Credit;

/** Describes an idempotent administrative balance adjustment. */
final class CreditAdjustmentResult {
	/**
	 * Create an immutable adjustment result.
	 *
	 * @param bool   $created        Whether this request created the ledger entry.
	 * @param string $balance        Exact balance after the adjustment.
	 * @param int    $transaction_id Persisted ledger transaction ID.
	 */
	public function __construct(
		public readonly bool $created,
		public readonly string $balance,
		public readonly int $transaction_id
	) {}
}
