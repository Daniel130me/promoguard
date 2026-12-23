<?php
/**
 * Immutable affiliate commission calculation snapshots.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use WC_Order;
use WC_Order_Item_Product;

/** Calculates eligible order lines using snapshotted global/product rules. */
final class CommissionCalculator {
	public const ORDER_META   = '_promoguard_affiliate_snapshot';
	public const PRODUCT_META = '_promoguard_affiliate_commission';

	/**
	 * Build an immutable order snapshot.
	 *
	 * @param array<string, mixed> $affiliate Affiliate record.
	 * @param array<string, mixed> $settings  Validated affiliate settings.
	 * @return array<string, mixed>
	 */
	public function snapshot( WC_Order $order, array $affiliate, array $settings ): array {
		$currency  = LedgerRepository::currency( (string) $order->get_currency() );
		$precision = max( 0, min( 8, function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2 ) );
		$items     = array();
		$total     = '0';
		$largest   = null;

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue; }
			$product = $item->get_product();
			if ( ! $product ) {
				continue; }
			$product_id   = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			$rule_product = $variation_id > 0 ? wc_get_product( $product_id ) : $product;
			$product_rule = $rule_product instanceof \WC_Product ? $rule_product->get_meta( self::PRODUCT_META, true ) : array();
			$product_rule = is_array( $product_rule ) ? $product_rule : array();
			$rule         = $this->effective_rule( $product_rule, $settings['commission'], $currency );
			$rule         = apply_filters( 'promoguard_affiliate_commission_line_rule', $rule, $item, $order );
			$rule         = $this->validate_rule( is_array( $rule ) ? $rule : array(), $currency );
			if ( 'disabled' === $rule['type'] || null === $rule['rate'] ) {
				continue; }

			$eligible = $this->non_negative_decimal( (string) $item->get_total() );
			$quantity = $this->non_negative_decimal( (string) $item->get_quantity() );
			$amount   = 'percent' === $rule['type']
				? Money::multiply( $eligible, $rule['rate'], 2 )
				: Money::multiply( $rule['rate'], $quantity );

			$items[ (int) $item_id ] = array(
				'order_item_id'      => (int) $item_id,
				'product_id'         => $product_id,
				'variation_id'       => $variation_id,
				'product_name'       => mb_substr( wp_strip_all_tags( $item->get_name() ), 0, 255 ),
				'quantity'           => $quantity,
				'eligible_total'     => $eligible,
				'rule_type'          => $rule['type'],
				'rate'               => $rule['rate'],
				'amount'             => $amount,
				'currency_precision' => $precision,
			);
			$total                   = Money::add( $total, $amount );
			if ( null === $largest || Money::compare( $eligible, $items[ $largest ]['eligible_total'] ) > 0 ) {
				$largest = (int) $item_id;
			}
		}

		$rounded    = Money::round( $total, $precision );
		$difference = Money::subtract( $rounded, $total );
		if ( null !== $largest && '0' !== $difference ) {
			$items[ $largest ]['amount'] = Money::add( $items[ $largest ]['amount'], $difference );
		}

		return array(
			'version'             => 1,
			'affiliate_id'        => (int) $affiliate['id'],
			'affiliate_epoch'     => (int) $affiliate['cookie_epoch'],
			'program_generation'  => (int) get_option( \PromoGuard\Support\Options::AFFILIATE_GENERATION, 1 ),
			'currency'            => $currency,
			'amount'              => $rounded,
			'items'               => array_values( $items ),
			'purchase_policy'     => (string) $settings['tracking']['purchase_policy'],
			'qualifying_statuses' => array_values( $settings['commission']['qualifying_statuses'] ),
			'release_mode'        => (string) $settings['commission']['release_mode'],
			'release_days'        => (int) $settings['commission']['release_days'],
			'captured_at_gmt'     => current_time( 'mysql', true ),
		);
	}

	/** Preserve WooCommerce decimal strings and clamp invalid negative order lines. */
	private function non_negative_decimal( string $value ): string {
		$normalized = Money::normalize( function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $value, 8 ) : $value );
		return Money::compare( $normalized, '0' ) < 0 ? '0' : $normalized;
	}

	/**
	 * Resolve a product override against the global commission rule.
	 *
	 * @param array<string, mixed> $product      Product-level rule.
	 * @param array<string, mixed> $global_rules Validated global rules.
	 * @return array{type: string, rate: string|null}
	 */
	private function effective_rule( array $product, array $global_rules, string $currency ): array {
		$mode = in_array( $product['type'] ?? '', array( 'percent', 'fixed', 'disabled' ), true ) ? $product['type'] : 'inherit';
		if ( 'disabled' === $mode ) {
			return array(
				'type' => 'disabled',
				'rate' => null,
			); }
		if ( 'percent' === $mode ) {
			return array(
				'type' => 'percent',
				'rate' => (string) ( $product['percent_rate'] ?? '0' ),
			); }
		if ( 'fixed' === $mode ) {
			$rates = is_array( $product['fixed_rates'] ?? null ) ? $product['fixed_rates'] : array();
			return array(
				'type' => 'fixed',
				'rate' => isset( $rates[ $currency ] ) ? (string) $rates[ $currency ] : null,
			);
		}
		if ( 'percent' === $global_rules['type'] ) {
			return array(
				'type' => 'percent',
				'rate' => (string) $global_rules['percent_rate'],
			); }
		return array(
			'type' => 'fixed',
			'rate' => isset( $global_rules['fixed_rates'][ $currency ] ) ? (string) $global_rules['fixed_rates'][ $currency ] : null,
		);
	}

	/**
	 * The commission rule that applies to one product, for display to affiliates.
	 * Variations use their parent product's rule, exactly as order snapshots do.
	 *
	 * @param array<string, mixed> $settings Validated affiliate settings.
	 * @return array{type: string, rate: string|null, currency: string}
	 */
	public function product_rule( \WC_Product $product, array $settings, string $currency ): array {
		$rule_product = $product->get_parent_id() > 0 ? wc_get_product( $product->get_parent_id() ) : $product;
		$product_rule = $rule_product instanceof \WC_Product ? $rule_product->get_meta( self::PRODUCT_META, true ) : array();
		$product_rule = is_array( $product_rule ) ? $product_rule : array();
		return $this->validate_rule( $this->effective_rule( $product_rule, $settings['commission'], $currency ), $currency );
	}

	/**
	 * Normalize a rule to a safe calculation shape.
	 *
	 * @param array<string, mixed> $rule Candidate rule.
	 * @return array{type: string, rate: string|null, currency: string}
	 */
	private function validate_rule( array $rule, string $currency ): array {
		$type = in_array( $rule['type'] ?? '', array( 'percent', 'fixed', 'disabled' ), true ) ? $rule['type'] : 'disabled';
		if ( 'disabled' === $type || ! isset( $rule['rate'] ) ) {
			return array(
				'type'     => 'disabled',
				'rate'     => null,
				'currency' => $currency,
			); }
		try {
			$rate = Money::normalize( (string) $rule['rate'] );
		} catch ( \InvalidArgumentException ) {
			return array(
				'type'     => 'disabled',
				'rate'     => null,
				'currency' => $currency,
			); }
		if ( Money::compare( $rate, '0' ) < 0 || ( 'percent' === $type && Money::compare( $rate, '100' ) > 0 ) ) {
			return array(
				'type'     => 'disabled',
				'rate'     => null,
				'currency' => $currency,
			);
		}
		return array(
			'type'     => $type,
			'rate'     => $rate,
			'currency' => $currency,
		);
	}
}
