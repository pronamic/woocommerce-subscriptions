<?php
/**
 * Handles initial payment through the cart for pending/on-hold subscription groups.
 *
 * @package WooCommerce Subscriptions
 * @subpackage WCS_Cart_Initial_Payment
 * @category Class
 * @author Prospress
 * @since 1.0.0 - Migrated from WooCommerce Subscriptions v2.0
 */

use Automattic\WooCommerce_Subscriptions\Internal\Checkout\Parent_Order_Retry;

class WCS_Cart_Initial_Payment extends WCS_Cart_Renewal {

	/* The flag used to indicate if a cart item is for a initial payment */
	public $cart_item_key = 'subscription_initial_payment';

	/**
	 * Bootstraps the class and hooks required actions & filters.
	 *
	 * @since 1.0.0 - Migrated from WooCommerce Subscriptions v2.0
	 */
	public function __construct() {
		$this->setup_hooks();

		// When an order is paid for via checkout, ensure a new order isn't created due to mismatched cart hashes
		add_filter( 'woocommerce_create_order', array( &$this, 'update_cart_hash' ), 10, 1 );
		// Apply initial discounts when there is a pending initial order
		add_action( 'woocommerce_setup_cart_for_subscription_initial_payment', array( $this, 'setup_discounts' ) );

		// Initialise the stock manager.
		WCS_Initial_Cart_Stock_Manager::attach_callbacks();
	}

	/**
	 * Set up a pending/on-hold initial group for delayed payment through the cart.
	 *
	 * Switch parents keep native switch/saved-order payment. Active or ended groups are refused before setup;
	 * completed reconstruction is validated before restoring the parent association and cart hash.
	 *
	 * @since 1.0.0 - Migrated from WooCommerce Subscriptions v2.0
	 */
	public function maybe_setup_cart() {
		global $wp;

		if ( ! isset( $_GET['pay_for_order'] ) || ! isset( $_GET['key'] ) || ! isset( $wp->query_vars['order-pay'] ) ) {
			return;
		}

		// Pay for existing order.
		// sanitize_text_field() returns '' for array input, which hash_equals() would otherwise reject.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key checked below is this flow's authorization control.
		$order_key = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		$order_id  = absint( $wp->query_vars['order-pay'] );
		$order     = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), $order_key ) || ! $order->has_status( array( 'pending', 'failed' ) ) || ! wcs_order_contains_subscription( $order, 'parent' ) || wcs_order_contains_subscription( $order, array( 'resubscribe', 'switch' ) ) ) {
			return;
		}

		/**
		 * Filter whether to set up the cart during the pay-for-order payment flow.
		 *
		 * Allows developers to bypass cart setup for the pay-for-order payment flow.
		 * This is intended for situations in which re-creating the cart will result in
		 * the loss of order data.
		 *
		 * @since 6.2.0
		 *
		 * @param bool     $recreate_cart Whether to recreate the initial payment order. Default true.
		 * @param WC_Order $order         The order object.
		 * @param string   $order_key     The order key.
		 * @param int      $order_id      The order ID.
		 */
		$recreate_cart = apply_filters( "wcs_setup_cart_for_{$this->cart_item_key}", true, $order, $order_key, $order_id );

		if ( ! $recreate_cart ) {
			return;
		}

		$subscription_error = is_user_logged_in() && current_user_can( 'pay_for_order', $order_id ) ? Parent_Order_Retry::get_subscription_error( $order ) : null;

		if ( ! is_user_logged_in() ) {
			// Allow the customer to login first and then redirect them back.
			$redirect = add_query_arg(
				array(
					'wcs_redirect'    => 'pay_for_order',
					'wcs_redirect_id' => $order_id,
				),
				get_permalink( wc_get_page_id( 'myaccount' ) )
			);
		} elseif ( ! current_user_can( 'pay_for_order', $order_id ) ) {
			wc_add_notice( __( 'That doesn\'t appear to be your order.', 'woocommerce-subscriptions' ), 'error' );

			$redirect = get_permalink( wc_get_page_id( 'myaccount' ) );
		} elseif ( $subscription_error ) {
			wc_add_notice( $subscription_error->get_error_message(), 'error' );
			$redirect = $order->get_view_order_url();
		} else {
			$subscriptions = wcs_get_subscriptions_for_order( $order );
			do_action( 'wcs_before_parent_order_setup_cart', $subscriptions, $order );

			// Add the existing order items to the cart
			$this->setup_cart(
				$order,
				array(
					'order_id' => $order_id,
				)
			);

			do_action( 'wcs_after_parent_order_setup_cart', $subscriptions, $order );

			// Store order's ID in the session so it can be re-used after payment
			if ( Parent_Order_Retry::validate_cart( $order_id ) && Parent_Order_Retry::cart_matches_order( $order ) ) {
				$this->set_order_awaiting_payment( $order_id );
			}
			$redirect = wc_get_checkout_url();
		}

		if ( ! empty( $redirect ) ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Keep supplied quantities visible to validation while retaining inherited locked-price loading.
	 *
	 * @since 9.5.0
	 * @param array  $cart_item_session_data Cart item session data.
	 * @param array  $cart_item              Cart item data.
	 * @param string $key                    Cart item key.
	 * @return array
	 */
	public function get_cart_item_from_session( $cart_item_session_data, $cart_item, $key ) {
		$quantity = $cart_item_session_data['quantity'] ?? null;
		$result   = parent::get_cart_item_from_session( $cart_item_session_data, $cart_item, $key );
		if ( null !== $quantity ) {
			$result['quantity'] = $quantity;
		}
		return $result;
	}

	/**
	 * Leave an invalid complete cart's source hash untouched until checkout validates it.
	 *
	 * Loading does not clear carts or detach session IDs. Complete-cart validation later clears changed marked
	 * carts, detaches changed unmarked carts, or refuses unchanged active/ended groups.
	 *
	 * @since 9.5.0
	 * @param mixed $cart Loaded cart.
	 */
	public function restore_order_awaiting_payment( $cart ) {
		$order = $cart instanceof WC_Cart ? Parent_Order_Retry::get_cart_order() : false;
		if ( $order && ( ! Parent_Order_Retry::cart_matches_order( $order ) || Parent_Order_Retry::get_subscription_error( $order ) ) ) {
			return;
		}
		parent::restore_order_awaiting_payment( $cart );
	}

	/**
	 * An earlier checkout refusal must not save the original order's cart hash.
	 *
	 * @since 9.5.0
	 * @param mixed $order Incoming order selection.
	 * @return mixed
	 */
	public function update_cart_hash( $order ) {
		return is_wp_error( $order ) ? $order : parent::update_cart_hash( $order );
	}

	/**
	 * Checks the cart to see if it contains an initial payment item.
	 *
	 * @return bool | Array The cart item containing the initial payment, else false.
	 * @since  1.0.0 - Migrated from WooCommerce Subscriptions v2.0.13
	 */
	protected function cart_contains() {

		$contains_initial_payment = false;

		if ( ! empty( WC()->cart->cart_contents ) ) {
			foreach ( WC()->cart->cart_contents as $cart_item ) {
				if ( isset( $cart_item[ $this->cart_item_key ] ) ) {
					$contains_initial_payment = $cart_item;
					break;
				}
			}
		}

		return apply_filters( 'wcs_cart_contains_initial_payment', $contains_initial_payment );
	}

	/**
	 * Get the order object used to construct the initial payment cart.
	 *
	 * @param array $cart_item The initial payment cart item.
	 * @return WC_Order The order object
	 * @since  1.0.0 - Migrated from WooCommerce Subscriptions v2.0.13
	 */
	protected function get_order( $cart_item = array() ) {
		$order = false;

		if ( empty( $cart_item ) ) {
			$cart_item = $this->cart_contains();
		}

		if ( false !== $cart_item && isset( $cart_item[ $this->cart_item_key ] ) ) {
			$order = wc_get_order( $cart_item[ $this->cart_item_key ]['order_id'] );
		}

		return $order;
	}

	/**
	 * Determines if the cart should honor the grandfathered subscription/order line item total.
	 *
	 * @since 1.0.0 - Migrated from WooCommerce Subscriptions v3.0.10
	 *
	 * @param array $cart_item The cart item to check.
	 * @return bool Whether the cart should honor the order's prices.
	 */
	public function should_honor_subscription_prices( $cart_item ) {
		$order = $this->get_order( $cart_item );
		return $order && $order->has_status( array( 'pending', 'failed' ) ) && $order->meta_exists( '_manual_price_increases_locked' );
	}
}
