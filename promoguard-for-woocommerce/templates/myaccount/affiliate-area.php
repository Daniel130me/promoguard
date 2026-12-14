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
$bank_ready       = $settings['withdrawals']['bank_enabled'] && is_array( $bank_profile );
$can_withdraw     = $settings['withdrawals']['store_credit_enabled'] || $bank_ready;
?>
<div class="promoguard-affiliate" id="promoguard-affiliate-area">
	<header class="promoguard-affiliate__header">
		<div><h2><?php esc_html_e( 'Affiliate area', 'promoguard-for-woocommerce' ); ?></h2><p><?php esc_html_e( 'Share store links, follow verified earnings, and request a withdrawal.', 'promoguard-for-woocommerce' ); ?></p></div>
		<?php
		if ( 'approved' === $affiliate_status ) :
			?>
			<span class="promoguard-affiliate__status promoguard-affiliate__status--approved"><?php esc_html_e( 'Approved', 'promoguard-for-woocommerce' ); ?></span><?php endif; ?>
	</header>

	<?php if ( ( 'none' === $affiliate_status || 'rejected' === $affiliate_status ) && ! $program_enabled ) : ?>
		<div class="woocommerce-info" role="status"><?php esc_html_e( 'The affiliate program is not accepting applications right now.', 'promoguard-for-woocommerce' ); ?></div>
	<?php elseif ( 'none' === $affiliate_status || 'rejected' === $affiliate_status ) : ?>
		<section class="promoguard-affiliate__section" aria-labelledby="promoguard-affiliate-apply-title">
			<h3 id="promoguard-affiliate-apply-title"><?php esc_html_e( 'Apply to the affiliate program', 'promoguard-for-woocommerce' ); ?></h3>
			<?php
			if ( 'rejected' === $affiliate_status ) :
				?>
				<div class="woocommerce-info" role="status"><?php echo esc_html( '' !== $affiliate['rejection_reason'] ? $affiliate['rejection_reason'] : __( 'Your earlier application was not approved. You may update it and apply again.', 'promoguard-for-woocommerce' ) ); ?></div><?php endif; ?>
			<form method="post" class="promoguard-affiliate__form">
				<?php wp_nonce_field( 'promoguard_affiliate_account' ); ?>
				<?php
				if ( $settings['program']['application_url_enabled'] ) :
					?>
					<p class="form-row form-row-wide"><label for="promoguard-affiliate-url"><?php esc_html_e( 'Website or public profile', 'promoguard-for-woocommerce' ); ?> <span class="required" aria-hidden="true">*</span></label><input id="promoguard-affiliate-url" name="website_url" type="url" maxlength="2048" required autocomplete="url"></p><?php endif; ?>
				<?php
				if ( $settings['program']['promotion_plan_enabled'] ) :
					?>
					<p class="form-row form-row-wide"><label for="promoguard-affiliate-plan"><?php esc_html_e( 'How will you promote this store?', 'promoguard-for-woocommerce' ); ?> <span class="required" aria-hidden="true">*</span></label><textarea id="promoguard-affiliate-plan" name="promotion_plan" maxlength="3000" rows="4" required></textarea></p><?php endif; ?>
				<div class="promoguard-affiliate__terms" tabindex="0"><h4><?php esc_html_e( 'Affiliate terms', 'promoguard-for-woocommerce' ); ?></h4><?php echo wp_kses_post( wpautop( $settings['program']['terms_content'] ) ); ?></div>
				<p><label><input type="checkbox" name="accept_terms" value="yes" required> <?php esc_html_e( 'I have read and agree to the affiliate terms.', 'promoguard-for-woocommerce' ); ?></label></p>
				<input type="hidden" name="promoguard_affiliate_action" value="apply"><button class="woocommerce-button button" type="submit"><?php esc_html_e( 'Submit application', 'promoguard-for-woocommerce' ); ?></button>
			</form>
		</section>
	<?php elseif ( 'pending' === $affiliate_status ) : ?>
		<div class="woocommerce-info" role="status"><strong><?php esc_html_e( 'Application under review', 'promoguard-for-woocommerce' ); ?></strong><br><?php esc_html_e( 'Tracking and commissions will become available after approval.', 'promoguard-for-woocommerce' ); ?></div>
	<?php elseif ( in_array( $affiliate_status, array( 'approved', 'suspended' ), true ) && is_array( $dashboard ) ) : ?>
		<?php
		if ( 'suspended' === $affiliate_status ) :
			?>
			<div class="woocommerce-error" role="alert"><strong><?php esc_html_e( 'Affiliate access suspended', 'promoguard-for-woocommerce' ); ?></strong><br><?php esc_html_e( 'New referrals and withdrawals are paused. Your existing financial history remains available below.', 'promoguard-for-woocommerce' ); ?></div>
			<?php
elseif ( ! $program_enabled ) :
	?>
			<div class="woocommerce-info" role="status"><?php esc_html_e( 'The affiliate program is paused. Existing earnings and history remain visible, but new tracking and withdrawals are unavailable.', 'promoguard-for-woocommerce' ); ?></div><?php endif; ?>
		<nav class="promoguard-affiliate__nav" aria-label="<?php esc_attr_e( 'Affiliate area sections', 'promoguard-for-woocommerce' ); ?>"><a href="#affiliate-overview"><?php esc_html_e( 'Overview', 'promoguard-for-woocommerce' ); ?></a><a href="#affiliate-sharing"><?php esc_html_e( 'Sharing', 'promoguard-for-woocommerce' ); ?></a><a href="#affiliate-withdrawals"><?php esc_html_e( 'Withdrawals', 'promoguard-for-woocommerce' ); ?></a><a href="#affiliate-history"><?php esc_html_e( 'History', 'promoguard-for-woocommerce' ); ?></a></nav>
		<section class="promoguard-affiliate__section" id="affiliate-overview"><h3><?php esc_html_e( 'Earnings overview', 'promoguard-for-woocommerce' ); ?></h3>
			<div class="promoguard-affiliate__metrics"><div><span><?php esc_html_e( 'Referral clicks', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['clicks'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Registered customers', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['customers'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Completed referred orders', 'promoguard-for-woocommerce' ); ?></span><strong><?php echo esc_html( number_format_i18n( $dashboard['totals']['completed_orders'] ) ); ?></strong></div></div>
			<?php
			if ( $dashboard['accounts'] ) :
				?>
				<div class="promoguard-affiliate__table-wrap"><table><thead><tr><th><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Pending', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Available', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Reserved', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Bank paid', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Store credit', 'promoguard-for-woocommerce' ); ?></th></tr></thead><tbody>
				<?php
				foreach ( $dashboard['accounts'] as $account ) :
					?>
				<tr><td data-label="<?php esc_attr_e( 'Currency', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $account['currency'] ); ?></td>
					<?php
					foreach ( array( 'pending_amount', 'available_amount', 'reserved_amount', 'settled_bank_amount', 'converted_credit_amount' ) as $field ) :
						?>
	<td data-label="<?php echo esc_attr( $field ); ?>"><?php echo wp_kses_post( wc_price( $account[ $field ], array( 'currency' => $account['currency'] ) ) ); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
				<?php
else :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No earnings yet. Share your referral link to get started.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?>
		</section>

		<?php
		if ( $can_operate ) :
			?>
			<section class="promoguard-affiliate__section" id="affiliate-sharing"><h3><?php esc_html_e( 'Share and earn', 'promoguard-for-woocommerce' ); ?></h3><label for="promoguard-referral-link"><?php esc_html_e( 'Your referral link', 'promoguard-for-woocommerce' ); ?></label><div class="promoguard-affiliate__copy"><input id="promoguard-referral-link" type="text" readonly value="<?php echo esc_attr( $referral_url ); ?>"><button class="button" type="button" data-promoguard-copy="promoguard-referral-link"><?php esc_html_e( 'Copy link', 'promoguard-for-woocommerce' ); ?></button></div><p class="promoguard-affiliate__feedback" role="status" aria-live="polite"></p>
			<div class="promoguard-affiliate__share"><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'Facebook', 'promoguard-for-woocommerce' ); ?></a><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'WhatsApp', 'promoguard-for-woocommerce' ); ?></a><a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://t.me/share/url?url=' . rawurlencode( $referral_url ) ); ?>"><?php esc_html_e( 'Telegram', 'promoguard-for-woocommerce' ); ?></a></div>
			<?php
			if ( $dashboard['top_links'] ) :
				?>
				<h4><?php esc_html_e( 'Top referral links', 'promoguard-for-woocommerce' ); ?></h4><ol class="promoguard-affiliate__links">
				<?php
				foreach ( $dashboard['top_links'] as $top_link ) :
					?>
				<li><a href="<?php echo esc_url( add_query_arg( $settings['tracking']['parameter'], $affiliate['public_code'], $top_link['canonical_url'] ) ); ?>"><?php echo esc_html( $top_link['canonical_url'] ); ?></a><strong><?php echo esc_html( number_format_i18n( $top_link['clicks'] ) ); ?></strong></li><?php endforeach; ?></ol><?php endif; ?>
		</section>

		<section class="promoguard-affiliate__section" id="affiliate-withdrawals"><h3><?php esc_html_e( 'Withdraw earnings', 'promoguard-for-woocommerce' ); ?></h3><div class="promoguard-affiliate__split"><div><h4><?php esc_html_e( 'Request withdrawal', 'promoguard-for-woocommerce' ); ?></h4>
			<?php
			if ( $dashboard['accounts'] && $can_withdraw ) :
				?>
			<form method="post" class="promoguard-affiliate__form"><?php wp_nonce_field( 'promoguard_affiliate_account' ); ?><p><label for="promoguard-withdrawal-method"><?php esc_html_e( 'Method', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-withdrawal-method" name="method">
				<?php
				if ( $bank_ready ) :
					?>
			<option value="bank"><?php esc_html_e( 'Bank transfer', 'promoguard-for-woocommerce' ); ?></option><?php endif; ?>
				<?php
				if ( $settings['withdrawals']['store_credit_enabled'] ) :
					?>
	<option value="store_credit"><?php esc_html_e( 'Store credit', 'promoguard-for-woocommerce' ); ?></option><?php endif; ?></select></p><p><label for="promoguard-withdrawal-currency"><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-withdrawal-currency" name="currency">
				<?php
				foreach ( $dashboard['accounts'] as $account ) :
					?>
	<option value="<?php echo esc_attr( $account['currency'] ); ?>"><?php echo esc_html( $account['currency'] ); ?></option><?php endforeach; ?></select></p><p><label for="promoguard-withdrawal-amount"><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-withdrawal-amount" name="amount" type="number" min="0.00000001" step="0.00000001" required></p><input type="hidden" name="promoguard_affiliate_action" value="withdraw"><button class="woocommerce-button button" type="submit"><?php esc_html_e( 'Request withdrawal', 'promoguard-for-woocommerce' ); ?></button></form>
				<?php
elseif ( ! $dashboard['accounts'] ) :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'There is no currency balance to withdraw yet.', 'promoguard-for-woocommerce' ); ?></p>
	<?php
elseif ( $settings['withdrawals']['bank_enabled'] ) :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'Add a bank profile before requesting a bank transfer.', 'promoguard-for-woocommerce' ); ?></p>
	<?php
else :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No withdrawal methods are currently available. Your earnings remain safely recorded.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?></div>
			<?php if ( $settings['withdrawals']['bank_enabled'] ) : ?>
				<div><h4><?php esc_html_e( 'Bank profile', 'promoguard-for-woocommerce' ); ?></h4>
				<?php
				if ( $bank_profile ) :
					?>
					<?php /* translators: 1: bank name, 2: last four account characters, 3: country code. */ ?>
					<p class="woocommerce-info"><?php echo esc_html( sprintf( __( '%1$s account ending %2$s (%3$s)', 'promoguard-for-woocommerce' ), $bank_profile['bank_name'], $bank_profile['account_last_four'], $bank_profile['country'] ) ); ?></p><?php endif; ?><details><summary><?php echo esc_html( $bank_profile ? __( 'Replace bank profile', 'promoguard-for-woocommerce' ) : __( 'Add bank profile', 'promoguard-for-woocommerce' ) ); ?></summary><form method="post" class="promoguard-affiliate__form promoguard-affiliate__bank"><?php wp_nonce_field( 'promoguard_affiliate_account' ); ?>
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
					<p><label for="promoguard-bank-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label><input id="promoguard-bank-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" type="text" maxlength="<?php echo esc_attr( 'country' === $name ? 2 : ( in_array( $name, array( 'bank_name', 'beneficiary_name' ), true ) ? 120 : 64 ) ); ?>" <?php echo in_array( $name, array( 'country', 'bank_name', 'beneficiary_name', 'account_identifier' ), true ) ? 'required' : ''; ?>></p><?php endforeach; ?><p><label for="promoguard-bank-note"><?php esc_html_e( 'Payment note (optional)', 'promoguard-for-woocommerce' ); ?></label><textarea id="promoguard-bank-note" name="bank_note" maxlength="500" rows="2"></textarea></p><input type="hidden" name="promoguard_affiliate_action" value="bank_profile"><button class="button" type="submit"><?php esc_html_e( 'Save encrypted bank profile', 'promoguard-for-woocommerce' ); ?></button><p class="promoguard-affiliate__hint"><?php esc_html_e( 'Never enter a PIN, password, card number, or online banking credentials.', 'promoguard-for-woocommerce' ); ?></p></form></details></div>
			<?php endif; ?>
		</div></section>

		<section class="promoguard-affiliate__section" id="affiliate-history"><h3><?php esc_html_e( 'Commission history', 'promoguard-for-woocommerce' ); ?></h3>
			<?php
			$commissions = $dashboard['commissions']; if ( $commissions['items'] ) :
				?>
			<div class="promoguard-affiliate__table-wrap"><table><thead><tr><th><?php esc_html_e( 'Order', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Date', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Status', 'promoguard-for-woocommerce' ); ?></th></tr></thead><tbody>
				<?php
				foreach ( $commissions['items'] as $row ) :
					?>
			<tr><td data-label="<?php esc_attr_e( 'Order', 'promoguard-for-woocommerce' ); ?>">#<?php echo esc_html( $row['order_id'] ); ?></td><td data-label="<?php esc_attr_e( 'Date', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( get_date_from_gmt( $row['created_at_gmt'], get_option( 'date_format' ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Amount', 'promoguard-for-woocommerce' ); ?>"><?php echo wp_kses_post( wc_price( $row['current_amount'], array( 'currency' => $row['currency'] ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Status', 'promoguard-for-woocommerce' ); ?>"><span class="promoguard-affiliate__status promoguard-affiliate__status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></span></td></tr><?php endforeach; ?></tbody></table></div>
				<?php
else :
	?>
	<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No commissions have been recorded yet.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?>
			<h3><?php esc_html_e( 'Withdrawal history', 'promoguard-for-woocommerce' ); ?></h3>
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
				<p class="promoguard-affiliate__empty"><?php esc_html_e( 'No withdrawals have been requested.', 'promoguard-for-woocommerce' ); ?></p><?php endif; ?>
		</section><?php endif; ?>
	<?php endif; ?>
</div>
