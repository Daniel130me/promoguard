<?php
/**
 * Business-report route schema tests.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use PromoGuard\Api\BusinessReportRouteSchema;

/** Covers bounded pagination, currency, and cursor inputs. */
final class BusinessReportRouteSchemaTest extends TestCase {
	/** Shared filters expose validated reporting dimensions. */
	public function test_shared_filters_include_currency_campaign_and_customer(): void {
		$schema = BusinessReportRouteSchema::filters();

		self::assertSame( '^[A-Za-z]{3}$', $schema['currency']['pattern'] );
		self::assertSame( 1, $schema['campaign_id']['minimum'] );
		self::assertSame( 1, $schema['customer_id']['minimum'] );
	}

	/** Activity and customer pages have hard server-side limits. */
	public function test_paginated_routes_are_bounded(): void {
		self::assertSame( 100, BusinessReportRouteSchema::activity()['limit']['maximum'] );
		self::assertSame( 50, BusinessReportRouteSchema::customers()['per_page']['maximum'] );
		self::assertSame( 512, BusinessReportRouteSchema::activity()['cursor']['maxLength'] );
	}
}
