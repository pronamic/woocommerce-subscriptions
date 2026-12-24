<?php
/**
 * Which reminders a subscription has had for each of its renewals.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Notifications;

use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Billing_Frequency;
use WC_Subscription;
use WC_Subscriptions_Admin;
use WC_Subscriptions_Email_Notifications;
use WCS_Action_Scheduler_Customer_Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a reminder from going twice for the same renewal, trial end or expiration.
 *
 * A reminder is identified by its notification type ('trial_end', 'next_payment' or 'end'), its slot
 * (Reminder_Lead_Times::SLOT_FIRST or SLOT_ADDITIONAL) and the date it is about. A moved date is a different
 * reminder, so a renewal moved to a new date is reminded again. A new time on the same day isn't a new date.
 *
 * A reminder counts as sent when:
 * - it is in the subscription's record, written each time a scheduled reminder runs; or
 * - a baseline covers it. A baseline stands for reminders sent before the record existed, or ones a store chose not to
 *   send: it holds a time and the lead times in force then, and covers each reminder that was already due at that time
 *   for a date still to come, on a subscription that existed then. One is taken the first time this code runs on a
 *   store with reminders on, and another each time reminders are turned on, if the {@see self::ENABLE_FILTER} filter
 *   returns false.
 *
 * Baselines decide what to schedule. A reminder that is running checks only the record: a baseline doesn't cover an
 * action that was queued before it and hadn't run yet.
 *
 * @since 9.6.0
 */
class Reminder_Records {

	/**
	 * Subscription meta holding the record: `[ "<type>:<slot>" => [ <date timestamp>, ... ] ]`.
	 *
	 * Not copied to renewal, resubscribe or switch orders; see WC_Subscriptions_Data_Copier::DEFAULT_EXCLUDED_META_KEYS.
	 *
	 * @var string
	 */
	public const META_KEY = '_woocommerce_subscriptions_reminders_sent';

	/**
	 * Option holding the baselines. Written once on the first run, so it existing means this has started. Autoloaded,
	 * as every request checks it.
	 *
	 * @var string
	 */
	public const BASELINES_OPTION = 'woocommerce_subscriptions_reminder_baselines';

	/**
	 * Filter deciding whether turning reminders on sends them straight away to subscriptions already inside the lead time.
	 *
	 * @var string
	 */
	public const ENABLE_FILTER = 'woocommerce_subscriptions_send_reminders_inside_lead_time_on_enable';

	/**
	 * When reminders were turned on in this request, if that counted the ones already due as sent. Null otherwise.
	 *
	 * @var int|null
	 */
	private static $turned_on_at = null;

	/**
	 * Take the first baseline, if this hasn't run on the store before, and watch for reminders being turned on.
	 *
	 * Called while the plugin loads, after Reminder_Lead_Times::maybe_seed(), so the first baseline holds the lead
	 * times reminders were scheduled with before this release.
	 *
	 * @return void
	 */
	public static function init(): void {
		self::maybe_start();

		$switch_option = self::get_switch_option_name();

		// Before the batch that reschedules reminders is queued at the default priority.
		add_action( 'update_option_' . $switch_option, array( __CLASS__, 'handle_switch_updated' ), 5, 2 );
		add_action( 'add_option_' . $switch_option, array( __CLASS__, 'handle_switch_added' ), 5, 2 );

		$lead_time_options   = Reminder_Lead_Times::get_added_option_names();
		$lead_time_options[] = Reminder_Lead_Times::get_lead_time_option_name( Billing_Frequency::GROUP_MONTHLY );

		foreach ( $lead_time_options as $option_name ) {
			add_action( 'update_option_' . $option_name, array( __CLASS__, 'handle_lead_time_saved' ), 5, 0 );
			add_action( 'add_option_' . $option_name, array( __CLASS__, 'handle_lead_time_saved' ), 5, 0 );
		}
	}

	/**
	 * Take the first baseline, once per store.
	 *
	 * With reminders on, every reminder already due counts as sent: the scheduler before this release skipped a
	 * reminder whose time had passed, and sent the others on time. With reminders off there is nothing to count.
	 *
	 * @return void
	 */
	public static function maybe_start(): void {
		if ( false !== get_option( self::BASELINES_OPTION ) ) {
			return;
		}

		$baselines = array();

		if ( WC_Subscriptions_Email_Notifications::notifications_globally_enabled() ) {
			$baselines[] = self::get_baseline( time() );
		}

		add_option( self::BASELINES_OPTION, $baselines );
	}

	/**
	 * Count every reminder due at the given time, for a date still to come then, as sent.
	 *
	 * Drops the baselines that can no longer cover a date in the future, and replaces one already taken for this time.
	 *
	 * @param int $time Timestamp.
	 *
	 * @return void
	 */
	public static function add_baseline( int $time ): void {
		$baselines = array_values(
			array_filter(
				self::get_baselines(),
				function ( $baseline ) use ( $time ) {
					return $baseline['time'] !== $time && $baseline['time'] + self::get_longest_lead_time( $baseline ) >= time();
				}
			)
		);

		$baselines[] = self::get_baseline( $time );

		update_option( self::BASELINES_OPTION, $baselines );
	}

	/**
	 * Hooked to `update_option_` for the reminders switch.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 *
	 * @return void
	 */
	public static function handle_switch_updated( $old_value, $value ): void {
		if ( 'yes' !== $value ) {
			self::$turned_on_at = null;
		} elseif ( 'yes' !== $old_value ) {
			self::handle_reminders_turned_on();
		}
	}

	/**
	 * Hooked to `update_option_` and `add_option_` for the lead times.
	 *
	 * The settings screen saves the switch first. When one save turns reminders on and changes the lead times, take the
	 * baseline again with the new ones: they decide which reminders are already due.
	 *
	 * @return void
	 */
	public static function handle_lead_time_saved(): void {
		if ( null !== self::$turned_on_at ) {
			self::add_baseline( self::$turned_on_at );
		}
	}

	/**
	 * Hooked to `add_option_` for the reminders switch.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value.
	 *
	 * @return void
	 */
	public static function handle_switch_added( $option, $value ): void {
		if ( 'yes' === $value ) {
			self::handle_reminders_turned_on();
		}
	}

	/**
	 * The type and slot of a reminder's scheduled action.
	 *
	 * @param string $action Action hook.
	 *
	 * @return array{0: string, 1: string}|null Notification type and slot, or null when the action isn't a reminder.
	 */
	public static function get_type_and_slot_for_action( $action ): ?array {
		switch ( $action ) {
			case 'woocommerce_scheduled_subscription_customer_notification_renewal':
				return array( 'next_payment', Reminder_Lead_Times::SLOT_FIRST );
			case WCS_Action_Scheduler_Customer_Notifications::ADDITIONAL_RENEWAL_REMINDER_ACTION:
				return array( 'next_payment', Reminder_Lead_Times::SLOT_ADDITIONAL );
			case 'woocommerce_scheduled_subscription_customer_notification_trial_expiration':
				return array( 'trial_end', Reminder_Lead_Times::SLOT_FIRST );
			case 'woocommerce_scheduled_subscription_customer_notification_expiration':
				return array( 'end', Reminder_Lead_Times::SLOT_FIRST );
		}

		return null;
	}

	/**
	 * Whether the subscription has had this reminder for the given date.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $type         'trial_end', 'next_payment' or 'end'.
	 * @param string          $slot         Reminder_Lead_Times::SLOT_FIRST or SLOT_ADDITIONAL.
	 * @param int             $target       Timestamp of the date the reminder is about.
	 * @param bool            $include_baselines Whether a baseline counts, as well as the subscription's record.
	 *
	 * @return bool
	 */
	public static function has_been_sent( WC_Subscription $subscription, string $type, string $slot, int $target, bool $include_baselines = true ): bool {
		$record = self::get_record( $subscription );

		// Compare days, as the subscriber sees them: a new time on the same day isn't a new renewal.
		$target_day = wp_date( 'Y-m-d', $target );

		foreach ( $record[ self::get_key( $type, $slot ) ] ?? array() as $reminded ) {
			if ( wp_date( 'Y-m-d', $reminded ) === $target_day ) {
				return true;
			}
		}

		if ( ! $include_baselines ) {
			return false;
		}

		$group   = Billing_Frequency::get_group( $subscription );
		$created = (int) $subscription->get_time( 'date_created' );

		// A renewal reminder isn't valid until a free trial has ended, so none was due during it.
		$valid_from = 'next_payment' === $type ? (int) $subscription->get_time( 'trial_end' ) : 0;

		foreach ( self::get_baselines() as $baseline ) {
			$lead_time = $baseline[ $slot ][ $group ] ?? null;

			// A subscription created at or after the baseline had no reminder due before it.
			if ( null === $lead_time || $created >= $baseline['time'] || $valid_from >= $baseline['time'] ) {
				continue;
			}

			// The first reminder went at the filtered lead time. The stored lead time, rather than today's, keeps a
			// lead time lengthened after the baseline from counting reminders that never went.
			if ( Reminder_Lead_Times::SLOT_FIRST === $slot ) {
				$lead_time = self::get_filtered_lead_time( (int) $lead_time, $subscription, $type );
			}

			if ( $target > $baseline['time'] && $target - $lead_time <= $baseline['time'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A first reminder's stored lead time, passed through the time offset filter as the scheduler does.
	 *
	 * @param int             $lead_time    Seconds.
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $type         'trial_end', 'next_payment' or 'end'.
	 *
	 * @return int Seconds.
	 */
	private static function get_filtered_lead_time( int $lead_time, WC_Subscription $subscription, string $type ): int {
		/**
		 * This filter is documented in includes/core/class-wcs-action-scheduler-customer-notifications.php
		 *
		 * @since 9.6.0 Also applied to the backfill baseline's stored lead time, as it was when the reminder was scheduled.
		 */
		$filtered = apply_filters( 'woocommerce_subscription_customer_notification_time_offset', $lead_time, $subscription, $type );

		return is_numeric( $filtered ) ? (int) $filtered : $lead_time;
	}

	/**
	 * Record that the subscription has had this reminder for the given date.
	 *
	 * Dates already past are dropped from the record, as nothing can be reminded about them again.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $type         'trial_end', 'next_payment' or 'end'.
	 * @param string          $slot         Reminder_Lead_Times::SLOT_FIRST or SLOT_ADDITIONAL.
	 * @param int             $target       Timestamp of the date the reminder is about.
	 *
	 * @return void
	 */
	public static function record( WC_Subscription $subscription, string $type, string $slot, int $target ): void {
		$record = self::get_record( $subscription );
		$key    = self::get_key( $type, $slot );

		$record[ $key ]   = $record[ $key ] ?? array();
		$record[ $key ][] = $target;

		$now = time();

		foreach ( $record as $record_key => $targets ) {
			$targets = array_values(
				array_unique(
					array_filter(
						$targets,
						function ( $time ) use ( $now ) {
							return $time > $now;
						}
					)
				)
			);

			if ( $targets ) {
				$record[ $record_key ] = $targets;
			} else {
				unset( $record[ $record_key ] );
			}
		}

		if ( $record ) {
			$subscription->update_meta_data( self::META_KEY, $record );
		} else {
			$subscription->delete_meta_data( self::META_KEY );
		}

		$subscription->save_meta_data();
	}

	/**
	 * Reminders were turned on: unless the filter asks to send now, count the ones already due as sent.
	 *
	 * @return void
	 */
	private static function handle_reminders_turned_on(): void {
		/**
		 * Filter whether turning reminders on sends them straight away to subscribers already inside the lead time.
		 *
		 * By default, turning reminders on works like saving a longer lead time: each subscriber whose renewal
		 * or trial end is now closer than the lead time gets the reminder straight away. Return false to count those
		 * reminders as sent instead, so reminders start with the next date outside the lead time.
		 *
		 * @since 9.6.0
		 *
		 * @param bool $send_now Whether to send reminders straight away. Default true.
		 */
		$send_now = apply_filters( self::ENABLE_FILTER, true );

		self::$turned_on_at = $send_now ? null : time();

		if ( null !== self::$turned_on_at ) {
			self::add_baseline( self::$turned_on_at );
		}
	}

	/**
	 * A baseline at the given time, with the lead times in force now.
	 *
	 * @param int $time Timestamp.
	 *
	 * @return array{time: int, first: array<string, int>, additional: array<string, int|null>}
	 */
	private static function get_baseline( int $time ): array {
		$baseline = array(
			'time'                               => $time,
			Reminder_Lead_Times::SLOT_FIRST      => array(),
			Reminder_Lead_Times::SLOT_ADDITIONAL => array(),
		);

		foreach ( Reminder_Lead_Times::get_groups() as $group ) {
			$baseline[ Reminder_Lead_Times::SLOT_FIRST ][ $group ] = Reminder_Lead_Times::get_lead_time_in_seconds( $group );
		}

		foreach ( Reminder_Lead_Times::get_additional_reminder_groups() as $group ) {
			$baseline[ Reminder_Lead_Times::SLOT_ADDITIONAL ][ $group ] = Reminder_Lead_Times::get_additional_lead_time_in_seconds( $group );
		}

		return $baseline;
	}

	/**
	 * The stored baselines, leaving out any that are malformed.
	 *
	 * @return array[]
	 */
	private static function get_baselines(): array {
		$baselines = get_option( self::BASELINES_OPTION, array() );

		if ( ! is_array( $baselines ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$baselines,
				function ( $baseline ) {
					return is_array( $baseline ) && isset( $baseline['time'] ) && is_int( $baseline['time'] );
				}
			)
		);
	}

	/**
	 * The longest lead time a baseline holds.
	 *
	 * @param array $baseline Baseline.
	 *
	 * @return int Seconds.
	 */
	private static function get_longest_lead_time( array $baseline ): int {
		$longest = 0;

		foreach ( array( Reminder_Lead_Times::SLOT_FIRST, Reminder_Lead_Times::SLOT_ADDITIONAL ) as $slot ) {
			foreach ( (array) ( $baseline[ $slot ] ?? array() ) as $lead_time ) {
				$longest = max( $longest, (int) $lead_time );
			}
		}

		return $longest;
	}

	/**
	 * The subscription's record, leaving out anything malformed.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 *
	 * @return array<string, int[]>
	 */
	private static function get_record( WC_Subscription $subscription ): array {
		$stored = $subscription->get_meta( self::META_KEY );
		$record = array();

		if ( ! is_array( $stored ) ) {
			return $record;
		}

		foreach ( $stored as $key => $targets ) {
			if ( is_string( $key ) && is_array( $targets ) ) {
				$record[ $key ] = array_values( array_filter( $targets, 'is_int' ) );
			}
		}

		return $record;
	}

	/**
	 * @param string $type Notification type.
	 * @param string $slot Slot.
	 *
	 * @return string
	 */
	private static function get_key( string $type, string $slot ): string {
		return $type . ':' . $slot;
	}

	/**
	 * @return string The reminders on/off option.
	 */
	private static function get_switch_option_name(): string {
		return WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$switch_setting_string;
	}
}
