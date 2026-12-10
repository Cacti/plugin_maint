<?php

declare(strict_types = 1);

/*
 ex: set tabstop=4 shiftwidth=4 autoindent:
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Check if a Cacti host is in maintenance
 *
 * This is called via the 'is_device_in_maintenance' hook.
 *
 * Cacti core invokes this with $device['id'] pulled straight from a
 * database row, which arrives as a numeric string rather than an int.
 * Under this file's strict_types=1, an `int $host` parameter would raise
 * a TypeError before maintenance checks from the poller/SNMP path ever
 * ran, so the hook entry point stays untyped and casts explicitly.
 *
 * @param mixed $host Host ID to check
 *
 * @return bool True if host is in active maintenance, false otherwise
 */
function plugin_maint_check_cacti_host($host): bool {
	return plugin_maint_check_host(1, (int) $host);
}

/**
 * Check if a WebSeer URL is in maintenance
 *
 * This is a cross-plugin API function called directly by plugin_webseer
 * (which is not a Cacti hook point) to suppress alerting/checks for a
 * URL while it has an active maintenance schedule.
 *
 * @param int $host WebSeer URL ID to check
 *
 * @return bool True if URL is in active maintenance, false otherwise
 */
function plugin_maint_check_webseer_url(int $host): bool {
	return plugin_maint_check_host(2, $host);
}

/**
 * Check if a Servcheck test is in maintenance
 *
 * This is a cross-plugin API function called directly by plugin_servcheck
 * (which is not a Cacti hook point) to suppress alerting/checks for a
 * test while it has an active maintenance schedule.
 *
 * @param int $host Servcheck test ID to check
 *
 * @return bool True if test is in active maintenance, false otherwise
 */
function plugin_maint_check_servcheck_test(int $host): bool {
	return plugin_maint_check_host(3, $host);
}

/**
 * Check if a host is in maintenance based on type
 *
 * Called from plugin_maint_check_cacti_host(),
 * plugin_maint_check_webseer_url(), and plugin_maint_check_servcheck_test()
 * to look up and evaluate any maintenance schedules matching the given
 * type/host (or a type-wide schedule with host = 0).
 *
 * @param int $type Host type (1=Cacti host, 2=WebSeer URL, 3=Servcheck test)
 * @param int $host Host/URL/Test ID to check
 *
 * @return bool True if host is in active maintenance schedule, false otherwise
 */
function plugin_maint_check_host(int $type, int $host): bool {
	$schedules = db_fetch_assoc_prepared('SELECT *
		FROM plugin_maint_hosts
		WHERE TYPE = ?
		AND (host = ? OR host = 0)',
		[$type, $host],
	);

	if (!empty($schedules)) {
		foreach ($schedules as $s) {
			if (plugin_maint_check_schedule((int) $s['schedule'])) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Check if a maintenance schedule is currently active
 *
 * Handles both one-time and recurring schedules.
 * For recurring schedules that have passed, automatically calculates
 * and updates the next occurrence.
 *
 * @param int      $schedule Schedule ID to check
 * @param int|null $now      Current Unix time; defaults to the system clock
 *
 * @return bool True if schedule is active now, false otherwise
 */
function plugin_maint_check_schedule(int $schedule, ?int $now = null): bool {
	$sc = db_fetch_row_prepared('SELECT *
		FROM plugin_maint_schedules
		WHERE enabled = \'on\' AND id = ?',
		[$schedule],
	);

	if (is_array($sc) && !empty($sc)) {
		$t = $now ?? time();

		switch ($sc['mtype']) {
			case 1:
				if ($t >= $sc['stime'] && $t < $sc['etime']) {
					return true;
				}

				break;
			case 2: // Recurring
				// past, calculate next
				if ($sc['etime'] < $t) {
					// minterval=0 would produce a zero-duration DateInterval and loop forever;
					// a non-whole-day minterval produces a fractional 'PxD' spec that DateInterval
					// rejects with an uncaught exception (FIND-004)
					if ($sc['minterval'] <= 0 || $sc['minterval'] % 86400 !== 0) {
						cacti_log('WARNING: Maintenance schedule "' . $sc['name'] . '" (ID ' . $schedule . ') has invalid recurring interval "' . $sc['minterval']
								   . '" and cannot be advanced. Recurring maintenance will remain inactive until this schedule is corrected.', false, 'MAINT');

						return false;
					}

					// convert start and end to local so that hour stays same for add days across daylight saving time change
					$starttimelocal = (new DateTime('@' . strval($sc['stime'])))->setTimezone(new DateTimeZone(date_default_timezone_get()));
					$endtimelocal   = (new DateTime('@' . strval($sc['etime'])))->setTimezone(new DateTimeZone(date_default_timezone_get()));
					$nowtime        = new DateTime('@' . strval($t));
					// add interval days
					$addday = new DateInterval('P' . strval($sc['minterval'] / 86400) . 'D');

					while ($endtimelocal < $nowtime) {
						$starttimelocal = $starttimelocal->add($addday);
						$endtimelocal   = $endtimelocal->add($addday);
					}

					$sc['stime'] = $starttimelocal->getTimestamp();
					$sc['etime'] = $endtimelocal->getTimestamp();
					// save next interval so not need to recalculate
					db_execute_prepared('UPDATE plugin_maint_schedules
						SET stime = ?, etime = ?
						WHERE id = ?',
						[$sc['stime'], $sc['etime'], $schedule],
					);
					// format yyyy-mm-dd hh:mm
					cacti_log('INFO: Maintenance schedule "' . $sc['name'] . '" Next start ' . $starttimelocal->format('Y-m-d H:i')
							   . ' End ' . $endtimelocal->format('Y-m-d H:i'), false, 'MAINT');
				}

				if ($t >= $sc['stime'] && $t < $sc['etime']) {
					return true;
				}

				break;
		}
	}

	return false;
}

/**
 * Check whether the current request is a POST
 *
 * Cacti's csrf-magic only verifies the token on POST, so every entry point
 * that changes a schedule or its associations must refuse other methods.
 *
 * @return bool True for a POST request, false otherwise
 */
function maint_request_is_post(): bool {
	return isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
}

/**
 * Reduce a selection to positive integer object ids
 *
 * Id 0 is the type-wide wildcard that plugin_maint_check_host() matches for
 * every object, so a request must never be able to associate it.
 *
 * @param mixed $items Selection from sanitize_unserialize_selected_items()
 *
 * @return array<int, int> Unique positive ids, in their original order
 */
function maint_filter_object_ids($items): array {
	$ids = [];

	if (!is_array($items)) {
		return $ids;
	}

	foreach ($items as $item) {
		if ((is_int($item) || (is_string($item) && ctype_digit($item))) && (int) $item > 0) {
			$ids[(int) $item] = (int) $item;
		}
	}

	return array_values($ids);
}

/**
 * Check a schedule type and recurrence interval pair
 *
 * A one time schedule (type 1) ignores the interval; a recurring schedule
 * (type 2) must repeat every day or every week.
 *
 * @param int $mtype     Schedule type
 * @param int $minterval Recurrence interval in seconds
 *
 * @return bool True when the pair can be saved, false otherwise
 */
function maint_valid_schedule_timing(int $mtype, int $minterval): bool {
	if ($mtype === 1) {
		return true;
	}

	return $mtype === 2 && ($minterval === 86400 || $minterval === 604800);
}
