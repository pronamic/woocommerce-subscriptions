<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * WooCommerce Subscription Downloads Products.
 *
 * @package  WC_Subscription_Downloads_Products
 */
class WC_Subscription_Downloads_Products {
	public const EDITOR_UPDATE                    = 'wcsubs_subscription_download_relationships';
	public const RELATIONSHIP_DOWNLOAD_TO_SUB     = 'download-to-sub';
	public const RELATIONSHIP_VAR_DOWNLOAD_TO_SUB = 'var-download-to-sub';
	public const RELATIONSHIP_SUB_TO_DOWNLOAD     = 'sub-to-download';
	public const RELATIONSHIP_VAR_SUB_TO_DOWNLOAD = 'var-sub-to-download';

	/**
	 * Whether this request has already reported a refused relationship change.
	 *
	 * @var bool
	 */
	private bool $refusal_reported = false;

	/**
	 * Products actions.
	 *
	 * @since 9.2.0 Added the `$register_hooks` parameter.
	 *
	 * @param bool $register_hooks Whether to register the product save and editor hooks. Pass false when the caller
	 *                             invokes the handler methods directly, e.g. from the non-admin status transition
	 *                             listener, to avoid the save hooks running the sync a second time in the same request.
	 */
	public function __construct( bool $register_hooks = true ) {
		if ( $register_hooks ) {
			add_action( 'woocommerce_product_options_downloads', array( $this, 'simple_write_panel_options' ) );
			add_action( 'woocommerce_variation_options_download', array( $this, 'variable_write_panel_options' ), 10, 3 );
			add_action( 'woocommerce_product_options_pricing', array( $this, 'subscription_product_editor_ui' ) );
			add_action( 'woocommerce_variable_subscription_pricing', array( $this, 'variable_subscription_product_editor_ui' ), 10, 3 );

			add_action( 'save_post_product', array( $this, 'handle_product_save' ) );
			add_action( 'save_post_product_variation', array( $this, 'handle_product_variation_save' ) );
			add_action( 'woocommerce_save_product_variation', array( $this, 'handle_product_variation_save' ) );
			add_action( 'woocommerce_update_product', array( $this, 'handle_product_save' ) );
			add_action( 'woocommerce_update_product_variation', array( $this, 'handle_product_variation_save' ) );

			add_action( 'init', array( $this, 'init' ) );
		}
	}

	public function init() {
		add_action( 'woocommerce_product_duplicate', array( $this, 'save_subscriptions_when_duplicating_product' ), 10, 2 );
	}

	/**
	 * Sync download permissions when a product's status transitions outside of wp-admin.
	 *
	 * In admin requests the constructor-registered save hooks handle this. Outside admin
	 * (WP Cron scheduled publishing, REST API, WP-CLI) no instance is created, so this
	 * listener routes status transitions into the same sync logic. It intentionally
	 * ignores same-status saves (e.g. wp_update_post() title edits or REST updates that
	 * do not change the status) and transitions that do not change public visibility,
	 * so those saves never trigger a permission revoke and re-grant, which would reset
	 * customers' download counts.
	 *
	 * Only the status transition itself is synced: a combined save that changes the
	 * status AND downloadable properties in one request fires this listener before the
	 * product meta persists, so it may read pre-save meta.
	 *
	 * @since 9.2.0
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       The post object.
	 *
	 * @return void
	 */
	public static function maybe_sync_on_status_transition( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status ) {
			return;
		}

		// A just-created post cannot have linked-subscription mapping rows yet, so there is
		// nothing to sync; skipping keeps bulk REST/CLI imports free of per-product queries.
		if ( 'new' === $old_status ) {
			return;
		}

		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		$new_status_object = get_post_status_object( $new_status );
		$old_status_object = get_post_status_object( $old_status );
		$new_is_public     = $new_status_object && $new_status_object->public;
		$old_is_public     = $old_status_object && $old_status_object->public;

		if ( $new_is_public === $old_is_public ) {
			return;
		}

		$handler = new self( false );

		if ( 'product_variation' === $post->post_type ) {
			$handler->handle_product_variation_save( $post->ID );
		} else {
			$handler->handle_product_save( $post->ID );
		}
	}

	/**
	 * Handle product save - generic handler for all product updates.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public function handle_product_save( $post_id ) {
		// Bail if this is an autosave or revision.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$product = wc_get_product( $post_id );

		if ( ! $product ) {
			return;
		}

		$product_is_downloadable = $product->is_downloadable();
		$product_is_subscription = $product->is_type( array( 'subscription', 'variable-subscription' ) );

		// We do not allow downloadable subscription products to be linked with other subscription products; this is
		// principally to avoid confusion (though it would be technically feasible).
		if ( $product_is_subscription && ! $product_is_downloadable ) {
			$this->handle_subscription_product_save( $post_id );
		} elseif ( ! $product_is_subscription && $product_is_downloadable ) {
			$this->handle_downloadable_product_save( $post_id );
		}
	}

	/**
	 * Handle product variation save - generic handler for all variation updates.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public function handle_product_variation_save( $post_id ) {
		// Bail if this is an autosave or revision.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$variation = wc_get_product( $post_id );
		if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
			return;
		}

		// Handle downloadable variations (they link TO subscriptions).
		if ( $variation->is_downloadable() ) {
			$this->handle_downloadable_product_save( $post_id );
		}

		// Handle subscription variations (they link TO downloadable products).
		$parent = wc_get_product( $variation->get_parent_id() );

		if ( $parent && $parent->is_type( 'variable-subscription' ) ) {
			$this->handle_subscription_product_save( $post_id );
		}
	}

	/**
	 * Reduce raw POSTed ids to usable integers.
	 *
	 * The array_map() is load-bearing beyond the cast: it is the registered sanitizer for semgrep's
	 * audit.php.lang.misc.array-filter-no-callback rule, so removing it reintroduces that finding.
	 *
	 * @param mixed $raw Raw request value, expected to be an array of ids.
	 *
	 * @return int[]
	 */
	private function sanitize_ids( $raw ) {
		return array_filter( array_map( 'intval', (array) $raw ) );
	}

	/**
	 * Determines whether the current user may edit a product involved in a relationship save.
	 *
	 * A variation is authorized through its parent product. 'product_variation' is registered without map_meta_cap,
	 * so 'edit_product' against a variation id collapses to the primitive capability and the id itself is never
	 * consulted: the check reads as object-scoped while behaving like a role check. Authorizing the parent, which is
	 * a 'product', restores the object scope.
	 *
	 * @since 9.3.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @return bool
	 */
	private function current_user_can_edit_product( WC_Product $product ): bool {
		$authorize_against = 'product_variation' === get_post_type( $product->get_id() ) ? $product->get_parent_id() : $product->get_id();

		return $authorize_against > 0 && current_user_can( 'edit_product', $authorize_against );
	}

	/**
	 * Reduces a submitted set of relationship ids to the changes the current user is authorized to make.
	 *
	 * Each id names a second product the save acts on, and linking or unlinking one grants or revokes download
	 * permissions for every customer already subscribed against it. Filtering the submitted set alone is not enough:
	 * an id the user cannot edit would drop out of the set, the diff would read that as a removal, and the guard
	 * would revoke a subscriber's downloads. Ids the user cannot edit therefore keep the state they already have.
	 *
	 * An id that names no product is a different case. Nothing can be granted or revoked through it, so it is
	 * dropped rather than preserved: that keeps a stored row for a since-deleted product clearable, as it was
	 * before these checks existed.
	 *
	 * @since 9.3.0
	 *
	 * @param int[] $submitted Relationship ids posted with the save.
	 * @param int[] $current   Relationship ids currently stored against the product being saved.
	 *
	 * @return int[] Relationship ids to store.
	 */
	private function authorized_relationship_ids( array $submitted, array $current ): array {
		$submitted  = array_map( 'intval', $submitted );
		$current    = array_map( 'intval', $current );
		$authorized = array();
		$refused    = false;

		foreach ( $submitted as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				continue;
			}

			if ( $this->current_user_can_edit_product( $product ) ) {
				$authorized[] = $id;
			} elseif ( ! in_array( $id, $current, true ) ) {
				$refused = true;
			}
		}

		foreach ( $current as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product || $this->current_user_can_edit_product( $product ) ) {
				continue;
			}

			$authorized[] = $id;

			if ( ! in_array( $id, $submitted, true ) ) {
				$refused = true;
			}
		}

		if ( $refused ) {
			$this->report_refused_relationship_changes();
		}

		return array_values( array_unique( $authorized ) );
	}

	/**
	 * Tells the user that part of the change they submitted was refused. Reports once per request.
	 *
	 * @since 9.3.0
	 *
	 * @return void
	 */
	private function report_refused_relationship_changes(): void {
		// The relationship ids only arrive with an editor form post, but the save hooks this runs on also fire from
		// REST, WP-CLI and cron, where wcs_add_admin_notice() is not loaded.
		if ( $this->refusal_reported || ! function_exists( 'wcs_add_admin_notice' ) ) {
			return;
		}

		$this->refusal_reported = true;

		wcs_add_admin_notice(
			__( 'Some of the linked products could not be changed, because you do not have permission to edit them. Those links were left as they were.', 'woocommerce-subscriptions' ),
			'error'
		);
	}

	/**
	 * Handle save for downloadable products (simple or variation).
	 * These products link TO subscription products.
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @return void
	 */
	private function handle_downloadable_product_save( $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return;
		}

		// The submitted ids are only as trustworthy as the product they hang off, and WooCommerce's variation save
		// path checks a class-level capability rather than this variation before firing our hooks. The status sync
		// at the end of this method is deliberately outside the check: it runs on every save, including unattended
		// ones with no current user.
		$can_edit_product = $this->current_user_can_edit_product( $product );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if (
			$can_edit_product
			&& isset( $_POST[ self::RELATIONSHIP_VAR_DOWNLOAD_TO_SUB . $product_id ] )
			&& wp_verify_nonce( $_POST[ self::RELATIONSHIP_VAR_DOWNLOAD_TO_SUB . $product_id ], self::EDITOR_UPDATE )
		) {
			$subscription_ids = wc_clean( wp_unslash( $_POST['_variable_subscription_downloads_ids'][ $product_id ] ?? array() ) );
			$subscription_ids = $this->sanitize_ids( $subscription_ids );
			$subscription_ids = $this->authorized_relationship_ids( $subscription_ids, WC_Subscription_Downloads::get_subscriptions( $product_id ) );
			$this->update_subscription_downloads( $product_id, $subscription_ids );
		}

		if (
			$can_edit_product
			&& isset( $_POST[ self::RELATIONSHIP_DOWNLOAD_TO_SUB ] )
			&& wp_verify_nonce( $_POST[ self::RELATIONSHIP_DOWNLOAD_TO_SUB ], self::EDITOR_UPDATE )
		) {
			$subscription_ids = wc_clean( wp_unslash( $_POST['_subscription_downloads_ids'] ?? array() ) );
			$subscription_ids = $this->sanitize_ids( $subscription_ids );
			$subscription_ids = $this->authorized_relationship_ids( $subscription_ids, WC_Subscription_Downloads::get_subscriptions( $product_id ) );
			$this->update_subscription_downloads( $product_id, $subscription_ids );
		}

		// Observe and act on product status changes (regardless of whether they were made from within the product
		// editor, therefore we don't care about nonce checks here).
		$this->assess_downloadable_product_status( $product_id );
		// phpcs:enable
	}

	/**
	 * Handle save for subscription products (simple subscription or variation).
	 * These products link TO downloadable products.
	 *
	 * @param int $product_id Subscription product or variation ID.
	 *
	 * @return void
	 */
	private function handle_subscription_product_save( $product_id ) {
		$product = wc_get_product( $product_id );

		// As in handle_downloadable_product_save(): the submitted ids are only as trustworthy as the product they
		// hang off. This handler does nothing but act on them, so an unauthorized save can stop here.
		if ( ! $product || ! $this->current_user_can_edit_product( $product ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if (
			isset( $_POST[ self::RELATIONSHIP_VAR_SUB_TO_DOWNLOAD . $product_id ] )
			&& wp_verify_nonce( $_POST[ self::RELATIONSHIP_VAR_SUB_TO_DOWNLOAD . $product_id ], self::EDITOR_UPDATE )
		) {
			$product_ids = wc_clean( wp_unslash( $_POST[ '_subscription_linked_downloadable_products_' . $product_id ] ?? array() ) );
			$product_ids = $this->sanitize_ids( $product_ids );
			$product_ids = $this->authorized_relationship_ids( $product_ids, WC_Subscription_Downloads::get_downloadable_products( $product_id ) );
			$this->update_subscription_products( $product_id, $product_ids );
			return;
		}

		if (
			isset( $_POST[ self::RELATIONSHIP_SUB_TO_DOWNLOAD ] )
			&& wp_verify_nonce( $_POST[ self::RELATIONSHIP_SUB_TO_DOWNLOAD ], self::EDITOR_UPDATE )
		) {
			$product_ids = wc_clean( wp_unslash( (array) ( $_POST['_subscription_linked_downloadable_products'] ?? array() ) ) );
			$product_ids = $this->sanitize_ids( $product_ids );
			$product_ids = $this->authorized_relationship_ids( $product_ids, WC_Subscription_Downloads::get_downloadable_products( $product_id ) );
			$this->update_subscription_products( $product_id, $product_ids );
		}
		// phpcs:enable
	}

	/**
	 * Assess downloadable product status and adjust permissions accordingly.
	 * Called when no form data is available (e.g., status change, REST API update, file changes).
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	private function assess_downloadable_product_status( $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_downloadable() ) {
			return;
		}

		$status_object = get_post_status_object( $product->get_status() );
		$is_public     = $status_object && $status_object->public;

		// Always revoke existing permissions first to ensure clean state.
		// This handles file changes and status transitions.
		$this->revoke_permissions_for_product( $product_id );

		// Grant fresh permissions only if product is public.
		if ( $is_public ) {
			$this->grant_permissions_for_product( $product_id );
		}
	}

	/**
	 * Simple product write panel options.
	 */
	public function simple_write_panel_options() {
		global $post;
		?>
			<p class="form-field _subscription_downloads_field hide_if_subscription">
				<label for="subscription-downloads-ids"><?php esc_html_e( 'Linked subscription products', 'woocommerce-subscriptions' ); ?></label>

				<select id="subscription-downloads-ids" multiple="multiple" data-action="wc_subscription_downloads_search" data-placeholder="<?php esc_attr_e( 'Select subscriptions', 'woocommerce-subscriptions' ); ?>" class="subscription-downloads-ids wc-product-search" name="_subscription_downloads_ids[]" style="width: 50%;">
					<?php
					$subscriptions_ids = WC_Subscription_Downloads::get_subscriptions( $post->ID );

					if ( $subscriptions_ids ) {
						foreach ( $subscriptions_ids as $subscription_id ) {
							$subscription = wc_get_product( $subscription_id );

							if ( $subscription ) {
								echo '<option value="' . esc_attr( $subscription_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $subscription->get_formatted_name() ) ) . '</option>';
							}
						}
					}
					?>
				</select>

				<span class="description"><?php esc_html_e( 'Select subscription products that will include this downloadable product.', 'woocommerce-subscriptions' ); ?></span>
				<?php wp_nonce_field( self::EDITOR_UPDATE, self::RELATIONSHIP_DOWNLOAD_TO_SUB, false ); ?>
			</p>

		<?php
	}

	/**
	 * Variable product write panel options.
	 */
	public function variable_write_panel_options( $loop, $variation_data, $variation ) {
		?>
			<tr class="show_if_variation_downloadable">
				<td colspan="2">
					<p class="form-field _subscription_downloads_field form-row form-row-full hide_if_variable-subscription">
						<label><?php esc_html_e( 'Linked subscription products', 'woocommerce-subscriptions' ); ?>:</label>
						<?php echo wc_help_tip( wc_sanitize_tooltip( __( 'Select subscription products that will include this downloadable product.', 'woocommerce-subscriptions' ) ) ); ?>

						<select multiple="multiple" data-placeholder="<?php esc_html_e( 'Select subscriptions', 'woocommerce-subscriptions' ); ?>" class="subscription-downloads-ids wc-product-search" name="_variable_subscription_downloads_ids[<?php echo esc_attr( $variation->ID ); ?>][]" style="width: 100%">
							<?php
							$subscriptions_ids = WC_Subscription_Downloads::get_subscriptions( $variation->ID );
							if ( $subscriptions_ids ) {
								foreach ( $subscriptions_ids as $subscription_id ) {
									$subscription = wc_get_product( $subscription_id );

									if ( $subscription ) {
										echo '<option value="' . esc_attr( $subscription_id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $subscription->get_formatted_name() ) ) . '</option>';
									}
								}
							}
							?>
						</select>
						<?php wp_nonce_field( self::EDITOR_UPDATE, self::RELATIONSHIP_VAR_DOWNLOAD_TO_SUB . $variation->ID, false ); ?>
					</p>
				</td>
			</tr>
		<?php
	}

	/**
	 * Adds a field with which to link the subscription product (the product being edited) with zero-or-many
	 * downloadable products.
	 *
	 * @return void
	 */
	public function subscription_product_editor_ui(): void {
		global $post;

		if ( ! $post instanceof WP_Post ) {
			wc_get_logger()->warning(
				'Unable to add the downloadable products selector to the product editor (global post object is unavailable).',
				array( 'backtrace' => true )
			);

			return;
		}

		$description     = esc_html__( 'Select simple and variable downloadable products that will be included with this subscription product.', 'woocommerce-subscriptions' );
		$label           = esc_html__( 'Linked downloadable products', 'woocommerce-subscriptions' );
		$linked_products = '';
		$nonce_field     = wp_nonce_field( self::EDITOR_UPDATE, self::RELATIONSHIP_SUB_TO_DOWNLOAD, false, false );
		$placeholder     = esc_attr__( 'Select products', 'woocommerce-subscriptions' );

		foreach ( WC_Subscription_Downloads::get_downloadable_products( $post->ID ) as $product_id ) {
			$product_id = absint( $product_id );
			$product    = wc_get_product( $product_id );

			if ( $product ) {
				$product_name     = esc_html( wp_strip_all_tags( $product->get_formatted_name() ) );
				$linked_products .= "<option value='$product_id' selected='selected'>$product_name</option>";
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- variables are escaped above.
		echo "
			<div class='options_group subscription_linked_downloadable_products_section'>
				<p class='form-field subscription_linked_downloadable_products'>
					<label for='subscription-linked-downloadable-products'>$label</label>
					<select
						class='wc-product-search subscription-downloads-ids'
						data-action='wc_subscription_linked_downloadable_products_search'
						data-placeholder='$placeholder'
						id='subscription-linked-downloadable-products'
						multiple='multiple'
						name='_subscription_linked_downloadable_products[]'
						style='width: 50%;'
					>
						$linked_products
					</select>
					<span class='description'>$description</span>
					$nonce_field
				</p>
			</div>
		";
	}

	/**
	 * @param int     $loop
	 * @param array   $variation_data
	 * @param WP_Post $variation
	 *
	 * @return void
	 */
	public function variable_subscription_product_editor_ui( $loop, $variation_data, $variation ): void {
		if ( ! $variation instanceof WP_Post ) {
			wc_get_logger()->warning(
				'Unable to add the downloadable products selector to the variation section of the product editor (we do not have a valid post object).',
				array( 'backtrace' => true )
			);

			return;
		}

		$variation_id    = (int) $variation->ID;
		$label           = esc_html__( 'Linked downloadable products', 'woocommerce-subscriptions' );
		$linked_products = '';
		$nonce_field     = wp_nonce_field( self::EDITOR_UPDATE, self::RELATIONSHIP_VAR_SUB_TO_DOWNLOAD . $variation_id, false, false );
		$placeholder     = esc_attr__( 'Select products', 'woocommerce-subscriptions' );
		$tooltip         = wc_help_tip( wc_sanitize_tooltip( __( 'Select simple and variable downloadable products that will be included with this subscription variation.', 'woocommerce-subscriptions' ) ) );

		foreach ( WC_Subscription_Downloads::get_downloadable_products( $variation->ID ) as $product_id ) {
			$product_id = absint( $product_id );
			$product    = wc_get_product( $product_id );

			if ( $product ) {
				$product_name     = esc_html( wp_strip_all_tags( $product->get_formatted_name() ) );
				$linked_products .= "<option value='$product_id' selected='selected'>$product_name</option>";
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- variables are escaped above.
		echo "
			<div class='variable_subscription_linked_downloadable_products show_if_variable-subscription' style='display: none'>
				<p class='form-row form-field subscription_linked_downloadable_products'>
					<label for='subscription-linked-downloadable-products'>$label</label>
					$tooltip
					<select
						class='wc-product-search subscription-downloads-ids'
						data-action='wc_subscription_linked_downloadable_products_search'
						data-placeholder='$placeholder'
						id='subscription-linked-downloadable-products'
						multiple='multiple'
						name='_subscription_linked_downloadable_products_{$variation_id}[]'
						style='width: 100%;'
					>
						$linked_products
					</select>
					$nonce_field
				</p>
			</div>
		";
	}

	/**
	 * Search orders from subscription product ID.
	 *
	 * @param  int   $subscription_product_id
	 *
	 * @return array
	 */
	protected function get_orders( $subscription_product_id ) {
		global $wpdb;

		$orders   = array();
		$meta_key = '_product_id';

		// Check if subscription product has parent (i.e. is a variable subscription product).
		$parent_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_parent AS parent_id
				FROM {$wpdb->prefix}posts
				WHERE ID = %d;
				",
				$subscription_product_id
			)
		);

		// If the subscription product is a variation, use variation meta key to find related orders.
		if ( ! empty( $parent_id ) ) {
			$meta_key = '_variation_id';
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_items.order_id AS id
				FROM {$wpdb->prefix}woocommerce_order_items as order_items
				LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS itemmeta ON order_items.order_item_id = itemmeta.order_item_id
				WHERE itemmeta.meta_key = %s
				AND itemmeta.meta_value = %d;
				",
				$meta_key,
				$subscription_product_id
			)
		);

		foreach ( $results as $order ) {
			$orders[] = $order->id;
		}

		return apply_filters( 'woocommerce_subscription_downloads_get_orders', $orders, $subscription_product_id );
	}

	/**
	 * Revoke access to download.
	 *
	 * @param  bool $download_id
	 * @param  bool $product_id
	 * @param  bool $order_id
	 *
	 * @return void
	 */
	protected function revoke_access_to_download( $download_id, $product_id, $order_id ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"
					DELETE FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions
					WHERE order_id = %d AND product_id = %d AND download_id = %s;
				",
				$order_id,
				$product_id,
				$download_id
			)
		);

		do_action( 'woocommerce_ajax_revoke_access_to_product_download', $download_id, $product_id, $order_id );
	}

	/**
	 * Update subscription downloads table and orders according in respect to the described relationship between a
	 * regular product and zero-to-many regular subscription products.
	 *
	 * @param  int   $product_id    The downloadable product ID.
	 * @param  array $subscriptions Subscription product IDs.
	 *
	 * @return void
	 */
	protected function update_subscription_downloads( $product_id, $subscriptions ) {
		$current       = array_map( 'intval', WC_Subscription_Downloads::get_subscriptions( $product_id ) );
		$subscriptions = array_map( 'intval', (array) $subscriptions );

		sort( $current );
		sort( $subscriptions );

		$to_delete = array_diff( $current, $subscriptions );
		$to_create = array_diff( $subscriptions, $current );

		$this->delete_relationships( $to_delete, array( $product_id ) );
		$this->create_relationships( $to_create, array( $product_id ) );
	}

	/**
	 * Update subscription downloads table and orders according in respect to the described relationship between a
	 * subscription product and zero-to-many regular products.
	 *
	 * @param int   $subscription_product_id Subscription product ID.
	 * @param int[] $new_ids                 IDs for downloadable products that should be associated with the subscription product.
	 *
	 * @return void
	 */
	private function update_subscription_products( int $subscription_product_id, array $new_ids ): void {
		// $new_ids arrives normalized from sanitize_ids(); only the stored ids still need casting.
		$existing_ids = array_map( 'intval', WC_Subscription_Downloads::get_downloadable_products( $subscription_product_id ) );

		sort( $existing_ids );
		sort( $new_ids );

		$to_delete = array_diff( $existing_ids, $new_ids );
		$to_create = array_diff( $new_ids, $existing_ids );

		$this->delete_relationships( array( $subscription_product_id ), $to_delete );
		$this->create_relationships( array( $subscription_product_id ), $to_create );
	}

	/**
	 * Deletes relationships that exist between any of the supplied subscription IDs and any of the supplied product
	 * IDs.
	 *
	 * The most common use case will be to supply a single subscription ID and one-or-more product IDs, or else the
	 * inverse.
	 *
	 * @param int[] $subscription_ids
	 * @param int[] $product_ids
	 *
	 * @return void
	 */
	private function delete_relationships( array $subscription_ids, array $product_ids ): void {
		global $wpdb;

		foreach ( $product_ids as $product_id ) {
			$product_id = (int) $product_id;

			foreach ( $subscription_ids as $subscription_id ) {
				$subscription_id = (int) $subscription_id;

				$wpdb->delete(
					$wpdb->prefix . 'woocommerce_subscription_downloads',
					array(
						'product_id'      => $product_id,
						'subscription_id' => $subscription_id,
					),
					array(
						'%d',
						'%d',
					)
				);

				$product = wc_get_product( $product_id );

				// The row can name a product that has since been deleted. There are no files left to revoke access
				// to, and the row itself is already gone.
				if ( ! $product ) {
					continue;
				}

				$downloads = $product->get_downloads();
				$orders    = $this->get_orders( $subscription_id );

				foreach ( $orders as $order_id ) {
					// Adds the downloadable files to the order/subscription.
					foreach ( array_keys( $downloads ) as $download_id ) {
						$this->revoke_access_to_download( $download_id, $product_id, $order_id );
					}
				}
			}
		}
	}

	/**
	 * Revoke download permissions for a product across all related subscriptions.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	private function revoke_permissions_for_product( $product_id ) {
		global $wpdb;

		$subscription_ids = WC_Subscription_Downloads::get_subscriptions( $product_id );

		if ( empty( $subscription_ids ) ) {
			return;
		}

		foreach ( $subscription_ids as $subscription_id ) {
			$orders = $this->get_orders( $subscription_id );

			foreach ( $orders as $order_id ) {
				// Delete ALL permissions for this product+order combination.
				// This ensures that when files change, old permissions with different download_ids are removed.
				$wpdb->delete(
					$wpdb->prefix . 'woocommerce_downloadable_product_permissions',
					array(
						'order_id'   => $order_id,
						'product_id' => $product_id,
					),
					array(
						'%d',
						'%d',
					)
				);

				do_action( 'woocommerce_revoke_access_to_product_download', $product_id, $order_id );
			}
		}
	}

	/**
	 * Grant download permissions for a product across all related subscriptions.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	private function grant_permissions_for_product( $product_id ) {
		$subscription_product_ids = WC_Subscription_Downloads::get_subscriptions( $product_id );
		$product                  = wc_get_product( $product_id );

		if ( empty( $subscription_product_ids ) || ! $product ) {
			return;
		}

		$downloads               = $product->get_downloads();
		$active_subscription_ids = array();
		$may_add_line_items      = WC_Subscription_Downloads::may_add_downloadable_line_items();

		foreach ( $subscription_product_ids as $subscription_product_id ) {
			$subscription_product_id = (int) $subscription_product_id;
			$orders                  = $this->get_orders( $subscription_product_id );

			foreach ( $orders as $order_id ) {
				$order = wc_get_order( $order_id );

				if ( ! is_a( $order, 'WC_Subscription' ) ) {
					continue;
				}

				foreach ( array_keys( $downloads ) as $download_id ) {
					$this->grant_download_permission( $download_id, $product_id, $order );
				}

				if ( $may_add_line_items && $order->has_status( 'active' ) ) {
					$active_subscription_ids[ $order->get_id() ][] = $subscription_product_id;
				}
			}
		}

		$this->add_line_items_to_active_subscriptions( $product, $active_subscription_ids );
	}

	/**
	 * Adds a linked product as a zero-cost line item to active subscriptions, once their permissions are granted.
	 *
	 * Callers grant every subscriber its permission first, so a request that ends during the line item work
	 * leaves only items missing, not downloads. IDs are kept instead of objects to bound memory.
	 *
	 * Permissions are granted to every subscription that ever held the subscription product, whatever its status,
	 * and revoked again on cancellation or expiry. Line items are only added to active subscriptions that still
	 * hold the subscription product, matching the activation path in WC_Subscription_Downloads_Order, so a linking
	 * or publishing save never edits the items of a cancelled or expired subscription, or of one that switched
	 * away from or removed the subscription product.
	 *
	 * @since 9.5.0
	 *
	 * @param WC_Product $product                 The linked downloadable product.
	 * @param array      $active_subscription_ids Subscription IDs mapped to the subscription product IDs found on them.
	 *
	 * @return void
	 */
	private function add_line_items_to_active_subscriptions( $product, array $active_subscription_ids ) {
		foreach ( $active_subscription_ids as $subscription_id => $subscription_product_ids ) {
			$subscription = wcs_get_subscription( $subscription_id );

			if ( ! $subscription || ! $subscription->has_status( 'active' ) || ! $this->subscription_holds_any_product( $subscription, $subscription_product_ids ) ) {
				continue;
			}

			WC_Subscription_Downloads::maybe_add_downloadable_line_item( $product, $subscription );
		}
	}

	/**
	 * Whether a subscription currently has a line item for any of the subscription products.
	 *
	 * get_orders() also matches switched and removed items, which keep their product meta. Only current line
	 * items count here, so each ID is checked with WC_Subscription::has_product(), which matches the product or
	 * variation ID of the subscription's current items.
	 *
	 * @param WC_Subscription $subscription             The subscription.
	 * @param int[]           $subscription_product_ids Subscription product or variation IDs.
	 *
	 * @return bool
	 */
	private function subscription_holds_any_product( $subscription, array $subscription_product_ids ) {
		foreach ( $subscription_product_ids as $subscription_product_id ) {
			if ( $subscription->has_product( $subscription_product_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Grants access to a single download file, logging a warning when the permission cannot be stored.
	 *
	 * Shared by all linking and status sync paths, including unattended ones (e.g. WP Cron scheduled
	 * publishing), where a silent failure would otherwise leave no trace for the merchant.
	 *
	 * @since 9.2.0
	 *
	 * @param string   $download_id  Download file ID.
	 * @param int      $product_id   Downloadable product ID.
	 * @param WC_Order $subscription Subscription receiving the permission.
	 *
	 * @return void
	 */
	private function grant_download_permission( $download_id, $product_id, $subscription ) {
		$permission_id = wc_downloadable_file_permission( $download_id, $product_id, $subscription );

		if ( ! $permission_id ) {
			wc_get_logger()->warning(
				sprintf(
					'Failed to grant download permission for product #%1$d (download %2$s) on subscription #%3$d.',
					$product_id,
					$download_id,
					$subscription->get_id()
				)
			);
		}
	}

	/**
	 * Adds relationships between the specified subscription and product IDs.
	 *
	 * The most common use case will be to supply a single subscription ID and one-or-more product IDs, or else the
	 * inverse.
	 *
	 * @param int[] $subscription_ids
	 * @param int[] $product_ids
	 *
	 * @return void
	 */
	private function create_relationships( array $subscription_ids, array $product_ids ): void {
		global $wpdb;

		$may_add_line_items = WC_Subscription_Downloads::may_add_downloadable_line_items();

		foreach ( $product_ids as $product_id ) {
			$product_id              = (int) $product_id;
			$product                 = wc_get_product( $product_id );
			$active_subscription_ids = array();

			// Check if product has public status.
			$has_public_status = false;
			if ( $product ) {
				$status_object     = get_post_status_object( $product->get_status() );
				$has_public_status = $status_object && $status_object->public;
			}

			foreach ( $subscription_ids as $subscription_product_id ) {
				$subscription_product_id = (int) $subscription_product_id;

				$wpdb->insert(
					$wpdb->prefix . 'woocommerce_subscription_downloads',
					array(
						'product_id'      => $product_id,
						'subscription_id' => $subscription_product_id,
					),
					array(
						'%d',
						'%d',
					)
				);

				// Only grant download permissions if product has public status.
				if ( $has_public_status ) {
					$orders = $this->get_orders( $subscription_product_id );
					foreach ( $orders as $order_id ) {
						$order = wc_get_order( $order_id );

						if ( ! is_a( $order, 'WC_Subscription' ) ) {
							// avoid adding permissions to orders and it's
							// subscription for the same user, causing duplicates
							// to show up
							continue;
						}

						$product   = wc_get_product( $product_id );
						$downloads = $product->get_downloads();

						// Adds the downloadable files to the order/subscription.
						foreach ( array_keys( $downloads ) as $download_id ) {
							$this->grant_download_permission( $download_id, $product_id, $order );
						}

						if ( $may_add_line_items && $order->has_status( 'active' ) ) {
							$active_subscription_ids[ $order->get_id() ][] = $subscription_product_id;
						}
					}
				}
			}

			if ( $product ) {
				$this->add_line_items_to_active_subscriptions( $product, $active_subscription_ids );
			}
		}
	}

	/**
	 * Deprecated, do not use. Previously saved a simple product's linked subscription products.
	 *
	 * Unhooked in 8.3.0 alongside its two siblings, which were marked deprecated at the time while this one was
	 * missed. It has no callers in this plugin.
	 *
	 * @deprecated 9.3.0
	 *
	 * @param  int $product_id
	 *
	 * @return void
	 */
	public function save_simple_product_data( $product_id ) {
		wc_deprecated_function( __METHOD__, '9.3.0', __CLASS__ . '::handle_product_save' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$subscription_downloads_ids = ! empty( $_POST['_subscription_downloads_ids'] ) ? wc_clean( wp_unslash( $_POST['_subscription_downloads_ids'] ) ) : '';

		if ( empty( $subscription_downloads_ids ) ) {
			$subscription_downloads_ids = array();
		}

		$subscription_downloads_ids = $this->authorized_relationship_ids(
			$this->sanitize_ids( $subscription_downloads_ids ),
			WC_Subscription_Downloads::get_subscriptions( $product_id )
		);

		$this->update_subscription_downloads( $product_id, $subscription_downloads_ids );
	}

	/**
	 * Save subscriptions information when duplicating a product.
	 *
	 * @param int|WC_Product     $id_or_product Duplicated product ID
	 * @param WP_Post|WC_Product $post   Product being duplicated
	 */
	public function save_subscriptions_when_duplicating_product( $id_or_product, $post ) {
		$post_id = is_a( $post, 'WC_Product' ) ? $post->get_parent_id() : $post->ID;
		$new_id  = is_a( $id_or_product, 'WC_Product' ) ? $id_or_product->get_id() : $id_or_product;

		$subscriptions = WC_Subscription_Downloads::get_subscriptions( $post_id );
		if ( ! empty( $subscriptions ) ) {
			$this->update_subscription_downloads( $new_id, $subscriptions );
		}

		$children_products = get_children( 'post_parent=' . $post_id . '&post_type=product_variation' );
		if ( empty( $children_products ) ) {
			return;
		}

		// Create assoc array where keys are flatten variation attributes and values
		// are original product variations.
		$children_ids_by_variation_attributes = array();
		foreach ( $children_products as $child ) {
			$str_attributes = $this->get_str_variation_attributes( $child );
			if ( ! empty( $str_attributes ) ) {
				$children_ids_by_variation_attributes[ $str_attributes ] = $child;
			}
		}

		// Copy variations' subscriptions.
		$exclude               = apply_filters( 'woocommerce_duplicate_product_exclude_children', false );
		$new_children_products = get_children( 'post_parent=' . $new_id . '&post_type=product_variation' );
		if ( ! $exclude && ! empty( $new_children_products ) ) {
			foreach ( $new_children_products as $child ) {
				$str_attributes = $this->get_str_variation_attributes( $child );
				if ( ! empty( $children_ids_by_variation_attributes[ $str_attributes ] ) ) {
					$this->save_subscriptions_when_duplicating_product(
						$child->ID,
						$children_ids_by_variation_attributes[ $str_attributes ]
					);
				}
			}
		}
	}

	/**
	 * Get string representation of variation attributes from a given product variation.
	 *
	 * @param mixed $product_variation Product variation
	 *
	 * @return string Variation attributes
	 */
	protected function get_str_variation_attributes( $product_variation ) {
		$product_variation = wc_get_product( $product_variation );
		if ( ! is_callable( array( $product_variation, 'get_formatted_variation_attributes' ) ) ) {
			return false;
		}

		return (string) wc_get_formatted_variation( $product_variation, true );
	}

	/**
	 * Deprecated, do not use. Previously took care of saving product data for variations.
	 *
	 * @deprecated 8.3.0
	 *
	 * @param int $variation_id
	 * @param int $index
	 *
	 * @return void
	 */
	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	public function save_variation_product_data( $variation_id, $index ) {
		wc_deprecated_function( __METHOD__, '8.3.0', __CLASS__ . '::handle_product_variation_save' );
	}

	/**
	 * Deprecated, do not use. Previously took care of saving product data.
	 *
	 * @deprecated 8.3.0
	 *
	 * @param int      $subscription_product_id
	 * @param int|null $index
	 *
	 * @return void
	*/
	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	public function save_subscription_product_data( int $subscription_product_id, ?int $index = null ) {
		wc_deprecated_function( __METHOD__, '8.3.0', __CLASS__ . '::handle_product_save' );
	}

	/**
	 * Deprecated, do not use. Previously set up assets for the Subscription Downloads extension.
	 *
	 * @deprecated 8.3.0
	 *
	 * @return void
	 */
	public function scripts() {
		wc_deprecated_function( __METHOD__, '8.3.0' );
	}
}
