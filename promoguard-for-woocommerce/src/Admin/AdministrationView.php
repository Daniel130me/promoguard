<?php
/**
 * Full administration workspace markup.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Admin;

use PromoGuard\Support\Capabilities;

/** Renders capability-aware navigation and report views around the campaign editor. */
final class AdministrationView {
	/** Render the administration navigation and report panels. */
	public static function render(): void {
		$can_view_reports     = current_user_can( Capabilities::VIEW_REPORTS );
		$can_manage_settings  = current_user_can( Capabilities::MANAGE_SETTINGS );
		$can_run_tools        = current_user_can( Capabilities::RUN_TOOLS );
		$can_manage_customers = current_user_can( Capabilities::MANAGE_CUSTOMER_PROMOTIONS );
		?>
		<nav class="promoguard-workspace__nav" aria-label="<?php esc_attr_e( 'PromoGuard sections', 'promoguard-for-woocommerce' ); ?>">
			<?php if ( $can_view_reports ) : ?>
				<button class="promoguard-workspace__nav-item" type="button" data-promoguard-view="analytics"><?php esc_html_e( 'Reports', 'promoguard-for-woocommerce' ); ?></button>
			<?php endif; ?>
			<button class="promoguard-workspace__nav-item" type="button" data-promoguard-view="campaigns"><?php esc_html_e( 'Campaigns', 'promoguard-for-woocommerce' ); ?></button>
			<?php if ( $can_view_reports ) : ?>
				<button class="promoguard-workspace__nav-item" type="button" data-promoguard-view="customers"><?php esc_html_e( 'Customers', 'promoguard-for-woocommerce' ); ?></button>
			<?php endif; ?>
			<?php if ( $can_manage_settings ) : ?>
				<button class="promoguard-workspace__nav-item" type="button" data-promoguard-view="settings"><?php esc_html_e( 'Settings', 'promoguard-for-woocommerce' ); ?></button>
			<?php endif; ?>
			<?php if ( $can_run_tools ) : ?>
				<button class="promoguard-workspace__nav-item" type="button" data-promoguard-view="tools"><?php esc_html_e( 'Tools', 'promoguard-for-woocommerce' ); ?></button>
			<?php endif; ?>
		</nav>
		<?php

		if ( $can_view_reports ) {
			AnalyticsView::render();
			self::render_customers( $can_manage_customers );
		}

		AdministrationToolsView::render( $can_manage_settings, $can_run_tools );
	}

	/**
	 * Render customer-level promotion analytics and audited controls.
	 *
	 * @param bool $can_manage Whether the current staff user may change customer promotions.
	 */
	private static function render_customers( bool $can_manage ): void {

		?>
		<section class="promoguard-workspace__view" id="promoguard-view-customers" data-promoguard-panel="customers" aria-labelledby="promoguard-customers-title" hidden>
			<div class="promoguard-admin__toolbar">
				<div>
					<h2 id="promoguard-customers-title"><?php esc_html_e( 'Customer promotions', 'promoguard-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Find a customer to review store credit, campaign coupons, usage, and staff actions.', 'promoguard-for-woocommerce' ); ?></p>
				</div>
			</div>
			<form class="promoguard-customer__search" id="promoguard-customer-search-form" role="search">
				<div class="promoguard-admin__field">
					<label for="promoguard-customer-search"><?php esc_html_e( 'Search customers', 'promoguard-for-woocommerce' ); ?></label>
					<input class="regular-text" id="promoguard-customer-search" name="search" type="search" maxlength="100" placeholder="<?php esc_attr_e( 'Name, email, username, or user ID', 'promoguard-for-woocommerce' ); ?>">
				</div>
				<button class="button button-primary" type="submit"><?php esc_html_e( 'Search', 'promoguard-for-woocommerce' ); ?></button>
				<button class="button" type="reset"><?php esc_html_e( 'Clear', 'promoguard-for-woocommerce' ); ?></button>
			</form>
			<p class="promoguard-workspace__status" id="promoguard-customer-status" role="status" aria-live="polite"><?php esc_html_e( 'Customers have not been loaded.', 'promoguard-for-woocommerce' ); ?></p>
			<div class="promoguard-admin__table-wrap">
				<table class="widefat striped" id="promoguard-customer-table" aria-busy="false">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Customer', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Store credit', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Campaign usage', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Spend reward', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Access', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'promoguard-for-woocommerce' ); ?></th>
					</tr></thead>
					<tbody id="promoguard-customer-rows"></tbody>
				</table>
			</div>
			<?php self::render_pagination( 'customer', __( 'Customer pages', 'promoguard-for-woocommerce' ) ); ?>

			<section class="promoguard-customer__detail" id="promoguard-customer-detail" aria-labelledby="promoguard-customer-detail-title" hidden>
				<div class="promoguard-admin__toolbar">
					<div>
						<h3 id="promoguard-customer-detail-title"></h3>
						<p id="promoguard-customer-detail-summary"></p>
					</div>
					<button class="button" id="promoguard-customer-detail-close" type="button"><?php esc_html_e( 'Close customer', 'promoguard-for-woocommerce' ); ?></button>
				</div>
				<div class="notice inline" id="promoguard-customer-notice" role="status" aria-live="polite" hidden></div>

				<?php
				if ( $can_manage ) :
					?>
					<div class="promoguard-customer__controls">
						<form class="promoguard-customer__card" id="promoguard-credit-adjustment-form">
							<h4><?php esc_html_e( 'Adjust store credit', 'promoguard-for-woocommerce' ); ?></h4>
							<p><?php esc_html_e( 'Creates a new audited ledger entry. Existing entries are never edited or deleted.', 'promoguard-for-woocommerce' ); ?></p>
							<div class="promoguard-admin__form-grid">
								<div class="promoguard-admin__field"><label for="promoguard-credit-action"><?php esc_html_e( 'Action', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-credit-action" name="action"><option value="grant"><?php esc_html_e( 'Add credit', 'promoguard-for-woocommerce' ); ?></option><option value="withdraw"><?php esc_html_e( 'Withdraw credit', 'promoguard-for-woocommerce' ); ?></option></select></div>
								<div class="promoguard-admin__field"><label for="promoguard-credit-amount"><?php esc_html_e( 'Amount', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-credit-amount" name="amount" type="text" inputmode="decimal" pattern="(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,8})?" required></div>
								<div class="promoguard-admin__field"><label for="promoguard-credit-currency"><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-credit-currency" name="currency" type="text" minlength="3" maxlength="3" value="<?php echo esc_attr( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ); ?>" required></div>
								<div class="promoguard-admin__field"><label for="promoguard-credit-reference"><?php esc_html_e( 'Reference or ticket', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-credit-reference" name="reference" type="text" maxlength="150" required></div>
								<div class="promoguard-admin__field promoguard-admin__field--wide"><label for="promoguard-credit-reason"><?php esc_html_e( 'Reason', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-credit-reason" name="reason" type="text" maxlength="255" required></div>
							</div>
							<button class="button button-primary" type="submit"><?php esc_html_e( 'Record adjustment', 'promoguard-for-woocommerce' ); ?></button>
						</form>
						<form class="promoguard-customer__card" id="promoguard-customer-controls-form">
							<h4><?php esc_html_e( 'Customer access', 'promoguard-for-woocommerce' ); ?></h4>
							<label class="promoguard-admin__checkbox"><input id="promoguard-control-credit" name="store_credit_blocked" type="checkbox"> <?php esc_html_e( 'Suspend store-credit redemption', 'promoguard-for-woocommerce' ); ?></label>
							<label class="promoguard-admin__checkbox"><input id="promoguard-control-campaigns" name="campaigns_blocked" type="checkbox"> <?php esc_html_e( 'Suspend PromoGuard campaign coupons', 'promoguard-for-woocommerce' ); ?></label>
							<div class="promoguard-admin__field"><label for="promoguard-control-reason"><?php esc_html_e( 'Reason', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-control-reason" name="reason" type="text" maxlength="255"></div>
							<button class="button" type="submit"><?php esc_html_e( 'Save access controls', 'promoguard-for-woocommerce' ); ?></button>
						</form>
						<form class="promoguard-customer__card" id="promoguard-spend-recovery-form">
							<h4><?php esc_html_e( 'Spend-reward recovery', 'promoguard-for-woocommerce' ); ?></h4>
							<p><?php esc_html_e( 'Recover available credit after a refunded reward, or waive the outstanding amount. Waivers and recoveries are permanent audit events.', 'promoguard-for-woocommerce' ); ?></p>
							<div class="promoguard-admin__field"><label for="promoguard-recovery-action"><?php esc_html_e( 'Action', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-recovery-action" name="action"><option value="recover"><?php esc_html_e( 'Recover available amount', 'promoguard-for-woocommerce' ); ?></option><option value="waive"><?php esc_html_e( 'Waive outstanding amount', 'promoguard-for-woocommerce' ); ?></option></select></div>
							<div class="promoguard-admin__field"><label for="promoguard-recovery-reason"><?php esc_html_e( 'Reason', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-recovery-reason" name="reason" type="text" maxlength="255" required></div>
							<button class="button" type="submit"><?php esc_html_e( 'Record recovery action', 'promoguard-for-woocommerce' ); ?></button>
						</form>
					</div>
				<?php endif; ?>

				<div class="promoguard-customer__facts" id="promoguard-customer-balances"></div>
				<div class="promoguard-customer__facts" id="promoguard-customer-spend-reward"></div>
				<p class="description"><?php esc_html_e( 'Coupon usage is shown here by customer. Coupon definitions remain native WooCommerce records: attach or detach them under Campaigns, and edit or delete the coupon itself under Marketing > Coupons.', 'promoguard-for-woocommerce' ); ?></p>
				<?php self::render_customer_detail_table( 'customer-usage', __( 'Campaign and coupon usage', 'promoguard-for-woocommerce' ), array( __( 'Campaign', 'promoguard-for-woocommerce' ), __( 'Coupon', 'promoguard-for-woocommerce' ), __( 'Order', 'promoguard-for-woocommerce' ), __( 'Status', 'promoguard-for-woocommerce' ), __( 'Discount', 'promoguard-for-woocommerce' ), __( 'Recorded', 'promoguard-for-woocommerce' ) ) ); ?>
				<?php self::render_customer_detail_table( 'customer-ledger', __( 'Store-credit ledger', 'promoguard-for-woocommerce' ), array( __( 'Type', 'promoguard-for-woocommerce' ), __( 'Amount', 'promoguard-for-woocommerce' ), __( 'Balance', 'promoguard-for-woocommerce' ), __( 'Reference', 'promoguard-for-woocommerce' ), __( 'Description', 'promoguard-for-woocommerce' ), __( 'Recorded', 'promoguard-for-woocommerce' ) ) ); ?>
				<?php self::render_customer_detail_table( 'customer-actions', __( 'Staff action log', 'promoguard-for-woocommerce' ), array( __( 'Action', 'promoguard-for-woocommerce' ), __( 'Staff user', 'promoguard-for-woocommerce' ), __( 'Subject', 'promoguard-for-woocommerce' ), __( 'Amount', 'promoguard-for-woocommerce' ), __( 'Reason', 'promoguard-for-woocommerce' ), __( 'Recorded', 'promoguard-for-woocommerce' ) ) ); ?>
			</section>
		</section>
		<?php
	}

	/**
	 * Render a shared customer detail table.
	 *
	 * @param string   $id      Stable table identifier.
	 * @param string   $title   Visible section title.
	 * @param string[] $columns Visible column labels.
	 */
	private static function render_customer_detail_table( string $id, string $title, array $columns ): void {

		?>
		<section class="promoguard-customer__history" aria-labelledby="promoguard-<?php echo esc_attr( $id ); ?>-title">
			<h4 id="promoguard-<?php echo esc_attr( $id ); ?>-title"><?php echo esc_html( $title ); ?></h4>
			<div class="promoguard-admin__table-wrap"><table class="widefat striped"><thead><tr>
				<?php
				foreach ( $columns as $column ) :
					?>
					<th scope="col"><?php echo esc_html( $column ); ?></th><?php endforeach; ?>
			</tr></thead><tbody id="promoguard-<?php echo esc_attr( $id ); ?>-rows"></tbody></table></div>
		</section>

		<?php
	}
	/** Render the lightweight operational dashboard. */
	public static function render_dashboard(): void {
		?>
		<section class="promoguard-workspace__view" id="promoguard-view-dashboard" data-promoguard-panel="dashboard" aria-labelledby="promoguard-dashboard-title" hidden>
			<div class="promoguard-admin__toolbar">
				<div>
					<h2 id="promoguard-dashboard-title"><?php esc_html_e( 'Operations dashboard', 'promoguard-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'A lightweight snapshot of campaign and usage lifecycle records.', 'promoguard-for-woocommerce' ); ?></p>
				</div>
				<button class="button" id="promoguard-dashboard-refresh" type="button"><?php esc_html_e( 'Refresh dashboard', 'promoguard-for-woocommerce' ); ?></button>
			</div>
			<p class="promoguard-workspace__status" id="promoguard-dashboard-status" role="status" aria-live="polite"><?php esc_html_e( 'Dashboard data has not been loaded.', 'promoguard-for-woocommerce' ); ?></p>
			<div class="promoguard-workspace__metrics" id="promoguard-dashboard-metrics" aria-busy="false">
				<?php
				foreach (
					array(
						'campaign-active'   => __( 'Active campaigns', 'promoguard-for-woocommerce' ),
						'campaign-draft'    => __( 'Draft campaigns', 'promoguard-for-woocommerce' ),
						'campaign-paused'   => __( 'Paused campaigns', 'promoguard-for-woocommerce' ),
						'campaign-archived' => __( 'Archived campaigns', 'promoguard-for-woocommerce' ),
						'usage-pending'     => __( 'Pending usages', 'promoguard-for-woocommerce' ),
						'usage-consumed'    => __( 'Consumed usages', 'promoguard-for-woocommerce' ),
						'usage-released'    => __( 'Released usages', 'promoguard-for-woocommerce' ),
						'usage-restored'    => __( 'Restored usages', 'promoguard-for-woocommerce' ),
					) as $key => $label
				) :
					?>
					<article class="promoguard-workspace__metric">
						<span><?php echo esc_html( $label ); ?></span>
						<strong class="promoguard-admin__number" data-promoguard-metric="<?php echo esc_attr( $key ); ?>">—</strong>
					</article>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	/** Render bounded usage history controls and table. */
	public static function render_usage_history(): void {
		?>
		<section class="promoguard-workspace__view" id="promoguard-view-usages" data-promoguard-panel="usages" aria-labelledby="promoguard-usages-title" hidden>
			<div class="promoguard-admin__toolbar">
				<div>
					<h2 id="promoguard-usages-title"><?php esc_html_e( 'Usage history', 'promoguard-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Review reservation, consumption, release, and restoration records.', 'promoguard-for-woocommerce' ); ?></p>
				</div>
			</div>
			<form class="promoguard-workspace__filters" id="promoguard-usage-filters">
				<div class="promoguard-admin__field">
					<label for="promoguard-usage-status"><?php esc_html_e( 'Usage status', 'promoguard-for-woocommerce' ); ?></label>
					<select id="promoguard-usage-status" name="status">
						<option value=""><?php esc_html_e( 'All statuses', 'promoguard-for-woocommerce' ); ?></option>
						<option value="pending"><?php esc_html_e( 'Pending', 'promoguard-for-woocommerce' ); ?></option>
						<option value="consumed"><?php esc_html_e( 'Consumed', 'promoguard-for-woocommerce' ); ?></option>
						<option value="released"><?php esc_html_e( 'Released', 'promoguard-for-woocommerce' ); ?></option>
						<option value="restored"><?php esc_html_e( 'Restored', 'promoguard-for-woocommerce' ); ?></option>
					</select>
				</div>
				<?php self::render_campaign_filter( 'usage-campaign' ); ?>
				<?php self::render_id_filter( 'usage-order', 'order_id', __( 'Order ID', 'promoguard-for-woocommerce' ) ); ?>
				<div class="promoguard-workspace__filter-actions">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'promoguard-for-woocommerce' ); ?></button>
					<button class="button" type="reset"><?php esc_html_e( 'Clear', 'promoguard-for-woocommerce' ); ?></button>
				</div>
			</form>
			<p class="promoguard-workspace__status" id="promoguard-usage-status-text" role="status" aria-live="polite"><?php esc_html_e( 'Usage history has not been loaded.', 'promoguard-for-woocommerce' ); ?></p>
			<div class="promoguard-admin__table-wrap">
				<table class="widefat striped" id="promoguard-usage-table" aria-busy="false">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Campaign', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Customer', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Coupon', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'State', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Discount', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Recorded', 'promoguard-for-woocommerce' ); ?></th>
					</tr></thead>
					<tbody id="promoguard-usage-rows"></tbody>
				</table>
			</div>
			<?php self::render_pagination( 'usage', __( 'Usage history pages', 'promoguard-for-woocommerce' ) ); ?>
		</section>
		<?php
	}

	/** Render bounded denial decision history controls and table. */
	public static function render_decisions(): void {
		?>
		<section class="promoguard-workspace__view" id="promoguard-view-decisions" data-promoguard-panel="decisions" aria-labelledby="promoguard-decisions-title" hidden>
			<div class="promoguard-admin__toolbar">
				<div>
					<h2 id="promoguard-decisions-title"><?php esc_html_e( 'Eligibility decisions', 'promoguard-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Inspect persisted denials without exposing private identifier hashes or diagnostic payloads.', 'promoguard-for-woocommerce' ); ?></p>
				</div>
			</div>
			<form class="promoguard-workspace__filters" id="promoguard-decision-filters">
				<div class="promoguard-admin__field">
					<label for="promoguard-decision-reason"><?php esc_html_e( 'Reason code', 'promoguard-for-woocommerce' ); ?></label>
					<input id="promoguard-decision-reason" name="reason" type="text" maxlength="64">
				</div>
				<?php self::render_campaign_filter( 'decision-campaign' ); ?>
				<?php self::render_id_filter( 'decision-order', 'order_id', __( 'Order ID', 'promoguard-for-woocommerce' ) ); ?>
				<div class="promoguard-workspace__filter-actions">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'promoguard-for-woocommerce' ); ?></button>
					<button class="button" type="reset"><?php esc_html_e( 'Clear', 'promoguard-for-woocommerce' ); ?></button>
				</div>
			</form>
			<p class="promoguard-workspace__status" id="promoguard-decision-status-text" role="status" aria-live="polite"><?php esc_html_e( 'Decision history has not been loaded.', 'promoguard-for-woocommerce' ); ?></p>
			<div class="promoguard-admin__table-wrap">
				<table class="widefat striped" id="promoguard-decision-table" aria-busy="false">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Campaign', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Order', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Customer', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Coupon', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Context', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Reason', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Explanation', 'promoguard-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Recorded', 'promoguard-for-woocommerce' ); ?></th>
					</tr></thead>
					<tbody id="promoguard-decision-rows"></tbody>
				</table>
			</div>
			<?php self::render_pagination( 'decision', __( 'Decision history pages', 'promoguard-for-woocommerce' ) ); ?>
		</section>
		<?php
	}

	/**
	 * Render one positive numeric exact filter.
	 *
	 * @param string $id    Unique field identifier suffix.
	 * @param string $name  REST query parameter name.
	 * @param string $label Visible field label.
	 */
	private static function render_id_filter( string $id, string $name, string $label ): void {

		?>
		<div class="promoguard-admin__field">
			<label for="promoguard-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input id="promoguard-<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" type="number" min="1" step="1" inputmode="numeric">
		</div>
		<?php
	}

	/**
	 * Render a campaign-name filter populated by the existing campaign request.
	 *
	 * @param string $id Stable field identifier.
	 */
	private static function render_campaign_filter( string $id ): void {

		?>
		<div class="promoguard-admin__field">
			<label for="promoguard-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Campaign', 'promoguard-for-woocommerce' ); ?></label>
			<select id="promoguard-<?php echo esc_attr( $id ); ?>" name="campaign_id">
				<option value=""><?php esc_html_e( 'All campaigns', 'promoguard-for-woocommerce' ); ?></option>
			</select>
		</div>

		<?php
	}
	/**
	 * Render shared bounded-list pagination controls.
	 *
	 * @param string $prefix Unique report identifier prefix.
	 * @param string $label  Accessible pagination label.
	 */
	private static function render_pagination( string $prefix, string $label ): void {
		?>
		<nav class="promoguard-admin__pagination" aria-label="<?php echo esc_attr( $label ); ?>">
			<button class="button" id="promoguard-<?php echo esc_attr( $prefix ); ?>-previous" type="button" disabled><?php esc_html_e( 'Previous', 'promoguard-for-woocommerce' ); ?></button>
			<span id="promoguard-<?php echo esc_attr( $prefix ); ?>-page-status"></span>
			<button class="button" id="promoguard-<?php echo esc_attr( $prefix ); ?>-next" type="button" disabled><?php esc_html_e( 'Next', 'promoguard-for-woocommerce' ); ?></button>
		</nav>
		<?php
	}
}
