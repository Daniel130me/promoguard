<?php
/**
 * Encrypted affiliate bank-profile persistence.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;
use RuntimeException;

/** Stores one reusable encrypted bank profile and exposes only masked projections. */
final class BankAccountRepository {
	public function __construct( private readonly TableNames $tables, private readonly BankEncryption $encryption ) {}
	public static function from_wordpress(): self {
		return new self( TableNames::from_wordpress(), new BankEncryption() ); }

	/** Validate and save one affiliate-owned profile. */
	/**
	 * Validate and replace an affiliate's reusable encrypted bank profile.
	 *
	 * @param array<string, mixed> $input Submitted profile values.
	 * @return array<string, mixed>
	 */
	public function save( int $affiliate_id, array $input ): array {
		$profile = $this->sanitize( $input );
		$sealed  = $this->encryption->encrypt( $profile, $this->context( $affiliate_id ) );
		$now     = current_time( 'mysql', true );
		global $wpdb;
		$table = $this->tables->affiliate_bank_accounts();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique affiliate bank-profile upsert.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE affiliate_id=%d LIMIT 1', $table, $affiliate_id ) );
		$data   = array(
			'cipher_version'    => $sealed['version'],
			'nonce'             => $sealed['nonce'],
			'ciphertext'        => $sealed['ciphertext'],
			'country'           => $profile['country'],
			'bank_label'        => $profile['bank_name'],
			'account_last_four' => self::last_four( $profile['account_identifier'] ),
			'updated_at_gmt'    => $now,
		);
		if ( is_numeric( $exists ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Primary-key encrypted profile update.
			$result = $wpdb->update( $table, $data, array( 'id' => (int) $exists ) );
		} else {
			$data['affiliate_id']   = $affiliate_id;
			$data['created_at_gmt'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Encrypted profile insert.
			$result = $wpdb->insert( $table, $data );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'Bank profile could not be saved.' ); }
		return $this->masked( $affiliate_id ) ?? array();
	}

	/** Return the decrypted current profile for secure server-side use. */
	/** @return array<string, string> */
	public function decrypted( int $affiliate_id ): array {
		$row = $this->row( $affiliate_id );
		if ( ! $row ) {
			throw new RuntimeException( 'Add a bank profile before requesting a bank withdrawal.' ); }
		return $this->encryption->decrypt( (int) $row['cipher_version'], (string) $row['nonce'], (string) $row['ciphertext'], $this->context( $affiliate_id ) );
	}

	/** @return array<string, mixed>|null */
	public function masked( int $affiliate_id ): ?array {
		$row = $this->row( $affiliate_id );
		if ( ! $row ) {
			return null; }
		return array(
			'country'           => $row['country'],
			'bank_name'         => $row['bank_label'],
			'account_last_four' => $row['account_last_four'],
			'updated_at_gmt'    => $row['updated_at_gmt'],
		);
	}

	public function delete( int $affiliate_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy-scoped current profile deletion.
		$wpdb->delete( $this->tables->affiliate_bank_accounts(), array( 'affiliate_id' => $affiliate_id ), array( '%d' ) );
	}

	/** @return array<string, mixed>|null */
	private function row( int $affiliate_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique encrypted profile lookup.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE affiliate_id=%d LIMIT 1', $this->tables->affiliate_bank_accounts(), $affiliate_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Sanitize international bank fields without assuming one country format.
	 *
	 * @param array<string, mixed> $input Submitted values.
	 * @return array<string, string>
	 */
	private function sanitize( array $input ): array {
		$country     = strtoupper( sanitize_text_field( (string) ( $input['country'] ?? '' ) ) );
		$bank        = mb_substr( sanitize_text_field( (string) ( $input['bank_name'] ?? '' ) ), 0, 120 );
		$beneficiary = mb_substr( sanitize_text_field( (string) ( $input['beneficiary_name'] ?? '' ) ), 0, 120 );
		$account     = mb_substr( sanitize_text_field( (string) ( $input['account_identifier'] ?? '' ) ), 0, 64 );
		$routing     = mb_substr( sanitize_text_field( (string) ( $input['routing_code'] ?? '' ) ), 0, 64 );
		$swift       = strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( (string) ( $input['swift_bic'] ?? '' ) ) ) ?? '' );
		$note        = mb_substr( sanitize_textarea_field( (string) ( $input['note'] ?? '' ) ), 0, 500 );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) || '' === $bank || '' === $beneficiary || 1 !== preg_match( '/^[\pL\pN .\/\-]{4,64}$/u', $account ) ) {
			throw new RuntimeException( 'Country, bank, beneficiary, and a valid account identifier are required.' );
		}
		if ( '' !== $swift && 1 !== preg_match( '/^[A-Z0-9]{8}(?:[A-Z0-9]{3})?$/', $swift ) ) {
			throw new RuntimeException( 'SWIFT/BIC must contain 8 or 11 letters and numbers.' );
		}
		return array(
			'country'            => $country,
			'bank_name'          => $bank,
			'beneficiary_name'   => $beneficiary,
			'account_identifier' => $account,
			'routing_code'       => $routing,
			'swift_bic'          => $swift,
			'note'               => $note,
		);
	}

	private function context( int $affiliate_id ): string {
		return 'promoguard-bank-profile:' . $affiliate_id; }
	private static function last_four( string $identifier ): string {
		$compact = preg_replace( '/[^\pL\pN]/u', '', $identifier ) ?? '';
		return mb_substr( $compact, -4 );
	}
}
