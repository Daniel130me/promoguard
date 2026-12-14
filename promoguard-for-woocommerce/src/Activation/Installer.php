<?php
/**
 * PromoGuard installation coordinator.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Activation;

use PromoGuard\Support\Capabilities;
use PromoGuard\Support\Options;

/**
 * Coordinates idempotent options, capabilities, migrations, and health checks.
 */
final class Installer {
	/** Run a complete idempotent install or upgrade. */
	public static function install(): void {
		Options::initialize();
		Capabilities::install();

		( new Migrator() )->migrate();

		self::verify_storage();
	}

	/** Run installation only when the stored plugin or schema version is stale. */
	public static function maybe_upgrade(): void {
		$plugin_version = (string) get_option( Options::VERSION, '0' );
		$db_version     = (string) get_option( Options::DB_VERSION, '0' );

		if (
			version_compare( $plugin_version, PROMOGUARD_VERSION, '>=' )
			&& version_compare( $db_version, Migrator::CURRENT_VERSION, '>=' )
		) {
			return;
		}

		self::install();
	}

	/** Re-run the bounded storage check so a repaired site can recover safely. */
	public static function verify_storage(): void {
		Options::record_storage_status( ( new StorageEngineVerifier() )->is_supported(), Migrator::CURRENT_VERSION );
	}

	/** Recheck only an unhealthy installation to avoid an admin query per request. */
	public static function maybe_verify_storage(): void {
		if ( ! Options::storage_is_supported( Migrator::CURRENT_VERSION ) ) {
			self::verify_storage();
		}
	}
}
