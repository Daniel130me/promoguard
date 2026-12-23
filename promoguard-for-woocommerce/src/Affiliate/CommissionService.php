<?php
/**
 * Affiliate commission lifecycle and refund reconciliation.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\Options;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;
use WC_Order;

/** Creates, releases, reviews, and adjusts commissions idempotently. */
final class CommissionService {
	public const RELEASE_ACTION     = 'promoguard_release_affiliate_commission';
	public const ACTION_GROUP       = 'promoguard-affiliate';
	private const TERMINAL_STATUSES = array( 'cancelled', 'failed', 'refunded' );

	public function __construct(
		private readonly TableNames $tables,
		private readonly LedgerRepository $ledger,
		private readonly AffiliateRepository $affiliates
	) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress(), LedgerRepository::from_wordpress(), AffiliateRepository::from_wordpress() );
	}

	/** Reconcile one order from its immutable checkout snapshot. */
	public function sync( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return; }
		$snapshot = $order->get_meta( CommissionCalculator::ORDER_META, true );
		if ( ! is_array( $snapshot ) || empty( $snapshot['affiliate_id'] ) || empty( $snapshot['currency'] ) ) {
			return; }
		$affiliate = $this->affiliates->by_id( (int) $snapshot['affiliate_id'] );
		if ( ! $affiliate ) {
			return; }
		$currency = LedgerRepository::currency( (string) $snapshot['currency'] );

		$became_available = false;
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account    = $this->ledger->lock_account( (int) $affiliate['id'], $currency );
			$commission = $this->commission_by_order( $order_id, true );
			$qualifies  = in_array( $order->get_status(), (array) ( $snapshot['qualifying_statuses'] ?? array() ), true );
			$terminal   = in_array( $order->get_status(), self::TERMINAL_STATUSES, true );
			$target     = $this->current_amount( $order, $snapshot );

			if ( ! $commission && ! $qualifies && ! $terminal ) {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				return;
			}
			if ( ! $commission ) {
				$commission = $this->create_commission( $order, $snapshot, $target );
				if ( 'rejected' !== $commission['status'] && Money::compare( $target, '0' ) > 0 ) {
					$claim_ok = $this->claim_purchase( $commission, $snapshot );
					if ( ! $claim_ok ) {
						$this->update_commission(
							(int) $commission['id'],
							array(
								'current_amount' => '0',
								'status'         => 'rejected',
								'version'        => (int) $commission['version'] + 1,
							)
						);
						$commission['current_amount'] = '0';
						$commission['status']         = 'rejected';
					} else {
						// Keep the returned balances: a same-request release must see this pending amount.
						$account = $this->ledger->apply_locked( $account, 'commission_created', 'affiliate_commission', 'commission:' . $commission['uuid'] . ':create', array( 'pending' => $target ), __( 'Affiliate commission created.', 'promoguard-for-woocommerce' ) )['account'];
					}
				}
			}

			if ( $terminal ) {
				$account    = $this->reject_or_refund( $commission, $account, 'refunded' === $order->get_status() ? 'refunded' : 'rejected' );
				$commission = $this->commission_by_order( $order_id, true ) ?? $commission;
			} elseif ( $qualifies ) {
				if ( in_array( $commission['status'], array( 'rejected', 'refunded' ), true ) && Money::compare( $target, '0' ) > 0 ) {
					if ( $this->claim_purchase( $commission, $snapshot ) ) {
						$result  = $this->ledger->apply_locked( $account, 'commission_reinstated', 'affiliate_commission', 'commission:' . $commission['uuid'] . ':reinstate:' . ( (int) $commission['version'] + 1 ), array( 'pending' => $target ), __( 'Affiliate commission reinstated after an eligible status change.', 'promoguard-for-woocommerce' ) );
						$account = $result['account'];
						$this->update_commission(
							(int) $commission['id'],
							array(
								'current_amount' => $target,
								'status'         => 'pending',
								'version'        => (int) $commission['version'] + 1,
							)
						);
						$commission = $this->commission_by_order( $order_id, true ) ?? $commission;
					}
				} else {
					$account    = $this->adjust_amount( $commission, $account, $target );
					$commission = $this->commission_by_order( $order_id, true ) ?? $commission;
				}
				if ( 'pending' === $commission['status'] && $order->has_status( 'completed' ) ) {
					$account          = $this->maybe_release_locked( $order, $snapshot, $commission, $account );
					$updated          = $this->commission_by_order( $order_id, true );
					$became_available = is_array( $updated ) && 'available' === $updated['status'];
				}
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $became_available ) {
				do_action( 'promoguard_affiliate_commission_available', (int) $commission['id'], (int) $commission['affiliate_id'] );
			}
			do_action( 'promoguard_affiliate_changed' );
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw new RuntimeException( 'Affiliate commission reconciliation failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
		}
	}

	/** Confirm or reject a pending commission using optimistic versioning. */
	/** @return array<string, mixed> */
	public function review( string $uuid, string $decision, int $version, string $reason, int $actor_id ): array {
		if ( ! in_array( $decision, array( 'confirmed', 'rejected' ), true ) || $version < 1 || $actor_id < 1 ) {
			throw new RuntimeException( 'Commission review input is invalid.' ); }
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( 'rejected' === $decision && '' === $reason ) {
			throw new RuntimeException( 'A rejection reason is required.' ); }
		$initial = $this->commission_by_uuid( $uuid, false );
		if ( ! $initial ) {
			throw new RuntimeException( 'Commission was not found.' ); }
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$account    = $this->ledger->lock_account( (int) $initial['affiliate_id'], (string) $initial['currency'] );
			$commission = $this->commission_by_uuid( $uuid, true );
			if ( ! $commission || (int) $commission['version'] !== $version || 'pending' !== $commission['status'] ) {
				throw new RuntimeException( 'This commission changed. Refresh the list and try again.' ); }
			if ( 'rejected' === $decision ) {
				$result = $this->ledger->apply_locked( $account, 'commission_rejected', 'affiliate_commission_review', 'commission:' . $uuid . ':review:' . $version, array( 'pending' => Money::negate( (string) $commission['current_amount'] ) ), __( 'Pending affiliate commission rejected.', 'promoguard-for-woocommerce' ) );
				unset( $result );
				$this->release_purchase_claim( (int) $commission['id'] );
			}
			$this->update_commission(
				(int) $commission['id'],
				array(
					'current_amount'  => 'rejected' === $decision ? '0' : $commission['current_amount'],
					'status'          => 'rejected' === $decision ? 'rejected' : 'pending',
					'review_status'   => $decision,
					'reviewed_by'     => $actor_id,
					'reviewed_at_gmt' => current_time( 'mysql', true ),
					'version'         => $version + 1,
				)
			);
			$this->affiliates->event( (int) $commission['affiliate_id'], $actor_id, 'commission', (int) $commission['id'], 'commission_' . $decision, 'commission-review:' . $uuid . ':' . $version, $reason );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
		if ( 'confirmed' === $decision ) {
			$this->sync( (int) $initial['order_id'] ); }
		return $this->commission_by_uuid( $uuid, false ) ?? array();
	}

	/**
	 * Persist a commission and its immutable line snapshots.
	 *
	 * @param array<string, mixed> $snapshot Order snapshot.
	 * @return array<string, mixed>
	 */
	private function create_commission( WC_Order $order, array $snapshot, string $amount ): array {
		global $wpdb;
		$table  = $this->tables->affiliate_commissions();
		$now    = current_time( 'mysql', true );
		$review = 'manual' === ( $snapshot['release_mode'] ?? '' ) ? 'awaiting' : 'none';
		$data   = array(
			'uuid'             => wp_generate_uuid4(),
			'order_id'         => $order->get_id(),
			'affiliate_id'     => (int) $snapshot['affiliate_id'],
			'customer_user_id' => $order->get_customer_id() > 0 ? $order->get_customer_id() : null,
			'customer_hash'    => $this->customer_hash( $order ),
			'currency'         => (string) $snapshot['currency'],
			'original_amount'  => (string) $snapshot['amount'],
			'current_amount'   => $amount,
			'status'           => Money::compare( $amount, '0' ) > 0 ? 'pending' : 'rejected',
			'review_status'    => $review,
			'created_at_gmt'   => $now,
			'updated_at_gmt'   => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Commission insert is inside the account transaction.
		if ( false === $wpdb->insert( $table, $data ) ) {
			throw new RuntimeException( 'Affiliate commission could not be created.' ); }
		$id = (int) $wpdb->insert_id;
		foreach ( (array) ( $snapshot['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue; }
			$item['commission_id']  = $id;
			$item['created_at_gmt'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Immutable line snapshot insert.
			if ( false === $wpdb->insert( $this->tables->affiliate_commission_items(), $item ) ) {
				throw new RuntimeException( 'Affiliate commission item snapshot could not be created.' ); }
		}
		return $this->commission_by_order( $order->get_id(), true ) ?? throw new RuntimeException( 'Created commission could not be loaded.' );
	}

	/**
	 * Adjust a commission and its corresponding balance atomically.
	 *
	 * @param array<string, mixed> $commission Commission row.
	 * @param array<string, mixed> $account    Locked account row.
	 * @return array<string, mixed>
	 */
	private function adjust_amount( array $commission, array $account, string $target ): array {
		$current = (string) $commission['current_amount'];
		if ( 0 === Money::compare( $target, $current ) ) {
			return $account; }
		$delta  = Money::subtract( $target, $current );
		$bucket = 'pending' === $commission['status'] ? 'pending' : 'available';
		$result = $this->ledger->apply_locked( $account, 'commission_adjusted', 'affiliate_commission', 'commission:' . $commission['uuid'] . ':adjust:' . ( (int) $commission['version'] + 1 ), array( $bucket => $delta ), __( 'Affiliate commission adjusted after an order refund.', 'promoguard-for-woocommerce' ) );
		$status = Money::compare( $target, '0' ) > 0 ? $commission['status'] : 'refunded';
		$this->update_commission(
			(int) $commission['id'],
			array(
				'current_amount' => $target,
				'status'         => $status,
				'version'        => (int) $commission['version'] + 1,
			)
		);
		if ( 'pending' === $commission['status'] && 'refunded' === $status ) {
			$this->release_purchase_claim( (int) $commission['id'] ); }
		return $result['account'];
	}

	/**
	 * Remove an ineligible commission from the correct balance bucket.
	 *
	 * @param array<string, mixed> $commission Commission row.
	 * @param array<string, mixed> $account    Locked account row.
	 * @return array<string, mixed>
	 */
	private function reject_or_refund( array $commission, array $account, string $status ): array {
		$current = (string) $commission['current_amount'];
		if ( Money::compare( $current, '0' ) <= 0 || in_array( $commission['status'], array( 'rejected', 'refunded' ), true ) ) {
			return $account; }
		$bucket = 'pending' === $commission['status'] ? 'pending' : 'available';
		$result = $this->ledger->apply_locked( $account, 'refunded' === $status ? 'commission_refunded' : 'commission_rejected', 'affiliate_commission', 'commission:' . $commission['uuid'] . ':' . $status . ':' . ( (int) $commission['version'] + 1 ), array( $bucket => Money::negate( $current ) ), __( 'Affiliate commission removed after an ineligible order outcome.', 'promoguard-for-woocommerce' ) );
		$this->update_commission(
			(int) $commission['id'],
			array(
				'current_amount' => '0',
				'status'         => $status,
				'version'        => (int) $commission['version'] + 1,
			)
		);
		if ( 'pending' === $commission['status'] ) {
			$this->release_purchase_claim( (int) $commission['id'] ); }
		return $result['account'];
	}

	/**
	 * Release an eligible commission immediately or schedule its due date.
	 *
	 * @param array<string, mixed> $snapshot   Order snapshot.
	 * @param array<string, mixed> $commission Commission row.
	 * @param array<string, mixed> $account    Locked account row.
	 * @return array<string, mixed>
	 */
	private function maybe_release_locked( WC_Order $order, array $snapshot, array $commission, array $account ): array {
		if ( 'manual' === ( $snapshot['release_mode'] ?? '' ) && 'confirmed' !== $commission['review_status'] ) {
			return $account; }
		$completed = $order->get_date_completed();
		$due       = ( $completed ? $completed->getTimestamp() : time() ) + DAY_IN_SECONDS * max( 0, (int) ( $snapshot['release_days'] ?? 0 ) );
		if ( $due > time() ) {
			$this->update_commission( (int) $commission['id'], array( 'release_at_gmt' => gmdate( 'Y-m-d H:i:s', $due ) ) );
			$this->schedule_release( $order->get_id(), $due );
			return $account;
		}
		$amount = (string) $commission['current_amount'];
		$result = $this->ledger->apply_locked(
			$account,
			'commission_released',
			'affiliate_commission',
			'commission:' . $commission['uuid'] . ':release',
			array(
				'pending'   => Money::negate( $amount ),
				'available' => $amount,
			),
			__( 'Affiliate commission became available.', 'promoguard-for-woocommerce' )
		);
		$this->update_commission(
			(int) $commission['id'],
			array(
				'status'         => 'available',
				'release_at_gmt' => gmdate( 'Y-m-d H:i:s', $due ),
				'version'        => (int) $commission['version'] + 1,
			)
		);
		$this->affiliates->event(
			(int) $commission['affiliate_id'],
			null,
			'commission',
			(int) $commission['id'],
			'commission_available',
			'commission-available:' . $commission['uuid'],
			'',
			array(
				'amount'   => $amount,
				'currency' => $commission['currency'],
			)
		);
		return $result['account'];
	}

	/**
	 * Recalculate the payable amount after line-item refunds.
	 *
	 * @param array<string, mixed> $snapshot Immutable order snapshot.
	 */
	private function current_amount( WC_Order $order, array $snapshot ): string {
		$refund_totals = array();
		$refund_qty    = array();
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items( 'line_item' ) as $refund_item ) {
				if ( ! $refund_item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$source_id = absint( $refund_item->get_meta( '_refunded_item_id', true ) );
				if ( $source_id < 1 ) {
					continue; }
				$total                       = $this->absolute_decimal( (string) $refund_item->get_total() );
				$qty                         = $this->absolute_decimal( (string) $refund_item->get_quantity() );
				$refund_totals[ $source_id ] = Money::add( $refund_totals[ $source_id ] ?? '0', $total );
				$refund_qty[ $source_id ]    = Money::add( $refund_qty[ $source_id ] ?? '0', $qty );
			}
		}
		$total = '0';
		foreach ( (array) ( $snapshot['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue; }
			$id = (int) ( $item['order_item_id'] ?? 0 );
			if ( 'fixed' === ( $item['rule_type'] ?? '' ) ) {
				$remaining = Money::subtract( (string) $item['quantity'], Money::minimum( (string) $item['quantity'], $refund_qty[ $id ] ?? '0' ) );
				$amount    = Money::multiply( (string) $item['rate'], $remaining );
			} else {
				$remaining = Money::subtract( (string) $item['eligible_total'], Money::minimum( (string) $item['eligible_total'], $refund_totals[ $id ] ?? '0' ) );
				$amount    = Money::multiply( $remaining, (string) $item['rate'], 2 );
			}
			$total = Money::add( $total, $amount );
		}
		$precision = isset( $snapshot['items'][0]['currency_precision'] ) ? (int) $snapshot['items'][0]['currency_precision'] : 2;
		return Money::round( $total, $precision );
	}

	/** Normalize a WooCommerce decimal without passing financial values through floats. */
	private function absolute_decimal( string $value ): string {
		$normalized = Money::normalize( function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $value, 8 ) : $value );
		return Money::compare( $normalized, '0' ) < 0 ? Money::negate( $normalized ) : $normalized;
	}

	/**
	 * Claim the customer purchase according to the snapshotted policy.
	 *
	 * @param array<string, mixed> $commission Commission row.
	 * @param array<string, mixed> $snapshot   Order snapshot.
	 */
	private function claim_purchase( array $commission, array $snapshot ): bool {
		if ( 'once' !== ( $snapshot['purchase_policy'] ?? 'multiple' ) ) {
			return true; }
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique identity claim closes concurrent checkout races.
		$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (identity_hash,commission_id,affiliate_id,created_at_gmt) VALUES (%s,%d,%d,%s)', $this->tables->affiliate_purchase_claims(), $commission['customer_hash'], (int) $commission['id'], (int) $commission['affiliate_id'], current_time( 'mysql', true ) ) );
		if ( 1 === $inserted ) {
			return true; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm an idempotent self-claim rather than treating it as a repeat.
		$owner = $wpdb->get_var( $wpdb->prepare( 'SELECT commission_id FROM %i WHERE identity_hash=%s LIMIT 1', $this->tables->affiliate_purchase_claims(), $commission['customer_hash'] ) );
		return (int) $owner === (int) $commission['id'];
	}

	private function release_purchase_claim( int $commission_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only an unsettled rejected commission's unique claim.
		$wpdb->delete( $this->tables->affiliate_purchase_claims(), array( 'commission_id' => $commission_id ), array( '%d' ) );
	}

	private function customer_hash( WC_Order $order ): string {
		$key_hex = (string) get_option( Options::HASH_KEY, '' );
		$key     = hex2bin( $key_hex );
		if ( false === $key ) {
			throw new RuntimeException( 'PromoGuard identity hashing key is unavailable.' ); }
		if ( $order->get_customer_id() > 0 ) {
			return hash_hmac( 'sha256', 'affiliate-user:' . $order->get_customer_id(), $key ); }
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		return hash_hmac( 'sha256', '' !== $email ? 'affiliate-email:' . $email : 'affiliate-order:' . $order->get_id(), $key );
	}

	/** @return array<string, mixed>|null */
	private function commission_by_order( int $order_id, bool $lock ): ?array {
		global $wpdb;
		$tail = $lock ? ' FOR UPDATE' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table and fixed lock clause; order ID is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$this->tables->affiliate_commissions()} WHERE order_id=%d LIMIT 1{$tail}", $order_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Unique order commission lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, mixed>|null */
	private function commission_by_uuid( string $uuid, bool $lock ): ?array {
		if ( ! wp_is_uuid( $uuid ) ) {
			return null; }
		global $wpdb;
		$tail = $lock ? ' FOR UPDATE' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table and fixed lock clause; UUID is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$this->tables->affiliate_commissions()} WHERE uuid=%s LIMIT 1{$tail}", $uuid );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Unique UUID lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** @param array<string, mixed> $data Validated column updates. */
	private function update_commission( int $id, array $data ): void {
		$data['updated_at_gmt'] = current_time( 'mysql', true );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Primary-key update under account/order lock.
		if ( false === $wpdb->update( $this->tables->affiliate_commissions(), $data, array( 'id' => $id ) ) ) {
			throw new RuntimeException( 'Affiliate commission could not be updated.' ); }
	}

	private function schedule_release( int $order_id, int $timestamp ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $timestamp, self::RELEASE_ACTION, array( $order_id ), self::ACTION_GROUP, true );
		} elseif ( ! wp_next_scheduled( self::RELEASE_ACTION, array( $order_id ) ) ) {
			wp_schedule_single_event( $timestamp, self::RELEASE_ACTION, array( $order_id ) );
		}
	}
}
