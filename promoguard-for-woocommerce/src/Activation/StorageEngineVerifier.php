<?php
/**
 * Transactional storage verification.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Activation;

use PromoGuard\Support\TableNames;

/**
 * Verifies plugin tables and every lock-sensitive storage engine in one query.
 */
final class StorageEngineVerifier {
	/**
	 * Check that all lock-sensitive tables exist and use InnoDB.
	 */
	public function is_supported(): bool {
		global $wpdb;

		$table_names          = TableNames::from_wordpress();
		$required_tables      = $table_names->all();
		$transactional_tables = array_flip( $table_names->transactional() );
		$placeholders         = implode( ', ', array_fill( 0, count( $required_tables ), '%s' ) );
		$parameters           = array_merge( array( $wpdb->dbname ), $required_tables );

		// Table identifiers come only from TableNames; values remain prepared.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamically sized placeholder list contains only literal %s tokens.
		$query = $wpdb->prepare(
			"SELECT TABLE_NAME, ENGINE
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = %s
			AND TABLE_NAME IN ({$placeholders})",
			$parameters
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared installation-time metadata check, bounded to plugin-owned tables.
		$rows = $wpdb->get_results( $query, ARRAY_A );

		if ( count( $rows ) !== count( $required_tables ) ) {
			return false;
		}

		foreach ( $rows as $row ) {
			$table_name = $row['TABLE_NAME'] ?? null;

			if (
				is_string( $table_name )
				&& isset( $transactional_tables[ $table_name ] )
				&& 'InnoDB' !== ( $row['ENGINE'] ?? null )
			) {
				return false;
			}
		}

		return true;
	}
}
