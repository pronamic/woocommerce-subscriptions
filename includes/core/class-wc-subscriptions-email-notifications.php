<?php

use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Billing_Frequency;
use Automattic\WooCommerce_Subscriptions\Internal\Notifications\Reminder_Lead_Times;
use Automattic\WooCommerce_Subscriptions\Internal\Notifications\Reminder_Records;
use Automattic\WooCommerce_Subscriptions\Internal\Notifications\Reminder_Timing_Settings;

/**
 * Subscriptions Email Notifications Class
 *
 *
 * @package    WooCommerce Subscriptions
 * @subpackage WC_Subscriptions_Email
 * @category   Class
 */
class WC_Subscriptions_Email_Notifications {

	/**
	 * @var string Offset setting option identifier.
	 */
	public static $offset_setting_string = '_customer_notifications_offset';

	/**
	 * @var string Enabled/disabled setting option identifier.
	 */
	public static $switch_setting_string = '_customer_notifications_enabled';

	/**
	 * Whether the reminder being sent was asked for from the Edit subscription screen.
	 *
	 * @var bool
	 */
	private static $sending_on_request = false;

	/**
	 * Whether the "updating notifications" notice was shown in this request.
	 *
	 * One settings save can change several notification options, each of which reschedules notifications.
	 *
	 * @var bool
	 */
	protected static $settings_update_notice_displayed = false;

	/**
	 * List of subscription notification email classes.
	 *
	 * @var array
	 */
	public static $email_classes = [
		'WCS_Email_Customer_Notification_Manual_Trial_Expiration' => true,
		'WCS_Email_Customer_Notification_Auto_Trial_Expiration' => true,
		'WCS_Email_Customer_Notification_Manual_Renewal' => true,
		'WCS_Email_Customer_Notification_Auto_Renewal'   => true,
		'WCS_Email_Customer_Notification_Subscription_Expiration' => true,
		'WCS_Email_Customer_Notification_Cooling_Off'    => true,
	];

	/**
	 * Init.
	 */
	public static function init() {

		add_action( 'woocommerce_email_classes', [ __CLASS__, 'add_emails' ], 10, 1 );

		add_action( 'woocommerce_init', [ __CLASS__, 'hook_notification_emails' ] );

		// Add notification actions to the admin edit subscriptions page.
		add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_notification_actions' ], 10, 1 );

		// Trigger actions from Edit order screen.
		add_action( 'woocommerce_order_action_wcs_customer_notification_free_trial_expiration', [ __CLASS__, 'forward_action' ], 10, 1 );
		add_action( 'woocommerce_order_action_wcs_customer_notification_subscription_expiration', [ __CLASS__, 'forward_action' ], 10, 1 );
		add_action( 'woocommerce_order_action_wcs_customer_notification_renewal', [ __CLASS__, 'forward_action' ], 10, 1 );

		// Add settings UI.
		add_filter( 'woocommerce_subscription_settings', [ __CLASS__, 'add_settings' ], 20 );
		Reminder_Timing_Settings::init();

		// Seed the per-group lead times before the hooks below are added, so seeding reschedules nothing.
		Reminder_Lead_Times::maybe_seed();

		// After seeding, so reminders due before this release count as sent with the lead times they were scheduled with.
		Reminder_Records::init();

		// Bump settings update time whenever related options change.
		add_action( 'update_option_' . WC_Subscriptions_Admin::$option_prefix . self::$offset_setting_string, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );
		add_action( 'update_option_' . WC_Subscriptions_Admin::$option_prefix . self::$switch_setting_string, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );
		add_action( 'add_option_' . WC_Subscriptions_Admin::$option_prefix . self::$offset_setting_string, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );
		add_action( 'add_option_' . WC_Subscriptions_Admin::$option_prefix . self::$switch_setting_string, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );

		foreach ( Reminder_Lead_Times::get_added_option_names() as $option_name ) {
			add_action( 'update_option_' . $option_name, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );
			add_action( 'add_option_' . $option_name, [ __CLASS__, 'set_notification_settings_update_time' ], 10 );
		}

		// Keep each group's second reminder closer to the renewal than its first, whichever of them a save changes.
		foreach ( Reminder_Lead_Times::get_additional_reminder_groups() as $group ) {
			$pair_options = [
				Reminder_Lead_Times::get_lead_time_option_name( $group ),
				Reminder_Lead_Times::get_additional_reminder_option_name( $group ),
				Reminder_Lead_Times::get_additional_lead_time_option_name( $group ),
			];

			foreach ( $pair_options as $pair_option ) {
				add_filter( 'woocommerce_admin_settings_sanitize_option_' . $pair_option, [ Reminder_Lead_Times::class, 'sanitize_reminder_pair_option' ], 10, 2 );
			}
		}
	}

	/**
	 * Map and forward Edit order screen action to the correct reminder.
	 *
	 * @param $order
	 *
	 * @return void
	 */
	public static function forward_action( $order ) {
		$trigger_action = '';
		$current_action = current_action();
		switch ( $current_action ) {
			case 'woocommerce_order_action_wcs_customer_notification_free_trial_expiration':
				$trigger_action = 'woocommerce_scheduled_subscription_customer_notification_trial_expiration';
				break;
			case 'woocommerce_order_action_wcs_customer_notification_subscription_expiration':
				$trigger_action = 'woocommerce_scheduled_subscription_customer_notification_expiration';
				break;
			case 'woocommerce_order_action_wcs_customer_notification_renewal':
				$trigger_action = 'woocommerce_scheduled_subscription_customer_notification_renewal';
				break;
		}

		if ( $trigger_action ) {
			// The merchant asked for this one: send it even if the subscription had it already.
			self::$sending_on_request = true;

			try {
				do_action( $trigger_action, $order->get_id() );
			} finally {
				self::$sending_on_request = false;
			}
		}
	}

	/**
	 * Sets the update time when any of the settings that affect notifications change and triggers update of subscriptions.
	 *
	 * When time offset or global on/off switch change values, this method gets triggered and it:
	 * 1. Updates the wcs_notification_settings_update_time option so that the code knows which subscriptions to update
	 * 2. Triggers rescheduling/unscheduling of existing notifications.
	 * 3. Adds a notice with info about the actions that got triggered to the store manager.
	 *
	 * Side note: offset gets updated in WCS_Action_Scheduler_Customer_Notifications::set_time_offset_from_option.
	 *
	 * @return void
	 */
	public static function set_notification_settings_update_time() {
		update_option( 'wcs_notification_settings_update_time', time() );

		// Shortcut to unschedule all notifications more efficiently instead of processing them subscription by subscription.
		if ( ! self::notifications_globally_enabled() ) {
			as_unschedule_all_actions( null, [], 'wcs_customer_notifications' );
		} else {
			$message = WCS_Notifications_Batch_Processor::enqueue();

			if ( ! self::$settings_update_notice_displayed ) {
				self::$settings_update_notice_displayed = true;

				$admin_notice = new WCS_Admin_Notice( 'updated' );
				$admin_notice->set_simple_content( $message );
				$admin_notice->display();
			}
		}
	}

	/**
	 * Add Subscriptions notifications' email classes.
	 */
	public static function add_emails( $email_classes ) {
		foreach ( self::$email_classes as $email_class => $_ ) {
			$email_classes[ $email_class ] = new $email_class();
		}

		return $email_classes;
	}

	/**
	 * Hook the notification emails with our custom trigger.
	 */
	public static function hook_notification_emails() {
		add_action( 'woocommerce_scheduled_subscription_customer_notification_renewal', [ __CLASS__, 'send_notification' ] );
		add_action( 'woocommerce_scheduled_subscription_customer_notification_trial_expiration', [ __CLASS__, 'send_notification' ] );
		add_action( 'woocommerce_scheduled_subscription_customer_notification_expiration', [ __CLASS__, 'send_notification' ] );
		add_action( WCS_Action_Scheduler_Customer_Notifications::ADDITIONAL_RENEWAL_REMINDER_ACTION, [ __CLASS__, 'send_notification' ] );
	}

	/**
	 * Send the notification emails.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public static function send_notification( $subscription_id ) {

		// Init email classes.
		$emails = WC()->mailer()->get_emails();

		if ( ! ( $emails['WCS_Email_Customer_Notification_Auto_Renewal'] instanceof WCS_Email_Customer_Notification_Auto_Renewal
				&& $emails['WCS_Email_Customer_Notification_Manual_Renewal'] instanceof WCS_Email_Customer_Notification_Manual_Renewal
				&& $emails['WCS_Email_Customer_Notification_Subscription_Expiration'] instanceof WCS_Email_Customer_Notification_Subscription_Expiration
				&& $emails['WCS_Email_Customer_Notification_Manual_Trial_Expiration'] instanceof WCS_Email_Customer_Notification_Manual_Trial_Expiration
				&& $emails['WCS_Email_Customer_Notification_Auto_Trial_Expiration'] instanceof WCS_Email_Customer_Notification_Auto_Trial_Expiration
			)
		) {
			return;
		}
		$notification = null;

		if ( ! self::record_reminder( $subscription_id, current_action(), self::$sending_on_request ) ) {
			return;
		}

		switch ( current_action() ) {
			case 'woocommerce_scheduled_subscription_customer_notification_renewal':
				$subscription = wcs_get_subscription( $subscription_id );

				if ( ! $subscription ) {
					break;
				}

				if ( $subscription->get_total() <= 0 ) {
					break;
				}
				if ( $subscription->is_manual() ) {
					$notification = $emails['WCS_Email_Customer_Notification_Manual_Renewal'];
				} else {
					$notification = $emails['WCS_Email_Customer_Notification_Auto_Renewal'];
				}
				break;
			case WCS_Action_Scheduler_Customer_Notifications::ADDITIONAL_RENEWAL_REMINDER_ACTION:
				$subscription = wcs_get_subscription( $subscription_id );

				// The additional reminder repeats the automatic renewal reminder. Manual renewals don't get one.
				if ( ! $subscription || $subscription->is_manual() || $subscription->get_total() <= 0 ) {
					break;
				}

				// An action can outlive the conditions it was scheduled under: a status change while a version that
				// doesn't know this hook was installed, or a billing schedule change that moved the subscription
				// to a group without the additional reminder. Send only while they still hold.
				if (
					! $subscription->has_status( 'active' )
					|| ! $subscription->get_time( 'next_payment' )
					|| ! Reminder_Lead_Times::is_additional_reminder_enabled( Billing_Frequency::get_group( $subscription ) )
				) {
					break;
				}

				$notification = $emails['WCS_Email_Customer_Notification_Auto_Renewal'];
				break;
			case 'woocommerce_scheduled_subscription_customer_notification_trial_expiration':
				$subscription = wcs_get_subscription( $subscription_id );

				if ( ! $subscription ) {
					break;
				}

				if ( $subscription->is_manual() ) {
					$notification = $emails['WCS_Email_Customer_Notification_Manual_Trial_Expiration'];
				} else {
					$notification = $emails['WCS_Email_Customer_Notification_Auto_Trial_Expiration'];
				}
				break;
			case 'woocommerce_scheduled_subscription_customer_notification_expiration':
				$notification = $emails['WCS_Email_Customer_Notification_Subscription_Expiration'];
				break;
		}

		if ( $notification && $notification->is_enabled() ) {
			$notification->trigger( $subscription_id );
		}
	}

	/**
	 * Record a reminder about to be sent, unless the subscription has had it for that date already.
	 *
	 * The reminder is recorded even if its email is turned off, so turning the email on later doesn't send the
	 * reminders whose time has passed all at once. Only the subscription's record counts here: a baseline doesn't
	 * cover an action queued before it that is only running now.
	 *
	 * @param int    $subscription_id Subscription ID.
	 * @param string $action          The reminder's action hook.
	 * @param bool   $on_request      Whether the merchant asked for it from the Edit subscription screen. It is sent
	 *                                even if the subscription had it already, and recorded unless the reminder is
	 *                                still to come on time.
	 *
	 * @return bool False when the reminder isn't to be sent, true otherwise.
	 */
	private static function record_reminder( $subscription_id, $action, $on_request ) {
		$type_and_slot = Reminder_Records::get_type_and_slot_for_action( $action );
		$subscription  = $type_and_slot ? wcs_get_subscription( $subscription_id ) : false;

		if ( ! $subscription ) {
			return true;
		}

		list( $type, $slot ) = $type_and_slot;
		$target              = $subscription->get_time( $type );

		if ( ! $target ) {
			return true;
		}

		if ( $on_request ) {
			$scheduler = WC_Subscriptions_Core_Plugin::instance()->notifications_scheduler;

			// A manual send ahead of the lead time doesn't stand in for the reminder still to go on time. Go by the
			// reminder's time rather than the queue: none is queued while the subscription is on hold. The scheduler is a
			// public property, so it can have been replaced: without it, leave the on-time reminder to go.
			if ( ! $scheduler instanceof WCS_Action_Scheduler_Customer_Notifications || ! $scheduler->has_reminder_time_passed( $subscription, $type, $slot ) ) {
				return true;
			}
		} elseif ( Reminder_Records::has_been_sent( $subscription, $type, $slot, $target, false ) ) {
			return false;
		}

		Reminder_Records::record( $subscription, $type, $slot, $target );

		return true;
	}

	/**
	 * Is the notifications feature enabled?
	 *
	 * @return bool
	 */
	public static function notifications_globally_enabled() {
		return ( 'yes' === get_option( WC_Subscriptions_Admin::$option_prefix . self::$switch_setting_string )
				&& get_option( WC_Subscriptions_Admin::$option_prefix . self::$offset_setting_string ) );
	}

	/**
	 * Should the emails be sent out?
	 *
	 * @return bool
	 */
	public static function should_send_notification() {
		$notification_enabled = true;

		if ( WCS_Staging::is_duplicate_site() ) {
			$notification_enabled = false;
		}

		$allowed_env_types = [
			'production',
		];
		if ( ! in_array( wp_get_environment_type(), $allowed_env_types, true ) ) {
			$notification_enabled = false;
		}

		// If Customer notifications are disabled in the settings by a global switch, or there is no offset set, don't send notifications.
		if ( ! self::notifications_globally_enabled() ) {
			$notification_enabled = false;
		}

		return $notification_enabled;
	}

	/**
	 * Adds actions to the admin edit subscriptions page.
	 *
	 * @param array $actions An array of available actions
	 * @return array An array of updated actions
	 */
	public static function add_notification_actions( $actions ) {
		global $theorder;

		if ( ! self::notifications_globally_enabled() ) {
			return $actions;
		}

		if ( ! wcs_is_subscription( $theorder ) ) {
			return $actions;
		}

		if ( ! $theorder->has_status( [ 'active', 'on-hold', 'pending-cancel' ] ) ) {
			return $actions;
		}

		$valid_notifications = WCS_Action_Scheduler_Customer_Notifications::get_valid_notifications( $theorder );

		if ( in_array( 'trial_end', $valid_notifications, true ) ) {
			$actions['wcs_customer_notification_free_trial_expiration'] = esc_html__( 'Send trial is ending notification', 'woocommerce-subscriptions' );
		}

		if ( in_array( 'end', $valid_notifications, true ) ) {
			$actions['wcs_customer_notification_subscription_expiration'] = esc_html__( 'Send upcoming subscription expiration notification', 'woocommerce-subscriptions' );
		}

		if ( in_array( 'next_payment', $valid_notifications, true ) && $theorder->get_total() > 0 ) {
			$actions['wcs_customer_notification_renewal'] = esc_html__( 'Send upcoming renewal notification', 'woocommerce-subscriptions' );
		}

		return $actions;
	}

	/**
	 * Adds the subscription notification setting.
	 *
	 * @param  array $settings Subscriptions settings.
	 * @return array Subscriptions settings.
	 */
	public static function add_settings( $settings ) {

		$notification_settings = [
			[
				'name' => __( 'Subscription notifications', 'woocommerce-subscriptions' ),
				'type' => 'title',
				'id'   => WC_Subscriptions_Admin::$option_prefix . '_customer_notifications',
				'desc' => sprintf(
					/* translators: %1$s: a "Learn more" documentation link. */
					__( 'Notify subscribers before their subscription renews, expires, or their free trial ends. Notice requirements depend on where your subscribers live and how often their plans renew. %1$s', 'woocommerce-subscriptions' ),
					\Automattic\WooCommerce_Subscriptions\Internal\Admin\Settings\Settings_Layout::learn_more_link( 'https://woocommerce.com/document/subscriptions/store-manager-guide/#subscription-notifications' )
				),
			],
			[
				'name'     => __( 'Enable Reminders', 'woocommerce-subscriptions' ),
				'desc'     => __( 'Send reminder emails to subscribers', 'woocommerce-subscriptions' ),
				'tip'      => '',
				'id'       => WC_Subscriptions_Admin::$option_prefix . self::$switch_setting_string,
				'desc_tip' => sprintf(
					/* translators: %1$s: a link to the WooCommerce email settings. */
					__( 'To customize individual notifications, go to %1$s.', 'woocommerce-subscriptions' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">' . __( 'Email settings', 'woocommerce-subscriptions' ) . '</a>'
				),
				'type'     => 'checkbox',
				'class'    => \Automattic\WooCommerce_Subscriptions\Internal\Admin\Settings\Classic_Renderer::CLASS_HIDE_CHECKBOX_TITLE,
				'default'  => 'no',
				'autoload' => false,
			],
		];

		// The lead time for each billing-frequency group, the additional reminders and the info banner.
		$notification_settings = array_merge( $notification_settings, Reminder_Timing_Settings::get_fields() );

		$notification_settings[] = [
			'type' => 'sectionend',
			'id'   => WC_Subscriptions_Admin::$option_prefix . '_customer_notifications',
		];

		if ( ! WC_Subscriptions_Admin::insert_setting_after( $settings, WC_Subscriptions_Admin::$option_prefix . '_miscellaneous', $notification_settings, 'multiple_settings', 'sectionend' ) ) {
			$settings = array_merge( $settings, $notification_settings );
		}
		return $settings;
	}
}
