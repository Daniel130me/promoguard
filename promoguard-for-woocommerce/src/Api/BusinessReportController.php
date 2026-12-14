<?php
/**
 * Business reporting REST controller.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Api;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PromoGuard\Analytics\WooCommerceOrderProvider;
use PromoGuard\Reporting\BusinessOrderRevenueCalculator;
use PromoGuard\Reporting\BusinessReportFilter;
use PromoGuard\Reporting\BusinessReportProvider;
use PromoGuard\Reporting\BusinessReportRepository;
use PromoGuard\Reporting\BusinessReportService;
use PromoGuard\Reporting\CachedBusinessReportProvider;
use PromoGuard\Support\Capabilities;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** Exposes clear, currency-safe reports over PromoGuard's indexed ledgers. */
final class BusinessReportController {
	private const DEFAULT_DAYS   = 30;
	private const REST_NAMESPACE = 'promoguard/v1';

	/**
	 * Configure cached summaries and direct paginated reports.
	 *
	 * @param BusinessReportProvider   $reports    Cached summary provider.
	 * @param BusinessReportRepository $repository Indexed report repository.
	 */
	public function __construct(
		private readonly BusinessReportProvider $reports,
		private readonly BusinessReportRepository $repository
	) {}

	/** Build the controller for the active WordPress site. */
	public static function from_wordpress(): self {
		$repository = BusinessReportRepository::from_wordpress();
		$service    = new BusinessReportService(
			$repository,
			new BusinessOrderRevenueCalculator( $repository, new WooCommerceOrderProvider() )
		);

		return new self( new CachedBusinessReportProvider( $service ), $repository );
	}

	/** Register all read-only report routes. */
	public function register_routes(): void {
		$this->route( '/reports/summary', 'summary', BusinessReportRouteSchema::filters() );
		$this->route( '/reports/customers', 'customers', BusinessReportRouteSchema::customers() );
		$this->route( '/reports/activity', 'activity', BusinessReportRouteSchema::activity() );
		$this->route( '/reports/data-health', 'health', array() );
	}

	/** Require the dedicated reporting capability. */
	public function can_view_reports(): bool {
		return current_user_can( Capabilities::VIEW_REPORTS );
	}

	/**
	 * Return the business summary.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function summary( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn(): array => $this->reports->summary( $this->filter( $request ) ) );
	}

	/**
	 * Return a customer-performance page.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function customers( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			fn(): array => $this->repository->customers(
				$this->filter( $request ),
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' )
			)
		);
	}

	/**
	 * Return a unified activity page.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function activity( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): array {
				$result           = $this->repository->activity( $this->filter( $request ), $this->cursor( $request ), (int) $request->get_param( 'limit' ) );
				$result['cursor'] = null === $result['cursor'] ? null : $this->encode_cursor( $result['cursor'] );

				return $result;
			}
		);
	}

	/** Return report data-coverage facts. */
	public function health(): WP_REST_Response|WP_Error {
		return $this->respond( fn(): array => $this->repository->health() );
	}

	/**
	 * Register one protected read-only route.
	 *
	 * @param string              $path     REST path.
	 * @param string              $callback Controller method.
	 * @param array<string,mixed> $args     Validated route arguments.
	 */
	private function route( string $path, string $callback, array $args ): void {
		if ( ! $path ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			$path,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( $this, 'can_view_reports' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Map report exceptions to stable REST responses.
	 *
	 * @param callable $callback Report operation returning a report array.
	 */
	private function respond( callable $callback ): WP_REST_Response|WP_Error {
		try {
			return new WP_REST_Response( $callback() );
		} catch ( DomainException $exception ) {
			return new WP_Error( 'promoguard_invalid_request', $exception->getMessage(), array( 'status' => 400 ) );
		} catch ( Throwable $exception ) {
			$request_id = wp_generate_uuid4();
			do_action( 'promoguard_rest_error', $exception, $request_id );

			return new WP_Error(
				'promoguard_server_error',
				__( 'PromoGuard could not load this report. Try again or contact support with the request ID.', 'promoguard-for-woocommerce' ),
				array(
					'status'     => 500,
					'request_id' => $request_id,
				)
			);
		}
	}

	/**
	 * Build a bounded report filter with a 30-day default.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	private function filter( WP_REST_Request $request ): BusinessReportFilter {
		$gmt      = new DateTimeZone( 'UTC' );
		$end      = $this->date( $request->get_param( 'ends_at_gmt' ) ) ?? new DateTimeImmutable( 'now', $gmt );
		$start    = $this->date( $request->get_param( 'starts_at_gmt' ) ) ?? $end->modify( '-' . self::DEFAULT_DAYS . ' days' );
		$currency = $request->get_param( 'currency' );

		return new BusinessReportFilter(
			$start,
			$end,
			is_string( $currency ) && '' !== $currency ? strtoupper( $currency ) : null,
			$this->positive_id( $request->get_param( 'campaign_id' ) ),
			$this->positive_id( $request->get_param( 'customer_id' ) )
		);
	}

	/**
	 * Parse an optional ISO date and normalize it to UTC.
	 *
	 * @param mixed $value Request value.
	 * @throws DomainException When the value is not a date string.
	 */
	private function date( mixed $value ): ?DateTimeImmutable {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			throw new DomainException( 'Report dates must be ISO 8601 strings.' );
		}

		try {
			return ( new DateTimeImmutable( $value ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		} catch ( \Exception $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is diagnostic context and the message is fixed.
			throw new DomainException( 'Report dates must be valid ISO 8601 values.', 0, $exception );
		}
	}

	/**
	 * Normalize one optional positive identifier.
	 *
	 * @param mixed $value Request value.
	 */
	private function positive_id( mixed $value ): ?int {
		return null === $value || '' === $value ? null : (int) $value;
	}

	/**
	 * Decode and validate an opaque activity cursor.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array{event_at:string,source_rank:int,event_id:int}|null
	 * @throws DomainException When the cursor is malformed.
	 */
	private function cursor( WP_REST_Request $request ): ?array {
		$value = $request->get_param( 'cursor' );
		if ( null === $value || '' === $value ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64url provides an opaque pagination cursor, not executable content.
		$decoded = json_decode( (string) base64_decode( strtr( (string) $value, '-_', '+/' ), true ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['event_at'], $decoded['source_rank'], $decoded['event_id'] ) ) {
			throw new DomainException( 'The activity cursor is invalid.' );
		}

		return array(
			'event_at'    => (string) $decoded['event_at'],
			'source_rank' => (int) $decoded['source_rank'],
			'event_id'    => (int) $decoded['event_id'],
		);
	}

	/**
	 * Encode an activity cursor for the next request.
	 *
	 * @param array{event_at:string,source_rank:int,event_id:int} $cursor Internal event cursor.
	 */
	private function encode_cursor( array $cursor ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url provides an opaque pagination cursor, not code obfuscation.
		return rtrim( strtr( base64_encode( (string) wp_json_encode( $cursor ) ), '+/', '-_' ), '=' );
	}
}
