<?php
/**
 * A one-time notice telling the merchant that reminder emails exist and are turned off.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Admin;

use Automattic\WooCommerce_Subscriptions\Internal\Admin\Settings\Classic_Renderer;
use WC_Subscriptions_Admin;
use WC_Subscriptions_Email_Notifications;
use WCS_Admin_Notice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shown to existing stores that had reminders off when they updated. New stores have reminders on from activation, so
 * they are never flagged. The notice only explains the setting: it never turns reminders on.
 *
 * @internal
 * @since 9.6.0
 */
class Reminders_Off_Notice {

	/**
	 * Tracks the notice: absent when the store was never flagged, `show` while it is due, and `dismissed` once the
	 * merchant dismissed it or turned reminders on. It is never deleted, so the notice shows at most once.
	 *
	 * @var string
	 */
	public const OPTION = 'woocommerce_subscriptions_reminders_off_notice';

	/**
	 * The query arg and nonce action used to dismiss the notice.
	 *
	 * @var string
	 */
	private const DISMISS_ACTION = 'woocommerce_subscriptions_dismiss_reminders_off_notice';

	/**
	 * Attach callbacks.
	 *
	 * @since 9.6.0
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'maybe_display' ) );
	}

	/**
	 * Flag the store for the notice. A store already flagged, or one that dismissed it, keeps its state.
	 *
	 * @since 9.6.0
	 */
	public static function flag() {
		add_option( self::OPTION, 'show' );
	}

	/**
	 * Display the notice, or handle a request to dismiss it.
	 *
	 * @since 9.6.0
	 */
	public static function maybe_display() {
		if ( 'show' !== get_option( self::OPTION ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( isset( $_GET['_wcsnonce'], $_GET[ self::DISMISS_ACTION ] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wcsnonce'] ) ), self::DISMISS_ACTION ) ) {
			update_option( self::OPTION, 'dismissed' );
			return;
		}

		// A merchant who turned reminders on has acted on the setting, so the notice has done its job.
		if ( self::reminders_enabled() ) {
			update_option( self::OPTION, 'dismissed' );
			return;
		}

		$settings_url = WC_Subscriptions_Admin::settings_tab_url();

		// The renderer can be missing for the rest of a request in which a plugin update or rollback swapped the
		// files (see WC_Subscriptions_Admin::are_settings_classes_loadable()). The link then opens the tab itself.
		$card_id = WC_Subscriptions_Admin::are_settings_classes_loadable()
			? Classic_Renderer::card_element_id( WC_Subscriptions_Admin::$option_prefix . '_customer_notifications' )
			: '';

		if ( '' !== $card_id ) {
			$settings_url .= '#' . $card_id;
		}

		$dismiss_url = wp_nonce_url( add_query_arg( self::DISMISS_ACTION, '1' ), self::DISMISS_ACTION, '_wcsnonce' );

		// Placeholder wording, pending design.
		$notice = new WCS_Admin_Notice( 'notice notice-info', array(), $dismiss_url );
		$notice->set_simple_content(
			sprintf(
				/* translators: 1: opening link tag to the Subscriptions settings, 2: closing link tag. */
				__( 'Subscription reminder emails are turned off. When they are on, subscribers are emailed before their subscription renews, expires, or their free trial ends. %1$sReview reminder settings%2$s', 'woocommerce-subscriptions' ),
				'<a href="' . esc_url( $settings_url ) . '">',
				'</a>'
			)
		);
		$notice->display();
	}

	/**
	 * Whether the "Enable Reminders" setting is on.
	 *
	 * Reads the setting alone, not {@see WC_Subscriptions_Email_Notifications::notifications_globally_enabled()},
	 * which also requires a reminder timing: the notice is about the setting the merchant controls.
	 *
	 * @return bool
	 */
	public static function reminders_enabled() {
		return 'yes' === get_option( WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$switch_setting_string );
	}
}
