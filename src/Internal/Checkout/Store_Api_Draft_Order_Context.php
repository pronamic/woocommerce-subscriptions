<?php
/**
 * Tracks Store API requests that reuse a subscription-related order as the checkout draft.
 *
 * @package WooCommerce Subscriptions
 * @since   9.4.2
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Checkout;

use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;
use Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder;
use WC_Subscriptions_Cart;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * @internal This class may be modified, moved or removed in future releases.
 */
class Store_Api_Draft_Order_Context {

	private const CHECKOUT_POST = 'checkout-post';
	private const RENEWAL_ONLY  = 'renewal-only';
	private const CART_UPDATE   = 'cart-update';

	/**
	 * The reuse scope of each REST callback being served. Batch and nested requests shadow their caller.
	 *
	 * @var array<int, array{request: mixed, scope: string|null, order_payment: bool}>
	 */
	private static $requests = array();

	/**
	 * Register the request observers.
	 */
	public static function init() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'note_rest_request' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'forget_rest_request' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_hydration_dispatch_request', array( __CLASS__, 'hydrate_renewal_checkout' ), PHP_INT_MAX, 4 );
		add_action( 'woocommerce_store_api_cart_update_order_from_request', array( __CLASS__, 'finish_order_sync' ), PHP_INT_MIN, 0 );
	}

	/**
	 * Remember the matched controller, even when the request must temporarily hide an outer checkout.
	 *
	 * @param mixed $response Response passed through unchanged.
	 * @param mixed $handler  Matched REST handler.
	 * @param mixed $request  Request about to be served.
	 * @return mixed
	 */
	public static function note_rest_request( $response, $handler, $request ) {
		$callback         = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$controller       = is_array( $callback ) ? ( $callback[0] ?? null ) : null;
		self::$requests[] = array(
			'order_payment' => $request instanceof WP_REST_Request && $controller instanceof CheckoutOrder,
			'request'       => $request,
			'scope'         => $request instanceof WP_REST_Request ? self::get_reuse_scope( $controller, $request->get_method() ) : null,
		);

		return $response;
	}

	/**
	 * Run a preloaded checkout GET inside its own request scope. Blocks invokes the controller directly
	 * while rendering the checkout page, so WordPress never fires the usual REST request hooks.
	 *
	 * @param mixed $response Response supplied by an earlier filter, or null to run the controller.
	 * @param mixed $request  Hydration request.
	 * @param mixed $path     Request path.
	 * @param mixed $handler  Matched handler.
	 * @return mixed
	 */
	public static function hydrate_renewal_checkout( $response, $request, $path, $handler ) {
		if ( null !== $response || ! $request instanceof WP_REST_Request || WP_REST_Server::READABLE !== $request->get_method() ) {
			return $response;
		}

		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( ( $callback[0] ?? null ) instanceof Checkout )
			|| 'get_response' !== ( $callback[1] ?? null ) || ! is_callable( $callback ) ) {
			return $response;
		}

		// The Checkout block preloads the cart first. Let WooCommerce dispatch ordinary checkout preloads.
		// A GET nested inside a subscription checkout POST also needs its own scope to hide parent-order reuse.
		if ( ! wcs_cart_contains_renewal() && ! Parent_Order_Retry::get_cart_order() && ! ( self::can_reuse_parent_order() && WC_Subscriptions_Cart::cart_contains_subscription() ) ) {
			return $response;
		}

		self::note_rest_request( $response, $handler, $request );
		try {
			return $callback( $request );
		} finally {
			self::forget_rest_request( $response, $handler, $request );
		}
	}

	/**
	 * Determine which orders the matched handler can reuse.
	 *
	 * @param mixed  $controller Object serving the route.
	 * @param string $method     HTTP method.
	 * @return string|null
	 */
	private static function get_reuse_scope( $controller, $method ) {
		if ( $controller instanceof Checkout ) {
			if ( WP_REST_Server::CREATABLE === $method ) {
				return self::CHECKOUT_POST;
			}

			// GET (including HEAD) and checkout updates can synchronize the renewal before the shopper places it.
			return in_array( $method, array( 'GET', 'HEAD', 'PUT', 'PATCH' ), true ) ? self::RENEWAL_ONLY : null;
		}

		// Before 11.3.1 a cart mutation also synchronized the draft. Check the controller's registered path:
		// pay-for-order and other Store API controllers share AbstractCartRoute but do not update a renewal cart.
		if ( $controller instanceof AbstractCartRoute && wcs_is_woocommerce_pre( '11.3.1' )
			&& in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true )
			&& 0 === strpos( $controller->get_path(), '/cart/' ) ) {
			return self::CART_UPDATE;
		}

		return null;
	}

	/**
	 * Restore the calling request's scope. A nested dispatch that throws skips its after-hook.
	 * If checkout catches that exception and continues, the nested scope can hide checkout until this cleanup.
	 *
	 * @param mixed $response Response passed through unchanged.
	 * @param mixed $handler  Matched REST handler.
	 * @param mixed $request  Request that is returning.
	 * @return mixed
	 */
	public static function forget_rest_request( $response, $handler, $request ) {
		for ( $i = count( self::$requests ) - 1; $i >= 0; --$i ) {
			if ( self::$requests[ $i ]['request'] === $request ) {
				array_splice( self::$requests, $i );
				break;
			}
		}

		return $response;
	}

	/**
	 * Whether checkout is placing a parent order and has yet to synchronize it from the cart.
	 *
	 * @return bool
	 */
	public static function can_reuse_parent_order() {
		return self::CHECKOUT_POST === ( end( self::$requests )['scope'] ?? null );
	}

	/**
	 * Whether the current Store API operation can reuse the customer's renewal order.
	 *
	 * @return bool
	 */
	public static function can_reuse_renewal_order() {
		return ! empty( end( self::$requests )['scope'] );
	}

	/**
	 * Whether older core may synchronize a draft after its cart-route exception handler has ended.
	 *
	 * @since 9.5.0
	 * @return bool
	 */
	public static function is_cart_update_request() {
		return self::CART_UPDATE === ( end( self::$requests )['scope'] ?? null );
	}

	/**
	 * Whether the matched controller pays saved order lines, even after draft synchronization ends.
	 *
	 * @since 9.5.0
	 * @return bool
	 */
	public static function is_order_payment_request() {
		return ! empty( end( self::$requests )['order_payment'] );
	}

	/**
	 * End the current decision once the order is synchronized. Gateway callbacks then see its real status.
	 */
	public static function finish_order_sync() {
		if ( self::$requests ) {
			self::$requests[ count( self::$requests ) - 1 ]['scope'] = null;
		}
	}
}
