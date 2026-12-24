<?php
/**
 * A set of subscription rules that applies in a region.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Compliance;

use Automattic\WooCommerce_Subscriptions\Internal\Utilities\Coupons;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Product;
use WC_Subscription;

/**
 * Describes the cooling-off rules for subscriptions billed to a region.
 *
 * A policy says which subscriptions it covers (billing countries, and subscriptions started on or
 * after its effective-from instant), how long a cooling-off period lasts, and for how long a late
 * notice can still be sent. The UK is the only instance for now: see self::uk(). Cooling_Off_Notices::get_policies()
 * lists the policies notices are sent for; there is deliberately no filter of policies yet.
 *
 * applies_to() is the subscription-level check. starts_cooling_off_period() is the renewal-level one:
 * which renewals of a covered subscription start a cooling-off period (yearly renewals, the end of a
 * free trial, the end of a discount). Window dates are calendar days in the policy's own timezone
 * (get_timezone()), not the store's, so a store west of the region does not understate a last day.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Regional_Policy {

	/**
	 * The UK policy's ID.
	 */
	public const UK = 'uk';

	/**
	 * Coupon types that only discount a sign-up fee. Their end never raises a renewal's price.
	 */
	private const SIGN_UP_FEE_COUPON_TYPES = array( 'sign_up_fee', 'sign_up_fee_percent' );

	/**
	 * Coupon types that carry on to renewals, including the virtual types used in renewal carts.
	 */
	private const RECURRING_COUPON_TYPES = array( 'recurring_fee', 'recurring_percent', 'renewal_fee', 'renewal_percent', 'renewal_cart' );

	/**
	 * Policy ID, a lowercase key such as 'uk'. Used in option names and stored in notice records.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Billing countries covered, as uppercase ISO 3166-1 alpha-2 codes.
	 *
	 * @var string[]
	 */
	private $billing_countries;

	/**
	 * Subscriptions that started at or after this instant are covered.
	 *
	 * @var DateTimeImmutable
	 */
	private $effective_from;

	/**
	 * Length of a cooling-off period, in days.
	 *
	 * @var int
	 */
	private $window_days;

	/**
	 * How long after a cooling-off period would have closed a late notice can still be sent, in months.
	 *
	 * @var int
	 */
	private $late_notice_limit_months;

	/**
	 * Create a policy.
	 *
	 * @param string            $id                       Policy ID: lowercase letters, numbers, dashes and underscores.
	 * @param string[]          $billing_countries        Billing countries covered, as ISO 3166-1 alpha-2 codes.
	 * @param DateTimeImmutable $effective_from           The instant from which new subscriptions are covered. Give it
	 *                                                    in the region's own timezone, so midnight is the region's midnight.
	 * @param int               $window_days              Length of a cooling-off period in days, 1 or more.
	 * @param int               $late_notice_limit_months Months after a window would have closed that a late notice can be sent, 0 or more.
	 *
	 * @throws InvalidArgumentException When an argument is not usable.
	 */
	public function __construct( string $id, array $billing_countries, DateTimeImmutable $effective_from, int $window_days, int $late_notice_limit_months ) {
		if ( ! preg_match( '/^[a-z0-9_-]+$/', $id ) ) {
			throw new InvalidArgumentException( 'A regional policy ID must be a non-empty lowercase key.' );
		}

		$countries = array();
		foreach ( $billing_countries as $country ) {
			if ( ! is_string( $country ) || ! preg_match( '/^[A-Za-z]{2}$/', $country ) ) {
				throw new InvalidArgumentException( 'Regional policy billing countries must be two-letter country codes.' );
			}
			$countries[] = strtoupper( $country );
		}

		if ( empty( $countries ) ) {
			throw new InvalidArgumentException( 'A regional policy needs at least one billing country.' );
		}

		if ( $window_days < 1 ) {
			throw new InvalidArgumentException( 'A regional policy cooling-off period must be at least 1 day.' );
		}

		if ( $late_notice_limit_months < 0 ) {
			throw new InvalidArgumentException( 'A regional policy late-notice limit cannot be negative.' );
		}

		$this->id                       = $id;
		$this->billing_countries        = array_values( array_unique( $countries ) );
		$this->effective_from           = $effective_from;
		$this->window_days              = $window_days;
		$this->late_notice_limit_months = $late_notice_limit_months;
	}

	/**
	 * The UK subscription rules: subscriptions with a UK billing address started on or after 2027-01-01,
	 * a 14-day cooling-off period, and late notices for up to 12 months after a window would have closed.
	 *
	 * The UK's Crown Dependencies (Isle of Man, Jersey and Guernsey) have their own country codes in
	 * WooCommerce and are not covered.
	 *
	 * @return self
	 */
	public static function uk(): self {
		return new self(
			self::UK,
			array( 'GB' ),
			new DateTimeImmutable( '2027-01-01 00:00:00', new DateTimeZone( 'Europe/London' ) ),
			14,
			12
		);
	}

	/**
	 * Get the policy ID.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return $this->id;
	}

	/**
	 * Get the billing countries covered, as uppercase ISO 3166-1 alpha-2 codes.
	 *
	 * @return string[]
	 */
	public function get_billing_countries(): array {
		return $this->billing_countries;
	}

	/**
	 * Get the instant from which new subscriptions are covered.
	 *
	 * @return DateTimeImmutable
	 */
	public function get_effective_from(): DateTimeImmutable {
		return $this->effective_from;
	}

	/**
	 * Get the length of a cooling-off period, in days.
	 *
	 * @return int
	 */
	public function get_window_days(): int {
		return $this->window_days;
	}

	/**
	 * Get how many months after a window would have closed a late notice can still be sent.
	 *
	 * @return int
	 */
	public function get_late_notice_limit_months(): int {
		return $this->late_notice_limit_months;
	}

	/**
	 * Whether the policy covers a subscription: its billing country is one of the policy's, and it
	 * started on or after the policy's effective-from instant.
	 *
	 * Only the billing country counts. A subscription with no billing country is not covered; the
	 * shipping country and the store's own country are not used in its place.
	 *
	 * The start date is compared as an instant (both are UTC timestamps), not as a date in the store's
	 * timezone. The rules apply to subscriptions entered into from a date in the region, so the store's
	 * own location does not move the boundary. A subscription keeps its start date through renewals
	 * and switches that keep the same subscription; a new subscription has its own.
	 *
	 * @param WC_Subscription|mixed $subscription The subscription.
	 *
	 * @return bool
	 */
	public function applies_to( $subscription ): bool {
		if ( ! $subscription instanceof WC_Subscription ) {
			return false;
		}

		if ( ! in_array( strtoupper( (string) $subscription->get_billing_country() ), $this->billing_countries, true ) ) {
			return false;
		}

		$start = (int) $subscription->get_time( 'start' );

		return $start > 0 && $start >= $this->effective_from->getTimestamp();
	}
	/**
	 * Get the policy's timezone: the region's own, in which window dates are counted.
	 *
	 * It is the timezone the effective-from instant was given in (Europe/London for the UK).
	 *
	 * @since 9.6.0
	 *
	 * @return DateTimeZone
	 */
	public function get_timezone(): DateTimeZone {
		return $this->effective_from->getTimezone();
	}

	/**
	 * Get the first and last day of a cooling-off period that starts at a given time.
	 *
	 * Both are calendar days in the policy's timezone, at midnight there. The last day is the first day
	 * plus the window length in days: a renewal due on 10 March has a 14-day window ending on 24 March.
	 * Days are added on the calendar, not as 24-hour blocks, so a clock change does not move the last day.
	 *
	 * @since 9.6.0
	 *
	 * @param int $start_time When the period starts, as a UTC timestamp (a renewal's due time).
	 *
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable}
	 */
	public function get_cooling_off_dates( int $start_time ): array {
		$start = ( new DateTimeImmutable( '@' . $start_time ) )->setTimezone( $this->get_timezone() )->setTime( 0, 0 );

		return array(
			'start' => $start,
			'end'   => $start->modify( sprintf( '+%d days', $this->window_days ) ),
		);
	}

	/**
	 * Whether a renewal of a subscription starts a cooling-off period.
	 *
	 * The policy must cover the subscription (applies_to()), the subscription must renew automatically
	 * (a manual renewal is paid only when the subscriber chooses to), and the renewal must have something
	 * to refund. Then the renewal counts when any of these holds:
	 *
	 * - The plan bills yearly or less often, by the unfiltered billing-frequency group. Merchants can't
	 *   change which renewals count, so the 'woocommerce_subscriptions_billing_frequency_group' filter is
	 *   not applied here.
	 * - It is the payment taken when a free trial ends.
	 * - It is the first payment after a discount ends: a coupon that discounted the previous payment no
	 *   longer applies. Coupons that only reduce a sign-up fee don't count.
	 *
	 * It can be called when the renewal order is created for its due date, or later for an earlier
	 * renewal. Only the orders are read as of the renewal: the trial check and the previous payment leave
	 * out orders created after the renewal order. The subscription itself is read as it is now: its
	 * billing period, whether it renews manually, its billing country and its trial end date. A later
	 * check of an earlier renewal is wrong when one of those has changed since.
	 *
	 * An ordinary coupon on a sign-up order that started several subscriptions sharing a product can't be
	 * attributed to one of them, so by default it doesn't count. Pass $count_unattributed_coupons to count
	 * it, for a merchant sending a notice by hand who knows which subscription it discounted.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription|mixed $subscription               The subscription.
	 * @param WC_Order|mixed        $renewal_order              The renewal order created for the renewal.
	 * @param bool                  $count_unattributed_coupons Whether an ordinary coupon that can't be attributed counts.
	 * @param WC_Order[]|null       $related_orders             The subscription's parent and renewal orders, when the caller
	 *                                                          has loaded them already; otherwise they are loaded here.
	 *
	 * @return bool
	 */
	public function starts_cooling_off_period( $subscription, $renewal_order, bool $count_unattributed_coupons = false, ?array $related_orders = null ): bool {
		if ( ! $subscription instanceof WC_Subscription || ! $renewal_order instanceof WC_Order || $renewal_order instanceof WC_Subscription ) {
			return false;
		}

		if ( ! $this->applies_to( $subscription ) || $subscription->is_manual() || (float) $renewal_order->get_total() <= 0 ) {
			return false;
		}

		return Billing_Frequency::GROUP_YEARLY === Billing_Frequency::get_default_group( $subscription )
			|| self::is_first_renewal_after_trial( $subscription, $renewal_order, $related_orders )
			|| self::is_first_renewal_after_discount( $subscription, $renewal_order, $count_unattributed_coupons, $related_orders );
	}

	/**
	 * Get the subscription's parent and renewal orders, or only its renewal orders.
	 *
	 * @param WC_Subscription $subscription   The subscription.
	 * @param bool            $with_parent    Whether to include the parent order.
	 * @param WC_Order[]|null $related_orders The parent and renewal orders, when the caller has them already.
	 *
	 * @return array
	 */
	private static function get_related_orders( WC_Subscription $subscription, bool $with_parent, ?array $related_orders ): array {
		if ( null === $related_orders ) {
			return $subscription->get_related_orders( 'all', $with_parent ? array( 'parent', 'renewal' ) : 'renewal' );
		}

		if ( $with_parent ) {
			return $related_orders;
		}

		$parent_id = (int) $subscription->get_parent_id();

		return array_filter(
			$related_orders,
			function ( $order ) use ( $parent_id ) {
				return $order instanceof WC_Order && $order->get_id() !== $parent_id;
			}
		);
	}

	/**
	 * Whether a renewal is the payment taken when the subscription's free trial ends.
	 *
	 * That is the subscription's first renewal after a trial: it has a trial end date, and no other
	 * renewal order created before it was paid or was created at or after the trial end. A renewal order
	 * created during the trial and left unpaid (such as one an admin created by hand) does not count as
	 * that payment. Renewal orders created after it are left out, so an earlier renewal can be checked later.
	 *
	 * @param WC_Subscription $subscription   The subscription.
	 * @param WC_Order        $renewal_order  The renewal order.
	 * @param WC_Order[]|null $related_orders The parent and renewal orders, when the caller has them already.
	 *
	 * @return bool
	 */
	public static function is_first_renewal_after_trial( WC_Subscription $subscription, WC_Order $renewal_order, ?array $related_orders = null ): bool {
		$trial_end = (int) $subscription->get_time( 'trial_end' );

		if ( $trial_end <= 0 ) {
			return false;
		}

		$renewal_created = $renewal_order->get_date_created();
		$renewal_time    = $renewal_created ? $renewal_created->getTimestamp() : PHP_INT_MAX;

		foreach ( self::get_related_orders( $subscription, false, $related_orders ) as $order ) {
			if ( ! $order instanceof WC_Order || $order->get_id() === $renewal_order->get_id() ) {
				continue;
			}

			$created = $order->get_date_created();

			if ( self::is_created_after( $order, $renewal_order, $renewal_time ) ) {
				continue;
			}

			if ( $order->get_date_paid() || ( $created && $created->getTimestamp() >= $trial_end ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a renewal is the first payment after a discount ended.
	 *
	 * A coupon that discounted the previous payment and is missing from this renewal has stopped
	 * applying: a recurring coupon whose limit of payments ran out (WooCommerce Subscriptions removes it
	 * from the subscription after the last discounted payment), or a coupon that applied only to the
	 * sign-up payment. The previous payment is the latest paid parent or renewal order, so a failed or
	 * unpaid order in between is skipped.
	 *
	 * A coupon that only reduces a sign-up fee never counts. An ordinary (non-recurring) coupon counts
	 * only on the sign-up payment of a subscription with no free trial, and only when the subscription's
	 * own products were discounted more there than in this renewal, leaving out sign-up fee discounts.
	 * Orders don't record which coupon discounted which line, so this keeps a coupon on another product
	 * in the same order from counting, even when a recurring coupon that still applies or a sign-up fee
	 * coupon discounts the subscription's products. When one order started several subscriptions, a
	 * sign-up fee coupon's discount is shared out between them by subtotal, and an ordinary coupon
	 * doesn't count when another of them has one of the same products, whose lines can't be told apart.
	 *
	 * Reading the coupon type from the order item follows the approach of the closed PR #5881.
	 *
	 * @param WC_Subscription $subscription               The subscription.
	 * @param WC_Order        $renewal_order              The renewal order.
	 * @param bool            $count_unattributed_coupons Whether an ordinary coupon counts when another subscription from the order has one of the same products.
	 * @param WC_Order[]|null $related_orders             The parent and renewal orders, when the caller has them already.
	 *
	 * @return bool
	 */
	private static function is_first_renewal_after_discount( WC_Subscription $subscription, WC_Order $renewal_order, bool $count_unattributed_coupons = false, ?array $related_orders = null ): bool {
		$previous = self::get_previous_payment( $subscription, $renewal_order, $related_orders );

		if ( null === $previous ) {
			return false;
		}

		$current_codes = array_map( 'wc_format_coupon_code', (array) wcs_get_used_coupon_codes( $renewal_order ) );
		$is_sign_up    = $previous->get_id() === (int) $subscription->get_parent_id();
		$has_trial     = (int) $subscription->get_time( 'trial_end' ) > 0;

		$product_ids       = self::get_subscription_product_ids( $subscription );
		$other_product_ids = $is_sign_up ? self::get_other_subscriptions_product_ids( $previous, $subscription ) : array();
		$previous_discount = self::get_items_discount( $previous, $product_ids );
		$current_discount  = self::get_items_discount( $renewal_order, $product_ids );

		// A sign-up fee discount also shows on the subscription's lines; don't credit it to another coupon.
		$sign_up_fee_discount = 0.0;
		foreach ( $previous->get_items( 'coupon' ) as $coupon_item ) {
			if ( $coupon_item instanceof WC_Order_Item_Coupon && in_array( Coupons::get_item_discount_type( $coupon_item ), self::SIGN_UP_FEE_COUPON_TYPES, true ) ) {
				$sign_up_fee_discount += max( 0.0, (float) $coupon_item->get_discount() );
			}
		}

		if ( $sign_up_fee_discount > 0 ) {
			$previous_discount -= $sign_up_fee_discount * self::get_share_of_subscription_items( $previous, $product_ids, $other_product_ids );
		}

		foreach ( $previous->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon || (float) $coupon_item->get_discount() <= 0 ) {
				continue;
			}

			if ( in_array( wc_format_coupon_code( $coupon_item->get_code() ), $current_codes, true ) ) {
				continue;
			}

			$type = Coupons::get_item_discount_type( $coupon_item );

			if ( in_array( $type, self::SIGN_UP_FEE_COUPON_TYPES, true ) ) {
				continue;
			}

			if ( in_array( $type, self::RECURRING_COUPON_TYPES, true ) ) {
				return true;
			}

			// When another subscription from the same order has one of these products, its lines can't be told apart.
			$attributable = $count_unattributed_coupons || ! array_intersect( $product_ids, $other_product_ids );

			if ( $is_sign_up && ! $has_trial && $attributable && $previous_discount - $current_discount > 0.005 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an order was created after a renewal order: later, or at the same second with a higher ID.
	 *
	 * @param WC_Order $order         The order.
	 * @param WC_Order $renewal_order The renewal order.
	 * @param int      $renewal_time  The renewal order's creation time.
	 *
	 * @return bool
	 */
	private static function is_created_after( WC_Order $order, WC_Order $renewal_order, int $renewal_time ): bool {
		$created = $order->get_date_created();
		$time    = $created ? $created->getTimestamp() : 0;

		return $time > $renewal_time || ( $time === $renewal_time && $order->get_id() > $renewal_order->get_id() );
	}

	/**
	 * Get the subscription's latest paid parent or renewal order before a renewal.
	 *
	 * Unpaid and failed orders are skipped, as are fully refunded ones, which the limited coupon count
	 * also ignores.
	 *
	 * @param WC_Subscription $subscription   The subscription.
	 * @param WC_Order        $renewal_order  The renewal order.
	 * @param WC_Order[]|null $related_orders The parent and renewal orders, when the caller has them already.
	 *
	 * @return WC_Order|null
	 */
	private static function get_previous_payment( WC_Subscription $subscription, WC_Order $renewal_order, ?array $related_orders = null ): ?WC_Order {
		$created_at    = $renewal_order->get_date_created();
		$created_time  = $created_at ? $created_at->getTimestamp() : PHP_INT_MAX;
		$previous      = null;
		$previous_paid = 0;

		foreach ( self::get_related_orders( $subscription, true, $related_orders ) as $order ) {
			if ( ! $order instanceof WC_Order || $order->get_id() === $renewal_order->get_id() ) {
				continue;
			}

			$date_paid = $order->get_date_paid();
			$paid_time = $date_paid ? $date_paid->getTimestamp() : 0;

			if ( $paid_time <= 0 || $paid_time > $created_time ) {
				continue;
			}

			$total = (float) $order->get_total();
			if ( $total > 0 && (float) $order->get_total_refunded() >= $total ) {
				continue;
			}

			if ( null === $previous || $paid_time > $previous_paid || ( $paid_time === $previous_paid && $order->get_id() > $previous->get_id() ) ) {
				$previous      = $order;
				$previous_paid = $paid_time;
			}
		}

		return $previous;
	}

	/**
	 * Get the IDs of the subscription's products, using the variation ID for a variation.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return int[]
	 */
	private static function get_subscription_product_ids( WC_Subscription $subscription ): array {
		$product_ids = array();

		foreach ( $subscription->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$product_ids[] = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			}
		}

		return $product_ids;
	}

	/**
	 * Get the product IDs of the other subscriptions an order started.
	 *
	 * @param WC_Order        $order        The sign-up order.
	 * @param WC_Subscription $subscription The subscription to leave out.
	 *
	 * @return int[]
	 */
	private static function get_other_subscriptions_product_ids( WC_Order $order, WC_Subscription $subscription ): array {
		$product_ids = array();

		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) ) as $other ) {
			if ( $other instanceof WC_Subscription && $other->get_id() !== $subscription->get_id() ) {
				$product_ids = array_merge( $product_ids, self::get_subscription_product_ids( $other ) );
			}
		}

		return array_values( array_unique( $product_ids ) );
	}

	/**
	 * Get the share of an order's subscription lines that are for some products, by line subtotal.
	 *
	 * A sign-up fee coupon discounts every subscription bought in the order, and the order doesn't say
	 * how much went on each, so its discount is shared out by subtotal. With one subscription, the
	 * share is 1.
	 *
	 * @param WC_Order $order             The order.
	 * @param int[]    $product_ids       The subscription's product IDs, using the variation ID for a variation.
	 * @param int[]    $other_product_ids The product IDs of the order's other subscriptions.
	 *
	 * @return float From 0 to 1.
	 */
	private static function get_share_of_subscription_items( WC_Order $order, array $product_ids, array $other_product_ids ): float {
		$all  = 0.0;
		$ours = 0.0;

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$subtotal   = max( 0.0, (float) $item->get_subtotal() );

			if ( in_array( $product_id, $product_ids, true ) ) {
				$ours += $subtotal;
				$all  += $subtotal;
			} elseif ( in_array( $product_id, $other_product_ids, true ) ) {
				$all += $subtotal;
			}
		}

		return $all > 0 ? min( 1.0, $ours / $all ) : 1.0;
	}

	/**
	 * Get the total discount an order gave on the lines for some products.
	 *
	 * @param WC_Order $order       The order.
	 * @param int[]    $product_ids Product IDs, using the variation ID for a variation.
	 *
	 * @return float
	 */
	private static function get_items_discount( WC_Order $order, array $product_ids ): float {
		$discount = 0.0;

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();

			if ( in_array( $product_id, $product_ids, true ) ) {
				$discount += max( 0.0, (float) $item->get_subtotal() - (float) $item->get_total() );
			}
		}

		return $discount;
	}
}
