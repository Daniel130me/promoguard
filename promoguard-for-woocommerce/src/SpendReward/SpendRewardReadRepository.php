<?php
/**
 * Spend-reward administration and customer read models.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditAmount;
use PromoGuard\Support\TableNames;

/** Provides bounded indexed progress and aggregate reporting queries. */
final class SpendRewardReadRepository {
	// Typed signatures and focused summaries document this bounded read model.
	// phpcs:disable Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment.MissingShort
	public function __construct( private readonly TableNames $tables ) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/** @return array<string,mixed> Current and historical progress. */
	public function customer( int $user_id ): array {
		global $wpdb;
		$rules    = $this->tables->spend_reward_rules();
		$progress = $this->tables->spend_reward_progress();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables and prepared user ID.
		$sql = $wpdb->prepare(
			"SELECT r.uuid rule_uuid,r.version,r.status,r.mode,r.cycle,r.threshold_amount,r.reward_amount,r.currency,r.starts_at_gmt,
			 p.id progress_id,p.qualifying_spend,p.qualifying_order_count,p.entitled_count,p.awarded_count,p.reversed_count,p.pending_recovery
			 FROM {$rules} r LEFT JOIN {$progress} p ON p.rule_id=r.id AND p.wp_user_id=%d
			 WHERE r.status='active' OR p.id IS NOT NULL ORDER BY r.version DESC LIMIT 50",
			$user_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded rule/progress history.
		$rows  = $wpdb->get_results( $sql, ARRAY_A );
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$spend     = CreditAmount::normalize( (string) ( $row['qualifying_spend'] ?? '0' ) );
			$threshold = CreditAmount::normalize( (string) $row['threshold_amount'] );
			$remaining = $threshold;
			if ( SpendRewardRule::MODE_CUMULATIVE === $row['mode'] ) {
				if ( SpendRewardRule::CYCLE_ONE_TIME === $row['cycle'] ) {
					$remaining = CreditAmount::compare( $spend, $threshold ) >= 0 ? '0' : CreditAmount::subtract( $threshold, $spend );
				} else {
					$intervals = CreditAmount::quotient( $spend, $threshold );
					$used      = $this->multiply( $threshold, $intervals );
					$remainder = CreditAmount::subtract( $spend, $used );
					$remaining = CreditAmount::is_positive( $remainder ) ? CreditAmount::subtract( $threshold, $remainder ) : $threshold;
				}
			}
			$items[] = array_merge(
				$row,
				array(
					'qualifying_spend' => $spend,
					'remaining_amount' => $remaining,
				)
			);
		}
		$current = null;
		foreach ( $items as $item ) {
			if ( SpendRewardRule::STATUS_ACTIVE === $item['status'] ) {
				$current = $item;
				break;
			}
		}
		return array(
			'current' => $current,
			'history' => $items,
		);
	}

	/** @return list<array<string,mixed>> Aggregate accounting metrics. */
	public function summary(): array {
		global $wpdb;
		$p = $this->tables->spend_reward_progress();
		$a = $this->tables->spend_reward_awards();
		$r = $this->tables->spend_reward_rules();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed aggregates over plugin-owned indexed tables.
		$sql = "SELECT r.currency,
			COALESCE(SUM(p.qualifying_spend),0) qualifying_net_spend,
			COALESCE((SELECT SUM(a.amount) FROM {$a} a INNER JOIN {$r} ar ON ar.id=a.rule_id WHERE ar.currency=r.currency),0) rewards_issued,
			COALESCE((SELECT SUM(a.amount) FROM {$a} a INNER JOIN {$r} ar ON ar.id=a.rule_id WHERE ar.currency=r.currency AND a.status<>'earned'),0) rewards_reversed,
			COUNT(DISTINCT CASE WHEN p.qualifying_spend>0 AND p.entitled_count=0 THEN p.customer_id END) customers_progressing,
			COUNT(DISTINCT CASE WHEN p.awarded_count>0 THEN p.customer_id END) customers_qualified,
			COUNT(DISTINCT CASE WHEN p.pending_recovery>0 THEN p.customer_id END) pending_recovery_count,
			COALESCE(SUM(p.pending_recovery),0) pending_recovery_amount
		 FROM {$p} p INNER JOIN {$r} r ON r.id=p.rule_id GROUP BY r.currency ORDER BY r.currency";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Currency-bounded aggregate report.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$row['net_reward_liability'] = CreditAmount::subtract( (string) $row['rewards_issued'], (string) $row['rewards_reversed'] );
		}
		unset( $row );
		return array_values( $rows );
	}

	/** Multiply an exact amount by a bounded non-negative integer. */
	private function multiply( string $amount, int $multiplier ): string {
		$result = '0';
		$addend = $amount;
		while ( $multiplier > 0 ) {
			if ( 1 === $multiplier % 2 ) {
				$result = CreditAmount::add( $result, $addend );
			}
			$multiplier = intdiv( $multiplier, 2 );
			if ( $multiplier > 0 ) {
				$addend = CreditAmount::add( $addend, $addend );
			}
		}
		return $result;
	}
}
