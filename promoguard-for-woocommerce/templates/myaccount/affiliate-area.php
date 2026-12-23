<?php
/**
 * Affiliate enrollment, reporting, sharing, and withdrawals.
 *
 * @package PromoGuard
 */

defined( 'ABSPATH' ) || exit;
$affiliate_status = is_array( $affiliate ) ? (string) $affiliate['status'] : 'none';
$program_enabled  = \PromoGuard\Affiliate\Settings::enabled();
$can_operate      = $program_enabled && 'approved' === $affiliate_status;
$needs_review     = (bool) $settings['program']['approval_required'];
$wallet_mode      = 'wallet' === $settings['withdrawals']['payout_mode'];
$wallet           = isset( $wallet ) && is_array( $wallet ) ? $wallet : array();
$status_labels    = array(
	'pending'   => __( 'Being confirmed', 'promoguard-for-woocommerce' ),
	'available' => $wallet_mode ? __( 'Added to wallet', 'promoguard-for-woocommerce' ) : __( 'Ready', 'promoguard-for-woocommerce' ),
	'rejected'  => __( 'Not approved', 'promoguard-for-woocommerce' ),
	'refunded'  => __( 'Refunded', 'promoguard-for-woocommerce' ),
);

/*
 * Turn a GMT release time into "on 6 January (in 9 days)" in the store's timezone.
 * Days are counted by calendar date so "tomorrow" means tomorrow, not 24 hours.
 */
$release_when = static function ( string $gmt ): string {
	$day   = get_date_from_gmt( $gmt, 'Y-m-d' );
	$today = current_time( 'Y-m-d' );
	$days  = (int) round( ( strtotime( $day ) - strtotime( $today ) ) / DAY_IN_SECONDS );
	$date  = get_date_from_gmt( $gmt, (string) get_option( 'date_format' ) );
	if ( $days <= 0 ) {
		return __( 'any moment now', 'promoguard-for-woocommerce' );
	}
	if ( 1 === $days ) {
		/* translators: %s: date. */
		return sprintf( __( 'tomorrow, %s', 'promoguard-for-woocommerce' ), $date );
	}
	/* translators: 1: date, 2: number of days. */
	return sprintf( _n( 'on %1$s (in %2$d day)', 'on %1$s (in %2$d days)', $days, 'promoguard-for-woocommerce' ), $date, $days );
};
$release_days = (int) $settings['commission']['release_days'];
$next_release = is_array( $dashboard ) ? ( $dashboard['next_release'] ?? null ) : null;
// Pending applicants may join instantly once the store stops requiring approval.
$can_join        = 'none' === $affiliate_status || 'rejected' === $affiliate_status || ( 'pending' === $affiliate_status && ! $needs_review && empty( $was_rejected ) );
$commission_text = 'percent' === $settings['commission']['type']
	/* translators: %s: commission percentage. */
	? sprintf( __( 'Earn %s%% of every sale made through your personal link.', 'promoguard-for-woocommerce' ), $settings['commission']['percent_rate'] )
	: __( 'Earn a commission on every item sold through your personal link.', 'promoguard-for-woocommerce' );
?>
<div class="promoguard-affiliate" id="promoguard-affiliate-area">
	<header class="promoguard-affiliate__header">
		<div><h2><?php esc_html_e( 'Affiliate area', 'promoguard-for-woocommerce' ); ?></h2><p><?php echo esc_html( $wallet_mode ? __( 'Share store links and watch your wallet grow with every referred order.', 'promoguard-for-woocommerce' ) : __( 'Share store links, follow verified earnings, and request a payout.', 'promoguard-for-woocommerce' ) ); ?></p></div>
		<?php
		if ( 'approved' === $affiliate_status ) :
			?>
			<span class="promoguard-affiliate__status promoguard-affiliate__status--approved"><?php esc_html_e( 'Active', 'promoguard-for-woocommerce' ); ?></span><?php endif; ?>
	</header>

	<?php if ( $can_join && ! $program_enabled ) : ?>
		<div class="woocommerce-info" role="status"><?php esc_html_e( 'The affiliate program is not open right now. Please check back later.', 'promoguard-for-woocommerce' ); ?></div>
	<?php elseif ( $can_join ) : ?>
		<section class="promoguard-affiliate__section promoguard-affiliate__join" aria-labelledby="promoguard-affiliate-apply-title">
			<h3 id="promoguard-affiliate-apply-title"><?php esc_html_e( 'Become an affiliate', 'promoguard-for-woocommerce' ); ?></h3>
			<p><?php echo esc_html( $commission_text ); ?> <?php esc_html_e( 'Share it with friends or followers and withdraw your earnings when you are ready.', 'promoguard-for-woocommerce' ); ?></p>
			<?php
			if ( 'rejected' === $affiliate_status ) :
				?>
				<div class="woocommerce-info" role="status"><?php echo esc_html( '' !== (string) $affiliate['rejection_reason'] ? (string) $affiliate['rejection_reason'] : __( 'Your earlier request was not approved. You can update it and ask again; the store will review it.', 'promoguard-for-woocommerce' ) ); ?></div><?php endif; ?>
			<form method="post" class="promoguard-affiliate__form">
				<?php wp_nonce_field( 'promoguard_affiliate_account' ); ?>
				<?php
				if ( $settings['program']['application_url_enabled'] ) :
					?>
					<p class="form-row form-row-wide"><label for="promoguard-affiliate-url"><?php esc_html_e( 'Website or social profile', 'promoguard-for-woocommerce' ); ?> <span class="required" aria-hidden="true">*</span></label><input id="promoguard-affiliate-url" name="website_url" type="url" maxlength="2048" required autocomplete="url"></p><?php endif; ?>
				<?php
				if ( $settings['program']['promotion_plan_enabled'] ) :
					?>
					<p class="form-row form-row-wide"><label for="promoguard-affiliate-plan"><?php esc_html_e( 'How will you promote this store?', 'promoguard-for-woocommerce' ); ?> <span class="required" aria-hidden="true">*</span></label><textarea id="promoguard-affiliate-plan" name="promotion_plan" maxlength="3000" rows="4" required></textarea></p><?php endif; ?>
				<details class="promoguard-affiliate__terms"><summary><?php esc_html_e( 'Read the affiliate terms', 'promoguard-for-woocommerce' ); ?></summary><?php echo wp_kses_post( wpautop( \PromoGuard\Affiliate\Settings::terms() ) ); ?></details>
				<p><label><input type="checkbox" name="accept_terms" value="yes" required> <?php esc_html_e( 'I agree to the affiliate terms.', 'promoguard-for-woocommerce' ); ?></label></p>
				<input type="hidden" name="promoguard_affiliate_action" value="apply"><button class="woocommerce-button button" type="submit"><?php echo esc_html( $needs_review || 'rejected' === $affiliate_status ? __( 'Send request to join', 'promoguard-for-woocommerce' ) : __( 'Join and get my link', 'promoguard-for-woocommerce' ) ); ?></button>
			</form>
		</section>
	<?php elseif ( 'pending' === $affiliate_status ) : ?>
		<div class="woocommerce-info" role="status"><strong><?php esc_html_e( 'Your request to join is being reviewed', 'promoguard-for-woocommerce' ); ?></strong><br><?php esc_html_e( 'Your referral link will appear here as soon as the store approves you.', 'promoguard-for-woocommerce' ); ?></div>
	<?php elseif ( in_array( $affiliate_status, array( 'approved', 'suspended' ), true ) && is_array( $dashboard ) ) : ?>
		<?php
		if ( 'suspended' === $affiliate_status ) :
			?>
			<div class="woocommerce-error" role="alert"><strong><?php esc_html_e( 'Affiliate access suspended', 'promoguard-for-woocommerce' ); ?></strong><br><?php esc_html_e( 'New referrals and withdrawals are paused. Your existing financial history remains available below.', 'promoguard-for-woocommerce' ); ?></div>
			<?php
elseif ( ! $program_enabled ) :
	?>
			<div class="woocommerce-info" role="status"><?php esc_html_e( 'The affiliate program is paused. Existing earnings and history remain visible, but new tracking and withdrawals are unavailable.', 'promoguard-for-woocommerce' ); ?></div><?php endif; ?>
		<nav class="promoguard-affiliate__nav" aria-label="<?php esc_attr_e( 'Affiliate area sections', 'promoguard-for-woocommerce' ); ?>"><a href="#affiliate-overview"><?php esc_html_e( 'Overview', 'promoguard-for-woocommerce' ); ?></a><a href="#affiliate-sharing"><?php esc_html_e( 'Sharing', 'promoguard-for-woocommerce' ); ?></a>
		<?php
		if ( isset( $promotion ) && is_array( $promotion ) ) :
			?>
			<a href="#affiliate-products"><?php esc_html_e( 'Products', 'promoguard-for-woocommerce' ); ?></a><?php endif; ?><a href="#affiliate-withdrawals"><?php echo esc_html( $wallet_mode ? __( 'Payout details', 'promoguard-for-woocommerce' ) : __( 'Payouts', 'promoguard-for-woocommerce' ) ); ?></a><a href="#affiliate-history"><?php esc_html_e( 'History', 'promoguard-for-woocommerce' ); ?></a></nav>
		<section class="promoguard-affiliate__section" id="affiliate-overview"><h3><?php esc_html_e( 'Earnings overview', 'promoguard-for-woocommerce' ); ?></h3>
			<div class="promoguard-affiliate__metrics"><div><span><?php esc_html_e( 'Referral clicks', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['clicks'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Registered customers', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['customers'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Completed referred orders', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['completed_orders'] ) ); ?></strong></div></div>
			<?php if ( $wallet_mode ) : ?>
				<div class="promoguard-affiliate__metrics promoguard-affiliate__wallet">
				<?php
				foreach ( $wallet as $code => $balance ) :
					$pending = '0';
					foreach ( $dashboard['accounts'] as $account ) {
						if ( $account['currency'] === $code ) {
							$pending = (string) $account['pending_amount'];
						}
					}
					if ( (float) $balance <= 0 && (float) $pending <= 0 && count( $wallet ) > 1 ) {
						continue;
					}
					?>
					<div><span><?php esc_html_e( 'Your wallet', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo wp_kses_post( wc_price( $balance, array( 'currency' => $code ) ) ); ?></strong><small><?php esc_html_e( 'Spend it on anything in the shop. It is applied at checkout.', 'promoguard-for-woocommerce' ); ?></small></div>
					<div><span><?php esc_html_e( 'On the way', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo wp_kses_post( wc_price( $pending, array( 'currency' => $code ) ) ); ?></strong><small>
					<?php
					if ( is_array( $next_release ) && $next_release['currency'] === $code ) {
						/* translators: 1: amount, 2: when, for example "on 6 January (in 9 days)". */
						echo wp_kses_post( sprintf( __( 'Next %1$s lands in your wallet %2$s.', 'promoguard-for-woocommerce' ), wc_price( $next_release['amount'], array( 'currency' => $code ) ), esc_html( $release_when( $next_release['at'] ) ) ) );
					} elseif ( (float) $pending > 0 ) {
						echo esc_html(
							0 === $release_days
								? __( 'Earnings join your wallet as soon as the order is completed.', 'promoguard-for-woocommerce' )
								/* translators: %d: number of days. */
								: sprintf( _n( 'Earnings join your wallet %d day after the order is completed.', 'Earnings join your wallet %d days after the order is completed.', $release_days, 'promoguard-for-woocommerce' ), $release_days )
						);
					} else {
						esc_html_e( 'Earnings from new orders show here until they join your wallet.', 'promoguard-for-woocommerce' );
					}
					?>
					</small></div>
				<?php endforeach; ?>
				</div>
			<?php elseif ( $dashboard['accounts'] ) : ?>
				<div class="promoguard-affiliate__table-wrap"><table><thead><tr><th><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Being confirmed', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Ready to pay out', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Requested', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Paid to you', 'promoguard-for-woocommerce' ); ?></th></tr></thead><tbody>
				<?php foreach ( $dashboard['accounts'] as $account ) : ?>
					<tr><td data-label="<?php esc_attr_e( 'Currency', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $account['currency'] ); ?></td>
					<?php
					foreach ( array(
						'pending_amount'      => __( 'Being confirmed', 'promoguard-for-woocommerce' ),
						'available_amount'    => __( 'Ready to pay out', 'promoguard-for-woocommerce' ),
						'reserved_amount'     => __( 'Requested', 'promoguard-for-woocommerce' ),
						'settled_bank_amount' => __( 'Paid to you', 'promoguard-for-woocommerce' ),
					) as $field => $column ) :
						?>
						<td data-label="<?php echo esc_attr( $column ); ?>"><?php echo wp_kses_post( wc_price( max( 0, (float) $account[ $field ] ), array( 'currency' => $account['currency'] ) ) ); ?></td>
					<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody></table></div>
				<?php if ( is_array( $next_release ) ) : ?>
					<?php /* translators: 1: amount, 2: when, for example "on 6 January (in 9 days)". */ ?>
				<p class="promoguard-affiliate__next"><?php echo wp_kses_post( sprintf( __( 'Next %1$s is ready to pay out %2$s.', 'promoguard-for-woocommerce' ), wc_price( $next_release['amount'], array( 'currency' => $next_release['currency'] ) ), esc_html( $release_when( $next_release['at'] ) ) ) ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No earnings yet. Share your referral link to get started.', 'promoguard-for-woocommerce' ); ?></p>
			<?php endif; ?>
		</section>

		<?php
		if ( $can_operate ) :
			?>
			<section class="promoguard-affiliate__section" id="affiliate-sharing"><h3><?php esc_html_e( 'Share and earn', 'promoguard-for-woocommerce' ); ?></h3><label for="promoguard-referral-link"><?php esc_html_e( 'Your referral link', 'promoguard-for-woocommerce' ); ?></label><div class="promoguard-affiliate__copy"><input id="promoguard-referral-link" type="text" readonly value="<?php echo esc_attr( $referral_url ); ?>"><button class="button" type="button" data-promoguard-copy="promoguard-referral-link"><?php esc_html_e( 'Copy link', 'promoguard-for-woocommerce' ); ?></button></div><p class="promoguard-affiliate__feedback" role="status" aria-live="polite"></p>
			<div class="promoguard-affiliate__share"><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'Facebook', 'promoguard-for-woocommerce' ); ?></a><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'WhatsApp', 'promoguard-for-woocommerce' ); ?></a><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://t.me/share/url?url=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'Telegram', 'promoguard-for-woocommerce' ); ?></a></div>
			<?php
			if ( isset( $promotion ) && is_array( $promotion ) ) :
				$promote_url  = (string) ( $endpoint_url ?? '' );
				$promote_args = array();
				wp_parse_str( (string) wp_parse_url( $promote_url, PHP_URL_QUERY ), $promote_args );
				?>
			<div class="promoguard-affiliate__promote" id="affiliate-products">
				<h4><?php esc_html_e( 'Promote a product', 'promoguard-for-woocommerce' ); ?></h4>
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'Share a link straight to a product. You still earn on anything else the shopper buys.', 'promoguard-for-woocommerce' ); ?></p>
				<form method="get" action="<?php echo esc_url( strtok( $promote_url, '?' ) . '#affiliate-products' ); ?>" class="promoguard-affiliate__search" role="search">
					<?php foreach ( $promote_args as $arg_name => $arg_value ) : ?>
						<?php if ( is_scalar( $arg_value ) && \PromoGuard\Affiliate\ProductPromotion::SEARCH_PARAMETER !== $arg_name ) : ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $arg_name ); ?>" value="<?php echo esc_attr( (string) $arg_value ); ?>">
						<?php endif; ?>
					<?php endforeach; ?>
					<label class="screen-reader-text" for="promoguard-product-search"><?php esc_html_e( 'Search products', 'promoguard-for-woocommerce' ); ?></label>
					<input id="promoguard-product-search" type="search" name="<?php echo esc_attr( \PromoGuard\Affiliate\ProductPromotion::SEARCH_PARAMETER ); ?>" value="<?php echo esc_attr( $promotion['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search for a product', 'promoguard-for-woocommerce' ); ?>">
					<button class="button" type="submit"><?php esc_html_e( 'Search', 'promoguard-for-woocommerce' ); ?></button>
				</form>
				<?php if ( '' === $promotion['search'] && $promotion['items'] ) : ?>
					<p><strong><?php esc_html_e( 'Best sellers', 'promoguard-for-woocommerce' ); ?></strong></p>
				<?php elseif ( '' !== $promotion['search'] ) : ?>
					<?php /* translators: %s: search words. */ ?>
					<p><strong><?php echo esc_html( sprintf( __( 'Results for "%s"', 'promoguard-for-woocommerce' ), $promotion['search'] ) ); ?></strong> <a href="<?php echo esc_url( $promote_url . '#affiliate-products' ); ?>"><?php esc_html_e( 'Show best sellers', 'promoguard-for-woocommerce' ); ?></a></p>
				<?php endif; ?>
				<?php if ( ! $promotion['items'] ) : ?>
					<p class="promoguard-affiliate__empty"><?php echo esc_html( '' === $promotion['search'] ? __( 'No products are available to promote yet.', 'promoguard-for-woocommerce' ) : __( 'No products match your search. Try another word.', 'promoguard-for-woocommerce' ) ); ?></p>
				<?php else : ?>
				<ul class="promoguard-affiliate__products">
					<?php foreach ( $promotion['items'] as $item ) : ?>
						<?php $field = 'promoguard-product-link-' . $item['id']; ?>
					<li class="promoguard-affiliate__product" data-promoguard-copy-scope>
						<div class="promoguard-affiliate__product-image"><?php echo wp_kses_post( $item['image'] ); ?></div>
						<div class="promoguard-affiliate__product-body">
							<strong><?php echo esc_html( $item['name'] ); ?></strong>
							<span class="promoguard-affiliate__product-price"><?php echo wp_kses_post( $item['price'] ); ?></span>
							<span class="promoguard-affiliate__product-earn"><?php echo esc_html( $item['earn'] ); ?></span>
							<div class="promoguard-affiliate__copy"><label class="screen-reader-text" for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( sprintf( /* translators: %s: product name. */ __( 'Referral link for %s', 'promoguard-for-woocommerce' ), $item['name'] ) ); ?></label><input id="<?php echo esc_attr( $field ); ?>" type="text" readonly value="<?php echo esc_attr( $item['link'] ); ?>"><button class="button" type="button" data-promoguard-copy="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'Copy link', 'promoguard-for-woocommerce' ); ?></button></div>
							<p class="promoguard-affiliate__feedback" role="status" aria-live="polite"></p>
							<div class="promoguard-affiliate__share promoguard-affiliate__share--small"><a target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $item['name'] . ' ' . $item['link'] ) ); ?>"><?php esc_html_e( 'WhatsApp', 'promoguard-for-woocommerce' ); ?></a> · <a target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $item['link'] ) ); ?>"><?php esc_html_e( 'Facebook', 'promoguard-for-woocommerce' ); ?></a> · <a target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://t.me/share/url?url=' . rawurlencode( $item['link'] ) . '&text=' . rawurlencode( $item['name'] ) ); ?>"><?php esc_html_e( 'Telegram', 'promoguard-for-woocommerce' ); ?></a> · <a target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $item['link'] ); ?>"><?php esc_html_e( 'View', 'promoguard-for-woocommerce' ); ?></a></div>
						</div>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<?php
			if ( $dashboard['top_links'] ) :
				?>
				<h4><?php esc_html_e( 'Top referral links', 'promoguard-for-woocommerce' ); ?></h4><ol class="promoguard-affiliate__links">
				<?php
				foreach ( $dashboard['top_links'] as $top_link ) :
					?>
				<li><a href="<?php echo esc_url( add_query_arg( $settings['tracking']['parameter'], $affiliate['public_code'], $top_link['canonical_url'] ) ); ?>"><?php echo esc_html( $top_link['canonical_url'] ); ?></a><strong><?php echo esc_html( number_format_i18n( $top_link['clicks'] ) ); ?></strong></li><?php endforeach; ?></ol><?php endif; ?>
		</section>

		<section class="promoguard-affiliate__section" id="affiliate-withdrawals"><h3><?php echo esc_html( $wallet_mode ? __( 'Payout details', 'promoguard-for-woocommerce' ) : __( 'Request a payout', 'promoguard-for-woocommerce' ) ); ?></h3><div class="promoguard-affiliate__split">
			<?php if ( ! $wallet_mode ) : ?>
			<div>
				<?php
				$payout_minimum = \PromoGuard\Affiliate\Settings::withdrawal_minimum( 'bank', strtoupper( (string) get_woocommerce_currency() ) );
				if ( ! $dashboard['accounts'] ) :
					?>
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'You have nothing to pay out yet.', 'promoguard-for-woocommerce' ); ?></p>
				<?php elseif ( ! is_array( $bank_profile ) ) : ?>
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'Add your payout details first, then you can request a payout.', 'promoguard-for-woocommerce' ); ?></p>
			<?php else : ?>
				<form method="post" class="promoguard-affiliate__form"><?php wp_nonce_field( 'promoguard_affiliate_account' ); ?><input type="hidden" name="method" value="bank">
				<p><label for="promoguard-withdrawal-currency"><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-withdrawal-currency" name="currency">
				<?php foreach ( $dashboard['accounts'] as $account ) : ?>
					<option value="<?php echo esc_attr( $account['currency'] ); ?>"><?php echo esc_html( $account['currency'] ); ?></option>
				<?php endforeach; ?>
				</select></p>
				<p><label for="promoguard-withdrawal-amount"><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-withdrawal-amount" name="amount" type="number" min="0.01" step="0.01" required>
				<?php if ( null !== $payout_minimum ) : ?>
					<?php /* translators: %s: minimum payout amount. */ ?>
					<small><?php echo wp_kses_post( sprintf( __( 'Minimum payout: %s', 'promoguard-for-woocommerce' ), wc_price( $payout_minimum ) ) ); ?></small>
				<?php endif; ?>
				</p>
				<input type="hidden" name="promoguard_affiliate_action" value="withdraw"><button class="woocommerce-button button" type="submit"><?php esc_html_e( 'Request payout', 'promoguard-for-woocommerce' ); ?></button></form>
			<?php endif; ?>
			</div>
			<?php endif; ?>
				<div>
				<?php if ( $wallet_mode ) : ?>
					<p class="promoguard-affiliate__empty"><?php esc_html_e( 'Optional. Only the store can see these details.', 'promoguard-for-woocommerce' ); ?></p>
				<?php else : ?>
					<h4><?php esc_html_e( 'Payout details', 'promoguard-for-woocommerce' ); ?></h4>
				<?php endif; ?>
				<?php
				if ( $bank_profile ) :
					?>
					<?php /* translators: 1: bank name, 2: last four account characters, 3: country code. */ ?>
					<p class="woocommerce-info"><?php echo esc_html( sprintf( __( '%1$s account ending %2$s (%3$s)', 'promoguard-for-woocommerce' ), $bank_profile['bank_name'], $bank_profile['account_last_four'], $bank_profile['country'] ) ); ?></p><?php endif; ?><details><summary><?php echo esc_html( $bank_profile ? __( 'Update payout details', 'promoguard-for-woocommerce' ) : __( 'Add payout details', 'promoguard-for-woocommerce' ) ); ?></summary><form method="post" class="promoguard-affiliate__form promoguard-affiliate__bank"><?php wp_nonce_field( 'promoguard_affiliate_account' ); ?>
					<?php
					foreach ( array(
						'country'            => __( 'Country code', 'promoguard-for-woocommerce' ),
						'bank_name'          => __( 'Bank name', 'promoguard-for-woocommerce' ),
						'beneficiary_name'   => __( 'Beneficiary name', 'promoguard-for-woocommerce' ),
						'account_identifier' => __( 'Account number or IBAN', 'promoguard-for-woocommerce' ),
						'routing_code'       => __( 'Routing or sort code (optional)', 'promoguard-for-woocommerce' ),
						'swift_bic'          => __( 'SWIFT/BIC (optional)', 'promoguard-for-woocommerce' ),
					) as $name => $label ) :
						?>
					<p><label for="promoguard-bank-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label><input id="promoguard-bank-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" type="text" maxlength="<?php echo esc_attr( 'country' === $name ? 2 : ( in_array( $name, array( 'bank_name', 'beneficiary_name' ), true ) ? 120 : 64 ) ); ?>" <?php echo in_array( $name, array( 'country', 'bank_name', 'beneficiary_name', 'account_identifier' ), true ) ? 'required' : ''; ?>></p><?php endforeach; ?><p><label for="promoguard-bank-note"><?php esc_html_e( 'Payment note (optional)', 'promoguard-for-woocommerce' ); ?></label><textarea id="promoguard-bank-note" name="bank_note" maxlength="500" rows="2"></textarea></p><input type="hidden" name="promoguard_affiliate_action" value="bank_profile"><button class="button" type="submit"><?php esc_html_e( 'Save payout details', 'promoguard-for-woocommerce' ); ?></button><p class="promoguard-affiliate__hint"><?php esc_html_e( 'Never enter a PIN, password, card number, or online banking credentials.', 'promoguard-for-woocommerce' ); ?></p></form></details></div>
		</div></section>

		<section class="promoguard-affiliate__section" id="affiliate-history"><h3><?php esc_html_e( 'Commission history', 'promoguard-for-woocommerce' ); ?></h3>
			<?php
			$commissions = $dashboard['commissions']; if ( $commissions['items'] ) :
				?>
			<div class="promoguard-affiliate__table-wrap"><table><thead><tr><th><?php esc_html_e( 'Order', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Date', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Status', 'promoguard-for-woocommerce' ); ?></th></tr></thead><tbody>
				<?php
				foreach ( $commissions['items'] as $row ) :
					?>
			<tr><td data-label="<?php esc_attr_e( 'Order', 'promoguard-for-woocommerce' ); ?>">#<?php echo esc_html( $row['order_id'] ); ?></td><td data-label="<?php esc_attr_e( 'Date', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( get_date_from_gmt( $row['created_at_gmt'], get_option( 'date_format' ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Amount', 'promoguard-for-woocommerce' ); ?>"><?php echo wp_kses_post( wc_price( $row['current_amount'], array( 'currency' => $row['currency'] ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Status', 'promoguard-for-woocommerce' ); ?>"><span class="promoguard-affiliate__status promoguard-affiliate__status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $status_labels[ $row['status'] ] ?? ucfirst( (string) $row['status'] ) ); ?></span>
					<?php
					if ( 'pending' === $row['status'] ) :
						if ( ! empty( $row['release_at_gmt'] ) ) {
							$waiting = $wallet_mode
							/* translators: %s: when, for example "on 6 January (in 9 days)". */
							? sprintf( __( 'Lands in your wallet %s', 'promoguard-for-woocommerce' ), $release_when( (string) $row['release_at_gmt'] ) )
							/* translators: %s: when, for example "on 6 January (in 9 days)". */
							: sprintf( __( 'Ready to pay out %s', 'promoguard-for-woocommerce' ), $release_when( (string) $row['release_at_gmt'] ) );
						} elseif ( 'awaiting' === ( $row['review_status'] ?? '' ) ) {
							$waiting = __( 'Waiting for the store to approve it', 'promoguard-for-woocommerce' );
						} else {
							$waiting = __( 'Waiting for the order to be completed', 'promoguard-for-woocommerce' );
						}
						?>
					<small class="promoguard-affiliate__when"><?php echo esc_html( $waiting ); ?></small>
					<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
				<?php
else :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No commissions have been recorded yet.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?>
			<?php $withdrawals = $dashboard['withdrawals']; ?>
			<?php if ( ! $wallet_mode ) : ?>
			<h3><?php esc_html_e( 'Payout history', 'promoguard-for-woocommerce' ); ?></h3>
				<?php
				$withdrawals = $dashboard['withdrawals']; if ( $withdrawals['items'] ) :
					?>
				<div class="promoguard-affiliate__table-wrap"><table><thead><tr><th><?php esc_html_e( 'Requested', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Method', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Status', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Action', 'promoguard-for-woocommerce' ); ?></th></tr></thead><tbody>
					<?php
					foreach ( $withdrawals['items'] as $row ) :
						?>
				<tr><td data-label="<?php esc_attr_e( 'Requested', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( get_date_from_gmt( $row['requested_at_gmt'], get_option( 'date_format' ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Method', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( 'store_credit' === $row['method'] ? __( 'Store credit', 'promoguard-for-woocommerce' ) : __( 'Bank transfer', 'promoguard-for-woocommerce' ) ); ?></td><td data-label="<?php esc_attr_e( 'Amount', 'promoguard-for-woocommerce' ); ?>"><?php echo wp_kses_post( wc_price( $row['amount'], array( 'currency' => $row['currency'] ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Status', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></td><td data-label="<?php esc_attr_e( 'Action', 'promoguard-for-woocommerce' ); ?>">
						<?php
						if ( 'requested' === $row['status'] ) :
							?>
	<form method="post"><?php wp_nonce_field( 'promoguard_affiliate_account' ); ?><input type="hidden" name="promoguard_affiliate_action" value="cancel_withdrawal"><input type="hidden" name="withdrawal_uuid" value="<?php echo esc_attr( $row['uuid'] ); ?>"><input type="hidden" name="version" value="<?php echo esc_attr( $row['version'] ); ?>"><button class="button" type="submit"><?php esc_html_e( 'Cancel', 'promoguard-for-woocommerce' ); ?></button></form>
							<?php
					else :
						echo '&ndash;';
								endif;
					?>
</td></tr><?php endforeach; ?></tbody></table></div>
					<?php
else :
	?>
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No payouts requested yet.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?>
			<?php endif; ?>
		</section><?php endif; ?>
	<?php endif; ?>
</div>
