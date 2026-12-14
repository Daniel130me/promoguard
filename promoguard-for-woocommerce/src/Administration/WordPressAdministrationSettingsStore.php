<?php
/**
 * WordPress administration settings persistence.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Administration;

use PromoGuard\Credit\StoreCreditSettings;
use PromoGuard\Support\Options;
use PromoGuard\SignupBonus\SignupBonusRules;
use PromoGuard\SpendReward\SpendRewardRule;
use PromoGuard\SpendReward\SpendRewardRuleRepository;
use RuntimeException;

/** Reads health metadata and writes explicit uninstall-cleanup consent. */
final class WordPressAdministrationSettingsStore implements AdministrationSettingsStore {
	/**
	 * Immutable spend-reward rule persistence.
	 *
	 * @var SpendRewardRuleRepository
	 */
	private readonly SpendRewardRuleRepository $spend_rewards;

	/**
	 * Configure site-scoped versioned spend-reward persistence.
	 *
	 * @param SpendRewardRuleRepository|null $spend_rewards Optional injected repository.
	 */
	public function __construct( ?SpendRewardRuleRepository $spend_rewards = null ) {
		$this->spend_rewards = $spend_rewards ?? SpendRewardRuleRepository::from_wordpress();
	}

	/** Build the settings store with site-scoped spend-reward persistence. */
	public static function from_wordpress(): self {
		return new self( SpendRewardRuleRepository::from_wordpress() );
	}

	/** {@inheritDoc} */
	public function current(): array {
		$settings     = get_option( Options::SETTINGS, Options::default_settings() );
		$settings     = is_array( $settings ) ? $settings : Options::default_settings();
		$health       = $settings['storage_engine_supported'] ?? null;
		$checked      = $settings['storage_engine_checked_at_gmt'] ?? null;
		$signup_bonus = get_option( Options::SIGNUP_BONUS_RULES, SignupBonusRules::defaults()->to_array() );
		$signup_bonus = SignupBonusRules::from_array( is_array( $signup_bonus ) ? $signup_bonus : array() );
		$store_credit = get_option( Options::STORE_CREDIT_SETTINGS, StoreCreditSettings::defaults()->to_array() );
		$store_credit = StoreCreditSettings::from_array( is_array( $store_credit ) ? $store_credit : array() );
		$spend_reward = $this->spend_rewards->latest();

		return array(
			'delete_data_on_uninstall'      => true === get_option( Options::DELETE_DATA_ON_UNINSTALL, false ),
			'storage_engine_supported'      => is_bool( $health ) ? $health : null,
			'storage_engine_checked_at_gmt' => is_string( $checked ) && '' !== $checked ? $checked : null,
			'signup_bonus'                  => $signup_bonus->to_array(),
			'store_credit'                  => $store_credit->to_array(),
			'spend_reward'                  => null !== $spend_reward ? $spend_reward->to_settings() : array(
				'enabled'            => false,
				'minimum_spend'      => '100',
				'reward_amount'      => '5',
				'qualification_mode' => SpendRewardRule::MODE_CUMULATIVE,
				'reward_cycle'       => SpendRewardRule::CYCLE_ONE_TIME,
				'currency'           => strtoupper( (string) get_woocommerce_currency() ),
				'rule_id'            => null,
				'version'            => null,
				'activated_at_gmt'   => null,
			),
		);
	}

	/**
	 * Persist explicit uninstall consent and standalone signup campaign rules.
	 *
	 * @param bool                     $delete_data_on_uninstall Whether uninstall may delete plugin-owned data.
	 * @param SignupBonusRules         $signup_bonus             Validated signup campaign rules.
	 * @throws RuntimeException When an option cannot be saved.
	 * @param StoreCreditSettings      $store_credit          Validated redemption settings.
	 * @param array<string,mixed>|null $spend_reward Optional replacement spend-reward configuration.
	 */
	public function save( bool $delete_data_on_uninstall, SignupBonusRules $signup_bonus, StoreCreditSettings $store_credit, ?array $spend_reward = null ): void {
		$updated = update_option(
			Options::DELETE_DATA_ON_UNINSTALL,
			$delete_data_on_uninstall,
			false
		);

		$current = true === get_option( Options::DELETE_DATA_ON_UNINSTALL, false );
		if ( ! $updated && $current !== $delete_data_on_uninstall ) {
			throw new RuntimeException( 'Administration settings could not be saved.' );
		}

		$rules         = $signup_bonus->to_array();
		$updated       = update_option( Options::SIGNUP_BONUS_RULES, $rules, false );
		$current_rules = get_option( Options::SIGNUP_BONUS_RULES, array() );
		if ( ! $updated && $current_rules !== $rules ) {
			throw new RuntimeException( 'Signup-bonus settings could not be saved.' );
		}

		$redemption         = $store_credit->to_array();
		$updated            = update_option( Options::STORE_CREDIT_SETTINGS, $redemption, false );
		$current_redemption = get_option( Options::STORE_CREDIT_SETTINGS, array() );
		if ( ! $updated && $current_redemption !== $redemption ) {
			throw new RuntimeException( 'Store-credit settings could not be saved.' );
		}

		if ( null !== $spend_reward ) {
			$this->spend_rewards->replace( $spend_reward, get_current_user_id() );
		}
	}
}
