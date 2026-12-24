<?php
/**
 * Cooling-off notices sent by hand from the Edit Subscription screen: Send new and Resend.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Compliance;

use Automattic\WooCommerce_Subscriptions\Internal\Concurrency\Subscription_Lock;
use DateTimeImmutable;
use WC_Order;
use WC_Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the "Send new cooling-off notice" and "Resend cooling-off notice" order actions, and sends them.
 *
 * Both act on the subscription's latest renewal that started a cooling-off period:
 *
 * - Send new sends a late notice ({@see Cooling_Off_Notices::TYPE_LATE}), with a window running from the day
 *   it is sent. It is offered when no on-time notice is on record for that renewal, from the day after the
 *   renewal's due date until the policy's late-notice limit after the original window would have closed.
 * - Resend sends a copy of the last notice sent for that renewal, with the same type and dates. It is
 *   offered while that notice's window is open.
 *
 * Neither is offered unless notices can go out for the policy (the setting and the email are both on),
 * the policy covers the subscription and the subscription hasn't ended, nor while an on-time notice for
 * any of its renewals is still queued or being sent. The handlers check the same state again before sending, under a
 * per-subscription lock, and refuse when the state has changed since the page was loaded (for example,
 * another admin sent a notice), so two clicks can't send twice. Every notice is sent, recorded and noted
 * by Cooling_Off_Notices::send_notice(), as the on-time notice is.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Cooling_Off_Manual_Notices {

	/**
	 * Order action that sends a late notice.
	 */
	public const ACTION_SEND_NEW = 'woocommerce_subscriptions_send_new_cooling_off_notice';

	/**
	 * Order action that resends the last notice.
	 */
	public const ACTION_RESEND = 'woocommerce_subscriptions_resend_cooling_off_notice';

	/**
	 * Hidden form field holding the state the order actions were offered for.
	 */
	public const STATE_FIELD = 'woocommerce_subscriptions_cooling_off_notice_state';

	/**
	 * Capability needed to see and use the actions, as for the other subscription order actions' screens.
	 */
	public const CAPABILITY = 'edit_shop_orders';

	/**
	 * Results of perform().
	 */
	public const RESULT_SENT        = 'sent';
	public const RESULT_FAILED      = 'failed';
	public const RESULT_UNAVAILABLE = 'unavailable';
	public const RESULT_STALE       = 'stale';
	public const RESULT_LOCKED      = 'locked';

	/**
	 * Prefix of the option holding a subscription's lock while a notice is sent by hand.
	 */
	private const LOCK_KEY_PREFIX = 'woocommerce_subscriptions_cooling_off_notice_lock_';

	/**
	 * How long the lock is honoured for, in seconds: longer than a slow mail server can take to send one
	 * email (PHPMailer waits up to 5 minutes), as for the early renewal lock.
	 */
	private const LOCK_TTL_SECONDS = 10 * MINUTE_IN_SECONDS;

	/**
	 * States worked out while rendering the Edit Subscription screen, keyed by subscription ID.
	 *
	 * @var array<int, array|null>
	 */
	private static $state_cache = array();

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_actions' ), 20, 2 );
		add_action( 'woocommerce_order_actions_end', array( __CLASS__, 'render_state_field' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION_SEND_NEW, array( __CLASS__, 'handle_send_new' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION_RESEND, array( __CLASS__, 'handle_resend' ) );
	}

	/**
	 * Add Send new and Resend to the subscription's order actions when they apply.
	 *
	 * @param array|mixed $actions The order actions.
	 * @param mixed       $order   The order being edited (WooCommerce 7.6+); otherwise the global $theorder.
	 *
	 * @return array|mixed
	 */
	public static function add_order_actions( $actions, $order = null ) {
		global $theorder;

		if ( ! is_array( $actions ) || ! current_user_can( self::CAPABILITY ) ) {
			return $actions;
		}

		$subscription = $order instanceof WC_Subscription ? $order : $theorder;

		if ( ! $subscription instanceof WC_Subscription ) {
			return $actions;
		}

		$state = self::get_cached_state( $subscription );

		if ( null === $state ) {
			return $actions;
		}

		if ( $state['can_send_new'] ) {
			$actions[ self::ACTION_SEND_NEW ] = esc_html__( 'Send new cooling-off notice', 'woocommerce-subscriptions' );
		}

		if ( $state['can_resend'] ) {
			$actions[ self::ACTION_RESEND ] = esc_html__( 'Resend cooling-off notice', 'woocommerce-subscriptions' );
		}

		return $actions;
	}

	/**
	 * Output the state the actions were offered for, so a send can be refused when it has changed since.
	 *
	 * @param int|mixed $order_id The ID of the order being edited.
	 */
	public static function render_state_field( $order_id ): void {
		if ( ! is_numeric( $order_id ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$subscription = wcs_get_subscription( absint( $order_id ) );

		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		$state = self::get_cached_state( $subscription );

		if ( null !== $state ) {
			printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( self::STATE_FIELD ), esc_attr( $state['token'] ) );
		}
	}

	/**
	 * Handle the Send new order action.
	 *
	 * @param WC_Order|mixed $order The subscription.
	 */
	public static function handle_send_new( $order ): void {
		self::handle( $order, self::ACTION_SEND_NEW );
	}

	/**
	 * Handle the Resend order action.
	 *
	 * @param WC_Order|mixed $order The subscription.
	 */
	public static function handle_resend( $order ): void {
		self::handle( $order, self::ACTION_RESEND );
	}

	/**
	 * Run an order action for the current user and tell them when nothing was sent.
	 *
	 * @param WC_Order|mixed $order  The subscription.
	 * @param string         $action The order action.
	 */
	private static function handle( $order, string $action ): void {
		if ( ! $order instanceof WC_Subscription || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// WooCommerce checks the edit screen's nonce before it runs order actions.
		$token = isset( $_POST[ self::STATE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::STATE_FIELD ] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$result = self::perform( $order, $action, $token );

		switch ( $result ) {
			case self::RESULT_FAILED:
				$message = __( 'The cooling-off notice could not be sent. The subscription’s notes have the details.', 'woocommerce-subscriptions' );
				break;
			case self::RESULT_STALE:
				$message = __( 'The cooling-off notice was not sent, because a notice was sent or a renewal was added after the page was loaded. Check the subscription’s notes before trying again.', 'woocommerce-subscriptions' );
				break;
			case self::RESULT_LOCKED:
				$message = __( 'The cooling-off notice was not sent, because another notice is being sent for this subscription. Check the subscription’s notes before trying again.', 'woocommerce-subscriptions' );
				break;
			case self::RESULT_UNAVAILABLE:
				$message = __( 'The cooling-off notice was not sent, because that action is no longer available for this subscription.', 'woocommerce-subscriptions' );
				break;
			default:
				$message = '';
		}

		if ( '' !== $message && function_exists( 'wcs_add_admin_notice' ) ) {
			wcs_add_admin_notice( $message, 'error' );
		}
	}

	/**
	 * Send a late notice or resend the last notice for a subscription, when that action applies now.
	 *
	 * The state is worked out again, from the database, while holding the subscription's lock.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param string          $action       self::ACTION_SEND_NEW or self::ACTION_RESEND.
	 * @param string|null     $token        The state the action was offered for, when the request has it.
	 *
	 * @return string One of the self::RESULT_* values.
	 */
	public static function perform( WC_Subscription $subscription, string $action, ?string $token = null ): string {
		if ( ! in_array( $action, array( self::ACTION_SEND_NEW, self::ACTION_RESEND ), true ) ) {
			return self::RESULT_UNAVAILABLE;
		}

		$lock = new Subscription_Lock( self::LOCK_KEY_PREFIX, self::LOCK_TTL_SECONDS, 'woocommerce-subscriptions-cooling-off-notices' );

		if ( ! $lock->acquire( $subscription->get_id() ) ) {
			return self::RESULT_LOCKED;
		}

		// A fatal error while sending skips the finally block below. Releasing twice does nothing.
		register_shutdown_function( array( $lock, 'release' ), $subscription->get_id() );

		try {
			unset( self::$state_cache[ $subscription->get_id() ] );

			foreach ( Cooling_Off_Notices::get_policies() as $policy ) {
				$state = self::get_state( $subscription, $policy, true );

				if ( null === $state ) {
					continue;
				}

				// A notice sent since the page was loaded changes the token, and may also be why the action
				// no longer applies: say so.
				if ( null !== $token && $token !== $state['token'] ) {
					return self::RESULT_STALE;
				}

				$allowed = self::ACTION_SEND_NEW === $action ? $state['can_send_new'] : $state['can_resend'];

				if ( ! $allowed ) {
					continue;
				}

				$notice = self::ACTION_SEND_NEW === $action ? self::get_late_notice( $state, $policy ) : self::get_copy_of_last_notice( $state );
				$sent   = Cooling_Off_Notices::send_notice( $subscription, $state['renewal_order'], $policy, $notice );

				return $sent ? self::RESULT_SENT : self::RESULT_FAILED;
			}

			return self::RESULT_UNAVAILABLE;
		} finally {
			$lock->release( $subscription->get_id() );
		}
	}

	/**
	 * Work out which of the two actions apply to a subscription now, for a policy.
	 *
	 * Returns null when neither applies. Otherwise an array:
	 *
	 * - 'renewal_order' (WC_Order) The latest renewal that started a cooling-off period.
	 * - 'renewal_time'  (int)      Its due time: from its notice records, or else when its order was created.
	 * - 'renewal_date'  (string)   Its due date, Y-m-d in the policy's timezone.
	 * - 'records'       (array[])  The notices on record for it, for this subscription and policy, oldest first.
	 * - 'can_send_new'  (bool)     Whether Send new applies.
	 * - 'can_resend'    (bool)     Whether Resend applies.
	 * - 'token'         (string)   Identifies the state: the renewal order and how many notices it has on record.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param Regional_Policy $policy       The policy.
	 * @param bool            $fresh        Whether to read the notice records from the database, not from caches.
	 *
	 * @return array|null
	 */
	public static function get_state( WC_Subscription $subscription, Regional_Policy $policy, bool $fresh = false ): ?array {
		if ( ! Cooling_Off_Notices::can_send( $policy ) || ! $policy->applies_to( $subscription ) ) {
			return null;
		}

		// The notice says the subscription carries on as normal.
		if ( $subscription->has_status( wcs_get_subscription_ended_statuses() ) ) {
			return null;
		}

		// Checked before the records are read: an on-time notice whose action has finished is on record.
		if ( Cooling_Off_Notices::has_queued_notice( $subscription ) ) {
			return null;
		}

		$target = self::find_renewal( $subscription, $policy, $fresh );

		if ( null === $target ) {
			return null;
		}

		$records     = $target['records'];
		$latest      = $records ? end( $records ) : null;
		$today       = self::today( $policy );
		$has_on_time = false;

		foreach ( $records as $record ) {
			if ( Cooling_Off_Notices::TYPE_ON_TIME === $record['type'] ) {
				$has_on_time = true;
			}
		}

		$can_resend   = null !== $latest && $latest['end_date'] >= $today;
		$can_send_new = ! $has_on_time
			&& $today > $target['renewal_date']
			&& $today <= Cooling_Off_Notices::get_late_notice_limit( $target['renewal_date'], $policy );

		if ( ! $can_resend && ! $can_send_new ) {
			return null;
		}

		return array_merge(
			$target,
			array(
				'can_send_new' => $can_send_new,
				'can_resend'   => $can_resend,
				'token'        => $target['renewal_order']->get_id() . ':' . count( $records ),
			)
		);
	}

	/**
	 * Find the subscription's latest renewal that started a cooling-off period.
	 *
	 * That is the newest renewal order (leaving out early renewals) that has a notice on record for the
	 * subscription and policy, or that started a window by the policy. An ordinary coupon that can't be
	 * attributed to one subscription counts here, as the merchant decides whether to send.
	 *
	 * A renewal order with no notice is skipped:
	 *
	 * - when its date falls in the original window of a renewal with a notice on record, as it is a
	 *   duplicate for that renewal or an order an admin created by hand while the window was open;
	 * - when it was created before the subscription's latest switch, because the policy reads the
	 *   subscription's billing period as it is now.
	 *
	 * Renewals too old for either action are not looked at.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param Regional_Policy $policy       The policy.
	 * @param bool            $fresh        Whether to read the notice records from the database.
	 *
	 * @return array|null 'renewal_order', 'renewal_time', 'renewal_date' and 'records', or null.
	 */
	private static function find_renewal( WC_Subscription $subscription, Regional_Policy $policy, bool $fresh ): ?array {
		$today     = self::today( $policy );
		$timezone  = $policy->get_timezone();
		$parent_id = (int) $subscription->get_parent_id();
		// No renewal created before this day can have either action, even one processed early.
		$horizon = ( new DateTimeImmutable( $today, $timezone ) )
			->modify( sprintf( '-%d months', $policy->get_late_notice_limit_months() ) )
			->modify( sprintf( '-%d days', 3 * $policy->get_window_days() ) )
			->format( 'Y-m-d' );

		$related = array();
		$orders  = array();

		foreach ( $subscription->get_related_orders( 'all', array( 'parent', 'renewal' ) ) as $order ) {
			if ( ! $order instanceof WC_Order || $order instanceof WC_Subscription ) {
				continue;
			}

			$related[] = $order;

			if ( $order->get_id() !== $parent_id && ! wcs_order_contains_early_renewal( $order ) && self::get_day( $order, $policy ) >= $horizon ) {
				$orders[] = $order;
			}
		}

		usort(
			$orders,
			function ( WC_Order $a, WC_Order $b ) {
				$a_time = self::get_created_time( $a );
				$b_time = self::get_created_time( $b );

				return $a_time === $b_time ? $b->get_id() <=> $a->get_id() : $b_time <=> $a_time;
			}
		);

		$last_switch = 0;

		foreach ( $subscription->get_related_orders( 'all', 'switch' ) as $switch_order ) {
			if ( $switch_order instanceof WC_Order ) {
				$last_switch = max( $last_switch, self::get_created_time( $switch_order ) );
			}
		}

		$records_by_order = array();
		$noticed_windows  = array();

		foreach ( $orders as $order ) {
			if ( $fresh ) {
				$order->read_meta_data( true );
			}

			$records_by_order[ $order->get_id() ] = array();

			foreach ( Cooling_Off_Notices::get_records( $order ) as $record ) {
				if ( $policy->get_id() === $record['policy'] && $subscription->get_id() === $record['subscription_id'] ) {
					$records_by_order[ $order->get_id() ][] = $record;

					// The original window, not a late notice's, which can run into the next renewal.
					$noticed_windows[] = array(
						$record['renewal_date'],
						( new DateTimeImmutable( $record['renewal_date'], $timezone ) )->modify( sprintf( '+%d days', $policy->get_window_days() ) )->format( 'Y-m-d' ),
					);
				}
			}
		}

		foreach ( $orders as $order ) {
			$records = $records_by_order[ $order->get_id() ];

			if ( $records ) {
				$latest       = end( $records );
				$renewal_time = $latest['renewal_time'];
				$renewal_date = $latest['renewal_date'];
			} else {
				$renewal_time = self::get_created_time( $order );
				$renewal_date = self::get_day( $order, $policy );

				if ( $renewal_time <= 0 || $renewal_time < $last_switch || self::is_in_windows( $renewal_date, $noticed_windows ) ) {
					continue;
				}
			}

			// A late notice's window can run until the window length after the late-notice limit.
			$last_day = ( new DateTimeImmutable( Cooling_Off_Notices::get_late_notice_limit( $renewal_date, $policy ), $timezone ) )
				->modify( sprintf( '+%d days', $policy->get_window_days() ) )
				->format( 'Y-m-d' );

			if ( $last_day < $today ) {
				// Older renewals are older still.
				break;
			}

			if ( $records || $policy->starts_cooling_off_period( $subscription, $order, true, $related ) ) {
				return array(
					'renewal_order' => $order,
					'renewal_time'  => $renewal_time,
					'renewal_date'  => $renewal_date,
					'records'       => $records,
				);
			}
		}

		return null;
	}

	/**
	 * Whether a day falls in any of the windows, first and last days included.
	 *
	 * @param string     $day     Y-m-d.
	 * @param string[][] $windows Each a first and last day, Y-m-d.
	 *
	 * @return bool
	 */
	private static function is_in_windows( string $day, array $windows ): bool {
		foreach ( $windows as $window ) {
			if ( $day >= $window[0] && $day <= $window[1] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * When an order was created, as a UTC timestamp, or 0 when that isn't known.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return int
	 */
	private static function get_created_time( WC_Order $order ): int {
		$created = $order->get_date_created();

		return $created ? $created->getTimestamp() : 0;
	}

	/**
	 * The day an order was created, Y-m-d in the policy's timezone.
	 *
	 * @param WC_Order        $order  The order.
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return string
	 */
	private static function get_day( WC_Order $order, Regional_Policy $policy ): string {
		return $policy->get_cooling_off_dates( self::get_created_time( $order ) )['start']->format( 'Y-m-d' );
	}

	/**
	 * Get a late notice for the renewal: its window runs from today.
	 *
	 * @param array           $state  The state, from get_state().
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return array
	 */
	private static function get_late_notice( array $state, Regional_Policy $policy ): array {
		return array(
			'type'         => Cooling_Off_Notices::TYPE_LATE,
			'renewal_time' => $state['renewal_time'],
			'renewal_date' => $state['renewal_date'],
			'end_date'     => $policy->get_cooling_off_dates( Cooling_Off_Notices::now() )['end']->format( 'Y-m-d' ),
		);
	}

	/**
	 * Get a copy of the last notice sent for the renewal, with the same type and dates.
	 *
	 * @param array $state The state, from get_state().
	 *
	 * @return array
	 */
	private static function get_copy_of_last_notice( array $state ): array {
		$latest = end( $state['records'] );

		return array(
			'type'         => $latest['type'],
			'renewal_time' => $latest['renewal_time'],
			'renewal_date' => $latest['renewal_date'],
			'end_date'     => $latest['end_date'],
			'trial_ended'  => $latest['trial_ended'],
			'resent'       => true,
		);
	}

	/**
	 * Get the state for the Edit Subscription screen, working it out once per request.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 *
	 * @return array|null
	 */
	private static function get_cached_state( WC_Subscription $subscription ): ?array {
		$id = $subscription->get_id();

		if ( ! array_key_exists( $id, self::$state_cache ) ) {
			self::$state_cache[ $id ] = null;

			foreach ( Cooling_Off_Notices::get_policies() as $policy ) {
				$state = self::get_state( $subscription, $policy );

				if ( null !== $state ) {
					self::$state_cache[ $id ] = $state;
					break;
				}
			}
		}

		return self::$state_cache[ $id ];
	}

	/**
	 * Forget the states worked out for the Edit Subscription screen.
	 */
	public static function reset_cache(): void {
		self::$state_cache = array();
	}

	/**
	 * Today's date in the policy's timezone.
	 *
	 * @param Regional_Policy $policy The policy.
	 *
	 * @return string Y-m-d.
	 */
	private static function today( Regional_Policy $policy ): string {
		return ( new DateTimeImmutable( '@' . Cooling_Off_Notices::now() ) )->setTimezone( $policy->get_timezone() )->format( 'Y-m-d' );
	}
}
