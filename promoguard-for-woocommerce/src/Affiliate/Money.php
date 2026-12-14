<?php
/**
 * Exact signed decimal arithmetic for affiliate accounting.
 *
 * @package PromoGuard
 */

namespace PromoGuard\Affiliate;

use InvalidArgumentException;

/** Performs eight-decimal arithmetic without converting money through floats. */
final class Money {
	private const SCALE            = 8;
	private const MAX_WHOLE_DIGITS = 18;

	public static function normalize( string $amount ): string {
		$amount = trim( $amount );
		if ( 1 !== preg_match( '/^-?(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,8})?$/', $amount ) ) {
			throw new InvalidArgumentException( 'Amount must be a decimal with at most eighteen whole and eight fractional digits.' );
		}
		$negative = str_starts_with( $amount, '-' );
		$unsigned = $negative ? substr( $amount, 1 ) : $amount;
		$parts    = explode( '.', $unsigned, 2 );
		$fraction = rtrim( $parts[1] ?? '', '0' );
		$unsigned = '' === $fraction ? $parts[0] : $parts[0] . '.' . $fraction;
		return $negative && '0' !== $unsigned ? '-' . $unsigned : $unsigned;
	}

	public static function compare( string $left, string $right ): int {
		$left  = self::signed_scaled( $left );
		$right = self::signed_scaled( $right );
		if ( $left['negative'] !== $right['negative'] ) {
			return $left['negative'] ? -1 : 1;
		}
		$result = strcmp( $left['digits'], $right['digits'] );
		return $left['negative'] ? -$result : $result;
	}

	public static function add( string $left, string $right ): string {
		$a = self::signed_scaled( $left );
		$b = self::signed_scaled( $right );
		if ( $a['negative'] === $b['negative'] ) {
			return self::from_scaled( self::add_digits( $a['digits'], $b['digits'] ), $a['negative'] );
		}
		$comparison = strcmp( $a['digits'], $b['digits'] );
		if ( 0 === $comparison ) {
			return '0';
		}
		$larger  = $comparison > 0 ? $a : $b;
		$smaller = $comparison > 0 ? $b : $a;
		return self::from_scaled( self::subtract_digits( $larger['digits'], $smaller['digits'] ), $larger['negative'] );
	}

	public static function subtract( string $left, string $right ): string {
		return self::add( $left, self::negate( $right ) );
	}

	public static function negate( string $amount ): string {
		$amount = self::normalize( $amount );
		return '0' === $amount ? '0' : ( str_starts_with( $amount, '-' ) ? substr( $amount, 1 ) : '-' . $amount );
	}

	/** Return the smaller normalized value. */
	public static function minimum( string $left, string $right ): string {
		return self::compare( $left, $right ) <= 0 ? self::normalize( $left ) : self::normalize( $right );
	}

	/** Multiply two non-negative values and round half-up to eight decimals. */
	public static function multiply( string $left, string $right, int $additional_divisor_power = 0 ): string {
		if ( self::compare( $left, '0' ) < 0 || self::compare( $right, '0' ) < 0 || $additional_divisor_power < 0 ) {
			throw new InvalidArgumentException( 'Affiliate multiplication accepts non-negative values and divisors.' );
		}
		$a       = self::trim_or_zero( self::signed_scaled( $left )['digits'] );
		$b       = self::trim_or_zero( self::signed_scaled( $right )['digits'] );
		$product = array_fill( 0, strlen( $a ) + strlen( $b ), 0 );
		for ( $i = strlen( $a ) - 1; $i >= 0; --$i ) {
			for ( $j = strlen( $b ) - 1; $j >= 0; --$j ) {
				$position              = $i + $j + 1;
				$product[ $position ] += (int) $a[ $i ] * (int) $b[ $j ];
			}
		}
		for ( $i = count( $product ) - 1; $i > 0; --$i ) {
			$product[ $i - 1 ] += intdiv( $product[ $i ], 10 );
			$product[ $i ]     %= 10;
		}
		$digits = self::trim_or_zero( implode( '', $product ) );
		$shift  = self::SCALE + $additional_divisor_power;
		$digits = self::divide_power_of_ten( $digits, $shift );
		return self::from_scaled( str_pad( $digits, self::MAX_WHOLE_DIGITS + self::SCALE, '0', STR_PAD_LEFT ), false );
	}

	/** Round a normalized amount to a currency precision between zero and eight. */
	public static function round( string $amount, int $precision ): string {
		$precision = max( 0, min( self::SCALE, $precision ) );
		$value     = self::signed_scaled( $amount );
		$remove    = self::SCALE - $precision;
		if ( 0 === $remove ) {
			return self::normalize( $amount );
		}
		$digits = self::divide_power_of_ten( self::trim_or_zero( $value['digits'] ), $remove ) . str_repeat( '0', $remove );
		return self::from_scaled( str_pad( $digits, self::MAX_WHOLE_DIGITS + self::SCALE, '0', STR_PAD_LEFT ), $value['negative'] );
	}

	/** @return array{negative: bool, digits: string} */
	private static function signed_scaled( string $amount ): array {
		$amount   = self::normalize( $amount );
		$negative = str_starts_with( $amount, '-' );
		$amount   = $negative ? substr( $amount, 1 ) : $amount;
		$parts    = explode( '.', $amount, 2 );
		$digits   = str_pad( $parts[0] . str_pad( $parts[1] ?? '', self::SCALE, '0' ), self::MAX_WHOLE_DIGITS + self::SCALE, '0', STR_PAD_LEFT );
		return array(
			'negative' => $negative,
			'digits'   => $digits,
		);
	}

	private static function from_scaled( string $digits, bool $negative ): string {
		$digits   = str_pad( ltrim( $digits, '0' ), self::SCALE + 1, '0', STR_PAD_LEFT );
		$position = strlen( $digits ) - self::SCALE;
		$value    = substr( $digits, 0, $position ) . '.' . substr( $digits, $position );
		$value    = self::normalize( $value );
		return $negative && '0' !== $value ? '-' . $value : $value;
	}

	private static function add_digits( string $left, string $right ): string {
		$width = max( strlen( $left ), strlen( $right ) );
		$left  = str_pad( $left, $width, '0', STR_PAD_LEFT );
		$right = str_pad( $right, $width, '0', STR_PAD_LEFT );
		$carry = 0;
		$sum   = '';
		for ( $i = $width - 1; $i >= 0; --$i ) {
			$value = (int) $left[ $i ] + (int) $right[ $i ] + $carry;
			$sum   = (string) ( $value % 10 ) . $sum;
			$carry = intdiv( $value, 10 );
		}
		return $carry > 0 ? (string) $carry . $sum : $sum;
	}

	private static function subtract_digits( string $left, string $right ): string {
		$right  = str_pad( $right, strlen( $left ), '0', STR_PAD_LEFT );
		$borrow = 0;
		$result = '';
		for ( $i = strlen( $left ) - 1; $i >= 0; --$i ) {
			$value  = (int) $left[ $i ] - (int) $right[ $i ] - $borrow;
			$borrow = $value < 0 ? 1 : 0;
			$result = (string) ( $value < 0 ? $value + 10 : $value ) . $result;
		}
		return $result;
	}

	/** Drop decimal digits with half-up rounding. */
	private static function divide_power_of_ten( string $digits, int $power ): string {
		if ( 0 === $power ) {
			return $digits;
		}
		$digits = str_pad( $digits, $power + 1, '0', STR_PAD_LEFT );
		$cut    = strlen( $digits ) - $power;
		$whole  = substr( $digits, 0, $cut );
		if ( (int) $digits[ $cut ] >= 5 ) {
			$whole = self::add_digits( $whole, '1' );
		}
		return self::trim_or_zero( $whole );
	}

	/** Remove insignificant leading zeroes without returning an empty string. */
	private static function trim_or_zero( string $digits ): string {
		$trimmed = ltrim( $digits, '0' );
		return '' === $trimmed ? '0' : $trimmed;
	}
}
