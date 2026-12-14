<?php
/**
 * Authoritative WooCommerce order contribution calculation.
 *
 * @package PromoGuard
 */

namespace PromoGuard\SpendReward;

use PromoGuard\Credit\CreditAmount;
use PromoGuard\Credit\CreditRedemptionStore;
use WC_Order;
use WC_Order_Item_Product;

/** Calculates product-and-tax spend after coupons, refunds, and restored credit. */
final class SpendRewardContribution {
	// Typed signatures and focused summaries document this WooCommerce calculator.
	// phpcs:disable Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment.MissingShort
	public function __construct( private readonly CreditRedemptionStore $credits ) {}

	/** @return array{gross:string,refunded:string,credit_funded:string,net:string} */
	public function calculate( WC_Order $order ): array {
		$gross = '0';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$gross = CreditAmount::add( $gross, $this->magnitude( (string) $item->get_total() ) );
				$gross = CreditAmount::add( $gross, $this->magnitude( (string) $item->get_total_tax() ) );
			}
		}

		$refunded = '0';
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items( 'line_item' ) as $item ) {
				if ( $item instanceof WC_Order_Item_Product ) {
					$refunded = CreditAmount::add( $refunded, $this->magnitude( (string) $item->get_total() ) );
					$refunded = CreditAmount::add( $refunded, $this->magnitude( (string) $item->get_total_tax() ) );
				}
			}
		}
		$refunded     = CreditAmount::minimum( $gross, $refunded );
		$after_refund = CreditAmount::subtract( $gross, $refunded );

		$reservation = $this->credits->reservation( $order->get_id() );
		$credit      = '0';
		if ( null !== $reservation && 'consumed' === $reservation->status ) {
			$credit = CreditAmount::subtract( $reservation->consumed_amount, $reservation->restored_amount );
			$credit = CreditAmount::minimum( $credit, $after_refund );
		}

		return array(
			'gross'         => $gross,
			'refunded'      => $refunded,
			'credit_funded' => $credit,
			'net'           => CreditAmount::subtract( $after_refund, $credit ),
		);
	}

	/** Normalize the magnitude of a WooCommerce decimal without floating point. */
	private function magnitude( string $amount ): string {
		return CreditAmount::normalize( ltrim( wc_format_decimal( $amount, 8 ), '-' ) );
	}
}
