<?php
/**
 * Shared subscription metadata handling for the REST controllers.
 *
 * @package WooCommerce Subscriptions
 * @since   9.5.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps derived related-order caches out of generic REST metadata writes.
 *
 * The v2 and v3 controllers extend separate WooCommerce order controllers.
 * Ordinary custom metadata, including gateway keys starting with an underscore,
 * remains writable through their existing metadata API.
 */
trait WCS_REST_Subscription_Meta {

	/**
	 * Updates custom metadata without accepting derived related-order cache keys.
	 *
	 * @param WC_Subscription $subscription Subscription being updated.
	 * @param mixed           $metadata     Requested metadata entries.
	 */
	private function update_subscription_meta_data( $subscription, $metadata ) {
		if ( ! is_array( $metadata ) ) {
			return;
		}

		foreach ( $metadata as $meta ) {
			if ( ! is_array( $meta ) || ! isset( $meta['key'] ) || ! is_string( $meta['key'] ) || ! array_key_exists( 'value', $meta ) ) {
				continue;
			}

			// Check the requested key even when an existing metadata ID is supplied.
			if ( preg_match( '/^_subscription_.+_order_ids_cache$/iD', $meta['key'] ) ) {
				continue;
			}

			$subscription->update_meta_data( $meta['key'], $meta['value'], isset( $meta['id'] ) ? $meta['id'] : '' );
		}
	}
}
