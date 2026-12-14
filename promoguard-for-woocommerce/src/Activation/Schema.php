<?php
/**
 * PromoGuard database schema definitions.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Activation;

use PromoGuard\Affiliate\Schema as AffiliateSchema;
use PromoGuard\Support\TableNames;

/**
 * Produces dbDelta-compatible SQL for plugin-owned tables.
 */
final class Schema {
	/**
	 * Build the complete schema without executing database queries.
	 *
	 * @param TableNames $tables          Site-specific table names.
	 * @param string     $charset_collate WordPress charset/collation clause.
	 * @return string[]
	 */
	public function statements( TableNames $tables, string $charset_collate ): array {
		$campaigns                = $tables->campaigns();
		$campaign_promotions      = $tables->campaign_promotions();
		$customers                = $tables->customers();
		$customer_identifiers     = $tables->customer_identifiers();
		$customer_campaign_state  = $tables->customer_campaign_state();
		$usages                   = $tables->usages();
		$decisions                = $tables->decisions();
		$credit_accounts          = $tables->credit_accounts();
		$credit_transactions      = $tables->credit_transactions();
		$credit_reservations      = $tables->credit_reservations();
		$administration_actions   = $tables->administration_actions();
		$spend_reward_rules       = $tables->spend_reward_rules();
		$spend_reward_orders      = $tables->spend_reward_orders();
		$spend_reward_progress    = $tables->spend_reward_progress();
		$spend_reward_awards      = $tables->spend_reward_awards();
		$spend_reward_recoveries  = $tables->spend_reward_recoveries();
		$engine_and_character_set = 'ENGINE=InnoDB ' . trim( $charset_collate );

		$statements = array(
			"CREATE TABLE {$campaigns} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				name varchar(191) NOT NULL,
				slug varchar(191) NOT NULL,
				description longtext NULL,
				goal varchar(191) NULL,
				status varchar(20) NOT NULL DEFAULT 'draft',
				priority int(11) NOT NULL DEFAULT 0,
				starts_at_gmt datetime NULL,
				ends_at_gmt datetime NULL,
				usage_rules longtext NOT NULL,
				conflict_rules longtext NOT NULL,
				settings longtext NOT NULL,
				created_by bigint(20) unsigned NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY slug (slug),
				KEY status_schedule (status, starts_at_gmt, ends_at_gmt),
				KEY priority (priority)
			) {$engine_and_character_set};",
			"CREATE TABLE {$campaign_promotions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				campaign_id bigint(20) unsigned NOT NULL,
				source varchar(50) NOT NULL,
				source_type varchar(50) NOT NULL,
				external_id varchar(191) NOT NULL,
				external_code varchar(255) NULL,
				channel varchar(50) NULL,
				label varchar(191) NULL,
				sort_order int(11) NOT NULL DEFAULT 0,
				settings longtext NOT NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY source_assignment (source, source_type, external_id),
				KEY campaign_id (campaign_id),
				KEY external_code (external_code)
			) {$engine_and_character_set};",
			"CREATE TABLE {$customers} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				wp_user_id bigint(20) unsigned NULL,
				merged_into_customer_id bigint(20) unsigned NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY wp_user_id (wp_user_id),
				KEY merged_into_customer_id (merged_into_customer_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$customer_identifiers} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				customer_id bigint(20) unsigned NOT NULL,
				identifier_type varchar(20) NOT NULL,
				identifier_hash char(64) NOT NULL,
				is_primary tinyint(1) NOT NULL DEFAULT 0,
				first_seen_at_gmt datetime NOT NULL,
				last_seen_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY type_hash (identifier_type, identifier_hash),
				KEY customer_type (customer_id, identifier_type)
			) {$engine_and_character_set};",
			"CREATE TABLE {$customer_campaign_state} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				campaign_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				consumed_count int(10) unsigned NOT NULL DEFAULT 0,
				reserved_count int(10) unsigned NOT NULL DEFAULT 0,
				total_discount decimal(26,8) NOT NULL DEFAULT 0,
				first_consumed_at_gmt datetime NULL,
				last_consumed_at_gmt datetime NULL,
				last_order_id bigint(20) unsigned NULL,
				lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY campaign_customer (campaign_id, customer_id),
				KEY customer_id (customer_id),
				KEY campaign_last_consumed (campaign_id, last_consumed_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$usages} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				campaign_id bigint(20) unsigned NOT NULL,
				promotion_id bigint(20) unsigned NULL,
				customer_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				order_item_id bigint(20) unsigned NULL,
				coupon_id bigint(20) unsigned NULL,
				coupon_code varchar(255) NULL,
				status varchar(20) NOT NULL,
				order_status varchar(20) NULL,
				discount_amount decimal(26,8) NOT NULL DEFAULT 0,
				currency char(3) NOT NULL,
				reservation_key char(64) NOT NULL,
				reserved_until_gmt datetime NULL,
				reserved_at_gmt datetime NULL,
				consumed_at_gmt datetime NULL,
				released_at_gmt datetime NULL,
				restored_at_gmt datetime NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				metadata longtext NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY reservation_key (reservation_key),
				UNIQUE KEY order_campaign (order_id, campaign_id),
				KEY campaign_customer_status (campaign_id, customer_id, status),
				KEY customer_status (customer_id, status),
				KEY status_expiry (status, reserved_until_gmt),
				KEY campaign_consumed (campaign_id, consumed_at_gmt),
				KEY consumed_at_gmt (consumed_at_gmt),
				KEY restored_at_gmt (restored_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$decisions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				request_id varchar(64) NOT NULL,
				campaign_id bigint(20) unsigned NULL,
				promotion_id bigint(20) unsigned NULL,
				customer_id bigint(20) unsigned NULL,
				order_id bigint(20) unsigned NULL,
				coupon_id bigint(20) unsigned NULL,
				coupon_code varchar(255) NULL,
				context varchar(32) NOT NULL,
				decision varchar(20) NOT NULL,
				reason varchar(64) NOT NULL,
				customer_message text NULL,
				admin_explanation text NULL,
				metadata longtext NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY request_id (request_id),
				KEY campaign_created (campaign_id, created_at_gmt),
				KEY created_at_gmt (created_at_gmt),
				KEY customer_created (customer_id, created_at_gmt),
				KEY decision_reason (decision, reason),
				KEY order_id (order_id)
			) {$engine_and_character_set};",
			"CREATE TABLE {$credit_accounts} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				wp_user_id bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL,
				balance decimal(26,8) NOT NULL DEFAULT 0,
				lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_currency (wp_user_id, currency),
				KEY updated_at_gmt (updated_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$credit_transactions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				account_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				type varchar(32) NOT NULL,
				source varchar(64) NOT NULL,
				reference_key varchar(191) NOT NULL,
				amount decimal(26,8) NOT NULL,
				balance_after decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				description varchar(255) NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY source_reference (source, reference_key),
				KEY user_created (wp_user_id, created_at_gmt),
				KEY account_created (account_id, created_at_gmt),
				KEY type_created (type, created_at_gmt),
				KEY created_at_gmt (created_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$credit_reservations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				account_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL,
				amount decimal(26,8) NOT NULL,
				status varchar(20) NOT NULL,
				consumed_amount decimal(26,8) NOT NULL DEFAULT 0,
				restored_amount decimal(26,8) NOT NULL DEFAULT 0,
				consumption_transaction_id bigint(20) unsigned NULL,
				reserved_at_gmt datetime NOT NULL,
				consumed_at_gmt datetime NULL,
				released_at_gmt datetime NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY order_id (order_id),
				KEY account_status (account_id, status),
				KEY user_created (wp_user_id, reserved_at_gmt),
				KEY status_updated (status, updated_at_gmt),
				KEY consumed_at_gmt (consumed_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$administration_actions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				actor_user_id bigint(20) unsigned NOT NULL,
				customer_user_id bigint(20) unsigned NOT NULL,
				action varchar(64) NOT NULL,
				reference_key varchar(191) NOT NULL,
				subject_type varchar(32) NOT NULL,
				subject_id bigint(20) unsigned NULL,
				amount decimal(26,8) NULL,
				currency char(3) NULL,
				reason varchar(255) NOT NULL,
				metadata longtext NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY reference_key (reference_key),
				KEY customer_created (customer_user_id, created_at_gmt),
				KEY actor_created (actor_user_id, created_at_gmt),
				KEY action_created (action, created_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$spend_reward_rules} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				version int(10) unsigned NOT NULL,
				status varchar(20) NOT NULL,
				mode varchar(20) NOT NULL,
				cycle varchar(20) NOT NULL,
				threshold_amount decimal(26,8) NOT NULL,
				reward_amount decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				change_reason varchar(255) NOT NULL,
				created_by bigint(20) unsigned NOT NULL,
				starts_at_gmt datetime NOT NULL,
				ends_at_gmt datetime NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY version (version),
				KEY status_started (status, starts_at_gmt),
				KEY ended (ends_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$spend_reward_orders} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				rule_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				currency char(3) NOT NULL,
				gross_qualifying decimal(26,8) NOT NULL DEFAULT 0,
				refunded_qualifying decimal(26,8) NOT NULL DEFAULT 0,
				credit_funded decimal(26,8) NOT NULL DEFAULT 0,
				net_qualifying decimal(26,8) NOT NULL DEFAULT 0,
				is_qualifying tinyint(1) NOT NULL DEFAULT 0,
				order_status varchar(20) NOT NULL,
				paid_at_gmt datetime NULL,
				last_evaluated_at_gmt datetime NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY rule_order (rule_id, order_id),
				UNIQUE KEY order_id (order_id),
				KEY rule_customer (rule_id, customer_id),
				KEY customer_evaluated (customer_id, last_evaluated_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$spend_reward_progress} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				rule_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				qualifying_spend decimal(26,8) NOT NULL DEFAULT 0,
				qualifying_order_count int(10) unsigned NOT NULL DEFAULT 0,
				entitled_count int(10) unsigned NOT NULL DEFAULT 0,
				awarded_count int(10) unsigned NOT NULL DEFAULT 0,
				reversed_count int(10) unsigned NOT NULL DEFAULT 0,
				pending_recovery decimal(26,8) NOT NULL DEFAULT 0,
				lock_version bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY rule_customer (rule_id, customer_id),
				KEY customer_pending (customer_id, pending_recovery),
				KEY rule_updated (rule_id, updated_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$spend_reward_awards} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				progress_id bigint(20) unsigned NOT NULL,
				rule_id bigint(20) unsigned NOT NULL,
				customer_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				award_sequence int(10) unsigned NOT NULL,
				qualifying_order_id bigint(20) unsigned NOT NULL,
				amount decimal(26,8) NOT NULL,
				reversed_amount decimal(26,8) NOT NULL DEFAULT 0,
				status varchar(24) NOT NULL,
				grant_transaction_id bigint(20) unsigned NOT NULL,
				created_at_gmt datetime NOT NULL,
				updated_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY progress_sequence (progress_id, award_sequence),
				UNIQUE KEY rule_customer_sequence (rule_id, customer_id, award_sequence),
				KEY progress_status (progress_id, status),
				KEY customer_created (customer_id, created_at_gmt)
			) {$engine_and_character_set};",
			"CREATE TABLE {$spend_reward_recoveries} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				progress_id bigint(20) unsigned NOT NULL,
				award_id bigint(20) unsigned NULL,
				customer_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				action varchar(24) NOT NULL,
				amount decimal(26,8) NOT NULL,
				ledger_transaction_id bigint(20) unsigned NULL,
				actor_user_id bigint(20) unsigned NULL,
				reason varchar(255) NOT NULL,
				reference_key varchar(191) NOT NULL,
				created_at_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY reference_key (reference_key),
				KEY progress_created (progress_id, created_at_gmt),
				KEY customer_action (customer_id, action)
			) {$engine_and_character_set};",
		);

		return array_merge( $statements, AffiliateSchema::statements( $tables, $engine_and_character_set ) );
	}
}
