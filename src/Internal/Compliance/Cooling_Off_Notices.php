<?php
/**
 * Cooling-off notices: the setting, when a notice is sent, and the record of notices sent.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Compliance;

use ActionScheduler_Action;
use Automattic\WooCommerce_Subscriptions\Internal\Admin\Settings\Classic_Renderer;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WC_Order;
use WC_Subscription;
use WC_Subscriptions_Admin;
use WCS_Email_Customer_Notification_Cooling_Off;
use WCS_Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a subscriber a cooling-off notice on the due date of a renewal that starts a cooling-off period.
 *
 * Which subscriptions and renewals get a notice is decided by the regional policy
 * ({@see Regional_Policy::starts_cooling_off_period()}). The store turns notices on per policy, and the
 * notice's email has its own switch; both must be on.
 *
 * When the scheduled renewal creates the renewal order for a due date, a one-off scheduled action is
 * queued for that renewal. It runs in its own request after the payment has been attempted, so the
 * notice can say whether the renewal was paid, and a payment gateway that throws can't lose it. Its
 * hook name and arguments are stored in the queue and must not change:
 *
 *     woocommerce_subscriptions_send_cooling_off_notice(
 *         int    $subscription_id,
 *         int    $renewal_order_id,
 *         int    $renewal_time,     // The renewal's due time, a UTC timestamp. The window starts that day.
 *         string $policy            // The regional policy ID, such as 'uk'.
 *     )
 *
 * Each notice sent is recorded on the renewal order (see self::RECORD_META_KEY and get_records()), and
 * a note on the subscription gives the address and the window's last day. A renewal that runs after
 * its due date (a stalled queue, a site that was down) gets a late notice instead, with its window
 * from the day it is sent, as when the merchant uses Send new. Past the late-notice limit, nothing is
 * sent and a note says so.
 *
 * A merchant can also send a late notice, or resend the last notice, by hand from the subscription's
 * order actions ({@see Cooling_Off_Manual_Notices}). Those go through send_notice() too.
 *
 * Renewals processed outside the scheduled renewal, such as Health Check's "Process renewal now" for
 * a past-due subscription, queue no notice. Gateways that schedule their own payments (such as PayPal
 * Standard) have no renewal order when the scheduled renewal runs, so they get no on-time notice either.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Cooling_Off_Notices {

	/**
	 * The scheduled action that sends the on-time notice for one renewal.
	 */
	public const SCHEDULED_HOOK = 'woocommerce_subscriptions_send_cooling_off_notice';

	/**
	 * Action Scheduler group for the notices. Not 'wcs_customer_notifications', whose actions are all
	 * unscheduled when reminders are turned off: the notices don't depend on reminders.
	 */
	public const ACTION_GROUP = 'woocommerce_subscriptions_cooling_off_notices';

	/**
	 * Renewal order meta holding the notices sent for that renewal: a list of records.
	 */
	public const RECORD_META_KEY = '_woocommerce_subscriptions_cooling_off_notices';

	/**
	 * Settings section holding the per-policy settings.
	 */
	public const SETTINGS_SECTION_ID = 'woocommerce_subscriptions_cooling_off_notices';

	/**
	 * A notice sent on the renewal's due date.
	 */
	public const TYPE_ON_TIME = 'on_time';

	/**
	 * A late notice, sent after the renewal's due date, with a new window from the day it is sent: by hand,
	 * or when the renewal ran late.
	 */
	public const TYPE_LATE = 'late';

	/**
	 * The email's key in WooCommerce's list of emails.
	 */
	public const EMAIL_KEY = 'WCS_Email_Customer_Notification_Cooling_Off';

	/**
	 * Seconds after the renewal's due time (or after the renewal runs, when it runs late) that its
	 * notice is sent, so the payment attempt has usually finished and the notice says whether it was paid.
	 */
	private const SEND_DELAY = 120;

	/**
	 * Seconds after the renewal's due time within which a notice still counts as sent on time, though
	 * the policy's calendar day has changed: the send delay, or a short queue, can carry a renewal due
	 * just before midnight into the next day.
	 */
	private const ON_TIME_GRACE = 3600;

	/**
	 * The current time, when tests fix it; otherwise null, for time().
	 *
	 * @var int|null
	 */
	private static $now = null;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'maybe_schedule_on_time_notice' ), 100, 2 );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'anonymize_records' ) );
		add_action( self::SCHEDULED_HOOK, array( __CLASS__, 'send_on_time_notice' ), 10, 4 );
		add_filter( 'woocommerce_subscription_settings', array( __CLASS__, 'add_settings' ), 25 );
	}

	/**
	 * Get the regional policies notices can be sent for, keyed by ID.
	 *
	 * @return Regional_Policy[]
	 */
	public static function get_policies(): array {
		$uk = Regional_Policy::uk();

		return array( $uk->get_id() => $uk );
	}

	/**
	 * Get a regional policy by ID.
	 *
	 * @param string $policy_id The policy ID.
	 *
	 * @return Regional_Policy|null
	 */
	public static function get_policy( string $policy_id ): ?Regional_Policy {
		$policies = self::get_policies();

		return $policies[ $policy_id ] ?? null;
	}

	/**
	 * Get the option that turns notices on for a policy, such as 'woocommerce_subscriptions_cooling_off_notices_uk'.
	 *
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return string
	 */
	public static function get_setting_id( Regional_Policy $policy ): string {
		return WC_Subscriptions_Admin::$option_prefix . '_cooling_off_notices_' . $policy->get_id();
	}

	/**
	 * Whether the store has turned notices on for a policy. Off by default.
	 *
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return bool
	 */
	public static function is_enabled( Regional_Policy $policy ): bool {
		return 'yes' === get_option( self::get_setting_id( $policy ), 'no' );
	}

	/**
	 * Get the notice's email.
	 *
	 * @return WCS_Email_Customer_Notification_Cooling_Off|null
	 */
	public static function get_email(): ?WCS_Email_Customer_Notification_Cooling_Off {
		if ( ! function_exists( 'WC' ) || ! WC() ) {
			return null;
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ self::EMAIL_KEY ] ?? null;

		return $email instanceof WCS_Email_Customer_Notification_Cooling_Off ? $email : null;
	}

	/**
	 * Whether notices for a policy can go out now: the store setting and the email's own switch are
	 * both on, and the site is not a staging copy. Unlike the reminders, the environment type is not
	 * checked: the notice follows the renewal, and a site that charges renewals sends the notice too.
	 * (On a staging copy renewals are manual, so none start a window anyway.)
	 *
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return bool
	 */
	public static function can_send( Regional_Policy $policy ): bool {
		if ( ! self::is_enabled( $policy ) ) {
			return false;
		}

		$email = self::get_email();

		if ( null === $email || ! $email->is_enabled() ) {
			return false;
		}

		return ! WCS_Staging::is_duplicate_site();
	}

	/**
	 * Queue the on-time notice when the scheduled renewal creates a renewal order that starts a
	 * cooling-off period.
	 *
	 * Only the scheduled renewal ('woocommerce_scheduled_subscription_payment') creates the renewal
	 * order for a due date. Early renewals, manual payments and renewal orders an admin creates by hand
	 * don't start a window here. The due time is read now, before the payment moves the subscription's
	 * next payment date. When an admin processes a renewal before its due date, the notice is queued for
	 * the due date, so it is sent on, and dated on, that day.
	 *
	 * @param WC_Order|mixed        $renewal_order The renewal order. Returned unchanged.
	 * @param WC_Subscription|mixed $subscription  The subscription it renews.
	 *
	 * @return WC_Order|mixed
	 */
	public static function maybe_schedule_on_time_notice( $renewal_order, $subscription ) {
		if ( ! doing_action( 'woocommerce_scheduled_subscription_payment' ) ) {
			return $renewal_order;
		}

		if ( ! $renewal_order instanceof WC_Order || $renewal_order instanceof WC_Subscription || ! $subscription instanceof WC_Subscription ) {
			return $renewal_order;
		}

		// Never let a notice break the renewal itself.
		try {
			foreach ( self::get_policies() as $policy ) {
				if ( self::is_enabled( $policy ) && $policy->starts_cooling_off_period( $subscription, $renewal_order ) ) {
					self::schedule_on_time_notice( $subscription, $renewal_order, $policy );
				}
			}
		} catch ( Throwable $e ) {
			self::log( sprintf( 'Could not queue the cooling-off notice for subscription #%d: %s', $subscription->get_id(), $e->getMessage() ) );
		}

		return $renewal_order;
	}

	/**
	 * Queue the on-time notice for a renewal: two minutes after its due time, or two minutes from now
	 * when that time has passed.
	 *
	 * @param WC_Subscription $subscription  The subscription.
	 * @param WC_Order        $renewal_order The renewal order.
	 * @param Regional_Policy $policy        The policy.
	 */
	private static function schedule_on_time_notice( WC_Subscription $subscription, WC_Order $renewal_order, Regional_Policy $policy ): void {
		$renewal_time = (int) $subscription->get_time( 'next_payment' );
		$now          = self::now();

		if ( $renewal_time <= 0 ) {
			$renewal_time = $now;
		}

		$args = array(
			'subscription_id'  => $subscription->get_id(),
			'renewal_order_id' => $renewal_order->get_id(),
			'renewal_time'     => $renewal_time,
			'policy'           => $policy->get_id(),
		);

		if ( as_has_scheduled_action( self::SCHEDULED_HOOK, $args, self::ACTION_GROUP ) ) {
			return;
		}

		$action_id = as_schedule_single_action( max( $renewal_time, $now ) + self::SEND_DELAY, self::SCHEDULED_HOOK, $args, self::ACTION_GROUP );

		if ( ! $action_id ) {
			self::log( sprintf( 'Could not queue the cooling-off notice for subscription #%d, renewal order #%d.', $subscription->get_id(), $renewal_order->get_id() ) );
		}
	}

	/**
	 * Whether an on-time notice for any of a subscription's renewal orders is queued or being sent.
	 *
	 * Action Scheduler marks an action in progress before it runs, and send_on_time_notice() records the
	 * notice before the action is marked complete. So once this returns false, a notice its action sent
	 * is on record.
	 *
	 * @since 9.6.0
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	public static function has_queued_notice( WC_Subscription $subscription ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$per_page = 50;
		$offset   = 0;

		do {
			$actions = (array) as_get_scheduled_actions(
				array(
					'hook'     => self::SCHEDULED_HOOK,
					'group'    => self::ACTION_GROUP,
					'status'   => array( 'pending', 'in-progress' ),
					// Narrows the query, wherever the key is in the arguments; they are checked below.
					'search'   => '"subscription_id":' . $subscription->get_id(),
					// A stable order for paging: scheduled times can tie.
					'orderby'  => 'action_id',
					'order'    => 'ASC',
					'per_page' => $per_page,
					'offset'   => $offset,
				),
				OBJECT
			);

			foreach ( $actions as $action ) {
				$args = $action instanceof ActionScheduler_Action ? $action->get_args() : array();

				if ( is_array( $args ) && (int) ( $args['subscription_id'] ?? 0 ) === $subscription->get_id() ) {
					return true;
				}
			}

			$offset   += $per_page;
			$full_page = count( $actions ) === $per_page;
		} while ( $full_page );

		return false;
	}

	/**
	 * Send the notice for a renewal. Runs from the scheduled action.
	 *
	 * Checked again before sending: the setting and the email are still on, the policy still covers the
	 * subscription, the order is a renewal of it, and no notice was sent yet for that renewal date.
	 *
	 * On the renewal's due date (in the policy's timezone), or within an hour of its due time, the notice
	 * is an on-time notice. Later, as when the renewal ran late, it is a late notice with its window from
	 * today: an on-time notice would give the subscriber only what was left of the original window, and
	 * on record it would stop the merchant sending a late notice. Past the late-notice limit, nothing is
	 * sent and a note on the subscription says so.
	 *
	 * @param int|mixed    $subscription_id  The subscription ID.
	 * @param int|mixed    $renewal_order_id The renewal order ID.
	 * @param int|mixed    $renewal_time     The renewal's due time, a UTC timestamp.
	 * @param string|mixed $policy_id        The regional policy ID.
	 */
	public static function send_on_time_notice( $subscription_id, $renewal_order_id, $renewal_time, $policy_id ): void {
		$policy       = is_string( $policy_id ) ? self::get_policy( $policy_id ) : null;
		$renewal_time = is_numeric( $renewal_time ) ? (int) $renewal_time : 0;

		if ( null === $policy || $renewal_time <= 0 || ! self::can_send( $policy ) ) {
			return;
		}

		$subscription  = wcs_get_subscription( absint( $subscription_id ) );
		$renewal_order = wc_get_order( absint( $renewal_order_id ) );

		if ( ! $subscription instanceof WC_Subscription || ! $renewal_order instanceof WC_Order || $renewal_order instanceof WC_Subscription ) {
			return;
		}

		if ( ! array_key_exists( $subscription->get_id(), wcs_get_subscriptions_for_renewal_order( $renewal_order ) ) ) {
			return;
		}

		if ( ! $policy->applies_to( $subscription ) || self::has_notice_for_renewal( $subscription, $policy, $renewal_time ) ) {
			return;
		}

		$dates        = $policy->get_cooling_off_dates( $renewal_time );
		$renewal_date = $dates['start']->format( 'Y-m-d' );
		$now          = self::now();
		$today        = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $policy->get_timezone() )->format( 'Y-m-d' );

		if ( $today <= $renewal_date || $now <= $renewal_time + self::ON_TIME_GRACE ) {
			self::send_notice(
				$subscription,
				$renewal_order,
				$policy,
				array(
					'type'         => self::TYPE_ON_TIME,
					'renewal_time' => $renewal_time,
					'renewal_date' => $renewal_date,
					'end_date'     => $dates['end']->format( 'Y-m-d' ),
				)
			);

			return;
		}

		$end_date = $dates['end']->format( 'Y-m-d' );

		if ( $today > self::get_late_notice_limit( $renewal_date, $policy ) ) {
			self::log( sprintf( 'Cooling-off notice not sent for subscription #%d, renewal order #%d: the renewal ran more than %d months after its cooling-off period ended on %s.', $subscription->get_id(), $renewal_order->get_id(), $policy->get_late_notice_limit_months(), $end_date ) );
			$subscription->add_order_note(
				sprintf(
					/* translators: 1: number of months, 2: last day of the cooling-off period. */
					__( 'Cooling-off notice not sent: the renewal ran more than %1$d months after its cooling-off period ended on %2$s.', 'woocommerce-subscriptions' ),
					$policy->get_late_notice_limit_months(),
					self::format_date( $end_date )
				)
			);

			return;
		}

		self::send_notice(
			$subscription,
			$renewal_order,
			$policy,
			array(
				'type'         => self::TYPE_LATE,
				'renewal_time' => $renewal_time,
				'renewal_date' => $renewal_date,
				'end_date'     => $policy->get_cooling_off_dates( $now )['end']->format( 'Y-m-d' ),
			)
		);
	}

	/**
	 * Get the last day a late notice can be sent for a renewal: the late-notice limit after the day its
	 * original window would have closed.
	 *
	 * @since 9.6.0
	 *
	 * @param string          $renewal_date The renewal's due date, Y-m-d in the policy's timezone.
	 * @param Regional_Policy $policy       The policy.
	 *
	 * @return string Y-m-d.
	 */
	public static function get_late_notice_limit( string $renewal_date, Regional_Policy $policy ): string {
		return ( new DateTimeImmutable( $renewal_date, $policy->get_timezone() ) )
			->modify( sprintf( '+%d days', $policy->get_window_days() ) )
			->modify( sprintf( '+%d months', $policy->get_late_notice_limit_months() ) )
			->format( 'Y-m-d' );
	}

	/**
	 * Send a notice, then record it on the renewal order and add a note to the subscription.
	 *
	 * The notice goes to the subscription's billing email: the person who pays, also for a gifted
	 * subscription. When the send fails, or there is no valid address to send to, nothing is recorded
	 * and the note says it failed. A notice without valid fields is not sent.
	 *
	 * @param WC_Subscription $subscription  The subscription.
	 * @param WC_Order        $renewal_order The renewal order the notice is for.
	 * @param Regional_Policy $policy        The policy.
	 * @param array           $notice        The notice: 'type', 'renewal_time', 'renewal_date' and 'end_date' (Y-m-d,
	 *                                       in the policy's timezone), and 'resent' for a copy of an earlier notice.
	 *                                       See get_records() for the record's shape.
	 *
	 * @return bool Whether the email was sent.
	 */
	public static function send_notice( WC_Subscription $subscription, WC_Order $renewal_order, Regional_Policy $policy, array $notice ): bool {
		$email = self::get_email();

		if ( null === $email ) {
			return false;
		}

		$notice = array_merge(
			$notice,
			array(
				'policy'          => $policy->get_id(),
				'subscription_id' => $subscription->get_id(),
				// A copy keeps the first notice's answer: switching plan clears the trial end date.
				'trial_ended'     => $notice['trial_ended'] ?? Regional_Policy::is_first_renewal_after_trial( $subscription, $renewal_order ),
				'recipient'       => (string) $subscription->get_billing_email(),
				'sent_at'         => 0,
			)
		);

		$record = self::sanitize_record( $notice );

		if ( null === $record || $record['renewal_time'] <= 0 ) {
			self::log( sprintf( 'Cooling-off notice not sent for subscription #%d: the notice is missing a type, renewal time or dates.', $subscription->get_id() ) );

			return false;
		}

		$notice = $record;

		if ( ! is_email( $notice['recipient'] ) ) {
			self::log( sprintf( 'Cooling-off notice not sent for subscription #%d: no valid billing email address.', $subscription->get_id() ) );
			$subscription->add_order_note(
				'' === $notice['recipient']
					? sprintf(
						/* translators: %s: email title. */
						__( 'Attempt to send %s failed: the subscription has no billing email address.', 'woocommerce-subscriptions' ),
						$email->get_title()
					)
					: self::get_failed_note( $email->get_title(), $notice['recipient'] )
			);

			return false;
		}

		try {
			$sent = $email->trigger( $subscription, $renewal_order, $notice );
		} catch ( Throwable $e ) {
			$sent = false;
			self::log( sprintf( 'Could not send the cooling-off notice for subscription #%d: %s', $subscription->get_id(), $e->getMessage() ) );
		}

		if ( ! $sent ) {
			self::log( sprintf( 'Could not send the cooling-off notice for subscription #%d, renewal order #%d.', $subscription->get_id(), $renewal_order->get_id() ) );
			$subscription->add_order_note( self::get_failed_note( $email->get_title(), $notice['recipient'] ) );

			return false;
		}

		$notice['sent_at'] = self::now();
		self::add_record( $renewal_order, $notice );
		$subscription->add_order_note( self::get_sent_note( $notice ) );

		return true;
	}

	/**
	 * Get the notices recorded on a renewal order, oldest first.
	 *
	 * Each record is an array:
	 *
	 * - 'policy'          (string) The regional policy ID, such as 'uk'.
	 * - 'subscription_id' (int)    The subscription the notice was about.
	 * - 'type'            (string) Which notice it was: 'on_time', for the renewal's due date with the window
	 *                              starting that day, or 'late', sent by hand with a window from the day it was sent.
	 * - 'renewal_time'    (int)    The renewal's due time, a UTC timestamp.
	 * - 'renewal_date'    (string) The renewal date the notice gave, Y-m-d in the policy's timezone.
	 * - 'end_date'        (string) The window's last day the notice gave, Y-m-d in the policy's timezone.
	 * - 'sent_at'         (int)    When it was sent, a UTC timestamp.
	 * - 'recipient'       (string) The address it was sent to.
	 * - 'resent'          (bool)   Whether it was a copy of an earlier notice for the renewal, resent by hand,
	 *                              with the same type and dates. Missing in older records, which means false.
	 * - 'trial_ended'     (bool)   Whether the renewal was the payment taken when a free trial ended, which the
	 *                              notice words differently. Missing in older records, which means false.
	 *
	 * Entries that don't have this shape are left out.
	 *
	 * @param WC_Order $renewal_order The renewal order.
	 *
	 * @return array[]
	 */
	public static function get_records( WC_Order $renewal_order ): array {
		$stored  = $renewal_order->get_meta( self::RECORD_META_KEY );
		$records = array();

		if ( ! is_array( $stored ) ) {
			return $records;
		}

		foreach ( $stored as $record ) {
			$record = self::sanitize_record( $record );

			if ( null !== $record ) {
				$records[] = $record;
			}
		}

		return $records;
	}

	/**
	 * Add a record of a notice sent to a renewal order, and save it.
	 *
	 * @param WC_Order $renewal_order The renewal order.
	 * @param array    $notice        The notice. See get_records().
	 */
	private static function add_record( WC_Order $renewal_order, array $notice ): void {
		$record = self::sanitize_record( $notice );

		if ( null === $record ) {
			return;
		}

		$records   = self::get_records( $renewal_order );
		$records[] = $record;

		$renewal_order->update_meta_data( self::RECORD_META_KEY, $records );
		$renewal_order->save();
	}

	/**
	 * Keep only the fields of a record, with their types, or reject it.
	 *
	 * @param mixed $record A stored record.
	 *
	 * @return array|null
	 */
	private static function sanitize_record( $record ): ?array {
		if ( ! is_array( $record ) ) {
			return null;
		}

		foreach ( array( 'policy', 'type', 'renewal_date', 'end_date', 'recipient' ) as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_string( $record[ $key ] ) ) {
				return null;
			}
		}

		if ( '' === $record['policy'] || '' === $record['type'] ) {
			return null;
		}

		foreach ( array( 'subscription_id', 'renewal_time', 'sent_at' ) as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_numeric( $record[ $key ] ) ) {
				return null;
			}
		}

		if ( ! self::is_date( $record['renewal_date'] ) || ! self::is_date( $record['end_date'] ) ) {
			return null;
		}

		return array(
			'policy'          => $record['policy'],
			'subscription_id' => (int) $record['subscription_id'],
			'type'            => $record['type'],
			'renewal_time'    => (int) $record['renewal_time'],
			'renewal_date'    => $record['renewal_date'],
			'end_date'        => $record['end_date'],
			'sent_at'         => (int) $record['sent_at'],
			'recipient'       => $record['recipient'],
			'resent'          => ! empty( $record['resent'] ),
			'trial_ended'     => ! empty( $record['trial_ended'] ),
		);
	}

	/**
	 * Whether a notice was already sent for a renewal of the subscription, on any of its renewal orders.
	 *
	 * The scheduled renewal can run twice for one due date; this keeps it to one notice.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param Regional_Policy $policy       The policy.
	 * @param int             $renewal_time The renewal's due time.
	 *
	 * @return bool
	 */
	private static function has_notice_for_renewal( WC_Subscription $subscription, Regional_Policy $policy, int $renewal_time ): bool {
		foreach ( $subscription->get_related_orders( 'all', 'renewal' ) as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			foreach ( self::get_records( $order ) as $record ) {
				if ( $policy->get_id() === $record['policy'] && $renewal_time === $record['renewal_time'] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get the subscription note for a notice that could not be sent.
	 *
	 * @param string $title     The email's title.
	 * @param string $recipient The address.
	 *
	 * @return string
	 */
	private static function get_failed_note( string $title, string $recipient ): string {
		return sprintf(
			/* translators: 1: email title, 2: customer's email address. */
			__( 'Attempt to send %1$s to %2$s failed.', 'woocommerce-subscriptions' ),
			$title,
			$recipient
		);
	}

	/**
	 * Anonymize the address in an order's notice records when WooCommerce erases its personal data.
	 * The rest of each record is kept, as a record that the notice was sent. WooCommerce saves the
	 * order afterwards.
	 *
	 * @param WC_Order|mixed $order The order being anonymized.
	 */
	public static function anonymize_records( $order ): void {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Subscription ) {
			return;
		}

		$records = self::get_records( $order );

		if ( empty( $records ) ) {
			return;
		}

		foreach ( $records as $index => $record ) {
			$records[ $index ]['recipient'] = (string) wp_privacy_anonymize_data( 'email', $record['recipient'] );
		}

		$order->update_meta_data( self::RECORD_META_KEY, $records );
	}

	/**
	 * Get the subscription note for a notice sent.
	 *
	 * @param array $notice The notice record.
	 *
	 * @return string
	 */
	private static function get_sent_note( array $notice ): string {
		if ( ! empty( $notice['resent'] ) ) {
			/* translators: 1: email address, 2: renewal date, 3: last day of the cooling-off period. */
			$note = __( 'Cooling-off notice resent to %1$s for the renewal on %2$s. The cooling-off period still ends %3$s.', 'woocommerce-subscriptions' );
		} elseif ( self::TYPE_LATE === $notice['type'] ) {
			/* translators: 1: email address, 2: renewal date, 3: last day of the cooling-off period. */
			$note = __( 'New cooling-off notice sent to %1$s for the renewal on %2$s. The cooling-off period now ends %3$s.', 'woocommerce-subscriptions' );
		} else {
			/* translators: 1: email address, 2: renewal date, 3: last day of the cooling-off period. */
			$note = __( 'Cooling-off notice sent to %1$s for the renewal on %2$s. The cooling-off period ends %3$s.', 'woocommerce-subscriptions' );
		}

		return sprintf(
			$note,
			$notice['recipient'],
			self::format_date( $notice['renewal_date'] ),
			self::format_date( $notice['end_date'] )
		);
	}

	/**
	 * Format a calendar date (Y-m-d) in the store's date format, without moving it to another timezone.
	 *
	 * @param string $date The date, Y-m-d.
	 *
	 * @return string
	 */
	public static function format_date( string $date ): string {
		if ( ! self::is_date( $date ) ) {
			return '';
		}

		$utc = new DateTimeZone( 'UTC' );

		return (string) wp_date( wc_date_format(), ( new DateTimeImmutable( $date . ' 12:00:00', $utc ) )->getTimestamp(), $utc );
	}

	/**
	 * Whether a string is a Y-m-d date.
	 *
	 * @param string $date The string.
	 *
	 * @return bool
	 */
	private static function is_date( string $date ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}

	/**
	 * Add the "UK cooling-off notices" section directly below Subscription notifications.
	 *
	 * The section stays visible when reminders are off: the notices don't depend on them.
	 *
	 * @param array|mixed $settings Subscriptions settings.
	 *
	 * @return array|mixed
	 */
	public static function add_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$policy  = Regional_Policy::uk();
		$section = array(
			array(
				'name' => __( 'UK cooling-off notices', 'woocommerce-subscriptions' ),
				'type' => 'title',
				'id'   => self::SETTINGS_SECTION_ID,
				'desc' => __( 'Notifies UK subscribers they have 14 days to cancel for a refund after a yearly renewal, or when a free trial or discount ends. Applies to subscriptions with a UK billing address started on or after January 1, 2027.', 'woocommerce-subscriptions' ),
			),
			array(
				'name'     => __( 'Send UK cooling-off notices', 'woocommerce-subscriptions' ),
				'desc'     => __( 'Send UK cooling-off notices', 'woocommerce-subscriptions' ),
				'id'       => self::get_setting_id( $policy ),
				'desc_tip' => sprintf(
					/* translators: %s: a link to the cooling-off notice's email settings. */
					__( 'To customize the notice, go to %s.', 'woocommerce-subscriptions' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=' . strtolower( self::EMAIL_KEY ) ) ) . '">' . __( 'Email settings', 'woocommerce-subscriptions' ) . '</a>'
				),
				'type'     => 'checkbox',
				'class'    => Classic_Renderer::CLASS_HIDE_CHECKBOX_TITLE,
				'default'  => 'no',
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => self::SETTINGS_SECTION_ID,
			),
		);

		if ( ! WC_Subscriptions_Admin::insert_setting_after( $settings, WC_Subscriptions_Admin::$option_prefix . '_customer_notifications', $section, 'multiple_settings', 'sectionend' ) ) {
			$settings = array_merge( $settings, $section );
		}

		return $settings;
	}

	/**
	 * The current time, a UTC timestamp. Tests can fix it.
	 *
	 * @return int
	 */
	public static function now(): int {
		return null === self::$now ? time() : self::$now;
	}

	/**
	 * Log an error.
	 *
	 * @param string $message The message, in English.
	 */
	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'woocommerce-subscriptions-cooling-off-notices' ) );
		}
	}
}
