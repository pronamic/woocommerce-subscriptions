<?php

namespace Automattic\WooCommerce_Subscriptions\Internal\Queue_Management;

/**
 * Counts the queue runs the external trigger endpoint dispatches, for the telemetry snapshot.
 *
 * The count says how often the endpoint is used, where the "enabled" setting only says how often it is switched
 * on. It lives in a non-autoloaded option that is written and read with direct queries, like the dedicated
 * queue's turn counter: an atomic `option_value + 1` keeps overlapping runs from losing increments, and bypassing
 * the Options API keeps a persistent object cache from serving a stale value. Nothing reads the option through
 * `get_option()`.
 *
 * Telemetry collection reads the count and starts it again from zero, so each reported value covers one
 * collection interval and is comparable across stores regardless of when they started counting.
 *
 * @internal This class may be modified, moved or removed in future releases.
 */
class External_Trigger_Run_Counter {

	/**
	 * Option that holds the count.
	 */
	public const OPTION = 'woocommerce_subscriptions_external_trigger_run_count';

	/**
	 * Add one to the count, creating the row on first use.
	 *
	 * @return void
	 */
	public function increment(): void {
		global $wpdb;

		$table = $wpdb->options;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} ( option_name, option_value, autoload ) VALUES ( %s, '1', 'off' ) ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				self::OPTION
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Return the count since the last call and start again from zero.
	 *
	 * The reset subtracts the value that was read rather than writing zero, so a run counted between the read and
	 * the reset is carried into the next interval instead of being lost.
	 *
	 * @return int
	 */
	public function get_count(): int {
		global $wpdb;

		$table = $wpdb->options;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$table} WHERE option_name = %s",
				self::OPTION
			)
		);

		if ( $count > 0 ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET option_value = GREATEST( option_value - %d, 0 ) WHERE option_name = %s",
					$count,
					self::OPTION
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $count;
	}
}
