<?php
/**
 * PromoGuard option names and initialization.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Support;

use PromoGuard\Credit\StoreCreditSettings;
use PromoGuard\SignupBonus\SignupBonusRules;

/**
 * Owns the plugin's bounded set of WordPress options.
 */
final class Options {
	public const VERSION                  = 'promoguard_version';
	public const DB_VERSION               = 'promoguard_db_version';
	public const HASH_KEY                 = 'promoguard_hash_key';
	public const SETTINGS                 = 'promoguard_settings';
	public const INSTALLATION_ID          = 'promoguard_installation_id';
	public const ONBOARDING_COMPLETE      = 'promoguard_onboarding_complete';
	public const DELETE_DATA_ON_UNINSTALL = 'promoguard_delete_data_on_uninstall';
	public const HISTORICAL_INDEXING_JOB  = 'promoguard_historical_indexing_job';
	public const ANALYTICS_CACHE_VERSION  = 'promoguard_analytics_cache_version';
	public const SIGNUP_BONUS_RULES       = 'promoguard_signup_bonus_rules';
	public const STORE_CREDIT_SETTINGS    = 'promoguard_store_credit_settings';
	public const AFFILIATE_SETTINGS       = 'promoguard_affiliate_settings';
	public const AFFILIATE_GENERATION     = 'promoguard_affiliate_generation';

	/**
	 * Return every option owned by PromoGuard.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array(
			self::VERSION,
			self::DB_VERSION,
			self::HASH_KEY,
			self::SETTINGS,
			self::INSTALLATION_ID,
			self::ONBOARDING_COMPLETE,
			self::DELETE_DATA_ON_UNINSTALL,
			self::HISTORICAL_INDEXING_JOB,
			self::ANALYTICS_CACHE_VERSION,
			self::SIGNUP_BONUS_RULES,
			self::STORE_CREDIT_SETTINGS,
			self::AFFILIATE_SETTINGS,
			self::AFFILIATE_GENERATION,
		);
	}

	/**
	 * Initialize options without replacing persistent identifiers or consent.
	 */
	public static function initialize(): void {
		update_option( self::VERSION, PROMOGUARD_VERSION, false );
		add_option( self::DB_VERSION, '0', '', false );
		add_option( self::SETTINGS, self::default_settings(), '', false );
		add_option( self::ONBOARDING_COMPLETE, false, '', false );
		add_option( self::DELETE_DATA_ON_UNINSTALL, false, '', false );
		add_option( self::HISTORICAL_INDEXING_JOB, array(), '', false );
		add_option( self::ANALYTICS_CACHE_VERSION, 1, '', false );
		add_option( self::SIGNUP_BONUS_RULES, SignupBonusRules::defaults()->to_array(), '', false );
		add_option( self::STORE_CREDIT_SETTINGS, StoreCreditSettings::defaults()->to_array(), '', false );
		add_option( self::AFFILIATE_SETTINGS, array(), '', false );
		add_option( self::AFFILIATE_GENERATION, 1, '', false );

		if ( false === get_option( self::HASH_KEY, false ) ) {
			add_option( self::HASH_KEY, bin2hex( random_bytes( 32 ) ), '', false );
		}

		if ( false === get_option( self::INSTALLATION_ID, false ) ) {
			add_option( self::INSTALLATION_ID, wp_generate_uuid4(), '', false );
		}
	}

	/**
	 * Record whether transactional checkout storage is available.
	 *
	 * @param bool   $supported     Whether the required tables use InnoDB.
	 * @param string $schema_version Schema version covered by the check.
	 */
	public static function record_storage_status( bool $supported, string $schema_version = '' ): void {
		$settings = get_option( self::SETTINGS, self::default_settings() );
		$settings = is_array( $settings ) ? $settings : self::default_settings();

		$settings['storage_engine_supported']      = $supported;
		$settings['storage_engine_checked_at_gmt'] = current_time( 'mysql', true );
		$settings['storage_engine_schema_version'] = '' !== $schema_version ? $schema_version : null;

		update_option( self::SETTINGS, $settings, false );
	}

	/**
	 * Determine whether the most recent storage verification passed.
	 */
	public static function storage_is_supported( string $required_schema_version = '' ): bool {
		$settings = get_option( self::SETTINGS, self::default_settings() );

		return is_array( $settings )
			&& true === ( $settings['storage_engine_supported'] ?? null )
			&& ( '' === $required_schema_version || ( $settings['storage_engine_schema_version'] ?? null ) === $required_schema_version );
	}

	/** Return the schema version covered by the most recent storage check. */
	public static function storage_schema_version(): ?string {
		$settings = get_option( self::SETTINGS, self::default_settings() );
		$version  = is_array( $settings ) ? ( $settings['storage_engine_schema_version'] ?? null ) : null;

		return is_string( $version ) && '' !== $version ? $version : null;
	}

	/**
	 * Default internal health metadata.
	 *
	 * @return array{storage_engine_supported: null, storage_engine_checked_at_gmt: null, storage_engine_schema_version: null}
	 */
	public static function default_settings(): array {
		return array(
			'storage_engine_supported'      => null,
			'storage_engine_checked_at_gmt' => null,
			'storage_engine_schema_version' => null,
		);
	}
}
