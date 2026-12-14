<?php
/**
 * Business-report REST schemas.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Api;

/** Centralizes bounded report inputs for consistent validation. */
final class BusinessReportRouteSchema {
	private const MAX_PAGE_SIZE = 100;

	/**
	 * Return shared report filter arguments.
	 *
	 * @return array<string,mixed>
	 */
	public static function filters(): array {
		$date = array(
			'type'     => 'string',
			'required' => false,
			'format'   => 'date-time',
		);

		return array(
			'starts_at_gmt' => $date,
			'ends_at_gmt'   => $date,
			'currency'      => array(
				'type'     => 'string',
				'required' => false,
				'pattern'  => '^[A-Za-z]{3}$',
			),
			'campaign_id'   => array(
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 1,
			),
			'customer_id'   => array(
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 1,
			),
		);
	}

	/**
	 * Return customer-report arguments.
	 *
	 * @return array<string,mixed>
	 */
	public static function customers(): array {
		return array_merge(
			self::filters(),
			array(
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
					'maximum' => 1000,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 25,
					'minimum' => 1,
					'maximum' => 50,
				),
			)
		);
	}

	/**
	 * Return activity-report arguments.
	 *
	 * @return array<string,mixed>
	 */
	public static function activity(): array {
		return array_merge(
			self::filters(),
			array(
				'cursor' => array(
					'type'      => 'string',
					'required'  => false,
					'maxLength' => 512,
				),
				'limit'  => array(
					'type'    => 'integer',
					'default' => 50,
					'minimum' => 1,
					'maximum' => self::MAX_PAGE_SIZE,
				),
			)
		);
	}
}
