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
			$style = plugin_dir_path( PROMOGUARD_PLUGIN_FILE ) . 'assets/build/affiliate-admin.css';
			// Version by file time too, so a reinstall of the same release still refreshes browser caches.
			wp_enqueue_style( 'promoguard-affiliate-admin', plugin_dir_url( PROMOGUARD_PLUGIN_FILE ) . 'assets/build/affiliate-admin.css', array(), PROMOGUARD_VERSION . '.' . (int) @filemtime( $style ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file only means no cache-busting suffix.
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
				case 'balance_action':
					$message = $this->balance_action();
					break;
				case 'view_payout_details':
					$this->require_capability( Capabilities::VIEW_BANK_DETAILS );
					$this->render_payout_details( self::post( 'uuid' ) );
					return;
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
			<p><?php esc_html_e( 'Set up your program, then manage affiliates, commissions, and withdrawal requests below. PromoGuard never sends money: you pay bank transfers yourself and record them here.', 'promoguard-for-woocommerce' ); ?></p>
			<?php $this->notice(); ?>
			<?php $this->render_settings( $settings ); ?>
			<?php $this->render_balances(); ?>
			<?php $this->render_affiliates( $queues['affiliates'] ); ?>
			<?php $this->render_commissions( $queues['commissions'] ); ?>
			<?php $this->render_withdrawals( $queues['withdrawals'] ); ?>
		</div>
		<?php
	}

	/** @param array<string, mixed> $settings Validated affiliate settings. */
	private function render_settings( array $settings ): void {
		$currency    = self::store_currency();
		$fixed_rates = $settings['commission']['fixed_rates'];
		$minimums    = $settings['withdrawals']['minimums'];
		$base_fixed  = (string) ( $fixed_rates[ $currency ] ?? '' );
		$base_bank   = (string) ( $minimums[ $currency ]['bank'] ?? Settings::DEFAULT_MINIMUMS['bank'] );
		unset( $fixed_rates[ $currency ], $minimums[ $currency ] );
		$other_fixed  = $this->map_lines( $fixed_rates );
		$other_mins   = $this->bank_minimum_lines( $minimums );
		$terms        = Settings::terms();
		$account_url  = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( (string) $settings['tracking']['account_slug'] ) : '';
		$status_names = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		?>
		<section class="pg-panel" aria-labelledby="pg-affiliate-settings"><h2 id="pg-affiliate-settings"><?php esc_html_e( 'Affiliate program', 'promoguard-for-woocommerce' ); ?></h2>
			<?php if ( $settings['enabled'] ) : ?>
				<p class="pg-status pg-status--on" role="status"><strong><?php esc_html_e( 'Your affiliate program is live.', 'promoguard-for-woocommerce' ); ?></strong>
				<?php
				if ( '' !== $account_url ) {
					/* translators: %s: link to the customer's affiliate area. */
					printf( ' ' . esc_html__( 'Customers join from %s.', 'promoguard-for-woocommerce' ), '<a href="' . esc_url( $account_url ) . '">' . esc_html__( 'My Account → Affiliate area', 'promoguard-for-woocommerce' ) . '</a>' );
				}
				?>
				</p>
			<?php else : ?>
				<p class="pg-status" role="status"><?php esc_html_e( 'Your affiliate program is off. The settings below are ready to use: review the commission and click Save to go live.', 'promoguard-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php $this->form_security( 'save_settings' ); ?>
				<p class="pg-toggle"><label><input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Turn on the affiliate program', 'promoguard-for-woocommerce' ); ?></label>
				<span class="pg-help"><?php esc_html_e( 'Any logged-in customer can join with one click from their account and start sharing their link.', 'promoguard-for-woocommerce' ); ?></span></p>

				<h3><?php esc_html_e( 'Commission', 'promoguard-for-woocommerce' ); ?></h3>
				<div class="pg-grid pg-commission">
					<p><label for="pg-commission-type"><?php esc_html_e( 'Affiliates earn', 'promoguard-for-woocommerce' ); ?></label><select id="pg-commission-type" name="commission_type"><option value="percent" <?php selected( $settings['commission']['type'], 'percent' ); ?>><?php esc_html_e( 'A percentage of each sale', 'promoguard-for-woocommerce' ); ?></option><option value="fixed" <?php selected( $settings['commission']['type'], 'fixed' ); ?>><?php esc_html_e( 'A fixed amount per item sold', 'promoguard-for-woocommerce' ); ?></option></select></p>
					<p class="pg-rate-percent"><label for="pg-percent"><?php esc_html_e( 'Percentage (%)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-percent" name="percent_rate" type="number" min="0" max="100" step="0.01" value="<?php echo esc_attr( $settings['commission']['percent_rate'] ); ?>"></p>
					<?php /* translators: %s: currency code. */ ?>
					<p class="pg-rate-fixed"><label for="pg-fixed-amount"><?php printf( esc_html__( 'Fixed amount per item sold (%s)', 'promoguard-for-woocommerce' ), esc_html( $currency ) ); ?></label><input id="pg-fixed-amount" name="fixed_amount" type="number" min="0" step="0.01" value="<?php echo esc_attr( $base_fixed ); ?>">
					<details class="pg-currencies" <?php echo '' !== $other_fixed ? 'open' : ''; ?>><summary><?php esc_html_e( 'Customers also pay in other currencies?', 'promoguard-for-woocommerce' ); ?></summary>
						<label for="pg-fixed"><?php esc_html_e( 'Fixed amount per item in each other currency', 'promoguard-for-woocommerce' ); ?></label>
						<textarea id="pg-fixed" name="fixed_rates" rows="2" placeholder="EUR=12.00"><?php echo esc_textarea( $other_fixed ); ?></textarea>
						<?php /* translators: %s: store currency code. */ ?>
						<span class="pg-help"><?php printf( esc_html__( 'One currency per line, like EUR=12.00. Amounts are never converted, so an order paid in a currency not listed here earns no fixed commission. Orders in %s use the amount above.', 'promoguard-for-woocommerce' ), esc_html( $currency ) ); ?></span>
					</details></p>
				</div>
				<p class="pg-help"><?php esc_html_e( 'Commission is worked out on the product total after discounts, without tax or shipping. You can set a different rate on any product in its Product data panel.', 'promoguard-for-woocommerce' ); ?></p>

				<h3><?php esc_html_e( 'How affiliates get paid', 'promoguard-for-woocommerce' ); ?></h3>
				<?php $wallet = 'wallet' === $settings['withdrawals']['payout_mode']; ?>
				<fieldset class="pg-modes">
					<legend class="screen-reader-text"><?php esc_html_e( 'How affiliates get paid', 'promoguard-for-woocommerce' ); ?></legend>
					<label class="pg-mode"><input type="radio" name="payout_mode" value="wallet" <?php checked( $wallet ); ?>> <strong><?php esc_html_e( 'Store credit wallet', 'promoguard-for-woocommerce' ); ?></strong>
					<span class="pg-help"><?php esc_html_e( 'Earnings go straight into the customer\'s store-credit wallet to spend in your shop. Affiliates see their wallet balance only; there is no withdraw button. You can still pay any of it by bank from Affiliate balances below.', 'promoguard-for-woocommerce' ); ?></span></label>
					<label class="pg-mode"><input type="radio" name="payout_mode" value="withdraw" <?php checked( ! $wallet ); ?>> <strong><?php esc_html_e( 'Bank withdrawals', 'promoguard-for-woocommerce' ); ?></strong>
					<span class="pg-help"><?php esc_html_e( 'Affiliates see a "Request payout" form. You send the bank transfer yourself, then click "Mark paid" and add the transfer reference. Bank details are stored encrypted.', 'promoguard-for-woocommerce' ); ?></span></label>
					<?php /* translators: %s: currency code. */ ?>
					<p class="pg-sub"><label for="pg-bank-minimum"><?php printf( esc_html__( 'Smallest payout an affiliate can request in bank mode (%s)', 'promoguard-for-woocommerce' ), esc_html( $currency ) ); ?></label><input id="pg-bank-minimum" name="bank_minimum" type="number" min="0.01" step="0.01" value="<?php echo esc_attr( $base_bank ); ?>">
					<details class="pg-currencies" <?php echo '' !== $other_mins ? 'open' : ''; ?>><summary><?php esc_html_e( 'Customers also pay in other currencies?', 'promoguard-for-woocommerce' ); ?></summary>
						<label for="pg-minimums"><?php esc_html_e( 'Smallest payout in each other currency', 'promoguard-for-woocommerce' ); ?></label>
						<textarea id="pg-minimums" name="minimums" rows="2" placeholder="EUR=50.00"><?php echo esc_textarea( $other_mins ); ?></textarea>
						<span class="pg-help"><?php esc_html_e( 'One currency per line, like EUR=50.00. Leave empty to use the standard minimum.', 'promoguard-for-woocommerce' ); ?></span>
					</details></p>
				</fieldset>

				<details class="pg-advanced"><summary><strong><?php esc_html_e( 'Affiliate terms', 'promoguard-for-woocommerce' ); ?></strong> <span class="pg-help"><?php esc_html_e( '— standard terms are already filled in. Edit them only if you want to.', 'promoguard-for-woocommerce' ); ?></span></summary>
					<p><textarea id="pg-terms" name="terms_content" rows="10" aria-label="<?php esc_attr_e( 'Affiliate terms', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_textarea( $terms ); ?></textarea><span class="pg-help"><?php esc_html_e( 'Leave empty to restore the standard terms.', 'promoguard-for-woocommerce' ); ?></span></p>
				</details>

				<details class="pg-advanced"><summary><strong><?php esc_html_e( 'Advanced settings', 'promoguard-for-woocommerce' ); ?></strong> <span class="pg-help"><?php esc_html_e( '— optional. The defaults work for most stores.', 'promoguard-for-woocommerce' ); ?></span></summary>
					<h4><?php esc_html_e( 'Joining', 'promoguard-for-woocommerce' ); ?></h4>
					<p><label><input type="checkbox" name="approval_required" value="1" <?php checked( $settings['program']['approval_required'] ); ?>> <?php esc_html_e( 'I want to approve each new affiliate myself', 'promoguard-for-woocommerce' ); ?></label>
					<label><input type="checkbox" name="application_url_enabled" value="1" <?php checked( $settings['program']['application_url_enabled'] ); ?>> <?php esc_html_e( 'Ask for a website or social profile when joining', 'promoguard-for-woocommerce' ); ?></label>
					<label><input type="checkbox" name="promotion_plan_enabled" value="1" <?php checked( $settings['program']['promotion_plan_enabled'] ); ?>> <?php esc_html_e( 'Ask how they plan to promote the store', 'promoguard-for-woocommerce' ); ?></label></p>

					<h4><?php esc_html_e( 'Tracking', 'promoguard-for-woocommerce' ); ?></h4>
					<div class="pg-grid">
						<p><label for="pg-cookie-days"><?php esc_html_e( 'Remember a referral for (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-cookie-days" name="cookie_days" type="number" min="1" max="365" value="<?php echo esc_attr( $settings['tracking']['cookie_days'] ); ?>"><span class="pg-help"><?php esc_html_e( 'How long after clicking a link a purchase still counts.', 'promoguard-for-woocommerce' ); ?></span></p>
						<p><label for="pg-attribution"><?php esc_html_e( 'If a shopper clicks links from two affiliates', 'promoguard-for-woocommerce' ); ?></label><select id="pg-attribution" name="attribution"><option value="first" <?php selected( $settings['tracking']['attribution'], 'first' ); ?>><?php esc_html_e( 'The first affiliate gets the commission', 'promoguard-for-woocommerce' ); ?></option><option value="last" <?php selected( $settings['tracking']['attribution'], 'last' ); ?>><?php esc_html_e( 'The last affiliate gets the commission', 'promoguard-for-woocommerce' ); ?></option></select></p>
						<p><label for="pg-purchase-policy"><?php esc_html_e( 'Pay commission on', 'promoguard-for-woocommerce' ); ?></label><select id="pg-purchase-policy" name="purchase_policy"><option value="multiple" <?php selected( $settings['tracking']['purchase_policy'], 'multiple' ); ?>><?php esc_html_e( 'Every purchase by a referred customer', 'promoguard-for-woocommerce' ); ?></option><option value="once" <?php selected( $settings['tracking']['purchase_policy'], 'once' ); ?>><?php esc_html_e( 'Only their first purchase', 'promoguard-for-woocommerce' ); ?></option></select></p>
						<p><label for="pg-referral-parameter"><?php esc_html_e( 'Referral link word', 'promoguard-for-woocommerce' ); ?></label><input id="pg-referral-parameter" name="referral_parameter" type="text" maxlength="40" value="<?php echo esc_attr( $settings['tracking']['parameter'] ); ?>">
						<?php /* translators: 1: example referral URL. */ ?>
						<span class="pg-help"><?php printf( esc_html__( 'Appears in links like %s. Changing it breaks links affiliates have already shared.', 'promoguard-for-woocommerce' ), '<code>' . esc_html( home_url( '/?' . $settings['tracking']['parameter'] . '=abc123' ) ) . '</code>' ); ?></span></p>
						<p><label for="pg-account-slug"><?php esc_html_e( 'Affiliate area page address', 'promoguard-for-woocommerce' ); ?></label><input id="pg-account-slug" name="account_slug" type="text" maxlength="40" value="<?php echo esc_attr( $settings['tracking']['account_slug'] ); ?>"><span class="pg-help"><?php esc_html_e( 'The last part of the My Account page address, for example /my-account/affiliate-area/.', 'promoguard-for-woocommerce' ); ?></span></p>
					</div>

					<h4><?php esc_html_e( 'When earnings can be withdrawn', 'promoguard-for-woocommerce' ); ?></h4>
					<div class="pg-grid">
						<p><label for="pg-release-mode"><?php esc_html_e( 'Release earnings', 'promoguard-for-woocommerce' ); ?></label><select id="pg-release-mode" name="release_mode"><option value="delay" <?php selected( $settings['commission']['release_mode'], 'delay' ); ?>><?php esc_html_e( 'Automatically, after a waiting period', 'promoguard-for-woocommerce' ); ?></option><option value="manual" <?php selected( $settings['commission']['release_mode'], 'manual' ); ?>><?php esc_html_e( 'Only when I confirm each commission', 'promoguard-for-woocommerce' ); ?></option></select>
						<label for="pg-release-days"><?php esc_html_e( 'Waiting period after order completes (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-release-days" name="release_days" type="number" min="0" max="365" value="<?php echo esc_attr( $settings['commission']['release_days'] ); ?>"><span class="pg-help"><?php esc_html_e( 'Gives time for returns and refunds before money can be withdrawn.', 'promoguard-for-woocommerce' ); ?></span></p>
						<fieldset><legend><strong><?php esc_html_e( 'Record a pending commission when an order is', 'promoguard-for-woocommerce' ); ?></strong></legend>
						<?php
						foreach ( $status_names as $key => $label ) :
							$slug = str_starts_with( (string) $key, 'wc-' ) ? substr( (string) $key, 3 ) : (string) $key;
							if ( in_array( $slug, array( 'cancelled', 'failed', 'refunded', 'checkout-draft' ), true ) ) {
								continue;
							}
							?>
							<label class="pg-inline"><input type="checkbox" name="statuses[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $settings['commission']['qualifying_statuses'], true ) ); ?>> <?php echo esc_html( (string) $label ); ?></label>
						<?php endforeach; ?>
						</fieldset>
					</div>

					<h4><?php esc_html_e( 'Privacy', 'promoguard-for-woocommerce' ); ?></h4>
					<div class="pg-grid">
						<p><label for="pg-click-retention"><?php esc_html_e( 'Keep daily click history for (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-click-retention" name="click_retention_days" type="number" min="30" max="3650" value="<?php echo esc_attr( $settings['privacy']['click_retention_days'] ); ?>"></p>
						<p><label for="pg-bank-retention"><?php esc_html_e( 'Clear the bank copy kept on each finished payout after (days)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-bank-retention" name="bank_snapshot_days" type="number" min="30" max="3650" value="<?php echo esc_attr( $settings['privacy']['bank_snapshot_days'] ); ?>"><span class="pg-help"><?php esc_html_e( 'Each payout keeps a copy of the bank details it was sent to. This clears that old copy. The details an affiliate has saved are never deleted, so they do not need to enter them again.', 'promoguard-for-woocommerce' ); ?></span></p>
					</div>

					<h4><?php esc_html_e( 'Appearance', 'promoguard-for-woocommerce' ); ?></h4>
					<div class="pg-grid">
						<p><label for="pg-primary-color"><?php esc_html_e( 'Main color', 'promoguard-for-woocommerce' ); ?></label><input id="pg-primary-color" name="primary_color" type="color" value="<?php echo esc_attr( $settings['appearance']['primary_color'] ); ?>"><label for="pg-accent-color"><?php esc_html_e( 'Accent color', 'promoguard-for-woocommerce' ); ?></label><input id="pg-accent-color" name="accent_color" type="color" value="<?php echo esc_attr( $settings['appearance']['accent_color'] ); ?>"></p>
						<?php
						if ( current_user_can( 'unfiltered_html' ) ) :
							?>
							<p><label for="pg-custom-css"><?php esc_html_e( 'Custom CSS', 'promoguard-for-woocommerce' ); ?></label><textarea id="pg-custom-css" name="custom_css" rows="4"><?php echo esc_textarea( $settings['appearance']['custom_css'] ); ?></textarea><span class="pg-help"><?php esc_html_e( 'External URLs, imports, JavaScript expressions, and style tags are rejected.', 'promoguard-for-woocommerce' ); ?></span></p><?php endif; ?>
					</div>

					<h4><?php esc_html_e( 'Emails to affiliates', 'promoguard-for-woocommerce' ); ?></h4>
					<p class="pg-help"><?php esc_html_e( 'Available placeholders: {affiliate_name}, {event}, {site_name}, {amount}, and {currency}.', 'promoguard-for-woocommerce' ); ?></p><div class="pg-grid">
				<?php
				foreach ( $settings['emails'] as $event => $email ) :
					?>
					<fieldset><legend><?php echo esc_html( ucwords( str_replace( '_', ' ', $event ) ) ); ?></legend><label><input type="checkbox" name="email_enabled[<?php echo esc_attr( $event ); ?>]" value="1" <?php checked( $email['enabled'] ); ?>> <?php esc_html_e( 'Enabled', 'promoguard-for-woocommerce' ); ?></label><label><?php esc_html_e( 'Subject', 'promoguard-for-woocommerce' ); ?><input class="large-text" name="email_subject[<?php echo esc_attr( $event ); ?>]" maxlength="180" value="<?php echo esc_attr( $email['subject'] ); ?>"></label><label><?php esc_html_e( 'Message', 'promoguard-for-woocommerce' ); ?><textarea name="email_body[<?php echo esc_attr( $event ); ?>]" rows="5" maxlength="5000"><?php echo esc_textarea( $email['body'] ); ?></textarea></label></fieldset><?php endforeach; ?></div>
				</details>
				<p><button class="button button-primary button-hero" type="submit"><?php esc_html_e( 'Save', 'promoguard-for-woocommerce' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	private static function store_currency(): string {
		$currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
		return 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : 'USD';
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
		<section class="pg-panel"><h2><?php esc_html_e( 'Commissions', 'promoguard-for-woocommerce' ); ?></h2><p class="pg-help"><?php esc_html_e( 'One line per order an affiliate referred: the order number (click to open it), what the affiliate earns from it, and where that money is now.', 'promoguard-for-woocommerce' ); ?></p><?php $this->table_start( array( __( 'Affiliate', 'promoguard-for-woocommerce' ), __( 'Order', 'promoguard-for-woocommerce' ), __( 'Affiliate earns', 'promoguard-for-woocommerce' ), __( 'Where it is now', 'promoguard-for-woocommerce' ), __( 'Actions', 'promoguard-for-woocommerce' ) ) ); ?>
		<?php
		foreach ( $rows as $row ) :
			?>
			<tr><td data-label="<?php esc_attr_e( 'Affiliate', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( '' !== (string) $row['display_name'] ? $row['display_name'] : '#' . $row['wp_user_id'] ); ?></td>
			<td data-label="<?php esc_attr_e( 'Order', 'promoguard-for-woocommerce' ); ?>"><a href="<?php echo esc_url( admin_url( 'post.php?post=' . absint( $row['order_id'] ) . '&action=edit' ) ); ?>"><?php /* translators: %d: order number. */ echo esc_html( sprintf( __( 'Order #%d', 'promoguard-for-woocommerce' ), (int) $row['order_id'] ) ); ?></a></td>
			<td data-label="<?php esc_attr_e( 'Affiliate earns', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( wp_strip_all_tags( wc_price( (float) $row['current_amount'], array( 'currency' => (string) $row['currency'] ) ) ) ); ?></td>
			<td data-label="<?php esc_attr_e( 'Where it is now', 'promoguard-for-woocommerce' ); ?>"><span class="pg-badge"><?php echo esc_html( $this->commission_state( $row ) ); ?></span></td>
			<td data-label="<?php esc_attr_e( 'Actions', 'promoguard-for-woocommerce' ); ?>">
			<?php
			if ( current_user_can( Capabilities::REVIEW_COMMISSIONS ) && 'pending' === $row['status'] && 'awaiting' === $row['review_status'] ) :
				?>
						<?php $this->review_form( 'review_commission', $row['uuid'], 'confirmed', __( 'Confirm', 'promoguard-for-woocommerce' ), false, (int) $row['version'] ); ?><?php $this->review_form( 'review_commission', $row['uuid'], 'rejected', __( 'Reject', 'promoguard-for-woocommerce' ), true, (int) $row['version'] ); ?><?php endif; ?></td></tr><?php endforeach; ?><?php $this->table_end( $rows ); ?></section>
		<?php
	}

	/**
	 * Say in plain words where a commission's money is.
	 *
	 * @param array<string, mixed> $row Commission row.
	 */
	private function commission_state( array $row ): string {
		$wallet = 'wallet' === Settings::current()['withdrawals']['payout_mode'];
		switch ( (string) $row['status'] ) {
			case 'available':
				return $wallet ? __( 'Added to their wallet', 'promoguard-for-woocommerce' ) : __( 'Ready for them to request', 'promoguard-for-woocommerce' );
			case 'rejected':
				return __( 'Rejected — not paid', 'promoguard-for-woocommerce' );
			case 'refunded':
				return __( 'Order refunded — not paid', 'promoguard-for-woocommerce' );
			case 'pending':
				if ( 'awaiting' === ( $row['review_status'] ?? '' ) ) {
					return __( 'Waiting for you to confirm', 'promoguard-for-woocommerce' );
				}
				if ( ! empty( $row['release_at_gmt'] ) ) {
					/* translators: %s: date. */
					return sprintf( __( 'Waiting — released on %s', 'promoguard-for-woocommerce' ), get_date_from_gmt( (string) $row['release_at_gmt'], (string) get_option( 'date_format' ) ) );
				}
				return __( 'Waiting for the order to be completed', 'promoguard-for-woocommerce' );
		}
		return ucfirst( (string) $row['status'] );
	}

	/** @param array<int, mixed> $rows Pending withdrawal rows. */
	private function render_withdrawals( array $rows ): void {
		?>
		<section class="pg-panel"><h2><?php esc_html_e( 'Withdrawals', 'promoguard-for-woocommerce' ); ?></h2><p class="pg-help"><?php esc_html_e( 'Approve first. For bank requests, send the transfer externally and only then record it as complete with the bank reference.', 'promoguard-for-woocommerce' ); ?></p><?php $this->table_start( array( __( 'Affiliate', 'promoguard-for-woocommerce' ), __( 'Paid to', 'promoguard-for-woocommerce' ), __( 'Amount requested', 'promoguard-for-woocommerce' ), __( 'Status', 'promoguard-for-woocommerce' ), __( 'Actions', 'promoguard-for-woocommerce' ) ) ); ?>
		<?php
		foreach ( $rows as $row ) :
			?>
			<tr><td data-label="<?php esc_attr_e( 'Affiliate', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( '' !== (string) $row['display_name'] ? $row['display_name'] : '#' . $row['wp_user_id'] ); ?></td><td data-label="<?php esc_attr_e( 'Paid to', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( 'bank' === $row['method'] ? trim( $row['bank_label'] . ' ••••' . $row['bank_last_four'] ) : 'Store credit' ); ?></td><td data-label="<?php esc_attr_e( 'Amount requested', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( wp_strip_all_tags( wc_price( (float) $row['amount'], array( 'currency' => (string) $row['currency'] ) ) ) ); ?></td><td data-label="<?php esc_attr_e( 'Status', 'promoguard-for-woocommerce' ); ?>"><span class="pg-badge"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></span></td><td class="pg-actions" data-label="<?php esc_attr_e( 'Actions', 'promoguard-for-woocommerce' ); ?>"><?php $this->withdrawal_forms( $row ); ?></td></tr><?php endforeach; ?><?php $this->table_end( $rows ); ?></section>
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
		$current                                       = Settings::current();
		$old_slug                                      = $current['tracking']['account_slug'];
		$current['enabled']                            = '1' === self::post( 'enabled' );
		$current['program']['approval_required']       = '1' === self::post( 'approval_required' );
		$current['program']['application_url_enabled'] = '1' === self::post( 'application_url_enabled' );
		$current['program']['promotion_plan_enabled']  = '1' === self::post( 'promotion_plan_enabled' );
		$terms                                  = self::post( 'terms_content' );
		$is_default                             = in_array( trim( $terms ), array( trim( Settings::default_terms( 'wallet' ) ), trim( Settings::default_terms( 'withdraw' ) ) ), true );
		$current['program']['terms_content']    = $is_default ? '' : $terms;
		$current['tracking']['cookie_days']     = absint( self::post( 'cookie_days' ) );
		$current['tracking']['attribution']     = self::post( 'attribution', true );
		$current['tracking']['purchase_policy'] = self::post( 'purchase_policy', true );
		$current['tracking']['parameter']       = self::post( 'referral_parameter', true );
		$current['tracking']['account_slug']    = self::post( 'account_slug', true );
		$current['commission']['type']          = self::post( 'commission_type', true );
		$current['commission']['percent_rate']  = self::post( 'percent_rate' );
		$currency                               = self::store_currency();
		$fixed_rates                            = $this->parse_map_lines( self::post( 'fixed_rates' ) );
		$fixed_amount                           = trim( self::post( 'fixed_amount' ) );
		if ( '' !== $fixed_amount ) {
			$fixed_rates[ $currency ] = $fixed_amount;
		}
		$current['commission']['fixed_rates']         = $fixed_rates;
		$current['commission']['qualifying_statuses'] = array_values( array_filter( array_map( static fn ( $status ): string => is_scalar( $status ) ? sanitize_key( (string) $status ) : '', self::post_array( 'statuses' ) ) ) );
		$current['commission']['release_mode']        = self::post( 'release_mode', true );
		$current['commission']['release_days']        = absint( self::post( 'release_days' ) );
		$current['withdrawals']['payout_mode']        = 'withdraw' === self::post( 'payout_mode', true ) ? 'withdraw' : 'wallet';
		// Bank-withdrawal mode offers affiliates bank transfer only; store credit is the wallet mode.
		$current['withdrawals']['bank_enabled']         = true;
		$current['withdrawals']['store_credit_enabled'] = false;
		$minimums                                       = $this->parse_bank_minimum_lines( self::post( 'minimums' ), (array) $current['withdrawals']['minimums'], $currency );
		$minimum                                        = trim( self::post( 'bank_minimum' ) );
		if ( '' !== $minimum ) {
			$minimums[ $currency ]['bank'] = $minimum;
		}
		$current['withdrawals']['minimums']         = $minimums;
		$current['privacy']['click_retention_days'] = absint( self::post( 'click_retention_days' ) );
		$current['privacy']['bank_snapshot_days']   = absint( self::post( 'bank_snapshot_days' ) );
		$current['appearance']['primary_color']     = self::post( 'primary_color' );
		$current['appearance']['accent_color']      = self::post( 'accent_color' );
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
		// Switching to (or saving) wallet mode moves any earnings still waiting as cash into wallets.
		if ( $saved['enabled'] && 'wallet' === $saved['withdrawals']['payout_mode'] ) {
			WithdrawalService::from_wordpress()->sweep_all_to_wallet();
		}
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

	/** Staff-only balances and private money tools. Affiliates never see this. */
	private function render_balances(): void {
		$currency = self::store_currency();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search filter.
		$search   = isset( $_GET['pg_affiliate_search'] ) && is_scalar( $_GET['pg_affiliate_search'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['pg_affiliate_search'] ) ) : '';
		$rows     = AffiliateAdminRepository::from_wordpress()->balances( $currency, $search );
		$can_move = current_user_can( Capabilities::MANAGE_WITHDRAWALS );
		$can_bank = current_user_can( Capabilities::SETTLE_BANK_WITHDRAWALS );
		$can_view = current_user_can( Capabilities::VIEW_BANK_DETAILS );
		$money    = static fn ( string $amount, string $code ): string => wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $code ) ) );
		?>
		<section class="pg-panel" aria-labelledby="pg-affiliate-balances"><h2 id="pg-affiliate-balances"><?php esc_html_e( 'Affiliate balances', 'promoguard-for-woocommerce' ); ?></h2>
			<p class="pg-help"><?php esc_html_e( 'Only staff see this. Affiliates only see their wallet. Use these tools to pay someone by bank, or to move money between their wallet and what you owe them in cash.', 'promoguard-for-woocommerce' ); ?></p>
			<form method="get" class="pg-search"><input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>"><label class="screen-reader-text" for="pg-affiliate-search"><?php esc_html_e( 'Search affiliates', 'promoguard-for-woocommerce' ); ?></label><input id="pg-affiliate-search" type="search" name="pg_affiliate_search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Name or email', 'promoguard-for-woocommerce' ); ?>"> <button class="button" type="submit"><?php esc_html_e( 'Search', 'promoguard-for-woocommerce' ); ?></button></form>
			<?php if ( ! $rows ) : ?>
				<p class="pg-empty"><?php esc_html_e( 'No active affiliates yet.', 'promoguard-for-woocommerce' ); ?></p>
			<?php else : ?>
			<table class="wp-list-table widefat striped"><thead><tr>
				<th><?php esc_html_e( 'Affiliate', 'promoguard-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Waiting', 'promoguard-for-woocommerce' ); ?><br><span class="pg-help"><?php esc_html_e( 'Orders not settled yet. Cannot be spent or paid.', 'promoguard-for-woocommerce' ); ?></span></th>
				<th><?php esc_html_e( 'Store credit', 'promoguard-for-woocommerce' ); ?><br><span class="pg-help"><?php esc_html_e( 'In their wallet. They can spend it in your shop now.', 'promoguard-for-woocommerce' ); ?></span></th>
				<th><?php esc_html_e( 'Cash you owe', 'promoguard-for-woocommerce' ); ?><br><span class="pg-help"><?php esc_html_e( 'Not store credit. You pay this by bank.', 'promoguard-for-woocommerce' ); ?></span></th>
				<th><?php esc_html_e( 'Already paid by bank', 'promoguard-for-woocommerce' ); ?><br><span class="pg-help"><?php esc_html_e( 'Total you have sent them so far.', 'promoguard-for-woocommerce' ); ?></span></th>
				<th><?php esc_html_e( 'Actions', 'promoguard-for-woocommerce' ); ?></th>
			</tr></thead><tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $code = (string) $row['currency']; ?>
				<tr>
					<td data-label="<?php esc_attr_e( 'Affiliate', 'promoguard-for-woocommerce' ); ?>"><strong><?php echo esc_html( (string) ( $row['display_name'] ?? '' ) ); ?></strong><br><span class="pg-help"><?php echo esc_html( (string) ( $row['user_email'] ?? '' ) ); ?></span>
						<?php if ( 'suspended' === $row['status'] ) : ?>
							<br><span class="pg-badge"><?php esc_html_e( 'Suspended', 'promoguard-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</td>
					<td data-label="<?php esc_attr_e( 'Waiting (not settled yet)', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $money( (string) $row['pending_amount'], $code ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Store credit in their wallet', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $money( (string) $row['wallet_amount'], $code ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Cash you owe (pay by bank)', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $money( (string) $row['available_amount'], $code ) ); ?>
						<?php if ( (float) $row['reserved_amount'] > 0 ) : ?>
							<?php /* translators: %s: amount reserved for an open payout request. */ ?>
							<br><span class="pg-help"><?php echo esc_html( sprintf( __( '+ %s in an open payout request', 'promoguard-for-woocommerce' ), $money( (string) $row['reserved_amount'], $code ) ) ); ?></span>
						<?php endif; ?>
					</td>
					<td data-label="<?php esc_attr_e( 'Already paid by bank', 'promoguard-for-woocommerce' ); ?>"><?php echo esc_html( $money( (string) $row['settled_bank_amount'], $code ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'Actions', 'promoguard-for-woocommerce' ); ?>">
						<?php if ( $can_view && $row['has_payout_details'] ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pg-inline-form"><?php $this->form_security( 'view_payout_details' ); ?><input type="hidden" name="uuid" value="<?php echo esc_attr( (string) $row['uuid'] ); ?>"><button class="button-link" type="submit"><?php esc_html_e( 'View payout details', 'promoguard-for-woocommerce' ); ?></button></form>
						<?php elseif ( ! $row['has_payout_details'] ) : ?>
							<span class="pg-help"><?php esc_html_e( 'No payout details added yet.', 'promoguard-for-woocommerce' ); ?></span>
						<?php endif; ?>
						<?php if ( $can_move || $can_bank ) : ?>
						<details class="pg-money"><summary><?php esc_html_e( 'Move or pay money', 'promoguard-for-woocommerce' ); ?></summary>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php $this->form_security( 'balance_action' ); ?>
								<input type="hidden" name="uuid" value="<?php echo esc_attr( (string) $row['uuid'] ); ?>"><input type="hidden" name="currency" value="<?php echo esc_attr( $code ); ?>">
								<p><label for="pg-move-<?php echo esc_attr( (string) $row['uuid'] ); ?>"><?php esc_html_e( 'What do you want to do?', 'promoguard-for-woocommerce' ); ?></label>
								<select id="pg-move-<?php echo esc_attr( (string) $row['uuid'] ); ?>" name="move">
									<?php if ( $can_bank ) : ?>
									<option value="bank_from_wallet"><?php esc_html_e( 'I paid them by bank — take it from their store-credit wallet', 'promoguard-for-woocommerce' ); ?></option>
									<option value="bank_from_cash"><?php esc_html_e( 'I paid them by bank — take it from cash owed', 'promoguard-for-woocommerce' ); ?></option>
									<?php endif; ?>
									<?php if ( $can_move ) : ?>
									<option value="wallet_to_cash"><?php esc_html_e( 'Move store credit from their wallet to cash owed', 'promoguard-for-woocommerce' ); ?></option>
									<option value="cash_to_wallet"><?php esc_html_e( 'Move cash owed into their wallet as store credit', 'promoguard-for-woocommerce' ); ?></option>
									<?php endif; ?>
								</select></p>
								<?php /* translators: %s: currency code. */ ?>
								<p><label for="pg-amount-<?php echo esc_attr( (string) $row['uuid'] ); ?>"><?php printf( esc_html__( 'Amount (%s)', 'promoguard-for-woocommerce' ), esc_html( $code ) ); ?></label><input id="pg-amount-<?php echo esc_attr( (string) $row['uuid'] ); ?>" name="amount" type="number" min="0.01" step="0.01" required></p>
								<p><label for="pg-ref-<?php echo esc_attr( (string) $row['uuid'] ); ?>"><?php esc_html_e( 'Bank transfer reference (for bank payments)', 'promoguard-for-woocommerce' ); ?></label><input id="pg-ref-<?php echo esc_attr( (string) $row['uuid'] ); ?>" name="bank_reference" type="text" maxlength="120"></p>
								<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Save', 'promoguard-for-woocommerce' ); ?></button></p>
							</form>
						</details>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php endif; ?>
		</section>
		<?php
	}

	private function balance_action(): string {
		$service  = WithdrawalService::from_wordpress();
		$uuid     = self::post( 'uuid' );
		$currency = strtoupper( self::post( 'currency' ) );
		$amount   = self::post( 'amount' );
		$actor    = get_current_user_id();
		switch ( self::post( 'move', true ) ) {
			case 'bank_from_wallet':
			case 'bank_from_cash':
				$this->require_capability( Capabilities::SETTLE_BANK_WITHDRAWALS );
				$service->admin_record_bank_payment( $uuid, $currency, $amount, self::post( 'bank_reference' ), 'bank_from_wallet' === self::post( 'move', true ), $actor );
				return __( 'Bank payment recorded.', 'promoguard-for-woocommerce' );
			case 'wallet_to_cash':
				$this->require_capability( Capabilities::MANAGE_WITHDRAWALS );
				$service->admin_wallet_to_cash( $uuid, $currency, $amount, $actor );
				return __( 'Moved from the wallet to cash owed.', 'promoguard-for-woocommerce' );
			case 'cash_to_wallet':
				$this->require_capability( Capabilities::MANAGE_WITHDRAWALS );
				$service->admin_cash_to_wallet( $uuid, $currency, $amount, $actor );
				return __( 'Moved from cash owed into the wallet.', 'promoguard-for-woocommerce' );
		}
		throw new \RuntimeException( 'Choose what you want to do.' );
	}

	private function render_payout_details( string $affiliate_uuid ): void {
		$affiliate = AffiliateRepository::from_wordpress()->by_uuid( $affiliate_uuid );
		if ( ! $affiliate ) {
			throw new \RuntimeException( 'Affiliate not found.' ); }
		$data   = \PromoGuard\Affiliate\BankAccountRepository::from_wordpress()->decrypted( (int) $affiliate['id'] );
		$title  = __( 'Payout details', 'promoguard-for-woocommerce' );
		$html   = '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html__( 'Sensitive data. Use only to send this affiliate a payment and do not copy it into notes.', 'promoguard-for-woocommerce' ) . '</p><dl>';
		$labels = array(
			'beneficiary_name'   => __( 'Account holder name', 'promoguard-for-woocommerce' ),
			'bank_name'          => __( 'Bank', 'promoguard-for-woocommerce' ),
			'country'            => __( 'Country', 'promoguard-for-woocommerce' ),
			'account_identifier' => __( 'Account number or IBAN', 'promoguard-for-woocommerce' ),
			'routing_code'       => __( 'Sort code or routing number', 'promoguard-for-woocommerce' ),
			'swift_bic'          => __( 'SWIFT / BIC (international transfers)', 'promoguard-for-woocommerce' ),
			'note'               => __( 'Note from the affiliate', 'promoguard-for-woocommerce' ),
		);
		$html  .= '<dt><strong>' . esc_html__( 'Affiliate', 'promoguard-for-woocommerce' ) . '</strong></dt><dd>' . esc_html( (string) ( get_userdata( (int) $affiliate['wp_user_id'] )->display_name ?? '' ) ) . '</dd>';
		foreach ( $labels as $key => $label ) {
			$value = trim( (string) ( $data[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			$html .= '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . esc_html( $value ) . '</dd>'; }
		$html .= '</dl><p><a class="button" href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Return to affiliates', 'promoguard-for-woocommerce' ) . '</a></p>';
		wp_die( $html, esc_html( $title ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value is escaped above.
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
	private function bank_minimum_lines( array $minimums ): string {
		$lines = array();
		foreach ( $minimums as $currency => $methods ) {
			if ( isset( $methods['bank'] ) ) {
				$lines[] = $currency . '=' . $methods['bank'];
			}
		}
		return implode( "\n", $lines );
	}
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
	/**
	 * Read "EUR=50.00" lines as bank minimums for other currencies.
	 *
	 * The older "EUR,bank=50.00" form is still accepted. Minimums the form does
	 * not show (such as an old store-credit minimum) are kept as they were.
	 *
	 * @param array<string, array<string, string>> $stored Saved minimums.
	 * @return array<string, array<string, string>>
	 */
	private function parse_bank_minimum_lines( string $value, array $stored, string $store_currency ): array {
		$map = array();
		foreach ( $stored as $code => $methods ) {
			unset( $methods['bank'] );
			if ( $code === $store_currency || array() !== $methods ) {
				$map[ $code ] = $methods;
			}
		}
		if ( isset( $stored[ $store_currency ]['bank'] ) ) {
			$map[ $store_currency ]['bank'] = $stored[ $store_currency ]['bank'];
		}
		$lines = preg_split( '/\R/', $value );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 !== count( $parts ) || '' === $parts[0] ) {
				continue;
			}
			$identity = array_map( 'trim', explode( ',', $parts[0], 2 ) );
			$method   = isset( $identity[1] ) ? sanitize_key( $identity[1] ) : 'bank';
			if ( 'bank' === $method ) {
				$map[ strtoupper( $identity[0] ) ]['bank'] = $parts[1];
			}
		}
		return array_filter( $map );
	}
}
