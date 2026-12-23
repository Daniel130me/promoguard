<?php
/**
 * Affiliate lifecycle email notifications.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;

/** Sends configured plaintext lifecycle messages from committed audit events. */
final class EmailNotifications {
	public const ACTION = 'promoguard_send_affiliate_event_email';

	public function __construct( private readonly TableNames $tables ) {}
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() ); }
	public function register(): void {
		add_action( self::ACTION, array( $this, 'send' ) ); }

	public static function enqueue( string $reference ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION, array( $reference ), CommissionService::ACTION_GROUP, true ); } elseif ( ! wp_next_scheduled( self::ACTION, array( $reference ) ) ) {
			wp_schedule_single_event( time() + 10, self::ACTION, array( $reference ) ); }
	}

	public function send( string $reference ): void {
		global $wpdb;
		$events     = $this->tables->affiliate_events();
		$affiliates = $this->tables->affiliates();
		$users      = $wpdb->users;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin and WordPress-owned identifiers; reference is prepared.
		$sql = $wpdb->prepare( "SELECT e.event_type,e.metadata,a.wp_user_id,u.display_name,u.user_email FROM {$events} e INNER JOIN {$affiliates} a ON a.id=e.affiliate_id INNER JOIN {$users} u ON u.ID=a.wp_user_id WHERE e.reference_key=%s LIMIT 1", $reference );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $row ) || ! is_email( $row['user_email'] ) ) {
			return; }
		$key = $this->template_key( (string) $row['event_type'] );
		if ( null === $key ) {
			return;
		}
		$template = Settings::current()['emails'][ $key ] ?? null;
		if ( ! is_array( $template ) || ! $template['enabled'] ) {
			return; }
		$metadata = json_decode( (string) $row['metadata'], true );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$replace  = array(
			'{affiliate_name}' => (string) $row['display_name'],
			'{event}'          => str_replace( '_', ' ', (string) $row['event_type'] ),
			'{site_name}'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{amount}'         => (string) ( $metadata['amount'] ?? '' ),
			'{currency}'       => (string) ( $metadata['currency'] ?? '' ),
		);
		wp_mail( $row['user_email'], strtr( (string) $template['subject'], $replace ), strtr( (string) $template['body'], $replace ) );
		if ( 'bank_profile_changed' === $key ) {
			$this->alert_store( $row, $replace['{site_name}'] );
		}
	}

	/**
	 * Tell the store when an affiliate's payout details change, so staff can
	 * check the change is genuine before sending money to a new account.
	 *
	 * @param array<string, mixed> $row Event joined with the affiliate's user.
	 */
	private function alert_store( array $row, string $site_name ): void {
		$to = (string) get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		/* translators: 1: site name, 2: affiliate name. */
		$subject = sprintf( __( '[%1$s] Payout details changed for %2$s', 'promoguard-for-woocommerce' ), $site_name, (string) $row['display_name'] );
		$body    = sprintf(
			/* translators: 1: affiliate name, 2: affiliate email, 3: affiliates admin page URL. */
			__( "%1\$s (%2\$s) just added or changed their payout details.\n\nBefore you send them a bank payment, make sure the change really came from them. If anything looks wrong, contact them using the email address on their account, not any details in the new payout information.\n\nAffiliate balances: %3\$s", 'promoguard-for-woocommerce' ),
			(string) $row['display_name'],
			(string) $row['user_email'],
			admin_url( 'admin.php?page=promoguard-affiliates' )
		);
		wp_mail( $to, $subject, $body );
	}

	private function template_key( string $event ): ?string {
		if ( 'application_submitted' === $event ) {
			return 'application'; }
		if ( str_starts_with( $event, 'application_' ) ) {
			return substr( $event, strlen( 'application_' ) ); }
		if ( in_array( $event, array( 'withdrawal_requested', 'withdrawal_approved', 'withdrawal_rejected', 'withdrawal_completed' ), true ) ) {
			return $event;
		}
		if ( 'bank_profile_changed' === $event ) {
			return $event; }
		return 'commission_available' === $event ? 'commission_available' : null;
	}
}
