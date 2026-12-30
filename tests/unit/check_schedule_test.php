<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

uses(TestCase::class);

/**
 * Polls a recurring schedule and lists the windows in which it was active.
 *
 * The stubbed table row keeps every UPDATE the function makes, as the real
 * table does, so one poll sees the result of the polls before it.
 *
 * @param string $zone     Time zone of the server
 * @param string $start    Local start of the first window
 * @param string $end      Local end of the first window
 * @param int    $interval Recurrence interval in seconds
 * @param string $from     Local time of the first poll
 * @param string $to       Local time of the last poll
 *
 * @return array<int, string> Active windows as 'start - end' in local time
 */
function maint_test_poll_windows(string $zone, string $start, string $end, int $interval, string $from, string $to): array {
	date_default_timezone_set($zone);

	$row = [
		'name'      => 'nightly',
		'mtype'     => 2,
		'stime'     => strtotime($start),
		'etime'     => strtotime($end),
		'minterval' => $interval,
	];

	$windows = [];
	$opened  = null;
	$last    = strtotime($to);

	for ($now = strtotime($from); $now <= $last; $now += 300) {
		$GLOBALS['__test_db_calls'] = [];
		maint_test_queue('db_fetch_row_prepared', $row);

		$active = plugin_maint_check_schedule(3, $now);

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if ($call['fn'] === 'db_execute_prepared') {
				[$row['stime'], $row['etime']] = $call['params'];
			}
		}

		if ($active && $opened === null) {
			$opened = $now;
		} elseif (!$active && $opened !== null) {
			$windows[] = date('m-d H:i', $opened) . ' - ' . date('m-d H:i', $now);
			$opened    = null;
		}
	}

	return $windows;
}

beforeEach(function () {
	$this->loadPluginSource('includes/functions.php');

	$this->zone = date_default_timezone_get();
});

afterEach(function () {
	date_default_timezone_set($this->zone);
	unset($_SESSION['sess_php_tz']);
});

describe('plugin_maint_check_schedule one-time schedules', function () {
	it('returns false when the schedule id does not exist', function () {
		maint_test_queue('db_fetch_row_prepared', []);

		expect(plugin_maint_check_schedule(1))->toBeFalse();
	});

	it('returns true while inside the one-time window', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now - 100,
			'etime' => $now + 100,
		]);

		expect(plugin_maint_check_schedule(1))->toBeTrue();
	});

	it('returns false before the one-time window starts', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now + 100,
			'etime' => $now + 200,
		]);

		expect(plugin_maint_check_schedule(1))->toBeFalse();
	});

	it('returns false after the one-time window ends, without touching the database', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now - 200,
			'etime' => $now - 100,
		]);

		expect(plugin_maint_check_schedule(1))->toBeFalse();

		$updates = array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared');
		expect($updates)->toBeEmpty();
	});

	it('includes the exact start and excludes the exact end of a one-time window', function () {
		$now = time();
		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now,
			'etime' => $now + 3600,
		]);

		expect(plugin_maint_check_schedule(1, $now))->toBeTrue();

		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now - 3600,
			'etime' => $now,
		]);

		expect(plugin_maint_check_schedule(1, $now))->toBeFalse();
	});
});

describe('plugin_maint_check_schedule recurring schedules', function () {
	it('returns true while inside a not-yet-elapsed recurring window, without advancing it', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'nightly',
			'mtype'     => 2,
			'stime'     => $now - 100,
			'etime'     => $now + 100,
			'minterval' => 86400,
		]);

		expect(plugin_maint_check_schedule(3))->toBeTrue();

		$updates = array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared');
		expect($updates)->toBeEmpty();
	});

	it('includes the exact start of a recurring window', function () {
		$now = time();
		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'nightly',
			'mtype'     => 2,
			'stime'     => $now,
			'etime'     => $now + 3600,
			'minterval' => 86400,
		]);

		expect(plugin_maint_check_schedule(3, $now))->toBeTrue();
	});

	it('advances an elapsed recurring window by whole intervals and reports active if it now covers now', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'nightly',
			'mtype'     => 2,
			'stime'     => $now - 90000,
			'etime'     => $now - 3600,
			'minterval' => 86400,
		]);

		expect(plugin_maint_check_schedule(3))->toBeTrue();

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));
		expect($updates)->toHaveCount(1);
		expect($updates[0]['params'][2])->toBe(3);
		expect($updates[0]['params'][0])->toBeGreaterThan($now - 90000);
		expect($GLOBALS['__test_log'])->toHaveCount(1);
		expect($GLOBALS['__test_log'][0])->toContain('Next start');
	});

	it('advances an elapsed recurring window and reports inactive if the next occurrence is still in the future', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'nightly',
			'mtype'     => 2,
			'stime'     => $now - 40,
			'etime'     => $now - 30,
			'minterval' => 86400,
		]);

		expect(plugin_maint_check_schedule(3))->toBeFalse();

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));
		expect($updates)->toHaveCount(1);
	});

	it('refuses to advance and logs a warning when minterval is not a whole day (FIND-004 guard)', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'broken',
			'mtype'     => 2,
			'stime'     => $now - 200,
			'etime'     => $now - 100,
			'minterval' => 86401,
		]);

		expect(plugin_maint_check_schedule(4))->toBeFalse();

		$updates = array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared');
		expect($updates)->toBeEmpty();
		expect($GLOBALS['__test_log'][0])->toContain('WARNING');
	});

	it('refuses to advance and logs a warning when minterval is zero (FIND-004 guard)', function () {
		$now = time();
		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'broken',
			'mtype'     => 2,
			'stime'     => $now - 200,
			'etime'     => $now - 100,
			'minterval' => 0,
		]);

		expect(plugin_maint_check_schedule(4))->toBeFalse();

		$updates = array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared');
		expect($updates)->toBeEmpty();
		expect($GLOBALS['__test_log'])->toHaveCount(1);
		expect($GLOBALS['__test_log'][0])->toContain('WARNING');
		expect($GLOBALS['__test_log'][0])->toContain('invalid recurring interval');
	});

	it('refuses to advance and logs a warning when minterval is negative', function () {
		$now = time();

		maint_test_queue('db_fetch_row_prepared', [
			'name'      => 'broken',
			'mtype'     => 2,
			'stime'     => $now - 200,
			'etime'     => $now - 100,
			'minterval' => -86400,
		]);

		expect(plugin_maint_check_schedule(4))->toBeFalse();

		$updates = array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared');
		expect($updates)->toBeEmpty();
		expect($GLOBALS['__test_log'][0])->toContain('WARNING');
	});
});

describe('plugin_maint_check_schedule across clock changes', function () {
	it('keeps the local start and end of a recurring window', function (string $zone, string $start, string $end, int $interval, string $from, string $to, array $expected) {
		expect(maint_test_poll_windows($zone, $start, $end, $interval, $from, $to))->toBe($expected);
	})->with([
		'spring, window is the skipped hour' => ['America/New_York', '2026-03-06 02:00', '2026-03-06 03:00', 86400, '2026-03-07 00:00', '2026-03-10 12:00',
			['03-07 02:00 - 03-07 03:00', '03-08 03:00 - 03-08 04:00', '03-09 02:00 - 03-09 03:00', '03-10 02:00 - 03-10 03:00']],
		'spring, start in the skipped hour' => ['America/New_York', '2026-03-06 02:00', '2026-03-06 04:00', 86400, '2026-03-07 00:00', '2026-03-10 12:00',
			['03-07 02:00 - 03-07 04:00', '03-08 03:00 - 03-08 04:00', '03-09 02:00 - 03-09 04:00', '03-10 02:00 - 03-10 04:00']],
		'spring, end in the skipped hour' => ['America/New_York', '2026-03-06 01:00', '2026-03-06 02:30', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 01:00 - 03-07 02:30', '03-08 01:00 - 03-08 03:30', '03-09 01:00 - 03-09 02:30']],
		'spring, end at the end of the skipped hour' => ['America/New_York', '2026-03-06 02:30', '2026-03-06 03:00', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 02:30 - 03-07 03:00', '03-08 03:00 - 03-08 03:30', '03-09 02:30 - 03-09 03:00']],
		'spring, start in the middle of the skipped hour' => ['America/New_York', '2026-03-06 02:30', '2026-03-06 03:45', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 02:30 - 03-07 03:45', '03-08 03:00 - 03-08 03:45', '03-09 02:30 - 03-09 03:45']],
		'spring, start near the end of the skipped hour' => ['America/New_York', '2026-03-06 02:55', '2026-03-06 04:00', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 02:55 - 03-07 04:00', '03-08 03:00 - 03-08 04:00', '03-09 02:55 - 03-09 04:00']],
		'spring, start and end in the skipped hour' => ['America/New_York', '2026-03-06 02:15', '2026-03-06 02:45', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 02:15 - 03-07 02:45', '03-08 03:00 - 03-08 03:30', '03-09 02:15 - 03-09 02:45']],
		'spring, start in the skipped half hour, Lord Howe' => ['Australia/Lord_Howe', '2026-10-02 02:15', '2026-10-02 03:00', 86400, '2026-10-03 00:00', '2026-10-05 12:00',
			['10-03 02:15 - 10-03 03:00', '10-04 02:30 - 10-04 03:00', '10-05 02:15 - 10-05 03:00']],
		'spring, start and end in the skipped half hour, Lord Howe' => ['Australia/Lord_Howe', '2026-10-02 02:05', '2026-10-02 02:25', 86400, '2026-10-03 00:00', '2026-10-05 12:00',
			['10-03 02:05 - 10-03 02:25', '10-04 02:30 - 10-04 02:50', '10-05 02:05 - 10-05 02:25']],
		'autumn, half hour change, Lord Howe' => ['Australia/Lord_Howe', '2026-04-03 01:15', '2026-04-03 02:30', 86400, '2026-04-04 00:00', '2026-04-06 12:00',
			['04-04 01:15 - 04-04 02:30', '04-05 01:15 - 04-05 02:30', '04-06 01:15 - 04-06 02:30']],
		'autumn, first window on the day of the change' => ['America/New_York', '2026-11-01 01:30', '2026-11-01 03:00', 86400, '2026-11-01 00:00', '2026-11-03 12:00',
			['11-01 01:30 - 11-01 03:00', '11-02 01:30 - 11-02 03:00', '11-03 01:30 - 11-03 03:00']],
		'autumn, first window on the day of the change, Lord Howe' => ['Australia/Lord_Howe', '2026-04-05 01:45', '2026-04-05 03:00', 86400, '2026-04-05 00:00', '2026-04-07 12:00',
			['04-05 01:45 - 04-05 03:00', '04-06 01:45 - 04-06 03:00', '04-07 01:45 - 04-07 03:00']],
		'spring, over midnight' => ['America/New_York', '2026-03-05 23:00', '2026-03-06 02:30', 86400, '2026-03-06 12:00', '2026-03-09 12:00',
			['03-06 23:00 - 03-07 02:30', '03-07 23:00 - 03-08 03:30', '03-08 23:00 - 03-09 02:30']],
		'spring, London' => ['Europe/London', '2026-03-27 01:00', '2026-03-27 02:00', 86400, '2026-03-28 00:00', '2026-03-30 12:00',
			['03-28 01:00 - 03-28 02:00', '03-29 02:00 - 03-29 03:00', '03-30 01:00 - 03-30 02:00']],
		'spring, weekly, Berlin' => ['Europe/Berlin', '2026-03-15 02:00', '2026-03-15 03:00', 604800, '2026-03-16 00:00', '2026-04-05 12:00',
			['03-22 02:00 - 03-22 03:00', '03-29 03:00 - 03-29 04:00', '04-05 02:00 - 04-05 03:00']],
		'spring, every two weeks' => ['America/New_York', '2026-02-22 02:00', '2026-02-22 04:00', 1209600, '2026-02-23 00:00', '2026-04-05 12:00',
			['03-08 03:00 - 03-08 04:00', '03-22 02:00 - 03-22 04:00', '04-05 02:00 - 04-05 04:00']],
		'spring, half hour change, Lord Howe' => ['Australia/Lord_Howe', '2026-10-02 02:00', '2026-10-02 03:00', 86400, '2026-10-03 00:00', '2026-10-05 12:00',
			['10-03 02:00 - 10-03 03:00', '10-04 02:30 - 10-04 03:00', '10-05 02:00 - 10-05 03:00']],
		'spring, midnight skipped, Santiago' => ['America/Santiago', '2026-09-04 00:00', '2026-09-04 01:00', 86400, '2026-09-04 12:00', '2026-09-07 12:00',
			['09-05 00:00 - 09-05 01:00', '09-06 01:00 - 09-06 02:00', '09-07 00:00 - 09-07 01:00']],
		'autumn, start in the repeated hour' => ['America/New_York', '2026-10-30 01:30', '2026-10-30 03:00', 86400, '2026-10-31 00:00', '2026-11-02 12:00',
			['10-31 01:30 - 10-31 03:00', '11-01 01:30 - 11-01 03:00', '11-02 01:30 - 11-02 03:00']],
		'autumn, over midnight' => ['America/New_York', '2026-10-30 23:00', '2026-10-31 04:00', 86400, '2026-10-31 12:00', '2026-11-03 12:00',
			['10-31 23:00 - 11-01 04:00', '11-01 23:00 - 11-02 04:00', '11-02 23:00 - 11-03 04:00']],
		'autumn, weekly, Berlin' => ['Europe/Berlin', '2026-10-11 02:00', '2026-10-11 03:00', 604800, '2026-10-12 00:00', '2026-11-01 12:00',
			['10-18 02:00 - 10-18 03:00', '10-25 02:00 - 10-25 03:00', '11-01 02:00 - 11-01 03:00']],
		'no clock change' => ['America/Phoenix', '2026-03-06 02:00', '2026-03-06 03:00', 86400, '2026-03-07 00:00', '2026-03-09 12:00',
			['03-07 02:00 - 03-07 03:00', '03-08 02:00 - 03-08 03:00', '03-09 02:00 - 03-09 03:00']],
	]);

	it('opens the repeated hour once and for its full length in autumn', function () {
		date_default_timezone_set('America/New_York');

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-10-31 01:00'), 'etime' => strtotime('2026-10-31 02:00'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);
		plugin_maint_check_schedule(3, strtotime('2026-10-31 12:00'));

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));

		// 01:00 comes first in daylight time; 02:00 exists only in standard time, two hours later.
		expect($updates[0]['params'])->toBe([strtotime('2026-11-01 01:00 EDT'), strtotime('2026-11-01 02:00 EST'), 3]);
	});

	it('opens at the first 01:30 in autumn when the schedule was last advanced in winter', function (string $zone, string $start, string $end, string $first) {
		date_default_timezone_set($zone);

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime($start), 'etime' => strtotime($end), 'minterval' => 86400];
		$now = strtotime($first);

		maint_test_queue('db_fetch_row_prepared', $row);
		expect(plugin_maint_check_schedule(3, $now - 60))->toBeFalse();
		maint_test_queue('db_fetch_row_prepared', $row);
		expect(plugin_maint_check_schedule(3, $now))->toBeTrue();
	})->with([
		'New York'  => ['America/New_York', '2026-01-10 01:30', '2026-01-10 03:00', '2026-11-01 01:30 EDT'],
		'Lord Howe' => ['Australia/Lord_Howe', '2026-06-10 01:45', '2026-06-10 03:00', '2027-04-04 01:45 +11:00'],
		// The time zone data marks the winter time of Ireland as the daylight time.
		'Dublin'    => ['Europe/Dublin', '2026-01-10 01:00', '2026-01-10 03:00', '2026-10-25 01:00 +01:00'],
	]);

	it('keeps the length of a window that starts and ends at the same local time in autumn', function () {
		date_default_timezone_set('America/New_York');

		// One hour from 01:30 daylight time, as the Update Time action sets it.
		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-11-01 01:30 EDT'), 'etime' => strtotime('2026-11-01 01:30 EST'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-11-02 02:15')))->toBeTrue();
	});

	it('does not store the moved window of the day of the change', function () {
		date_default_timezone_set('America/New_York');

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-03-07 02:00'), 'etime' => strtotime('2026-03-07 03:00'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-03-08 03:30')))->toBeTrue();
		expect(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'))->toBeEmpty();
		expect($GLOBALS['__test_log'])->toBeEmpty();
	});

	it('finds the window again after the poller was stopped over the change', function () {
		date_default_timezone_set('America/New_York');

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-01-10 02:00'), 'etime' => strtotime('2026-01-10 03:00'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-05-01 02:30')))->toBeTrue();
	});

	it('advances in the time zone of the server when the page uses the time zone of the browser', function () {
		date_default_timezone_set('Etc/GMT+5');
		$_SESSION['sess_php_tz'] = 'America/New_York';

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-03-08 01:00 EST'), 'etime' => strtotime('2026-03-08 01:30 EST'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);
		plugin_maint_check_schedule(3, strtotime('2026-03-08 12:00 EDT'));

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));
		expect($updates[0]['params'])->toBe([strtotime('2026-03-09 01:00 EDT'), strtotime('2026-03-09 01:30 EDT'), 3]);
	});

	it('uses the current time zone when the saved server time zone is empty or unknown', function (string $saved) {
		date_default_timezone_set('Europe/Berlin');
		$_SESSION['sess_php_tz'] = $saved;

		expect(maint_schedule_timezone()->getName())->toBe('Europe/Berlin');
	})->with(['empty' => [''], 'unknown' => ['Mars/Olympus']]);

	it('stays active at the exact end of a window that the next one continues', function () {
		date_default_timezone_set('UTC');

		$row = ['name' => 'all day', 'mtype' => 2, 'stime' => strtotime('2026-06-01 00:00'), 'etime' => strtotime('2026-06-02 00:00'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-06-02 00:00')))->toBeTrue();

		// Also when the check skipped windows: the one that ends now is over, and the next one starts.
		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-06-05 00:00')))->toBeTrue();
	});

	it('warns about a recurring schedule that has no length', function () {
		date_default_timezone_set('America/New_York');

		$row = ['name' => 'nightly', 'mtype' => 2, 'stime' => strtotime('2026-06-01 03:00'), 'etime' => strtotime('2026-06-01 03:00'), 'minterval' => 86400];

		maint_test_queue('db_fetch_row_prepared', $row);

		expect(plugin_maint_check_schedule(3, strtotime('2026-06-01 12:00')))->toBeFalse();
		expect($GLOBALS['__test_log'])->toHaveCount(1);
		expect($GLOBALS['__test_log'][0])->toContain('WARNING')->toContain('"nightly" (ID 3)')->toContain('does not end after its start');
	});
});

describe('maint_parse_time skipped times', function () {
	it('finds a time that does not exist on the day of the change', function (string $zone, string $value, bool $skipped) {
		date_default_timezone_set($zone);

		expect(maint_parse_time($value)['skipped'])->toBe($skipped);
	})->with([
		'first minute'                    => ['America/New_York', '2026-03-08 02:00', true],
		'last minute'                     => ['America/New_York', '2026-03-08 02:59', true],
		'before it'                       => ['America/New_York', '2026-03-08 01:59', false],
		'after it'                        => ['America/New_York', '2026-03-08 03:00', false],
		'with seconds'                    => ['America/New_York', '2026-03-08 02:30:15', true],
		'the day before'                  => ['America/New_York', '2026-03-07 02:00', false],
		'repeated hour in autumn'         => ['America/New_York', '2026-11-01 01:30', false],
		'half hour, in it'                => ['Australia/Lord_Howe', '2026-10-04 02:15', true],
		'half hour, after it'             => ['Australia/Lord_Howe', '2026-10-04 02:30', false],
		'end of the day as 24:00'         => ['America/New_York', '2026-03-08 24:00', false],
		'24:00 before a skipped midnight' => ['America/Santiago', '2026-09-05 24:00', true],
		'skipped day'                     => ['Pacific/Apia', '2011-12-30 12:00', true],
		'half hour in autumn'             => ['Australia/Lord_Howe', '2026-04-05 01:45', false],
		'midnight'                        => ['America/Santiago', '2026-09-06 00:00', true],
		'date only, midnight'             => ['America/Santiago', '2026-09-06', true],
		'zone without clock changes'      => ['America/Phoenix', '2026-03-08 02:00', false],
		'time with its own zone'          => ['America/New_York', '2026-03-08 02:00 UTC', false],
		'relative time'                   => ['America/New_York', '2026-03-08 01:00 +90 minutes', false],
		'not a date'                      => ['America/New_York', '', false],
	]);
});

describe('maint_parse_time moments', function () {
	it('reads a submitted time', function (string $zone, string $value, int|false $expected) {
		date_default_timezone_set($zone);

		expect(maint_parse_time($value)['time'])->toBe($expected);
	})->with([
		'plain'                         => ['America/New_York', '2026-07-01 02:00', strtotime('2026-07-01 02:00 EDT')],
		'end of the day'                => ['America/New_York', '2026-07-01 24:00', strtotime('2026-07-02 00:00 EDT')],
		'repeated, New York'            => ['America/New_York', '2026-11-01 01:30', strtotime('2026-11-01 01:30 EDT')],
		'repeated, Dublin'              => ['Europe/Dublin', '2026-10-25 01:00', strtotime('2026-10-25 01:00 +01:00')],
		'repeated half hour, Lord Howe' => ['Australia/Lord_Howe', '2026-04-05 01:45', strtotime('2026-04-05 01:45 +11:00')],
		'with its own zone'             => ['America/New_York', '2026-07-01 02:00 UTC', strtotime('2026-07-01 02:00 UTC')],
		'not a date'                    => ['America/New_York', '31.12.2026 25:00', false],
		'empty'                         => ['America/New_York', '', false],
	]);
});

describe('maint_next_window in all time zones', function () {
	it('gives a window its local times and length on the day of every clock change', function () {
		$utc    = new DateTimeZone('UTC');
		$format = 'Y-m-d H:i:s';
		$wrong  = [];
		$cases  = 0;

		foreach (DateTimeZone::listIdentifiers() as $name) {
			$zone = new DateTimeZone($name);

			// Offsets find the changes without the list of transitions that PHP keeps.
			for ($now = 1735689600, $before = $zone->getOffset(new DateTimeImmutable('@' . $now)); $now < 1861920000; $now += 86400, $before = $after) {
				$after = $zone->getOffset(new DateTimeImmutable('@' . ($now + 86400)));

				if ($after === $before) {
					continue;
				}

				for ($change = $now + 900; $zone->getOffset(new DateTimeImmutable('@' . $change)) === $before; $change += 900);

				$jump = $after - $before;

				// Local time at which the skipped or repeated part begins, held as UTC.
				$local = $change + min($before, $after);

				foreach ([-5400, -1800, 0, 900, 1800, 3540, 3600, 7200] as $shift) {
					foreach ([900, 3600, 7200, 86400] as $length) {
						$cases++;
						$wall_start = (new DateTimeImmutable('@' . ($local + $shift)))->setTimezone($utc);
						$wall_end   = $wall_start->modify('+' . $length . ' seconds');
						$start      = new DateTimeImmutable($wall_start->modify('-7 days')->format($format), $zone);
						$end        = new DateTimeImmutable($wall_end->modify('-7 days')->format($format), $zone);
						$window     = maint_next_window($start->getTimestamp(), $end->getTimestamp(), 604800, $end->getTimestamp(), $zone);
						$seconds    = $window['end']->getTimestamp() - $window['start']->getTimestamp();
						$in_gap     = $jump > 0 && $shift >= 0 && $shift < $jump;

						// Only a window that ends after the repeated part and starts before its end is longer, by that part.
						$longest = $jump < 0 && $shift < -$jump && $shift + $length >= -$jump ? $length - $jump : $length;

						if ($seconds <= 0 || $seconds > $longest
							|| ($in_gap && $window['start']->getTimestamp() !== $change)
							|| (!$in_gap && $window['start']->format($format) !== $wall_start->format($format))
							|| ($jump < 0 && $shift >= 0 && $shift < -$jump && $window['start']->getTimestamp() >= $change)) {
							$wrong[] = "$name " . $wall_start->format($format) . " +$length: " . $window['start']->format('c') . ' - ' . $window['end']->format('c');
						}
					}
				}
			}
		}

		expect(array_slice($wrong, 0, 5))->toBe([])
			->and($cases)->toBeGreaterThan(5000);
	});
});
