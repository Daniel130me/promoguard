<?php
/**
 * Disposable WooCommerce spend-reward lifecycle smoke test.
 *
 * Run with: wp-env run cli wp eval-file tests/Integration/spend-reward-smoke.php
 *
 * @package PromoGuard
 */

use PromoGuard\Credit\CreditAdjustmentRepository;
use PromoGuard\Credit\CreditAccountViewRepository;
use PromoGuard\Credit\CreditAmount;
use PromoGuard\SpendReward\SpendRewardAccountingRepository;
use PromoGuard\SpendReward\SpendRewardProcessor;
use PromoGuard\SpendReward\SpendRewardReadRepository;
use PromoGuard\SpendReward\SpendRewardRule;
use PromoGuard\SpendReward\SpendRewardRuleRepository;
use PromoGuard\Support\TableNames;

if ( ! defined( 'ABSPATH' ) ) {
	throw new RuntimeException( 'This smoke test must run inside WordPress.' );
}

/**
 * Fail with a focused lifecycle diagnostic.
 *
 * @param bool   $condition Assertion result.
 * @param string $message   Failure message.
 * @throws RuntimeException When the assertion fails.
 */
function promoguard_spend_smoke_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only diagnostic.
		throw new RuntimeException( $message );
	}
}

/**
 * Create and pay one product-only customer order.
 *
 * @param int        $customer_id Customer user ID.
 * @param WC_Product $product     Product fixture.
 */
function promoguard_spend_smoke_order( int $customer_id, WC_Product $product ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $customer_id ) );
	promoguard_spend_smoke_assert( $order instanceof WC_Order, 'Order fixture could not be created.' );
	$order->set_billing_email( (string) get_userdata( $customer_id )->user_email );
	$order->set_currency( get_woocommerce_currency() );
	$order->add_product( $product, 1 );
	$order->calculate_totals();
	$order->payment_complete();
	promoguard_spend_smoke_assert( in_array( $order->get_status(), array( 'processing', 'completed' ), true ), 'Paid order did not enter an eligible status.' );
	return $order;
}

global $wpdb;

$tables   = TableNames::from_wordpress();
$currency = get_woocommerce_currency();
$run_id   = strtolower( wp_generate_password( 8, false, false ) );
$user_id  = wp_insert_user(
	array(
		'user_login' => 'promoguard_spend_' . $run_id,
		'user_pass'  => wp_generate_password( 24, true, true ),
		'user_email' => 'promoguard-spend-' . $run_id . '@example.test',
		'role'       => 'customer',
	)
);
promoguard_spend_smoke_assert( is_int( $user_id ) && $user_id > 0, 'Customer fixture could not be created.' );

$product = new WC_Product_Simple();
$product->set_name( 'PromoGuard spend reward fixture ' . $run_id );
$product->set_regular_price( '25' );
$product->set_price( '25' );
$product->set_virtual( true );
$product->save();
promoguard_spend_smoke_assert( $product->get_id() > 0, 'Product fixture could not be created.' );

wp_set_current_user( 1 );
$rule       = ( new SpendRewardRuleRepository( $tables ) )->replace(
	array(
		'enabled'            => true,
		'qualification_mode' => SpendRewardRule::MODE_CUMULATIVE,
		'reward_cycle'       => SpendRewardRule::CYCLE_ONE_TIME,
		'minimum_spend'      => '20',
		'reward_amount'      => '5',
		'change_reason'      => 'Disposable spend-reward lifecycle verification.',
	),
	1
);
$processor  = SpendRewardProcessor::from_wordpress();
$accounting = new SpendRewardAccountingRepository( $tables );
$reader     = new SpendRewardReadRepository( $tables );

$customer_order = promoguard_spend_smoke_order( $user_id, $product );
promoguard_spend_smoke_assert(
	function_exists( 'as_has_scheduled_action' )
		&& as_has_scheduled_action( 'promoguard_evaluate_spend_reward_order', array( $customer_order->get_id() ), 'promoguard-spend-reward' ),
	'Paid-order hook did not queue the idempotent Action Scheduler job.'
);
$processor->evaluate( $customer_order->get_id() );
$processor->evaluate( $customer_order->get_id() );

$progress = $reader->customer( $user_id )['current'];
promoguard_spend_smoke_assert( is_array( $progress ), 'Current customer progress is missing.' );
$line_items = $customer_order->get_items( 'line_item' );
$line_item  = reset( $line_items );
promoguard_spend_smoke_assert( $line_item instanceof WC_Order_Item_Product, 'Order line-item fixture is missing.' );
$product_total  = CreditAmount::normalize( ltrim( wc_format_decimal( (string) $line_item->get_total(), 8 ), '-' ) );
$product_tax    = CreditAmount::normalize( ltrim( wc_format_decimal( (string) $line_item->get_total_tax(), 8 ), '-' ) );
$expected_spend = CreditAmount::add( $product_total, $product_tax );
promoguard_spend_smoke_assert( $expected_spend === $progress['qualifying_spend'], 'Product spend and tax were not calculated exactly.' );
promoguard_spend_smoke_assert( 1 === (int) $progress['awarded_count'], 'Exact repeated evaluation created an incorrect award count.' );
$awards_table = $tables->spend_reward_awards();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Disposable uniqueness assertion.
$award_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$awards_table} WHERE wp_user_id=%d", $user_id ) );
promoguard_spend_smoke_assert( 1 === $award_count, 'Repeated processing duplicated a spend reward.' );

$available_balance = '0';
foreach ( ( new CreditAccountViewRepository( $tables ) )->balances( $user_id ) as $balance ) {
	if ( $currency === $balance['currency'] ) {
		$available_balance = $balance['available'];
		break;
	}
}
promoguard_spend_smoke_assert( CreditAmount::compare( $available_balance, '5' ) >= 0, 'Earned reward was not available to spend.' );
( new CreditAdjustmentRepository( $tables ) )->adjust(
	$user_id,
	CreditAdjustmentRepository::ACTION_WITHDRAW,
	$available_balance,
	$currency,
	'spend-smoke-withdraw-' . $run_id,
	'Disposable fixture simulating a customer spending the earned reward.'
);

$refund_tax = array();
foreach ( $line_item->get_taxes()['total'] as $rate_id => $tax_amount ) {
	$refund_tax[ $rate_id ] = '-' . CreditAmount::normalize( ltrim( wc_format_decimal( (string) $tax_amount, 8 ), '-' ) );
}
$refund = wc_create_refund(
	array(
		'order_id'       => $customer_order->get_id(),
		'amount'         => $expected_spend,
		'reason'         => 'Disposable spend-reward refund verification.',
		'refund_payment' => false,
		'restock_items'  => false,
		'line_items'     => array(
			$line_item->get_id() => array(
				'qty'          => -1,
				'refund_total' => '-' . $product_total,
				'refund_tax'   => $refund_tax,
			),
		),
	)
);
promoguard_spend_smoke_assert( $refund instanceof WC_Order_Refund, 'Refund fixture could not be created.' );
$processor->evaluate( $customer_order->get_id() );
$processor->evaluate( $customer_order->get_id() );

$progress = $reader->customer( $user_id )['current'];
promoguard_spend_smoke_assert( '0' === $progress['qualifying_spend'], 'Refund did not remove authoritative qualifying spend.' );
promoguard_spend_smoke_assert( 1 === (int) $progress['reversed_count'], 'Refund did not reverse the excess reward exactly once.' );
promoguard_spend_smoke_assert( 0 === CreditAmount::compare( (string) $progress['pending_recovery'], '5' ), 'Spent reward was not recorded as pending recovery.' );

$blocked_order = promoguard_spend_smoke_order( $user_id, $product );
$processor->evaluate( $blocked_order->get_id() );
$progress = $reader->customer( $user_id )['current'];
promoguard_spend_smoke_assert( 1 === (int) $progress['awarded_count'], 'Pending recovery failed to block a new spend reward.' );

$resolution = $accounting->resolve_recovery( $user_id, 'waive', 'Disposable lifecycle waiver verification.', 1 );
promoguard_spend_smoke_assert( '5' === $resolution['processed'][ $currency ], 'Waiver did not process the full pending amount.' );
$processor->evaluate( $blocked_order->get_id() );
$progress = $reader->customer( $user_id )['current'];
promoguard_spend_smoke_assert( 0 === CreditAmount::compare( (string) $progress['pending_recovery'], '0' ), 'Waiver did not clear pending recovery.' );
promoguard_spend_smoke_assert( 2 === (int) $progress['awarded_count'], 'Customer did not requalify after the recovery was waived.' );

$blocked_order->set_status( 'cancelled' );
$blocked_order->save();
$processor->evaluate( $blocked_order->get_id() );
$progress = $reader->customer( $user_id )['current'];
promoguard_spend_smoke_assert( 2 === (int) $progress['reversed_count'], 'Cancelled paid order did not reverse its reward.' );
promoguard_spend_smoke_assert( 0 === CreditAmount::compare( (string) $progress['pending_recovery'], '0' ), 'Available cancellation reversal incorrectly created recovery debt.' );

$transactions_table = $tables->credit_transactions();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Disposable ledger assertion.
$ledger_types = $wpdb->get_col( $wpdb->prepare( "SELECT type FROM {$transactions_table} WHERE wp_user_id=%d AND source='spend_reward' ORDER BY id", $user_id ) );
promoguard_spend_smoke_assert( array( 'spend_reward', 'spend_reward', 'spend_reward_reversal' ) === $ledger_types, 'Append-only reward ledger does not reconcile.' );

$recoveries_table = $tables->spend_reward_recoveries();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Disposable audit assertion.
$recovery_actions = $wpdb->get_col( $wpdb->prepare( "SELECT action FROM {$recoveries_table} WHERE wp_user_id=%d ORDER BY id", $user_id ) );
promoguard_spend_smoke_assert( array( 'recovery_pending', 'waived' ) === $recovery_actions, 'Recovery audit trail is incomplete.' );

$summary = PromoGuard\SpendReward\SpendRewardReadRepository::from_wordpress()->summary();
promoguard_spend_smoke_assert( isset( $summary[0]['net_reward_liability'] ), 'Spend-reward report omitted net reward liability.' );

WP_CLI::success( 'PromoGuard spend-reward lifecycle smoke test passed.' );
