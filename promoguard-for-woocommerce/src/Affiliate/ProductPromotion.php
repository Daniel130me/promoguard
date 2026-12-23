<?php
/**
 * Products an affiliate can promote, with ready-made referral links.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use WC_Product;

/** Finds published, buyable products that still earn commission. */
final class ProductPromotion {
	public const SEARCH_PARAMETER = 'pg-promote';
	private const LIMIT           = 12;

	public function __construct( private readonly CommissionCalculator $calculator ) {}

	public static function from_wordpress(): self {
		return new self( new CommissionCalculator() );
	}

	/**
	 * Search results, or the store's best sellers when the search is empty.
	 *
	 * @param array<string, mixed> $settings  Validated affiliate settings.
	 * @param array<string, mixed> $affiliate Approved affiliate row.
	 * @return array{search: string, items: array<int, array<string, string>>}
	 */
	public function products( string $search, array $settings, array $affiliate ): array {
		$search = mb_substr( trim( $search ), 0, 80 );
		$query  = array(
			'status'     => 'publish',
			'visibility' => '' === $search ? 'catalog' : 'search',
			'limit'      => self::LIMIT * 2, // Room for products that are skipped below.
			'return'     => 'objects',
		);
		if ( '' === $search ) {
			$query['orderby']  = 'meta_value_num';
			$query['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded, WooCommerce's own sales counter.
			$query['order']    = 'DESC';
		} else {
			$query['s'] = $search;
		}
		$products = wc_get_products( $query );
		$currency = strtoupper( (string) get_woocommerce_currency() );
		$items    = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() || 'private' === $product->get_status() ) {
				continue;
			}
			$earn = $this->earning_text( $product, $settings, $currency );
			if ( null === $earn ) {
				continue; // Commission is turned off for this product.
			}
			$url     = (string) get_permalink( $product->get_id() );
			$items[] = array(
				'id'    => (string) $product->get_id(),
				'name'  => $product->get_name(),
				'image' => $product->get_image( 'woocommerce_thumbnail' ),
				'price' => $product->get_price_html(),
				'earn'  => $earn,
				'link'  => add_query_arg( (string) $settings['tracking']['parameter'], (string) $affiliate['public_code'], $url ),
			);
			if ( count( $items ) >= self::LIMIT ) {
				break;
			}
		}
		return array(
			'search' => $search,
			'items'  => $items,
		);
	}

	/**
	 * Plain-language commission for one product, or null when it earns nothing.
	 *
	 * @param array<string, mixed> $settings Validated affiliate settings.
	 */
	private function earning_text( WC_Product $product, array $settings, string $currency ): ?string {
		$rule = $this->calculator->product_rule( $product, $settings, $currency );
		if ( 'disabled' === $rule['type'] || null === $rule['rate'] || 0 >= (float) $rule['rate'] ) {
			return null;
		}
		$rate = (float) $rule['rate'];
		if ( 'fixed' === $rule['type'] ) {
			/* translators: %s: commission amount per item. */
			return sprintf( __( 'You earn %s per item sold', 'promoguard-for-woocommerce' ), wp_strip_all_tags( wc_price( $rate ) ) );
		}
		$percent = rtrim( rtrim( number_format( $rate, 2, '.', '' ), '0' ), '.' );
		$price   = (float) wc_get_price_excluding_tax( $product );
		if ( $price <= 0 ) {
			/* translators: %s: commission percentage. */
			return sprintf( __( 'You earn %s%% of each sale', 'promoguard-for-woocommerce' ), $percent );
		}
		$estimate = wp_strip_all_tags( wc_price( $price * $rate / 100 ) );
		return $product->is_type( 'variable' )
			/* translators: 1: commission percentage, 2: estimated earning on the cheapest option. */
			? sprintf( __( 'You earn %1$s%% — from %2$s per sale', 'promoguard-for-woocommerce' ), $percent, $estimate )
			/* translators: 1: commission percentage, 2: estimated earning per sale. */
			: sprintf( __( 'You earn %1$s%% — about %2$s per sale', 'promoguard-for-woocommerce' ), $percent, $estimate );
	}
}
