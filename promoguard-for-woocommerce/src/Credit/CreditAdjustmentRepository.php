<?php
/**
 * Atomic administrative store-credit adjustments.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Credit;

use InvalidArgumentException;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Adds audited grants or withdrawals without rewriting ledger history. */
final class CreditAdjustmentRepository {
	// Plugin-owned SQL identifiers cannot be placeholders; all external values are prepared.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// Typed signatures and focused summaries document the bounded transaction API.
	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.FunctionCommentThrowTag.Missing
	public const ACTION_GRANT    = 'grant';
	public const ACTION_WITHDRAW = 'withdraw';

	/** Configure site-scoped credit tables. */
	public function __construct( private readonly TableNames $tables ) {}

	/** Build the repository for the active WordPress site. */
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/**
	 * Apply one positive grant or withdrawal using an idempotency reference.
	 *
	 * A withdrawal may never consume money already held by an order reservation.
	 */
	public function adjust(
		int $user_id,
		string $action,
		string $amount,
		string $currency,
		string $reference,
		string $description
	): CreditAdjustmentResult {
		try {
			$amount = CreditAmount::normalize( $amount );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic context is never rendered directly.
			throw new RuntimeException( 'Store-credit amount is invalid.', 0, $exception );
		}

		$action      = strtolower( trim( $action ) );
		$currency    = strtoupper( trim( $currency ) );
		$reference   = trim( $reference );
		$description = trim( $description );
		$this->validate( $user_id, $action, $amount, $currency, $reference, $description );

		global $wpdb;

		$accounts     = $this->tables->credit_accounts();
		$transactions = $this->tables->credit_transactions();
		$reservations = $this->tables->credit_reservations();
		$now          = current_time( 'mysql', true );

		// The account lock is shared with checkout reservations and refund restoration.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		try {
			$initialize = $wpdb->prepare(
				"INSERT INTO {$accounts} (wp_user_id, currency, balance, lock_version, created_at_gmt, updated_at_gmt)
				VALUES (%d, %s, 0, 0, %s, %s)
				ON DUPLICATE KEY UPDATE wp_user_id = VALUES(wp_user_id)",
				$user_id,
				$currency,
				$now,
				$now
			);
			if ( false === $wpdb->query( $initialize ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				throw new RuntimeException( 'Store-credit account could not be initialized.' );
			}

			$account_sql = $wpdb->prepare(
				"SELECT id, balance FROM {$accounts} WHERE wp_user_id = %d AND currency = %s LIMIT 1 FOR UPDATE",
				$user_id,
				$currency
			);
			$account     = $wpdb->get_row( $account_sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $account ) ) {
				throw new RuntimeException( 'Store-credit account could not be locked.' );
			}

			$existing_sql = $wpdb->prepare(
				"SELECT id FROM {$transactions} WHERE source = %s AND reference_key = %s LIMIT 1 FOR UPDATE",
				'admin_adjustment',
				$reference
			);
			$existing_id  = $wpdb->get_var( $existing_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			if ( null !== $existing_id ) {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				return new CreditAdjustmentResult(
					false,
					CreditAmount::normalize( (string) $account['balance'] ),
					(int) $existing_id
				);
			}

			$balance = CreditAmount::normalize( (string) $account['balance'] );
			if ( self::ACTION_WITHDRAW === $action ) {
				$reserved_sql = $wpdb->prepare(
					"SELECT COALESCE(SUM(amount), 0) FROM {$reservations} WHERE account_id = %d AND status = %s",
					(int) $account['id'],
					'reserved'
				);
				$reserved     = CreditAmount::normalize( (string) $wpdb->get_var( $reserved_sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				$available    = CreditAmount::subtract( $balance, CreditAmount::minimum( $reserved, $balance ) );
				if ( CreditAmount::compare( $amount, $available ) > 0 ) {
					throw new RuntimeException( 'The withdrawal exceeds the customer\'s available balance.' );
				}
				$new_balance   = CreditAmount::subtract( $balance, $amount );
				$ledger_amount = '-' . $amount;
			} else {
				$new_balance   = CreditAmount::add( $balance, $amount );
				$ledger_amount = $amount;
			}

			// wpdb::update() cannot express an increment, so use a prepared fixed-column statement.
			$update_sql = $wpdb->prepare(
				"UPDATE {$accounts} SET balance = %s, lock_version = lock_version + 1, updated_at_gmt = %s WHERE id = %d",
				$new_balance,
				$now,
				(int) $account['id']
			);
			if ( 1 !== $wpdb->query( $update_sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				throw new RuntimeException( 'Store-credit balance could not be updated.' );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Append-only ledger insert is inside the locked account transaction.
			$inserted = $wpdb->insert(
				$transactions,
				array(
					'uuid'           => wp_generate_uuid4(),
					'account_id'     => (int) $account['id'],
					'wp_user_id'     => $user_id,
					'type'           => 'admin_' . $action,
					'source'         => 'admin_adjustment',
					'reference_key'  => $reference,
					'amount'         => $ledger_amount,
					'balance_after'  => $new_balance,
					'currency'       => $currency,
					'description'    => $description,
					'created_at_gmt' => $now,
				),
				array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Store-credit ledger entry could not be created.' );
			}

			$transaction_id = (int) $wpdb->insert_id;
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			do_action( 'promoguard_analytics_changed' );

			return new CreditAdjustmentResult( true, $new_balance, $transaction_id );
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed repository messages are mapped by the REST boundary.
			throw new RuntimeException( $exception->getMessage(), 0, $exception );
		}
	}

	/** Validate bounded input before starting the transaction. */
	private function validate( int $user_id, string $action, string $amount, string $currency, string $reference, string $description ): void {
		if ( $user_id < 1 || ! CreditAmount::is_positive( $amount ) ) {
			throw new RuntimeException( 'A positive amount and valid customer are required.' );
		}
		if ( ! in_array( $action, array( self::ACTION_GRANT, self::ACTION_WITHDRAW ), true ) ) {
			throw new RuntimeException( 'Unsupported store-credit adjustment action.' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new RuntimeException( 'Store credit requires a three-letter currency code.' );
		}
		if ( '' === $reference || strlen( $reference ) > 191 || '' === $description || strlen( $description ) > 255 ) {
			throw new RuntimeException( 'A bounded reference and reason are required.' );
		}
	}
}
