<?php
/**
 * Reminder lead times by billing-frequency group, and the optional additional reminder.
 *
 * @package WooCommerce Subscriptions
 */

namespace Automattic\WooCommerce_Subscriptions\Internal\Notifications;

use Automattic\WooCommerce_Subscriptions\Internal\Compliance\Billing_Frequency;
use WC_Admin_Settings;
use WC_Subscriptions_Admin;
use WC_Subscriptions_Email_Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, defaults, seeds and validates the reminder lead-time settings.
 *
 * Each billing-frequency group ({@see Billing_Frequency}) has its own lead time: how long before a renewal, a free
 * trial's end or an expiration the reminder is sent. The yearly and multi-month groups can also send an additional
 * renewal reminder, closer to the renewal, with its own lead time.
 *
 * The monthly group keeps the original single "Reminder timing" option, in its original shape, so a store that rolls
 * back to a version without groups still reads it as its one lead time. Daily and every-other-day plans (the 'none'
 * group) get no reminder, and are read as monthly here if asked.
 *
 * A lead time is stored the way WooCommerce's `relative_date_selector` field saves it: `[ 'number' => 3, 'unit' =>
 * 'days' ]`, with the unit one of days, weeks, months or years.
 *
 * @internal This class may be modified, moved or removed in future releases.
 * @since 9.6.0
 */
class Reminder_Lead_Times {

	/**
	 * Set once the lead times have been seeded: `new_store` or `existing_store`.
	 *
	 * @var string
	 */
	public const SEEDED_OPTION = 'woocommerce_subscriptions_reminder_lead_times_seeded';

	/**
	 * The slot of the first (or only) reminder for a date.
	 *
	 * @var string
	 */
	public const SLOT_FIRST = 'first';

	/**
	 * The slot of the additional renewal reminder.
	 *
	 * @var string
	 */
	public const SLOT_ADDITIONAL = 'additional';

	/**
	 * Lead time a new store starts with in the yearly and multi-month groups, in days.
	 *
	 * @var int
	 */
	private const LONG_GROUP_DEFAULT_DAYS = 30;

	/**
	 * Lead time a new store starts with in the monthly group, in days. The original single setting's default.
	 *
	 * @var int
	 */
	private const MONTHLY_DEFAULT_DAYS = 3;

	/**
	 * The additional reminder's starting value when the first lead time is at least LONG_GROUP_DEFAULT_DAYS days.
	 *
	 * @var int
	 */
	private const ADDITIONAL_STARTING_DAYS = 15;

	/**
	 * Whether this request has already shown the reminder order error, so a save refused by several fields shows it
	 * once.
	 *
	 * @var bool
	 */
	private static $order_error_added = false;

	/**
	 * Seconds in each lead-time unit. The same lengths the scheduler has always used.
	 *
	 * @var array<string, int>
	 */
	private const UNIT_SECONDS = array(
		'days'   => DAY_IN_SECONDS,
		'weeks'  => WEEK_IN_SECONDS,
		'months' => MONTH_IN_SECONDS,
		'years'  => YEAR_IN_SECONDS,
	);

	/**
	 * The groups that have a lead time setting, in the order the settings show them.
	 *
	 * @return string[]
	 */
	public static function get_groups(): array {
		return array( Billing_Frequency::GROUP_YEARLY, Billing_Frequency::GROUP_MULTI_MONTH, Billing_Frequency::GROUP_MONTHLY );
	}

	/**
	 * The groups that can send an additional renewal reminder.
	 *
	 * @return string[]
	 */
	public static function get_additional_reminder_groups(): array {
		return array( Billing_Frequency::GROUP_YEARLY, Billing_Frequency::GROUP_MULTI_MONTH );
	}

	/**
	 * Name of the option holding a group's lead time.
	 *
	 * The monthly group uses the original "Reminder timing" option. Any group without its own setting reads that too.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return string
	 */
	public static function get_lead_time_option_name( string $group ): string {
		$monthly_option = WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$offset_setting_string;

		return self::is_long_group( $group ) ? $monthly_option . '_' . $group : $monthly_option;
	}

	/**
	 * Name of the option holding whether a group sends the additional reminder (`yes` or `no`).
	 *
	 * @param string $group Billing_Frequency::GROUP_YEARLY or GROUP_MULTI_MONTH.
	 *
	 * @return string
	 */
	public static function get_additional_reminder_option_name( string $group ): string {
		return WC_Subscriptions_Admin::$option_prefix . '_customer_notifications_additional_reminder_' . $group;
	}

	/**
	 * Name of the option holding a group's additional reminder lead time.
	 *
	 * @param string $group Billing_Frequency::GROUP_YEARLY or GROUP_MULTI_MONTH.
	 *
	 * @return string
	 */
	public static function get_additional_lead_time_option_name( string $group ): string {
		return WC_Subscriptions_Admin::$option_prefix . '_customer_notifications_additional_offset_' . $group;
	}

	/**
	 * Names of the options this class adds. Saving any of them changes when reminders are sent.
	 *
	 * The original "Reminder timing" option and the "Send reminder emails" switch are not included.
	 *
	 * @return string[]
	 */
	public static function get_added_option_names(): array {
		$names = array();

		foreach ( self::get_additional_reminder_groups() as $group ) {
			$names[] = self::get_lead_time_option_name( $group );
			$names[] = self::get_additional_reminder_option_name( $group );
			$names[] = self::get_additional_lead_time_option_name( $group );
		}

		return $names;
	}

	/**
	 * The lead time a new store starts with for a group: 30 days for yearly and multi-month plans, 3 days otherwise.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return array{number: string, unit: string}
	 */
	public static function get_default_lead_time( string $group ): array {
		return array(
			'number' => (string) ( self::is_long_group( $group ) ? self::LONG_GROUP_DEFAULT_DAYS : self::MONTHLY_DEFAULT_DAYS ),
			'unit'   => 'days',
		);
	}

	/**
	 * A group's lead time, as saved. The group's default when nothing usable is saved.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return array{number: int|string, unit: string}
	 */
	public static function get_lead_time( string $group ): array {
		$saved = get_option( self::get_lead_time_option_name( $group ) );

		return self::is_valid_lead_time( $saved ) ? self::normalize( $saved ) : self::get_default_lead_time( $group );
	}

	/**
	 * A group's lead time in seconds.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return int
	 */
	public static function get_lead_time_in_seconds( string $group ): int {
		return self::to_seconds( self::get_lead_time( $group ) );
	}

	/**
	 * Whether a group has the additional reminder turned on.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return bool
	 */
	public static function is_additional_reminder_enabled( string $group ): bool {
		if ( ! in_array( $group, self::get_additional_reminder_groups(), true ) ) {
			return false;
		}

		return 'yes' === get_option( self::get_additional_reminder_option_name( $group ), 'no' );
	}

	/**
	 * A group's additional reminder lead time, as saved.
	 *
	 * When nothing usable is saved, the starting value worked out from the group's first lead time. The settings form
	 * works that out itself when the box is ticked; this is for a field left empty or a value set some other way.
	 *
	 * @param string $group Billing_Frequency::GROUP_YEARLY or GROUP_MULTI_MONTH.
	 *
	 * @return array{number: int|string, unit: string}
	 */
	public static function get_additional_lead_time( string $group ): array {
		$saved = get_option( self::get_additional_lead_time_option_name( $group ) );

		return self::is_valid_lead_time( $saved ) ? self::normalize( $saved ) : self::get_starting_additional_lead_time( self::get_lead_time( $group ) );
	}

	/**
	 * A group's additional reminder lead time in seconds, when the group sends one.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return int|null Null when the group has no additional reminder or has it turned off.
	 */
	public static function get_additional_lead_time_in_seconds( string $group ): ?int {
		if ( ! self::is_additional_reminder_enabled( $group ) ) {
			return null;
		}

		return self::to_seconds( self::get_additional_lead_time( $group ) );
	}

	/**
	 * The additional reminder's starting value for a first lead time.
	 *
	 * 15 days when the first lead time is 30 days or more. Otherwise half of it, rounded down to whole days, and never
	 * less than 1 day. client/settings-classic/additional-reminder.js applies the same rule in the settings form.
	 *
	 * @param mixed $first_lead_time The group's first lead time.
	 *
	 * @return array{number: string, unit: string}
	 */
	public static function get_starting_additional_lead_time( $first_lead_time ): array {
		$first_days = self::is_valid_lead_time( $first_lead_time ) ? intdiv( self::to_seconds( $first_lead_time ), DAY_IN_SECONDS ) : self::LONG_GROUP_DEFAULT_DAYS;
		$days       = $first_days >= self::LONG_GROUP_DEFAULT_DAYS ? self::ADDITIONAL_STARTING_DAYS : max( 1, intdiv( $first_days, 2 ) );

		return array(
			'number' => (string) $days,
			'unit'   => 'days',
		);
	}

	/**
	 * Convert a lead time to seconds.
	 *
	 * An unusable lead time counts as 3 days, which the scheduler has always used for an unusable "Reminder timing"
	 * value.
	 *
	 * @param mixed $lead_time A lead time.
	 *
	 * @return int
	 */
	public static function to_seconds( $lead_time ): int {
		if ( ! self::is_valid_lead_time( $lead_time ) ) {
			return 3 * DAY_IN_SECONDS;
		}

		return absint( $lead_time['number'] ) * self::UNIT_SECONDS[ $lead_time['unit'] ];
	}

	/**
	 * Whether a value is a usable lead time: an array with a known unit and a numeric number whose whole-number size
	 * is 1 or more.
	 *
	 * The number is read the way WooCommerce stores it, through absint(): '-3' counts as 3 and '2.5' as 2. The
	 * settings form (additional-reminder.js toDays()) is stricter and accepts whole numbers of 1 or more only.
	 *
	 * @param mixed $lead_time Value to check.
	 *
	 * @return bool
	 */
	public static function is_valid_lead_time( $lead_time ): bool {
		return is_array( $lead_time )
			&& isset( $lead_time['number'], $lead_time['unit'] )
			&& is_scalar( $lead_time['number'] )
			&& is_numeric( $lead_time['number'] )
			&& absint( $lead_time['number'] ) >= 1
			&& is_string( $lead_time['unit'] )
			&& isset( self::UNIT_SECONDS[ $lead_time['unit'] ] );
	}

	/**
	 * The value an empty lead-time field saves: no number, in days.
	 *
	 * @return array{number: string, unit: string}
	 */
	public static function get_empty_lead_time(): array {
		return array(
			'number' => '',
			'unit'   => 'days',
		);
	}

	/**
	 * Seed the yearly and multi-month reminder settings, once per site.
	 *
	 * An existing store starts every group at its current "Reminder timing", so nothing it sends changes until the
	 * merchant changes a lead time. Its additional reminders start off, with an empty lead time. A new store writes nothing here: activation writes the 30-day field defaults with
	 * the other default settings, and writing a setting before that would make activation skip all the defaults (see
	 * WC_Subscriptions_Admin::has_settings()).
	 *
	 * Called while the plugin loads, before activation runs on a first install (see
	 * {@see Notification_Defaults::is_new_store()}), and before the hooks that reschedule reminders when these
	 * options change are added: seeding changes no store's reminders.
	 *
	 * @since 9.6.0
	 */
	public static function maybe_seed(): void {
		if ( false !== get_option( self::SEEDED_OPTION ) ) {
			return;
		}

		$is_new_store = Notification_Defaults::is_new_store();

		if ( ! $is_new_store ) {
			$current = get_option( self::get_lead_time_option_name( Billing_Frequency::GROUP_MONTHLY ) );
			$current = self::is_valid_lead_time( $current ) ? self::normalize( $current ) : self::get_default_lead_time( Billing_Frequency::GROUP_MONTHLY );

			foreach ( self::get_additional_reminder_groups() as $group ) {
				// add_option() leaves a value that is already there alone. The additional reminder's options get the
				// values the settings form saves while it is off, so the first save after updating changes no option
				// and reschedules nothing.
				add_option( self::get_lead_time_option_name( $group ), $current, '', false );
				add_option( self::get_additional_reminder_option_name( $group ), 'no', '', false );
				add_option( self::get_additional_lead_time_option_name( $group ), self::get_empty_lead_time(), '', false );
			}
		}

		update_option( self::SEEDED_OPTION, $is_new_store ? 'new_store' : 'existing_store', true );
	}

	/**
	 * Keep a group's first and second reminder in order as the settings are saved.
	 *
	 * Hooked to `woocommerce_admin_settings_sanitize_option_{option}` for the first lead time, the "Send an additional
	 * reminder" checkbox and the additional lead time of the yearly and multi-month groups. Each works out the pair the
	 * save would leave behind (what is being saved for this option, what the form posts for the others, or what is
	 * saved already when the form isn't the source). While reminders and the additional reminder are both on:
	 * - an empty additional lead time is read as the starting value, worked out from the first lead time;
	 * - if the additional reminder would not be closer to the renewal than the first, each of the three refuses its own
	 *   change and keeps what was saved, and the form shows "The second reminder must be sent after the first
	 *   reminder." once. With a first lead time of 1 day no additional reminder in days can be closer, so even the
	 *   starting value is refused.
	 *
	 * WooCommerce's REST settings API skips relative date fields, so of these it can only change the checkbox; a
	 * refused change there is not saved, but REST shows no error, so it is logged.
	 *
	 * @param mixed $value  The sanitized value.
	 * @param mixed $option The setting's field definition.
	 *
	 * @return mixed The value to save, or null to save nothing.
	 */
	public static function sanitize_reminder_pair_option( $value, $option = array() ) {
		$option_id = is_array( $option ) && isset( $option['id'] ) && is_string( $option['id'] ) ? $option['id'] : '';
		$group     = null;
		$role      = null;

		foreach ( self::get_additional_reminder_groups() as $candidate ) {
			$roles = array(
				self::get_lead_time_option_name( $candidate )            => 'first',
				self::get_additional_reminder_option_name( $candidate )  => 'enabled',
				self::get_additional_lead_time_option_name( $candidate ) => 'additional',
			);

			if ( isset( $roles[ $option_id ] ) ) {
				$group = $candidate;
				$role  = $roles[ $option_id ];
				break;
			}
		}

		if ( null === $group ) {
			return $value;
		}

		$pair = self::get_submitted_group_settings( $group );

		if ( 'first' === $role ) {
			$pair['first'] = self::is_valid_lead_time( $value ) ? $value : self::get_default_lead_time( $group );
		} elseif ( 'enabled' === $role ) {
			$pair['enabled'] = $pair['reminders_on'] && is_scalar( $value ) && wc_string_to_bool( (string) $value );
		} else {
			$pair['additional'] = $value;
		}

		if ( ! $pair['enabled'] ) {
			return $value;
		}

		$additional = self::is_valid_lead_time( $pair['additional'] ) ? $pair['additional'] : self::get_starting_additional_lead_time( $pair['first'] );

		if ( self::to_seconds( $additional ) < self::to_seconds( $pair['first'] ) ) {
			return 'additional' === $role ? $additional : $value;
		}

		if ( ! $pair['from_form'] ) {
			// WooCommerce's REST settings API echoes the requested value back even when it isn't saved.
			wc_get_logger()->warning(
				sprintf( 'Refused to save %s: the second reminder would not be sent after the first reminder.', $option_id ),
				array( 'source' => 'woocommerce-subscriptions' )
			);
		}

		if ( ! self::$order_error_added && class_exists( 'WC_Admin_Settings' ) ) {
			WC_Admin_Settings::add_error( __( 'The second reminder must be sent after the first reminder.', 'woocommerce-subscriptions' ) );
			self::$order_error_added = true;
		}

		$saved = get_option( $option_id );

		return false === $saved ? null : $saved;
	}

	/**
	 * A group's reminder settings in the save under way.
	 *
	 * The settings form posts every lead time with every save, and posts a checkbox only when ticked. The additional
	 * reminder counts as on only while reminders are on too: its row is hidden otherwise. A save that doesn't post the
	 * group's first lead time (WooCommerce's REST settings API, or a direct call to WC_Admin_Settings::save_fields()
	 * with its own data) is read from the saved settings instead.
	 *
	 * @param string $group Billing_Frequency::GROUP_YEARLY or GROUP_MULTI_MONTH.
	 *
	 * @return array{reminders_on: bool, enabled: bool, first: array, additional: mixed, from_form: bool} Whether
	 *     reminders are on, whether the additional reminder is on (only while reminders are), the first lead time,
	 *     the additional lead time as given (it may be empty), and whether these came from the settings form.
	 */
	private static function get_submitted_group_settings( string $group ): array {
		$first_key      = self::get_lead_time_option_name( $group );
		$enabled_key    = self::get_additional_reminder_option_name( $group );
		$additional_key = self::get_additional_lead_time_option_name( $group );
		$reminders_key  = WC_Subscriptions_Admin::$option_prefix . WC_Subscriptions_Email_Notifications::$switch_setting_string;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC_Admin_Settings::save() checks the settings nonce before options are sanitized.
		if ( isset( $_POST[ $first_key ] ) && is_array( $_POST[ $first_key ] ) ) {
			$reminders_on = self::is_posted_checkbox_ticked( $reminders_key );
			$first        = wc_parse_relative_date_option( wc_clean( wp_unslash( $_POST[ $first_key ] ) ) );
			$additional   = isset( $_POST[ $additional_key ] ) && is_array( $_POST[ $additional_key ] ) ? wc_parse_relative_date_option( wc_clean( wp_unslash( $_POST[ $additional_key ] ) ) ) : null;

			return array(
				'reminders_on' => $reminders_on,
				'enabled'      => $reminders_on && self::is_posted_checkbox_ticked( $enabled_key ),
				'first'        => self::is_valid_lead_time( $first ) ? $first : self::get_default_lead_time( $group ),
				'additional'   => $additional,
				'from_form'    => true,
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$reminders_on = 'yes' === get_option( $reminders_key );

		return array(
			'reminders_on' => $reminders_on,
			'enabled'      => $reminders_on && self::is_additional_reminder_enabled( $group ),
			'first'        => self::get_lead_time( $group ),
			'additional'   => get_option( $additional_key ),
			'from_form'    => false,
		);
	}

	/**
	 * Whether the settings form posted a checkbox as ticked.
	 *
	 * @param string $key The checkbox's field name.
	 *
	 * @return bool
	 */
	private static function is_posted_checkbox_ticked( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See get_submitted_group_settings().
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) && wc_string_to_bool( wc_clean( wp_unslash( $_POST[ $key ] ) ) );
	}

	/**
	 * Whether a group has its own lead time setting, apart from the original one.
	 *
	 * @param string $group A Billing_Frequency::GROUP_* value.
	 *
	 * @return bool
	 */
	private static function is_long_group( string $group ): bool {
		return in_array( $group, self::get_additional_reminder_groups(), true );
	}

	/**
	 * Keep only the number and unit of a valid lead time.
	 *
	 * @param array $lead_time A valid lead time.
	 *
	 * @return array{number: int, unit: string}
	 */
	private static function normalize( array $lead_time ): array {
		return array(
			'number' => absint( $lead_time['number'] ),
			'unit'   => $lead_time['unit'],
		);
	}
}
