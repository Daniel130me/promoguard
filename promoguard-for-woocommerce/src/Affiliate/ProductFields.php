<?php
/**
 * WooCommerce product commission controls.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use WC_Product;

/** Adds a compact, variation-safe commission rule to parent products. */
final class ProductFields {
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
	}

	public static function render(): void {
		global $post;
		$product = $post ? wc_get_product( $post->ID ) : false;
		$value   = $product ? $product->get_meta( CommissionCalculator::PRODUCT_META, true ) : array();
		$value   = is_array( $value ) ? $value : array();
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => '_promoguard_affiliate_type',
				'label'       => __( 'Affiliate commission', 'promoguard-for-woocommerce' ),
				'value'       => $value['type'] ?? 'inherit',
				'options'     => array(
					'inherit'  => __( 'Use program setting', 'promoguard-for-woocommerce' ),
					'percent'  => __( 'Percentage', 'promoguard-for-woocommerce' ),
					'fixed'    => __( 'Fixed per unit', 'promoguard-for-woocommerce' ),
					'disabled' => __( 'No commission', 'promoguard-for-woocommerce' ),
				),
				'desc_tip'    => true,
				'description' => __( 'Parent product rules apply to all variations.', 'promoguard-for-woocommerce' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_promoguard_affiliate_percent',
				'label'             => __( 'Affiliate percentage', 'promoguard-for-woocommerce' ),
				'value'             => $value['percent_rate'] ?? '',
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '100',
					'step' => '0.00000001',
				),
			)
		);
		$lines = array();
		foreach ( (array) ( $value['fixed_rates'] ?? array() ) as $currency => $amount ) {
			$lines[] = $currency . '=' . $amount; }
		woocommerce_wp_textarea_input(
			array(
				'id'          => '_promoguard_affiliate_fixed_rates',
				'label'       => __( 'Fixed amounts by currency', 'promoguard-for-woocommerce' ),
				'value'       => implode( "\n", $lines ),
				'description' => __( 'One per line, for example USD=5. Orders in an unlisted currency receive no fixed commission.', 'promoguard-for-woocommerce' ),
				'desc_tip'    => true,
			)
		);
		echo '</div>';
	}

	public static function save( WC_Product $product ): void {
		if ( ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return; }
		// WooCommerce verifies its product-data nonce before this hook.
		$type = isset( $_POST['_promoguard_affiliate_type'] ) && is_scalar( $_POST['_promoguard_affiliate_type'] ) ? sanitize_key( (string) wp_unslash( $_POST['_promoguard_affiliate_type'] ) ) : 'inherit'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$type = in_array( $type, array( 'inherit', 'percent', 'fixed', 'disabled' ), true ) ? $type : 'inherit';
		$rate = isset( $_POST['_promoguard_affiliate_percent'] ) && is_scalar( $_POST['_promoguard_affiliate_percent'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['_promoguard_affiliate_percent'] ) ) : '0'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		try {
			$rate = Money::normalize( $rate );
		} catch ( \InvalidArgumentException ) {
			$rate = '0'; }
		if ( Money::compare( $rate, '100' ) > 0 ) {
			$rate = '100'; }
		$raw   = isset( $_POST['_promoguard_affiliate_fixed_rates'] ) && is_scalar( $_POST['_promoguard_affiliate_fixed_rates'] ) ? sanitize_textarea_field( (string) wp_unslash( $_POST['_promoguard_affiliate_fixed_rates'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$fixed = self::parse_rates( $raw );
		$product->update_meta_data(
			CommissionCalculator::PRODUCT_META,
			array(
				'type'         => $type,
				'percent_rate' => $rate,
				'fixed_rates'  => $fixed,
			)
		);
	}

	/** @return array<string,string> */
	public static function parse_rates( string $input ): array {
		$rates = array();
		$lines = preg_split( '/\r\n|\r|\n/', $input );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$parts    = array_map( 'trim', explode( '=', $line, 2 ) );
			$currency = strtoupper( $parts[0] );
			if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) || ! isset( $parts[1] ) ) {
				continue; }
			try {
				$amount = Money::normalize( $parts[1] );
			} catch ( \InvalidArgumentException ) {
				continue; }
			if ( Money::compare( $amount, '0' ) >= 0 ) {
				$rates[ $currency ] = $amount; }
		}
		ksort( $rates );
		return $rates;
	}
}
