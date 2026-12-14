<?php
/**
 * Affiliate program settings.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use InvalidArgumentException;
use PromoGuard\Support\Options;

/** Owns the closed, versioned affiliate configuration schema. */
final class Settings {
	public const SCHEMA_VERSION            = 1;
	public const MAX_COOKIE_DAYS           = 365;
	public const MAX_RELEASE_DAYS          = 365;
	public const MIN_BANK_RETENTION_DAYS   = 30;
	public const MAX_BANK_RETENTION_DAYS   = 3650;
	public const MAX_CLICK_RETENTION_DAYS  = 3650;
	public const CLICK_SUPPRESSION_MINUTES = 30;

	/** Return safe first-run settings. The program stays disabled until setup is saved. */
	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'enabled'        => false,
			'setup_complete' => false,
			'program'        => array(
				'approval_required'       => true,
				'terms_content'           => '',
				'application_url_enabled' => true,
				'promotion_plan_enabled'  => true,
			),
			'tracking'       => array(
				'parameter'                 => 'pg_ref',
				'account_slug'              => 'affiliate-area',
				'cookie_days'               => 30,
				'attribution'               => 'first',
				'purchase_policy'           => 'multiple',
				'click_suppression_minutes' => self::CLICK_SUPPRESSION_MINUTES,
			),
			'commission'     => array(
				'type'                => 'percent',
				'percent_rate'        => '10',
				'fixed_rates'         => array(),
				'qualifying_statuses' => array( 'processing', 'completed' ),
				'release_mode'        => 'delay',
				'release_days'        => 14,
			),
			'withdrawals'    => array(
				'bank_enabled'         => true,
				'store_credit_enabled' => true,
				'minimums'             => array(),
			),
			'emails'         => self::default_emails(),
			'appearance'     => array(
				'primary_color' => '#2271b1',
				'accent_color'  => '#135e96',
				'custom_css'    => '',
			),
			'privacy'        => array(
				'bank_snapshot_days'   => 90,
				'click_retention_days' => 365,
			),
		);
	}

	/** Return the validated effective settings. */
	/** @return array<string, mixed> */
	public static function current(): array {
		$stored = get_option( Options::AFFILIATE_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$merged = array_replace_recursive( self::defaults(), $stored );

		try {
			$settings = self::sanitize( $merged, false );
		} catch ( InvalidArgumentException ) {
			$settings = self::defaults();
		}

		/**
		 * Filters effective affiliate settings. Values are validated again so an
		 * extension cannot weaken the closed security and accounting schema.
		 */
		$filtered = apply_filters( 'promoguard_affiliate_effective_settings', $settings );
		if ( ! is_array( $filtered ) ) {
			return $settings;
		}

		try {
			return self::sanitize( $filtered, false );
		} catch ( InvalidArgumentException ) {
			return $settings;
		}
	}

	/** Save validated administrator input. */
	/**
	 * Validate and persist affiliate settings.
	 *
	 * @param array<string, mixed> $input Submitted settings.
	 * @return array<string, mixed>
	 */
	public static function save( array $input ): array {
		$stored        = get_option( Options::AFFILIATE_SETTINGS, array() );
		$stored_css    = is_array( $stored ) ? (string) ( $stored['appearance']['custom_css'] ?? '' ) : '';
		$submitted_css = is_array( $input['appearance'] ?? null ) ? (string) ( $input['appearance']['custom_css'] ?? '' ) : '';
		if ( $stored_css !== $submitted_css && ! current_user_can( 'unfiltered_html' ) ) {
			throw new InvalidArgumentException( 'You are not allowed to change affiliate custom CSS.' );
		}
		$settings = self::sanitize( $input, true );
		if ( ! update_option( Options::AFFILIATE_SETTINGS, $settings, false ) ) {
			$current = get_option( Options::AFFILIATE_SETTINGS, array() );
			if ( $current !== $settings ) {
				throw new InvalidArgumentException( 'Affiliate settings could not be saved.' );
			}
		}

		return $settings;
	}

	/** Whether new applications, tracking, and attribution are enabled. */
	public static function enabled(): bool {
		$settings = self::current();
		return true === $settings['enabled'] && true === $settings['setup_complete'];
	}

	/** Resolve a method/currency minimum, or null when that currency is unavailable. */
	public static function withdrawal_minimum( string $method, string $currency ): ?string {
		$settings = self::current();
		$currency = strtoupper( $currency );
		$value    = $settings['withdrawals']['minimums'][ $currency ][ $method ] ?? null;
		return is_string( $value ) ? $value : null;
	}

	/** Validate the complete schema. */
	/**
	 * Sanitize a complete settings document.
	 *
	 * @param array<string, mixed> $input Candidate settings.
	 * @return array<string, mixed>
	 */
	private static function sanitize( array $input, bool $require_setup ): array {
		$defaults = self::defaults();
		$program  = is_array( $input['program'] ?? null ) ? $input['program'] : array();
		$tracking = is_array( $input['tracking'] ?? null ) ? $input['tracking'] : array();
		$rules    = is_array( $input['commission'] ?? null ) ? $input['commission'] : array();
		$payments = is_array( $input['withdrawals'] ?? null ) ? $input['withdrawals'] : array();
		$privacy  = is_array( $input['privacy'] ?? null ) ? $input['privacy'] : array();
		$style    = is_array( $input['appearance'] ?? null ) ? $input['appearance'] : array();

		$parameter = self::slug( (string) ( $tracking['parameter'] ?? $defaults['tracking']['parameter'] ), 'pg_ref' );
		$endpoint  = self::slug( (string) ( $tracking['account_slug'] ?? $defaults['tracking']['account_slug'] ), 'affiliate-area' );
		if ( $parameter === $endpoint ) {
			throw new InvalidArgumentException( 'The referral parameter and account endpoint must be different.' );
		}

		$type = in_array( $rules['type'] ?? '', array( 'percent', 'fixed' ), true ) ? $rules['type'] : 'percent';
		$rate = self::amount( (string) ( $rules['percent_rate'] ?? '10' ), true );
		if ( 'percent' === $type && Money::compare( $rate, '100' ) > 0 ) {
			throw new InvalidArgumentException( 'Percentage commissions cannot exceed 100.' );
		}

		$fixed_rates = self::currency_amount_map( $rules['fixed_rates'] ?? array() );
		$statuses    = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) ( $rules['qualifying_statuses'] ?? array() ) ) ) ) );
		$statuses    = array_slice( $statuses, 0, 30 );
		$mode        = in_array( $rules['release_mode'] ?? '', array( 'delay', 'manual' ), true ) ? $rules['release_mode'] : 'delay';
		$days        = max( 0, min( self::MAX_RELEASE_DAYS, absint( $rules['release_days'] ?? 14 ) ) );

		$minimums = array();
		foreach ( (array) ( $payments['minimums'] ?? array() ) as $currency => $methods ) {
			$currency = strtoupper( sanitize_text_field( (string) $currency ) );
			if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) || ! is_array( $methods ) ) {
				continue;
			}
			$minimums[ $currency ] = array();
			foreach ( array( 'bank', 'store_credit' ) as $method ) {
				if ( isset( $methods[ $method ] ) ) {
					$minimums[ $currency ][ $method ] = self::amount( (string) $methods[ $method ], false );
				}
			}
			if ( array() === $minimums[ $currency ] ) {
				unset( $minimums[ $currency ] );
			}
		}

		$terms          = wp_kses_post( mb_substr( (string) ( $program['terms_content'] ?? '' ), 0, 50000 ) );
		$setup_complete = self::boolean( $input['setup_complete'] ?? false );
		$enabled        = self::boolean( $input['enabled'] ?? false );
		$bank_enabled   = self::boolean( $payments['bank_enabled'] ?? true );
		$credit_enabled = self::boolean( $payments['store_credit_enabled'] ?? true );

		if ( $require_setup && $setup_complete ) {
			$base_currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';
			if ( '' === trim( wp_strip_all_tags( $terms ) ) || array() === $statuses ) {
				throw new InvalidArgumentException( 'Affiliate terms and at least one qualifying order status are required.' );
			}
			if ( 'percent' === $type && Money::compare( $rate, '0' ) <= 0 ) {
				throw new InvalidArgumentException( 'The percentage commission must be greater than zero.' );
			}
			if ( function_exists( 'wc_get_order_statuses' ) ) {
				$allowed_statuses = array_map( static fn ( string $status ): string => str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status, array_keys( wc_get_order_statuses() ) );
				if ( array_diff( $statuses, $allowed_statuses ) || array_intersect( $statuses, array( 'cancelled', 'failed', 'refunded' ) ) ) {
					throw new InvalidArgumentException( 'Qualifying statuses must be active WooCommerce order statuses and cannot be terminal refund or failure states.' );
				}
			}
			if ( 'fixed' === $type && ( ! isset( $fixed_rates[ $base_currency ] ) || Money::compare( $fixed_rates[ $base_currency ], '0' ) <= 0 ) ) {
				throw new InvalidArgumentException( 'A fixed commission is required for the store currency.' );
			}
			if ( $bank_enabled && ! isset( $minimums[ $base_currency ]['bank'] ) ) {
				throw new InvalidArgumentException( 'A bank withdrawal minimum is required for the store currency.' );
			}
			if ( $bank_enabled && ! BankEncryption::available() ) {
				throw new InvalidArgumentException( 'Bank withdrawals require the PHP Sodium extension for authenticated encryption.' );
			}
			if ( $credit_enabled && ! isset( $minimums[ $base_currency ]['store_credit'] ) ) {
				throw new InvalidArgumentException( 'A store-credit withdrawal minimum is required for the store currency.' );
			}
			if ( ! $bank_enabled && ! $credit_enabled ) {
				throw new InvalidArgumentException( 'At least one withdrawal method must be enabled.' );
			}
		}
		if ( ! $setup_complete ) {
			$enabled = false;
		}
		$primary_color = sanitize_hex_color( (string) ( $style['primary_color'] ?? '' ) );
		$accent_color  = sanitize_hex_color( (string) ( $style['accent_color'] ?? '' ) );

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'enabled'        => $enabled,
			'setup_complete' => $setup_complete,
			'program'        => array(
				'approval_required'       => self::boolean( $program['approval_required'] ?? true ),
				'terms_content'           => $terms,
				'application_url_enabled' => self::boolean( $program['application_url_enabled'] ?? true ),
				'promotion_plan_enabled'  => self::boolean( $program['promotion_plan_enabled'] ?? true ),
			),
			'tracking'       => array(
				'parameter'                 => $parameter,
				'account_slug'              => $endpoint,
				'cookie_days'               => max( 1, min( self::MAX_COOKIE_DAYS, absint( $tracking['cookie_days'] ?? 30 ) ) ),
				'attribution'               => in_array( $tracking['attribution'] ?? '', array( 'first', 'last' ), true ) ? $tracking['attribution'] : 'first',
				'purchase_policy'           => in_array( $tracking['purchase_policy'] ?? '', array( 'once', 'multiple' ), true ) ? $tracking['purchase_policy'] : 'multiple',
				'click_suppression_minutes' => self::CLICK_SUPPRESSION_MINUTES,
			),
			'commission'     => array(
				'type'                => $type,
				'percent_rate'        => $rate,
				'fixed_rates'         => $fixed_rates,
				'qualifying_statuses' => $statuses,
				'release_mode'        => $mode,
				'release_days'        => $days,
			),
			'withdrawals'    => array(
				'bank_enabled'         => $bank_enabled,
				'store_credit_enabled' => $credit_enabled,
				'minimums'             => $minimums,
			),
			'emails'         => self::sanitize_emails( $input['emails'] ?? array() ),
			'appearance'     => array(
				'primary_color' => is_string( $primary_color ) && '' !== $primary_color ? $primary_color : '#2271b1',
				'accent_color'  => is_string( $accent_color ) && '' !== $accent_color ? $accent_color : '#135e96',
				'custom_css'    => self::custom_css( (string) ( $style['custom_css'] ?? '' ) ),
			),
			'privacy'        => array(
				'bank_snapshot_days'   => max( self::MIN_BANK_RETENTION_DAYS, min( self::MAX_BANK_RETENTION_DAYS, absint( $privacy['bank_snapshot_days'] ?? 90 ) ) ),
				'click_retention_days' => max( 30, min( self::MAX_CLICK_RETENTION_DAYS, absint( $privacy['click_retention_days'] ?? 365 ) ) ),
			),
		);
	}

	private static function boolean( mixed $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'yes' === $value || 'true' === $value;
	}

	private static function slug( string $value, string $fallback ): string {
		$value = sanitize_key( $value );
		return 1 === preg_match( '/^[a-z][a-z0-9_-]{1,39}$/', $value ) ? $value : $fallback;
	}

	private static function amount( string $amount, bool $allow_zero ): string {
		$amount = Money::normalize( $amount );
		if ( ! $allow_zero && Money::compare( $amount, '0' ) <= 0 ) {
			throw new InvalidArgumentException( 'Amounts must be greater than zero.' );
		}
		return $amount;
	}

	/** @return array<string, string> */
	private static function currency_amount_map( mixed $input ): array {
		$rates = array();
		foreach ( is_array( $input ) ? $input : array() as $currency => $amount ) {
			$currency = strtoupper( sanitize_text_field( (string) $currency ) );
			if ( 1 === preg_match( '/^[A-Z]{3}$/', $currency ) && is_scalar( $amount ) ) {
				$rates[ $currency ] = self::amount( (string) $amount, true );
			}
		}
		ksort( $rates );
		return $rates;
	}

	private static function custom_css( string $css ): string {
		$css = trim( mb_substr( $css, 0, 20000 ) );
		if ( '' === $css ) {
			return '';
		}
		if ( preg_match( '/@import|url\s*\(|expression\s*\(|javascript\s*:|<\/?style/i', $css ) ) {
			throw new InvalidArgumentException( 'Custom CSS contains unsupported or unsafe constructs.' );
		}
		return $css;
	}

	/** @return array<string, array{enabled: bool, subject: string, body: string}> */
	private static function default_emails(): array {
		$events = array( 'application', 'approved', 'rejected', 'commission_available', 'withdrawal_requested', 'withdrawal_approved', 'withdrawal_rejected', 'withdrawal_completed', 'bank_profile_changed' );
		$result = array();
		foreach ( $events as $event ) {
			$result[ $event ] = array(
				'enabled' => true,
				'subject' => ucwords( str_replace( '_', ' ', $event ) ),
				'body'    => "Hello {affiliate_name},\n\nYour affiliate program update: {event}.\n\n{site_name}",
			);
		}
		return $result;
	}

	/** @return array<string, array{enabled: bool, subject: string, body: string}> */
	private static function sanitize_emails( mixed $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$result = array();
		foreach ( self::default_emails() as $event => $default ) {
			$row              = is_array( $input[ $event ] ?? null ) ? $input[ $event ] : array();
			$result[ $event ] = array(
				'enabled' => self::boolean( $row['enabled'] ?? $default['enabled'] ),
				'subject' => mb_substr( sanitize_text_field( (string) ( $row['subject'] ?? $default['subject'] ) ), 0, 180 ),
				'body'    => mb_substr( sanitize_textarea_field( (string) ( $row['body'] ?? $default['body'] ) ), 0, 5000 ),
			);
		}
		return $result;
	}
}
