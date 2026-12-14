<?php
/**
 * Customer promotion administration read model and audit log.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Administration;

use PromoGuard\Credit\CreditAccountViewRepository;
use PromoGuard\Customer\CustomerPromotionPolicy;
use PromoGuard\Support\TableNames;
use PromoGuard\SpendReward\SpendRewardReadRepository;
use RuntimeException;
use WP_User;
use WP_User_Query;

/** Provides bounded, query-efficient customer promotion administration data. */
final class CustomerPromotionAdministrationRepository {
	// All SQL identifiers below are site-scoped names produced by TableNames;
	// every external value is bounded and prepared before execution.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	// Typed signatures and method summaries document this internal bounded read model.
	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.FunctionCommentThrowTag.Missing
	private const MAX_PAGE_SIZE = 100;
	private const DETAIL_LIMIT  = 50;

	/** Configure customer promotion read and policy dependencies. */
	public function __construct(
		private readonly TableNames $tables,
		private readonly CustomerPromotionPolicy $policy,
		private readonly CreditAccountViewRepository $credits
	) {}

	/** Build the repository for the active WordPress site. */
	public static function from_wordpress(): self {
		$tables = TableNames::from_wordpress();

		return new self( $tables, new CustomerPromotionPolicy(), new CreditAccountViewRepository( $tables ) );
	}

	/**
	 * Return a bounded customer page with aggregate promotion facts.
	 *
	 * @return array<string,mixed>
	 */
	public function customers( int $page, int $per_page, string $search ): array {
		$page     = max( 1, $page );
		$per_page = min( self::MAX_PAGE_SIZE, max( 1, $per_page ) );
		$roles    = apply_filters( 'promoguard_customer_roles', array( 'customer', 'subscriber' ) );
		$roles    = array_values( array_filter( (array) $roles, 'is_string' ) );
		if ( array() === $roles ) {
			return array(
				'items'    => array(),
				'total'    => 0,
				'page'     => $page,
				'per_page' => $per_page,
			);
		}

		$args   = array(
			'number'      => $per_page,
			'paged'       => $page,
			'orderby'     => 'ID',
			'order'       => 'DESC',
			'role__in'    => $roles,
			'count_total' => true,
			'fields'      => 'all',
		);
		$search = trim( $search );
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'ID', 'user_login', 'user_email', 'display_name' );
		}

		$query         = new WP_User_Query( $args );
		$users         = array_values( array_filter( $query->get_results(), static fn ( mixed $user ): bool => $user instanceof WP_User ) );
		$ids           = array_map( static fn ( WP_User $user ): int => $user->ID, $users );
		$credit_totals = $this->credit_totals( $ids );
		$usage_totals  = $this->usage_totals( $ids );
		$spend_totals  = $this->spend_reward_totals( $ids );
		$items         = array();

		foreach ( $users as $user ) {
			$items[] = array(
				'user_id'        => $user->ID,
				'display_name'   => $user->display_name,
				'email'          => $user->user_email,
				'roles'          => array_values( $user->roles ),
				'credit'         => $credit_totals[ $user->ID ] ?? array(),
				'campaign_usage' => $usage_totals[ $user->ID ] ?? array(
					'redemptions' => 0,
					'coupons'     => 0,
					'discounts'   => array(),
				),
				'controls'       => $this->policy->snapshot( $user->ID ),
				'spend_reward'   => $spend_totals[ $user->ID ] ?? array(
					'qualifying_spend' => '0',
					'remaining_amount' => '0',
					'earned'           => 0,
					'reversed'         => 0,
					'pending_recovery' => '0',
					'currency'         => '',
					'rule_version'     => null,
				),
			);
		}

		return array(
			'items'    => $items,
			'total'    => (int) $query->get_total(),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Return one customer's balances, ledger, campaign use, coupons, controls, and audit actions.
	 *
	 * @return array<string,mixed>
	 */
	public function customer( int $user_id ): array {
		$user = $this->assert_customer( $user_id );

		return array(
			'user'         => array(
				'user_id'      => $user->ID,
				'display_name' => $user->display_name,
				'email'        => $user->user_email,
				'roles'        => array_values( $user->roles ),
			),
			'controls'     => $this->policy->snapshot( $user_id ),
			'balances'     => $this->credits->balances( $user_id ),
			'ledger'       => $this->credits->ledger( $user_id, 1 )['entries'],
			'usages'       => $this->customer_usages( $user_id ),
			'actions'      => $this->customer_actions( $user_id ),
			'spend_reward' => ( new SpendRewardReadRepository( $this->tables ) )->customer( $user_id ),
		);
	}

	/**
	 * Load current spend-reward facts for a customer page in one grouped query.
	 *
	 * @param int[] $user_ids WordPress user IDs.
	 * @return array<int,array<string,mixed>>
	 */
	private function spend_reward_totals( array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
		$sql          = $wpdb->prepare(
			"SELECT p.wp_user_id,p.qualifying_spend,p.awarded_count earned,p.reversed_count reversed,p.pending_recovery,
			 r.currency,r.version rule_version,r.threshold_amount,r.mode,r.cycle,
			 CASE
			  WHEN r.mode='single_order' THEN r.threshold_amount
			  WHEN r.cycle='repeating' THEN CASE
			   WHEN MOD(p.qualifying_spend,r.threshold_amount)=0 THEN r.threshold_amount
			   ELSE r.threshold_amount-MOD(p.qualifying_spend,r.threshold_amount)
			  END
			  ELSE GREATEST(r.threshold_amount-LEAST(p.qualifying_spend,r.threshold_amount),0)
			 END remaining_amount
			 FROM {$this->tables->spend_reward_progress()} p
			 INNER JOIN {$this->tables->spend_reward_rules()} r ON r.id=p.rule_id
			 WHERE r.status='active' AND p.wp_user_id IN ({$placeholders})",
			...$user_ids
		);
		$rows         = $wpdb->get_results( $sql, ARRAY_A );
		$result       = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$result[ (int) $row['wp_user_id'] ] = $row;
		}
		return $result;
	}

	/** Require a user assigned to a configured customer role. */
	public function assert_customer( int $user_id ): WP_User {
		$user  = get_userdata( $user_id );
		$roles = apply_filters( 'promoguard_customer_roles', array( 'customer', 'subscriber' ) );
		$roles = array_values( array_filter( (array) $roles, 'is_string' ) );
		if ( ! $user instanceof WP_User || array() === array_intersect( $roles, $user->roles ) ) {
			throw new \InvalidArgumentException( 'Customer was not found.' );
		}

		return $user;
	}

	/**
	 * Append one administration action without modifying earlier audit rows.
	 *
	 * @param int                 $actor_user_id    Staff WordPress user ID.
	 * @param int                 $customer_user_id Customer WordPress user ID.
	 * @param string              $action           Stable action name.
	 * @param string              $reference        Unique idempotency reference.
	 * @param string              $subject_type     Promotion subject type.
	 * @param int|null            $subject_id       Optional subject row ID.
	 * @param string|null         $amount           Optional exact decimal amount.
	 * @param string|null         $currency         Optional ISO currency code.
	 * @param string              $reason           Staff-provided explanation.
	 * @param array<string,mixed> $metadata         Safe action context.
	 */
	public function record_action(
		int $actor_user_id,
		int $customer_user_id,
		string $action,
		string $reference,
		string $subject_type,
		?int $subject_id,
		?string $amount,
		?string $currency,
		string $reason,
		array $metadata = array()
	): int {
		global $wpdb;

		// An idempotent retry intentionally reaches the unique reference key. Suppress
		// only that low-level duplicate log, then resolve the committed audit row.
		$previous_error_mode = $wpdb->suppress_errors();
		$inserted            = $wpdb->insert(
			$this->tables->administration_actions(),
			array(
				'actor_user_id'    => $actor_user_id,
				'customer_user_id' => $customer_user_id,
				'action'           => $action,
				'reference_key'    => $reference,
				'subject_type'     => $subject_type,
				'subject_id'       => $subject_id,
				'amount'           => $amount,
				'currency'         => $currency,
				'reason'           => $reason,
				'metadata'         => wp_json_encode( $metadata ),
				'created_at_gmt'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $previous_error_mode );
		if ( false === $inserted ) {
			$sql         = $wpdb->prepare(
				"SELECT id FROM {$this->tables->administration_actions()} WHERE reference_key = %s LIMIT 1",
				$reference
			);
			$existing_id = $wpdb->get_var( $sql );
			if ( is_numeric( $existing_id ) ) {
				return (int) $existing_id;
			}
			throw new RuntimeException( 'The customer promotion action could not be audited.' );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Load all current balances for one customer page in one query.
	 *
	 * @param int[] $user_ids WordPress user IDs on the current page.
	 * @return array<int,array<int,array{currency:string,balance:string}>>
	 */
	private function credit_totals( array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
		$sql          = $wpdb->prepare(
			"SELECT wp_user_id, currency, balance FROM {$this->tables->credit_accounts()}
			WHERE wp_user_id IN ({$placeholders}) ORDER BY wp_user_id, currency",
			...$user_ids
		);
		$rows         = $wpdb->get_results( $sql, ARRAY_A );
		$totals       = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$totals[ (int) $row['wp_user_id'] ][] = array(
				'currency' => (string) $row['currency'],
				'balance'  => (string) $row['balance'],
			);
		}

		return $totals;
	}

	/**
	 * Load campaign usage aggregates for one customer page in one grouped query.
	 *
	 * @param int[] $user_ids WordPress user IDs on the current page.
	 * @return array<int,array{redemptions:int,coupons:int,discounts:array<int,array{currency:string,amount:string}>}>
	 */
	private function usage_totals( array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
		$sql          = $wpdb->prepare(
			"SELECT c.wp_user_id, u.currency, COUNT(u.id) AS redemptions,
				COUNT(DISTINCT u.coupon_id) AS coupons, COALESCE(SUM(u.discount_amount), 0) AS discount_amount
			FROM {$this->tables->customers()} c
			INNER JOIN {$this->tables->usages()} u ON u.customer_id = c.id AND u.status IN ('consumed', 'restored')
			WHERE c.wp_user_id IN ({$placeholders})
			GROUP BY c.wp_user_id, u.currency",
			...$user_ids
		);
		$rows         = $wpdb->get_results( $sql, ARRAY_A );
		$totals       = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$user_id = (int) $row['wp_user_id'];
			if ( ! isset( $totals[ $user_id ] ) ) {
				$totals[ $user_id ] = array(
					'redemptions' => 0,
					'coupons'     => 0,
					'discounts'   => array(),
				);
			}
			$totals[ $user_id ]['redemptions'] += (int) $row['redemptions'];
			$totals[ $user_id ]['coupons']     += (int) $row['coupons'];
			$totals[ $user_id ]['discounts'][]  = array(
				'currency' => (string) $row['currency'],
				'amount'   => (string) $row['discount_amount'],
			);
		}

		return $totals;
	}

	/**
	 * Return bounded, campaign-named coupon usage for one customer.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function customer_usages( int $user_id ): array {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT u.id, u.order_id, u.coupon_code, u.status, u.discount_amount, u.currency,
				u.created_at_gmt, campaign.id AS campaign_id, campaign.name AS campaign_name
			FROM {$this->tables->customers()} customer
			INNER JOIN {$this->tables->usages()} u ON u.customer_id = customer.id
			INNER JOIN {$this->tables->campaigns()} campaign ON campaign.id = u.campaign_id
			WHERE customer.wp_user_id = %d
			ORDER BY u.id DESC LIMIT %d",
			$user_id,
			self::DETAIL_LIMIT
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * Return the latest bounded staff actions for one customer.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function customer_actions( int $user_id ): array {
		global $wpdb;
		$sql  = $wpdb->prepare(
			"SELECT id, actor_user_id, action, subject_type, subject_id, amount, currency, reason, metadata, created_at_gmt
			FROM {$this->tables->administration_actions()}
			WHERE customer_user_id = %d ORDER BY id DESC LIMIT %d",
			$user_id,
			self::DETAIL_LIMIT
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}
}
