<?php
/**
 * Affiliate withdrawal reservation and settlement.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Credit\CreditRepository;
use PromoGuard\Customer\CustomerPromotionPolicy;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Coordinates manual bank settlement and atomic same-currency credit conversion. */
final class WithdrawalService {
	private const OPEN_STATUSES = array( 'requested', 'approved' );

	public function __construct(
		private readonly TableNames $tables,
		private readonly LedgerRepository $ledger,
		private readonly AffiliateRepository $affiliates,
		private readonly BankAccountRepository $banks,
		private readonly BankEncryption $encryption,
		private readonly CreditRepository $credit,
		private readonly CustomerPromotionPolicy $customer_policy
	) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress(), LedgerRepository::from_wordpress(), AffiliateRepository::from_wordpress(), BankAccountRepository::from_wordpress(), new BankEncryption(), CreditRepository::from_wordpress(), new CustomerPromotionPolicy() );
	}

	/** Reserve one partial withdrawal for the signed-in affiliate. */
	/** @return array<string, mixed> */
	public function request( int $user_id, string $method, string $amount, string $currency ): array {
		$affiliate = $this->affiliates->by_user( $user_id );
		if ( ! $affiliate || 'approved' !== $affiliate['status'] || ! Settings::enabled() ) {
			throw new RuntimeException( 'An approved active affiliate account is required.' ); }
		if ( ! in_array( $method, array( 'bank', 'store_credit' ), true ) ) {
			throw new RuntimeException( 'Withdrawal method is invalid.' ); }
		$settings = Settings::current();
		if ( ( 'bank' === $method && ! $settings['withdrawals']['bank_enabled'] ) || ( 'store_credit' === $method && ! $settings['withdrawals']['store_credit_enabled'] ) ) {
			throw new RuntimeException( 'This withdrawal method is disabled.' ); }
		$amount   = Money::normalize( $amount );
		$currency = LedgerRepository::currency( $currency );
		$minimum  = Settings::withdrawal_minimum( $method, $currency );
		if ( null === $minimum ) {
			throw new RuntimeException( 'Withdrawals are not configured for this currency.' ); }
		if ( Money::compare( $amount, $minimum ) < 0 ) {
			throw new RuntimeException( 'The requested amount is below the configured minimum.' ); }
		if ( 'store_credit' === $method && ! $this->customer_policy->can_redeem_store_credit( $user_id ) ) {
			throw new RuntimeException( 'Store-credit conversion is unavailable while redemption is suspended.' ); }

		$uuid   = wp_generate_uuid4();
		$bank   = null;
		$sealed = null;
		if ( 'bank' === $method ) {
			$bank   = $this->banks->decrypted( (int) $affiliate['id'] );
			$sealed = $this->encryption->encrypt( $bank, $this->bank_context( $uuid ) );
		}

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account = $this->ledger->lock_account( (int) $affiliate['id'], $currency );
			if ( ! empty( $account['open_withdrawal_id'] ) ) {
				throw new RuntimeException( 'Finish the existing withdrawal for this currency before requesting another.' ); }
			if ( Money::compare( (string) $account['available_amount'], $amount ) < 0 ) {
				throw new RuntimeException( 'The requested amount exceeds available earnings.' ); }
			$now  = current_time( 'mysql', true );
			$data = array(
				'uuid'             => $uuid,
				'account_id'       => (int) $account['id'],
				'affiliate_id'     => (int) $affiliate['id'],
				'method'           => $method,
				'amount'           => $amount,
				'currency'         => $currency,
				'status'           => 'requested',
				'requested_at_gmt' => $now,
				'updated_at_gmt'   => $now,
			);
			if ( $sealed && $bank ) {
				$data += array(
					'bank_cipher_version' => $sealed['version'],
					'bank_nonce'          => $sealed['nonce'],
					'bank_ciphertext'     => $sealed['ciphertext'],
					'bank_country'        => $bank['country'],
					'bank_label'          => $bank['bank_name'],
					'bank_last_four'      => $this->last_four( $bank['account_identifier'] ),
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Withdrawal insert inside locked account transaction.
			if ( false === $wpdb->insert( $this->tables->affiliate_withdrawals(), $data ) ) {
				throw new RuntimeException( 'Withdrawal request could not be created.' ); }
			$withdrawal_id = (int) $wpdb->insert_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked account open-slot update.
			if ( 1 !== $wpdb->update( $this->tables->affiliate_accounts(), array( 'open_withdrawal_id' => $withdrawal_id ), array( 'id' => (int) $account['id'] ) ) ) {
				throw new RuntimeException( 'Withdrawal reservation could not be linked.' ); }
			$this->ledger->apply_locked(
				$account,
				'withdrawal_reserved',
				'affiliate_withdrawal',
				'withdrawal:' . $uuid . ':reserve',
				array(
					'available' => Money::negate( $amount ),
					'reserved'  => $amount,
				),
				__( 'Affiliate withdrawal reserved.', 'promoguard-for-woocommerce' )
			);
			$this->affiliates->event(
				(int) $affiliate['id'],
				$user_id,
				'withdrawal',
				$withdrawal_id,
				'withdrawal_requested',
				'withdrawal-request:' . $uuid,
				'',
				array(
					'method'   => $method,
					'currency' => $currency,
					'amount'   => $amount,
				)
			);
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			do_action( 'promoguard_affiliate_changed' );
			return $this->by_uuid( $uuid ) ?? array();
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
	}

	/** Affiliate cancellation before administrator approval. */
	/** @return array<string, mixed> */
	public function cancel( int $user_id, string $uuid, int $version ): array {
		$affiliate = $this->affiliates->by_user( $user_id );
		if ( ! $affiliate ) {
			throw new RuntimeException( 'Affiliate account was not found.' ); }
		return $this->release( $uuid, $version, 'cancelled', __( 'Cancelled by affiliate.', 'promoguard-for-woocommerce' ), $user_id, (int) $affiliate['id'], array( 'requested' ) );
	}

	/** Approve a bank request or complete a store-credit conversion. */
	/** @return array<string, mixed> */
	public function approve( string $uuid, int $version, int $actor_id ): array {
		$initial = $this->by_uuid( $uuid );
		if ( ! $initial ) {
			throw new RuntimeException( 'Withdrawal request was not found.' ); }
		if ( 'store_credit' === $initial['method'] ) {
			return $this->convert_to_credit( $initial, $version, $actor_id ); }
		return $this->transition_bank( $initial, $version, 'approve', '', $actor_id );
	}

	/** Reject an unfinished request and release its reservation. */
	/** @return array<string, mixed> */
	public function reject( string $uuid, int $version, string $reason, int $actor_id ): array {
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( '' === $reason ) {
			throw new RuntimeException( 'A rejection reason is required.' ); }
		return $this->release( $uuid, $version, 'rejected', $reason, $actor_id, null, self::OPEN_STATUSES );
	}

	/** Complete an administrator-confirmed external bank transfer. */
	/** @return array<string, mixed> */
	public function complete_bank( string $uuid, int $version, string $bank_reference, int $actor_id ): array {
		$bank_reference = mb_substr( sanitize_text_field( $bank_reference ), 0, 191 );
		if ( '' === $bank_reference ) {
			throw new RuntimeException( 'A bank transfer reference is required.' ); }
		$initial = $this->by_uuid( $uuid );
		if ( ! $initial || 'bank' !== $initial['method'] ) {
			throw new RuntimeException( 'Bank withdrawal was not found.' ); }
		// Fail closed before changing money when salts, context, or ciphertext changed.
		$this->bank_destination( $uuid );
		return $this->transition_bank( $initial, $version, 'complete', $bank_reference, $actor_id );
	}

	/** Decrypt one request snapshot for an authorized administrator. */
	/** @return array<string, string> */
	public function bank_destination( string $uuid ): array {
		$row = $this->by_uuid( $uuid );
		if ( ! $row || 'bank' !== $row['method'] || empty( $row['bank_ciphertext'] ) ) {
			throw new RuntimeException( 'Bank destination is no longer available.' ); }
		return $this->encryption->decrypt( (int) $row['bank_cipher_version'], (string) $row['bank_nonce'], (string) $row['bank_ciphertext'], $this->bank_context( $uuid ) );
	}

	/** @return array<string, mixed>|null */
	public function by_uuid( string $uuid, bool $lock = false ): ?array {
		if ( ! wp_is_uuid( $uuid ) ) {
			return null; }
		global $wpdb;
		$tail = $lock ? ' FOR UPDATE' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table and fixed lock clause; UUID is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$this->tables->affiliate_withdrawals()} WHERE uuid=%s LIMIT 1{$tail}", $uuid );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Unique withdrawal lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Convert an approved request to store credit atomically.
	 *
	 * @param array<string, mixed> $initial Initial withdrawal row.
	 * @return array<string, mixed>
	 */
	private function convert_to_credit( array $initial, int $version, int $actor_id ): array {
		$affiliate = $this->affiliates->by_id( (int) $initial['affiliate_id'] );
		if ( ! $affiliate || 'approved' !== $affiliate['status'] || empty( $affiliate['wp_user_id'] ) || ! $this->customer_policy->can_redeem_store_credit( (int) $affiliate['wp_user_id'] ) ) {
			throw new RuntimeException( 'Store-credit conversion is unavailable for this affiliate.' ); }
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account = $this->ledger->lock_account( (int) $initial['affiliate_id'], (string) $initial['currency'] );
			$row     = $this->by_uuid( (string) $initial['uuid'], true );
			if ( ! $row || (int) $row['version'] !== $version || 'requested' !== $row['status'] || 'store_credit' !== $row['method'] || (int) $account['open_withdrawal_id'] !== (int) $row['id'] ) {
				throw new RuntimeException( 'This withdrawal changed. Refresh and try again.' ); }
			$credit = $this->credit->grant_in_transaction( (int) $affiliate['wp_user_id'], (string) $row['amount'], (string) $row['currency'], 'affiliate_conversion', 'affiliate_withdrawal', (string) $row['uuid'], __( 'Affiliate earnings converted to store credit.', 'promoguard-for-woocommerce' ) );
			$this->ledger->apply_locked(
				$account,
				'withdrawal_converted_credit',
				'affiliate_withdrawal',
				'withdrawal:' . $row['uuid'] . ':complete',
				array(
					'reserved'         => Money::negate( (string) $row['amount'] ),
					'converted_credit' => (string) $row['amount'],
				),
				__( 'Affiliate withdrawal converted to store credit.', 'promoguard-for-woocommerce' )
			);
			$now = current_time( 'mysql', true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked withdrawal completion.
			$updated = $wpdb->update(
				$this->tables->affiliate_withdrawals(),
				array(
					'status'                => 'completed',
					'version'               => $version + 1,
					'approved_at_gmt'       => $now,
					'completed_at_gmt'      => $now,
					'closed_at_gmt'         => $now,
					'actor_user_id'         => $actor_id,
					'credit_transaction_id' => $credit->transaction_id,
					'updated_at_gmt'        => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Store-credit withdrawal could not be completed.' );
			}
			$this->clear_open_slot( (int) $account['id'], (int) $row['id'] );
			$this->affiliates->event(
				(int) $row['affiliate_id'],
				$actor_id,
				'withdrawal',
				(int) $row['id'],
				'withdrawal_completed',
				'withdrawal-complete:' . $row['uuid'],
				'',
				array(
					'method'                => 'store_credit',
					'amount'                => $row['amount'],
					'currency'              => $row['currency'],
					'credit_transaction_id' => $credit->transaction_id,
				)
			);
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			do_action( 'promoguard_analytics_changed' );
			do_action( 'promoguard_affiliate_changed' );
			return $this->by_uuid( (string) $row['uuid'] ) ?? array();
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
	}

	/**
	 * Move a bank request through approval or completion.
	 *
	 * @param array<string, mixed> $initial Initial withdrawal row.
	 * @return array<string, mixed>
	 */
	private function transition_bank( array $initial, int $version, string $action, string $reference, int $actor_id ): array {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account  = $this->ledger->lock_account( (int) $initial['affiliate_id'], (string) $initial['currency'] );
			$row      = $this->by_uuid( (string) $initial['uuid'], true );
			$expected = 'approve' === $action ? 'requested' : 'approved';
			if ( ! $row || (int) $row['version'] !== $version || $expected !== $row['status'] || 'bank' !== $row['method'] || (int) $account['open_withdrawal_id'] !== (int) $row['id'] ) {
				throw new RuntimeException( 'This withdrawal changed. Refresh and try again.' ); }
			$now  = current_time( 'mysql', true );
			$data = array(
				'status'         => 'approve' === $action ? 'approved' : 'completed',
				'version'        => $version + 1,
				'actor_user_id'  => $actor_id,
				'updated_at_gmt' => $now,
			);
			if ( 'approve' === $action ) {
				$data['approved_at_gmt'] = $now; } else {
				$this->ledger->apply_locked(
					$account,
					'withdrawal_settled_bank',
					'affiliate_withdrawal',
					'withdrawal:' . $row['uuid'] . ':complete',
					array(
						'reserved'     => Money::negate( (string) $row['amount'] ),
						'settled_bank' => (string) $row['amount'],
					),
					__( 'Affiliate bank withdrawal settled.', 'promoguard-for-woocommerce' )
				);
				$data += array(
					'completed_at_gmt' => $now,
					'closed_at_gmt'    => $now,
					'bank_reference'   => $reference,
				);
				$this->clear_open_slot( (int) $account['id'], (int) $row['id'] );
				}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked bank withdrawal transition.
				if ( 1 !== $wpdb->update( $this->tables->affiliate_withdrawals(), $data, array( 'id' => (int) $row['id'] ) ) ) {
					throw new RuntimeException( 'Bank withdrawal could not be updated.' ); }
				$this->affiliates->event(
					(int) $row['affiliate_id'],
					$actor_id,
					'withdrawal',
					(int) $row['id'],
					'withdrawal_' . ( 'approve' === $action ? 'approved' : 'completed' ),
					'withdrawal-' . $action . ':' . $row['uuid'] . ':' . $version,
					'',
					array(
						'method'   => 'bank',
						'amount'   => $row['amount'],
						'currency' => $row['currency'],
					)
				);
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				do_action( 'promoguard_affiliate_changed' );
				return $this->by_uuid( (string) $row['uuid'] ) ?? array();
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
	}

	/**
	 * Release reserved funds when a request is cancelled or rejected.
	 *
	 * @param list<string> $allowed_statuses Valid source states.
	 * @return array<string, mixed>
	 */
	private function release( string $uuid, int $version, string $status, string $reason, int $actor_id, ?int $expected_affiliate, array $allowed_statuses ): array {
		$initial = $this->by_uuid( $uuid );
		if ( ! $initial || ( null !== $expected_affiliate && (int) $initial['affiliate_id'] !== $expected_affiliate ) ) {
			throw new RuntimeException( 'Withdrawal request was not found.' ); }
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account = $this->ledger->lock_account( (int) $initial['affiliate_id'], (string) $initial['currency'] );
			$row     = $this->by_uuid( $uuid, true );
			if ( ! $row || (int) $row['version'] !== $version || ! in_array( $row['status'], $allowed_statuses, true ) || (int) $account['open_withdrawal_id'] !== (int) $row['id'] ) {
				throw new RuntimeException( 'This withdrawal changed. Refresh and try again.' ); }
			$this->ledger->apply_locked(
				$account,
				'withdrawal_released',
				'affiliate_withdrawal',
				'withdrawal:' . $row['uuid'] . ':' . $status,
				array(
					'available' => (string) $row['amount'],
					'reserved'  => Money::negate( (string) $row['amount'] ),
				),
				__( 'Affiliate withdrawal reservation released.', 'promoguard-for-woocommerce' )
			);
			$now = current_time( 'mysql', true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked withdrawal closure.
			$updated = $wpdb->update(
				$this->tables->affiliate_withdrawals(),
				array(
					'status'         => $status,
					'version'        => $version + 1,
					'closed_at_gmt'  => $now,
					'actor_user_id'  => $actor_id,
					'reason'         => $reason,
					'updated_at_gmt' => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Withdrawal reservation could not be released.' );
			}
			$this->clear_open_slot( (int) $account['id'], (int) $row['id'] );
			$this->affiliates->event(
				(int) $row['affiliate_id'],
				$actor_id,
				'withdrawal',
				(int) $row['id'],
				'withdrawal_' . $status,
				'withdrawal-' . $status . ':' . $row['uuid'],
				$reason,
				array(
					'method'   => $row['method'],
					'amount'   => $row['amount'],
					'currency' => $row['currency'],
				)
			);
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			do_action( 'promoguard_affiliate_changed' );
			return $this->by_uuid( $uuid ) ?? array();
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
	}

	private function clear_open_slot( int $account_id, int $withdrawal_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-clear prevents a stale callback from clearing a newer request.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET open_withdrawal_id=NULL WHERE id=%d AND open_withdrawal_id=%d', $this->tables->affiliate_accounts(), $account_id, $withdrawal_id ) );
		if ( 1 !== $updated ) {
			throw new RuntimeException( 'Affiliate withdrawal reservation could not be cleared.' );
		}
	}

	private function bank_context( string $uuid ): string {
		return 'promoguard-withdrawal:' . $uuid; }
	private function last_four( string $identifier ): string {
		$compact = preg_replace( '/[^\pL\pN]/u', '', $identifier ) ?? '';
		return mb_substr( $compact, -4 );
	}
}
