<?php
/**
 * Affiliate profile persistence and application lifecycle.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;
use RuntimeException;
use Throwable;

/** Owns indexed affiliate identity, enrollment, review, and audit writes. */
final class AffiliateRepository {
	public function __construct( private readonly TableNames $tables ) {}

	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress() ); }

	/** @return array<string, mixed>|null */
	public function by_user( int $user_id ): ?array {
		if ( $user_id < 1 ) {
			return null; }
		global $wpdb;
		$table = $this->tables->affiliates();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; indexed value is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE wp_user_id=%d LIMIT 1", $user_id );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique profile lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, mixed>|null */
	public function by_code( string $code ): ?array {
		if ( 1 !== preg_match( '/^[a-z0-9]{32}$/', $code ) ) {
			return null; }
		global $wpdb;
		$table = $this->tables->affiliates();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table; unique value is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE public_code=%s AND status='approved' LIMIT 1", $code );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique referral-code lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, mixed>|null */
	public function by_id( int $affiliate_id ): ?array {
		if ( $affiliate_id < 1 ) {
			return null; }
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Primary-key profile lookup.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d LIMIT 1', $this->tables->affiliates(), $affiliate_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, mixed>|null */
	public function by_uuid( string $uuid, bool $lock = false ): ?array {
		if ( ! wp_is_uuid( $uuid ) ) {
			return null; }
		global $wpdb;
		$table = $this->tables->affiliates();
		$tail  = $lock ? ' FOR UPDATE' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table and fixed lock clause; UUID is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE uuid=%s LIMIT 1{$tail}", $uuid );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Unique UUID lookup.
		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** Submit or resubmit one application while preserving financial identity. */
	/** @return array<string, mixed> */
	public function apply( int $user_id, string $website_url, string $promotion_plan, bool $accepted ): array {
		$settings = Settings::current();
		if ( ! Settings::enabled() || ! $accepted || $user_id < 1 ) {
			throw new RuntimeException( ! Settings::enabled() ? 'The affiliate program is not open right now.' : 'Please tick the box to agree to the affiliate terms.' );
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			throw new RuntimeException( 'A valid WordPress account is required.' ); }
		$website_url    = esc_url_raw( mb_substr( trim( $website_url ), 0, 2048 ), array( 'http', 'https' ) );
		$promotion_plan = mb_substr( sanitize_textarea_field( $promotion_plan ), 0, 3000 );
		if ( $settings['program']['application_url_enabled'] && '' === $website_url ) {
			throw new RuntimeException( 'A website or public profile URL is required.' );
		}
		if ( $settings['program']['promotion_plan_enabled'] && '' === trim( $promotion_plan ) ) {
			throw new RuntimeException( 'Tell the store how you plan to promote its products.' );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enrollment and terms acceptance commit together.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$terms_id = $this->terms_id( Settings::terms(), $user_id );
			$table    = $this->tables->affiliates();
			$now      = current_time( 'mysql', true );
			$existing = $this->by_user_for_update( $user_id );
			if ( $existing && in_array( $existing['status'], array( 'approved', 'suspended' ), true ) ) {
				throw new RuntimeException( 'This account is already enrolled in the affiliate program.' );
			}
			// A customer the store already rejected goes back to review even when
			// open enrollment is on, so turning approval off cannot undo a rejection.
			$status = $settings['program']['approval_required'] || ( $existing && ( 'rejected' === $existing['status'] || $this->previously_rejected( (int) $existing['id'] ) ) ) ? 'pending' : 'approved';
			$data   = array(
				'website_url'           => '' === $website_url ? null : $website_url,
				'promotion_plan'        => '' === $promotion_plan ? null : $promotion_plan,
				'terms_id'              => $terms_id,
				'terms_accepted_at_gmt' => $now,
				'status'                => $status,
				'rejection_reason'      => null,
				'updated_at_gmt'        => $now,
			);
			if ( $existing ) {
				// A pending applicant who rejoins after approval was turned off is
				// approved here and needs a referral code like a new member.
				if ( 'approved' === $status ) {
					if ( empty( $existing['public_code'] ) ) {
						$data['public_code'] = $this->new_public_code();
					}
					$data['approved_at_gmt'] = $now;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked profile update.
				if ( false === $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) ) ) {
					throw new RuntimeException( 'Affiliate application could not be updated.' ); }
				$affiliate_id = (int) $existing['id'];
			} else {
				$data += array(
					'uuid'            => wp_generate_uuid4(),
					'wp_user_id'      => $user_id,
					'public_code'     => 'approved' === $status ? $this->new_public_code() : null,
					'approved_at_gmt' => 'approved' === $status ? $now : null,
					'cookie_epoch'    => 1,
					'created_at_gmt'  => $now,
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- New application insert.
				if ( false === $wpdb->insert( $table, $data ) ) {
					throw new RuntimeException( 'Affiliate application could not be created.' ); }
				$affiliate_id = (int) $wpdb->insert_id;
			}
			$this->event( $affiliate_id, $user_id, 'affiliate', $affiliate_id, 'application_submitted', 'application:' . $affiliate_id . ':' . wp_generate_uuid4(), '', array( 'status' => $status ) );
			if ( 'approved' === $status ) {
				$this->event( $affiliate_id, null, 'affiliate', $affiliate_id, 'application_approved', 'auto-approval:' . $affiliate_id . ':' . wp_generate_uuid4() );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enrollment commit.
			$wpdb->query( 'COMMIT' );
			return $this->by_user( $user_id ) ?? array();
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enrollment rollback.
			$wpdb->query( 'ROLLBACK' );
			throw $exception;
		}
	}

	/** Approve or reject a pending application. */
	/** @return array<string, mixed> */
	public function review( string $uuid, string $decision, string $reason, int $actor_id ): array {
		if ( ! in_array( $decision, array( 'approved', 'rejected' ), true ) || $actor_id < 1 ) {
			throw new RuntimeException( 'Affiliate review input is invalid.' ); }
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( 'rejected' === $decision && '' === $reason ) {
			throw new RuntimeException( 'A rejection reason is required.' ); }
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$row = $this->by_uuid( $uuid, true );
			if ( ! $row || ! in_array( $row['status'], array( 'pending', 'rejected' ), true ) ) {
				throw new RuntimeException( 'This application is no longer awaiting review.' ); }
			$data = array(
				'status'           => $decision,
				'approved_by'      => 'approved' === $decision ? $actor_id : null,
				'approved_at_gmt'  => 'approved' === $decision ? current_time( 'mysql', true ) : null,
				'rejection_reason' => 'rejected' === $decision ? $reason : null,
				'updated_at_gmt'   => current_time( 'mysql', true ),
			);
			if ( 'approved' === $decision && empty( $row['public_code'] ) ) {
				$data['public_code'] = $this->new_public_code(); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked application review.
			if ( 1 !== $wpdb->update( $this->tables->affiliates(), $data, array( 'id' => (int) $row['id'] ) ) ) {
				throw new RuntimeException( 'Affiliate review could not be saved.' ); }
			$this->event( (int) $row['id'], $actor_id, 'affiliate', (int) $row['id'], 'application_' . $decision, 'review:' . $row['id'] . ':' . wp_generate_uuid4(), $reason );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return $this->by_uuid( $uuid ) ?? array();
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			throw $exception;
		}
	}

	/** Suspend or restore an approved affiliate and invalidate earlier cookies. */
	/** @return array<string, mixed> */
	public function set_suspended( string $uuid, bool $suspended, string $reason, int $actor_id ): array {
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( $suspended && '' === $reason ) {
			throw new RuntimeException( 'A suspension reason is required.' ); }
		$row = $this->by_uuid( $uuid );
		if ( ! $row || ! in_array( $row['status'], array( 'approved', 'suspended' ), true ) ) {
			throw new RuntimeException( 'Affiliate status cannot be changed.' ); }
		$status = $suspended ? 'suspended' : 'approved';
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Primary-key status update.
		$updated = $wpdb->update(
			$this->tables->affiliates(),
			array(
				'status'           => $status,
				'cookie_epoch'     => (int) $row['cookie_epoch'] + 1,
				'rejection_reason' => $suspended ? $reason : null,
				'updated_at_gmt'   => current_time( 'mysql', true ),
			),
			array(
				'id'           => (int) $row['id'],
				'status'       => $row['status'],
				'cookie_epoch' => (int) $row['cookie_epoch'],
			)
		);
		if ( 1 !== $updated ) {
			throw new RuntimeException( 'Affiliate status could not be changed.' ); }
		$this->event( (int) $row['id'], $actor_id, 'affiliate', (int) $row['id'], $suspended ? 'affiliate_suspended' : 'affiliate_restored', 'status:' . $row['id'] . ':' . wp_generate_uuid4(), $reason );
		return $this->by_uuid( $uuid ) ?? array();
	}

	/** Whether the store has ever rejected this affiliate's request to join. */
	public function previously_rejected( int $affiliate_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed audit lookup for one affiliate.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE affiliate_id=%d AND event_type='application_rejected' LIMIT 1", $this->tables->affiliate_events(), $affiliate_id ) );
	}

	/** Record one sanitized, idempotent audit event. */
	/** @param array<string, mixed> $metadata Event context without secrets. */
	public function event( ?int $affiliate_id, ?int $actor_id, string $subject_type, ?int $subject_id, string $event_type, string $reference, string $reason = '', array $metadata = array() ): void {
		global $wpdb;
		$encoded = wp_json_encode( $metadata );
		$encoded = is_string( $encoded ) ? $encoded : '{}';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only audit record with unique idempotency reference.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (uuid,affiliate_id,actor_user_id,subject_type,subject_id,event_type,reference_key,reason,metadata,created_at_gmt) VALUES (%s,NULLIF(%d,0),NULLIF(%d,0),%s,NULLIF(%d,0),%s,%s,%s,%s,%s)',
				$this->tables->affiliate_events(),
				wp_generate_uuid4(),
				$affiliate_id,
				$actor_id,
				sanitize_key( $subject_type ),
				$subject_id,
				sanitize_key( $event_type ),
				mb_substr( $reference, 0, 191 ),
				'' === $reason ? null : mb_substr( $reason, 0, 255 ),
				$encoded,
				current_time( 'mysql', true )
			)
		);
		if ( false === $inserted ) {
			throw new RuntimeException( 'Affiliate audit event could not be recorded.' ); }
		if ( 1 === $inserted ) {
			EmailNotifications::enqueue( $reference ); }
	}

	private function terms_id( string $content, int $actor_id ): int {
		global $wpdb;
		$table = $this->tables->affiliate_terms();
		$hash  = hash( 'sha256', $content );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Immutable content-addressed terms version.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (uuid,content_hash,content,created_by,created_at_gmt) VALUES (%s,%s,%s,%d,%s)', $table, wp_generate_uuid4(), $hash, $content, $actor_id, current_time( 'mysql', true ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique content-hash lookup.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE content_hash=%s LIMIT 1', $table, $hash ) );
		if ( ! is_numeric( $id ) ) {
			throw new RuntimeException( 'Affiliate terms acceptance could not be stored.' ); }
		return (int) $id;
	}

	/** @return array<string, mixed>|null */
	private function by_user_for_update( int $user_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique application lock.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE wp_user_id=%d LIMIT 1 FOR UPDATE', $this->tables->affiliates(), $user_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	private function new_public_code(): string {
		global $wpdb;
		$table = $this->tables->affiliates();
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$code = strtolower( substr( bin2hex( random_bytes( 20 ) ), 0, 32 ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Collision check on unique code.
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE public_code=%s LIMIT 1', $table, $code ) ) ) {
				return $code; }
		}
		throw new RuntimeException( 'A unique referral code could not be generated.' );
	}
}
