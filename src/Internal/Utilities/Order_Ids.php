<?php

namespace Automattic\WooCommerce_Subscriptions\Internal\Utilities;

/**
 * Validation for order IDs read from untrusted sources, such as stored caches and filter results.
 *
 * @internal This class may be modified, moved or removed in future releases.
 */
class Order_Ids {

	/**
	 * Checks whether a value is the canonical form of a positive order ID.
	 *
	 * Accepts positive integers and their exact decimal string form ("123"). Rejects anything a cast would
	 * have to reinterpret ("12abc", "-5", "007", " 5", "1.0", floats, booleans), so a malformed value can
	 * never be silently coerced into a different, valid-looking order ID.
	 *
	 * @param mixed $value The value to check.
	 *
	 * @return bool
	 */
	public static function is_valid( $value ): bool {
		if ( is_int( $value ) ) {
			return $value > 0;
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		$int_value = (int) $value;

		return $int_value > 0 && (string) $int_value === $value;
	}

	/**
	 * Keeps only valid order IDs from a list and converts them to integers.
	 *
	 * Array keys are preserved.
	 *
	 * @param array $values The values to filter.
	 *
	 * @return int[]
	 */
	public static function filter_valid( array $values ): array {
		return array_map( 'intval', array_filter( $values, array( self::class, 'is_valid' ) ) );
	}

	/**
	 * Checks whether a value is an array whose every element is a valid order ID.
	 *
	 * An empty array is a valid list.
	 *
	 * @param mixed $value The value to check.
	 *
	 * @return bool
	 */
	public static function is_valid_list( $value ): bool {
		return is_array( $value ) && count( self::filter_valid( $value ) ) === count( $value );
	}
}
