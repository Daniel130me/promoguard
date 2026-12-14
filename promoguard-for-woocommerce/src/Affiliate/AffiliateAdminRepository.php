<?php
/**
 * Bounded affiliate administration queries.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;

/** Reads operational queues in three bounded queries with no per-row lookups. */
final class AffiliateAdminRepository {
	private const LIMIT = 50;

	public function __construct( private readonly TableNames $tables ) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() );
	}

	/** @return array{affiliates: array<int, mixed>, commissions: array<int, mixed>, withdrawals: array<int, mixed>} */
	public function queues(): array {
		global $wpdb;
		$users       = $wpdb->users;
		$affiliates  = $this->tables->affiliates();
		$commissions = $this->tables->affiliate_commissions();
		$withdrawals = $this->tables->affiliate_withdrawals();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- All identifiers are plugin or WordPress-owned table names.
		$affiliate_sql  = "SELECT a.uuid,a.wp_user_id,a.status,a.website_url,a.promotion_plan,a.rejection_reason,a.created_at_gmt,u.display_name,u.user_email FROM {$affiliates} a LEFT JOIN {$users} u ON u.ID=a.wp_user_id ORDER BY FIELD(a.status,'pending','approved','suspended','rejected','archived'),a.id DESC LIMIT " . self::LIMIT;
		$commission_sql = "SELECT c.uuid,c.order_id,c.currency,c.current_amount,c.status,c.review_status,c.version,c.created_at_gmt,a.wp_user_id,u.display_name FROM {$commissions} c INNER JOIN {$affiliates} a ON a.id=c.affiliate_id LEFT JOIN {$users} u ON u.ID=a.wp_user_id ORDER BY FIELD(c.review_status,'awaiting','none','confirmed','rejected'),c.id DESC LIMIT " . self::LIMIT;
		$withdrawal_sql = "SELECT w.uuid,w.method,w.amount,w.currency,w.status,w.version,w.bank_country,w.bank_label,w.bank_last_four,w.bank_reference,w.reason,w.requested_at_gmt,a.wp_user_id,u.display_name FROM {$withdrawals} w INNER JOIN {$affiliates} a ON a.id=w.affiliate_id LEFT JOIN {$users} u ON u.ID=a.wp_user_id ORDER BY FIELD(w.status,'requested','approved','completed','rejected','cancelled'),w.id DESC LIMIT " . self::LIMIT;
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Bounded operational queue.
		$affiliate_rows = $wpdb->get_results( $affiliate_sql, ARRAY_A );
		$affiliate_rows = is_array( $affiliate_rows ) ? $affiliate_rows : array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Bounded operational queue.
		$commission_rows = $wpdb->get_results( $commission_sql, ARRAY_A );
		$commission_rows = is_array( $commission_rows ) ? $commission_rows : array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Bounded operational queue.
		$withdrawal_rows = $wpdb->get_results( $withdrawal_sql, ARRAY_A );
		$withdrawal_rows = is_array( $withdrawal_rows ) ? $withdrawal_rows : array();

		return array(
			'affiliates'  => $affiliate_rows,
			'commissions' => $commission_rows,
			'withdrawals' => $withdrawal_rows,
		);
	}
}
