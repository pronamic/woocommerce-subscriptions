<?php

namespace Automattic\WooCommerce_Subscriptions\Internal\Emails;

use Automattic\WooCommerce_Subscriptions\Internal\Utilities\Coupons;
use Throwable;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Product;
use WC_Subscription;
use WCS_Limited_Recurring_Coupon_Manager;

/**
 * Works out the payment details given in the reminders sent before an automatic payment: the automatic renewal
 * reminder and the free trial ending reminder for automatic payments.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Reminder_Payment_Details {

	/**
	 * Coupon types that discount only the sign-up fee.
	 */
	private const SIGN_UP_FEE_COUPON_TYPES = [ 'sign_up_fee', 'sign_up_fee_percent' ];

	/**
	 * Coupon types that discount only the recurring price, in the parent order as in renewals.
	 */
	private const RECURRING_COUPON_TYPES = [ 'recurring_fee', 'recurring_percent' ];

	/**
	 * Get the details of a subscription's coming automatic payment.
	 *
	 * Amounts are formatted with wc_price() in the subscription's currency, and dates in the site's date format and
	 * timezone. Every amount is what is charged, with tax as charged.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription               The subscription the reminder is for.
	 * @param bool            $compare_with_last_payment  Whether to compare the coming payment with the last payment.
	 *
	 * @return array {
	 *     @type string $amount            The coming payment.
	 *     @type string $payment_method    The payment method it will be charged to.
	 *     @type string $payment_date      The date of the coming payment.
	 *     @type bool   $is_after_trial    Whether the coming payment is on a later day than the free trial's end.
	 *     @type string $comparison        'higher' when the coming payment is higher than the last payment, 'last_renewal'
	 *                                     when it is not and there was an earlier renewal payment, otherwise ''.
	 *     @type string $difference        How much higher the coming payment is, when $comparison is 'higher'.
	 *     @type string $last_amount       The last payment, when $comparison is not ''.
	 *     @type string $billing_frequency How often the subscription bills, for example "every month".
	 *     @type bool   $is_last_payment   Whether the coming payment is the last before a fixed-length subscription ends.
	 *     @type string $end_date          The subscription's end date, when $is_last_payment is true.
	 *     @type string $next_amount       The payment after the coming one, when $is_last_payment is false.
	 *     @type string $next_payment_date The date of the payment after the coming one, when $is_last_payment is false.
	 * }
	 */
	public static function get( $subscription, $compare_with_last_payment = true ) {
		$currency       = $subscription->get_currency();
		$decimals       = wc_get_price_decimals();
		$coming_payment = round( (float) $subscription->get_total(), $decimals );

		$details = [
			'amount'            => wc_price( $coming_payment, [ 'currency' => $currency ] ),
			'payment_method'    => self::get_payment_method( $subscription ),
			'payment_date'      => '',
			'is_after_trial'    => self::is_payment_after_trial( $subscription ),
			'comparison'        => '',
			'difference'        => '',
			'last_amount'       => '',
			'billing_frequency' => sprintf(
				// translators: %s: billing period, for example "month" or "2 months".
				_x( 'every %s', 'billing frequency, for example "every month" or "every 2 months"', 'woocommerce-subscriptions' ),
				wcs_get_subscription_period_strings( $subscription->get_billing_interval(), $subscription->get_billing_period() )
			),
			'is_last_payment'   => false,
			'end_date'          => '',
			'next_amount'       => '',
			'next_payment_date' => '',
		];

		$last_payment = $compare_with_last_payment ? self::get_last_payment( $subscription ) : null;

		if ( null !== $last_payment ) {
			$last_amount = round( $last_payment['amount'], $decimals );

			if ( $coming_payment > $last_amount ) {
				$details['comparison'] = 'higher';
				$details['difference'] = wc_price( $coming_payment - $last_amount, [ 'currency' => $currency ] );
			} elseif ( 'renewal' === $last_payment['type'] ) {
				$details['comparison'] = 'last_renewal';
			}

			if ( '' !== $details['comparison'] ) {
				$details['last_amount'] = wc_price( $last_amount, [ 'currency' => $currency ] );
			}
		}

		$payment_time   = (int) $subscription->get_time( 'next_payment' );
		$payment_time   = $payment_time ? $payment_time : (int) $subscription->get_time( 'trial_end' );
		$end_time       = (int) $subscription->get_time( 'end' );
		$following_time = wcs_add_time( $subscription->get_billing_interval(), $subscription->get_billing_period(), $payment_time, 'offset_site_time' );

		$details['payment_date'] = $payment_time ? self::format_date( $payment_time ) : '';

		// As in WC_Subscription::calculate_next_payment_date(), no payment is scheduled within 23 hours of the end date.
		if ( 0 !== $end_time && ( $following_time + 23 * HOUR_IN_SECONDS ) > $end_time ) {
			$details['is_last_payment'] = true;
			$details['end_date']        = self::format_date( $end_time );
		} else {
			$details['next_amount']       = wc_price( round( $coming_payment + self::get_discount_ending( $subscription ), $decimals ), [ 'currency' => $currency ] );
			$details['next_payment_date'] = self::format_date( $following_time );
		}

		return $details;
	}

	/**
	 * Whether the subscription's next payment is on a later day than its free trial's end, in the site's timezone.
	 *
	 * Usually the trial ends with that payment. It comes later when the subscription is synchronized to a payment day,
	 * or when the next payment date was edited during the trial.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return bool False without a trial end or next payment date.
	 */
	public static function is_payment_after_trial( $subscription ) {
		$trial_end    = (int) $subscription->get_time( 'trial_end' );
		$next_payment = (int) $subscription->get_time( 'next_payment' );

		return $trial_end && $next_payment && wp_date( 'Y-m-d', $next_payment ) > wp_date( 'Y-m-d', $trial_end );
	}

	/**
	 * Get the name of the payment method the coming payment will be charged to.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return string
	 */
	private static function get_payment_method( $subscription ) {
		$payment_method = $subscription->is_manual() ? '' : wp_strip_all_tags( (string) $subscription->get_payment_method_to_display() );

		return '' !== trim( $payment_method ) ? $payment_method : __( 'your saved payment method', 'woocommerce-subscriptions' );
	}

	/**
	 * Get the subscription's last payment that the coming payment can be compared with, without any sign-up fee.
	 *
	 * That is the latest paid renewal order. Without one, it is the parent order, but only when that paid for the first
	 * billing period of this subscription alone: the parent order of a subscription with a free trial paid only the
	 * sign-up fee, and one that also bought other things doesn't say what this subscription cost.
	 *
	 * The fee is worked out from the parent order's own lines, before discounts, rather than from the subscription's
	 * price now: a first-payment discount that has ended, such as a recurring coupon limited to one payment, would
	 * otherwise be counted as part of the fee and hide the rise. One-off shipping is left out with the fee.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return array|null With 'type' ('renewal' or 'parent') and 'amount' (float), or null when there's none.
	 */
	private static function get_last_payment( $subscription ) {
		$last_renewal = self::get_last_paid_renewal( $subscription );

		if ( $last_renewal ) {
			if ( $last_renewal->get_currency() !== $subscription->get_currency() ) {
				return null;
			}

			return [
				'type'   => 'renewal',
				'amount' => (float) $last_renewal->get_total(),
			];
		}

		$parent = $subscription->get_parent();

		// A trial's parent order paid only the sign-up fee. A switch can clear the trial end date, but not the period.
		if ( ! $parent instanceof WC_Order || ! $parent->is_paid() || 0 !== (int) $subscription->get_time( 'trial_end' ) || '' !== (string) $subscription->get_trial_period() ) {
			return null;
		}

		if ( $parent->get_currency() !== $subscription->get_currency() || ! self::parent_is_only_for_subscription( $parent, $subscription ) ) {
			return null;
		}

		// The same product on several lines (bundle or plan slots, say) can carry different sign-up fees, and the parent
		// order's lines can't be told apart by product: say nothing rather than misstate the last payment.
		$subscription_products = [];

		foreach ( $subscription->get_items() as $line_item ) {
			$product_id = wcs_get_canonical_product_id( $line_item );

			if ( isset( $subscription_products[ $product_id ] ) ) {
				return null;
			}

			$subscription_products[ $product_id ] = true;
		}

		// The fee was paid for the quantity bought in the parent order, which may differ from the subscription's now.
		$parent_lines    = [];
		$parent_subtotal = 0.0;
		$line_discounts  = 0.0;

		foreach ( $parent->get_items() as $order_item ) {
			if ( ! $order_item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = wcs_get_canonical_product_id( $order_item );
			$line       = $parent_lines[ $product_id ] ?? [
				'quantity'  => 0,
				'subtotal'  => 0.0,
				'total'     => 0.0,
				'total_tax' => 0.0,
				'synced'    => false,
			];

			$line['quantity']  += (int) $order_item->get_quantity();
			$line['subtotal']  += (float) $order_item->get_subtotal();
			$line['total']     += (float) $order_item->get_total();
			$line['total_tax'] += (float) $order_item->get_total_tax();
			$line['synced']     = $line['synced'] || $order_item->meta_exists( '_synced_sign_up_fee' );

			$parent_lines[ $product_id ] = $line;

			$parent_subtotal += (float) $order_item->get_subtotal();
			$line_discounts  += max( 0.0, (float) $order_item->get_subtotal() - (float) $order_item->get_total() );
		}

		// The fee before discounts. The parent order's line was charged the price and the fee together, and its subtotal
		// is that charge before discounts, while the subscription's line subtotal is the price before discounts. A
		// discount that has since ended changes the line's total but not its subtotal.
		$fees_before_discounts = [];

		foreach ( $subscription->get_items() as $line_item_id => $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = wcs_get_canonical_product_id( $line_item );

			if ( empty( $parent_lines[ $product_id ]['quantity'] ) || $parent_lines[ $product_id ]['synced'] ) {
				continue;
			}

			$quantity = (int) $line_item->get_quantity();

			if ( $quantity <= 0 ) {
				self::log_sign_up_fee_error( $subscription, 'a line has no quantity' );

				return null;
			}

			$line                                   = $parent_lines[ $product_id ];
			$unit_price                             = (float) $line_item->get_subtotal() / $quantity;
			$fees_before_discounts[ $line_item_id ] = max( 0.0, $line['subtotal'] - $unit_price * $line['quantity'] );
		}

		$discounts = self::get_parent_discounts( $parent, $line_discounts );
		$all_fees  = array_sum( $fees_before_discounts );

		$sign_up_fees = 0;

		foreach ( $subscription->get_items() as $line_item_id => $line_item ) {
			$product_id = wcs_get_canonical_product_id( $line_item );

			if ( ! $line_item instanceof WC_Order_Item_Product || empty( $parent_lines[ $product_id ]['quantity'] ) ) {
				continue;
			}

			$line = $parent_lines[ $product_id ];

			$fee = 0.0;

			try {
				if ( $line['synced'] ) {
					// A synchronised line records the fee it charged. Per unit and without tax: the tax-inclusive figure
					// adds the tax for the whole line to one unit's fee.
					$fee = (float) $subscription->get_items_sign_up_fee( $line_item ) * $line['quantity'];
				} else {
					$fee = $fees_before_discounts[ $line_item_id ];

					// A sign-up fee coupon discounted the fees alone. Other coupons, and discounts made by hand,
					// discounted the price and the fee together, so the fee takes its share.
					if ( $all_fees > 0 ) {
						$fee -= $discounts['sign_up_fee'] * $fees_before_discounts[ $line_item_id ] / $all_fees;
					}

					if ( $parent_subtotal > 0 ) {
						$fee -= $discounts['other'] * $fees_before_discounts[ $line_item_id ] / $parent_subtotal;
					}

					$fee = min( max( 0.0, $fee ), $fees_before_discounts[ $line_item_id ] );

					/**
					 * This filter is documented in includes/core/class-wc-subscription.php
					 *
					 * @since 9.6.0 Also applied to the sign-up fee the automatic payment reminders leave out of the last payment.
					 */
					$fee = (float) apply_filters( 'woocommerce_subscription_items_sign_up_fee', $fee / $line['quantity'], $line_item, $subscription, 'exclusive_of_tax' ) * $line['quantity'];
				}

				$error = is_finite( $fee ) ? '' : 'the fee is not a finite number';
			} catch ( Throwable $e ) {
				// Such as a division by zero for a zero-total line, or a filter callback's type error.
				$error = $e->getMessage();
			}

			// On PHP 7.4 a division by zero gives a warning and NAN or INF rather than an error.
			if ( '' !== $error ) {
				self::log_sign_up_fee_error( $subscription, $error );

				return null;
			}

			// The fee's share of the line's tax.
			if ( $line['total'] > 0 ) {
				$fee += $line['total_tax'] * min( $fee / $line['total'], 1 );
			}

			$sign_up_fees += $fee;
		}

		// Shipping paid with the parent order is one-off, like the fee, when the subscription charges none.
		if ( 0.0 === (float) $subscription->get_shipping_total() + (float) $subscription->get_shipping_tax() ) {
			$sign_up_fees += (float) $parent->get_shipping_total() + (float) $parent->get_shipping_tax();
		}

		$amount = (float) $parent->get_total() - $sign_up_fees;

		// Nothing was paid for the subscription itself, as with a synchronised subscription that charged nothing up front.
		if ( $amount <= 0 ) {
			return null;
		}

		return [
			'type'   => 'parent',
			'amount' => $amount,
		];
	}

	/**
	 * Log that the sign-up fee paid with the parent order couldn't be worked out, so the reminder leaves out the
	 * comparison rather than stop.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param string          $error        What went wrong.
	 */
	private static function log_sign_up_fee_error( $subscription, $error ) {
		wc_get_logger()->warning(
			sprintf(
				'Could not work out the sign-up fee paid for subscription #%d, so its reminder leaves out the comparison with the last payment: %s',
				$subscription->get_id(),
				$error
			),
			[ 'source' => 'woocommerce-subscriptions' ]
		);
	}

	/**
	 * Get the parent order's discounts on its product lines, by what they discounted.
	 *
	 * @param WC_Order $parent_order   The parent order.
	 * @param float    $line_discounts The discounts on the order's product lines, without tax.
	 *
	 * @return array {
	 *     @type float $sign_up_fee Sign-up fee coupons' discounts, which come off the fees alone.
	 *     @type float $other       Every other discount except recurring coupons', which come off the price alone.
	 * }
	 */
	private static function get_parent_discounts( $parent_order, $line_discounts ) {
		$sign_up_fee = 0.0;
		$recurring   = 0.0;

		foreach ( $parent_order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$type     = Coupons::get_item_discount_type( $coupon_item );
			$discount = max( 0.0, (float) $coupon_item->get_discount() );

			if ( in_array( $type, self::SIGN_UP_FEE_COUPON_TYPES, true ) ) {
				$sign_up_fee += $discount;
			} elseif ( in_array( $type, self::RECURRING_COUPON_TYPES, true ) ) {
				$recurring += $discount;
			}
		}

		return [
			'sign_up_fee' => $sign_up_fee,
			'other'       => max( 0.0, $line_discounts - $sign_up_fee - $recurring ),
		];
	}

	/**
	 * Get the subscription's latest paid renewal order.
	 *
	 * Renewal orders are loaded newest first, stopping at the first paid one, so a usual send loads one order.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return WC_Order|null
	 */
	private static function get_last_paid_renewal( $subscription ) {
		$renewal_ids = array_map( 'absint', $subscription->get_related_orders( 'ids', 'renewal' ) );
		rsort( $renewal_ids );

		foreach ( $renewal_ids as $renewal_id ) {
			$renewal = wc_get_order( $renewal_id );

			if ( $renewal instanceof WC_Order && $renewal->is_paid() ) {
				return $renewal;
			}
		}

		return null;
	}

	/**
	 * Whether the parent order bought this subscription's products and nothing else.
	 *
	 * @param WC_Order        $parent_order The parent order.
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	private static function parent_is_only_for_subscription( $parent_order, $subscription ) {
		if ( 1 !== count( wcs_get_subscriptions_for_order( $parent_order, [ 'order_type' => 'parent' ] ) ) ) {
			return false;
		}

		$subscription_products = [];

		foreach ( $subscription->get_items() as $line_item ) {
			$subscription_products[ wcs_get_canonical_product_id( $line_item ) ] = true;
		}

		foreach ( $parent_order->get_items() as $order_item ) {
			if ( ! isset( $subscription_products[ wcs_get_canonical_product_id( $order_item ) ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get the discount that applies to the coming payment and not to the one after it.
	 *
	 * That is a limited recurring coupon whose last use is the coming payment. It is removed from the subscription once
	 * that payment is made (WCS_Limited_Recurring_Coupon_Manager::check_coupon_usages()).
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return float The discount, with its tax.
	 */
	private static function get_discount_ending( $subscription ) {
		// Most subscriptions have no coupon: skip loading their orders.
		if ( ! class_exists( 'WCS_Limited_Recurring_Coupon_Manager' ) || ! WCS_Limited_Recurring_Coupon_Manager::order_has_limited_recurring_coupon( $subscription ) ) {
			return 0.0;
		}

		$usages   = WCS_Limited_Recurring_Coupon_Manager::get_limited_coupon_usages( $subscription );
		$discount = 0.0;

		foreach ( $subscription->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon || ! isset( $usages[ $coupon_item->get_code() ] ) ) {
				continue;
			}

			$uses_left = WCS_Limited_Recurring_Coupon_Manager::get_coupon_limit( $coupon_item->get_code() ) - $usages[ $coupon_item->get_code() ]['count'];

			if ( $uses_left <= 1 ) {
				$discount += (float) $coupon_item->get_discount() + (float) $coupon_item->get_discount_tax();
			}
		}

		return $discount;
	}

	/**
	 * Format a time for the reminder, in the site's date format and timezone.
	 *
	 * @param int $timestamp A UTC timestamp.
	 *
	 * @return string
	 */
	private static function format_date( $timestamp ) {
		return date_i18n( wc_date_format(), wcs_date_to_time( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ) ) );
	}
}
