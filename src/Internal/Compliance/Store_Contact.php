<?php
/**
 * The store's contact details, as shown to subscribers.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Compliance;

use WC_Email;

/**
 * Gives the address subscribers should write to about their subscription.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Store_Contact {

	/**
	 * Get the store's contact email address.
	 *
	 * This is WooCommerce's "Reply-to" address when the store has turned it on and set a valid one,
	 * and otherwise its "From" address. On WooCommerce versions before 10.4, which have no Reply-to setting,
	 * it is the From address. WooCommerce stores these in the woocommerce_email_reply_to_enabled
	 * ('yes' or 'no', default 'no'), woocommerce_email_reply_to_address and woocommerce_email_from_address
	 * options.
	 *
	 * Pass the email being sent when there is one. The addresses are then read through its getters,
	 * which apply WooCommerce's woocommerce_email_reply_to_enabled, woocommerce_email_reply_to_address and
	 * woocommerce_email_from_address filters, so the address matches the Reply-to and From headers
	 * WooCommerce sends with that email. Without an email, the options are read directly.
	 *
	 * @param WC_Email|null $email Optional. The email the address is shown in.
	 *
	 * @return string The address, or an empty string when neither address is a valid email address.
	 */
	public static function get_email_address( $email = null ): string {
		if ( $email instanceof WC_Email ) {
			// WooCommerce added Reply-to in 10.4. Before that, its emails have only the From address.
			$has_reply_to = is_callable( array( $email, 'get_reply_to_enabled' ) ) && is_callable( array( $email, 'get_reply_to_address' ) );
			// @phpstan-ignore method.notFound (the WooCommerce stubs PHPStan reads predate 10.4)
			$reply_to_enabled = $has_reply_to && (bool) $email->get_reply_to_enabled();
			// @phpstan-ignore method.notFound
			$reply_to = $has_reply_to ? (string) $email->get_reply_to_address() : '';
			$from     = (string) $email->get_from_address();
		} else {
			$reply_to_enabled = 'yes' === get_option( 'woocommerce_email_reply_to_enabled', 'no' );
			$reply_to         = sanitize_email( (string) get_option( 'woocommerce_email_reply_to_address', '' ) );
			$from             = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );
		}

		if ( $reply_to_enabled && is_email( $reply_to ) ) {
			return $reply_to;
		}

		return is_email( $from ) ? $from : '';
	}
}
