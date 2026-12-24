<?php

use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Billing_Frequency;
use Automattic\WooCommerce_Subscriptions\Internal\Emails\Reminder_Payment_Details;
use Automattic\WooCommerce_Subscriptions\Internal\Notifications\Reminder_Lead_Times;
use Automattic\WooCommerce_Subscriptions\Internal\Notifications\Reminder_Records;

/**
 * Scheduler for subscription notifications that uses the Action Scheduler
 *
 * @class     WCS_Action_Scheduler_Customer_Notifications
 * @version   7.7.0
 * @package   WooCommerce Subscriptions/Classes
 * @category  Class
 */
class WCS_Action_Scheduler_Customer_Notifications extends WCS_Scheduler {

	/**
	 * @var int Time offset (in whole seconds) between the notification and the action it's notifying about.
	 *
	 * Since 9.6.0 this is the lead time of monthly and shorter plans, read from the original "Reminder timing" option.
	 * Yearly and multi-month plans have their own lead times; see Reminder_Lead_Times.
	 */
	protected $time_offset;

	/**
	 * Action Scheduler hook for the additional automatic renewal reminder.
	 *
	 * Scheduled with the same arguments and group as the other notifications. Persisted in the Action Scheduler
	 * queue, so the name must not change.
	 *
	 * @since 9.6.0
	 *
	 * @var string
	 */
	public const ADDITIONAL_RENEWAL_REMINDER_ACTION = 'woocommerce_subscriptions_scheduled_customer_notification_renewal_additional';

	/**
	 * @var array|string[] Notifications scheduled by this class.
	 *
	 * Just for reference.
	 */
	protected static $notification_actions = [
		'woocommerce_scheduled_subscription_customer_notification_trial_expiration',
		'woocommerce_scheduled_subscription_customer_notification_expiration',
		'woocommerce_scheduled_subscription_customer_notification_renewal',
		self::ADDITIONAL_RENEWAL_REMINDER_ACTION,
	];

	/**
	 * Name of Action Scheduler group used for customer notification actions.
	 *
	 * @var string
	 */
	protected static $notifications_as_group = 'wcs_customer_notifications';

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct();

		$setting_option = get_option(
			WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$offset_setting_string,
			[
				'number' => 3,
				'unit'   => 'days',
			]
		);
		$this->set_time_offset( self::convert_offset_to_seconds( $setting_option ) );

		add_action( 'woocommerce_before_subscription_object_save', [ $this, 'update_notifications' ], 10, 2 );
		add_action( 'woocommerce_subscription_trial_ended', [ $this, 'schedule_notifications_after_trial' ] );

		add_action( 'update_option_' . WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$offset_setting_string, [ $this, 'set_time_offset_from_option' ], 5, 2 );
		add_action( 'add_option_' . WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$offset_setting_string, [ $this, 'set_time_offset_from_option' ], 5, 2 );
	}

	/**
	 * Check if the subscription period is too short to send a renewal notification.
	 *
	 * Since 9.6.0, a subscription is too short when it falls in the billing-frequency group that gets no reminders
	 * (every 1 or 2 days, unless the 'woocommerce_subscriptions_billing_frequency_group' filter places it elsewhere).
	 *
	 * @param $subscription
	 *
	 * @return bool
	 */
	public static function is_subscription_period_too_short( $subscription ) {
		if ( $subscription instanceof WC_Subscription ) {
			return Billing_Frequency::GROUP_NONE === Billing_Frequency::get_group( $subscription );
		}

		$period   = $subscription->get_billing_period();
		$interval = $subscription->get_billing_interval();

		// By default, there are no shorter periods than days in WCS, so we ignore hours, minutes, etc.
		if ( $interval <= 2 && 'day' === $period ) {
			return true;
		}

		return false;
	}

	/**
	 * Return time offset for notifications for given subscription.
	 *
	 * Since 9.6.0, the offset is the lead time for the subscription's billing-frequency group (yearly, multi-month, or
	 * monthly and shorter), for every notification type. It can be changed with the filter.
	 *
	 * @param WC_Subscription $subscription
	 * @param string $notification_type
	 *
	 * @return mixed|null
	 */
	public function get_time_offset( $subscription, $notification_type ) {
		/**
		 * Offset between a subscription event and related notification.
		 *
		 * @since 7.7.0
		 *
		 * @param int $time_offset In seconds
		 * @param WC_Subscription $subscription
		 * @param string $notification_type Can be 'trial_end', 'next_payment' or 'end'.
		 *
		 * @return int
		 */
		return apply_filters( 'woocommerce_subscription_customer_notification_time_offset', $this->get_group_time_offset( $subscription ), $subscription, $notification_type );
	}

	/**
	 * Return the lead time, in seconds, for the subscription's billing-frequency group, before the filter.
	 *
	 * Monthly and shorter plans use $this->time_offset, which follows the original "Reminder timing" option.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription
	 *
	 * @return int
	 */
	protected function get_group_time_offset( $subscription ) {
		if ( ! $subscription instanceof WC_Subscription ) {
			return $this->time_offset;
		}

		$group = Billing_Frequency::get_group( $subscription );

		if ( ! in_array( $group, Reminder_Lead_Times::get_additional_reminder_groups(), true ) ) {
			return $this->time_offset;
		}

		return Reminder_Lead_Times::get_lead_time_in_seconds( $group );
	}

	/**
	 * General time offset setter.
	 *
	 * Since 9.6.0 the offset applies to monthly and shorter plans only. Yearly and multi-month plans use their own
	 * lead times (Reminder_Lead_Times); use the 'woocommerce_subscription_customer_notification_time_offset' filter
	 * to change the offset for any plan.
	 *
	 * @param int $time_offset In seconds
	 *
	 * @return void
	 */
	public function set_time_offset( $time_offset ) {
		$this->time_offset = $time_offset;
	}

	/**
	 * Set the offset based on new value set in the option.
	 *
	 * @param $_ Unused parameter.
	 * @param $new_option_value
	 *
	 * @return void
	 */
	public function set_time_offset_from_option( $_, $new_option_value ) {
		$this->time_offset = self::convert_offset_to_seconds( $new_option_value );
	}

	/**
	 * Calculate time offset in seconds from the settings array.
	 *
	 * @param array $offset Format: [ 'number' => 3, 'unit' => 'days' ]
	 *
	 * @return int
	 */
	protected static function convert_offset_to_seconds( $offset ) {
		return Reminder_Lead_Times::to_seconds( $offset );
	}

	/**
	 * Maybe schedule a notification action for given subscription and timestamp.
	 *
	 * Will *not* schedule notification if:
	 *  - the notifications are globally disabled,
	 *  - the subscription isn't active/pending-cancel,
	 *  - the subscription's billing cycle is less than 3 days,
	 *  - the subscription has had this reminder for the date it is about (see Reminder_Records),
	 *  - there is already the same action scheduled for the same subscription and time.
	 *
	 * If only the time differs, the previous scheduled action will be unscheduled and a new one will replace it.
	 *
	 * A first renewal or trial-end reminder whose time has passed, for a date still to come, is scheduled to go straight
	 * away: the date was set or moved inside the lead time, or a longer lead time was saved. An expiration notice or
	 * additional reminder whose time has passed is not scheduled.
	 *
	 * @param WC_Subscription $subscription Subscription to schedule the action for.
	 * @param string $action Action ID to schedule.
	 * @param int $timestamp Time to schedule the notification for.
	 *
	 * @return void
	 */
	protected function maybe_schedule_notification( $subscription, $action, $timestamp ) {
		if ( ! WC_Subscriptions_Email_Notifications::notifications_globally_enabled() ) {
			return;
		}

		if ( ! $subscription->has_status( [ 'active', 'pending-cancel' ] ) ) {
			return;
		}

		// A plan in the group with no reminders (by billing schedule or filter) keeps none queued.
		if ( self::is_subscription_period_too_short( $subscription ) ) {
			$this->unschedule_actions( $action, self::get_action_args( $subscription ) );
			return;
		}

		$action_args = self::get_action_args( $subscription );

		$next_scheduled = as_next_scheduled_action( $action, $action_args, self::$notifications_as_group );

		$type_and_slot = Reminder_Records::get_type_and_slot_for_action( $action );
		$target        = $type_and_slot ? $subscription->get_time( $type_and_slot[0] ) : 0;

		$now = time();

		if ( $target && Reminder_Records::has_been_sent( $subscription, $type_and_slot[0], $type_and_slot[1], $target ) ) {
			// A baseline doesn't cover an action queued before it that hasn't run yet, such as one held up in a busy
			// queue when the store updated: leave it to run.
			if ( is_int( $next_scheduled ) && $next_scheduled <= $now && ! Reminder_Records::has_been_sent( $subscription, $type_and_slot[0], $type_and_slot[1], $target, false ) ) {
				return;
			}

			$this->unschedule_actions( $action, $action_args );
			return;
		}

		$send_now = false;

		// A first renewal or trial-end reminder whose time has passed, for a date still to come, goes straight away.
		// The additional reminder doesn't: the first reminder covers a subscriber who has had none. Nor does an
		// expiration notice, which keeps its timing.
		if ( $type_and_slot && Reminder_Lead_Times::SLOT_FIRST === $type_and_slot[1] && 'end' !== $type_and_slot[0] && $timestamp <= $now && $target > $now ) {
			// One queued to go straight away already will do. It sends for the date the subscription has when it runs.
			if ( is_int( $next_scheduled ) && $next_scheduled <= $now ) {
				return;
			}

			$timestamp = $now;
			$send_now  = true;
		}

		if ( $timestamp === $next_scheduled ) {
			return;
		}

		$this->unschedule_actions( $action, $action_args );

		// Only reschedule if it's in the future, or now for a reminder that goes straight away.
		if ( $timestamp <= $now && ! $send_now ) {
			return;
		}

		$action_id = as_schedule_single_action( $timestamp, $action, $action_args, self::$notifications_as_group );

		// A zero action ID means Action Scheduler could not store the action. The previous notification was
		// unscheduled before we got here, so the customer will not be notified unless it is scheduled again.
		if ( empty( $action_id ) ) {
			$this->log_unscheduled_subscription_event( self::REASON_NO_ACTION_ID, $action, $action_args, $timestamp );
		}
	}

	/**
	 * Subtract time offset from given datetime based on the settings and subscription properties and return resulting timestamp.
	 *
	 * @param string $datetime
	 * @param WC_Subscription $subscription
	 * @param string $notification_type Can be 'trial_end', 'next_payment' or 'end'.
	 *
	 * @return int
	 */
	protected function subtract_time_offset( $datetime, $subscription, $notification_type ) {
		$dt = new DateTime( $datetime, new DateTimeZone( 'UTC' ) );

		return $dt->getTimestamp() - $this->get_time_offset( $subscription, $notification_type );
	}

	/**
	 * Get the notification action name based on the date type.
	 *
	 * @param string $date_type
	 *
	 * @return string
	 */
	public static function get_action_from_date_type( $date_type ) {
		$action = '';

		switch ( $date_type ) {
			case 'trial_end':
				$action = 'woocommerce_scheduled_subscription_customer_notification_trial_expiration';
				break;
			case 'next_payment':
				$action = 'woocommerce_scheduled_subscription_customer_notification_renewal';
				break;
			case 'end':
				$action = 'woocommerce_scheduled_subscription_customer_notification_expiration';
				break;
		}

		return $action;
	}

	/**
	 * Update notifications when subscription gets updated.
	 *
	 * To make batch processing easier, we need to handle the following use case:
	 * 1. Subscription S1 gets updated.
	 * 2. Notification config gets updated, a batch to fix all subscriptions is started and processes all subscriptions
	 *    with update time before the config got updated.
	 * 3. Subscription S1 gets updated before it gets processed by the batch process.
	 *
	 * Thus, we update notifications for all subscriptions that are being updated after notification config change time
	 * and which have their update time before that.
	 *
	 * As this gets called on Subscription save, the modification timestamp should be updated, too, and thus
	 * the currently updated subscription no longer needs to be processed by the batch process.
	 *
	 * Since 9.6.0, notifications are also updated when the save changes the billing period or interval.
	 *
	 * @param WC_Subscription $subscription
	 * @param $subscription_data_store
	 *
	 * @return void
	 */
	public function update_notifications( $subscription, $subscription_data_store ) {
		if ( ! $subscription->has_status( 'active' ) && ! $subscription->has_status( 'pending-cancel' ) ) {
			return;
		}

		// Here, we need the 'old' update timestamp for comparison, so can't use get_date_modified() method.
		$subscription_update_time_raw = array_key_exists( 'date_modified', $subscription->get_data() ) ? $subscription->get_data()['date_modified'] : $subscription->get_date_created();
		if ( ! $subscription_update_time_raw ) {
			$subscription_update_utc_timestamp = 0;
		} else {
			$subscription_update_time_raw->setTimezone( new DateTimeZone( 'UTC' ) );
			$subscription_update_utc_timestamp = $subscription_update_time_raw->getTimestamp();
		}

		$notification_settings_update_utc_timestamp = get_option( 'wcs_notification_settings_update_time', 0 );

		$settings_changed = $subscription_update_utc_timestamp < $notification_settings_update_utc_timestamp;

		// The lead time, the additional reminder and the previous renewal all depend on the billing schedule, which a
		// switch, an admin edit or the REST API can change without changing a date. A reminder whose new time has
		// already passed (a monthly plan becoming yearly, say) is handled like any other past-due reminder: a first
		// renewal or trial-end reminder for a date still to come goes straight away.
		if ( ! $settings_changed && ! self::is_billing_schedule_changing( $subscription ) ) {
			return;
		}

		$this->schedule_all_notifications( $subscription );
	}

	/**
	 * Schedule the renewal reminder once a free trial ends before the first payment is due.
	 *
	 * A renewal reminder is only valid after the trial, so none is queued during it. Usually the payment is due as the
	 * trial ends, and processing it schedules the next reminders. When it is due on a later day (a synchronized
	 * subscription, or an edited next payment date) nothing else would schedule its reminder. A payment later the same
	 * day needs none: the trial ending reminder gave that date.
	 *
	 * @since 9.6.0
	 *
	 * @param int $subscription_id Subscription ID.
	 *
	 * @return void
	 */
	public function schedule_notifications_after_trial( $subscription_id ) {
		$subscription = wcs_get_subscription( $subscription_id );

		if ( ! $subscription || ! $subscription->has_status( 'active' ) || ! Reminder_Payment_Details::is_payment_after_trial( $subscription ) ) {
			return;
		}

		$this->schedule_all_notifications( $subscription );
	}

	/**
	 * Whether a saved subscription has an unsaved change to its billing period or interval.
	 *
	 * The date hooks already reschedule when switching or the schedule meta box also updates a date; this catches a
	 * save that changes only the billing schedule.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 *
	 * @return bool
	 */
	private static function is_billing_schedule_changing( $subscription ) {
		if ( ! $subscription->get_id() ) {
			return false;
		}

		$changes = $subscription->get_changes();

		return array_key_exists( 'billing_period', $changes ) || array_key_exists( 'billing_interval', $changes );
	}

	/**
	 * Schedule a notification with given type for given subscription.
	 *
	 * Date/time is determined automatically based on notification type, dates stored on the subscription,
	 * and offset WCS_Action_Scheduler_Customer_Notifications::$time_offset.
	 *
	 * @param WC_Subscription $subscription
	 * @param string $notification_type
	 *
	 * @return void
	 */
	protected function schedule_notification( $subscription, $notification_type ) {
		$action_name = self::get_action_from_date_type( $notification_type );

		$this->maybe_schedule_notification(
			$subscription,
			$action_name,
			$this->get_notification_timestamp( $subscription, $notification_type )
		);
	}

	/**
	 * Get the time to send a notification of the given type and slot.
	 *
	 * The lead time is subtracted from the date the notification is about. For a renewal or expiration, a time at or
	 * before the previous renewal is moved to the day after it: a lead time as long as the billing period or longer
	 * would otherwise remind the subscriber with, or before, the renewal in between.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription
	 * @param string          $notification_type Can be 'trial_end', 'next_payment' or 'end'.
	 * @param string          $slot              Reminder_Lead_Times::SLOT_FIRST, or SLOT_ADDITIONAL for the
	 *                                           additional renewal reminder.
	 *
	 * @return int|null Timestamp, or null when the slot has no notification for this subscription.
	 */
	protected function get_notification_timestamp( $subscription, $notification_type, $slot = Reminder_Lead_Times::SLOT_FIRST ) {
		$event_date = $subscription->get_date( $notification_type );

		if ( Reminder_Lead_Times::SLOT_ADDITIONAL === $slot ) {
			$lead_time = 'next_payment' === $notification_type ? Reminder_Lead_Times::get_additional_lead_time_in_seconds( Billing_Frequency::get_group( $subscription ) ) : null;

			if ( null === $lead_time || ! $event_date ) {
				return null;
			}

			$timestamp = wcs_date_to_time( $event_date ) - $lead_time;
		} else {
			$timestamp = $this->subtract_time_offset( $event_date, $subscription, $notification_type );
		}

		// A trial end is not on the billing schedule, so it has no previous renewal. A lead time equal to the billing
		// period is moved too: a reminder at the previous renewal itself would arrive with that renewal's payment.
		if ( $event_date && in_array( $notification_type, [ 'next_payment', 'end' ], true ) ) {
			$previous_renewal = $this->get_previous_renewal_time( $subscription, wcs_date_to_time( $event_date ) );

			if ( $previous_renewal && $timestamp <= $previous_renewal ) {
				$timestamp = ( new DateTimeImmutable( '@' . $previous_renewal ) )->setTimezone( wp_timezone() )->modify( '+1 day' )->getTimestamp();
			}
		}

		return $timestamp;
	}

	/**
	 * Whether the time for a subscription's reminder has passed, going by its dates and the current lead times.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription
	 * @param string          $notification_type Can be 'trial_end', 'next_payment' or 'end'.
	 * @param string          $slot              Reminder_Lead_Times::SLOT_FIRST or SLOT_ADDITIONAL.
	 *
	 * @return bool False when the slot has no notification for this subscription.
	 */
	public function has_reminder_time_passed( $subscription, $notification_type, $slot = Reminder_Lead_Times::SLOT_FIRST ) {
		$timestamp = $this->get_notification_timestamp( $subscription, $notification_type, $slot );

		return null !== $timestamp && $timestamp <= time();
	}

	/**
	 * Get the time of the renewal before the given date, by the subscription's billing schedule.
	 *
	 * The previous renewal is the date one billing period earlier. Days and weeks are stepped back in fixed lengths of
	 * time, as WC_Subscription::calculate_date() steps them forward, so a daylight saving change in between doesn't
	 * move it. Months and years are stepped back in the store's timezone, keeping the day of the month, or the last
	 * day of a shorter month.
	 *
	 * A date on the last day of its month is ambiguous: wcs_add_months() reaches it from that day of the earlier month
	 * or any later one (28 February follows 28, 29, 30 or 31 January). The subscription's last order settles it when
	 * it was created on one of those days. Otherwise the latest of them is used, so the previous renewal is never put
	 * earlier than it can have been and a reminder is never sent before it.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription
	 * @param int             $event_timestamp The renewal or expiration date.
	 *
	 * @return int Timestamp, or 0 when the billing schedule is unknown.
	 */
	protected function get_previous_renewal_time( $subscription, $event_timestamp ) {
		$interval = absint( $subscription->get_billing_interval() );
		$period   = $subscription->get_billing_period();

		if ( ! $interval || ! in_array( $period, [ 'day', 'week', 'month', 'year' ], true ) ) {
			return 0;
		}

		if ( in_array( $period, [ 'day', 'week' ], true ) ) {
			return $event_timestamp - $interval * ( 'week' === $period ? WEEK_IN_SECONDS : DAY_IN_SECONDS );
		}

		$event = ( new DateTimeImmutable( '@' . $event_timestamp ) )->setTimezone( wp_timezone() );

		$months   = 'year' === $period ? 12 * $interval : $interval;
		$day      = (int) $event->format( 'j' );
		$first_of = $event->setDate( (int) $event->format( 'Y' ), (int) $event->format( 'n' ), 1 )->modify( "-{$months} month" );
		$days_in  = (int) $first_of->format( 't' );
		$earliest = $first_of->setDate( (int) $first_of->format( 'Y' ), (int) $first_of->format( 'n' ), min( $day, $days_in ) );

		if ( (int) $event->format( 't' ) !== $day || $days_in <= $day ) {
			return $earliest->getTimestamp();
		}

		$latest     = $earliest->setDate( (int) $earliest->format( 'Y' ), (int) $earliest->format( 'n' ), $days_in );
		$last_order = (int) $subscription->get_time( 'last_order_date_created' );

		if ( $last_order ) {
			$last_order_date = ( new DateTimeImmutable( '@' . $last_order ) )->setTimezone( wp_timezone() );

			if ( $last_order_date->format( 'Y-m-d' ) >= $earliest->format( 'Y-m-d' ) && $last_order_date->format( 'Y-m-d' ) <= $latest->format( 'Y-m-d' ) ) {
				return $earliest->setDate( (int) $earliest->format( 'Y' ), (int) $earliest->format( 'n' ), (int) $last_order_date->format( 'j' ) )->getTimestamp();
			}
		}

		return $latest->getTimestamp();
	}

	/**
	 * Schedule or unschedule the additional automatic renewal reminder.
	 *
	 * Scheduled when the renewal reminder is valid for the subscription, its billing-frequency group has the
	 * additional reminder turned on, and the additional reminder falls after the first one. Whether the subscription
	 * renews automatically is checked when it is sent, because the payment method can change in between.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription
	 * @param array           $valid_notifications Notification types valid for the subscription.
	 *
	 * @return void
	 */
	protected function schedule_additional_renewal_reminder( $subscription, $valid_notifications ) {
		$timestamp = in_array( 'next_payment', $valid_notifications, true )
			? $this->get_notification_timestamp( $subscription, 'next_payment', Reminder_Lead_Times::SLOT_ADDITIONAL )
			: null;

		// The first reminder is queued at its calculated time or, once that has passed, no later than now (sent straight
		// away, or not at all). The additional reminder is only ever scheduled in the future, so comparing with the
		// calculated time keeps it after the first.
		if ( null === $timestamp || $timestamp <= $this->get_notification_timestamp( $subscription, 'next_payment' ) ) {
			$this->unschedule_actions( self::ADDITIONAL_RENEWAL_REMINDER_ACTION, self::get_action_args( $subscription ) );
			return;
		}

		$this->maybe_schedule_notification( $subscription, self::ADDITIONAL_RENEWAL_REMINDER_ACTION, $timestamp );
	}

	/**
	 * Schedule all notifications for a subscription based on the dates defined on the subscription.
	 *
	 * Which notifications are needed for the subscription is determined by \WCS_Action_Scheduler_Customer_Notifications::get_valid_notifications.
	 *
	 * @param WC_Subscription $subscription
	 *
	 * @return void
	 */
	protected function schedule_all_notifications( $subscription ) {
		$valid_notifications  = self::get_valid_notifications( $subscription );
		$actual_notifications = $this->get_notifications( $subscription );

		// Unschedule notifications that aren't valid for this subscription.
		$notifications_to_unschedule = array_diff( $actual_notifications, $valid_notifications );
		foreach ( $notifications_to_unschedule as $notification_type ) {
			$this->unschedule_actions( self::get_action_from_date_type( $notification_type ), self::get_action_args( $subscription ) );
		}

		// Schedule/check scheduling for valid notifications.
		foreach ( $valid_notifications as $notification_type ) {
			$this->schedule_notification( $subscription, $notification_type );
		}

		$this->schedule_additional_renewal_reminder( $subscription, $valid_notifications );
	}

	/**
	 * Set which date types are affecting the notifications.
	 *
	 * Currently, only trial_end, end and next_payment are being used.
	 *
	 * @return void
	 */
	public function set_date_types_to_schedule() {
		$this->date_types_to_schedule = [
			'trial_end',
			'next_payment',
			'end',
		];
	}

	/**
	 * Schedule notifications if the date has changed.
	 *
	 * @param object $subscription An instance of a WC_Subscription object
	 * @param string $date_type Can be 'trial_end', 'next_payment', 'payment_retry', 'end', 'end_of_prepaid_term' or a custom date type
	 * @param string $datetime A MySQL formatted date/time string in the GMT/UTC timezone.
	 */
	public function update_date( $subscription, $date_type, $datetime ) {
		if ( in_array( $date_type, $this->get_date_types_to_schedule(), true ) ) {
			$this->schedule_all_notifications( $subscription );
		}
	}

	/**
	 * Schedule notifications if the date has been deleted.
	 *
	 * @param WC_Subscription $subscription An instance of a WC_Subscription object
	 * @param string $date_type Can be 'trial_end', 'next_payment', 'end', 'end_of_prepaid_term' or a custom date type
	 */
	public function delete_date( $subscription, $date_type ) {
		$action = $this->get_action_from_date_type( $date_type );
		if ( $action ) {
			$this->unschedule_actions( $action, self::get_action_args( $subscription ) );
		}

		$this->schedule_all_notifications( $subscription );
	}

	/**
	 * Unschedule all notifications for a subscription.
	 *
	 * @param object $subscription An instance of a WC_Subscription object
	 * @param array $exceptions Array of notification actions to not unschedule
	 *
	 * @return void
	 */
	public function unschedule_all_notifications( $subscription = null, $exceptions = [] ) {
		foreach ( self::$notification_actions as $action ) {
			if ( in_array( $action, $exceptions, true ) ) {
				continue;
			}

			$this->unschedule_actions( $action, self::get_action_args( $subscription ) );
		}
	}

	/**
	 * When a subscription's status is updated, maybe schedule an event
	 *
	 * @param object $subscription An instance of a WC_Subscription object
	 * @param string $new_status New subscription status
	 * @param string $old_status Previous subscription status
	 */
	public function update_status( $subscription, $new_status, $old_status ) {

		switch ( $new_status ) {
			case 'active':
				// Schedule new notifications (will also unschedule unneeded ones).
				$this->schedule_all_notifications( $subscription );
				break;
			case 'pending-cancel':
				// Unschedule all except expiration notification.
				$this->unschedule_all_notifications( $subscription, [ 'woocommerce_scheduled_subscription_customer_notification_expiration' ] );
				break;
			case 'on-hold':
			case 'cancelled':
			case 'switched':
			case 'expired':
			case 'trash':
				$this->unschedule_all_notifications( $subscription );
				break;
		}
	}

	/**
	 * Get the args to set on the scheduled action.
	 *
	 * @param WC_Subscription|null $subscription An instance of WC_Subscription to get the hook for
	 *
	 * @return array Array of name => value pairs stored against the scheduled action.
	 */
	public static function get_action_args( $subscription ) {
		if ( ! $subscription ) {
			return [];
		}

		$action_args = [ 'subscription_id' => $subscription->get_id() ];

		return $action_args;
	}

	/**
	 * Get the args to set on the scheduled action.
	 *
	 * @param string $action_hook Name of event used as the hook for the scheduled action.
	 * @param array $action_args Array of name => value pairs stored against the scheduled action.
	 */
	protected function unschedule_actions( $action_hook, $action_args = [] ) {
		as_unschedule_all_actions( $action_hook, $action_args, self::$notifications_as_group );
	}

	/**
	 * Returns true if given date for subscription is now or in the future.
	 *
	 * @param WC_Subscription $subscription Subscription whose date is examined.
	 * @param string $date_type Date type to evaluate.
	 *
	 * @return bool
	 */
	protected static function is_date_in_the_future_or_now( $subscription, $date_type ) {
		$dt        = new DateTime( $subscription->get_date( $date_type ), new DateTimeZone( 'UTC' ) );
		$timestamp = $dt->getTimestamp();

		return $timestamp >= time();
	}

	/**
	 * Return an array of notifications valid for given subscription based on the dates set on the subscription.
	 *
	 * This method doesn't take status into account. That's done in \WCS_Action_Scheduler_Customer_Notifications::update_status.
	 *
	 * Possible values in the array: 'end', 'trial_end', 'next_payment'.
	 *
	 * @param WC_Subscription $subscription
	 *
	 * @return array
	 * @throws Exception
	 */
	public static function get_valid_notifications( $subscription ) {
		$notifications = [];

		if ( $subscription->get_date( 'end' ) && self::is_date_in_the_future_or_now( $subscription, 'end' ) ) {
			$notifications[] = 'end';
		}

		if ( $subscription->get_date( 'trial_end' ) && self::is_date_in_the_future_or_now( $subscription, 'trial_end' ) ) {
			$notifications[] = 'trial_end';
		}

		if ( $subscription->get_date( 'next_payment' ) ) {

			// Renewal notification is only valid after the trial ended.
			$trial_end = $subscription->get_date( 'trial_end' );
			if ( $trial_end ) {
				$trial_end_dt        = new DateTime( $trial_end, new DateTimeZone( 'UTC' ) );
				$trial_end_timestamp = $trial_end_dt->getTimestamp();

				// The trial has ended at its end time: notifications are scheduled again then, possibly in the same second.
				if ( $trial_end_timestamp <= time() && self::is_date_in_the_future_or_now( $subscription, 'next_payment' ) ) {
					$notifications[] = 'next_payment';
				}
			} elseif ( self::is_date_in_the_future_or_now( $subscription, 'next_payment' ) ) {
				$notifications[] = 'next_payment';
			}
		}

		/**
		 * Filter: `woocommerce_subscription_valid_customer_notification_types`.
		 *
		 * Allows filtering the list of notification types that will be scheduled for a particular subscription.
		 *
		 * Default array format returned:
		 *
		 * array(
		 *     'next_payment', // Exists if the subscription contains a next payment date in the future.
		 *     'trial_end',    // Exists if the subscription contains a trial end date in the future.
		 *     'end'           // Exists if the subscription contains an end date in the future.
		 * )
		 *
		 * @since 7.2.0
		 *
		 * @param array           $notifications Array of valid notification types.
		 * @param WC_Subscription $subscription  Subscription object.
		 */
		return (array) apply_filters( 'woocommerce_subscription_valid_customer_notification_types', $notifications, $subscription );
	}

	/**
	 * Returns a list of currently scheduled notifications for a subscription.
	 *
	 * Notifications are identified by the date type of the subscription.
	 * I.e. possible values are: 'end', 'trial_end' and 'next_payment'.
	 *
	 * @param $subscription
	 *
	 * @return array
	 */
	public function get_notifications( $subscription ) {
		$notifications = [];

		$date_types = $this->get_date_types_to_schedule();

		foreach ( $date_types as $date_type ) {
			$next_scheduled = as_next_scheduled_action(
				self::get_action_from_date_type( $date_type ),
				self::get_action_args( $subscription ),
				self::$notifications_as_group
			);
			if ( $next_scheduled ) {
				$notifications[] = $date_type;
			}
		}

		return $notifications;
	}
}
