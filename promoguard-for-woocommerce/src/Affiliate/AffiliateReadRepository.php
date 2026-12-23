<?php
/**
 * Bounded affiliate-owned dashboard queries.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;

/** Builds the complete Affiliate Area model without per-row queries. */
final class AffiliateReadRepository {
	private const PAGE_SIZE = 10;

	public function __construct( private readonly TableNames $tables, private readonly LedgerRepository $ledger ) {}
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress(), LedgerRepository::from_wordpress() ); }

	/**
	 * Load the bounded account dashboard data set.
	 *
	 * @param array<string, mixed> $affiliate Affiliate record.
	 * @param array<string, int>   $pages     Requested history pages.
	 * @return array<string, mixed>
	 */
	public function dashboard( array $affiliate, array $pages ): array {
		$id = (int) $affiliate['id'];
		return array(
			'accounts'     => $this->ledger->accounts( $id ),
			'totals'       => $this->totals( $id ),
			'top_links'    => $this->top_links( $id ),
			'commissions'  => $this->commissions( $id, max( 1, (int) ( $pages['commissions'] ?? 1 ) ) ),
			'withdrawals'  => $this->withdrawals( $id, max( 1, (int) ( $pages['withdrawals'] ?? 1 ) ) ),
			'customers'    => $this->customers( $id, max( 1, (int) ( $pages['customers'] ?? 1 ) ) ),
			'next_release' => $this->next_release( $id ),
		);
	}

	/**
	 * The earliest scheduled release: its date and everything due on that day.
	 *
	 * @return array{at: string, amount: string, currency: string}|null
	 */
	private function next_release( int $affiliate_id ): ?array {
		global $wpdb;
		$table = $this->tables->affiliate_commissions();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed owned lookup.
		$first = $wpdb->get_row( $wpdb->prepare( "SELECT release_at_gmt, currency FROM %i WHERE affiliate_id=%d AND status='pending' AND release_at_gmt IS NOT NULL ORDER BY release_at_gmt ASC LIMIT 1", $table, $affiliate_id ), ARRAY_A );
		if ( ! is_array( $first ) ) {
			return null;
		}
		$day = substr( (string) $first['release_at_gmt'], 0, 10 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed owned aggregate.
		$amount = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(current_amount),0) FROM %i WHERE affiliate_id=%d AND status='pending' AND currency=%s AND release_at_gmt >= %s AND release_at_gmt < %s", $table, $affiliate_id, $first['currency'], $day . ' 00:00:00', gmdate( 'Y-m-d', (int) strtotime( $day . ' +1 day' ) ) . ' 00:00:00' ) );
		return array(
			'at'       => (string) $first['release_at_gmt'],
			'amount'   => (string) $amount,
			'currency' => (string) $first['currency'],
		);
	}

	/** @return array<string, int> */
	private function totals( int $affiliate_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed lifetime aggregate.
		$clicks = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(clicks),0) FROM %i WHERE affiliate_id=%d', $this->tables->affiliate_link_totals(), $affiliate_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed referred-customer count.
		$customers = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE affiliate_id=%d', $this->tables->affiliate_customers(), $affiliate_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed completed-referral count.
		$orders = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE affiliate_id=%d AND status IN ('available','refunded')", $this->tables->affiliate_commissions(), $affiliate_id ) );
		return array(
			'clicks'           => (int) $clicks,
			'customers'        => (int) $customers,
			'completed_orders' => (int) $orders,
		);
	}

	/** @return array<int, mixed> */
	private function top_links( int $affiliate_id ): array {
		global $wpdb;
		$totals = $this->tables->affiliate_link_totals();
		$links  = $this->tables->affiliate_links();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned tables; indexed value is prepared.
		$sql = $wpdb->prepare( "SELECT l.canonical_url,t.clicks FROM {$totals} t INNER JOIN {$links} l ON l.id=t.link_id WHERE t.affiliate_id=%d ORDER BY t.clicks DESC,t.link_id ASC LIMIT 5", $affiliate_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Bounded indexed ranking.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array{items: array<int, mixed>, page: int, pages: int, total: int} */
	private function commissions( int $affiliate_id, int $page ): array {
		global $wpdb;
		$table  = $this->tables->affiliate_commissions();
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed owned count.
		$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE affiliate_id=%d', $table, $affiliate_id ) );
		$page   = min( $page, max( 1, (int) ceil( $total / self::PAGE_SIZE ) ) );
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded owned history page.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT uuid,order_id,currency,original_amount,current_amount,status,review_status,release_at_gmt,created_at_gmt FROM %i WHERE affiliate_id=%d ORDER BY id DESC LIMIT %d OFFSET %d', $table, $affiliate_id, self::PAGE_SIZE, $offset ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		return array(
			'items' => $rows,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / self::PAGE_SIZE ) ),
			'total' => $total,
		);
	}

	/** @return array{items: array<int, mixed>, page: int, pages: int, total: int} */
	private function withdrawals( int $affiliate_id, int $page ): array {
		global $wpdb;
		$table = $this->tables->affiliate_withdrawals();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed owned count.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE affiliate_id=%d', $table, $affiliate_id ) );
		$page  = min( $page, max( 1, (int) ceil( $total / self::PAGE_SIZE ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded masked withdrawal page.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT uuid,method,amount,currency,status,version,bank_country,bank_label,bank_last_four,bank_reference,reason,requested_at_gmt,closed_at_gmt FROM %i WHERE affiliate_id=%d ORDER BY id DESC LIMIT %d OFFSET %d', $table, $affiliate_id, self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		return array(
			'items' => $rows,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / self::PAGE_SIZE ) ),
			'total' => $total,
		);
	}

	/** @return array{items: list<array<string, mixed>>, page: int, pages: int} */
	private function customers( int $affiliate_id, int $page ): array {
		global $wpdb;
		$table = $this->tables->affiliate_customers();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed owned count.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE affiliate_id=%d', $table, $affiliate_id ) );
		$page  = min( $page, max( 1, (int) ceil( $total / self::PAGE_SIZE ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded customer-ID page.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT wp_user_id,created_at_gmt FROM %i WHERE affiliate_id=%d ORDER BY created_at_gmt DESC LIMIT %d OFFSET %d', $table, $affiliate_id, self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		if ( array() === $rows ) {
			return array(
				'items' => array(),
				'page'  => $page,
				'pages' => max( 1, (int) ceil( $total / self::PAGE_SIZE ) ),
				'total' => $total,
			);
		}
		$users   = get_users(
			array(
				'include' => array_map( static fn ( array $row ): int => (int) $row['wp_user_id'], $rows ),
				'fields'  => array( 'ID', 'display_name', 'user_email' ),
				'orderby' => 'include',
			)
		);
		$indexed = array();
		foreach ( $users as $user ) {
			$indexed[ (int) $user->ID ] = $user; }
		$items = array();
		foreach ( $rows as $row ) {
			$user = $indexed[ (int) $row['wp_user_id'] ] ?? null;
			if ( ! $user ) {
				continue; }
			$items[] = array(
				'name'           => self::mask_name( $user->display_name ),
				'email'          => self::mask_email( $user->user_email ),
				'created_at_gmt' => $row['created_at_gmt'],
			);
		}
		return array(
			'items' => $items,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / self::PAGE_SIZE ) ),
			'total' => $total,
		);
	}

	private static function mask_name( string $name ): string {
		$name = trim( $name );
		return '' === $name ? __( 'Customer', 'promoguard-for-woocommerce' ) : mb_substr( $name, 0, 1 ) . str_repeat( '•', max( 2, min( 8, mb_strlen( $name ) - 1 ) ) );
	}

	private static function mask_email( string $email ): string {
		$parts = explode( '@', $email, 2 );
		return 2 === count( $parts ) ? mb_substr( $parts[0], 0, 1 ) . '•••@' . $parts[1] : '•••';
	}
}
