<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Cooling_Off_Notices;
use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Regional_Policy;
use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Store_Contact;

/**
 * Customer Notification: Cooling-off notice.
 *
 * Tells a subscriber, on a renewal's due date, that they can cancel for a refund until the last day of
 * the renewal's cooling-off period. When the notice is sent is decided by Cooling_Off_Notices.
 *
 * The same email sends the late notice a merchant sends by hand (notice type 'late'), with its own
 * wording: the templates get it as $late_notice.
 *
 * Unlike the reminder emails, it has no additional content setting and adds no note of its own: the
 * sender records the notice and adds the note.
 *
 * @class WCS_Email_Customer_Notification_Cooling_Off
 * @version 9.6.0
 * @since 9.6.0
 * @package WooCommerce_Subscriptions/Classes/Emails
 */
class WCS_Email_Customer_Notification_Cooling_Off extends WC_Email {

	/**
	 * Show the subscription's number in the summary heading as plain text, without a link to My Account.
	 *
	 * @see templates/emails/email-order-details.php
	 *
	 * @var bool
	 */
	public $link_order_number = false;

	/**
	 * The renewal order the notice is about. Null when previewing.
	 *
	 * @var WC_Order|null
	 */
	protected $renewal_order = null;

	/**
	 * The notice being sent: 'type', 'policy', 'renewal_time', 'renewal_date', 'end_date' and 'trial_ended'.
	 *
	 * @see Cooling_Off_Notices::get_records()
	 *
	 * @var array
	 */
	protected $notice = array();

	/**
	 * Which notice the email preview shows: Cooling_Off_Notices::TYPE_ON_TIME or TYPE_LATE.
	 *
	 * @since 9.6.0
	 *
	 * @var string
	 */
	public $preview_notice_type = Cooling_Off_Notices::TYPE_ON_TIME;

	/**
	 * Create an instance of the class.
	 */
	public function __construct() {
		$this->plugin_id = 'woocommerce-subscriptions_';

		$this->id          = 'customer_notification_cooling_off';
		$this->title       = __( 'Customer Notification: Cooling-off notice', 'woocommerce-subscriptions' );
		$this->description = __( 'Cooling-off notice emails are sent on the renewal due date to subscribers with a UK billing address, when Send UK cooling-off notices is on and the renewal starts a cooling-off period.', 'woocommerce-subscriptions' );

		$this->heading = __( 'Your cooling-off period', 'woocommerce-subscriptions' );
		$this->subject = sprintf(
			// translators: %1$s: {site_title}, %2$s: {customers_first_name}, %3$s: {cooling_off_end}, placeholders replaced when the email is sent.
			_x( '[%1$s] %2$s, you can cancel for a refund until %3$s', 'default email subject for the cooling-off notice', 'woocommerce-subscriptions' ),
			'{site_title}',
			'{customers_first_name}',
			'{cooling_off_end}'
		);

		$this->template_html  = 'emails/customer-notification-cooling-off.php';
		$this->template_plain = 'emails/plain/customer-notification-cooling-off.php';
		$this->template_base  = WC_Subscriptions_Plugin::instance()->get_plugin_directory( 'templates/' );

		$this->customer_email = true;

		// Filled in when the email is sent.
		$this->placeholders = array_merge(
			array(
				'{customers_first_name}' => '',
				'{renewal_date}'         => '',
				'{cooling_off_end}'      => '',
			),
			$this->placeholders
		);

		parent::__construct();
	}

	/**
	 * Settings: on or off, subject, heading and email type. There is no additional content.
	 */
	public function init_form_fields() {
		/* translators: %s: list of placeholders */
		$placeholder_text  = sprintf( __( 'Available placeholders: %s', 'woocommerce-subscriptions' ), '<code>' . esc_html( implode( '</code>, <code>', array_keys( $this->placeholders ) ) ) . '</code>' );
		$this->form_fields = array(
			'enabled'    => array(
				'title'   => __( 'Enable/Disable', 'woocommerce-subscriptions' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable this email notification', 'woocommerce-subscriptions' ),
				'default' => 'yes',
			),
			'subject'    => array(
				'title'       => __( 'Subject', 'woocommerce-subscriptions' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_subject(),
				'default'     => '',
			),
			'heading'    => array(
				'title'       => __( 'Email heading', 'woocommerce-subscriptions' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_heading(),
				'default'     => '',
			),
			'email_type' => array(
				'title'       => __( 'Email type', 'woocommerce-subscriptions' ),
				'type'        => 'select',
				'description' => __( 'Choose which format of email to send.', 'woocommerce-subscriptions' ),
				'default'     => 'html',
				'class'       => 'email_type wc-enhanced-select',
				'options'     => $this->get_email_type_options(),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * The notice has no additional content (the law asks for it to be given separately from other information).
	 *
	 * @return string
	 */
	public function get_additional_content() {
		return '';
	}

	/**
	 * Send the notice to the subscription's billing email.
	 *
	 * @param WC_Subscription $subscription  The subscription.
	 * @param WC_Order        $renewal_order The renewal order the notice is for.
	 * @param array           $notice        The notice. See Cooling_Off_Notices::get_records().
	 *
	 * @return bool Whether the email was sent.
	 */
	public function trigger( $subscription, $renewal_order, $notice ) {
		if ( ! $subscription instanceof WC_Subscription || ! $renewal_order instanceof WC_Order || ! is_array( $notice ) ) {
			return false;
		}

		$this->object        = $subscription;
		$this->renewal_order = $renewal_order;
		$this->notice        = $notice;
		$this->recipient     = $subscription->get_billing_email();

		if ( ! $this->is_enabled() || ! $this->get_recipient() ) {
			$this->renewal_order = null;
			$this->notice        = array();

			return false;
		}

		$this->setup_locale();

		try {
			$this->fill_placeholders();
			$result = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
			// The instance is shared: don't let this notice leak into a later send or preview.
			$this->renewal_order = null;
			$this->notice        = array();
		}

		return (bool) $result;
	}

	/**
	 * Fill the placeholders from the notice before they are replaced, also in the email preview.
	 *
	 * @param mixed $text The text.
	 *
	 * @return string
	 */
	public function format_string( $text ) {
		$this->fill_placeholders();

		return parent::format_string( $text );
	}

	/**
	 * Fill the placeholders from the notice.
	 */
	protected function fill_placeholders() {
		$subscription = $this->object instanceof WC_Subscription ? $this->object : null;
		$notice       = $this->get_notice();

		$this->placeholders['{customers_first_name}'] = $subscription ? $subscription->get_billing_first_name() : '';
		$this->placeholders['{renewal_date}']         = Cooling_Off_Notices::format_date( $notice['renewal_date'] );
		$this->placeholders['{cooling_off_end}']      = Cooling_Off_Notices::format_date( $notice['end_date'] );
	}

	/**
	 * Get the notice being sent. In the email preview there is none, so it is a notice for a renewal due
	 * today, or for a late notice (see $preview_notice_type), one for a renewal due 30 days ago.
	 *
	 * @return array
	 */
	protected function get_notice() {
		$notice = $this->notice;

		if ( ! isset( $notice['renewal_time'], $notice['renewal_date'], $notice['end_date'] ) ) {
			$policy = Regional_Policy::uk();
			$now    = time();

			if ( Cooling_Off_Notices::TYPE_LATE === $this->preview_notice_type ) {
				$renewal_time = $now - 30 * DAY_IN_SECONDS;
				$notice       = array(
					'type'         => Cooling_Off_Notices::TYPE_LATE,
					'policy'       => $policy->get_id(),
					'renewal_time' => $renewal_time,
					'renewal_date' => $policy->get_cooling_off_dates( $renewal_time )['start']->format( 'Y-m-d' ),
					'end_date'     => $policy->get_cooling_off_dates( $now )['end']->format( 'Y-m-d' ),
				);
			} else {
				$dates  = $policy->get_cooling_off_dates( $now );
				$notice = array(
					'type'         => Cooling_Off_Notices::TYPE_ON_TIME,
					'policy'       => $policy->get_id(),
					'renewal_time' => $now,
					'renewal_date' => $dates['start']->format( 'Y-m-d' ),
					'end_date'     => $dates['end']->format( 'Y-m-d' ),
				);
			}
		}

		return $notice;
	}

	/**
	 * Get content for the HTML version of the email.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->get_template_args( false ), '', $this->template_base );
	}

	/**
	 * Get content for the plain text version of the email.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->get_template_args( true ), '', $this->template_base );
	}

	/**
	 * Variables passed to the templates.
	 *
	 * @param bool $plain_text Whether the plain text template is being rendered.
	 *
	 * @return array
	 */
	protected function get_template_args( $plain_text ) {
		$subscription = $this->object;
		$notice       = $this->get_notice();
		$policy       = Cooling_Off_Notices::get_policy( (string) ( $notice['policy'] ?? '' ) );
		$policy       = $policy ? $policy : Regional_Policy::uk();
		// In the preview there is no renewal order: the subscription stands in for it.
		$renewal = $this->renewal_order instanceof WC_Order ? $this->renewal_order : $subscription;

		return array(
			'subscription'          => $subscription,
			'renewal_order'         => $this->renewal_order,
			'email_heading'         => $this->get_heading(),
			'notice_type'           => (string) ( $notice['type'] ?? Cooling_Off_Notices::TYPE_ON_TIME ),
			'late_notice'           => Cooling_Off_Notices::TYPE_LATE === ( $notice['type'] ?? '' ),
			'first_name'            => $subscription instanceof WC_Subscription ? $subscription->get_billing_first_name() : '',
			'renewal_date'          => Cooling_Off_Notices::format_date( $notice['renewal_date'] ),
			'cooling_off_end'       => Cooling_Off_Notices::format_date( $notice['end_date'] ),
			'window_days'           => $policy->get_window_days(),
			'renewal_amount'        => $renewal instanceof WC_Order ? wc_price( $renewal->get_total(), array( 'currency' => $renewal->get_currency() ) ) : '',
			'renewal_paid'          => $this->renewal_order instanceof WC_Order ? $this->renewal_order->is_paid() : true,
			'trial_ended'           => ! empty( $notice['trial_ended'] ),
			'covers_later_payments' => $subscription instanceof WC_Subscription && $this->next_payment_is_in_window( $subscription, $notice, $policy ),
			'has_physical_products' => $renewal instanceof WC_Order && $this->has_physical_products( $renewal ),
			'store_email'           => Store_Contact::get_email_address( $this ),
			'sent_to_admin'         => false,
			'plain_text'            => $plain_text,
			'email'                 => $this,
		);
	}

	/**
	 * Whether the subscription's next payment after the renewal is due on or before the window's last day.
	 *
	 * A later renewal order already created by the last day counts: a late notice can be sent after
	 * further payments were taken. Otherwise the subscription's next payment date is used. When the
	 * renewal is unpaid, the subscription may still hold that renewal's date as its next payment, so the
	 * following payment is worked out from the renewal date (as in the closed PR #5881).
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param array           $notice       The notice.
	 * @param Regional_Policy $policy       The policy.
	 *
	 * @return bool
	 */
	protected function next_payment_is_in_window( WC_Subscription $subscription, array $notice, Regional_Policy $policy ) {
		$renewal_time = (int) $notice['renewal_time'];

		if ( $this->renewal_order instanceof WC_Order && $this->has_later_renewal_by( $subscription, $this->renewal_order, $notice['renewal_date'], $notice['end_date'], $policy ) ) {
			return true;
		}

		$next_payment = (int) $subscription->get_time( 'next_payment' );

		if ( $next_payment <= $renewal_time ) {
			$next_payment = (int) wcs_add_time( $subscription->get_billing_interval(), $subscription->get_billing_period(), $renewal_time );
			$end          = (int) $subscription->get_time( 'end' );

			// As WC_Subscription::calculate_next_payment_date(): no payment within 23 hours of the end.
			if ( $end > 0 && $next_payment + 23 * HOUR_IN_SECONDS > $end ) {
				return false;
			}
		}

		if ( $next_payment <= $renewal_time ) {
			return false;
		}

		$next_payment_date = ( new DateTimeImmutable( '@' . $next_payment ) )->setTimezone( $policy->get_timezone() )->format( 'Y-m-d' );

		return $next_payment_date <= $notice['end_date'];
	}

	/**
	 * Whether the subscription has another renewal order created after the renewal's day and on or before
	 * the window's last day, in the policy's timezone. Another renewal order on the renewal's own day
	 * (a duplicate for the same due date) doesn't count, nor does an early renewal.
	 *
	 * @param WC_Subscription $subscription  The subscription.
	 * @param WC_Order        $renewal_order The renewal the notice is about.
	 * @param string          $renewal_date  The renewal's day, Y-m-d.
	 * @param string          $last_day      The window's last day, Y-m-d.
	 * @param Regional_Policy $policy        The policy.
	 *
	 * @return bool
	 */
	protected function has_later_renewal_by( WC_Subscription $subscription, WC_Order $renewal_order, $renewal_date, $last_day, Regional_Policy $policy ) {
		foreach ( $subscription->get_related_orders( 'all', 'renewal' ) as $order ) {
			if ( ! $order instanceof WC_Order || $order->get_id() === $renewal_order->get_id() || wcs_order_contains_early_renewal( $order ) ) {
				continue;
			}

			$created = $order->get_date_created();

			if ( ! $created ) {
				continue;
			}

			$created_day = ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( $policy->get_timezone() )->format( 'Y-m-d' );

			if ( $created_day > $renewal_date && $created_day <= $last_day ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an order includes a physical (not virtual) product.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return bool
	 */
	protected function has_physical_products( WC_Order $order ) {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;

			if ( $product instanceof WC_Product && ! $product->is_virtual() ) {
				return true;
			}
		}

		return false;
	}
}
