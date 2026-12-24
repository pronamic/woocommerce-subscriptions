<?php
/**
 * Billing-frequency groups for subscription notices.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Compliance;

use WC_Subscription;

/**
 * Places a subscription in a group by how often it bills.
 *
 * Reminder lead times are set per group, and cooling-off eligibility uses the yearly group. The
 * thresholds follow the UK subscription rules requirements (sections 2 and 8), but the groups name no
 * country.
 *
 * There are two ways to read the group:
 *
 * - get_group() is for reminder lead times. The 'woocommerce_subscriptions_billing_frequency_group'
 *   filter lets a store or a later set of rules place a schedule differently there.
 * - get_default_group() ignores that filter. Use it for anything a merchant must not change, such as
 *   which renewals start a cooling-off period (section 8 fixes these).
 *
 * - Yearly: once a year or less often. Every 1+ years, 12+ months, 52+ weeks or 365+ days.
 * - Multi-month: less often than monthly and more often than yearly, such as every 2, 3, 6 or
 *   11 months, every 5 to 51 weeks, or every 32 to 364 days.
 * - Monthly: once a month or more often. Every month, every 1 to 4 weeks, or every 3 to 31 days.
 * - None: every 1 or 2 days. These plans get no reminder, as in
 *   WCS_Action_Scheduler_Customer_Notifications::is_subscription_period_too_short().
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Billing_Frequency {

	/**
	 * Bills once a year or less often.
	 */
	public const GROUP_YEARLY = 'yearly';

	/**
	 * Bills less often than monthly and more often than yearly.
	 */
	public const GROUP_MULTI_MONTH = 'multi_month';

	/**
	 * Bills once a month or more often, but not every 1 or 2 days.
	 */
	public const GROUP_MONTHLY = 'monthly';

	/**
	 * Bills every 1 or 2 days, too often for a reminder.
	 */
	public const GROUP_NONE = 'none';

	/**
	 * Every group, longest billing frequency first.
	 *
	 * @return string[]
	 */
	public static function get_groups(): array {
		return array( self::GROUP_YEARLY, self::GROUP_MULTI_MONTH, self::GROUP_MONTHLY, self::GROUP_NONE );
	}

	/**
	 * Get the group for a subscription's reminder lead times, from its own billing period and interval.
	 *
	 * The schedule is read from the subscription, however it was created: a subscription product, a
	 * plan on a regular product, or by the merchant. The result can be changed with the
	 * 'woocommerce_subscriptions_billing_frequency_group' filter, so don't use it for rules a merchant
	 * must not change: use get_default_group() for those.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return string One of the GROUP_* constants.
	 */
	public static function get_group( WC_Subscription $subscription ): string {
		$group = self::get_default_group( $subscription );

		/**
		 * Filters the billing-frequency group used for a subscription's reminder lead times.
		 *
		 * The group decides which reminder lead time applies to the subscription. It does not change
		 * which renewals start a cooling-off period. Return one of 'yearly', 'multi_month', 'monthly' or
		 * 'none'. Any other value is ignored and the default group is used.
		 *
		 * @since 9.6.0
		 *
		 * @param string          $group        The default group for the subscription's billing schedule.
		 * @param WC_Subscription $subscription The subscription.
		 */
		$filtered = apply_filters( 'woocommerce_subscriptions_billing_frequency_group', $group, $subscription );

		return is_string( $filtered ) && in_array( $filtered, self::get_groups(), true ) ? $filtered : $group;
	}

	/**
	 * Get the group for a subscription from its billing period and interval alone, without the filter.
	 *
	 * Use this for rules a merchant must not change, such as which renewals start a cooling-off period.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return string One of the GROUP_* constants.
	 */
	public static function get_default_group( WC_Subscription $subscription ): string {
		return self::get_group_for_schedule( (string) $subscription->get_billing_period(), (int) $subscription->get_billing_interval() );
	}

	/**
	 * Get the group for a billing schedule, without the filter.
	 *
	 * An interval below 1, including a negative one, is read as 1. A period other than day, week, month
	 * or year falls in the monthly group, which gives the shortest lead time rather than guessing a
	 * longer one.
	 *
	 * @param string $period   Billing period: 'day', 'week', 'month' or 'year'.
	 * @param int    $interval Billing interval.
	 *
	 * @return string One of the GROUP_* constants.
	 */
	private static function get_group_for_schedule( string $period, int $interval ): string {
		$interval = max( 1, $interval );

		switch ( $period ) {
			case 'year':
				return self::GROUP_YEARLY;
			case 'month':
				if ( $interval >= 12 ) {
					return self::GROUP_YEARLY;
				}
				return 1 === $interval ? self::GROUP_MONTHLY : self::GROUP_MULTI_MONTH;
			case 'week':
				if ( $interval >= 52 ) {
					return self::GROUP_YEARLY;
				}
				return $interval <= 4 ? self::GROUP_MONTHLY : self::GROUP_MULTI_MONTH;
			case 'day':
				if ( $interval <= 2 ) {
					return self::GROUP_NONE;
				}
				if ( $interval >= 365 ) {
					return self::GROUP_YEARLY;
				}
				return $interval <= 31 ? self::GROUP_MONTHLY : self::GROUP_MULTI_MONTH;
			default:
				return self::GROUP_MONTHLY;
		}
	}
}
