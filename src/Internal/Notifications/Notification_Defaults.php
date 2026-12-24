<?php
/**
 * One-time notification defaults for new and existing stores.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Notifications;

use Automattic\WooCommerce_Subscriptions\Internal\Admin\Reminders_Off_Notice;
use WC_Subscriptions_Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies, once per site, the notification defaults that differ between new and existing stores:
 *
 * - A new store has the Customer Cancelled Subscription email turned on. The email stays off by default, so an
 *   existing store keeps what it had, including a store that never saved the email's settings: it may send its own
 *   cancellation email and would otherwise start sending two.
 * - An existing store with reminder emails off is flagged for {@see Reminders_Off_Notice}.
 *
 * This runs from a run-once flag rather than a version-keyed upgrade routine, as the plugin loads on every request,
 * whoever (if anyone) is logged in.
 *
 * @internal
 * @since 9.6.0
 */
class Notification_Defaults {

	/**
	 * Set once the defaults are applied: `new_store` or `existing_store`, recording which the site was taken for.
	 *
	 * @var string
	 */
	public const APPLIED_OPTION = 'woocommerce_subscriptions_notification_defaults_applied';

	/**
	 * The option WooCommerce stores the Customer Cancelled Subscription email's settings in.
	 *
	 * @var string
	 */
	private const CANCELLED_EMAIL_OPTION = 'woocommerce_customer_cancelled_subscription_settings';

	/**
	 * Apply the defaults now, unless they were applied before.
	 *
	 * Called while the plugin loads. Keep it there rather than moving it to a hook: on a first install it has to run
	 * before activation, on `init`, writes the options {@see self::is_new_store()} looks for.
	 *
	 * @since 9.6.0
	 */
	public static function init() {
		self::maybe_apply();
	}

	/**
	 * Apply the defaults, unless they were applied before.
	 *
	 * @since 9.6.0
	 */
	public static function maybe_apply() {
		if ( false !== get_option( self::APPLIED_OPTION ) ) {
			return;
		}

		$is_new_store = self::is_new_store();

		if ( $is_new_store ) {
			self::maybe_enable_cancelled_email();
		} elseif ( ! Reminders_Off_Notice::reminders_enabled() ) {
			Reminders_Off_Notice::flag();
		}

		update_option( self::APPLIED_OPTION, $is_new_store ? 'new_store' : 'existing_store', true );
	}

	/**
	 * Whether Subscriptions has never run on this site.
	 *
	 * Every signal has to agree, and any doubt makes the site an existing store, which keeps its current settings:
	 *
	 * - No stored core library version, the signal {@see \WC_Subscriptions_Upgrader} uses. The upgrader writes it only
	 *   on a request by a user who can `activate_plugins` (on multisite, normally a super admin), so a store run only
	 *   through WP-CLI or REST, or a network-activated subsite no super admin has loaded, can lack it.
	 * - No `_is_active` option, which activation writes on `init` on the first request, whoever makes it.
	 *   Deactivation deletes it, so it can't be the only other signal.
	 * - No Mixed Checkout setting, which activation writes among the default settings when none exist (and the
	 *   upgrader's first-install routine writes too). Deactivation leaves it in place.
	 *
	 * The answer only holds while the plugin loads on the first request: activation writes these options later in
	 * that request, on `init`. Other run-once defaults use it from the same point, so every one of them agrees on
	 * which stores are new.
	 *
	 * @since 9.6.0 Public, for the reminder lead time defaults ({@see Reminder_Lead_Times::maybe_seed()}).
	 *
	 * @return bool
	 */
	public static function is_new_store() {
		$prefix = WC_Subscriptions_Admin::$option_prefix;

		return '0' === (string) get_option( $prefix . '_active_version', '0' )
			&& false === get_option( $prefix . '_is_active' )
			&& false === get_option( $prefix . '_multiple_purchase' );
	}

	/**
	 * Turn the email on, unless the store already has a value for it.
	 */
	private static function maybe_enable_cancelled_email() {
		$settings = get_option( self::CANCELLED_EMAIL_OPTION );

		if ( is_array( $settings ) && isset( $settings['enabled'] ) ) {
			return;
		}

		$settings            = is_array( $settings ) ? $settings : array();
		$settings['enabled'] = 'yes';

		update_option( self::CANCELLED_EMAIL_OPTION, $settings );
	}
}
