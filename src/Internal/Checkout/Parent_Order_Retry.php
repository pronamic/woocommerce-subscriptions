<?php
/**
 * Lets a Checkout block retry reuse the subscription parent order whose payment failed.
 *
 * @package WooCommerce Subscriptions
 * @since   9.5.0
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WP_Error;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Product;
use WC_Subscriptions_Cart;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the session's failed or pending subscription parent order as a Store API draft order when the retry is
 * the same purchase, so the Checkout block reuses and re-prices it instead of leaving its pending/on-hold group behind.
 * Protects cart synchronization by clearing changed marked retries, detaching changed unmarked purchases from the
 * parent session IDs, and refusing unchanged active/ended groups without clearing their carts.
 *
 * @internal This class may be modified, moved or removed in future releases.
 */
class Parent_Order_Retry {

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Direct callers need the validation result; the action callback deliberately returns nothing.
		add_action(
			'woocommerce_check_cart_items',
			static function (): void {
				self::validate_cart();
			}
		);
		add_filter( 'woocommerce_create_order', array( __CLASS__, 'validate_classic_order' ), 9 );
		add_filter( 'woocommerce_order_has_status', array( __CLASS__, 'maybe_report_parent_order_as_draft' ), 10, 3 );
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'maybe_prevent_cart_order_sync' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'finish_draft_order_sync' ), 10, 1 );
	}

	/**
	 * Reports the session's subscription parent order as a 'checkout-draft' order when a retry is the same purchase.
	 *
	 * DraftOrderTrait::is_valid_draft_order() always reuses a 'checkout-draft' order. Promotion is limited to a
	 * checkout POST before synchronization finishes: the route re-prices its lines, shipping and taxes, then
	 * process_checkout() replaces its pending/on-hold child group. Saved-order payment and gateways see the real status.
	 *
	 * In all supported cart synchronization scopes, validation runs before any prior true answer. Changed marked
	 * retries are cleared; changed unmarked carts detach matching parent session IDs and can become new purchases.
	 * Unchanged active/ended groups are refused while preserving the cart. Refusal adds a notice and throws a 409
	 * checkout exception, except in legacy CART_UPDATE where status and payment fallback are vetoed without throwing.
	 * No source parent or child is saved by this validation.
	 *
	 * @param mixed $has_status Incoming status decision.
	 * @param mixed $order      Order being checked.
	 * @param mixed $status     Status being checked; only the exact checkout-draft string is handled.
	 * @return mixed True for an eligible parent retry, false for an unsafe legacy cart candidate, otherwise unchanged.
	 * @throws RouteException When cart synchronization would reuse an unsafe initial attempt outside CART_UPDATE.
	 */
	public static function maybe_report_parent_order_as_draft( $has_status, $order, $status ) {
		// Status first: the has_status() calls below re-enter this filter with other statuses. Arrays are ignored on
		// purpose: core's reuse check passes the string, and array callers (e.g. PayPal buttons) must see the real status.
		if ( 'checkout-draft' !== $status || ! $order instanceof WC_Order ) {
			return $has_status;
		}

		if ( Store_Api_Draft_Order_Context::can_reuse_renewal_order() ) {
			$error = self::get_cart_validation_error();
			if ( $error ) {
				self::refuse_cart( $error );
				// Older cart routes select the draft outside their exception handler. Veto both selection checks.
				if ( Store_Api_Draft_Order_Context::is_cart_update_request() ) {
					return false;
				}
				throw new RouteException( $error->get_error_code(), $error->get_error_message(), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Store API serializes these strings as JSON, not HTML.
			}
		}

		if ( $has_status || ! Store_Api_Draft_Order_Context::can_reuse_parent_order() ) {
			return $has_status;
		}

		return self::is_retried_parent_order( $order ) ? true : $has_status;
	}

	/**
	 * Veto older cart routes' native pending/hash fallback without throwing outside their error handler.
	 *
	 * Covers unsafe marked retries, changed unmarked candidates whose session IDs were already detached, and
	 * unchanged active/ended groups. Does not mutate the cart or source purchase. Other scopes keep their input.
	 *
	 * @since 9.5.0
	 * @param mixed $needs_payment Incoming payment decision.
	 * @param mixed $order         Order core would synchronize from the cart.
	 * @return mixed
	 */
	public static function maybe_prevent_cart_order_sync( $needs_payment, $order ) {
		if ( ! $needs_payment || ! $order instanceof WC_Order || ! Store_Api_Draft_Order_Context::is_cart_update_request() ) {
			return $needs_payment;
		}
		// Core may still hold the candidate after complete-cart validation detached its session IDs.
		$cart_order = self::get_cart_order( $order->get_id() );
		if ( $cart_order && $cart_order->get_id() === $order->get_id()
			&& ( ! self::cart_matches_order( $cart_order ) || self::get_subscription_error( $cart_order ) ) ) {
			return false;
		}
		return $needs_payment;
	}

	/**
	 * Find the authenticated customer's pending/failed initial attempt without adopting an unrelated special cart.
	 *
	 * This protective lookup does not require needs_payment(): even zero-total parents can be selected by checkout.
	 * Explicit IDs still require ownership/capability and do not prove the current cart has reconstruction markers.
	 *
	 * @since 9.5.0
	 * @param int $order_id Explicit candidate, still requiring ownership and current markers before clearing.
	 * @return WC_Order|false
	 */
	public static function get_cart_order( $order_id = 0 ) {
		if ( ! WC()->session || ! WC()->cart instanceof \WC_Cart || ! get_current_user_id() ) {
			return false;
		}
		$ids = self::get_initial_payment_order_ids();
		if ( ! $ids && ( wcs_cart_contains_renewal() || wcs_cart_contains_resubscribe() || wcs_cart_contains_switches() ) ) {
			return false;
		}
		if ( $order_id ) {
			array_unshift( $ids, $order_id );
		}
		$ids[] = WC()->session->get( 'order_awaiting_payment', 0 );
		$ids[] = WC()->session->get( 'store_api_draft_order', 0 );
		foreach ( $ids as $id ) {
			$order = is_numeric( $id ) ? wc_get_order( absint( $id ) ) : false;
			if ( $order instanceof WC_Order && (int) $order->get_customer_id() === get_current_user_id()
				&& current_user_can( 'pay_for_order', $order->get_id() )
				&& $order->has_status( array( 'pending', 'failed' ) )
				&& wcs_order_contains_subscription( $order, 'parent' )
				&& ! wcs_order_contains_subscription( $order, 'resubscribe' ) ) {
				return $order;
			}
		}
		return false;
	}

	/**
	 * IDs carried by current initial-payment lines, never removed-cart history.
	 *
	 * @since 9.5.0
	 * @return int[]
	 */
	private static function get_initial_payment_order_ids() {
		$ids = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$id = is_array( $item ) && is_array( $item['subscription_initial_payment'] ?? null )
				? ( $item['subscription_initial_payment']['order_id'] ?? null ) : null;
			if ( is_numeric( $id ) ) {
				$ids[] = absint( $id );
			}
		}
		return $ids;
	}

	/**
	 * Product identity and lifecycle facts shared with complete-cart session restoration.
	 *
	 * @since 9.5.0
	 * @param WC_Order $order Initial parent order.
	 * @return bool
	 */
	public static function cart_matches_order( WC_Order $order ) {
		return ! wcs_order_contains_subscription( $order, 'switch' )
			&& self::get_order_product_keys( $order ) === self::get_cart_product_keys()
			&& ! wcs_cart_contains_renewal() && ! wcs_cart_contains_resubscribe() && ! wcs_cart_contains_switches()
			&& WC_Subscriptions_Cart::cart_contains_subscription();
	}

	/**
	 * Refuse a group containing any active or ended subscription that cart checkout must not delete and recreate.
	 * Pending/on-hold groups retain the released replacement lifecycle.
	 *
	 * @since 9.5.0
	 * @param WC_Order $order Initial parent order.
	 * @return WP_Error|null
	 */
	public static function get_subscription_error( WC_Order $order ) {
		return self::parent_subscriptions_can_be_replaced( $order ) ? null : new WP_Error(
			'woocommerce_subscriptions_initial_payment_group_changed',
			__( 'This order has a subscription that is no longer pending or on hold. Please contact the store for assistance with payment.', 'woocommerce-subscriptions' )
		);
	}

	/**
	 * Check the complete cart without changing saved orders.
	 *
	 * Changed unmarked carts detach only native session IDs matching the owned parent and return no error.
	 * Changed marked carts and unchanged active/ended groups return an error for the caller to apply.
	 *
	 * @since 9.5.0
	 * @param int $order_id Already authorized Pay-link order, if supplied.
	 * @return WP_Error|null
	 */
	private static function get_cart_validation_error( $order_id = 0 ) {
		if ( Store_Api_Draft_Order_Context::is_order_payment_request() ) {
			return null;
		}
		$order = self::get_cart_order( $order_id );
		if ( ! $order ) {
			return null;
		}
		if ( ! self::cart_matches_order( $order ) ) {
			if ( ! in_array( $order->get_id(), self::get_initial_payment_order_ids(), true ) ) {
				foreach ( array( 'order_awaiting_payment', 'store_api_draft_order' ) as $key ) {
					if ( $order->get_id() === (int) WC()->session->get( $key, 0 ) ) {
						WC()->session->set( $key, null );
					}
				}
				return null;
			}
			return new WP_Error(
				'woocommerce_subscriptions_initial_payment_cart_changed',
				__( 'Your cart was cleared because its items changed during a payment retry. Please pay the original order again or start a new purchase.', 'woocommerce-subscriptions' )
			);
		}
		return self::get_subscription_error( $order );
	}

	/**
	 * Apply the refusal without saving the source purchase.
	 *
	 * @since 9.5.0
	 * @param WP_Error $error Reason this cart cannot retry its initial order.
	 */
	private static function refuse_cart( WP_Error $error ) {
		if ( 'woocommerce_subscriptions_initial_payment_cart_changed' === $error->get_error_code() ) {
			WC()->cart->empty_cart( true );
		}
		if ( ! wc_has_notice( $error->get_error_message(), 'error' ) ) {
			wc_add_notice( $error->get_error_message(), 'error' );
		}
	}

	/**
	 * Validate only complete carts, never the individual lines of Pay-link reconstruction.
	 *
	 * Clears changed marked retries with a notice, detaches matching parent session IDs for changed unmarked
	 * purchases, and refuses unchanged active/ended groups with a notice while keeping the cart and association.
	 * Explicit saved-order Store API payments are exempt; source parent and child records are never saved here.
	 *
	 * @since 9.5.0
	 * @param int $order_id Already authorized Pay-link order, if supplied.
	 * @return bool
	 */
	public static function validate_cart( $order_id = 0 ) {
		$error = self::get_cart_validation_error( $order_id );
		if ( $error ) {
			self::refuse_cart( $error );
		}
		return ! $error;
	}

	/**
	 * Validate classic checkout before core selects or removes the awaiting order's lines.
	 *
	 * Applies marked clearing or unmarked session detachment, returning WP_Error only when the retry is refused.
	 * Preserves an earlier order/error selection and does not save the source parent or children.
	 *
	 * @since 9.5.0
	 * @param mixed $order_id Existing order selection.
	 * @return mixed
	 */
	public static function validate_classic_order( $order_id ) {
		if ( $order_id ) {
			return $order_id;
		}
		$error = self::get_cart_validation_error();
		if ( $error ) {
			self::refuse_cart( $error );
			return $error;
		}
		return $order_id;
	}

	/**
	 * Ends the reuse decision once the checkout route has synced its order from the cart, and refreshes a reused
	 * parent order's coupon lines.
	 *
	 * The route chooses its order before this hook, then sets it to pending and pays it in the same request, so later
	 * checks see the order's real status. It rebuilds coupon lines only when the applied codes change, so after a
	 * move a reused order's lines would keep the discount tax worked out for the previous address.
	 *
	 * @param mixed $order Order synced from the cart.
	 */
	public static function finish_draft_order_sync( $order ) {
		$can_reuse_parent = Store_Api_Draft_Order_Context::can_reuse_parent_order();
		Store_Api_Draft_Order_Context::finish_order_sync();

		if ( ! $can_reuse_parent || ! $order instanceof WC_Order || ! self::is_retried_parent_order( $order ) ) {
			return;
		}

		foreach ( $order->get_items( 'coupon' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$item->set_discount( WC()->cart->get_coupon_discount_amount( $item->get_code() ) );
			$item->set_discount_tax( WC()->cart->get_coupon_discount_tax_amount( $item->get_code() ) );
		}
	}

	/**
	 * Whether the order is the session's subscription parent order and the cart retries the same purchase:
	 *
	 * - the order is the session's Store API draft order, set by the Checkout block or the order's Pay link;
	 * - a pending or failed subscription parent order that needs payment, created by the Store API (classic checkout
	 *   and admin orders keep core's rules), not a resubscribe or switch order, whose retries keep their own handling;
	 * - the cart contains a subscription, so process_checkout() rebuilds the subscription instead of returning early
	 *   and letting the payment activate the stale one;
	 * - the cart holds the same products, variations and quantities as the order's product lines;
	 * - an order that counted coupon usage keeps the same coupons, or usage limits could be bypassed or left counted;
	 * - every subscription the order is the parent of is pending or on hold, as process_checkout() deletes them all.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_retried_parent_order( WC_Order $order ) {
		// Orders are checked outside Store API requests too, e.g. while a scheduled renewal runs without a session.
		if ( ! WC()->session || ! WC()->cart ) {
			return false;
		}

		if ( $order->get_id() !== (int) WC()->session->get( 'store_api_draft_order', 0 ) ) {
			return false;
		}

		if ( 'store-api' !== $order->get_created_via() || ! $order->has_status( array( 'pending', 'failed' ) ) || ! $order->needs_payment() ) {
			return false;
		}

		// Also rejects subscriptions, as wcs_order_contains_subscription() only accepts orders.
		if ( ! wcs_order_contains_subscription( $order, 'parent' ) || wcs_order_contains_subscription( $order, array( 'resubscribe', 'switch' ) ) ) {
			return false;
		}

		if ( wcs_cart_contains_resubscribe() || wcs_cart_contains_switches() || ! WC_Subscriptions_Cart::cart_contains_subscription() ) {
			return false;
		}

		if ( self::get_order_product_keys( $order ) !== self::get_cart_product_keys() ) {
			return false;
		}

		return self::cart_keeps_counted_coupons( $order ) && self::parent_subscriptions_can_be_replaced( $order );
	}

	/**
	 * Whether all parent-linked subscriptions are pending or on hold, the released group eligible for replacement.
	 * process_checkout() deletes them before creating new ones; active and ended subscriptions must stay.
	 *
	 * @since 9.5.0
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function parent_subscriptions_can_be_replaced( WC_Order $order ) {
		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) as $subscription ) {
			if ( ! $subscription->has_status( array( 'pending', 'on-hold' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Gets the order's product lines as sorted "product_id:variation_id:quantity" keys.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private static function get_order_product_keys( WC_Order $order ) {
		$keys = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$keys[] = self::get_product_key( $item->get_product_id(), $item->get_variation_id(), $item->get_quantity() );
		}

		sort( $keys, SORT_STRING );

		return $keys;
	}

	/**
	 * Gets the cart's items as sorted "product_id:variation_id:quantity" keys.
	 *
	 * @return string[]
	 */
	private static function get_cart_product_keys() {
		$keys = array();

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( ! is_array( $cart_item ) ) {
				continue;
			}

			$keys[] = self::get_product_key( $cart_item['product_id'] ?? 0, $cart_item['variation_id'] ?? 0, $cart_item['quantity'] ?? 0 );
		}

		sort( $keys, SORT_STRING );

		return $keys;
	}

	/**
	 * Builds the key a product line is compared by.
	 *
	 * @param mixed $product_id   Product ID.
	 * @param mixed $variation_id Variation ID.
	 * @param mixed $quantity     Quantity.
	 * @return string
	 */
	private static function get_product_key( $product_id, $variation_id, $quantity ) {
		// Quantity as a string, not an int: extensions may allow fractional quantities (e.g. 0.75 kg).
		return sprintf( '%d:%d:%s', (int) $product_id, (int) $variation_id, (string) $quantity );
	}

	/**
	 * Whether a sync from the cart keeps the coupons the order counted.
	 *
	 * WooCommerce counts coupon usage once per order: a coupon added to a counted order would never be counted and a
	 * removed one would stay counted. A failed order gave its uses back, so it may follow the cart.
	 *
	 * Mirrors the private DraftOrderTrait::cart_keeps_counted_coupons() in WooCommerce 11.3.1, on purpose more
	 * strictly: core also lets the cart carry a coupon an extension supplies without a stored post, which this
	 * rule cannot tell apart without querying WooCommerce's tables. Any difference only falls back to a new order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function cart_keeps_counted_coupons( WC_Order $order ) {
		if ( ! $order->get_recorded_coupon_usage_counts() ) {
			return true;
		}

		return self::normalize_coupon_codes( $order->get_coupon_codes() ) === self::normalize_coupon_codes( WC()->cart->get_applied_coupons() );
	}

	/**
	 * Formats coupon codes and returns the unique, non-empty ones sorted.
	 *
	 * @param array $codes Coupon codes.
	 * @return string[]
	 */
	private static function normalize_coupon_codes( array $codes ) {
		$normalized = array();

		foreach ( $codes as $code ) {
			$code = (string) wc_format_coupon_code( (string) $code );

			if ( '' !== trim( $code ) ) {
				$normalized[] = $code;
			}
		}

		$normalized = array_unique( $normalized );
		sort( $normalized, SORT_STRING );

		return $normalized;
	}
}
