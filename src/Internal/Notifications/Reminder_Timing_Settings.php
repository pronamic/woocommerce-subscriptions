<?php
/**
 * The reminder lead-time rows of the Subscription notifications settings card.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Notifications;

use Automattic\WooCommerce_Subscriptions\Internal\Admin\Settings\Classic_Renderer;
use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Billing_Frequency;
use WC_Subscriptions_Admin;
use WC_Subscriptions_Email_Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and renders the "Reminder timing" rows: a lead time per billing-frequency group, the additional reminder for
 * the yearly and multi-month groups, and the info banner about saving a longer lead time.
 *
 * Every row shows only while "Send reminder emails to subscribers" is ticked, and each "Second reminder" row only while
 * its group's "Send an additional reminder" box is ticked too. Both use the settings tab's `data-show-if-checked`
 * disclosure (assets/js/admin/admin.js). client/settings-classic/additional-reminder.js fills in the additional
 * reminder's starting value when its box is ticked.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Reminder_Timing_Settings {

	/**
	 * Field type of the "Reminder timing" sub-heading row.
	 *
	 * @var string
	 */
	public const FIELD_TYPE_HEADING = 'woocommerce_subscriptions_reminder_timing_heading';

	/**
	 * Field type of the info banner row.
	 *
	 * @var string
	 */
	public const FIELD_TYPE_NOTICE = 'woocommerce_subscriptions_reminder_timing_notice';

	/**
	 * Data attribute naming, on a "Second reminder" number input, the id of its group's first lead time input.
	 *
	 * @var string
	 */
	public const FIRST_LEAD_TIME_ATTRIBUTE = 'data-woocommerce-subscriptions-first-lead-time';

	/**
	 * Add the renderers for this class's display-only field types.
	 */
	public static function init() {
		add_action( 'woocommerce_admin_field_' . self::FIELD_TYPE_HEADING, array( __CLASS__, 'render_heading' ) );
		add_action( 'woocommerce_admin_field_' . self::FIELD_TYPE_NOTICE, array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * The rows that replace the single "Reminder timing" field, in display order.
	 *
	 * @return array[] WooCommerce settings field definitions.
	 */
	public static function get_fields(): array {
		$prefix     = WC_Subscriptions_Admin::$option_prefix;
		$enabled_id = $prefix . WC_Subscriptions_Email_Notifications::$switch_setting_string;
		$labels     = self::get_group_labels();

		$fields = array(
			array(
				'id'        => $prefix . '_customer_notifications_reminder_timing',
				'name'      => __( 'Reminder timing', 'woocommerce-subscriptions' ),
				'type'      => self::FIELD_TYPE_HEADING,
				'show_if'   => $enabled_id,
				'is_option' => false,
			),
		);

		foreach ( Reminder_Lead_Times::get_groups() as $group ) {
			$default = Reminder_Lead_Times::get_default_lead_time( $group );

			$fields[] = array(
				'name'              => $labels[ $group ]['name'],
				'desc'              => $labels[ $group ]['desc'],
				'tip'               => '',
				'id'                => Reminder_Lead_Times::get_lead_time_option_name( $group ),
				'desc_tip'          => true,
				'type'              => 'relative_date_selector',
				// Also the empty-input fallback the unit labels pluralize against (see reminder-timing-labels.js).
				'placeholder'       => $default['number'],
				'default'           => $default,
				'autoload'          => false,
				// Lets the card stylesheet lay the number + unit controls out side by side (see style.scss),
				// and is the selector the live unit re-label module binds to (see reminder-timing-labels.js).
				'row_class'         => 'reminder-timing',
				'custom_attributes' => array( 'data-show-if-checked' => $enabled_id ),
			);

			if ( ! in_array( $group, Reminder_Lead_Times::get_additional_reminder_groups(), true ) ) {
				continue;
			}

			$additional_id = Reminder_Lead_Times::get_additional_reminder_option_name( $group );
			$starting      = Reminder_Lead_Times::get_starting_additional_lead_time( Reminder_Lead_Times::get_lead_time( $group ) );

			$fields[] = array(
				'desc'              => __( 'Send an additional reminder', 'woocommerce-subscriptions' ),
				'id'                => $additional_id,
				'type'              => 'checkbox',
				'class'             => Classic_Renderer::CLASS_HIDE_CHECKBOX_TITLE,
				'default'           => 'no',
				'autoload'          => false,
				'custom_attributes' => array(
					'data-show-if-checked' => $enabled_id,
					// Each group has one: the accessible name says which, after the visible text.
					'aria-label'           => sprintf(
						/* translators: %s: a reminder group's name, such as "Yearly plans". */
						__( 'Send an additional reminder (%s)', 'woocommerce-subscriptions' ),
						$labels[ $group ]['name']
					),
				),
			);

			$fields[] = array(
				'name'              => __( 'Second reminder', 'woocommerce-subscriptions' ),
				'desc'              => __( 'Send an additional reminder before the renewal date.', 'woocommerce-subscriptions' ),
				'tip'               => '',
				'id'                => Reminder_Lead_Times::get_additional_lead_time_option_name( $group ),
				'desc_tip'          => true,
				'type'              => 'relative_date_selector',
				// Empty by default: the starting value depends on the first lead time when the box is ticked, so the
				// settings form works it out then. Storing the empty value (activation on a new store, maybe_seed() on
				// an existing one) keeps the first settings save from adding the option, which would reschedule every
				// subscription's reminders. The placeholder is the hint an emptied field shows, kept current by
				// additional-reminder.js.
				'placeholder'       => $starting['number'],
				'default'           => Reminder_Lead_Times::get_empty_lead_time(),
				'autoload'          => false,
				'row_class'         => 'reminder-timing',
				'custom_attributes' => array(
					'data-show-if-checked'          => $additional_id,
					self::FIRST_LEAD_TIME_ATTRIBUTE => Reminder_Lead_Times::get_lead_time_option_name( $group ),
					'aria-label'                    => sprintf(
						/* translators: %s: a reminder group's name, such as "Yearly plans". */
						__( 'Second reminder (%s)', 'woocommerce-subscriptions' ),
						$labels[ $group ]['name']
					),
				),
			);
		}

		$fields[] = array(
			'id'        => $prefix . '_customer_notifications_lead_time_notice',
			'name'      => __( 'Saving a longer lead time sends reminders right away to subscribers already inside it. No one is reminded twice for the same renewal.', 'woocommerce-subscriptions' ),
			'type'      => self::FIELD_TYPE_NOTICE,
			'show_if'   => $enabled_id,
			'is_option' => false,
		);

		return $fields;
	}

	/**
	 * Render the "Reminder timing" sub-heading row: a label over the lead times, with no field of its own.
	 *
	 * @param array $field Field definition.
	 */
	public static function render_heading( $field ) {
		$field = is_array( $field ) ? $field : array();
		?>
		<tr class="wc-settings-row-reminder-timing-heading"<?php echo self::show_if_attribute( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in show_if_attribute(). ?>>
			<th scope="row" class="titledesc"><?php echo esc_html( (string) ( $field['name'] ?? '' ) ); ?></th>
			<td class="forminp"></td>
		</tr>
		<?php
	}

	/**
	 * Render the info banner row, in the info notice markup the Processing reliability card uses.
	 *
	 * @param array $field Field definition.
	 */
	public static function render_notice( $field ) {
		$field = is_array( $field ) ? $field : array();
		?>
		<tr class="wc-settings-row-reminder-timing-notice"<?php echo self::show_if_attribute( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in show_if_attribute(). ?>>
			<td colspan="2" style="padding-left: 0; padding-right: 0;">
				<div class="components-notice is-info">
					<div class="components-notice__content"><?php echo esc_html( (string) ( $field['name'] ?? '' ) ); ?></div>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * The group labels and descriptions, as the settings show them.
	 *
	 * @return array<string, array{name: string, desc: string}>
	 */
	private static function get_group_labels(): array {
		return array(
			Billing_Frequency::GROUP_YEARLY      => array(
				'name' => __( 'Yearly plans', 'woocommerce-subscriptions' ),
				'desc' => __( 'Plans that bill yearly or less often.', 'woocommerce-subscriptions' ),
			),
			Billing_Frequency::GROUP_MULTI_MONTH => array(
				'name' => __( 'Multi-month plans', 'woocommerce-subscriptions' ),
				'desc' => __( 'Plans that bill between monthly and yearly, such as every 3 or 6 months.', 'woocommerce-subscriptions' ),
			),
			Billing_Frequency::GROUP_MONTHLY     => array(
				'name' => __( 'Monthly and shorter plans', 'woocommerce-subscriptions' ),
				'desc' => __( 'Plans that bill monthly or more often. Daily and every-other-day plans get no reminder.', 'woocommerce-subscriptions' ),
			),
		);
	}

	/**
	 * The `data-show-if-checked` attribute for a display-only row, with a leading space, or an empty string.
	 *
	 * @param array $field Field definition.
	 *
	 * @return string
	 */
	private static function show_if_attribute( array $field ): string {
		if ( empty( $field['show_if'] ) || ! is_string( $field['show_if'] ) ) {
			return '';
		}

		return ' data-show-if-checked="' . esc_attr( $field['show_if'] ) . '"';
	}
}
