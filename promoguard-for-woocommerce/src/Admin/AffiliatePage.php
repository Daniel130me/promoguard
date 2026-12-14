<?php
/**
 * Affiliate operations and configuration page.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Admin;

use PromoGuard\Affiliate\AffiliateAdminRepository;
use PromoGuard\Affiliate\AffiliateRepository;
use PromoGuard\Affiliate\CommissionService;
use PromoGuard\Affiliate\Settings;
use PromoGuard\Affiliate\WithdrawalService;
use PromoGuard\Support\Capabilities;
use Throwable;

/** Provides a progressively usable, server-rendered affiliate workspace. */
final class AffiliatePage {
	private const SLUG = 'promoguard-affiliates';
	/** @var string|null WordPress hook suffix for conditional asset loading. */
	private ?string $hook_suffix = null;

	public static function register(): void {
		$page = new self();
		add_action( 'admin_menu', array( $page, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $page, 'enqueue_assets' ) );
		add_action( 'admin_post_promoguard_affiliate_action', array( $page, 'handle' ) );
	}

	public function menu(): void {
		$hook              = add_submenu_page( 'promoguard-campaigns', __( 'PromoGuard Affiliates', 'promoguard-for-woocommerce' ), __( 'Affiliates', 'promoguard-for-woocommerce' ), Capabilities::MANAGE_AFFILIATES, self::SLUG, array( $this, 'render' ) );
		$this->hook_suffix = is_string( $hook ) ? $hook : null;
	}

	/** Load affiliate administration styles only on this submenu. */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( null !== $this->hook_suffix && $this->hook_suffix === $hook_suffix ) {
			wp_enqueue_style( 'promoguard-affiliate-admin', plugin_dir_url( PROMOGUARD_PLUGIN_FILE ) . 'assets/build/affiliate-admin.css', array(), PROMOGUARD_VERSION );
		}
	}

	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_AFFILIATES ) ) {
			wp_die( esc_html__( 'You are not allowed to manage affiliates.', 'promoguard-for-woocommerce' ) );
		}
		check_admin_referer( 'promoguard_affiliate_admin' );
		$operation = self::post( 'operation', true );
		$message   = '';

		try {
			switch ( $operation ) {
				case 'save_settings':
					$this->save_settings();
					$message = __( 'Affiliate settings saved.', 'promoguard-for-woocommerce' );
					break;
				case 'review_affiliate':
					AffiliateRepository::from_wordpress()->review( self::post( 'uuid' ), self::post( 'decision', true ), self::post( 'reason' ), get_current_user_id() );
					$message = __( 'Affiliate application updated.', 'promoguard-for-woocommerce' );
					break;
				case 'affiliate_status':
					AffiliateRepository::from_wordpress()->set_suspended( self::post( 'uuid' ), 'suspend' === self::post( 'decision', true ), self::post( 'reason' ), get_current_user_id() );
					$message = __( 'Affiliate status updated.', 'promoguard-for-woocommerce' );
					break;
				case 'review_commission':
					$this->require_capability( Capabilities::REVIEW_COMMISSIONS );
					CommissionService::from_wordpress()->review( self::post( 'uuid' ), self::post( 'decision', true ), absint( self::post( 'version' ) ), self::post( 'reason' ), get_current_user_id() );
					$message = __( 'Commission review saved.', 'promoguard-for-woocommerce' );
					break;
				case 'withdrawal':
					$this->require_capability( Capabilities::MANAGE_WITHDRAWALS );
					$this->withdrawal_action();
					$message = __( 'Withdrawal updated.', 'promoguard-for-woocommerce' );
					break;
				case 'view_bank':
					$this->require_capability( Capabilities::VIEW_BANK_DETAILS );
					$this->render_bank_destination( self::post( 'uuid' ) );
					return;
				default:
					throw new \RuntimeException( 'Unsupported affiliate operation.' );
			}
		} catch ( Throwable $exception ) {
			$this->redirect( '', $exception->getMessage() );
		}

		$this->redirect( $message, '' );
	}

	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_AFFILIATES ) ) {
			wp_die( esc_html__( 'You are not allowed to manage affiliates.', 'promoguard-for-woocommerce' ) );
		}
		$settings = Settings::current();
		$queues   = AffiliateAdminRepository::from_wordpress()->queues();
		?>
		<div class="wrap promoguard-affiliates">
			<h1><?php esc_html_e( 'Affiliates', 'promoguard-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'Review applications, commissions, and manual withdrawals. Bank transfers are recorded here but sent outside PromoGuard.', 'promoguard-for-woocommerce' ); ?></p>
			<?php $this->notice(); ?>
			<?php $this->render_settings( $settings ); ?>
			<?php $this->render_affiliates( $queues['affiliates'] ); ?>
			<?php $this->render_commissions( $queues['commissions'] ); ?>
			<?php $this->render_withdrawals( $queues['withdrawals'] ); ?>
		</div>
		<?php
	}

	/** @param array<string, mixed> $settings Validated affiliate settings. */
	private function render_settings( array $settings ): void {
		$fixed    = $this->map_lines( $settings['commission']['fixed_rates'] );
		$minimums = $this->minimum_lines( $settings['withdrawals']['minimums'] );
		?>
		<section class="pg-panel" aria-labelledby="pg-affiliate-settings"><h2 id="pg-affiliate-settings"><?php esc_html_e( 'Program setup', 'promoguard-for-woocommerce' ); ?></h2>
			<p class="pg-help"><?php esc_html_e( 'The program remains unavailable until setup is marked complete and enabled. Changing rules affects new checkouts only.', 'promoguard-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php $this->form_security( 'save_settings' ); ?>
				<div class="pg-grid">
					<p><label><input type="checkbox" name="setup_complete" value="1" <?php checked( $settings['setup_complete'] ); ?>> <?php esc_html_e( 'Setup is complete', 'promoguard-for-woocommerce' ); ?></label><label><input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Enable affiliate program', 'promoguard-for-woocommerce' ); ?></label><label><input type="checkbox" name="approval_required" value="1" <?php checked( $settings['program']['approval_required'] ); ?>> <?php esc_html_e( 'Require application approval', 'promoguard-for-woocommerce' ); ?></label></p>
					<p><label for="pg-commission-type"><?php esc_html_e( 'Commission type', 'promoguard-for-woocommerce' ); ?></label><select id="pg-commission-type" name="commission_type"><option value="percent" <?php selected( $settings['commission']['type'], 'percent' ); ?>><?php esc_html_e( 'Percentage', 'promoguard-for-woocommerce' ); ?></option><option value="fixed" <?php selected( $settings['commission']['type'], 'fixed' ); ?>><?php esc_html_e( 'Fixed per item', 'promoguard-for-woocommerce' ); ?></option></select><br><label for="pg-percent"><?php esc_html_e( 'Percentage rate', 'promoguard-for-woocommerce' ); ?></label><input id="pg-percent" name="percent_rate" type="text" inputmode="decimal" value="<?php echo esc_attr( $settings['commission']['percent_rate'] ); ?>"></p>
					<p><label for="pg-fixed"><?php esc_html_e( 'Fixed rates', 'promoguard-for-woocommerce' ); ?></label><textarea id="pg-fixed" name="fixed_rates" rows="4" placeholder="USD=5.00"><?php echo esc_textarea( $fixed ); ?></textarea><span class="pg-help"><?php esc_html_e( 'One ISO currency and amount per line.', 'promoguard-for-woocommerce' ); ?></span></p>
					<p><label for="pg-minimums"><?php esc_html_e( 'Withdrawal minimums', 'promoguard-for-woocommerce' ); ?></label><textarea id="pg-minimums" name="minimums" rows="4" placeholder="USD,bank=50.00&#10;USD,store_credit=10.00"><?php echo esc_textarea( $minimums ); ?></textarea><span class="pg-help"><?php esc_html_e( 'Use CURRENCY,METHOD=AMOUNT. Methods: bank or store_credit.', 'promoguard-for-woocommerce' ); ?></span></p>
					<p><label for="pg-statuses"><?php esc_html_e( 'Qualifying order statuses', 'promoguard-for-woocommerce' ); ?></label><input id="pg-statuses" class="regular-text" name="statuses" value="<?php echo esc_attr( implode( ',', $settings['commission']['qualifying_statuses'] ) ); ?>"><span class="pg-help"><?php esc_html_e( 'Comma-separated WooCommerce status slugs.', 'promoguard-for-woocommerce' ); ?></span><br><label for="pg-release-mode"><?php esc_html_e( 'Release mode', 'promoguard-for-woocommerce' ); ?></label><select id="pg-release-mode" name="release_mode"><option value="delay" <?php selected( $settings['commission']['release_mode'], 'delay' ); ?>><?php esc_html_e( 'Automatic after delay', 'promoguard-for-woocommerce' ); ?></option><option value="manual" <?php selected( $settings['commission']['release_mode'], 'manual' ); ?>><?php esc_html_e( 'Manual review', 'promoguard-for-woocommerce' ); ?></option></select> <input name="release_days" type="number" min="0" max="365" value="<?php echo esc_attr( $settings['commission']['release_days'] ); ?>"> <?php esc_html_e( 'days', 'promoguard-for-woocommerce' ); ?></p>
					<p><label><input type="checkbox" name="bank_enabled" value="1" <?php checked( $settings['withdrawals']['bank_enabled'] ); ?>> <?php esc_html_e( 'Allow manual bank withdrawals', 'promoguard-for-woocommerce' ); ?></label><label><input type="checkbox" name="store_credit_enabled" value="1" <?php checked( $settings['withdrawals']['store_credit_enabled'] ); ?>> <?php esc_html_e( 'Allow store-credit conversion', 'promoguard-for-woocommerce' ); ?></label><label for="pg-cookie-days"><?php esc_html_e( 'Referral cookie days', 'promoguard-for-woocommerce' ); ?></label><input id="pg-cookie-days" name="cookie_days" type="number" min="1" max="365" value="<?php echo esc_attr( $settings['tracking']['cookie_days'] ); ?>"></p>
					<p><label for="pg-attribution"><?php esc_html_e( 'Attribution', 'promoguard-for-woocommerce' ); ?></label><select id="pg-attribution" name="attribution"><option value="first" <?php selected( $settings['tracking']['attribution'], 'first' ); ?>><?php esc_html_e( 'First valid referral', 'promoguard-for-woocommerce' ); ?></option><option value="last" <?php selected( $settings['tracking']['attribution'], 'last' ); ?>><?php esc_html_e( 'Last valid referral', 'promoguard-for-woocommerce' ); ?></option></select><label for="pg-purchase-policy"><?php esc_html_e( 'Customer purchase policy', 'promoguard-for-woocommerce' ); ?></label><select id="pg-purchase-policy" name="purchase_policy"><option value="multiple" <?php selected( $settings['tracking']['purchase_policy'], 'multiple' ); ?>><?php esc_html_e( 'Commission every qualifying purchase', 'promoguard-for-woocommerce' ); ?></option><option value="once" <?php selected( $settings['tracking']['purchase_policy'], 'once' ); ?>><?php esc_html_e( 'Commission first qualifying purchase only', 'promoguard-for-woocommerce' ); ?></option></select></p>
					<p><label for="pg-referral-parameter"><?php esc_html_e( 'Referral query parameter', 'promoguard-for-woocommerce' ); ?></label><input id="pg-referral-parameter" name="referral_parameter" type="text" maxlength="40" value="<?php echo esc_attr( $settings['tracking']['parameter'] ); ?>"><label for="pg-account-slug"><?php esc_html_e( 'My Account endpoint', 'promoguard-for-woocommerce' ); ?></label><input id="pg-account-slug" name="account_slug" type="text" maxlength="40" value="<?php echo esc_attr( $settings['tracking']['account_slug'] ); ?>"><span class="pg-help"><?php esc_html_e( 'Changing the endpoint updates rewrite rules when settings are saved.', 'promoguard-for-woocommerce' ); ?></span></p>
					<p><label><input type="checkbox" name="application_url_enabled" value="1" <?php checked( $settings['program']['application_url_enabled'] ); ?>> <?php esc_html_e( 'Ask applicants for a website or public profile', 'promoguard-for-woocommerce' ); ?></label><label><input type="checkbox" name="promotion_plan_enabled" value="1" <?php checked( $settings['program']['promotion_plan_enabled'] ); ?>> <?php esc_html_e( 'Ask applicants for a promotion plan', 'promoguard-for-woocommerce' ); ?></label></p>
					<p><label for="pg-click-retention"><?php esc_html_e( 'Daily click retention (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-click-retention" name="click_retention_days" type="number" min="30" max="3650" value="<?php echo esc_attr( $settings['privacy']['click_retention_days'] ); ?>"><label for="pg-bank-retention"><?php esc_html_e( 'Closed bank snapshot retention (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-bank-retention" name="bank_snapshot_days" type="number" min="30" max="3650" value="<?php echo esc_attr( $settings['privacy']['bank_snapshot_days'] ); ?>"></p>
					<p><label for="pg-terms"><?php esc_html_e( 'Affiliate terms', 'promoguard-for-woocommerce' ); ?></label><textarea id="pg-terms" name="terms_content" rows="8" required><?php echo esc_textarea( $settings['program']['terms_content'] ); ?></textarea></p>
					<p><label for="pg-primary-color"><?php esc_html_e( 'Affiliate area primary color', 'promoguard-for-woocommerce' ); ?></label><input id="pg-primary-color" name="primary_color" type="color" value="<?php echo esc_attr( $settings['appearance']['primary_color'] ); ?>"><label for="pg-accent-color"><?php esc_html_e( 'Affiliate area accent color', 'promoguard-for-woocommerce' ); ?></label><input id="pg-accent-color" name="accent_color" type="color" value="<?php echo esc_attr( $settings['appearance']['accent_color'] ); ?>"></p>
					<?php
					if ( current_user_can( 'unfiltered_html' ) ) :
						?>
						<p><label for="pg-custom-css"><?php esc_html_e( 'Affiliate area custom CSS', 'promoguard-for-woocommerce' ); ?></label><textarea id="pg-custom-css" name="custom_css" rows="5"><?php echo esc_textarea( $settings['appearance']['custom_css'] ); ?></textarea><span class="pg-help"><?php esc_html_e( 'External URLs, imports, JavaScript expressions, and style tags are rejected.', 'promoguard-for-woocommerce' ); ?></span></p><?php endif; ?>
				</div>
				<details><summary><strong><?php esc_html_e( 'Affiliate email templates', 'promoguard-for-woocommerce' ); ?></strong></summary><p class="pg-help"><?php esc_html_e( 'Available placeholders: {affiliate_name}, {event}, {site_name}, {amount}, and {currency}.', 'promoguard-for-woocommerce' ); ?></p><div class="pg-grid">
				<?php
				foreach ( $settings['emails'] as $event => $email ) :
					?>
					<fieldset><legend><?php echo esc_html( ucwords( str_replace( '_', ' ', $event ) ) ); ?></legend><label><input type="checkbox" name="email_enabled[<?php echo esc_attr( $event ); ?>]" value="1" <?php checked( $email['enabled'] ); ?>> <?php esc_html_e( 'Enabled', 'promoguard-for-woocommerce' ); ?></label><label><?php esc_html_e( 'Subject', 'promoguard-for-woocommerce' ); ?><input class="large-text" name="email_subject[<?php echo esc_attr( $event ); ?>]" maxlength="180" value="<?php echo esc_attr( $email['subject'] ); ?>"></label><label><?php esc_html_e( 'Message', 'promoguard-for-woocommerce' ); ?><textarea name="email_body[<?php echo esc_attr( $event ); ?>]" rows="5" maxlength="5000"><?php echo esc_textarea( $email['body'] ); ?></textarea></label></fieldset><?php endforeach; ?></div></details>
				<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Save affiliate settings', 'promoguard-for-woocommerce' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	/** @param array<int, mixed> $rows Pending affiliate rows. */
	private function render_affiliates( array $rows ): void {
		?>
		<section class="pg-panel"><h2><?php esc_html_e( 'Affiliate applications', 'promoguard-for-woocommerce' ); ?></h2><?php $this->table_start( array( 'Affiliate', 'Status', 'Application', 'Actions' ) ); ?>
		<?php
		foreach ( $rows as $row ) :
			?>
			<tr><td><strong><?php echo esc_html( '' !== (string) $row['display_name'] ? $row['display_name'] : '#' . $row['wp_user_id'] ); ?></strong><br><a href="mailto:<?php echo esc_attr( $row['user_email'] ); ?>"><?php echo esc_html( $row['user_email'] ); ?></a></td><td><span class="pg-badge"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></span></td><td><?php echo esc_html( '' !== (string) $row['website_url'] ? $row['website_url'] : __( 'Not provided', 'promoguard-for-woocommerce' ) ); ?><br><?php echo esc_html( wp_trim_words( (string) $row['promotion_plan'], 20 ) ); ?></td><td>
			<?php
			if ( in_array( $row['status'], array( 'pending', 'rejected' ), true ) ) :
				?>
						<?php $this->review_form( 'review_affiliate', $row['uuid'], 'approved', __( 'Approve', 'promoguard-for-woocommerce' ) ); ?><?php $this->review_form( 'review_affiliate', $row['uuid'], 'rejected', __( 'Reject', 'promoguard-for-woocommerce' ), true ); ?>
				<?php
elseif ( 'approved' === $row['status'] ) :
	?>
	<?php $this->review_form( 'affiliate_status', $row['uuid'], 'suspend', __( 'Suspend', 'promoguard-for-woocommerce' ), true ); ?>
	<?php
elseif ( 'suspended' === $row['status'] ) :
	?>
	<?php $this->review_form( 'affiliate_status', $row['uuid'], 'restore', __( 'Restore', 'promoguard-for-woocommerce' ) ); ?><?php endif; ?></td></tr><?php endforeach; ?><?php $this->table_end( $rows ); ?></section>
		<?php
	}

	/** @param array<int, mixed> $rows Pending commission rows. */
	private function render_commissions( array $rows ): void {
		?>
		<section class="pg-panel"><h2><?php esc_html_e( 'Commissions', 'promoguard-for-woocommerce' ); ?></h2><?php $this->table_start( array( 'Affiliate', 'Order', 'Amount', 'Status', 'Actions' ) ); ?>
		<?php
		foreach ( $rows as $row ) :
			?>
			<tr><td><?php echo esc_html( '' !== (string) $row['display_name'] ? $row['display_name'] : '#' . $row['wp_user_id'] ); ?></td><td><a href="<?php echo esc_url( admin_url( 'post.php?post=' . absint( $row['order_id'] ) . '&action=edit' ) ); ?>">#<?php echo esc_html( $row['order_id'] ); ?></a></td><td><?php echo esc_html( $row['currency'] . ' ' . $row['current_amount'] ); ?></td><td><span class="pg-badge"><?php echo esc_html( $row['status'] . ' / ' . $row['review_status'] ); ?></span></td><td>
			<?php
			if ( current_user_can( Capabilities::REVIEW_COMMISSIONS ) && 'pending' === $row['status'] && 'awaiting' === $row['review_status'] ) :
				?>
						<?php $this->review_form( 'review_commission', $row['uuid'], 'confirmed', __( 'Confirm', 'promoguard-for-woocommerce' ), false, (int) $row['version'] ); ?><?php $this->review_form( 'review_commission', $row['uuid'], 'rejected', __( 'Reject', 'promoguard-for-woocommerce' ), true, (int) $row['version'] ); ?><?php endif; ?></td></tr><?php endforeach; ?><?php $this->table_end( $rows ); ?></section>
		<?php
	}

	/** @param array<int, mixed> $rows Pending withdrawal rows. */
	private function render_withdrawals( array $rows ): void {
		?>
		<section class="pg-panel"><h2><?php esc_html_e( 'Withdrawals', 'promoguard-for-woocommerce' ); ?></h2><p class="pg-help"><?php esc_html_e( 'Approve first. For bank requests, send the transfer externally and only then record it as complete with the bank reference.', 'promoguard-for-woocommerce' ); ?></p><?php $this->table_start( array( 'Affiliate', 'Method', 'Amount', 'Status', 'Actions' ) ); ?>
		<?php
		foreach ( $rows as $row ) :
			?>
			<tr><td><?php echo esc_html( '' !== (string) $row['display_name'] ? $row['display_name'] : '#' . $row['wp_user_id'] ); ?></td><td><?php echo esc_html( 'bank' === $row['method'] ? trim( $row['bank_label'] . ' ••••' . $row['bank_last_four'] ) : 'Store credit' ); ?></td><td><?php echo esc_html( $row['currency'] . ' ' . $row['amount'] ); ?></td><td><span class="pg-badge"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></span></td><td class="pg-actions"><?php $this->withdrawal_forms( $row ); ?></td></tr><?php endforeach; ?><?php $this->table_end( $rows ); ?></section>
		<?php
	}

	/** @param array<string, mixed> $row Withdrawal row. */
	private function withdrawal_forms( array $row ): void {
		if ( ! current_user_can( Capabilities::MANAGE_WITHDRAWALS ) ) {
			return; }
		if ( 'requested' === $row['status'] ) {
			if ( 'store_credit' === $row['method'] || current_user_can( Capabilities::SETTLE_BANK_WITHDRAWALS ) ) {
				$this->withdrawal_form( $row, 'approve', __( 'Approve', 'promoguard-for-woocommerce' ) );
			}
			$this->withdrawal_form( $row, 'reject', __( 'Reject', 'promoguard-for-woocommerce' ), 'reason' ); }
		if ( 'bank' === $row['method'] && current_user_can( Capabilities::VIEW_BANK_DETAILS ) && in_array( $row['status'], array( 'requested', 'approved' ), true ) ) {
			$this->withdrawal_form( $row, 'view_bank', __( 'View bank details', 'promoguard-for-woocommerce' ) ); }
		if ( 'bank' === $row['method'] && 'approved' === $row['status'] && current_user_can( Capabilities::SETTLE_BANK_WITHDRAWALS ) ) {
			$this->withdrawal_form( $row, 'complete', __( 'Record transfer', 'promoguard-for-woocommerce' ), 'bank_reference' ); }
	}

	/** @param array<string, mixed> $row Withdrawal row. */
	private function withdrawal_form( array $row, string $decision, string $label, string $field = '' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php $this->form_security( 'view_bank' === $decision ? 'view_bank' : 'withdrawal' ); ?><input type="hidden" name="uuid" value="<?php echo esc_attr( $row['uuid'] ); ?>"><input type="hidden" name="version" value="<?php echo esc_attr( $row['version'] ); ?>"><input type="hidden" name="decision" value="<?php echo esc_attr( $decision ); ?>">
		<?php
		if ( $field ) :
			?>
			<input type="text" name="<?php echo esc_attr( $field ); ?>" required maxlength="191" placeholder="<?php echo esc_attr( 'reason' === $field ? __( 'Reason', 'promoguard-for-woocommerce' ) : __( 'Bank reference', 'promoguard-for-woocommerce' ) ); ?>"><?php endif; ?><button class="button" type="submit"><?php echo esc_html( $label ); ?></button></form>
		<?php
	}

	private function review_form( string $operation, string $uuid, string $decision, string $label, bool $reason = false, int $version = 0 ): void {
		?>
		<form class="pg-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php $this->form_security( $operation ); ?><input type="hidden" name="uuid" value="<?php echo esc_attr( $uuid ); ?>"><input type="hidden" name="decision" value="<?php echo esc_attr( $decision ); ?>">
		<?php
		if ( $version ) :
			?>
			<input type="hidden" name="version" value="<?php echo esc_attr( (string) $version ); ?>"><?php endif; ?>
			<?php
			if ( $reason ) :
				?>
			<input name="reason" type="text" maxlength="255" required placeholder="<?php esc_attr_e( 'Reason required', 'promoguard-for-woocommerce' ); ?>"><?php endif; ?><button class="button" type="submit"><?php echo esc_html( $label ); ?></button></form>
		<?php
	}

	private function save_settings(): void {
		$current                                        = Settings::current();
		$old_slug                                       = $current['tracking']['account_slug'];
		$current['setup_complete']                      = '1' === self::post( 'setup_complete' );
		$current['enabled']                             = '1' === self::post( 'enabled' );
		$current['program']['approval_required']        = '1' === self::post( 'approval_required' );
		$current['program']['application_url_enabled']  = '1' === self::post( 'application_url_enabled' );
		$current['program']['promotion_plan_enabled']   = '1' === self::post( 'promotion_plan_enabled' );
		$current['program']['terms_content']            = self::post( 'terms_content' );
		$current['tracking']['cookie_days']             = absint( self::post( 'cookie_days' ) );
		$current['tracking']['attribution']             = self::post( 'attribution', true );
		$current['tracking']['purchase_policy']         = self::post( 'purchase_policy', true );
		$current['tracking']['parameter']               = self::post( 'referral_parameter', true );
		$current['tracking']['account_slug']            = self::post( 'account_slug', true );
		$current['commission']['type']                  = self::post( 'commission_type', true );
		$current['commission']['percent_rate']          = self::post( 'percent_rate' );
		$current['commission']['fixed_rates']           = $this->parse_map_lines( self::post( 'fixed_rates' ) );
		$current['commission']['qualifying_statuses']   = array_filter( array_map( 'sanitize_key', explode( ',', self::post( 'statuses' ) ) ) );
		$current['commission']['release_mode']          = self::post( 'release_mode', true );
		$current['commission']['release_days']          = absint( self::post( 'release_days' ) );
		$current['withdrawals']['bank_enabled']         = '1' === self::post( 'bank_enabled' );
		$current['withdrawals']['store_credit_enabled'] = '1' === self::post( 'store_credit_enabled' );
		$current['withdrawals']['minimums']             = $this->parse_minimum_lines( self::post( 'minimums' ) );
		$current['privacy']['click_retention_days']     = absint( self::post( 'click_retention_days' ) );
		$current['privacy']['bank_snapshot_days']       = absint( self::post( 'bank_snapshot_days' ) );
		$current['appearance']['primary_color']         = self::post( 'primary_color' );
		$current['appearance']['accent_color']          = self::post( 'accent_color' );
		if ( current_user_can( 'unfiltered_html' ) ) {
			$current['appearance']['custom_css'] = self::post( 'custom_css' );
		}
		$email_enabled  = self::post_array( 'email_enabled' );
		$email_subjects = self::post_array( 'email_subject' );
		$email_bodies   = self::post_array( 'email_body' );
		foreach ( array_keys( $current['emails'] ) as $event ) {
			$current['emails'][ $event ]['enabled'] = isset( $email_enabled[ $event ] ) && '1' === (string) $email_enabled[ $event ];
			$current['emails'][ $event ]['subject'] = isset( $email_subjects[ $event ] ) && is_scalar( $email_subjects[ $event ] ) ? (string) $email_subjects[ $event ] : '';
			$current['emails'][ $event ]['body']    = isset( $email_bodies[ $event ] ) && is_scalar( $email_bodies[ $event ] ) ? (string) $email_bodies[ $event ] : '';
		}
		$saved = Settings::save( $current );
		if ( $old_slug !== $saved['tracking']['account_slug'] ) {
			flush_rewrite_rules( false ); }
	}

	private function withdrawal_action(): void {
		$service  = WithdrawalService::from_wordpress();
		$uuid     = self::post( 'uuid' );
		$version  = absint( self::post( 'version' ) );
		$decision = self::post( 'decision', true );
		if ( 'approve' === $decision ) {
			$withdrawal = $service->by_uuid( $uuid );
			if ( is_array( $withdrawal ) && 'bank' === $withdrawal['method'] ) {
				$this->require_capability( Capabilities::SETTLE_BANK_WITHDRAWALS );
			}
			$service->approve( $uuid, $version, get_current_user_id() );
			return; }
		if ( 'reject' === $decision ) {
			$service->reject( $uuid, $version, self::post( 'reason' ), get_current_user_id() );
			return; }
		if ( 'complete' === $decision ) {
			$this->require_capability( Capabilities::SETTLE_BANK_WITHDRAWALS );
			$service->complete_bank( $uuid, $version, self::post( 'bank_reference' ), get_current_user_id() );
			return; }
		throw new \RuntimeException( 'Unsupported withdrawal action.' );
	}

	private function render_bank_destination( string $uuid ): void {
		$data  = WithdrawalService::from_wordpress()->bank_destination( $uuid );
		$title = __( 'Bank transfer destination', 'promoguard-for-woocommerce' );
		$html  = '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html__( 'Sensitive data. Use only to complete this withdrawal and do not copy it into notes.', 'promoguard-for-woocommerce' ) . '</p><dl>';
		foreach ( array( 'country', 'bank_name', 'beneficiary_name', 'account_identifier', 'routing_code', 'swift_bic', 'note' ) as $key ) {
			$html .= '<dt><strong>' . esc_html( ucwords( str_replace( '_', ' ', $key ) ) ) . '</strong></dt><dd>' . esc_html( (string) ( $data[ $key ] ?? '' ) ) . '</dd>'; }
		$html .= '</dl><p><a class="button" href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Return to withdrawals', 'promoguard-for-woocommerce' ) . '</a></p>';
		wp_die( $html, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value is escaped above.
	}

	private function form_security( string $operation ): void {
		wp_nonce_field( 'promoguard_affiliate_admin' );
		?>
	<input type="hidden" name="action" value="promoguard_affiliate_action"><input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
		<?php
	}
	/** @param array<int, string> $columns Ordered column labels. */
	private function table_start( array $columns ): void {

		?>
	<table class="wp-list-table widefat striped"><thead><tr>
		<?php
		foreach ( $columns as $column ) :
			?>
	<th scope="col"><?php echo esc_html( $column ); ?></th><?php endforeach; ?></tr></thead><tbody>
		<?php
	}
	/** @param array<int, mixed> $rows Rendered source rows. */
	private function table_end( array $rows ): void {
		if ( array() === $rows ) {
			?>
	<tr><td colspan="5"><?php esc_html_e( 'No records yet.', 'promoguard-for-woocommerce' ); ?></td></tr><?php } ?></tbody></table>
		<?php
	}
	private function notice(): void {
		// These query arguments contain escaped post-redirect status text and do not mutate state.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$success = isset( $_GET['pg_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['pg_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['pg_error'] ) ? sanitize_text_field( wp_unslash( $_GET['pg_error'] ) ) : '';
		if ( $success ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $success ) . '</p></div>';
		} if ( $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>'; } }
	private function redirect( string $notice, string $error ): never {
		wp_safe_redirect(
			add_query_arg(
				array_filter(
					array(
						'pg_notice' => $notice,
						'pg_error'  => $error,
					)
				),
				$this->page_url()
			)
		);
		exit; }
	private function page_url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG ); }
	private function require_capability( string $capability ): void {
		if ( ! current_user_can( $capability ) ) {
			throw new \RuntimeException( 'You are not allowed to perform this affiliate action.' ); } }
	private static function post( string $key, bool $sanitize_key = false ): string {
		// handle() verifies the administrator nonce before dispatching any operation.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
		return $sanitize_key ? sanitize_key( $value ) : sanitize_textarea_field( $value ); }
	/** @return array<string, mixed> */
	private static function post_array( string $key ): array {
		// handle() verifies the administrator nonce before settings arrays are read.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array();
		return $value;
	}
	/** @param array<string, string> $map Currency amount map. */
	private function map_lines( array $map ): string {
		$lines = array();
		foreach ( $map as $key => $value ) {
			$lines[] = $key . '=' . $value;
		} return implode( "\n", $lines ); }
	/** @param array<string, mixed> $minimums Withdrawal minimum map. */
	private function minimum_lines( array $minimums ): string {
		$lines = array();
		foreach ( $minimums as $currency => $methods ) {
			foreach ( $methods as $method => $amount ) {
				$lines[] = $currency . ',' . $method . '=' . $amount;
			}
		} return implode( "\n", $lines ); }
	/** @return array<string, string> */
	private function parse_map_lines( string $value ): array {
		$map   = array();
		$lines = preg_split( '/\R/', $value );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[0] ) {
				$map[ strtoupper( $parts[0] ) ] = $parts[1];
			}
		} return $map; }
	/** @return array<string, array<string, string>> */
	private function parse_minimum_lines( string $value ): array {
		$map   = array();
		$lines = preg_split( '/\R/', $value );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$parts    = array_map( 'trim', explode( '=', $line, 2 ) );
			$identity = 2 === count( $parts ) ? array_map( 'trim', explode( ',', $parts[0], 2 ) ) : array();
			if ( 2 === count( $identity ) ) {
				$map[ strtoupper( $identity[0] ) ][ sanitize_key( $identity[1] ) ] = $parts[1];
			}
		} return $map; }
}
