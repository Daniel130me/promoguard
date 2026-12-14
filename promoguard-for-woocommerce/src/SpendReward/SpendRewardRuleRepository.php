<?php
/**
 * Versioned spend-reward rule persistence.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditAmount;
use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Creates immutable rule versions and exposes bounded current/history reads. */
final class SpendRewardRuleRepository {
	// Typed signatures and focused summaries document this versioned persistence API.
	// phpcs:disable Squiz.Commenting.FunctionComment, Squiz.Commenting.FunctionCommentThrowTag, Generic.Commenting.DocComment.MissingShort
	public function __construct( private readonly TableNames $tables ) {}

	/** Build the repository for the active site. */
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/** Return the active rule, if earning is currently enabled. */
	public function active(): ?SpendRewardRule {
		return $this->find_by_status( SpendRewardRule::STATUS_ACTIVE );
	}

	/** Return the latest version, including a disabled version. */
	public function latest(): ?SpendRewardRule {
		global $wpdb;
		$table = $this->tables->spend_reward_rules();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded read of plugin-owned version index.
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY version DESC LIMIT 1", ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** Return one immutable rule version by primary key. */
	public function find( int $rule_id ): ?SpendRewardRule {
		global $wpdb;
		$table = $this->tables->spend_reward_rules();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table identifier; primary key is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $rule_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded primary-key read.
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Close the current version and create a replacement atomically.
	 *
	 * @param array<string,mixed> $input Validated REST input.
	 */
	public function replace( array $input, int $actor_user_id ): SpendRewardRule {
		if ( $actor_user_id < 1 ) {
			throw new RuntimeException( 'A valid administrator is required to change spend rewards.' );
		}

		$enabled   = true === ( $input['enabled'] ?? false );
		$mode      = (string) ( $input['qualification_mode'] ?? '' );
		$cycle     = (string) ( $input['reward_cycle'] ?? '' );
		$threshold = CreditAmount::normalize( (string) ( $input['minimum_spend'] ?? '' ) );
		$reward    = CreditAmount::normalize( (string) ( $input['reward_amount'] ?? '' ) );
		$currency  = strtoupper( (string) get_woocommerce_currency() );
		$reason    = sanitize_text_field( (string) ( $input['change_reason'] ?? '' ) );
		SpendRewardRule::validate_configuration( $mode, $cycle, $threshold, $reward, $currency, $reason );

		global $wpdb;
		$table = $this->tables->spend_reward_rules();
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rule replacement requires one short transaction.
		$wpdb->query( 'START TRANSACTION' );
		try {
			// A table-level maximum lock is serialized by locking the newest indexed row.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table, bounded newest row lock with no external values.
			$current = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY version DESC LIMIT 1 FOR UPDATE", ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$version = is_array( $current ) ? (int) $current['version'] + 1 : 1;
			if ( is_array( $current ) && SpendRewardRule::STATUS_ACTIVE === (string) $current['status'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked immutable version is only closed once.
				$wpdb->update(
					$table,
					array(
						'status'      => SpendRewardRule::STATUS_CLOSED,
						'ends_at_gmt' => $now,
					),
					array( 'id' => (int) $current['id'] ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Immutable rule insert is protected by unique version and the transaction lock.
			$inserted = $wpdb->insert(
				$table,
				array(
					'uuid'             => wp_generate_uuid4(),
					'version'          => $version,
					'status'           => $enabled ? SpendRewardRule::STATUS_ACTIVE : SpendRewardRule::STATUS_DISABLED,
					'mode'             => $mode,
					'cycle'            => $cycle,
					'threshold_amount' => $threshold,
					'reward_amount'    => $reward,
					'currency'         => $currency,
					'change_reason'    => $reason,
					'created_by'       => $actor_user_id,
					'starts_at_gmt'    => $now,
					'ends_at_gmt'      => $enabled ? null : $now,
					'created_at_gmt'   => $now,
				),
				array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Spend-reward rule version could not be created.' );
			}
			$rule_id = (int) $wpdb->insert_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit transaction commit.
			$wpdb->query( 'COMMIT' );
			do_action( 'promoguard_analytics_changed' );
			$rule = $this->find( $rule_id );
			if ( null === $rule ) {
				throw new RuntimeException( 'Created spend-reward rule could not be loaded.' );
			}
			return $rule;
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback preserves the previous active version.
			$wpdb->query( 'ROLLBACK' );
			throw $exception;
		}
	}

	/** Find one current status through its compound index. */
	private function find_by_status( string $status ): ?SpendRewardRule {
		global $wpdb;
		$table = $this->tables->spend_reward_rules();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table identifier; status is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY starts_at_gmt DESC LIMIT 1", $status );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded indexed current-rule read.
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** @param array<string,mixed> $row Database rule row. */
	private function hydrate( array $row ): SpendRewardRule {
		return new SpendRewardRule(
			(int) $row['id'],
			(string) $row['uuid'],
			(int) $row['version'],
			(string) $row['status'],
			(string) $row['mode'],
			(string) $row['cycle'],
			CreditAmount::normalize( (string) $row['threshold_amount'] ),
			CreditAmount::normalize( (string) $row['reward_amount'] ),
			(string) $row['currency'],
			(string) $row['change_reason'],
			(int) $row['created_by'],
			(string) $row['starts_at_gmt'],
			null === $row['ends_at_gmt'] ? null : (string) $row['ends_at_gmt']
		);
	}
}
