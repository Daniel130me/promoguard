<?php
/**
 * Affiliate-program database schema.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use PromoGuard\Support\TableNames;

/** Keeps the additive affiliate schema separate from the mature promotion schema. */
final class Schema {
	/**
	 * Return dbDelta-compatible affiliate table statements.
	 *
	 * @param TableNames $tables Site-scoped table names.
	 * @param string     $engine_and_character_set Validated engine/collation suffix.
	 * @return string[]
	 */
	public static function statements( TableNames $tables, string $engine_and_character_set ): array {
		$terms         = $tables->affiliate_terms();
		$affiliates    = $tables->affiliates();
		$accounts      = $tables->affiliate_accounts();
		$ledger        = $tables->affiliate_ledger();
		$links         = $tables->affiliate_links();
		$link_daily    = $tables->affiliate_link_daily();
		$link_totals   = $tables->affiliate_link_totals();
		$click_guards  = $tables->affiliate_click_guards();
		$customers     = $tables->affiliate_customers();
		$claims        = $tables->affiliate_purchase_claims();
		$commissions   = $tables->affiliate_commissions();
		$items         = $tables->affiliate_commission_items();
		$bank_accounts = $tables->affiliate_bank_accounts();
		$withdrawals   = $tables->affiliate_withdrawals();
		$events        = $tables->affiliate_events();

		return array(
			"CREATE TABLE {$terms} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				content_hash char(64) NOT NULL,
				content longtext NOT NULL,
				created_by bigint(20) unsigned NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY content_hash (content_hash)
			) {$engine_and_character_set};",
			"CREATE TABLE {$affiliates} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				wp_user_id bigint(20) unsigned NULL,
				public_code char(32) NULL,
				status varchar(20) NOT NULL,
				website_url text NULL,
				promotion_plan text NULL,
				terms_id bigint(20) unsigned NULL,
				terms_accepted_at_gmt datetime NULL,
				approved_by bigint(20) unsigned NULL,
				approved_at_gmt datetime NULL,
				rejection_reason varchar(255) NULL,
				cookie_epoch bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY wp_user_id (wp_user_id),
				UNIQUE KEY public_code (public_code),
				KEY status_created (status, created_at_gmt),
				KEY terms_id (terms_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$accounts} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				affiliate_id bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL,
				pending_amount decimal(26,8) NOT NULL DEFAULT 0,
				available_amount decimal(26,8) NOT NULL DEFAULT 0,
				reserved_amount decimal(26,8) NOT NULL DEFAULT 0,
				settled_bank_amount decimal(26,8) NOT NULL DEFAULT 0,
				converted_credit_amount decimal(26,8) NOT NULL DEFAULT 0,
				open_withdrawal_id bigint(20) unsigned NULL,
				lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY affiliate_currency (affiliate_id, currency),
				KEY open_withdrawal_id (open_withdrawal_id),
				KEY updated_at_gmt (updated_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$ledger} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				account_id bigint(20) unsigned NOT NULL,
				affiliate_id bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL,
				type varchar(40) NOT NULL,
				source varchar(64) NOT NULL,
				reference_key varchar(191) NOT NULL,
				pending_delta decimal(26,8) NOT NULL DEFAULT 0,
				available_delta decimal(26,8) NOT NULL DEFAULT 0,
				reserved_delta decimal(26,8) NOT NULL DEFAULT 0,
				settled_bank_delta decimal(26,8) NOT NULL DEFAULT 0,
				converted_credit_delta decimal(26,8) NOT NULL DEFAULT 0,
				pending_after decimal(26,8) NOT NULL,
				available_after decimal(26,8) NOT NULL,
				reserved_after decimal(26,8) NOT NULL,
				settled_bank_after decimal(26,8) NOT NULL,
				converted_credit_after decimal(26,8) NOT NULL,
				description varchar(255) NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY source_reference (source, reference_key),
				KEY affiliate_currency_created (affiliate_id, currency, created_at_gmt),
				KEY account_created (account_id, created_at_gmt),
				KEY type_created (type, created_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url_hash char(64) NOT NULL,
				canonical_url text NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash)
			) {$engine_and_character_set};",
			"CREATE TABLE {$link_daily} (
				affiliate_id bigint(20) unsigned NOT NULL,
				link_id bigint(20) unsigned NOT NULL,
				click_date date NOT NULL,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (affiliate_id, link_id, click_date),
				KEY click_date (click_date),
				KEY link_date (link_id, click_date)
			) {$engine_and_character_set};",
			"CREATE TABLE {$link_totals} (
				affiliate_id bigint(20) unsigned NOT NULL,
				link_id bigint(20) unsigned NOT NULL,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (affiliate_id, link_id),
				KEY ranked_clicks (clicks, link_id, affiliate_id),
				KEY affiliate_rank (affiliate_id, clicks, link_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$click_guards} (
				guard_key char(64) NOT NULL,
				expires_at_gmt datetime NOT NULL,
				hits smallint(5) unsigned NOT NULL DEFAULT 1,
				PRIMARY KEY  (guard_key),
				KEY expires_at_gmt (expires_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$customers} (
				wp_user_id bigint(20) unsigned NOT NULL,
				affiliate_id bigint(20) unsigned NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (wp_user_id),
				KEY affiliate_created (affiliate_id, created_at_gmt),
				KEY created_at_gmt (created_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$claims} (
				identity_hash char(64) NOT NULL,
				commission_id bigint(20) unsigned NOT NULL,
				affiliate_id bigint(20) unsigned NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (identity_hash),
				UNIQUE KEY commission_id (commission_id),
				KEY affiliate_id (affiliate_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$commissions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				affiliate_id bigint(20) unsigned NOT NULL,
				customer_user_id bigint(20) unsigned NULL,
				customer_hash char(64) NOT NULL,
				currency char(3) NOT NULL,
				original_amount decimal(26,8) NOT NULL DEFAULT 0,
				current_amount decimal(26,8) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL,
				review_status varchar(20) NOT NULL DEFAULT 'none',
				reviewed_by bigint(20) unsigned NULL,
				reviewed_at_gmt datetime NULL,
				release_at_gmt datetime NULL,
				calculation_version smallint(5) unsigned NOT NULL DEFAULT 1,
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY order_id (order_id),
				KEY affiliate_status_currency (affiliate_id, status, currency),
				KEY currency_created (currency, created_at_gmt),
				KEY release_status (status, release_at_gmt),
				KEY customer_user_id (customer_user_id),
				KEY customer_hash (customer_hash)
			) {$engine_and_character_set};",
			"CREATE TABLE {$items} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				commission_id bigint(20) unsigned NOT NULL,
				order_item_id bigint(20) unsigned NOT NULL,
				product_id bigint(20) unsigned NOT NULL,
				variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				product_name varchar(255) NOT NULL,
				quantity decimal(18,6) NOT NULL,
				eligible_total decimal(26,8) NOT NULL,
				rule_type varchar(20) NOT NULL,
				rate decimal(26,8) NOT NULL,
				amount decimal(26,8) NOT NULL,
				currency_precision tinyint(3) unsigned NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY commission_item (commission_id, order_item_id),
				KEY product_id (product_id),
				KEY variation_id (variation_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$bank_accounts} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				affiliate_id bigint(20) unsigned NOT NULL,
				cipher_version smallint(5) unsigned NOT NULL,
				nonce varbinary(32) NOT NULL,
				ciphertext longblob NOT NULL,
				country char(2) NOT NULL,
				bank_label varchar(120) NOT NULL,
				account_last_four varchar(4) NOT NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY affiliate_id (affiliate_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$withdrawals} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				account_id bigint(20) unsigned NOT NULL,
				affiliate_id bigint(20) unsigned NOT NULL,
				method varchar(24) NOT NULL,
				amount decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				status varchar(20) NOT NULL,
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				bank_cipher_version smallint(5) unsigned NULL,
				bank_nonce varbinary(32) NULL,
				bank_ciphertext longblob NULL,
				bank_country char(2) NULL,
				bank_label varchar(120) NULL,
				bank_last_four varchar(4) NULL,
				bank_reference varchar(191) NULL,
				credit_transaction_id bigint(20) unsigned NULL,
				requested_at_gmt datetime NOT NULL,
				approved_at_gmt datetime NULL,
				completed_at_gmt datetime NULL,
				closed_at_gmt datetime NULL,
				actor_user_id bigint(20) unsigned NULL,
				reason varchar(255) NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY affiliate_status (affiliate_id, status),
				KEY account_status (account_id, status),
				KEY currency_requested (currency, requested_at_gmt),
				KEY closed_at_gmt (closed_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$events} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				affiliate_id bigint(20) unsigned NULL,
				actor_user_id bigint(20) unsigned NULL,
				subject_type varchar(32) NOT NULL,
				subject_id bigint(20) unsigned NULL,
				event_type varchar(64) NOT NULL,
				reference_key varchar(191) NOT NULL,
				reason varchar(255) NULL,
				metadata longtext NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY reference_key (reference_key),
				KEY affiliate_created (affiliate_id, created_at_gmt),
				KEY subject_created (subject_type, subject_id, created_at_gmt),
				KEY event_created (event_type, created_at_gmt)
			) {$engine_and_character_set};",
		);
	}
}
