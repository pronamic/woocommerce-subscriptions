<?php
/**
 * Cart integration.
 *
 * @package WooCommerce Subscriptions Gifting
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Class for cart integration.
 */
class WCSG_Cart {

	/**
	 * Setup hooks & filters, when the class is initialised.
	 */
	public static function init() {
		add_filter( 'woocommerce_after_cart_item_name', __CLASS__ . '::print_gifting_option_cart', 10, 2 );

		add_filter( 'woocommerce_widget_cart_item_quantity', __CLASS__ . '::add_gifting_option_minicart', 1, 3 );

		add_filter( 'woocommerce_update_cart_action_cart_updated', __CLASS__ . '::cart_update', 1, 1 );

		add_filter( 'woocommerce_add_to_cart_validation', __CLASS__ . '::prevent_products_in_gifted_renewal_orders', 10, 6 );

		add_filter( 'woocommerce_order_again_cart_item_data', __CLASS__ . '::add_recipient_to_resubscribe_initial_payment_item', 10, 3 );

		add_filter( 'woocommerce_order_again_cart_item_data', __CLASS__ . '::remove_recipient_from_order_again_cart_item_meta', 10, 1 );

		add_filter( 'woocommerce_checkout_create_order_line_item', __CLASS__ . '::add_recipient_to_order_line_item', 10, 4 );

		add_action( 'woocommerce_check_cart_items', __CLASS__ . '::remove_disallowed_recipients' );

		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_blocks_update_callback();
		} else {
			add_action( 'woocommerce_blocks_loaded', __CLASS__ . '::register_blocks_update_callback' );
		}
	}

	/**
	 * Adds the wcsg_cart_key meta to the order line item
	 * So it's possible to track which subscription came from which parent order line item.
	 *
	 * @param WC_Order_Item_Product $item The order line item.
	 * @param string $cart_item_key The cart item key.
	 * @param array $values The cart item values.
	 * @param WC_Order $order The order.
	 */
	public static function add_recipient_to_order_line_item( $item, $cart_item_key, $values, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! isset( $values['wcsg_gift_recipients_email'] ) ) {
			return;
		}

		$item->add_meta_data( '_wcsg_cart_key', $cart_item_key );
	}

	/**
	 * Registers the blocks cart update callback.
	 */
	public static function register_blocks_update_callback() {
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'wcsg-cart',
				'callback'  => __CLASS__ . '::handle_blocks_update_cart_item_recipient',
			)
		);
	}

	/**
	 * Handles the blocks cart update callback.
	 *
	 * @throws RouteException If the cart item cannot be gifted.
	 *
	 * @param array $data The data from the blocks update callback.
	 */
	public static function handle_blocks_update_cart_item_recipient( $data ) {
		if ( ! isset( $data['recipient'] ) || ! isset( $data['itemKey'] ) ) {
			return;
		}

		$recipient = $data['recipient'];
		$key       = $data['itemKey'];

		if ( ! WCS_Gifting::validate_recipient_emails( array( $recipient ) ) ) {
			return;
		}

		if ( ! isset( WC()->cart->cart_contents[ $key ] ) ) {
			return;
		}

		// Clearing a recipient is always allowed; assigning one has to satisfy the store's giftability rules.
		if ( '' !== $recipient && ! self::is_giftable_item( WC()->cart->cart_contents[ $key ] ) ) {
			$renewal_order_id = WC()->cart->cart_contents[ $key ]['subscription_renewal']['renewal_order_id'] ?? 0;
			$session          = WC()->session;
			$draft_order_id   = $session ? $session->get( 'store_api_draft_order' ) : null;

			if ( $renewal_order_id && (int) $renewal_order_id === (int) $draft_order_id && isset( $GLOBALS['wp_rest_server'] ) && $GLOBALS['wp_rest_server']->is_dispatching() ) {
				// Compatibility workaround for Core syncing failed Store API requests (woocommerce/woocommerce#68023).
				// Remove when the minimum supported WooCommerce includes that fix; 11.2.1 still needs this guard.
				// Keep the renewal out of the uncalculated cart sync, then restore its payment session.
				$restore_draft_order = static function ( $response = null ) use ( &$restore_draft_order, $session, $draft_order_id ) {
					$session->set( 'store_api_draft_order', $draft_order_id );
					remove_filter( 'rest_request_after_callbacks', $restore_draft_order, 1 );
					remove_action( 'shutdown', $restore_draft_order, 1 );

					return $response;
				};
				add_filter( 'rest_request_after_callbacks', $restore_draft_order, 1 );
				// If REST cleanup cannot run, restore before WooCommerce saves its session at shutdown priority 20.
				add_action( 'shutdown', $restore_draft_order, 1 );
				$session->set( 'store_api_draft_order', null );
			}

			throw new RouteException(
				'woocommerce_subscriptions_gifting_item_not_giftable',
				esc_html__( 'This item cannot be gifted.', 'woocommerce-subscriptions' ),
				400
			);
		}

		WC()->cart->cart_contents[ $key ]['wcsg_gift_recipients_email'] = $recipient;

		// Propagate recipient to bundle/composite child items.
		self::propagate_recipient_to_children( $key, $recipient );
	}

	/**
	 * Adds gifting ui elements to subscription cart items.
	 *
	 * @param string $title         The product title displayed in the cart table.
	 * @param array  $cart_item     Details of an item in WC_Cart.
	 * @param string $cart_item_key The key of the cart item being displayed in the cart table.
	 */
	public static function add_gifting_option_cart( $title, $cart_item, $cart_item_key ) {

		$is_mini_cart = did_action( 'woocommerce_before_mini_cart' ) && ! did_action( 'woocommerce_after_mini_cart' );

		if ( is_cart() && ! $is_mini_cart ) {
			$title .= self::maybe_display_gifting_information( $cart_item, $cart_item_key );
		}

		return $title;
	}

	/**
	 * Adds gifting ui elements to subscription items in the mini cart.
	 *
	 * @param int    $quantity      The quantity of the cart item.
	 * @param array  $cart_item     Details of an item in WC_Cart.
	 * @param string $cart_item_key Key of the cart item being displayed in the mini cart.
	 */
	public static function add_gifting_option_minicart( $quantity, $cart_item, $cart_item_key ) {
		$recipient_email = '';
		$html_string     = '';

		if ( self::contains_gifted_renewal() ) {
			$recipient_user_id = self::get_recipient_from_cart_item( wcs_cart_contains_renewal() );
			$recipient_user    = get_userdata( $recipient_user_id );

			if ( $recipient_user ) {
				$recipient_email = $recipient_user->user_email;
			}
		} elseif ( ! empty( $cart_item['wcsg_gift_recipients_email'] ) ) {
			$recipient_email = $cart_item['wcsg_gift_recipients_email'];
		}

		if ( '' !== $recipient_email ) {
			ob_start();
			wc_get_template( 'html-flat-gifting-recipient-details.php', array( 'email' => $recipient_email ), '', plugin_dir_path( WC_Subscriptions::$plugin_file ) . 'templates/gifting/' );
			$html_string = ob_get_clean();
		}

		return $quantity . $html_string;
	}

	/**
	 * Updates the cart items for changes made to recipient infomation on the cart page.
	 *
	 * @param bool $cart_updated whether the cart has been updated.
	 */
	public static function cart_update( $cart_updated ) {
		if ( ! empty( $_POST['recipient_email'] ) ) {
			if ( ! empty( $_POST['_wcsgnonce'] ) && wp_verify_nonce( $_POST['_wcsgnonce'], 'wcsg_add_recipient' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
				$recipients = $_POST['recipient_email']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
				WCS_Gifting::validate_recipient_emails( $recipients );
				foreach ( WC()->cart->cart_contents as $key => $item ) {
					if ( isset( $_POST['recipient_email'][ $key ] ) ) {
						$recipient_email = $_POST['recipient_email'][ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

						// Clearing a recipient is always allowed; assigning one has to satisfy the store's giftability rules.
						if ( '' !== $recipient_email && ! self::is_giftable_item( $item ) ) {
							wc_add_notice( __( 'This item cannot be gifted.', 'woocommerce-subscriptions' ), 'error' );
							continue;
						}

						WCS_Gifting::update_cart_item_recipient( $item, $key, $recipient_email );

						// Propagate recipient to bundle/composite child items.
						self::propagate_recipient_to_children( $key, $recipient_email );
					}
				}
			} else {
				wc_add_notice( __( 'There was an error with your request. Please try again.', 'woocommerce-subscriptions' ), 'error' );
			}
		}

		return $cart_updated;
	}

	/**
	 * Prevent products being added to the cart if the cart contains a gifted subscription renewal.
	 *
	 * Line items that are themselves part of a subscription renewal are exempt: Subscriptions
	 * loads each line item of the renewal order into the cart individually, and this guard must
	 * not block the renewal's own subsequent items (WOOSUBS-1680).
	 *
	 * @param bool  $passed         Whether adding to cart is valid.
	 * @param int   $product_id     The product being added to the cart. Optional.
	 * @param int   $quantity       The quantity being added. Optional.
	 * @param int   $variation_id   The variation being added. Optional.
	 * @param array $variations     The variation attributes. Optional.
	 * @param array $cart_item_data Additional cart item data for the product being added. Optional.
	 */
	public static function prevent_products_in_gifted_renewal_orders( $passed, $product_id = 0, $quantity = 1, $variation_id = 0, $variations = array(), $cart_item_data = array() ) {
		// $cart_item_data describes the *incoming* item — validation runs before the item is
		// added to the cart. A renewal's own line items carry this key, so let them through.
		if ( isset( $cart_item_data['subscription_renewal'] ) ) {
			return $passed;
		}

		// Otherwise the incoming item is a foreign product. Scan the items already in the cart
		// (the incoming one is not among them yet) and block it if any is a gifted renewal.
		if ( $passed ) {
			foreach ( WC()->cart->cart_contents as $key => $item ) {
				if ( isset( $item['subscription_renewal'] ) ) {
					$subscription = wcs_get_subscription( $item['subscription_renewal']['subscription_id'] );
					if ( WCS_Gifting::is_gifted_subscription( $subscription ) ) {
						$passed = false;
						wc_add_notice( __( 'You cannot add additional products to the cart. Please pay for the subscription renewal first.', 'woocommerce-subscriptions' ), 'error' );
						break;
					}
				}
			}
		}
		return $passed;
	}

	/**
	 * Determines if a cart item is able to be gifted.
	 * Only subscriptions that are not a renewal, switch, or bundle/composite child are giftable, and only while gifting
	 * is enabled for the store.
	 *
	 * This decides both whether the recipient field is shown for a cart item and whether a request may set a
	 * recipient on it. The store-wide setting is checked here as well as in WCSG_Product::is_giftable(), because the
	 * 'wcsg_is_giftable_product' filter can return true even when gifting is disabled for the store.
	 *
	 * @param array       $cart_item     Cart item.
	 * @param array|false $cart_contents The cart items to look for a bundle or composite container in. Optional. Default
	 *                                   is the items of WC()->cart.
	 * @return bool Whether the cart item is giftable.
	 */
	public static function is_giftable_item( $cart_item, $cart_contents = false ) {
		return isset( $cart_item['data'] )
			&& $cart_item['data'] instanceof WC_Product
			&& WCSG_Admin::is_gifting_enabled()
			&& WCSG_Product::is_giftable( $cart_item['data'] )
			&& ! isset( $cart_item['subscription_renewal'] )
			&& ! isset( $cart_item['subscription_switch'] )
			&& ! WCS_ATT_Integration_PB_CP::is_bundle_type_cart_item( $cart_item, is_array( $cart_contents ) ? $cart_contents : false );
	}

	/**
	 * Determines whether a cart item carries a gift recipient the store allows on it.
	 *
	 * A giftable item may carry any recipient. A bundle or composite child is never offered a recipient of its
	 * own: it may only carry the recipient of its container, and only while the container is giftable.
	 *
	 * @since 9.4.0
	 *
	 * @param array       $cart_item     Cart item.
	 * @param array|false $cart_contents The cart items to look for a bundle or composite container in. Optional. Default
	 *                                   is the items of WC()->cart.
	 * @return bool Whether the cart item carries an allowed recipient. False if it carries none.
	 */
	public static function has_allowed_recipient( $cart_item, $cart_contents = false ) {
		if ( ! is_array( $cart_item ) || empty( $cart_item['wcsg_gift_recipients_email'] ) ) {
			return false;
		}

		if ( ! is_array( $cart_contents ) ) {
			$cart_contents = isset( WC()->cart ) ? WC()->cart->cart_contents : array();
		}

		return self::is_giftable_item( $cart_item, $cart_contents ) || self::inherits_recipient_from_container( $cart_item, $cart_contents );
	}

	/**
	 * Determines whether a bundle or composite child carries the same recipient as a giftable container.
	 *
	 * Containers can be nested, such as a bundle inside a composite, so this walks up until it finds a giftable
	 * container. Each container on the way must carry the same recipient.
	 *
	 * @param array $cart_item     Cart item carrying a recipient.
	 * @param array $cart_contents The cart items to look for the container in.
	 * @return bool
	 */
	private static function inherits_recipient_from_container( $cart_item, $cart_contents ) {
		$recipient = $cart_item['wcsg_gift_recipients_email'];
		$visited   = array();

		while ( WCS_ATT_Integration_PB_CP::is_bundle_type_cart_item( $cart_item, $cart_contents ) ) {
			$container_key = WCS_ATT_Integration_PB_CP::get_bundle_type_cart_item_container( $cart_item, $cart_contents, true );

			if ( ! is_string( $container_key ) || isset( $visited[ $container_key ] ) || ! isset( $cart_contents[ $container_key ] ) ) {
				return false;
			}

			$visited[ $container_key ] = true;
			$cart_item                 = $cart_contents[ $container_key ];

			if ( ! isset( $cart_item['wcsg_gift_recipients_email'] ) || $recipient !== $cart_item['wcsg_gift_recipients_email'] ) {
				return false;
			}

			if ( self::is_giftable_item( $cart_item, $cart_contents ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Removes gift recipients from cart items that may no longer carry them, and tells the shopper.
	 *
	 * A recipient can reach the cart without a request that sets it: resubscribing to a gift restores its recipient,
	 * and the merchant can turn gifting off after the shopper chose a recipient. The subscription would not be a gift,
	 * so the cart should not show it as one. WooCommerce checks the cart items on the cart and checkout pages, in the
	 * block cart and checkout, and before it places an order, so the shopper sees this before paying. An order being
	 * placed with such a recipient is stopped once, with an error.
	 *
	 * Renewals keep their recipient: it comes from the gifted subscription being renewed.
	 *
	 * @since 9.4.0
	 */
	public static function remove_disallowed_recipients() {
		if ( ! isset( WC()->cart ) ) {
			return;
		}

		$removed       = false;
		$product_names = array();

		foreach ( WC()->cart->cart_contents as $key => $cart_item ) {
			if ( empty( $cart_item['wcsg_gift_recipients_email'] ) || isset( $cart_item['subscription_renewal'] ) || self::has_allowed_recipient( $cart_item ) ) {
				continue;
			}

			unset( WC()->cart->cart_contents[ $key ]['wcsg_gift_recipients_email'] );
			$removed = true;

			// A bundle or composite child has no gift option of its own, so the notice names its container only.
			if ( isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product && ! WCS_ATT_Integration_PB_CP::is_bundle_type_cart_item( $cart_item ) ) {
				$product_names[] = $cart_item['data']->get_name();
			}
		}

		if ( ! $removed ) {
			return;
		}

		// Saves the cart, and groups the items into recurring carts again without the recipient.
		WC()->cart->calculate_totals();

		// The Store API passes on error notices only, and an error stops the classic checkout placing the order. On a
		// page view an error is not needed, and on the classic checkout page it would replace the form with a generic
		// "issues with the items in your cart" message that discards this notice.
		$notice_type = did_action( 'woocommerce_store_api_cart_errors' ) || did_action( 'woocommerce_checkout_process' ) ? 'error' : 'notice';

		foreach ( $product_names as $product_name ) {
			// translators: %1$s: product name.
			wc_add_notice( sprintf( __( '"%1$s" can no longer be bought as a gift, so its gift recipient has been removed.', 'woocommerce-subscriptions' ), $product_name ), $notice_type );
		}
	}

	/**
	 * Propagates a recipient email from a bundle/composite container cart item to all its child items.
	 *
	 * When a recipient is set on a parent container, the same email must be applied to all children
	 * so they stay in the same recurring cart group and inherit the gifting state.
	 *
	 * @param string $cart_item_key The cart item key of the container.
	 * @param string $recipient     The recipient email to propagate.
	 */
	public static function propagate_recipient_to_children( $cart_item_key, $recipient ) {
		if ( ! isset( WC()->cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}

		$cart_item  = WC()->cart->cart_contents[ $cart_item_key ];
		$child_keys = WCS_ATT_Integration_PB_CP::get_bundle_type_cart_items( $cart_item, false, true );

		foreach ( $child_keys as $child_key ) {
			if ( isset( WC()->cart->cart_contents[ $child_key ] ) ) {
				WC()->cart->cart_contents[ $child_key ]['wcsg_gift_recipients_email'] = $recipient;
			}
		}
	}

	/**
	 * Returns the relevant html (static/flat, interactive or none at all) depending on
	 * whether the cart item is a giftable cart item or is a gifted renewal item.
	 *
	 * @param array  $cart_item       The cart item.
	 * @param string $cart_item_key   The cart item key.
	 * @param string $print_or_return Wether to print or return the HTML content. Optional. Default behaviour is to return the string. Pass 'print' to print the HTML content directly.
	 * @return string Returns the HTML string if $print_or_return is set to 'return', otherwise prints the HTML and nothing is returned.
	 */
	public static function maybe_display_gifting_information( $cart_item, $cart_item_key, $print_or_return = 'return' ) {
		$output = '';

		// On checkout (not cart), skip gifting entirely for one-time items without subscription plans.
		// The checkout has no plan-switching radio buttons, so the scheme is
		// already determined from the cart. No reason to render a hidden container.
		if ( is_checkout()
			&& WCSG_Product::product_has_subscription_plans( $cart_item['data'] )
			&& ! WC_Subscriptions_Product::is_subscription( $cart_item['data'] ) ) {
			return $output; // empty string
		}

		if ( self::is_giftable_item( $cart_item ) ) {
			$email = empty( $cart_item['wcsg_gift_recipients_email'] ) ? '' : $cart_item['wcsg_gift_recipients_email'];

			// For products supporting subscription plans, but with one-time purchase active, render the container
			// hidden. JS will show it when the user selects a subscription plan.
			$should_hide = WCSG_Product::product_has_subscription_plans( $cart_item['data'] )
				&& ! WC_Subscriptions_Product::is_subscription( $cart_item['data'] );

			$output = WCS_Gifting::render_add_recipient_fields( $email, $cart_item_key, 'return', $should_hide );
		} elseif ( self::contains_gifted_renewal() ) {
			$recipient_user_id = self::get_recipient_from_cart_item( wcs_cart_contains_renewal() );
			$recipient_user    = get_userdata( $recipient_user_id );

			if ( $recipient_user ) {
				$output = wc_get_template_html(
					'html-flat-gifting-recipient-details.php',
					array( 'email' => $recipient_user->user_email ),
					'',
					plugin_dir_path( WC_Subscriptions::$plugin_file ) . 'templates/gifting/'
				);
			}
		}

		if ( 'return' === $print_or_return ) {
			return $output;
		} else {
			echo wp_kses(
				$output,
				array(
					'fieldset' => array(),
					'input'    => array(
						'type'           => array(),
						'id'             => array(),
						'class'          => array(),
						'style'          => array(),
						'value'          => array(),
						'checked'        => array(),
						'disabled'       => array(),
						'data-recipient' => array(),
						'name'           => array(),
						'placeholder'    => array(),
					),
					'label'    => array(
						'for' => array(),
					),
					'div'      => array(
						'class' => array(),
						'style' => array(),
					),
					'p'        => array(
						'class' => array(),
						'style' => array(),
						'id'    => array(),
					),
					'svg'      => array(
						'xmlns'       => array(),
						'viewbox'     => array(),
						'width'       => array(),
						'height'      => array(),
						'aria-hidden' => array(),
						'focusable'   => array(),
					),
					'path'     => array(
						'd' => array(),
					),
					'span'     => array(),
				)
			);
		}

		return '';
	}

	/**
	 * When setting up the cart for resubscribes or initial subscription payment carts, ensure the existing subscription recipient email is added to the cart item.
	 *
	 * @param array                       $cart_item_data Cart item data.
	 * @param array|WC_Order_Item_Product $line_item      Line item.
	 * @param WC_Order                    $subscription   Subscription or initial parent order.
	 * @return array Updated cart item data.
	 */
	public static function add_recipient_to_resubscribe_initial_payment_item( $cart_item_data, $line_item, $subscription ) {
		if ( ! is_array( $cart_item_data ) || ( ! is_array( $line_item ) && ! $line_item instanceof WC_Order_Item_Product ) ) {
			return $cart_item_data;
		}

		$recipient_user_id = 0;

		if ( $subscription instanceof WC_Order && isset( $line_item['wcsg_recipient'] ) && is_string( $line_item['wcsg_recipient'] ) ) {
			$recipient_user_id = substr( $line_item['wcsg_recipient'], strlen( 'wcsg_recipient_id_' ) );

		} elseif ( ! array_key_exists( 'subscription_renewal', $cart_item_data ) && WCS_Gifting::is_gifted_subscription( $subscription ) ) {
			$recipient_user_id = WCS_Gifting::get_recipient_user( $subscription );
		}

		if ( ! empty( $recipient_user_id ) ) {
			$recipient_user = get_userdata( $recipient_user_id );

			if ( $recipient_user ) {
				$cart_item_data['wcsg_gift_recipients_email'] = $recipient_user->user_email;
			}
		}

		if ( empty( $cart_item_data['wcsg_gift_recipients_email'] ) && isset( $cart_item_data['subscription_initial_payment'] )
			&& is_array( $cart_item_data['subscription_initial_payment'] ) && isset( $cart_item_data['subscription_initial_payment']['order_id'] )
			&& $subscription instanceof WC_Order && ! $subscription instanceof WC_Subscription
			&& $subscription->get_id() === $cart_item_data['subscription_initial_payment']['order_id'] ) {
			$email = self::get_initial_payment_recipient_email( $line_item, $subscription );
			if ( $email ) {
				$cart_item_data['wcsg_gift_recipients_email'] = $email;
			}
		}

		return $cart_item_data;
	}

	/**
	 * Recover a deferred recipient before successful payment has assigned a recipient user ID.
	 *
	 * The original cart key identifies the exact gifted line, including when the same product was bought
	 * for different recipients or the purchaser. Never infer the recipient from the product alone.
	 *
	 * @since 9.5.0
	 * @param mixed    $line_item Initial parent line item.
	 * @param WC_Order $order     Initial parent order.
	 * @return string Recipient email, or an empty string if the source cannot be established.
	 */
	private static function get_initial_payment_recipient_email( $line_item, $order ) {
		if ( ! $line_item instanceof WC_Order_Item_Product || $line_item->get_order_id() !== $order->get_id() ) {
			return '';
		}

		$cart_key = $line_item->get_meta( '_wcsg_cart_key' );
		if ( ! is_string( $cart_key ) || '' === $cart_key ) {
			return '';
		}

		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) as $child ) {
			if ( ! $child instanceof WC_Subscription || $child->get_parent_id() !== $order->get_id() ) {
				continue;
			}
			$email = $child->get_meta( '_recipient_user_email_address' );
			if ( ! is_string( $email ) || ! is_email( $email ) ) {
				continue;
			}
			foreach ( $child->get_items() as $child_item ) {
				if ( $cart_key === $child_item->get_meta( '_wcsg_cart_key' ) ) {
					return $email;
				}
			}
		}

		return '';
	}

	/**
	 * Checks the cart to see if it contains a gifted subscription renewal.
	 *
	 * @return bool
	 * @since 7.8.0 - Originally implemented in WooCommerce Subscriptions Gifting 1.0.
	 */
	public static function contains_gifted_renewal() {
		$cart_contains_gifted_renewal = false;

		$item = wcs_cart_contains_renewal();

		if ( $item ) {
			$cart_contains_gifted_renewal = WCS_Gifting::is_gifted_subscription( $item['subscription_renewal']['subscription_id'] );
		}

		return $cart_contains_gifted_renewal;
	}

	/**
	 * Checks the cart to see if a gift recipient email is set.
	 *
	 * @return bool
	 * @since 7.8.0 - Originally implemented in WooCommerce Subscriptions Gifting 1.0.
	 */
	public static function contains_gift_recipient_email() {
		$has_recipient_email = false;

		if ( ! empty( WC()->cart->cart_contents ) ) {
			foreach ( WC()->cart->cart_contents as $cart_item ) {
				if ( ! empty( $cart_item['wcsg_gift_recipients_email'] ) ) {
					$has_recipient_email = true;
					break;
				}
			}
		}

		return $has_recipient_email;
	}

	/**
	 * Retrieve a recipient user's ID from a cart item.
	 *
	 * @param array $cart_item Cart item.
	 * @return string the recipient id. If the cart item doesn't belong to a recipient an empty string is returned
	 * @since 7.8.0 - Originally implemented in WooCommerce Subscriptions Gifting 1.0.1.
	 */
	public static function get_recipient_from_cart_item( $cart_item ) {
		$recipient_email   = '';
		$recipient_user_id = '';

		if ( isset( $cart_item['subscription_renewal'] ) && WCS_Gifting::is_gifted_subscription( $cart_item['subscription_renewal']['subscription_id'] ) ) {
			$recipient_id    = WCS_Gifting::get_recipient_user( wcs_get_subscription( $cart_item['subscription_renewal']['subscription_id'] ) );
			$recipient       = get_user_by( 'id', $recipient_id );
			$recipient_email = $recipient->user_email;
		} elseif ( isset( $cart_item['wcsg_gift_recipients_email'] ) ) {
			$recipient_email = $cart_item['wcsg_gift_recipients_email'];
		}

		if ( ! empty( $recipient_email ) ) {
			$recipient_user_id = email_exists( $recipient_email );
		}

		return $recipient_user_id;
	}

	/**
	 * Remove recipient line item meta from order again cart item meta. This meta is re-added to the line item after
	 * checkout and so doesn't need to copied through the cart in this way.
	 *
	 * @param array $cart_item_data Cart item data.
	 * @return array Updated cart item data.
	 * @since 7.8.0 - Originally implemented in WooCommerce Subscriptions Gifting 1.0.1.
	 */
	public static function remove_recipient_from_order_again_cart_item_meta( $cart_item_data ) {

		foreach ( array( 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ) as $subscription_order_again_key ) {
			if ( isset( $cart_item_data[ $subscription_order_again_key ]['custom_line_item_meta']['wcsg_recipient'] ) ) {
				unset( $cart_item_data[ $subscription_order_again_key ]['custom_line_item_meta']['wcsg_recipient'] );
			}
		}

		return $cart_item_data;
	}

	/**
	 * Maybe print gifting HTML elements.
	 *
	 * @param array  $cart_item     The cart item array data.
	 * @param string $cart_item_key The cart item key.
	 * @since 7.8.0 - Originally implemented in WooCommerce Subscriptions Gifting 2.0.1.
	 */
	public static function print_gifting_option_cart( $cart_item, $cart_item_key ) {
		self::maybe_display_gifting_information( $cart_item, $cart_item_key, 'print' );
	}

	/** Deprecated **/

	/**
	 * Returns gifting ui html elements displaying the email of the recipient.
	 *
	 * @param string $cart_item_key The key of the cart item being displayed in the mini cart.
	 * @param string $email The email of the gift recipient.
	 * @deprecated 2.0.1
	 */
	public static function generate_static_gifting_html( $cart_item_key, $email ) {
		wcs_deprecated_function( __METHOD__, '2.0.1', "the 'html-flat-gifting-recipient-details.php' template. For example usage, see " . __METHOD__ );

		ob_start();
		wc_get_template( 'html-flat-gifting-recipient-details.php', array( 'email' => $email ), '', plugin_dir_path( WC_Subscriptions::$plugin_file ) . 'templates/gifting/' );
		return ob_get_clean();
	}
}
