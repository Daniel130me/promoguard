<?php
/**
 * Capability-protected spend-reward reporting and recovery REST API.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Api;

use PromoGuard\Administration\CustomerPromotionAdministrationRepository;
use PromoGuard\SpendReward\SpendRewardAccountingRepository;
use PromoGuard\SpendReward\SpendRewardReadRepository;
use PromoGuard\Support\Capabilities;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** Exposes bounded reporting and permanently audited debt actions. */
final class SpendRewardController {
	// Typed REST callbacks and focused summaries document this closed API.
	// phpcs:disable Squiz.Commenting.FunctionComment, Generic.Commenting.DocComment.MissingShort
	private const REST_NAMESPACE = 'promoguard/v1';

	public function __construct(
		private readonly SpendRewardReadRepository $read,
		private readonly SpendRewardAccountingRepository $accounting,
		private readonly CustomerPromotionAdministrationRepository $administration
	) {}

	public static function from_wordpress(): self {
		return new self( SpendRewardReadRepository::from_wordpress(), SpendRewardAccountingRepository::from_wordpress(), CustomerPromotionAdministrationRepository::from_wordpress() );
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/reports/spend-rewards',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/administration/customers/(?P<user_id>[\d]+)/spend-reward',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'customer' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array( 'user_id' => $this->user_schema() ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resolve' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'user_id' => $this->user_schema(),
						'action'  => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'recover', 'waive' ),
						),
						'reason'  => array(
							'type'              => 'string',
							'required'          => true,
							'minLength'         => 1,
							'maxLength'         => 255,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	public function can_view(): bool {
		return current_user_can( Capabilities::VIEW_REPORTS ); }
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE_CUSTOMER_PROMOTIONS ); }

	public function summary(): WP_REST_Response {
		return new WP_REST_Response( array( 'currencies' => $this->read->summary() ) ); }

	public function customer( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn () => new WP_REST_Response( $this->read->customer( (int) $request['user_id'] ) ) );
	}

	public function resolve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$user_id = (int) $request['user_id'];
				$this->administration->assert_customer( $user_id );
				$action = (string) $request['action'];
				$reason = trim( (string) $request['reason'] );
				$result = $this->accounting->resolve_recovery( $user_id, $action, $reason, get_current_user_id() );
				$this->administration->record_action( get_current_user_id(), $user_id, 'spend_reward_' . $action, 'spend-reward:' . $action . ':' . wp_generate_uuid4(), 'spend_reward_recovery', null, null, null, $reason, $result );
				return new WP_REST_Response( $result );
			}
		);
	}

	private function respond( callable $operation ): WP_REST_Response|WP_Error {
		try {
			return $operation(); } catch ( Throwable $exception ) {
			do_action( 'promoguard_rest_error', $exception );
			return new WP_Error( 'promoguard_spend_reward_error', $exception->getMessage(), array( 'status' => 400 ) );
			}
	}

	/** @return array<string,mixed> */
	private function user_schema(): array {
		return array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		); }
}
