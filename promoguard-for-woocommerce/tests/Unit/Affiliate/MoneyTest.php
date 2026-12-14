<?php
/** Tests for exact signed affiliate accounting. @package PromoGuard */

namespace PromoGuard\Tests\Unit\Affiliate;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PromoGuard\Affiliate\Money;

/** Covers values used by commission, refund, and withdrawal ledgers. */
final class MoneyTest extends TestCase {
	#[DataProvider( 'normalization_cases' )]
	public function test_normalization( string $input, string $expected ): void {
		self::assertSame( $expected, Money::normalize( $input ) );
	}

	public static function normalization_cases(): array {
		return array(
			'positive'      => array( '100.50000000', '100.5' ),
			'negative'      => array( '-0.25000000', '-0.25' ),
			'negative zero' => array( '-0.000', '0' ),
			'maximum'       => array( '999999999999999999.99999999', '999999999999999999.99999999' ),
		);
	}

	public function test_signed_arithmetic_is_exact(): void {
		self::assertSame( '9.85', Money::add( '10', '-0.15' ) );
		self::assertSame( '-2.5', Money::subtract( '1', '3.5' ) );
		self::assertSame( '0', Money::add( '-12.345', '12.345' ) );
		self::assertSame( -1, Money::compare( '-0.01', '0' ) );
	}

	public function test_multiplication_and_rounding_use_half_up(): void {
		self::assertSame( '12.345', Money::multiply( '123.45', '10', 2 ) );
		self::assertSame( '12.35', Money::round( '12.345', 2 ) );
		self::assertSame( '-12.35', Money::round( '-12.345', 2 ) );
	}

	public function test_unsafe_notation_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		Money::normalize( '1e6' );
	}
}
