<?php
/**
 * Customer promotion administration REST controller.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Api;

use DomainException;
use InvalidArgumentException;
use PromoGuard\Administration\CustomerPromotionAdministrationRepository;
use PromoGuard\Credit\CreditAdjustmentRepository;
use PromoGuard\Customer\CustomerPromotionPolicy;
use PromoGuard\Support\Capabilities;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** Exposes bounded customer reads and audited promotion controls. */
final class CustomerPromotionController {
	// REST callbacks use typed signatures; focused summaries document their purpose.
	// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag
	private const REST_NAMESPACE = 'promoguard/v1';

	/** Configure customer administration dependencies. */
	public function __construct(
		private readonly CustomerPromotionAdministrationRepository $administration,
		private readonly CreditAdjustmentRepository $credits,
		private readonly CustomerPromotionPolicy $policy
	) {}

	/** Build the production controller. */
	public static function from_wordpress(): self {
		return new self(
			CustomerPromotionAdministrationRepository::from_wordpress(),
			CreditAdjustmentRepository::from_wordpress(),
			new CustomerPromotionPolicy()
		);
	}

	/** Register customer list, detail, adjustment, and access-control routes. */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/administration/customers',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'customers' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => $this->list_schema(),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/administration/customers/(?P<user_id>[\d]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'customer' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array( 'user_id' => $this->identifier_schema() ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/administration/customers/(?P<user_id>[\d]+)/credit-adjustments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'adjust_credit' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array_merge( array( 'user_id' => $this->identifier_schema() ), $this->adjustment_schema() ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/administration/customers/(?P<user_id>[\d]+)/controls',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_controls' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array_merge( array( 'user_id' => $this->identifier_schema() ), $this->control_schema() ),
			)
		);
	}

	/** Require reporting access for customer promotion data. */
	public function can_view(): bool {
		return current_user_can( Capabilities::VIEW_REPORTS );
	}

	/** Require the explicit customer promotion management capability for writes. */
	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE_CUSTOMER_PROMOTIONS );
	}

	/** Return a searchable, bounded customer page. */
	public function customers( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response(
				$this->administration->customers(
					(int) $request->get_param( 'page' ),
					(int) $request->get_param( 'per_page' ),
					(string) $request->get_param( 'search' )
				)
			)
		);
	}

	/** Return one customer promotion profile. */
	public function customer( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response(
				$this->administration->customer( (int) $request->get_param( 'user_id' ) )
			)
		);
	}

	/** Add or withdraw store credit while preserving an append-only ledger. */
	public function adjust_credit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$user_id = (int) $request->get_param( 'user_id' );
				$this->administration->assert_customer( $user_id );
				$action    = (string) $request->get_param( 'action' );
				$amount    = (string) $request->get_param( 'amount' );
				$currency  = (string) $request->get_param( 'currency' );
				$reason    = trim( (string) $request->get_param( 'reason' ) );
				$reference = 'admin:user:' . $user_id . ':' . trim( (string) $request->get_param( 'reference' ) );
				$result    = $this->credits->adjust( $user_id, $action, $amount, $currency, $reference, $reason );
				$audit_id  = $this->administration->record_action(
					get_current_user_id(),
					$user_id,
					'credit_' . $action,
					$reference,
					'store_credit',
					$result->transaction_id,
					$amount,
					strtoupper( $currency ),
					$reason,
					array(
						'created'       => $result->created,
						'balance_after' => $result->balance,
					)
				);

				return new WP_REST_Response(
					array(
						'created'        => $result->created,
						'balance'        => $result->balance,
						'transaction_id' => $result->transaction_id,
						'audit_id'       => $audit_id,
					),
					$result->created ? 201 : 200
				);
			}
		);
	}

	/** Suspend or resume store credit and campaign coupon redemption. */
	public function update_controls( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$user_id = (int) $request->get_param( 'user_id' );
				$this->administration->assert_customer( $user_id );
				$reason            = trim( (string) $request->get_param( 'reason' ) );
				$credit_blocked    = (bool) $request->get_param( 'store_credit_blocked' );
				$campaigns_blocked = (bool) $request->get_param( 'campaigns_blocked' );
				if ( ( $credit_blocked || $campaigns_blocked ) && '' === $reason ) {
					throw new InvalidArgumentException( 'A reason is required when suspending customer promotions.' );
				}

				$before    = $this->policy->snapshot( $user_id );
				$after     = $this->policy->update(
					$user_id,
					$credit_blocked,
					$campaigns_blocked,
					$reason,
					get_current_user_id()
				);
				$reference = 'control:user:' . $user_id . ':' . wp_generate_uuid4();
				$audit_id  = $this->administration->record_action(
					get_current_user_id(),
					$user_id,
					'promotion_controls_updated',
					$reference,
					'customer',
					$user_id,
					null,
					null,
					$reason,
					array(
						'before' => $before,
						'after'  => $after,
					)
				);

				return new WP_REST_Response(
					array(
						'controls' => $after,
						'audit_id' => $audit_id,
					)
				);
			}
		);
	}

	/** Execute one operation with safe client-facing errors. */
	private function respond( callable $operation ): WP_REST_Response|WP_Error {
		try {
			return $operation();
		} catch ( DomainException | InvalidArgumentException | RuntimeException $exception ) {
			return new WP_Error( 'promoguard_invalid_customer_action', $exception->getMessage(), array( 'status' => 400 ) );
		} catch ( Throwable $exception ) {
			do_action( 'promoguard_rest_error', $exception );
			return new WP_Error(
				'promoguard_server_error',
				__( 'PromoGuard could not complete the customer promotion request.', 'promoguard-for-woocommerce' ),
				array( 'status' => 500 )
			);
		}
	}

	/**
	 * Return the shared positive WordPress user identifier schema.
	 *
	 * @return array<string,mixed>
	 */
	private function identifier_schema(): array {
		return array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
	}

	/**
	 * Return customer list filters.
	 *
	 * @return array<string,mixed>
	 */
	private function list_schema(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 20,
				'minimum' => 1,
				'maximum' => 100,
			),
			'search'   => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 100,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Return store-credit adjustment input.
	 *
	 * @return array<string,mixed>
	 */
	private function adjustment_schema(): array {
		return array(
			'action'    => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array( 'grant', 'withdraw' ),
			),
			'amount'    => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,8})?$',
			),
			'currency'  => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^[A-Za-z]{3}$',
			),
			'reference' => array(
				'type'              => 'string',
				'required'          => true,
				'minLength'         => 1,
				'maxLength'         => 150,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'reason'    => array(
				'type'              => 'string',
				'required'          => true,
				'minLength'         => 1,
				'maxLength'         => 255,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Return customer access control input.
	 *
	 * @return array<string,mixed>
	 */
	private function control_schema(): array {
		return array(
			'store_credit_blocked' => array(
				'type'     => 'boolean',
				'required' => true,
			),
			'campaigns_blocked'    => array(
				'type'     => 'boolean',
				'required' => true,
			),
			'reason'               => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 255,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}
}
