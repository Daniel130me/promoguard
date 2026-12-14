<?php
/**
 * Affiliate personal-data export, erasure, and retention.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;
use Throwable;

/** Keeps affiliate privacy behavior explicit while preserving financial audit records. */
final class AffiliatePrivacy {
	public const RETENTION_ACTION = 'promoguard_affiliate_retention';

	public function __construct( private readonly TableNames $tables ) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() ); }

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'admin_init', array( $this, 'policy' ) );
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::RETENTION_ACTION, array( $this, 'retain' ) );
	}

	/**
	 * Register the affiliate privacy exporter.
	 *
	 * @param array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function exporters( array $exporters ): array {
		$exporters['promoguard-affiliate'] = array(
			'exporter_friendly_name' => __( 'PromoGuard affiliate activity', 'promoguard-for-woocommerce' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the affiliate privacy eraser.
	 *
	 * @param array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function erasers( array $erasers ): array {
		$erasers['promoguard-affiliate'] = array(
			'eraser_friendly_name' => __( 'PromoGuard affiliate identifiers', 'promoguard-for-woocommerce' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/** @return array{data: list<array<string, mixed>>, done: bool} */
	public function export( string $email, int $page = 1 ): array {
		if ( $page > 1 ) {
			return array(
				'data' => array(),
				'done' => true,
			); }
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			); }
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy request uses the unique user relationship.
		$affiliate = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE wp_user_id=%d LIMIT 1', $this->tables->affiliates(), $user->ID ), ARRAY_A );
		if ( ! is_array( $affiliate ) ) {
			return array(
				'data' => array(),
				'done' => true,
			); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate financial export for the identified affiliate.
		$accounts = $wpdb->get_results( $wpdb->prepare( 'SELECT currency,pending_amount,available_amount,reserved_amount,settled_bank_amount,converted_credit_amount FROM %i WHERE affiliate_id=%d ORDER BY currency', $this->tables->affiliate_accounts(), $affiliate['id'] ), ARRAY_A );
		$accounts = is_array( $accounts ) ? $accounts : array();
		$fields   = array(
			array(
				'name'  => __( 'Status', 'promoguard-for-woocommerce' ),
				'value' => $affiliate['status'],
			),
			array(
				'name'  => __( 'Website', 'promoguard-for-woocommerce' ),
				'value' => (string) $affiliate['website_url'],
			),
			array(
				'name'  => __( 'Promotion plan', 'promoguard-for-woocommerce' ),
				'value' => (string) $affiliate['promotion_plan'],
			),
			array(
				'name'  => __( 'Joined', 'promoguard-for-woocommerce' ),
				'value' => $affiliate['created_at_gmt'],
			),
			array(
				'name'  => __( 'Balances', 'promoguard-for-woocommerce' ),
				'value' => wp_json_encode( $accounts ),
			),
		);
		return array(
			'data' => array(
				array(
					'group_id'    => 'promoguard-affiliate',
					'group_label' => __( 'PromoGuard affiliate program', 'promoguard-for-woocommerce' ),
					'item_id'     => 'affiliate-' . $affiliate['uuid'],
					'data'        => $fields,
				),
			),
			'done' => true,
		);
	}

	/** @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool} */
	public function erase( string $email, int $page = 1 ): array {
		if ( $page > 1 ) {
			return $this->erase_result( false, false, array() ); }
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return $this->erase_result( false, false, array() ); }
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique affiliate lookup for a privacy request.
		$affiliate_id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id=%d LIMIT 1', $this->tables->affiliates(), $user->ID ) );
		$removed      = false;
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				throw new \RuntimeException( 'Affiliate privacy transaction could not start.' );
			}
			// A referred customer can be erased even when the person was never an affiliate.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy erasure must mutate the authoritative row immediately.
			$deleted_customer = $wpdb->delete( $this->tables->affiliate_customers(), array( 'wp_user_id' => $user->ID ), array( '%d' ) );
			if ( false === $deleted_customer ) {
				throw new \RuntimeException( 'Referred customer identity could not be erased.' );
			}
			$removed = is_int( $deleted_customer ) && $deleted_customer > 0;
			// Retain the purpose-specific keyed purchase claim as a non-exported
			// eligibility tombstone. Removing it would let the same account earn a
			// second first-purchase commission after a privacy erasure.
			// Keep order accounting but remove the direct customer link and replace its keyed identifier.
			$commission_updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET customer_user_id=NULL,customer_hash=%s WHERE customer_user_id=%d', $this->tables->affiliate_commissions(), hash( 'sha256', 'erased:' . wp_generate_uuid4() ), $user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $commission_updated ) {
				throw new \RuntimeException( 'Commission customer identity could not be erased.' );
			}
			$retained = is_int( $commission_updated ) && $commission_updated > 0;
			if ( is_numeric( $affiliate_id ) ) {
				if ( false === $wpdb->delete( $this->tables->affiliate_bank_accounts(), array( 'affiliate_id' => (int) $affiliate_id ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					throw new \RuntimeException( 'Affiliate bank profile could not be erased.' );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy erasure must anonymize the authoritative profile immediately.
				$affiliate_updated = $wpdb->update(
					$this->tables->affiliates(),
					array(
						'wp_user_id'       => null,
						'public_code'      => null,
						'website_url'      => null,
						'promotion_plan'   => null,
						'status'           => 'archived',
						'rejection_reason' => null,
						'cookie_epoch'     => 1,
						'updated_at_gmt'   => current_time( 'mysql', true ),
					),
					array( 'id' => (int) $affiliate_id )
				); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( false === $affiliate_updated ) {
					throw new \RuntimeException( 'Affiliate profile could not be anonymized.' );
				}
				$removed = true;
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} catch ( Throwable ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return $this->erase_result( false, true, array( __( 'Affiliate identifiers could not be removed. Financial audit records were retained.', 'promoguard-for-woocommerce' ) ) );
		}
		$retained = $retained || is_numeric( $affiliate_id );
		return $this->erase_result( $removed, $retained, $retained ? array( __( 'Direct identifiers and the reusable bank profile were removed. Anonymous financial records and a non-reversible first-purchase eligibility token remain for accounting, refunds, and fraud prevention.', 'promoguard-for-woocommerce' ) ) : array() );
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::RETENTION_ACTION ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RETENTION_ACTION ); }
	}

	/** Remove detailed click days and closed encrypted bank snapshots after configured periods. */
	public function retain(): void {
		$settings     = Settings::current();
		$click_cutoff = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS * (int) $settings['privacy']['click_retention_days'] );
		$bank_cutoff  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * (int) $settings['privacy']['bank_snapshot_days'] );
		$guard_cutoff = current_time( 'mysql', true );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE click_date < %s LIMIT 5000', $this->tables->affiliate_link_daily(), $click_cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET bank_nonce=NULL,bank_ciphertext=NULL WHERE closed_at_gmt IS NOT NULL AND closed_at_gmt < %s AND bank_ciphertext IS NOT NULL LIMIT 1000', $this->tables->affiliate_withdrawals(), $bank_cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at_gmt < %s LIMIT 1000', $this->tables->affiliate_click_guards(), $guard_cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup of expired abuse-control rows.
	}

	public function policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'PromoGuard affiliate program', 'promoguard-for-woocommerce' ), wp_kses_post( wpautop( __( 'PromoGuard stores affiliate applications, signed referral attribution, aggregate click counts, commission and withdrawal accounting, and encrypted bank-transfer instructions. No payment gateway or telemetry service receives this data. Bank details are encrypted at rest and visible only to explicitly authorized administrators. Short-lived keyed click-abuse guards are automatically removed after expiry. Closed withdrawal snapshots and daily click detail are removed after the configured retention periods. A non-reversible, purpose-specific purchase-eligibility token and financial audit records may be retained for first-purchase enforcement, accounting, refunds, fraud prevention, and legal obligations.', 'promoguard-for-woocommerce' ), false ) ) );
		}
	}

	/**
	 * Format a WordPress privacy eraser response.
	 *
	 * @param list<string> $messages Retention notices.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	private function erase_result( bool $removed, bool $retained, array $messages ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		); }
}
