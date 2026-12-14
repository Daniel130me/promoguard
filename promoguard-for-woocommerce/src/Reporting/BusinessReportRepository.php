<?php
/**
 * Indexed business-report persistence.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Reporting;

use PromoGuard\Support\TableNames;
use RuntimeException;

/** Aggregates immutable coupon and store-credit events without scanning orders. */
final class BusinessReportRepository implements BusinessReportStore {
	private const MAX_ACTIVITY_SIZE = 100;
	private const MAX_CUSTOMER_PAGE = 1000;
	private const MAX_PAGE_SIZE     = 50;

	/**
	 * Configure site-scoped table names.
	 *
	 * @param TableNames $tables Site-scoped plugin table names.
	 */
	public function __construct( private readonly TableNames $tables ) {}

	/** Build the repository for the active WordPress site. */
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/**
	 * Aggregate promotion movements by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	public function financials( BusinessReportFilter $filter ): array {
		global $wpdb;

		$credit_conditions = $this->credit_conditions( $filter, 'created_at_gmt' );
		if ( null !== $filter->campaign_id ) {
			$credit_conditions['sql'][] = '1 = 0';
		}
		$consumed_conditions = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$restored_conditions = $this->usage_conditions( $filter, 'u.restored_at_gmt' );
		$transactions        = $this->tables->credit_transactions();
		$usages              = $this->tables->usages();
		$customers           = $this->tables->customers();

		$sql    = "SELECT currency,
			SUM(credit_issued) AS credit_issued,
			SUM(credit_used) AS credit_used,
			SUM(credit_refunded) AS credit_refunded,
			SUM(credit_withdrawn) AS credit_withdrawn,
			SUM(coupon_cost) AS coupon_cost,
			SUM(coupon_refunded) AS coupon_refunded,
			SUM(coupon_cost) - SUM(coupon_refunded) AS net_coupon_cost,
			SUM(credit_used) - SUM(credit_refunded) AS net_credit_cost,
			SUM(coupon_cost) - SUM(coupon_refunded) + SUM(credit_used) - SUM(credit_refunded) AS total_promotion_cost,
			SUM(coupon_redemptions) AS coupon_redemptions
		FROM (
			SELECT currency,
				SUM(CASE WHEN type IN ('signup_bonus', 'admin_grant', 'spend_reward') AND amount > 0 THEN amount ELSE 0 END) AS credit_issued,
				SUM(CASE WHEN type = 'redemption' AND amount < 0 THEN -amount ELSE 0 END) AS credit_used,
				SUM(CASE WHEN type = 'refund_restore' AND amount > 0 THEN amount ELSE 0 END) AS credit_refunded,
				SUM(CASE WHEN type IN ('admin_withdraw', 'spend_reward_reversal', 'spend_reward_recovery') AND amount < 0 THEN -amount ELSE 0 END) AS credit_withdrawn,
				0 AS coupon_cost, 0 AS coupon_refunded, 0 AS coupon_redemptions
			FROM {$transactions}
			WHERE " . implode( ' AND ', $credit_conditions['sql'] ) . '
			GROUP BY currency
			UNION ALL
			SELECT u.currency, 0, 0, 0, 0, SUM(u.discount_amount), 0, COUNT(u.id)
			FROM ' . $usages . ' u
			INNER JOIN ' . $customers . " customer ON customer.id = u.customer_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $consumed_conditions['sql'] ) . '
			GROUP BY u.currency
			UNION ALL
			SELECT u.currency, 0, 0, 0, 0, 0, SUM(u.discount_amount), 0
			FROM ' . $usages . ' u
			INNER JOIN ' . $customers . " customer ON customer.id = u.customer_id
			WHERE u.status = 'restored' AND " . implode( ' AND ', $restored_conditions['sql'] ) . '
			GROUP BY u.currency
		) facts GROUP BY currency ORDER BY currency ASC';
		$values = array_merge( $credit_conditions['values'], $consumed_conditions['values'], $restored_conditions['values'] );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table identifiers and SQL fragments are repository-owned; every value uses a placeholder.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One date-indexed aggregate replaces per-customer and per-campaign reads.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Business report totals could not be loaded.' );

		return $this->rows( $rows, 'Business report totals could not be loaded.' );
	}

	/**
	 * Aggregate current store-credit liabilities by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	public function liabilities( BusinessReportFilter $filter ): array {
		if ( null !== $filter->campaign_id ) {
			return array();
		}

		global $wpdb;
		$accounts     = $this->tables->credit_accounts();
		$reservations = $this->tables->credit_reservations();
		$conditions   = array();
		$values       = array();
		if ( null !== $filter->currency ) {
			$conditions[] = 'account.currency = %s';
			$values[]     = $filter->currency;
		}
		if ( null !== $filter->customer_id ) {
			$conditions[] = 'account.wp_user_id = %d';
			$values[]     = $filter->customer_id;
		}
		$where_sql = array() === $conditions ? '' : ' WHERE ' . implode( ' AND ', $conditions );
		$sql       = "SELECT account.currency,
			COALESCE(SUM(account.balance), 0) AS outstanding_credit,
			COALESCE(SUM(reserved.amount), 0) AS reserved_credit,
			COALESCE(SUM(account.balance), 0) - COALESCE(SUM(reserved.amount), 0) AS available_credit
		FROM {$accounts} account
		LEFT JOIN (
			SELECT account_id, SUM(amount) AS amount FROM {$reservations}
			WHERE status = 'reserved' GROUP BY account_id
		) reserved ON reserved.account_id = account.id{$where_sql}
		GROUP BY account.currency ORDER BY account.currency ASC";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned identifiers; optional currency is prepared.
		$prepared = array() === $values ? $sql : $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Current liability is one grouped account/reservation read.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Store-credit liability totals could not be loaded.' );

		return $this->rows( $rows, 'Store-credit liability totals could not be loaded.' );
	}

	/**
	 * Aggregate daily promotion movements.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	public function trend( BusinessReportFilter $filter ): array {
		global $wpdb;

		$credit_conditions = $this->credit_conditions( $filter, 'created_at_gmt' );
		if ( null !== $filter->campaign_id ) {
			$credit_conditions['sql'][] = '1 = 0';
		}
		$consumed_conditions = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$restored_conditions = $this->usage_conditions( $filter, 'u.restored_at_gmt' );
		$transactions        = $this->tables->credit_transactions();
		$usages              = $this->tables->usages();
		$customers           = $this->tables->customers();
		$sql                 = "SELECT activity_date, currency,
			SUM(credit_used) AS credit_used, SUM(credit_refunded) AS credit_refunded,
			SUM(coupon_cost) AS coupon_cost, SUM(coupon_refunded) AS coupon_refunded
		FROM (
			SELECT DATE(created_at_gmt) activity_date, currency,
				SUM(CASE WHEN type = 'redemption' AND amount < 0 THEN -amount ELSE 0 END) credit_used,
				SUM(CASE WHEN type = 'refund_restore' AND amount > 0 THEN amount ELSE 0 END) credit_refunded,
				0 coupon_cost, 0 coupon_refunded
			FROM {$transactions} WHERE " . implode( ' AND ', $credit_conditions['sql'] ) . '
			GROUP BY DATE(created_at_gmt), currency
			UNION ALL
			SELECT DATE(u.consumed_at_gmt), u.currency, 0, 0, SUM(u.discount_amount), 0
			FROM ' . $usages . ' u INNER JOIN ' . $customers . " customer ON customer.id = u.customer_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $consumed_conditions['sql'] ) . '
			GROUP BY DATE(u.consumed_at_gmt), u.currency
			UNION ALL
			SELECT DATE(u.restored_at_gmt), u.currency, 0, 0, 0, SUM(u.discount_amount)
			FROM ' . $usages . ' u INNER JOIN ' . $customers . " customer ON customer.id = u.customer_id
			WHERE u.status = 'restored' AND " . implode( ' AND ', $restored_conditions['sql'] ) . '
			GROUP BY DATE(u.restored_at_gmt), u.currency
		) daily GROUP BY activity_date, currency ORDER BY activity_date ASC, currency ASC';
		$values              = array_merge( $credit_conditions['values'], $consumed_conditions['values'], $restored_conditions['values'] );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned query; filter values are prepared.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Bounded date-indexed daily aggregation.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Promotion trend could not be loaded.' );

		return $this->rows( $rows, 'Promotion trend could not be loaded.' );
	}

	/**
	 * Count customers and orders reached by currency.
	 *
	 * @param BusinessReportFilter $filter Validated report filters.
	 */
	public function reach( BusinessReportFilter $filter ): array {
		global $wpdb;
		$usage  = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$credit = array(
			'sql'    => array( 'r.consumed_at_gmt >= %s', 'r.consumed_at_gmt < %s', 'r.status = %s' ),
			'values' => array( $filter->database_start(), $filter->database_end(), 'consumed' ),
		);
		if ( null !== $filter->currency ) {
			$credit['sql'][]    = 'r.currency = %s';
			$credit['values'][] = $filter->currency;
		}
		if ( null !== $filter->customer_id ) {
			$credit['sql'][]    = 'r.wp_user_id = %d';
			$credit['values'][] = $filter->customer_id;
		}
		if ( null !== $filter->campaign_id ) {
			$credit['sql'][] = '1 = 0';
		}
		$sql    = 'SELECT currency, COUNT(DISTINCT customer_user_id) unique_customers,
			COUNT(DISTINCT order_id) assisted_orders FROM (
			SELECT u.currency, customer.wp_user_id customer_user_id, u.order_id
			FROM ' . $this->tables->usages() . ' u
			INNER JOIN ' . $this->tables->customers() . " customer ON customer.id = u.customer_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $usage['sql'] ) . '
			UNION ALL
			SELECT r.currency, r.wp_user_id, r.order_id FROM ' . $this->tables->credit_reservations() . ' r
			WHERE ' . implode( ' AND ', $credit['sql'] ) . '
		) reached GROUP BY currency ORDER BY currency ASC';
		$values = array_merge( $usage['values'], $credit['values'] );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned union; all values are prepared.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One grouped union deduplicates customers and mixed-promotion orders.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Promotion reach could not be loaded.' );

		$result = array();
		foreach ( $this->rows( $rows, 'Promotion reach could not be loaded.' ) as $row ) {
			$result[] = array(
				'currency'         => (string) ( $row['currency'] ?? '' ),
				'unique_customers' => (int) ( $row['unique_customers'] ?? 0 ),
				'assisted_orders'  => (int) ( $row['assisted_orders'] ?? 0 ),
			);
		}

		return $result;
	}

	/**
	 * Return an ascending bounded page of assisted order IDs.
	 *
	 * @param BusinessReportFilter $filter         Validated report filters.
	 * @param int                  $after_order_id Exclusive order cursor.
	 * @param int                  $limit          Maximum result count.
	 */
	public function order_ids_after( BusinessReportFilter $filter, int $after_order_id, int $limit ): array {
		global $wpdb;
		$limit                        = max( 1, min( 100, $limit ) );
		$usage_conditions             = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$usage_conditions['sql'][]    = 'u.order_id > %d';
		$usage_conditions['values'][] = max( 0, $after_order_id );
		$credit_conditions            = array(
			'sql'    => array( 'r.consumed_at_gmt >= %s', 'r.consumed_at_gmt < %s', 'r.status = %s', 'r.order_id > %d' ),
			'values' => array( $filter->database_start(), $filter->database_end(), 'consumed', max( 0, $after_order_id ) ),
		);
		if ( null !== $filter->currency ) {
			$credit_conditions['sql'][]    = 'r.currency = %s';
			$credit_conditions['values'][] = $filter->currency;
		}
		if ( null !== $filter->customer_id ) {
			$credit_conditions['sql'][]    = 'r.wp_user_id = %d';
			$credit_conditions['values'][] = $filter->customer_id;
		}
		if ( null !== $filter->campaign_id ) {
			$credit_conditions['sql'][] = '1 = 0';
		}
		$sql    = 'SELECT order_id FROM (
			SELECT u.order_id FROM ' . $this->tables->usages() . ' u
			INNER JOIN ' . $this->tables->customers() . " customer ON customer.id = u.customer_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $usage_conditions['sql'] ) . '
			UNION
			SELECT r.order_id FROM ' . $this->tables->credit_reservations() . ' r WHERE ' . implode( ' AND ', $credit_conditions['sql'] ) .
			') orders ORDER BY order_id ASC LIMIT %d';
		$values = array_merge( $usage_conditions['values'], $credit_conditions['values'], array( $limit ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned identifiers and fragments; values are prepared.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Cursor-bounded distinct order page.
		$ids = $wpdb->get_col( $prepared );
		$this->assert_no_database_error( 'Assisted order identifiers could not be loaded.' );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Return one bounded customer-performance page.
	 *
	 * @param BusinessReportFilter $filter   Validated report filters.
	 * @param int                  $page     One-based page number.
	 * @param int                  $per_page Maximum rows per page.
	 */
	public function customers( BusinessReportFilter $filter, int $page, int $per_page ): array {
		global $wpdb;
		$page               = max( 1, min( self::MAX_CUSTOMER_PAGE, $page ) );
		$per_page           = max( 1, min( self::MAX_PAGE_SIZE, $per_page ) );
		$limit              = $per_page + 1;
		$offset             = ( $page - 1 ) * $per_page;
		$credit             = $this->credit_conditions( $filter, 'created_at_gmt' );
		$usage              = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$accounts           = $this->tables->credit_accounts();
		$txns               = $this->tables->credit_transactions();
		$usages             = $this->tables->usages();
		$customers          = $this->tables->customers();
		$account_conditions = array();
		$account_values     = array();
		if ( null !== $filter->currency ) {
			$account_conditions[] = 'currency = %s';
			$account_values[]     = $filter->currency;
		}
		if ( null !== $filter->customer_id ) {
			$account_conditions[] = 'wp_user_id = %d';
			$account_values[]     = $filter->customer_id;
		}
		if ( null !== $filter->campaign_id ) {
			$account_conditions[] = '1 = 0';
			$credit['sql'][]      = '1 = 0';
		}
		$account_where = array() === $account_conditions ? '' : ' WHERE ' . implode( ' AND ', $account_conditions );
		$sql           = "SELECT facts.wp_user_id, user.display_name, user.user_email, facts.currency,
			SUM(facts.outstanding_credit) outstanding_credit,
			SUM(facts.credit_used) credit_used, SUM(facts.credit_refunded) credit_refunded,
			SUM(facts.coupon_cost) coupon_cost, SUM(facts.coupon_redemptions) coupon_redemptions
		FROM (
			SELECT wp_user_id, currency, balance outstanding_credit, 0 credit_used, 0 credit_refunded, 0 coupon_cost, 0 coupon_redemptions
			FROM {$accounts}{$account_where}
			UNION ALL
			SELECT wp_user_id, currency, 0,
				SUM(CASE WHEN type = 'redemption' AND amount < 0 THEN -amount ELSE 0 END),
				SUM(CASE WHEN type = 'refund_restore' AND amount > 0 THEN amount ELSE 0 END), 0, 0
			FROM {$txns} WHERE " . implode( ' AND ', $credit['sql'] ) . '
			GROUP BY wp_user_id, currency
			UNION ALL
			SELECT customer.wp_user_id, u.currency, 0, 0, 0, SUM(u.discount_amount), COUNT(u.id)
			FROM ' . $usages . ' u INNER JOIN ' . $customers . " customer ON customer.id = u.customer_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $usage['sql'] ) . '
			GROUP BY customer.wp_user_id, u.currency
		) facts INNER JOIN ' . $wpdb->users . ' user ON user.ID = facts.wp_user_id
		GROUP BY facts.wp_user_id, user.display_name, user.user_email, facts.currency
		ORDER BY (SUM(facts.credit_used) + SUM(facts.coupon_cost)) DESC, facts.wp_user_id ASC
		LIMIT %d OFFSET %d';
		$values        = array_merge( $account_values, $credit['values'], $usage['values'], array( $limit, $offset ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned query and WordPress users table; values are prepared.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One bounded grouped customer-performance page avoids N+1 reads.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Customer promotion report could not be loaded.' );
		$rows     = $this->rows( $rows, 'Customer promotion report could not be loaded.' );
		$has_next = count( $rows ) > $per_page;

		return array(
			'items'        => array_slice( $rows, 0, $per_page ),
			'page'         => $page,
			'has_previous' => $page > 1,
			'has_next'     => $has_next,
		);
	}

	/**
	 * Return one cursor-bounded page of unified activity.
	 *
	 * @param BusinessReportFilter                                     $filter Validated report filters.
	 * @param array{event_at:string,source_rank:int,event_id:int}|null $cursor Exclusive event cursor.
	 * @param int                                                      $limit  Maximum result count.
	 * @return array{items:array<int,array<string,mixed>>,has_more:bool,cursor:array{event_at:string,source_rank:int,event_id:int}|null}
	 */
	public function activity( BusinessReportFilter $filter, ?array $cursor, int $limit ): array {
		global $wpdb;
		$limit          = max( 1, min( self::MAX_ACTIVITY_SIZE, $limit ) );
		$credit         = $this->credit_conditions( $filter, 't.created_at_gmt' );
		$usage_consumed = $this->usage_conditions( $filter, 'u.consumed_at_gmt' );
		$usage_restored = $this->usage_conditions( $filter, 'u.restored_at_gmt' );
		$action         = array(
			'sql'    => array( 'a.created_at_gmt >= %s', 'a.created_at_gmt < %s' ),
			'values' => array( $filter->database_start(), $filter->database_end() ),
		);
		$decision       = array(
			'sql'    => array( 'd.created_at_gmt >= %s', 'd.created_at_gmt < %s', 'd.decision = %s' ),
			'values' => array( $filter->database_start(), $filter->database_end(), 'denied' ),
		);
		$spend_order    = array(
			'sql'    => array( 'so.last_evaluated_at_gmt >= %s', 'so.last_evaluated_at_gmt < %s' ),
			'values' => array( $filter->database_start(), $filter->database_end() ),
		);
		$spend_rule     = array(
			'sql'    => array( 'sr.created_at_gmt >= %s', 'sr.created_at_gmt < %s' ),
			'values' => array( $filter->database_start(), $filter->database_end() ),
		);
		if ( null !== $filter->customer_id ) {
			$action['sql'][]         = 'a.customer_user_id = %d';
			$action['values'][]      = $filter->customer_id;
			$decision['sql'][]       = 'decision_customer.wp_user_id = %d';
			$decision['values'][]    = $filter->customer_id;
			$spend_order['sql'][]    = 'so.wp_user_id = %d';
			$spend_order['values'][] = $filter->customer_id;
			$spend_rule['sql'][]     = '1 = 0';
		}
		if ( null !== $filter->currency ) {
			$action['sql'][]         = '(a.currency = %s OR a.currency IS NULL)';
			$action['values'][]      = $filter->currency;
			$spend_order['sql'][]    = 'so.currency = %s';
			$spend_order['values'][] = $filter->currency;
			$spend_rule['sql'][]     = 'sr.currency = %s';
			$spend_rule['values'][]  = $filter->currency;
		}
		if ( null !== $filter->campaign_id ) {
			$credit['sql'][]      = '1 = 0';
			$action['sql'][]      = '1 = 0';
			$decision['sql'][]    = 'd.campaign_id = %d';
			$decision['values'][] = $filter->campaign_id;
			$spend_order['sql'][] = '1 = 0';
			$spend_rule['sql'][]  = '1 = 0';
		}
		$transactions = $this->tables->credit_transactions();
		$usages       = $this->tables->usages();
		$customers    = $this->tables->customers();
		$campaigns    = $this->tables->campaigns();
		$actions      = $this->tables->administration_actions();
		$decisions    = $this->tables->decisions();
		$spend_orders = $this->tables->spend_reward_orders();
		$spend_rules  = $this->tables->spend_reward_rules();
		$sql          = "SELECT * FROM (
			SELECT t.created_at_gmt event_at, 4 source_rank, t.id event_id,
				CONCAT('credit_', t.type) event_type, t.wp_user_id customer_user_id,
				CASE WHEN t.reference_key LIKE 'order:%' THEN CAST(SUBSTRING_INDEX(t.reference_key, ':', -1) AS UNSIGNED) ELSE NULL END order_id,
				NULL campaign_id, NULL campaign_name, NULL coupon_code, t.amount, t.currency,
				t.reference_key reference, t.description, t.type status
			FROM {$transactions} t WHERE " . implode( ' AND ', $credit['sql'] ) .
			" UNION ALL
			SELECT so.last_evaluated_at_gmt, 6, so.id, 'spend_reward_contribution', so.wp_user_id,
				so.order_id, NULL, CONCAT('Spend reward rule v', sr.version), NULL, so.net_qualifying, so.currency,
				CONCAT('spend-order:',so.order_id), 'Qualifying spend recalculated', so.order_status
			FROM {$spend_orders} so INNER JOIN {$spend_rules} sr ON sr.id=so.rule_id
			WHERE " . implode( ' AND ', $spend_order['sql'] ) .
			" UNION ALL
			SELECT sr.created_at_gmt, 5, sr.id, 'spend_reward_rule_changed', 0,
				NULL, NULL, CONCAT('Spend reward rule v',sr.version), NULL, sr.reward_amount, sr.currency,
				sr.uuid, sr.change_reason, sr.status
			FROM {$spend_rules} sr WHERE " . implode( ' AND ', $spend_rule['sql'] ) .
			" UNION ALL
			SELECT u.consumed_at_gmt, 3, u.id, 'coupon_consumed', customer.wp_user_id,
				u.order_id, u.campaign_id, campaign.name, u.coupon_code,
				u.discount_amount, u.currency, CONCAT('usage:', u.id), 'Campaign coupon used', 'consumed'
			FROM {$usages} u
			INNER JOIN {$customers} customer ON customer.id = u.customer_id
			INNER JOIN {$campaigns} campaign ON campaign.id = u.campaign_id
			WHERE u.status IN ('consumed', 'restored') AND " . implode( ' AND ', $usage_consumed['sql'] ) .
			" UNION ALL
			SELECT u.restored_at_gmt, 2, u.id, 'coupon_restored', customer.wp_user_id,
				u.order_id, u.campaign_id, campaign.name, u.coupon_code,
				-u.discount_amount, u.currency, CONCAT('usage:', u.id), 'Campaign coupon restored', 'restored'
			FROM {$usages} u
			INNER JOIN {$customers} customer ON customer.id = u.customer_id
			INNER JOIN {$campaigns} campaign ON campaign.id = u.campaign_id
			WHERE u.status = 'restored' AND " . implode( ' AND ', $usage_restored['sql'] ) .
			" UNION ALL
			SELECT a.created_at_gmt, 1, a.id, CONCAT('staff_', a.action), a.customer_user_id,
				NULL, NULL, NULL, NULL, a.amount, a.currency, a.reference_key, a.reason, a.action
			FROM {$actions} a
			WHERE a.action NOT IN ('credit_grant', 'credit_withdraw') AND " . implode( ' AND ', $action['sql'] ) .
			" UNION ALL
			SELECT d.created_at_gmt, 0, d.id, 'coupon_denied', decision_customer.wp_user_id,
				d.order_id, d.campaign_id, decision_campaign.name, d.coupon_code, NULL, NULL,
				d.request_id, COALESCE(d.admin_explanation, d.reason), d.reason
			FROM {$decisions} d
			LEFT JOIN {$customers} decision_customer ON decision_customer.id = d.customer_id
			LEFT JOIN {$campaigns} decision_campaign ON decision_campaign.id = d.campaign_id
			WHERE " . implode( ' AND ', $decision['sql'] ) .
			') events';
		$values       = array_merge( $credit['values'], $spend_order['values'], $spend_rule['values'], $usage_consumed['values'], $usage_restored['values'], $action['values'], $decision['values'] );
		if ( is_array( $cursor ) ) {
			$sql     .= ' WHERE (event_at, source_rank, event_id) < (%s, %d, %d)';
			$values[] = $cursor['event_at'];
			$values[] = $cursor['source_rank'];
			$values[] = $cursor['event_id'];
		}
		$sql     .= ' ORDER BY event_at DESC, source_rank DESC, event_id DESC LIMIT %d';
		$values[] = $limit + 1;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned union and table names; all filters are prepared.
		$prepared = $wpdb->prepare( $sql, ...$values );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Cursor-bounded unified audit page over indexed source ledgers.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );
		$this->assert_no_database_error( 'Promotion activity could not be loaded.' );
		$rows     = $this->rows( $rows, 'Promotion activity could not be loaded.' );
		$has_more = count( $rows ) > $limit;
		$rows     = array_slice( $rows, 0, $limit );
		$last     = array() === $rows ? null : $rows[ count( $rows ) - 1 ];

		return array(
			'items'    => $rows,
			'has_more' => $has_more,
			'cursor'   => $has_more && is_array( $last ) ? array(
				'event_at'    => (string) $last['event_at'],
				'source_rank' => (int) $last['source_rank'],
				'event_id'    => (int) $last['event_id'],
			) : null,
		);
	}

	/**
	 * Return report-ledger coverage facts.
	 *
	 * @throws RuntimeException When the database result is unavailable.
	 */
	public function health(): array {
		global $wpdb;
		$credit = $this->tables->credit_transactions();
		$usages = $this->tables->usages();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed aggregate over plugin-owned tables.
		$sql = "SELECT
			(SELECT COUNT(id) FROM {$credit}) credit_events,
			(SELECT MIN(created_at_gmt) FROM {$credit}) credit_earliest,
			(SELECT MAX(created_at_gmt) FROM {$credit}) credit_latest,
			(SELECT COUNT(id) FROM {$usages}) coupon_events,
			(SELECT MIN(created_at_gmt) FROM {$usages}) coupon_earliest,
			(SELECT MAX(updated_at_gmt) FROM {$usages}) coupon_latest";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Six scalar ledger-health facts in one request.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		$this->assert_no_database_error( 'Report data coverage could not be loaded.' );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'Report data coverage could not be loaded.' );
		}

		return $row;
	}

	/**
	 * Build safe store-credit transaction conditions.
	 *
	 * @param BusinessReportFilter $filter      Validated report filters.
	 * @param string               $date_column Repository-owned date column.
	 * @return array{sql:string[],values:array<int,int|string>}
	 */
	private function credit_conditions( BusinessReportFilter $filter, string $date_column ): array {
		$sql    = array( "{$date_column} >= %s", "{$date_column} < %s" );
		$values = array( $filter->database_start(), $filter->database_end() );
		if ( null !== $filter->currency ) {
			$sql[]    = 'currency = %s';
			$values[] = $filter->currency;
		}
		if ( null !== $filter->customer_id ) {
			$sql[]    = ( str_starts_with( $date_column, 't.' ) ? 't.' : '' ) . 'wp_user_id = %d';
			$values[] = $filter->customer_id;
		}

		return array(
			'sql'    => $sql,
			'values' => $values,
		);
	}

	/**
	 * Build safe coupon-usage conditions.
	 *
	 * @param BusinessReportFilter $filter      Validated report filters.
	 * @param string               $date_column Repository-owned date column.
	 * @return array{sql:string[],values:array<int,int|string>}
	 */
	private function usage_conditions( BusinessReportFilter $filter, string $date_column ): array {
		$sql    = array( "{$date_column} >= %s", "{$date_column} < %s" );
		$values = array( $filter->database_start(), $filter->database_end() );
		if ( null !== $filter->currency ) {
			$sql[]    = 'u.currency = %s';
			$values[] = $filter->currency;
		}
		if ( null !== $filter->campaign_id ) {
			$sql[]    = 'u.campaign_id = %d';
			$values[] = $filter->campaign_id;
		}
		if ( null !== $filter->customer_id ) {
			$sql[]    = 'customer.wp_user_id = %d';
			$values[] = $filter->customer_id;
		}

		return array(
			'sql'    => $sql,
			'values' => $values,
		);
	}

	/**
	 * Normalize a wpdb row result or fail with a fixed repository message.
	 *
	 * @param mixed  $rows    Raw wpdb result.
	 * @param string $message Fixed internal failure message.
	 * @return array<int,array<string,mixed>>
	 * @throws RuntimeException When wpdb did not return rows.
	 */
	private function rows( mixed $rows, string $message ): array {
		if ( ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed repository-owned messages are mapped at the REST boundary.
			throw new RuntimeException( $message );
		}

		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * Turn a wpdb query error into a fixed repository failure.
	 *
	 * @param string $message Fixed internal failure message.
	 * @throws RuntimeException When the most recent query failed.
	 */
	private function assert_no_database_error( string $message ): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed repository-owned messages are mapped at the REST boundary.
			throw new RuntimeException( $message );
		}
	}
}
