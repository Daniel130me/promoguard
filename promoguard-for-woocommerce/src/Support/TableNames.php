<?php
/**
 * PromoGuard-owned database table names.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Support;

/**
 * Builds table names from the active WordPress site prefix.
 */
final class TableNames {
	private const PLUGIN_PREFIX = 'promoguard_';

	/**
	 * Fully qualified prefix for every plugin-owned table.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Create site-scoped table names.
	 *
	 * @param string $wordpress_prefix Active site table prefix.
	 */
	public function __construct( string $wordpress_prefix ) {
		$this->prefix = $wordpress_prefix . self::PLUGIN_PREFIX;
	}

	/**
	 * Build names from the active WordPress database object.
	 */
	public static function from_wordpress(): self {
		global $wpdb;

		return new self( $wpdb->prefix );
	}

	/** Return the campaigns table name. */
	public function campaigns(): string {

		return $this->prefix . 'campaigns';
	}

	/** Return the campaign promotion assignments table name. */
	public function campaign_promotions(): string {

		return $this->prefix . 'campaign_promotions';
	}

	/** Return the internal customers table name. */
	public function customers(): string {

		return $this->prefix . 'customers';
	}

	/** Return the hashed customer identifiers table name. */
	public function customer_identifiers(): string {

		return $this->prefix . 'customer_identifiers';
	}

	/** Return the bounded customer campaign state table name. */
	public function customer_campaign_state(): string {

		return $this->prefix . 'customer_campaign_state';
	}

	/** Return the usage lifecycle table name. */
	public function usages(): string {

		return $this->prefix . 'usages';
	}

	/** Return the eligibility decision log table name. */
	public function decisions(): string {

		return $this->prefix . 'decisions';
	}

	/** Return the currency-scoped store-credit accounts table name. */
	public function credit_accounts(): string {

		return $this->prefix . 'credit_accounts';
	}

	/** Return the append-only store-credit ledger table name. */
	public function credit_transactions(): string {

		return $this->prefix . 'credit_transactions';
	}

	/** Return order-scoped store-credit reservation records. */
	public function credit_reservations(): string {

		return $this->prefix . 'credit_reservations';
	}

	/** Return the append-only customer promotion administration audit log. */
	public function administration_actions(): string {
		return $this->prefix . 'administration_actions';
	}

	/** Return the immutable spend-reward rule versions table. */
	public function spend_reward_rules(): string {
		return $this->prefix . 'spend_reward_rules';
	}

	/** Return authoritative per-order spend-reward contributions. */
	public function spend_reward_orders(): string {
		return $this->prefix . 'spend_reward_orders';
	}

	/** Return bounded per-customer progress for each rule version. */
	public function spend_reward_progress(): string {
		return $this->prefix . 'spend_reward_progress';
	}

	/** Return immutable spend-reward award sequences. */
	public function spend_reward_awards(): string {
		return $this->prefix . 'spend_reward_awards';
	}

	/** Return append-only spend-reward recovery and waiver events. */
	public function spend_reward_recoveries(): string {
		return $this->prefix . 'spend_reward_recoveries';
	}

	/** Return immutable affiliate terms versions. */
	public function affiliate_terms(): string {
		return $this->prefix . 'affiliate_terms'; }

	/** Return affiliate profiles and application state. */
	public function affiliates(): string {
		return $this->prefix . 'affiliates'; }

	/** Return currency-scoped affiliate balance projections. */
	public function affiliate_accounts(): string {
		return $this->prefix . 'affiliate_accounts'; }

	/** Return the append-only affiliate financial ledger. */
	public function affiliate_ledger(): string {
		return $this->prefix . 'affiliate_ledger'; }

	/** Return canonical referral destinations. */
	public function affiliate_links(): string {
		return $this->prefix . 'affiliate_links'; }

	/** Return daily affiliate/link click aggregates. */
	public function affiliate_link_daily(): string {
		return $this->prefix . 'affiliate_link_daily'; }

	/** Return lifetime affiliate/link click aggregates. */
	public function affiliate_link_totals(): string {
		return $this->prefix . 'affiliate_link_totals'; }

	/** Return bounded server-side affiliate click abuse guards. */
	public function affiliate_click_guards(): string {
		return $this->prefix . 'affiliate_click_guards'; }

	/** Return registered-customer referral attribution. */
	public function affiliate_customers(): string {
		return $this->prefix . 'affiliate_customers'; }

	/** Return once-only purchase claims. */
	public function affiliate_purchase_claims(): string {
		return $this->prefix . 'affiliate_purchase_claims'; }

	/** Return authoritative order commission records. */
	public function affiliate_commissions(): string {
		return $this->prefix . 'affiliate_commissions'; }

	/** Return immutable commission item snapshots. */
	public function affiliate_commission_items(): string {
		return $this->prefix . 'affiliate_commission_items'; }

	/** Return encrypted current affiliate bank profiles. */
	public function affiliate_bank_accounts(): string {
		return $this->prefix . 'affiliate_bank_accounts'; }

	/** Return bank and store-credit withdrawal requests. */
	public function affiliate_withdrawals(): string {
		return $this->prefix . 'affiliate_withdrawals'; }

	/** Return non-financial affiliate audit events. */
	public function affiliate_events(): string {
		return $this->prefix . 'affiliate_events'; }

	/**
	 * Return every table owned by PromoGuard.
	 *
	 * @return string[]
	 */
	public function all(): array {
		return array(
			$this->campaigns(),
			$this->campaign_promotions(),
			$this->customers(),
			$this->customer_identifiers(),
			$this->customer_campaign_state(),
			$this->usages(),
			$this->decisions(),
			$this->credit_accounts(),
			$this->credit_transactions(),
			$this->credit_reservations(),
			$this->administration_actions(),
			$this->spend_reward_rules(),
			$this->spend_reward_orders(),
			$this->spend_reward_progress(),
			$this->spend_reward_awards(),
			$this->spend_reward_recoveries(),
			$this->affiliate_terms(),
			$this->affiliates(),
			$this->affiliate_accounts(),
			$this->affiliate_ledger(),
			$this->affiliate_links(),
			$this->affiliate_link_daily(),
			$this->affiliate_link_totals(),
			$this->affiliate_click_guards(),
			$this->affiliate_customers(),
			$this->affiliate_purchase_claims(),
			$this->affiliate_commissions(),
			$this->affiliate_commission_items(),
			$this->affiliate_bank_accounts(),
			$this->affiliate_withdrawals(),
			$this->affiliate_events(),
		);
	}

	/**
	 * Tables whose counters and lifecycle rows require transactional locking.
	 *
	 * @return string[]
	 */
	public function transactional(): array {
		return array(
			$this->customer_campaign_state(),
			$this->usages(),
			$this->credit_accounts(),
			$this->credit_transactions(),
			$this->credit_reservations(),
			$this->spend_reward_rules(),
			$this->spend_reward_orders(),
			$this->spend_reward_progress(),
			$this->spend_reward_awards(),
			$this->spend_reward_recoveries(),
			$this->affiliate_accounts(),
			$this->affiliate_ledger(),
			$this->affiliate_purchase_claims(),
			$this->affiliate_commissions(),
			$this->affiliate_commission_items(),
			$this->affiliate_withdrawals(),
		);
	}
}
