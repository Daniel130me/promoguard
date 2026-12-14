<?php
/**
 * Affiliate account and ledger persistence.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use InvalidArgumentException;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Serializes currency balances and records every movement as an immutable event. */
final class LedgerRepository {
	private const BUCKETS = array( 'pending', 'available', 'reserved', 'settled_bank', 'converted_credit' );

	public function __construct( private readonly TableNames $tables ) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/** Apply one idempotent event in its own transaction. */
	/**
	 * Apply one idempotent ledger event in its own transaction.
	 *
	 * @param array<string, string> $deltas Balance bucket changes.
	 * @return array<string, mixed>
	 */
	public function apply( int $affiliate_id, string $currency, string $type, string $source, string $reference, array $deltas, string $description = '' ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit transaction protects financial projections.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$account = $this->lock_account( $affiliate_id, $currency );
			$result  = $this->apply_locked( $account, $type, $source, $reference, $deltas, $description );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit transaction commit.
			$wpdb->query( 'COMMIT' );
			do_action( 'promoguard_affiliate_changed' );
			return $result;
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit transaction rollback.
			$wpdb->query( 'ROLLBACK' );
			throw new RuntimeException( 'Affiliate account update failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
		}
	}

	/** Create and lock one affiliate/currency projection inside the caller's transaction. */
	/** @return array<string, mixed> */
	public function lock_account( int $affiliate_id, string $currency ): array {
		if ( $affiliate_id < 1 ) {
			throw new InvalidArgumentException( 'A valid affiliate is required.' );
		}
		$currency = self::currency( $currency );
		global $wpdb;
		$table = $this->tables->affiliate_accounts();
		$now   = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table identifier; values are prepared.
		$insert = $wpdb->prepare(
			"INSERT INTO {$table} (affiliate_id,currency,created_at_gmt,updated_at_gmt) VALUES (%d,%s,%s,%s)
			ON DUPLICATE KEY UPDATE affiliate_id=VALUES(affiliate_id)",
			$affiliate_id,
			$currency,
			$now,
			$now
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomic account initialization.
		if ( false === $wpdb->query( $insert ) ) {
			throw new RuntimeException( 'Affiliate account could not be initialized.' );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table identifier; indexed values are prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE affiliate_id=%d AND currency=%s LIMIT 1 FOR UPDATE", $affiliate_id, $currency );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Required unique-key row lock.
		$account = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! is_array( $account ) ) {
			throw new RuntimeException( 'Affiliate account could not be locked.' );
		}
		return $account;
	}

	/** Apply one event to an already locked account. */
	/**
	 * Apply an event to an account already locked by the caller.
	 *
	 * @param array<string, mixed>  $account Locked account row.
	 * @param array<string, string> $deltas  Balance bucket changes.
	 * @return array<string, mixed>
	 */
	public function apply_locked( array $account, string $type, string $source, string $reference, array $deltas, string $description = '' ): array {
		$this->validate_event( $type, $source, $reference, $description );
		global $wpdb;
		$ledger = $this->tables->affiliate_ledger();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table identifier; unique values are prepared.
		$existing_sql = $wpdb->prepare( "SELECT * FROM {$ledger} WHERE source=%s AND reference_key=%s LIMIT 1 FOR UPDATE", $source, $reference );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Idempotency lookup must observe committed state.
		$existing = $wpdb->get_row( $existing_sql, ARRAY_A );
		if ( is_array( $existing ) ) {
			return array(
				'created'   => false,
				'account'   => $this->account_from_ledger( $account, $existing ),
				'ledger_id' => (int) $existing['id'],
			);
		}

		$normalized = array();
		$after      = array();
		foreach ( self::BUCKETS as $bucket ) {
			$normalized[ $bucket ] = Money::normalize( (string) ( $deltas[ $bucket ] ?? '0' ) );
			$after[ $bucket ]      = Money::add( (string) $account[ $bucket . '_amount' ], $normalized[ $bucket ] );
		}
		if ( Money::compare( $after['pending'], '0' ) < 0 || Money::compare( $after['reserved'], '0' ) < 0 ) {
			throw new RuntimeException( 'Affiliate pending and reserved balances cannot become negative.' );
		}

		$accounts = $this->tables->affiliate_accounts();
		$now      = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked primary-key projection update.
		$updated = $wpdb->update(
			$accounts,
			array(
				'pending_amount'          => $after['pending'],
				'available_amount'        => $after['available'],
				'reserved_amount'         => $after['reserved'],
				'settled_bank_amount'     => $after['settled_bank'],
				'converted_credit_amount' => $after['converted_credit'],
				'lock_version'            => (int) $account['lock_version'] + 1,
				'updated_at_gmt'          => $now,
			),
			array( 'id' => (int) $account['id'] ),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
		if ( 1 !== $updated ) {
			throw new RuntimeException( 'Affiliate account projection could not be updated.' );
		}

		$row = array(
			'uuid'                   => wp_generate_uuid4(),
			'account_id'             => (int) $account['id'],
			'affiliate_id'           => (int) $account['affiliate_id'],
			'currency'               => (string) $account['currency'],
			'type'                   => $type,
			'source'                 => $source,
			'reference_key'          => $reference,
			'pending_delta'          => $normalized['pending'],
			'available_delta'        => $normalized['available'],
			'reserved_delta'         => $normalized['reserved'],
			'settled_bank_delta'     => $normalized['settled_bank'],
			'converted_credit_delta' => $normalized['converted_credit'],
			'pending_after'          => $after['pending'],
			'available_after'        => $after['available'],
			'reserved_after'         => $after['reserved'],
			'settled_bank_after'     => $after['settled_bank'],
			'converted_credit_after' => $after['converted_credit'],
			'description'            => '' === $description ? null : $description,
			'created_at_gmt'         => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only event in the account transaction.
		if ( false === $wpdb->insert( $ledger, $row ) ) {
			throw new RuntimeException( 'Affiliate ledger event could not be created.' );
		}
		$projected               = array_combine( array_map( static fn ( string $bucket ): string => $bucket . '_amount', self::BUCKETS ), array_values( $after ) );
		$account                 = array_merge( $account, $projected );
		$account['lock_version'] = (int) $account['lock_version'] + 1;
		return array(
			'created'   => true,
			'account'   => $account,
			'ledger_id' => (int) $wpdb->insert_id,
		);
	}

	/** Return currency projections for one affiliate. */
	/** @return array<int, mixed> */
	public function accounts( int $affiliate_id ): array {
		global $wpdb;
		$table = $this->tables->affiliate_accounts();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table identifier; indexed value is prepared.
		$sql = $wpdb->prepare( "SELECT currency,pending_amount,available_amount,reserved_amount,settled_bank_amount,converted_credit_amount FROM {$table} WHERE affiliate_id=%d ORDER BY currency ASC", $affiliate_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded by currencies used by one affiliate.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function currency( string $currency ): string {
		$currency = strtoupper( trim( $currency ) );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new InvalidArgumentException( 'A three-letter currency code is required.' );
		}
		return $currency;
	}

	private function validate_event( string $type, string $source, string $reference, string $description ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,39}$/', $type ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{1,63}$/', $source ) ) {
			throw new InvalidArgumentException( 'Affiliate ledger type or source is invalid.' );
		}
		if ( '' === $reference || strlen( $reference ) > 191 || strlen( $description ) > 255 ) {
			throw new InvalidArgumentException( 'Affiliate ledger reference or description is invalid.' );
		}
	}

	/**
	 * Project the resulting balance row from a persisted ledger event.
	 *
	 * @param array<string, mixed> $account Account row.
	 * @param array<string, mixed> $event   Ledger row.
	 * @return array<string, mixed>
	 */
	private function account_from_ledger( array $account, array $event ): array {
		foreach ( self::BUCKETS as $bucket ) {
			$account[ $bucket . '_amount' ] = (string) $event[ $bucket . '_after' ];
		}
		return $account;
	}
}
