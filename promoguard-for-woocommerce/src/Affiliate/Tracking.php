<?php
/**
 * Privacy-preserving affiliate referral tracking.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\Options;
use PromoGuard\Support\TableNames;
use RuntimeException;
use WC_Order;

/** Captures valid same-site referral visits and snapshots checkout attribution. */
final class Tracking {
	private const REFERRAL_COOKIE         = 'promoguard_affiliate_referral';
	private const CLICK_COOKIE            = 'promoguard_affiliate_clicks';
	private const MAX_RECENT_PAIRS        = 12;
	private const CLICK_BUDGET_PER_MINUTE = 120;

	public function __construct(
		private readonly AffiliateRepository $affiliates,
		private readonly CommissionCalculator $calculator,
		private readonly TableNames $tables
	) {}

	public static function from_wordpress(): self {
		return new self( AffiliateRepository::from_wordpress(), new CommissionCalculator(), TableNames::from_wordpress() );
	}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'capture' ), 1 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'attach' ), 20 );
		add_action( 'user_register', array( $this, 'register_customer' ), 20 );
		add_action( 'woocommerce_created_customer', array( $this, 'register_customer' ), 20 );
	}

	/** Capture a public referral parameter without requiring a CSRF nonce. */
	public function capture(): void {
		if ( ! Settings::enabled() || is_admin() || headers_sent() ) {
			return; }
		if ( function_exists( 'wp_has_consent' ) && ! wp_has_consent( 'marketing' ) ) {
			return;
		}
		$settings  = Settings::current();
		$parameter = (string) $settings['tracking']['parameter'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public referral links cannot carry expiring nonces.
		$raw = isset( $_GET[ $parameter ] ) && is_scalar( $_GET[ $parameter ] ) ? sanitize_text_field( (string) wp_unslash( $_GET[ $parameter ] ) ) : '';
		if ( 1 !== preg_match( '/^[a-z0-9]{32}$/', $raw ) ) {
			return; }
		$affiliate = $this->affiliates->by_code( $raw );
		if ( ! $affiliate || get_current_user_id() === (int) $affiliate['wp_user_id'] ) {
			return; }
		$url = $this->canonical_url();
		if ( null === $url || ! apply_filters( 'promoguard_affiliate_tracking_allowed', true, (int) $affiliate['id'], $url ) ) {
			return; }

		$this->record_click( (int) $affiliate['id'], $url );
		$current = $this->referral();
		if ( 'first' === $settings['tracking']['attribution'] && $current ) {
			return; }
		$expires = time() + DAY_IN_SECONDS * (int) $settings['tracking']['cookie_days'];
		$value   = $this->referral_value( $affiliate, $expires );
		$this->set_cookie( self::REFERRAL_COOKIE, $value, $expires, true );
		$_COOKIE[ self::REFERRAL_COOKIE ] = $value;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); }
		nocache_headers();
	}

	/** Attach a verified affiliate and immutable commission rules to an order. */
	public function attach( WC_Order $order ): void {
		if ( ! Settings::enabled() || $order->get_meta( CommissionCalculator::ORDER_META, true ) ) {
			return; }
		$affiliate = $this->referral();
		if ( ! $affiliate ) {
			return; }
		$user_id = (int) $affiliate['wp_user_id'];
		$email   = strtolower( trim( (string) $order->get_billing_email() ) );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( (int) $order->get_customer_id() === $user_id || get_current_user_id() === $user_id || ( $user && '' !== $email && strtolower( $user->user_email ) === $email ) ) {
			return; }
		$order->update_meta_data( CommissionCalculator::ORDER_META, $this->calculator->snapshot( $order, $affiliate, Settings::current() ) );
	}

	/** Associate a newly registered customer once without copying contact data. */
	public function register_customer( int $user_id ): void {
		$affiliate = Settings::enabled() ? $this->referral() : null;
		if ( ! $affiliate || $user_id < 1 || $user_id === (int) $affiliate['wp_user_id'] ) {
			return; }
		$user           = get_userdata( $user_id );
		$affiliate_user = get_userdata( (int) $affiliate['wp_user_id'] );
		if ( ! $user || ! $affiliate_user || strtolower( $user->user_email ) === strtolower( $affiliate_user->user_email ) ) {
			return; }
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique customer attribution insert.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (wp_user_id,affiliate_id,created_at_gmt) VALUES (%d,%d,%s)', $this->tables->affiliate_customers(), $user_id, (int) $affiliate['id'], current_time( 'mysql', true ) ) );
	}

	/** Return a verified approved affiliate from the signed referral cookie. */
	/** @return array<string, mixed>|null */
	public function referral(): ?array {
		$value = isset( $_COOKIE[ self::REFERRAL_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::REFERRAL_COOKIE ] ) ) : '';
		$parts = explode( '.', $value );
		if ( 5 !== count( $parts ) || 1 !== preg_match( '/^[a-z0-9]{32}$/', $parts[0] ) || ! ctype_digit( $parts[1] ) || ! ctype_digit( $parts[2] ) || ! ctype_digit( $parts[3] ) || time() > (int) $parts[1] ) {
			return null; }
		$payload            = implode( '.', array_slice( $parts, 0, 4 ) );
		$signed_generation  = (int) $parts[2];
		$current_generation = (int) get_option( Options::AFFILIATE_GENERATION, 1 );
		if ( ! hash_equals( $this->signature( $payload ), $parts[4] ) || $signed_generation !== $current_generation ) {
			return null; }
		$affiliate    = $this->affiliates->by_code( $parts[0] );
		$cookie_epoch = $affiliate ? (int) $affiliate['cookie_epoch'] : 0;
		$signed_epoch = (int) $parts[3];
		if ( ! $affiliate || $cookie_epoch !== $signed_epoch ) {
			return null; }
		return $affiliate;
	}

	/** @param array<string, mixed> $affiliate Affiliate record. */
	private function referral_value( array $affiliate, int $expires ): string {
		$payload = (string) $affiliate['public_code'] . '.' . $expires . '.' . (int) get_option( Options::AFFILIATE_GENERATION, 1 ) . '.' . (int) $affiliate['cookie_epoch'];
		return $payload . '.' . $this->signature( $payload );
	}

	private function signature( string $payload ): string {
		$key = (string) get_option( Options::HASH_KEY, '' );
		if ( '' === $key ) {
			throw new RuntimeException( 'PromoGuard signing key is unavailable.' ); }
		return hash_hmac( 'sha256', 'affiliate:' . $payload, $key );
	}

	private function canonical_url(): ?string {
		if ( ( function_exists( 'is_search' ) && is_search() ) || is_404() || is_feed() || is_preview() || ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return null; }
		if ( is_singular() && post_password_required() ) {
			return null; }
		$request = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path    = wp_parse_url( $request, PHP_URL_PATH );
		$url     = home_url( is_string( $path ) && '' !== $path ? $path : '/' );
		$url     = apply_filters( 'promoguard_affiliate_canonical_url', $url );
		if ( ! is_string( $url ) || ! wp_http_validate_url( $url ) || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return null; }
		$canonical = untrailingslashit( $url );
		return '' !== $canonical ? $canonical : home_url( '/' );
	}

	private function record_click( int $affiliate_id, string $url ): void {
		$hash = hash( 'sha256', $url );
		if ( $this->click_suppressed( $affiliate_id, $hash ) || ! $this->acquire_click_guards( $affiliate_id, $hash ) ) {
			return; }
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		try {
			$links = $this->tables->affiliate_links();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Content-addressed canonical URL insert.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (url_hash,canonical_url,created_at_gmt) VALUES (%s,%s,%s)', $links, $hash, $url, current_time( 'mysql', true ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique URL hash lookup.
			$link_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash=%s LIMIT 1', $links, $hash ) );
			if ( $link_id < 1 ) {
				throw new RuntimeException( 'Referral destination could not be recorded.' ); }
			$date = wp_date( 'Y-m-d', null, wp_timezone() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic aggregate upsert.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (affiliate_id,link_id,click_date,clicks) VALUES (%d,%d,%s,1) ON DUPLICATE KEY UPDATE clicks=clicks+1', $this->tables->affiliate_link_daily(), $affiliate_id, $link_id, $date ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lifetime aggregate upsert.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (affiliate_id,link_id,clicks) VALUES (%d,%d,1) ON DUPLICATE KEY UPDATE clicks=clicks+1', $this->tables->affiliate_link_totals(), $affiliate_id, $link_id ) );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$this->remember_click( $affiliate_id, $hash );
		} catch ( \Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			do_action( 'promoguard_affiliate_tracking_error', $exception );
		}
	}

	/**
	 * Atomically suppress repeat requesters and cap accepted writes per link.
	 *
	 * The requester fingerprint uses only server-observed values, is HMAC
	 * protected, and expires with the click-suppression window. Raw network
	 * identifiers are never persisted.
	 */
	private function acquire_click_guards( int $affiliate_id, string $url_hash ): bool {
		$now                = time();
		$suppression_expiry = $now + Settings::CLICK_SUPPRESSION_MINUTES * MINUTE_IN_SECONDS;
		$requester_key      = $this->requester_guard_key( $affiliate_id, $url_hash, $now );

		if ( ! $this->consume_guard( $requester_key, $suppression_expiry, 1 ) ) {
			return false;
		}

		$minute_start = intdiv( $now, MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS;
		$budget_key   = $this->signature( 'click-budget:' . $affiliate_id . ':' . $url_hash . ':' . $minute_start );

		return $this->consume_guard( $budget_key, $minute_start + 2 * MINUTE_IN_SECONDS, self::CLICK_BUDGET_PER_MINUTE );
	}

	/** Atomically acquire one slot from a short-lived server-side guard. */
	private function consume_guard( string $guard_key, int $expires, int $limit ): bool {
		global $wpdb;
		$now = current_time( 'mysql', true );

		// A changed duplicate reports two affected rows; an exhausted guard reports zero.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic abuse-control boundary on a plugin-owned indexed table.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (guard_key,expires_at_gmt,hits) VALUES (%s,%s,1) ON DUPLICATE KEY UPDATE hits=IF(expires_at_gmt < %s,1,IF(hits < %d,hits+1,hits)),expires_at_gmt=IF(expires_at_gmt < %s,VALUES(expires_at_gmt),expires_at_gmt)',
				$this->tables->affiliate_click_guards(),
				$guard_key,
				gmdate( 'Y-m-d H:i:s', $expires ),
				$now,
				$limit,
				$now
			)
		);

		return is_int( $result ) && $result > 0;
	}

	/** Build a purpose-specific, short-lived fingerprint without trusting proxy headers. */
	private function requester_guard_key( int $affiliate_id, string $url_hash, int $now ): string {
		$address    = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
		$bucket     = intdiv( $now, Settings::CLICK_SUPPRESSION_MINUTES * MINUTE_IN_SECONDS );

		return $this->signature( 'click-requester:' . $affiliate_id . ':' . $url_hash . ':' . $bucket . ':' . $address . ':' . $user_agent );
	}

	private function click_suppressed( int $affiliate_id, string $hash ): bool {
		$pairs = $this->recent_pairs();
		$key   = $affiliate_id . ':' . substr( $hash, 0, 16 );
		return isset( $pairs[ $key ] ) && (int) $pairs[ $key ] >= time() - Settings::CLICK_SUPPRESSION_MINUTES * MINUTE_IN_SECONDS;
	}

	private function remember_click( int $affiliate_id, string $hash ): void {
		$pairs         = $this->recent_pairs();
		$key           = $affiliate_id . ':' . substr( $hash, 0, 16 );
		$pairs[ $key ] = time();
		arsort( $pairs );
		$pairs   = array_slice( $pairs, 0, self::MAX_RECENT_PAIRS, true );
		$json    = wp_json_encode( $pairs );
		$payload = rtrim( strtr( base64_encode( is_string( $json ) ? $json : '{}' ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Compact signed cookie transport, not code obfuscation.
		$value   = $payload . '.' . $this->signature( 'clicks:' . $payload );
		$this->set_cookie( self::CLICK_COOKIE, $value, time() + Settings::CLICK_SUPPRESSION_MINUTES * MINUTE_IN_SECONDS, true );
		$_COOKIE[ self::CLICK_COOKIE ] = $value;
	}

	/** @return array<string, int> */
	private function recent_pairs(): array {
		$value = isset( $_COOKIE[ self::CLICK_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::CLICK_COOKIE ] ) ) : '';
		$parts = explode( '.', $value, 2 );
		if ( 2 !== count( $parts ) || ! hash_equals( $this->signature( 'clicks:' . $parts[0] ), $parts[1] ) ) {
			return array(); }
		$encoded = str_pad( strtr( $parts[0], '-_', '+/' ), (int) ceil( strlen( $parts[0] ) / 4 ) * 4, '=', STR_PAD_RIGHT );
		$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the signed JSON cookie created above.
		$data    = is_string( $decoded ) ? json_decode( $decoded, true ) : null;
		return is_array( $data ) ? array_filter( $data, 'is_int' ) : array();
	}

	private function set_cookie( string $name, string $value, int $expires, bool $http_only ): void {
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => $http_only,
				'samesite' => 'Lax',
			)
		);
	}
}
