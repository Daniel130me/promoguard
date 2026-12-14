<?php
/**
 * Business reporting administration markup.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Admin;

/** Renders one task-focused reporting workspace populated by the admin application. */
final class AnalyticsView {
	/** Render the lazy-loaded Reports panel. */
	public static function render(): void {
		?>
		<section class="promoguard-workspace__view" id="promoguard-view-analytics" data-promoguard-panel="analytics" aria-labelledby="promoguard-reports-title" hidden>
			<div class="promoguard-admin__toolbar">
				<div><h2 id="promoguard-reports-title"><?php esc_html_e( 'Promotion reports', 'promoguard-for-woocommerce' ); ?></h2><p><?php esc_html_e( 'See what promotions cost, what customers still hold, and which campaigns are working.', 'promoguard-for-woocommerce' ); ?></p></div>
				<button class="button" id="promoguard-analytics-refresh" type="button"><?php esc_html_e( 'Refresh reports', 'promoguard-for-woocommerce' ); ?></button>
			</div>
			<form class="promoguard-reports__filters" id="promoguard-analytics-filters">
				<div class="promoguard-reports__presets" aria-label="<?php esc_attr_e( 'Quick date ranges', 'promoguard-for-woocommerce' ); ?>">
					<button class="button" type="button" data-promoguard-period="7"><?php esc_html_e( 'Last 7 days', 'promoguard-for-woocommerce' ); ?></button>
					<button class="button" type="button" data-promoguard-period="30"><?php esc_html_e( 'Last 30 days', 'promoguard-for-woocommerce' ); ?></button>
					<button class="button" type="button" data-promoguard-period="90"><?php esc_html_e( 'Last 90 days', 'promoguard-for-woocommerce' ); ?></button>
				</div>
				<div class="promoguard-reports__filter-grid">
					<?php self::date_field( 'start', 'starts_at_gmt', __( 'From (UTC)', 'promoguard-for-woocommerce' ) ); ?>
					<?php self::date_field( 'end', 'ends_at_gmt', __( 'To (UTC)', 'promoguard-for-woocommerce' ) ); ?>
					<div class="promoguard-admin__field"><label for="promoguard-analytics-currency"><?php esc_html_e( 'Currency', 'promoguard-for-woocommerce' ); ?></label><input id="promoguard-analytics-currency" name="currency" type="text" minlength="3" maxlength="3" placeholder="<?php echo esc_attr( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'GBP' ); ?>"></div>
					<div class="promoguard-admin__field"><label for="promoguard-analytics-campaign"><?php esc_html_e( 'Campaign', 'promoguard-for-woocommerce' ); ?></label><select id="promoguard-analytics-campaign" name="campaign_id"><option value=""><?php esc_html_e( 'All campaigns', 'promoguard-for-woocommerce' ); ?></option></select></div>
					<div class="promoguard-workspace__filter-actions"><button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'promoguard-for-woocommerce' ); ?></button><button class="button" type="reset"><?php esc_html_e( 'Reset', 'promoguard-for-woocommerce' ); ?></button></div>
				</div>
			</form>
			<p class="description"><?php esc_html_e( 'Reports use transaction dates in UTC, never combine currencies, and compare with the immediately preceding equal period.', 'promoguard-for-woocommerce' ); ?></p>
			<div class="notice inline notice-error promoguard-reports__error" id="promoguard-analytics-error" role="alert" hidden><p></p><button class="button" type="button" data-promoguard-retry><?php esc_html_e( 'Try again', 'promoguard-for-woocommerce' ); ?></button></div>
			<p class="promoguard-workspace__status" id="promoguard-analytics-status" role="status" aria-live="polite"><?php esc_html_e( 'Reports have not been loaded.', 'promoguard-for-woocommerce' ); ?></p>

			<nav class="promoguard-analytics__tabs" aria-label="<?php esc_attr_e( 'Report sections', 'promoguard-for-woocommerce' ); ?>">
				<?php foreach ( self::tabs() as $key => $label ) : ?>
					<button class="promoguard-analytics__tab<?php echo 'overview' === $key ? ' is-active' : ''; ?>" type="button" data-promoguard-analytics-tab="<?php echo esc_attr( $key ); ?>"<?php echo 'overview' === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></button>
				<?php endforeach; ?>
			</nav>

			<div data-promoguard-analytics-panel="overview">
				<div id="promoguard-report-currency-sections" aria-busy="false"></div>
				<section class="promoguard-analytics__section" aria-labelledby="promoguard-trend-title"><h3 id="promoguard-trend-title"><?php esc_html_e( 'Daily promotion cost', 'promoguard-for-woocommerce' ); ?></h3><p><?php esc_html_e( 'Coupon discounts and store credit used, less amounts restored after refunds.', 'promoguard-for-woocommerce' ); ?></p><?php self::table( 'promoguard-report-trend', array( __( 'Date', 'promoguard-for-woocommerce' ), __( 'Currency', 'promoguard-for-woocommerce' ), __( 'Coupon cost', 'promoguard-for-woocommerce' ), __( 'Credit used', 'promoguard-for-woocommerce' ), __( 'Restored', 'promoguard-for-woocommerce' ) ) ); ?></section>
			</div>

			<section class="promoguard-analytics__section" data-promoguard-analytics-panel="credit" aria-labelledby="promoguard-credit-report-title" hidden>
				<h3 id="promoguard-credit-report-title"><?php esc_html_e( 'Store-credit movement and liability', 'promoguard-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'Issued is new credit granted. Used is spent on paid orders. Refunded is returned to customers. Withdrawn is removed by staff. Outstanding remains owed to customers.', 'promoguard-for-woocommerce' ); ?></p>
				<?php self::table( 'promoguard-report-credit', array( __( 'Currency', 'promoguard-for-woocommerce' ), __( 'Issued', 'promoguard-for-woocommerce' ), __( 'Used', 'promoguard-for-woocommerce' ), __( 'Refunded', 'promoguard-for-woocommerce' ), __( 'Withdrawn', 'promoguard-for-woocommerce' ), __( 'Outstanding', 'promoguard-for-woocommerce' ), __( 'Reserved', 'promoguard-for-woocommerce' ), __( 'Available', 'promoguard-for-woocommerce' ) ) ); ?>
			</section>

			<section class="promoguard-analytics__section" data-promoguard-analytics-panel="campaigns" aria-labelledby="promoguard-campaign-report-title" hidden>
				<h3 id="promoguard-campaign-report-title"><?php esc_html_e( 'Coupon campaign performance', 'promoguard-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'A redemption is one successful use of a coupon attached to a PromoGuard campaign. Restored means that use was reversed after a refund.', 'promoguard-for-woocommerce' ); ?></p>
				<p class="promoguard-workspace__status" id="promoguard-analytics-campaign-status" role="status" aria-live="polite"></p>
				<?php self::table( 'promoguard-analytics-campaign', array( __( 'Campaign', 'promoguard-for-woocommerce' ), __( 'Redemptions', 'promoguard-for-woocommerce' ), __( 'Customers', 'promoguard-for-woocommerce' ), __( 'Orders', 'promoguard-for-woocommerce' ), __( 'Restored', 'promoguard-for-woocommerce' ), __( 'Denials', 'promoguard-for-woocommerce' ), __( 'Coupon cost', 'promoguard-for-woocommerce' ) ) ); ?>
				<?php self::pagination( 'analytics-campaign', __( 'Campaign report pages', 'promoguard-for-woocommerce' ) ); ?>
			</section>

			<section class="promoguard-analytics__section" data-promoguard-analytics-panel="rewards" aria-labelledby="promoguard-reward-report-title" hidden>
				<h3 id="promoguard-reward-report-title"><?php esc_html_e( 'Spend-reward performance', 'promoguard-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'Lifetime accounting by rule currency: qualifying spend, rewards issued and reversed, remaining liability, customer progress, and unrecovered refunded rewards.', 'promoguard-for-woocommerce' ); ?></p>
				<?php self::table( 'promoguard-report-spend-reward', array( __( 'Currency', 'promoguard-for-woocommerce' ), __( 'Qualifying spend', 'promoguard-for-woocommerce' ), __( 'Issued', 'promoguard-for-woocommerce' ), __( 'Reversed', 'promoguard-for-woocommerce' ), __( 'Net liability', 'promoguard-for-woocommerce' ), __( 'Progressing', 'promoguard-for-woocommerce' ), __( 'Qualified', 'promoguard-for-woocommerce' ), __( 'Pending recovery', 'promoguard-for-woocommerce' ) ) ); ?>
			</section>

			<section class="promoguard-analytics__section" data-promoguard-analytics-panel="customers" aria-labelledby="promoguard-customer-report-title" hidden>
				<h3 id="promoguard-customer-report-title"><?php esc_html_e( 'Customer promotion activity', 'promoguard-for-woocommerce' ); ?></h3>
				<p><?php esc_html_e( 'See who used promotions in the selected period and how much store credit they currently hold. Use the main Customers tab to manage an account.', 'promoguard-for-woocommerce' ); ?></p>
				<p class="promoguard-workspace__status" id="promoguard-report-customer-status" role="status" aria-live="polite"></p>
				<?php self::table( 'promoguard-report-customer', array( __( 'Customer', 'promoguard-for-woocommerce' ), __( 'Currency', 'promoguard-for-woocommerce' ), __( 'Credit used', 'promoguard-for-woocommerce' ), __( 'Credit refunded', 'promoguard-for-woocommerce' ), __( 'Coupon cost', 'promoguard-for-woocommerce' ), __( 'Coupon redemptions', 'promoguard-for-woocommerce' ), __( 'Current balance', 'promoguard-for-woocommerce' ) ) ); ?>
				<?php self::pagination( 'report-customer', __( 'Customer report pages', 'promoguard-for-woocommerce' ) ); ?>
			</section>

			<section class="promoguard-analytics__section" data-promoguard-analytics-panel="audit" aria-labelledby="promoguard-audit-title" hidden>
				<div class="promoguard-admin__toolbar"><div><h3 id="promoguard-audit-title"><?php esc_html_e( 'Audit trail', 'promoguard-for-woocommerce' ); ?></h3><p><?php esc_html_e( 'One chronological record of credit changes, coupon uses and reversals, denied attempts, and staff actions.', 'promoguard-for-woocommerce' ); ?></p></div><button class="button" id="promoguard-report-export" type="button" disabled><?php esc_html_e( 'Download loaded rows (CSV)', 'promoguard-for-woocommerce' ); ?></button></div>
				<p class="promoguard-workspace__status" id="promoguard-report-activity-status" role="status" aria-live="polite"></p>
				<?php self::table( 'promoguard-report-activity', array( __( 'When', 'promoguard-for-woocommerce' ), __( 'Event', 'promoguard-for-woocommerce' ), __( 'Customer', 'promoguard-for-woocommerce' ), __( 'Campaign / coupon', 'promoguard-for-woocommerce' ), __( 'Order', 'promoguard-for-woocommerce' ), __( 'Amount', 'promoguard-for-woocommerce' ), __( 'Reference / explanation', 'promoguard-for-woocommerce' ) ) ); ?>
				<button class="button" id="promoguard-report-activity-more" type="button" hidden><?php esc_html_e( 'Load older activity', 'promoguard-for-woocommerce' ); ?></button>
				<details class="promoguard-reports__health"><summary><?php esc_html_e( 'Report data coverage', 'promoguard-for-woocommerce' ); ?></summary><div id="promoguard-report-health"></div></details>
			</section>
		</section>
		<?php
	}

	/**
	 * Return stable report-tab labels.
	 *
	 * @return array<string,string>
	 */
	private static function tabs(): array {
		return array(
			'overview'  => __( 'Overview', 'promoguard-for-woocommerce' ),
			'credit'    => __( 'Store credit', 'promoguard-for-woocommerce' ),
			'campaigns' => __( 'Coupon campaigns', 'promoguard-for-woocommerce' ),
			'rewards'   => __( 'Spend rewards', 'promoguard-for-woocommerce' ),
			'customers' => __( 'Customer activity', 'promoguard-for-woocommerce' ),
			'audit'     => __( 'Audit trail', 'promoguard-for-woocommerce' ),
		);
	}

	/**
	 * Render a UTC date filter.
	 *
	 * @param string $id    Field identifier suffix.
	 * @param string $name  Request parameter name.
	 * @param string $label Visible label.
	 */
	private static function date_field( string $id, string $name, string $label ): void {
		?>
		<div class="promoguard-admin__field"><label for="promoguard-analytics-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label><input id="promoguard-analytics-<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" type="datetime-local"></div>
		<?php
	}

	/**
	 * Render a report table populated by JavaScript.
	 *
	 * @param string   $id      Table identifier prefix.
	 * @param string[] $columns Visible column labels.
	 */
	private static function table( string $id, array $columns ): void {
		?>
		<div class="promoguard-admin__table-wrap"><table class="widefat striped" id="<?php echo esc_attr( $id ); ?>-table"><thead><tr>
		<?php
		foreach ( $columns as $column ) :
			?>
			<th scope="col"><?php echo esc_html( $column ); ?></th><?php endforeach; ?></tr></thead><tbody id="<?php echo esc_attr( $id ); ?>-rows"></tbody></table></div>
		<?php
	}

	/**
	 * Render shared previous and next controls.
	 *
	 * @param string $id    Control identifier prefix.
	 * @param string $label Accessible navigation label.
	 */
	private static function pagination( string $id, string $label ): void {
		?>
		<nav class="promoguard-admin__pagination" aria-label="<?php echo esc_attr( $label ); ?>"><button class="button" id="promoguard-<?php echo esc_attr( $id ); ?>-previous" type="button" disabled><?php esc_html_e( 'Previous', 'promoguard-for-woocommerce' ); ?></button><span id="promoguard-<?php echo esc_attr( $id ); ?>-page-status"></span><button class="button" id="promoguard-<?php echo esc_attr( $id ); ?>-next" type="button" disabled><?php esc_html_e( 'Next', 'promoguard-for-woocommerce' ); ?></button></nav>
		<?php
	}
}
