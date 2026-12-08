<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Point of entry for our 'linked downloadable files' functionality.
 *
 * Along with other classes in this directory, this used to exist as a standalone plugin (important to note because, for
 * backwards compatibility reasons, that may place limits on future refactoring).
 *
 * The overall goal is to let merchants associate individual downloadable products with subscription products.
 * Customers who purchase the subscription product then automatically are granted acccess to the relevant downloadable
 * files.
 *
 * This class sets up the functionality, and also provides a high-level interface through methods such as
 * get_order_downloads( $order ) and get_subscriptions( $product_id ).
 *
 * @since 8.1.0
 */
class WC_Subscription_Downloads {
	/**
	 * Initialize the various subsystems that drive 'linked downloadable files' functionality.
	 */
	public static function setup(): void {

		if ( WC_Subscription_Downloads_Settings::is_enabled() ) {
			new WC_Subscription_Downloads_Order();

			if ( is_admin() ) {
				new WC_Subscription_Downloads_Products();
				new WC_Subscription_Downloads_Ajax();
			} else {
				// Outside admin (WP Cron, REST, WP-CLI) no save handlers are registered, so listen
				// for product status transitions to keep download permissions in sync, e.g. when
				// a scheduled downloadable product is published by cron.
				add_action( 'transition_post_status', array( WC_Subscription_Downloads_Products::class, 'maybe_sync_on_status_transition' ), 10, 3 );
			}
		}

		// Needs to load on admin even when downloads is disabled.
		// To ensure the settings are added to the subscription settings page.
		if ( is_admin() ) {
			new WC_Subscription_Downloads_Settings();
		}
	}

	/**
	 * Install the plugin.
	 *
	 * @return void
	 */
	public static function install() {
		new WC_Subscription_Downloads_Install();
	}

	/**
	 * Given the ID of a downloadable product, returns an array of linked subscription product IDs.
	 *
	 * @param  int $product_id
	 *
	 * @return array
	 */
	public static function get_subscriptions( $product_id ) {
		global $wpdb;

		$query = $wpdb->get_results( $wpdb->prepare( "SELECT subscription_id FROM {$wpdb->prefix}woocommerce_subscription_downloads WHERE product_id = %d", $product_id ), ARRAY_A );

		$subscriptions = array();
		foreach ( $query as $item ) {
			$subscriptions[] = $item['subscription_id'];
		}

		return $subscriptions;
	}

	/**
	 * Get downloadable products from a subscription.
	 *
	 * @param  int $subscription_id
	 *
	 * @return array
	 */
	public static function get_downloadable_products( $subscription_id, $subscription_variable_id = '' ) {
		global $wpdb;

		$query = $wpdb->get_results( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}woocommerce_subscription_downloads WHERE subscription_id = %d OR subscription_id = %d", $subscription_id, $subscription_variable_id ), ARRAY_A );

		$products = array();
		foreach ( $query as $item ) {
			$products[] = $item['product_id'];
		}

		return $products;
	}

	/**
	 * Get order download files.
	 *
	 * @param  WC_Order $order Order data.
	 *
	 * @return array           Download data (name, file and download_url).
	 */
	public static function get_order_downloads( $order ) {
		$downloads = array();

		if ( class_exists( 'WC_Subscriptions_Core_Plugin' ) || version_compare( WC_Subscriptions::$version, '2.0.0', '>=' ) ) {
			$contains_subscription = wcs_order_contains_subscription( $order );
		} else {
			$contains_subscription = WC_Subscriptions_Order::order_contains_subscription( $order );
		}

		if ( 0 < count( $order->get_items() ) && $contains_subscription && $order->is_download_permitted() ) {
			foreach ( $order->get_items() as $item ) {

				// Gets the downloadable products.
				$downloadable_products = self::get_downloadable_products( $item['product_id'], $item['variation_id'] );

				if ( $downloadable_products ) {
					foreach ( $downloadable_products as $product_id ) {
						$_item = array(
							'product_id'   => $product_id,
							'variation_id' => '',
						);

						// Get the download data.
						if ( version_compare( WC_VERSION, '3.0', '<' ) ) {
							$_downloads = $order->get_item_downloads( $_item );
						} else {
							$order_item = new WC_Order_Item_Product();
							$product    = wc_get_product( $product_id );
							if ( empty( $product ) ) {
								continue;
							}
							$order_item->set_product( $product );
							$order_item->set_order_id( $order->get_id() );
							$_downloads = $order_item->get_item_downloads();
						}

						if ( empty( $_downloads ) ) {
							continue;
						}

						foreach ( $_downloads as $download ) {
							$downloads[] = $download;
						}
					}
				}
			}
		}

		return $downloads;
	}

	/**
	 * Adds a linked downloadable product to a subscription as a zero-cost line item, when the
	 * "Show shared downloadable products in subscription details" setting (or the filter below) asks for it.
	 *
	 * Called wherever a linked product's download permission is granted to a subscription: on
	 * activation, when a product is linked to a subscription product that already has subscribers,
	 * and when a linked product is published. A subscription that already carries the product as a
	 * line item is left unchanged, without running the filter, so repeated grants never duplicate the
	 * item. Callers decide which subscriptions qualify (for example, only active ones).
	 *
	 * @internal Not part of the public API; it may change without a deprecation notice.
	 *
	 * @since 9.5.0
	 *
	 * @param WC_Product      $product      The linked downloadable product.
	 * @param WC_Subscription $subscription The subscription receiving the download permission.
	 *
	 * @return bool True when a line item was added.
	 */
	public static function maybe_add_downloadable_line_item( $product, $subscription ) {
		if ( ! $product instanceof WC_Product || ! $subscription instanceof WC_Subscription ) {
			return false;
		}

		if ( ! $product->exists() || ! $product->is_downloadable() || ! self::may_add_downloadable_line_items() ) {
			return false;
		}

		// An item the customer's cart can't add would fail renewal, early renewal and resubscribe
		// carts. Its files stay available through the download permission either way.
		if ( ! self::is_purchasable_by_customers( $product ) ) {
			return false;
		}

		// wcs_order_contains_product() compares canonical IDs, so a linked downloadable variation
		// matches its own line item rather than the parent's.
		if ( wcs_order_contains_product( $subscription, $product ) ) {
			return false;
		}

		/**
		 * Controls whether linked downloadable products are added as zero-cost line items on the subscription.
		 *
		 * When false, download permissions are still granted via the permissions table, but no
		 * line items are added to the subscription. This improves performance for subscriptions
		 * with many linked downloadable products.
		 *
		 * Since 9.5.0 this also runs when a downloadable product is linked to a subscription product
		 * with existing subscribers and when a linked product is published, so it can run outside a
		 * subscription status change: on product save in admin and REST, and from cron or WP-CLI. It
		 * is not run when the subscription already has the product as a line item, or when the
		 * product can't be purchased by customers (not published, or no price), and returning true
		 * does not add the item in those cases.
		 *
		 * @param bool            $add_as_line_item Whether to add the product as a line item.
		 * @param WC_Product      $product          The downloadable product.
		 * @param WC_Subscription $subscription     The subscription.
		 *
		 * @since 8.5.0
		 */
		$add_as_line_item = apply_filters(
			'woocommerce_subscriptions_add_downloadable_product_line_item',
			WC_Subscription_Downloads_Settings::add_line_items_enabled(),
			$product,
			$subscription
		);

		if ( ! $add_as_line_item ) {
			return false;
		}

		// Skip wrong recalculation of totals by adding a 0 amount Subscriptions.
		$item_id = $subscription->add_product( $product, 1, array( 'totals' => self::get_zero_cost_totals() ) );

		if ( ! $item_id ) {
			wc_get_logger()->warning(
				sprintf(
					'Failed to add linked downloadable product #%1$d as a line item on subscription #%2$d.',
					$product->get_id(),
					$subscription->get_id()
				)
			);

			return false;
		}

		self::restore_zero_cost_totals( $subscription, $item_id );

		return true;
	}

	/**
	 * Whether linked downloadable products can be added as line items at all: the setting is on, or a
	 * callback on woocommerce_subscriptions_add_downloadable_product_line_item may turn it on.
	 *
	 * Lets callers skip loading and checking each subscriber when no item could be added.
	 *
	 * @internal Not part of the public API; it may change without a deprecation notice.
	 *
	 * @since 9.5.0
	 *
	 * @return bool
	 */
	public static function may_add_downloadable_line_items() {
		return WC_Subscription_Downloads_Settings::add_line_items_enabled() || has_filter( 'woocommerce_subscriptions_add_downloadable_product_line_item' );
	}

	/**
	 * Whether a customer's cart can add the product, whoever is running the current request.
	 *
	 * WC_Product::is_purchasable() treats a product the current user can edit as viewable, so an
	 * administrator saving a product sees a variation of a draft or private parent as purchasable while
	 * the customer's renewal cart rejects it. Checking public visibility first leaves price and the
	 * woocommerce_is_purchasable filters as the rest of the decision. Those filters still run in the
	 * current request's context.
	 *
	 * This is stricter than the download permission, which only needs the linked product itself to have a
	 * public status: a customer can download a variation's files while its parent is unpublished, but the
	 * variation is only added as a line item once the customer could also buy it.
	 *
	 * @param WC_Product $product The linked downloadable product.
	 *
	 * @return bool
	 */
	private static function is_purchasable_by_customers( $product ) {
		$is_public = is_callable( array( $product, 'is_publicly_viewable' ) ) ? $product->is_publicly_viewable() : self::is_publicly_viewable_fallback( $product );

		return $is_public && $product->is_purchasable();
	}

	/**
	 * Mirrors WC_Product::is_publicly_viewable() from WooCommerce 11.1 for WooCommerce 11.0. Remove once 11.1 is
	 * the minimum.
	 *
	 * @param WC_Product $product The linked downloadable product.
	 *
	 * @return bool
	 */
	private static function is_publicly_viewable_fallback( $product ) {
		$parent_id = $product->get_parent_id();

		return 'publish' === $product->get_status() && ( ! $parent_id || 'publish' === get_post_status( $parent_id ) );
	}

	/**
	 * Totals for a linked product's zero-cost line item.
	 *
	 * @return array
	 */
	private static function get_zero_cost_totals() {
		return array(
			'subtotal'     => wc_format_decimal( 0 ),
			'total'        => wc_format_decimal( 0 ),
			'subtotal_tax' => wc_format_decimal( 0 ),
			'tax'          => wc_format_decimal( 0 ),
		);
	}

	/**
	 * Sets a just-added linked line item back to zero cost if something repriced it on creation.
	 *
	 * WCS_ATT_Order::apply_matching_scheme_discount_to_order_item() reprices new subscription items on
	 * woocommerce_new_order_item during admin AJAX requests when the product has a plan matching the
	 * subscription. It changes the item instance add_product() stored on the subscription, so that
	 * instance is updated and saved, keeping the database and the caller's subscription object in step.
	 *
	 * @param WC_Subscription $subscription The subscription the item was added to.
	 * @param int             $item_id      The new line item's ID.
	 *
	 * @return void
	 */
	private static function restore_zero_cost_totals( $subscription, $item_id ) {
		$item = $subscription->get_item( $item_id, false );

		if ( ! $item instanceof WC_Order_Item_Product || ( 0.0 === (float) $item->get_subtotal() && 0.0 === (float) $item->get_total() ) ) {
			return;
		}

		$totals = self::get_zero_cost_totals();

		$item->set_subtotal( $totals['subtotal'] );
		$item->set_total( $totals['total'] );
		$item->set_subtotal_tax( $totals['subtotal_tax'] );
		$item->set_total_tax( $totals['tax'] );
		$item->save();
	}

	/**
	 * Get linked downloadable items for a subscription in the format expected by WC's order-downloads.php template.
	 *
	 * This queries the subscription downloads mapping table to find linked downloadable products,
	 * rather than relying on the subscription's line items. This is necessary when downloadable
	 * products are not added as line items on the subscription (for performance reasons).
	 *
	 * When $limit is set, only that many product IDs are loaded and processed, avoiding the
	 * performance cost of loading all linked products. The total count of linked products is
	 * always returned to allow callers to show "View all N downloads" links.
	 *
	 * @param WC_Subscription $subscription The subscription object.
	 * @param int             $limit        Maximum number of products to load. 0 for unlimited.
	 *
	 * @since 8.5.0
	 *
	 * @return array {
	 *     @type array[] $downloads   Downloads in the get_downloadable_items() format.
	 *     @type int     $total_products Total number of linked downloadable product IDs (before limit).
	 * }
	 */
	public static function get_subscription_linked_downloads( $subscription, $limit = 0 ) {
		$downloads = array();

		if ( ! $subscription->is_download_permitted() ) {
			return array(
				'downloads'      => $downloads,
				'total_products' => 0,
			);
		}

		// Collect all unique linked product IDs first (cheap DB queries only).
		$all_product_ids = self::get_all_linked_product_ids( $subscription );
		$total_products  = count( $all_product_ids );

		// Apply limit to avoid loading all products when only a subset is needed.
		$product_ids_to_load = $limit > 0 ? array_slice( $all_product_ids, 0, $limit ) : $all_product_ids;

		if ( empty( $product_ids_to_load ) ) {
			return array(
				'downloads'      => $downloads,
				'total_products' => $total_products,
			);
		}

		// Batch-load products in a single query instead of individual wc_get_product() calls.
		$products_map = self::batch_load_products( $product_ids_to_load );

		foreach ( $product_ids_to_load as $product_id ) {
			if ( ! isset( $products_map[ $product_id ] ) ) {
				continue;
			}

			$product = $products_map[ $product_id ];

			if ( ! $product->is_downloadable() ) {
				continue;
			}

			// Create a temporary order item to check download permissions.
			$order_item = new WC_Order_Item_Product();
			$order_item->set_product( $product );
			$order_item->set_order_id( $subscription->get_id() );
			$item_downloads = $order_item->get_item_downloads();

			if ( empty( $item_downloads ) ) {
				continue;
			}

			foreach ( $item_downloads as $file ) {
				$downloads[] = array(
					'download_url'        => $file['download_url'],
					'download_id'         => $file['id'],
					'product_id'          => $product->get_id(),
					'product_name'        => $product->get_name(),
					'product_url'         => $product->is_visible() ? $product->get_permalink() : '',
					'download_name'       => $file['name'],
					'order_id'            => $subscription->get_id(),
					'order_key'           => $subscription->get_order_key(),
					'downloads_remaining' => $file['downloads_remaining'],
					'access_expires'      => $file['access_expires'],
					'file'                => array(
						'name' => $file['name'],
						'file' => $file['file'],
					),
				);
			}
		}

		return array(
			'downloads'      => $downloads,
			'total_products' => $total_products,
		);
	}

	/**
	 * Collect all unique linked downloadable product IDs for a subscription.
	 *
	 * This only runs the lightweight mapping table queries, without loading any product objects.
	 *
	 * @param WC_Subscription $subscription The subscription object.
	 *
	 * @since 8.5.0
	 *
	 * @return int[] Unique product IDs.
	 */
	private static function get_all_linked_product_ids( $subscription ) {
		$all_product_ids = array();

		foreach ( $subscription->get_items() as $item ) {
			$downloadable_products = self::get_downloadable_products( $item['product_id'], $item['variation_id'] );

			foreach ( $downloadable_products as $product_id ) {
				$all_product_ids[ $product_id ] = true;
			}
		}

		return array_keys( $all_product_ids );
	}

	/**
	 * Batch-load product objects by ID in a single query.
	 *
	 * @param int[] $product_ids Product IDs to load.
	 *
	 * @since 8.5.0
	 *
	 * @return WC_Product[] Map of product_id => WC_Product.
	 */
	private static function batch_load_products( $product_ids ) {
		$products_map = array();

		if ( empty( $product_ids ) ) {
			return $products_map;
		}

		$products = wc_get_products(
			array(
				'include' => $product_ids,
				'limit'   => count( $product_ids ),
				'status'  => 'publish',
			)
		);

		foreach ( $products as $product ) {
			$products_map[ $product->get_id() ] = $product;
		}

		return $products_map;
	}
}
