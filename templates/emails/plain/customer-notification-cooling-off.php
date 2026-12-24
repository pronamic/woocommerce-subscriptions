<?php
/**
 * Customer Notification: Cooling-off notice. Plain text version.
 *
 * The notice is given on its own: it has no additional content and no link to My Account. See the HTML
 * template for the late notice ($late_notice) and the end of a free trial ($trial_ended).
 *
 * @package WooCommerce_Subscriptions/Templates/Emails/Plain
 * @version 9.6.0
 *
 * @var WC_Subscription $subscription          The subscription.
 * @var WC_Order|null   $renewal_order         The renewal order. Null in the email preview.
 * @var string          $email_heading         The email heading.
 * @var string          $notice_type           Which notice: 'on_time' for the renewal's due date, or 'late'.
 * @var bool            $late_notice           Whether it is a late notice.
 * @var string          $first_name            The subscriber's first name.
 * @var string          $renewal_date          The renewal's due date, formatted.
 * @var string          $cooling_off_end       The last day of the cooling-off period, formatted.
 * @var int             $window_days           The length of the cooling-off period, in days.
 * @var string          $renewal_amount        The renewal payment, formatted as a price (HTML).
 * @var bool            $renewal_paid          Whether the renewal has been paid.
 * @var bool            $trial_ended           Whether the renewal is the payment taken when a free trial ended.
 * @var bool            $covers_later_payments Whether the next payment falls on or before the last day.
 * @var bool            $has_physical_products Whether the renewal includes a physical product.
 * @var string          $store_email           The store's contact email address.
 * @var bool            $sent_to_admin         Whether the email is sent to an admin.
 * @var bool            $plain_text            Whether the email is plain text.
 * @var WC_Email        $email                 The email.
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( $email_heading . "\n\n" );

/* translators: %s: Customer first name */
echo esc_html( sprintf( __( 'Hi %s,', 'woocommerce-subscriptions' ), $first_name ) );
echo "\n\n";

if ( $trial_ended ) {
	$event_text = $renewal_paid
		/* translators: %s: payment date. */
		? __( 'Your free trial has ended, and your paid subscription began on <strong>%s</strong>.', 'woocommerce-subscriptions' )
		/* translators: %s: payment date. */
		: __( 'Your free trial has ended, and the payment for your subscription was due on <strong>%s</strong>.', 'woocommerce-subscriptions' );
} else {
	$event_text = $renewal_paid
		/* translators: %s: renewal date. */
		? __( 'Your subscription renewed on <strong>%s</strong>.', 'woocommerce-subscriptions' )
		/* translators: %s: renewal date. */
		: __( 'Your subscription’s renewal payment was due on <strong>%s</strong>.', 'woocommerce-subscriptions' );
}

echo esc_html( wp_strip_all_tags( sprintf( $event_text, $renewal_date ) ) );

if ( $late_notice ) {
	echo ' ';
	esc_html_e( 'This notice replaces the one due that day, and your cooling-off period has been extended.', 'woocommerce-subscriptions' );
}
echo "\n\n";

esc_html_e( 'If you want to keep your subscription, you don’t need to do anything. It carries on as normal.', 'woocommerce-subscriptions' );
echo "\n\n";

if ( $late_notice ) {
	$window_text = sprintf(
		/* translators: %1$s: renewal date, %2$s: last day of the cooling-off period, %3$s: store email address. */
		__( 'Your cooling-off period runs from %1$s to <strong>%2$s</strong>. If you change your mind, you can cancel without penalty in that time. To cancel, contact us at %3$s by <strong>%2$s</strong>.', 'woocommerce-subscriptions' ),
		$renewal_date,
		$cooling_off_end,
		$store_email
	);
} else {
	$window_text = sprintf(
		/* translators: %1$s: length of the cooling-off period, such as "14-day", %2$s: renewal date, %3$s: last day of the cooling-off period, %4$s: store email address. */
		__( 'Your %1$s cooling-off period runs from %2$s to <strong>%3$s</strong>. If you change your mind, you can cancel without penalty in that time. To cancel, contact us at %4$s by <strong>%3$s</strong>.', 'woocommerce-subscriptions' ),
		/* translators: %d: number of days. */
		sprintf( _n( '%d-day', '%d-day', $window_days, 'woocommerce-subscriptions' ), $window_days ),
		$renewal_date,
		$cooling_off_end,
		$store_email
	);
}

echo esc_html( wp_strip_all_tags( $window_text ) );
echo "\n\n";

if ( $trial_ended && $renewal_paid ) {
	$refund_text = $covers_later_payments
		/* translators: %1$s: last day of the cooling-off period, %2$s: payment amount. */
		? __( 'If you cancel by %1$s, we’ll refund your payment of %2$s and any payments after it.', 'woocommerce-subscriptions' )
		/* translators: %1$s: last day of the cooling-off period, %2$s: payment amount. */
		: __( 'If you cancel by %1$s, we’ll refund your payment of %2$s.', 'woocommerce-subscriptions' );
} elseif ( $trial_ended ) {
	$refund_text = $covers_later_payments
		/* translators: %1$s: last day of the cooling-off period, %2$s: payment amount. */
		? __( 'If you cancel by %1$s, you won’t owe the payment of %2$s. If we’ve taken it by then, we’ll refund it and any payments after it.', 'woocommerce-subscriptions' )
		/* translators: %1$s: last day of the cooling-off period, %2$s: payment amount. */
		: __( 'If you cancel by %1$s, you won’t owe the payment of %2$s. If we’ve taken it by then, we’ll refund it.', 'woocommerce-subscriptions' );
} elseif ( $renewal_paid ) {
	$refund_text = $covers_later_payments
		/* translators: %1$s: last day of the cooling-off period, %2$s: renewal payment amount. */
		? __( 'If you cancel by %1$s, we’ll refund your renewal payment of %2$s and any payments after it.', 'woocommerce-subscriptions' )
		/* translators: %1$s: last day of the cooling-off period, %2$s: renewal payment amount. */
		: __( 'If you cancel by %1$s, we’ll refund your renewal payment of %2$s.', 'woocommerce-subscriptions' );
} else {
	$refund_text = $covers_later_payments
		/* translators: %1$s: last day of the cooling-off period, %2$s: renewal payment amount. */
		? __( 'If you cancel by %1$s, you won’t owe the renewal payment of %2$s. If we’ve taken it by then, we’ll refund it and any payments after it.', 'woocommerce-subscriptions' )
		/* translators: %1$s: last day of the cooling-off period, %2$s: renewal payment amount. */
		: __( 'If you cancel by %1$s, you won’t owe the renewal payment of %2$s. If we’ve taken it by then, we’ll refund it.', 'woocommerce-subscriptions' );
}

// Decode the price's currency entity (such as &pound;), which plain text would otherwise show or drop.
echo esc_html( html_entity_decode( wp_strip_all_tags( sprintf( $refund_text, $cooling_off_end, $renewal_amount ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );

// A late notice promises a full refund.
if ( ! $late_notice ) {
	echo ' ';
	esc_html_e( 'Your refund amount may be reduced to cover the value of any service already used.', 'woocommerce-subscriptions' );
}
echo "\n\n";

if ( $has_physical_products ) {
	if ( $trial_ended && $late_notice ) {
		esc_html_e( 'If you cancel, we’ll arrange and pay for the return of any products from this order that you’ve already received.', 'woocommerce-subscriptions' );
	} elseif ( $trial_ended ) {
		esc_html_e( 'If you cancel, please send back any products from this order that you’ve already received. You’re responsible for returning them and any associated shipping costs.', 'woocommerce-subscriptions' );
	} elseif ( $late_notice ) {
		esc_html_e( 'If you cancel, we’ll arrange and pay for the return of any products from this renewal that you’ve already received.', 'woocommerce-subscriptions' );
	} else {
		esc_html_e( 'If you cancel, please send back any products from this renewal that you’ve already received. You’re responsible for returning them and any associated shipping costs.', 'woocommerce-subscriptions' );
	}
	echo "\n\n";
}

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";

/**
 * 'woocommerce_subscriptions_email_order_details' hook. See templates/emails/customer-notification-cooling-off.php.
 *
 * @since 9.6.0
 *
 * @hooked WC_Subscriptions_Email::order_details() - 10.
 */
do_action( 'woocommerce_subscriptions_email_order_details', $subscription, $sent_to_admin, $plain_text, $email );

echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
