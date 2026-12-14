<?php
/**
 * Atomic spend-reward progress, awards, reversals, and recovery accounting.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditAmount;
use PromoGuard\Credit\CreditReservation;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Serializes contribution and balance changes behind indexed row locks. */
final class SpendRewardAccountingRepository {
	// Typed signatures and focused summaries document this internal transaction API.
	// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.FunctionCommentThrowTag, Generic.Commenting.DocComment.MissingShort
	private const MAX_AWARDS_PER_EVALUATION = 1000;

	public function __construct(
		private readonly TableNames $tables,
		private readonly SpendRewardEntitlement $entitlement = new SpendRewardEntitlement()
	) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/** Return the historical rule already attached to an order. */
	public function rule_id_for_order( int $order_id ): ?int {
		global $wpdb;
		$table = $this->tables->spend_reward_orders();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table identifier; unique order ID is prepared.
		$sql = $wpdb->prepare( "SELECT rule_id FROM {$table} WHERE order_id = %d LIMIT 1", $order_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded unique lookup.
		$value = $wpdb->get_var( $sql );
		return null === $value ? null : (int) $value;
	}

	/**
	 * Reconcile one authoritative order snapshot and return order-note events.
	 *
	 * @param array{gross:string,refunded:string,credit_funded:string,net:string} $amounts Exact order amounts.
	 * @return string[] Human-readable order notes.
	 */
	public function reconcile(
		SpendRewardRule $rule,
		int $customer_id,
		int $user_id,
		int $order_id,
		string $order_status,
		?string $paid_at_gmt,
		array $amounts,
		bool $eligible
	): array {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cross-ledger changes must commit atomically.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$progress = $this->lock_or_create_progress( $rule->id, $customer_id, $user_id, $now );
			$order    = $this->lock_order( $order_id );
			if ( is_array( $order ) && (int) $order['rule_id'] !== $rule->id ) {
				throw new RuntimeException( 'A spend-reward order cannot move between rule versions.' );
			}

			$old_net        = is_array( $order ) ? (string) $order['net_qualifying'] : '0';
			$old_qualifies  = is_array( $order ) && 1 === (int) $order['is_qualifying'];
			$new_net        = $eligible ? CreditAmount::normalize( $amounts['net'] ) : '0';
			$new_qualifies  = $eligible && SpendRewardRule::MODE_SINGLE_ORDER === $rule->mode && CreditAmount::compare( $new_net, $rule->threshold ) >= 0;
			$total_spend    = $this->replace_amount( (string) $progress['qualifying_spend'], $old_net, $new_net );
			$order_count    = max( 0, (int) $progress['qualifying_order_count'] - ( $old_qualifies ? 1 : 0 ) + ( $new_qualifies ? 1 : 0 ) );
			$entitled_count = $this->entitlement->calculate( $rule, $total_spend, $order_count );

			$this->save_order( $order, $rule, $customer_id, $user_id, $order_id, $order_status, $paid_at_gmt, $amounts, $new_net, $new_qualifies, $now );
			$this->update_progress_totals( (int) $progress['id'], $total_spend, $order_count, $entitled_count, $now );
			$progress['qualifying_spend']       = $total_spend;
			$progress['qualifying_order_count'] = $order_count;
			$progress['entitled_count']         = $entitled_count;

			$notes = $this->reconcile_awards( $rule, $progress, $order_id, $now );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit atomic commit.
			$wpdb->query( 'COMMIT' );
			do_action( 'promoguard_analytics_changed' );
			return $notes;
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback prevents partial financial state.
			$wpdb->query( 'ROLLBACK' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is diagnostic context only.
			throw new RuntimeException( 'Spend-reward accounting failed.', 0, $exception );
		}
	}

	/**
	 * Recover available pending debt or permanently waive it with an audited reason.
	 *
	 * Pending recovery is a PromoGuard product mechanism, not a WooCommerce debt.
	 *
	 * @return array{action:string,processed:array<string,string>,remaining:array<string,string>}
	 */
	public function resolve_recovery( int $user_id, string $action, string $reason, int $actor_user_id ): array {
		$reason = trim( $reason );
		if ( $user_id < 1 || $actor_user_id < 1 || ! in_array( $action, array( 'recover', 'waive' ), true ) || '' === $reason || strlen( $reason ) > 255 ) {
			throw new RuntimeException( 'Recovery actions require a customer, supported action, administrator, and reason.' );
		}
		global $wpdb;
		$progress_table = $this->tables->spend_reward_progress();
		$rules_table    = $this->tables->spend_reward_rules();
		$now            = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery and balance mutation must be atomic.
		$wpdb->query( 'START TRANSACTION' );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables and prepared customer ID.
			$sql = $wpdb->prepare( "SELECT p.*,r.currency FROM {$progress_table} p INNER JOIN {$rules_table} r ON r.id=p.rule_id WHERE p.wp_user_id=%d AND p.pending_recovery>0 ORDER BY p.id ASC FOR UPDATE", $user_id );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Indexed customer rows locked in deterministic order.
			$rows      = $this->database_rows( $wpdb->get_results( $sql, ARRAY_A ) );
			$processed = array();
			$remaining = array();
			foreach ( $this->group_progress_by_currency( $rows ) as $currency => $currency_rows ) {
				$total = '0';
				foreach ( $currency_rows as $row ) {
					$total = CreditAmount::add( $total, (string) $row['pending_recovery'] );
				}
				$amount         = $total;
				$transaction_id = null;
				if ( 'recover' === $action ) {
					$account   = $this->lock_or_create_account( $user_id, $currency, $now );
					$reserved  = $this->reserved_total( (int) $account['id'] );
					$available = CreditAmount::subtract( (string) $account['balance'], CreditAmount::minimum( $reserved, (string) $account['balance'] ) );
					$amount    = CreditAmount::minimum( $total, $available );
					if ( CreditAmount::is_positive( $amount ) ) {
						$balance = CreditAmount::subtract( (string) $account['balance'], $amount );
						$this->set_balance( (int) $account['id'], $balance, $now );
						$transaction_id = $this->append_ledger( $account, $user_id, '-' . $amount, $balance, 'spend_reward_recovery', 'recovery:' . wp_generate_uuid4(), 'Outstanding spend reward recovered: ' . $reason, $now );
					}
				}
				$left                   = $this->apply_recovery_to_progress( $currency_rows, $amount, $action, $reason, $actor_user_id, $transaction_id, $now );
				$processed[ $currency ] = $amount;
				$remaining[ $currency ] = $left;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit atomic commit.
			$wpdb->query( 'COMMIT' );
			do_action( 'promoguard_analytics_changed' );
			return compact( 'action', 'processed', 'remaining' );
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback prevents partial debt resolution.
			$wpdb->query( 'ROLLBACK' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception is diagnostic context only.
			throw new RuntimeException( 'Spend-reward recovery action failed.', 0, $exception );
		}
	}

	/**
	 * Group locked progress rows by immutable rule currency.
	 *
	 * @param list<array<string,mixed>> $rows Locked progress rows.
	 * @return array<string,list<array<string,mixed>>>
	 */
	private function group_progress_by_currency( array $rows ): array {
		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ (string) $row['currency'] ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Distribute one recovery amount oldest-first across locked progress rows.
	 *
	 * @param list<array<string,mixed>> $rows Locked progress rows.
	 */
	private function apply_recovery_to_progress( array $rows, string $amount, string $action, string $reason, int $actor, ?int $transaction_id, string $now ): string {
		global $wpdb;
		$remaining_amount = $amount;
		$total_left       = '0';
		foreach ( $rows as $row ) {
			$pending          = CreditAmount::normalize( (string) $row['pending_recovery'] );
			$applied          = CreditAmount::minimum( $pending, $remaining_amount );
			$left             = CreditAmount::subtract( $pending, $applied );
			$remaining_amount = CreditAmount::subtract( $remaining_amount, $applied );
			$total_left       = CreditAmount::add( $total_left, $left );
			if ( CreditAmount::is_positive( $applied ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked primary-key recovery update.
				$wpdb->update(
					$this->tables->spend_reward_progress(),
					array(
						'pending_recovery' => $left,
						'updated_at_gmt'   => $now,
					),
					array( 'id' => (int) $row['id'] ),
					array( '%s', '%s' ),
					array( '%d' )
				);
				$this->append_recovery( $row, null, 'waive' === $action ? 'waived' : 'recovered', $applied, $transaction_id, $actor, $reason, $action . ':' . wp_generate_uuid4(), $now );
				if ( ! CreditAmount::is_positive( $left ) ) {
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared progress ID.
					$sql = $wpdb->prepare( "UPDATE {$this->tables->spend_reward_awards()} SET status=%s,updated_at_gmt=%s WHERE progress_id=%d AND status='recovery_pending'", 'waive' === $action ? 'waived' : 'recovered', $now, (int) $row['id'] );
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded progress status update.
					$wpdb->query( $sql );
				}
			}
		}
		return $total_left;
	}

	/**
	 * Apply grants or newest-first reversals to match recalculated entitlement.
	 *
	 * @param array<string,mixed> $progress Locked progress row.
	 * @return string[]
	 */
	private function reconcile_awards( SpendRewardRule $rule, array $progress, int $order_id, string $now ): array {
		$active  = (int) $progress['awarded_count'] - (int) $progress['reversed_count'];
		$target  = (int) $progress['entitled_count'];
		$pending = CreditAmount::normalize( (string) $progress['pending_recovery'] );
		$notes   = array();

		if ( $target > $active && ! CreditAmount::is_positive( $pending ) ) {
			$count = $target - $active;
			if ( $count > self::MAX_AWARDS_PER_EVALUATION ) {
				throw new RuntimeException( 'Spend-reward evaluation produced too many awards at once.' );
			}
			for ( $index = 0; $index < $count; ++$index ) {
				$sequence = (int) $progress['awarded_count'] + 1;
				$this->grant_award( $rule, $progress, $sequence, $order_id, $now );
				$progress['awarded_count'] = $sequence;
				$notes[]                   = sprintf( 'PromoGuard awarded %s %s spend-reward credit (rule v%d, award %d).', $rule->currency, $rule->reward, $rule->version, $sequence );
			}
		}

		if ( $target < $active ) {
			$count  = $active - $target;
			$awards = $this->lock_newest_active_awards( (int) $progress['id'], $count );
			foreach ( $awards as $award ) {
				$unrecovered = $this->reverse_award( $rule, $progress, $award, $now );
				++$progress['reversed_count'];
				$progress['pending_recovery'] = CreditAmount::add( (string) $progress['pending_recovery'], $unrecovered );
				$notes[]                      = CreditAmount::is_positive( $unrecovered )
					? sprintf( 'PromoGuard reversed spend reward %d; %s %s remains pending recovery.', (int) $award['award_sequence'], $rule->currency, $unrecovered )
					: sprintf( 'PromoGuard reversed %s %s from spend reward %d after recalculation.', $rule->currency, $rule->reward, (int) $award['award_sequence'] );
			}
		}

		$this->update_progress_awards(
			(int) $progress['id'],
			(int) $progress['awarded_count'],
			(int) $progress['reversed_count'],
			(string) $progress['pending_recovery'],
			$now
		);
		return $notes;
	}

	/**
	 * Append one grant to both the balance ledger and award sequence.
	 *
	 * @param array<string,mixed> $progress Locked progress row.
	 */
	private function grant_award( SpendRewardRule $rule, array $progress, int $sequence, int $order_id, string $now ): void {
		$account = $this->lock_or_create_account( (int) $progress['wp_user_id'], $rule->currency, $now );
		$balance = CreditAmount::add( (string) $account['balance'], $rule->reward );
		$this->set_balance( (int) $account['id'], $balance, $now );
		$reference      = sprintf( 'rule:%s:customer:%d:award:%d', $rule->uuid, (int) $progress['customer_id'], $sequence );
		$transaction_id = $this->append_ledger( $account, (int) $progress['wp_user_id'], $rule->reward, $balance, 'spend_reward', $reference, 'Spend reward earned from order #' . $order_id, $now );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique sequence makes the award idempotent inside the account transaction.
		$inserted = $wpdb->insert(
			$this->tables->spend_reward_awards(),
			array(
				'uuid'                 => wp_generate_uuid4(),
				'progress_id'          => (int) $progress['id'],
				'rule_id'              => $rule->id,
				'customer_id'          => (int) $progress['customer_id'],
				'wp_user_id'           => (int) $progress['wp_user_id'],
				'award_sequence'       => $sequence,
				'qualifying_order_id'  => $order_id,
				'amount'               => $rule->reward,
				'reversed_amount'      => '0',
				'status'               => 'earned',
				'grant_transaction_id' => $transaction_id,
				'created_at_gmt'       => $now,
				'updated_at_gmt'       => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( false === $inserted ) {
			throw new RuntimeException( 'Spend-reward award could not be recorded.' );
		}
	}

	/**
	 * Reverse an award without touching credit reserved for checkout.
	 *
	 * @param array<string,mixed> $progress Locked progress row.
	 * @param array<string,mixed> $award Locked award row.
	 */
	private function reverse_award( SpendRewardRule $rule, array $progress, array $award, string $now ): string {
		$account        = $this->lock_or_create_account( (int) $progress['wp_user_id'], $rule->currency, $now );
		$reserved       = $this->reserved_total( (int) $account['id'] );
		$available      = CreditAmount::compare( (string) $account['balance'], $reserved ) >= 0
			? CreditAmount::subtract( (string) $account['balance'], $reserved ) : '0';
		$withdrawn      = CreditAmount::minimum( $rule->reward, $available );
		$unrecovered    = CreditAmount::subtract( $rule->reward, $withdrawn );
		$transaction_id = null;

		if ( CreditAmount::is_positive( $withdrawn ) ) {
			$balance = CreditAmount::subtract( (string) $account['balance'], $withdrawn );
			$this->set_balance( (int) $account['id'], $balance, $now );
			$reference      = sprintf( 'rule:%s:customer:%d:reversal:%d', $rule->uuid, (int) $progress['customer_id'], (int) $award['award_sequence'] );
			$transaction_id = $this->append_ledger( $account, (int) $progress['wp_user_id'], '-' . $withdrawn, $balance, 'spend_reward_reversal', $reference, 'Spend reward reversed after order refund', $now );
		}

		global $wpdb;
		$status = CreditAmount::is_positive( $unrecovered ) ? 'recovery_pending' : 'reversed';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked award transition.
		$wpdb->update(
			$this->tables->spend_reward_awards(),
			array(
				'reversed_amount' => $withdrawn,
				'status'          => $status,
				'updated_at_gmt'  => $now,
			),
			array( 'id' => (int) $award['id'] ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( CreditAmount::is_positive( $unrecovered ) ) {
			$this->append_recovery( $progress, (int) $award['id'], 'recovery_pending', $unrecovered, $transaction_id, null, 'Automatic reversal could not recover credit already spent.', 'pending:award:' . (int) $award['id'], $now );
		}
		return $unrecovered;
	}

	/** @return array<string,mixed> Newly created or existing locked progress row. */
	private function lock_or_create_progress( int $rule_id, int $customer_id, int $user_id, string $now ): array {
		global $wpdb;
		$table = $this->tables->spend_reward_progress();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$sql = $wpdb->prepare(
			"INSERT INTO {$table} (rule_id,customer_id,wp_user_id,qualifying_spend,qualifying_order_count,entitled_count,awarded_count,reversed_count,pending_recovery,lock_version,created_at_gmt,updated_at_gmt)
			 VALUES (%d,%d,%d,0,0,0,0,0,0,0,%s,%s) ON DUPLICATE KEY UPDATE wp_user_id=VALUES(wp_user_id)",
			$rule_id,
			$customer_id,
			$user_id,
			$now,
			$now
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomic progress initialization.
		$wpdb->query( $sql );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared unique values.
		$lock = $wpdb->prepare( "SELECT * FROM {$table} WHERE rule_id=%d AND customer_id=%d LIMIT 1 FOR UPDATE", $rule_id, $customer_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique progress row lock.
		$row = $wpdb->get_row( $lock, ARRAY_A );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'Spend-reward progress could not be locked.' );
		}
		return $row;
	}

	/** @return array<string,mixed>|null Existing locked order contribution. */
	private function lock_order( int $order_id ): ?array {
		global $wpdb;
		$table = $this->tables->spend_reward_orders();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared unique ID.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id=%d LIMIT 1 FOR UPDATE", $order_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique order lock.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Persist the authoritative contribution snapshot.
	 *
	 * @param array<string,mixed>|null                                            $existing Existing order row.
	 * @param array{gross:string,refunded:string,credit_funded:string,net:string} $amounts Exact amounts.
	 */
	private function save_order( ?array $existing, SpendRewardRule $rule, int $customer_id, int $user_id, int $order_id, string $status, ?string $paid, array $amounts, string $net, bool $qualifies, string $now ): void {
		global $wpdb;
		$data    = array(
			'rule_id'               => $rule->id,
			'customer_id'           => $customer_id,
			'wp_user_id'            => $user_id,
			'order_id'              => $order_id,
			'currency'              => $rule->currency,
			'gross_qualifying'      => $amounts['gross'],
			'refunded_qualifying'   => $amounts['refunded'],
			'credit_funded'         => $amounts['credit_funded'],
			'net_qualifying'        => $net,
			'is_qualifying'         => $qualifies ? 1 : 0,
			'order_status'          => $status,
			'paid_at_gmt'           => $paid,
			'last_evaluated_at_gmt' => $now,
		);
		$formats = array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );
		if ( null === $existing ) {
			$data['created_at_gmt'] = $now;
			$formats[]              = '%s';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique order insert in transaction.
			$result = $wpdb->insert( $this->tables->spend_reward_orders(), $data, $formats );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked primary-key update.
			$result = $wpdb->update( $this->tables->spend_reward_orders(), $data, array( 'id' => (int) $existing['id'] ), $formats, array( '%d' ) );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'Spend-reward order contribution could not be saved.' );
		}
	}

	/** Replace one component of an exact total without signed arithmetic. */
	private function replace_amount( string $total, string $old, string $replacement ): string {
		return CreditAmount::add( CreditAmount::subtract( $total, $old ), $replacement );
	}

	/** Persist recalculated progress counters. */
	private function update_progress_totals( int $id, string $spend, int $orders, int $entitled, string $now ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked primary-key progress update.
		$wpdb->update(
			$this->tables->spend_reward_progress(),
			array(
				'qualifying_spend'       => $spend,
				'qualifying_order_count' => $orders,
				'entitled_count'         => $entitled,
				'updated_at_gmt'         => $now,
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);
	}

	/** Persist award and recovery aggregates. */
	private function update_progress_awards( int $id, int $awarded, int $reversed, string $pending, string $now ): void {
		global $wpdb;
		$table = $this->tables->spend_reward_progress();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$sql = $wpdb->prepare( "UPDATE {$table} SET awarded_count=%d,reversed_count=%d,pending_recovery=%s,lock_version=lock_version+1,updated_at_gmt=%s WHERE id=%d", $awarded, $reversed, $pending, $now, $id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Locked primary-key update.
		$wpdb->query( $sql );
	}

	/** @return list<array<string,mixed>> Newest active locked awards. */
	private function lock_newest_active_awards( int $progress_id, int $limit ): array {
		global $wpdb;
		$table = $this->tables->spend_reward_awards();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, prepared progress and bounded integer limit.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE progress_id=%d AND status='earned' ORDER BY award_sequence DESC LIMIT %d FOR UPDATE", $progress_id, $limit );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Indexed bounded newest-first locks.
		return $this->database_rows( $wpdb->get_results( $sql, ARRAY_A ) );
	}

	/** @return list<array<string,mixed>> Normalized string-keyed database rows. */
	private function database_rows( mixed $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$result = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$normalized = array();
			foreach ( $row as $key => $value ) {
				if ( is_string( $key ) ) {
					$normalized[ $key ] = $value;
				}
			}
			$result[] = $normalized;
		}
		return $result;
	}

	/** @return array<string,mixed> Locked credit account. */
	private function lock_or_create_account( int $user_id, string $currency, string $now ): array {
		global $wpdb;
		$table = $this->tables->credit_accounts();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$insert = $wpdb->prepare( "INSERT INTO {$table} (wp_user_id,currency,balance,lock_version,created_at_gmt,updated_at_gmt) VALUES (%d,%s,0,0,%s,%s) ON DUPLICATE KEY UPDATE wp_user_id=VALUES(wp_user_id)", $user_id, $currency, $now, $now );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomic account initialization.
		$wpdb->query( $insert );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$lock = $wpdb->prepare( "SELECT id,wp_user_id,currency,balance FROM {$table} WHERE wp_user_id=%d AND currency=%s LIMIT 1 FOR UPDATE", $user_id, $currency );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique account lock.
		$row = $wpdb->get_row( $lock, ARRAY_A );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'Spend-reward credit account could not be locked.' );
		}
		return $row;
	}

	/** Sum checkout-reserved funds so reversals never consume them. */
	private function reserved_total( int $account_id ): string {
		global $wpdb;
		$table = $this->tables->credit_reservations();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$sql = $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE account_id=%d AND status=%s", $account_id, CreditReservation::RESERVED );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Indexed bounded aggregation under account lock.
		$value = $wpdb->get_var( $sql );
		return CreditAmount::normalize( is_scalar( $value ) ? (string) $value : '0' );
	}

	/** Update one already locked account balance. */
	private function set_balance( int $account_id, string $balance, string $now ): void {
		global $wpdb;
		$table = $this->tables->credit_accounts();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and prepared values.
		$sql = $wpdb->prepare( "UPDATE {$table} SET balance=%s,lock_version=lock_version+1,updated_at_gmt=%s WHERE id=%d", $balance, $now, $account_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Locked primary-key update.
		if ( 1 !== $wpdb->query( $sql ) ) {
			throw new RuntimeException( 'Spend-reward credit balance could not be updated.' );
		}
	}

	/**
	 * Append an immutable credit ledger entry and return its ID.
	 *
	 * @param array<string,mixed> $account Locked credit account.
	 */
	private function append_ledger( array $account, int $user_id, string $amount, string $balance, string $type, string $reference, string $description, string $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ledger append shares the account lock transaction.
		$result = $wpdb->insert(
			$this->tables->credit_transactions(),
			array(
				'uuid'           => wp_generate_uuid4(),
				'account_id'     => (int) $account['id'],
				'wp_user_id'     => $user_id,
				'type'           => $type,
				'source'         => 'spend_reward',
				'reference_key'  => $reference,
				'amount'         => $amount,
				'balance_after'  => $balance,
				'currency'       => (string) $account['currency'],
				'description'    => $description,
				'created_at_gmt' => $now,
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Spend-reward ledger entry could not be appended.' );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Append one product-specific recovery audit event.
	 *
	 * @param array<string,mixed> $progress Locked progress row.
	 */
	private function append_recovery( array $progress, ?int $award_id, string $action, string $amount, ?int $transaction_id, ?int $actor, string $reason, string $reference, string $now ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only audited recovery event.
		$wpdb->insert(
			$this->tables->spend_reward_recoveries(),
			array(
				'uuid'                  => wp_generate_uuid4(),
				'progress_id'           => (int) $progress['id'],
				'award_id'              => $award_id,
				'customer_id'           => (int) $progress['customer_id'],
				'wp_user_id'            => (int) $progress['wp_user_id'],
				'action'                => $action,
				'amount'                => $amount,
				'ledger_transaction_id' => $transaction_id,
				'actor_user_id'         => $actor,
				'reason'                => $reason,
				'reference_key'         => $reference,
				'created_at_gmt'        => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}
}
