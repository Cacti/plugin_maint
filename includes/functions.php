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
				if ($sc['etime'] <= $t) {
					// minterval=0 would produce a zero-duration DateInterval and loop forever;
					// a non-whole-day minterval produces a fractional 'PxD' spec that DateInterval
					// rejects with an uncaught exception (FIND-004)
					if ($sc['minterval'] <= 0 || $sc['minterval'] % 86400 !== 0) {
						cacti_log('WARNING: Maintenance schedule "' . $sc['name'] . '" (ID ' . $schedule . ') has invalid recurring interval "' . $sc['minterval']
								   . '" and cannot be advanced. Recurring maintenance will remain inactive until this schedule is corrected.', false, 'MAINT');

						return false;
					}

					$window      = maint_next_window((int) $sc['stime'], (int) $sc['etime'], (int) $sc['minterval'], $t, maint_schedule_timezone());
					$sc['stime'] = $window['start']->getTimestamp();
					$sc['etime'] = $window['end']->getTimestamp();

					// A window that a clock change moved is valid for one day only. Storing it would
					// move every later window too, so the stored one stays until the next regular window.
					if (!$window['moved']) {
						db_execute_prepared('UPDATE plugin_maint_schedules
							SET stime = ?, etime = ?
							WHERE id = ?',
							[$sc['stime'], $sc['etime'], $schedule],
						);

						if ($sc['stime'] >= $sc['etime']) {
							cacti_log('WARNING: Maintenance schedule "' . $sc['name'] . '" (ID ' . $schedule . ') does not end after its start'
								. ' and is never active. Edit the schedule and set its start and end again.', false, 'MAINT');
						} else {
							// format yyyy-mm-dd hh:mm
							cacti_log('INFO: Maintenance schedule "' . $sc['name'] . '" Next start ' . $window['start']->format('Y-m-d H:i')
								. ' End ' . $window['end']->format('Y-m-d H:i'), false, 'MAINT');
						}
					}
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
 * Find the first window of a recurring schedule that has not ended
 *
 * Every window is counted from the given one by whole days of local time, so
 * the start and end keep their hour across a clock change. A clock change in
 * spring skips some local times on its day. A start among them becomes the end
 * of the gap, and an end among them moves by the size of the gap. A window that
 * lies in the gap keeps its length. In autumn the first of two equal local
 * times is used.
 *
 * @param int          $stime     Start of a past window, Unix time
 * @param int          $etime     End of that window, Unix time
 * @param int          $minterval Recurrence interval in seconds, a multiple of 86400
 * @param int          $now       Current Unix time
 * @param DateTimeZone $zone      Time zone of the schedule
 *
 * @return array{start: DateTimeImmutable, end: DateTimeImmutable, moved: bool} The window; moved when a clock change gave it other local times
 */
function maint_next_window(int $stime, int $etime, int $minterval, int $now, DateTimeZone $zone): array {
	// Local date and time as the Unix time that it would have in UTC, so that adding days cannot meet a clock change.
	$first_start = $stime + $zone->getOffset(new DateTimeImmutable('@' . $stime));
	$first_end   = $etime + $zone->getOffset(new DateTimeImmutable('@' . $etime));
	$elapsed     = 0;

	// A window over the repeated hour can end at the local time at which it started.
	$length = $first_end > $first_start ? $first_end - $first_start : max(0, $etime - $stime);

	do {
		$elapsed += $minterval;
		$start = maint_resolve_local_time($first_start + $elapsed, $zone);
		$end   = maint_resolve_local_time($first_end + $elapsed, $zone);
		$moved = $start['change'] !== null || $end['change'] !== null;

		$start_time = $start['change'] ?? $start['time'];
		$end_time   = $end['time'];

		if ($end_time <= $start_time || ($start['change'] !== null && $end['change'] !== null)) {
			$end_time = $start_time + $length;
		}
	} while ($end_time <= $now);

	return [
		'start' => (new DateTimeImmutable('@' . $start_time))->setTimezone($zone),
		'end'   => (new DateTimeImmutable('@' . $end_time))->setTimezone($zone),
		'moved' => $moved,
	];
}

/**
 * Find the moment that has the given local date and time
 *
 * Only the offsets of the zone are used. The choice that PHP makes for a
 * repeated time differs between zones, and its list of clock changes differs
 * between builds.
 *
 * @param int          $local Local date and time, as the Unix time that it would have in UTC
 * @param DateTimeZone $zone  Time zone of that time
 *
 * @return array{time: int, change: int|null} The first such moment. When a clock change skips the local time: the moment
 *                                            that is later by the skipped part, and the moment of the change
 */
function maint_resolve_local_time(int $local, DateTimeZone $zone): array {
	$offset = static fn (int $time): int => $zone->getOffset(new DateTimeImmutable('@' . $time));
	$before = $offset($local - 86400);
	$after  = $offset($local + 86400);

	foreach ([$before, $after] as $candidate) {
		if ($offset($local - $candidate) === $candidate) {
			return ['time' => $local - $candidate, 'change' => null];
		}
	}

	// The change lies between the two readings of the skipped time.
	$low  = $local - $after;
	$high = $local - $before;

	while ($high - $low > 1) {
		$middle = intdiv($low + $high, 2);

		if ($offset($middle) === $before) {
			$low = $middle;
		} else {
			$high = $middle;
		}
	}

	return ['time' => $local - $before, 'change' => $high];
}

/**
 * Read a submitted date and time in the current time zone
 *
 * @param string $value Submitted date and time
 *
 * @return array{time: int|false, skipped: bool} False for a value that is not a date; skipped when a clock change skips that
 *                                               local time, so that it cannot be stored
 */
function maint_parse_time(string $value): array {
	$time  = strtotime($value);
	$parts = date_parse($value);

	// Other forms, such as a time with its own zone, name a moment and not a local time.
	if ($time === false || $parts['year'] === false || $parts['is_localtime'] || isset($parts['relative'])) {
		return ['time' => $time, 'skipped' => false];
	}

	// gmmktime() counts 24:00 as the start of the next day, as strtotime() does.
	$local    = (int) gmmktime((int) $parts['hour'], (int) $parts['minute'], (int) $parts['second'], (int) $parts['month'], (int) $parts['day'], $parts['year']);
	$resolved = maint_resolve_local_time($local, new DateTimeZone(date_default_timezone_get()));

	return ['time' => $resolved['time'], 'skipped' => $resolved['change'] !== null];
}

/**
 * Get the time zone in which recurring schedules advance
 *
 * Cacti can show pages in the time zone of the browser, which it derives from
 * an offset without the clock changes of the server. It keeps the time zone of
 * the server in the session then.
 *
 * @return DateTimeZone The time zone of the server
 */
function maint_schedule_timezone(): DateTimeZone {
	$zone = $_SESSION['sess_php_tz'] ?? '';

	if (is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
		return new DateTimeZone($zone);
	}

	return new DateTimeZone(date_default_timezone_get());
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
