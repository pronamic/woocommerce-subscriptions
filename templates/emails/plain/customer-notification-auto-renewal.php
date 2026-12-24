<?php
/**
 * Customer Notification: Notify the customer that an automated renewal their subscription is about to happen. Plain text version.
 *
 * @package WooCommerce_Subscriptions/Templates/Emails/Plain
 * @version 9.6.0
 *
 * @var WC_Subscription $subscription            The subscription.
 * @var string          $subscription_event_date The renewal date.
 * @var array           $payment_details         The coming payment, see Reminder_Payment_Details::get().
 * @var string          $store_email             The store's email address for subscribers to contact.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

echo esc_html( $email_heading . "\n\n" );

echo "\n\n";

echo esc_html(
	sprintf(
		/* translators: %s: Customer first name */
		__( 'Hi %s,', 'woocommerce-subscriptions' ),
		$subscription->get_billing_first_name()
	)
);

echo "\n\n";

echo esc_html(
	wp_strip_all_tags(
		sprintf(
			// translators: %1$s: renewal date, %2$s: amount to be charged, %3$s: payment method.
			__( 'Your subscription renews automatically on <strong>%1$s</strong>. We’ll charge %2$s to %3$s unless you cancel before then.', 'woocommerce-subscriptions' ),
			$subscription_event_date,
			$payment_details['amount'],
			$payment_details['payment_method']
		)
	)
);

echo "\n\n";

if ( 'higher' === $payment_details['comparison'] ) {
	echo esc_html(
		wp_strip_all_tags(
			sprintf(
				// translators: %1$s: how much higher the coming payment is, %2$s: amount of the last payment.
				__( 'That’s %1$s more than your last payment of %2$s.', 'woocommerce-subscriptions' ),
				$payment_details['difference'],
				$payment_details['last_amount']
			)
		)
	);

	echo "\n\n";
} elseif ( 'last_renewal' === $payment_details['comparison'] ) {
	echo esc_html(
		wp_strip_all_tags(
			sprintf(
				// translators: %s: amount of the last renewal payment.
				__( 'Your last renewal payment was %s.', 'woocommerce-subscriptions' ),
				$payment_details['last_amount']
			)
		)
	);

	echo "\n\n";
}

if ( $payment_details['is_last_payment'] ) {
	$following_payment = sprintf(
		// translators: %s: subscription end date.
		__( 'This is your last payment. Your subscription ends on <strong>%s</strong>.', 'woocommerce-subscriptions' ),
		$payment_details['end_date']
	);
} else {
	$following_payment = sprintf(
		// translators: %1$s: how often the subscription bills (for example "every month"), %2$s: amount of the following payment, %3$s: date of the following payment.
		__( 'After that, it renews %1$s, and your next payment of %2$s is due on <strong>%3$s</strong>.', 'woocommerce-subscriptions' ),
		$payment_details['billing_frequency'],
		$payment_details['next_amount'],
		$payment_details['next_payment_date']
	);
}

echo esc_html( wp_strip_all_tags( $following_payment ) );

echo "\n\n";

echo esc_html(
	wp_strip_all_tags(
		sprintf(
			// translators: %s: date of the coming payment, the renewal date or the trial end date.
			__( 'To avoid this payment, cancel from your subscription page before <strong>%s</strong>. There’s no minimum term: you can cancel at any time, and once you do you won’t be charged again.', 'woocommerce-subscriptions' ),
			$subscription_event_date
		)
	)
);

echo "\n\n";

if ( $store_email ) {
	echo esc_html(
		sprintf(
			// translators: %s: the store's email address.
			__( 'Questions? Contact us at %s.', 'woocommerce-subscriptions' ),
			$store_email
		)
	);

	echo "\n\n";
}

echo esc_html__( 'Manage subscription', 'woocommerce-subscriptions' ) . ': ' . esc_url( $subscription->get_view_order_url() );

echo "\n\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";

// Show subscription details.
\WC_Subscriptions_Email::subscription_details( $subscription, $order, $sent_to_admin, $plain_text, true );

/** This action is documented in templates/emails/customer-notification-auto-renewal.php */
do_action( 'woocommerce_subscriptions_email_order_details', $subscription, $sent_to_admin, $plain_text, $email );

echo "\n\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
