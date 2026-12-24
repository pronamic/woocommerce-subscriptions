<?php
/**
 * Customer Notification: Notify the customer that an automated renewal their subscription is about to happen.
 *
 * @package WooCommerce_Subscriptions/Templates/Emails
 * @version 9.6.0
 *
 * Updated for WC core email improvements.
 *
 * @var WC_Subscription $subscription            The subscription.
 * @var string          $subscription_event_date The renewal date.
 * @var array           $payment_details         The coming payment, see Reminder_Payment_Details::get().
 * @var string          $store_email             The store's email address for subscribers to contact.
 */

defined( 'ABSPATH' ) || exit;

$email_improvements_enabled = wcs_is_wc_feature_enabled( 'email_improvements' );

/**
 * @hooked WC_Emails::email_header() Output the email header.
 *
 * @since 6.9.0
 */
do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php echo $email_improvements_enabled ? '<div class="email-introduction">' : ''; ?>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: %s: Customer first name */
				__( 'Hi %s,', 'woocommerce-subscriptions' ),
				$subscription->get_billing_first_name()
			)
		);
		?>
	</p>
	<p>
		<?php
		echo wp_kses_post(
			sprintf(
				// translators: %1$s: renewal date, %2$s: amount to be charged, %3$s: payment method.
				__( 'Your subscription renews automatically on <strong>%1$s</strong>. We’ll charge %2$s to %3$s unless you cancel before then.', 'woocommerce-subscriptions' ),
				esc_html( $subscription_event_date ),
				$payment_details['amount'],
				esc_html( $payment_details['payment_method'] )
			)
		);
		?>
	</p>
	<?php if ( 'higher' === $payment_details['comparison'] ) : ?>
		<p>
			<?php
			echo wp_kses_post(
				sprintf(
					// translators: %1$s: how much higher the coming payment is, %2$s: amount of the last payment.
					__( 'That’s %1$s more than your last payment of %2$s.', 'woocommerce-subscriptions' ),
					$payment_details['difference'],
					$payment_details['last_amount']
				)
			);
			?>
		</p>
	<?php elseif ( 'last_renewal' === $payment_details['comparison'] ) : ?>
		<p>
			<?php
			echo wp_kses_post(
				sprintf(
					// translators: %s: amount of the last renewal payment.
					__( 'Your last renewal payment was %s.', 'woocommerce-subscriptions' ),
					$payment_details['last_amount']
				)
			);
			?>
		</p>
	<?php endif; ?>
	<p>
		<?php
		if ( $payment_details['is_last_payment'] ) {
			echo wp_kses_post(
				sprintf(
					// translators: %s: subscription end date.
					__( 'This is your last payment. Your subscription ends on <strong>%s</strong>.', 'woocommerce-subscriptions' ),
					esc_html( $payment_details['end_date'] )
				)
			);
		} else {
			echo wp_kses_post(
				sprintf(
					// translators: %1$s: how often the subscription bills (for example "every month"), %2$s: amount of the following payment, %3$s: date of the following payment.
					__( 'After that, it renews %1$s, and your next payment of %2$s is due on <strong>%3$s</strong>.', 'woocommerce-subscriptions' ),
					esc_html( $payment_details['billing_frequency'] ),
					$payment_details['next_amount'],
					esc_html( $payment_details['next_payment_date'] )
				)
			);
		}
		?>
	</p>
	<p>
		<?php
		echo wp_kses_post(
			sprintf(
				// translators: %s: date of the coming payment, the renewal date or the trial end date.
				__( 'To avoid this payment, cancel from your subscription page before <strong>%s</strong>. There’s no minimum term: you can cancel at any time, and once you do you won’t be charged again.', 'woocommerce-subscriptions' ),
				esc_html( $subscription_event_date )
			)
		);
		?>
	</p>
	<?php if ( $store_email ) : ?>
		<p>
			<?php
			echo wp_kses_post(
				sprintf(
					// translators: %s: the store's email address.
					__( 'Questions? Contact us at %s.', 'woocommerce-subscriptions' ),
					'<a href="' . esc_url( 'mailto:' . $store_email ) . '">' . esc_html( $store_email ) . '</a>'
				)
			);
			?>
		</p>
	<?php endif; ?>
	<?php
	wc_get_template(
		'emails/email-button.php',
		[
			'url'   => $subscription->get_view_order_url(),
			'label' => __( 'Manage subscription', 'woocommerce-subscriptions' ),
		]
	);
	?>
<?php
echo $email_improvements_enabled ? '</div>' : '';

// Show subscription details.
\WC_Subscriptions_Email::subscription_details( $subscription, $order, $sent_to_admin, $plain_text, true );

/**
 * 'woocommerce_subscriptions_email_order_details' hook.
 *
 * @since 7.2.0
 *
 * @param WC_Subscription|WC_Order $subscription  The subscription object.
 * @param bool                     $sent_to_admin Whether the email is being sent to an admin.
 * @param bool                     $plain_text    Whether the email is being sent as plain text.
 * @param WC_Email                 $email         The email object, useful for accessing the email's properties and methods.
 *
 * @hooked WC_Subscriptions_Email::order_details() - 10.
 */
do_action( 'woocommerce_subscriptions_email_order_details', $subscription, $sent_to_admin, $plain_text, $email );

/**
 * Show user-defined additional content - this is set in each email's settings.
 */
if ( $additional_content ) {
	echo $email_improvements_enabled ? '<table border="0" cellpadding="0" cellspacing="0" width="100%"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements_enabled ? '</td></tr></table>' : '';
}

/**
 * @hooked WC_Emails::email_footer() Output the email footer.
 *
 * @since 6.9.0
 */
do_action( 'woocommerce_email_footer', $email );
