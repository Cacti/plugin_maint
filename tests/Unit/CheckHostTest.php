<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

uses(TestCase::class);

beforeEach(function () {
	$this->loadPluginSource('includes/functions.php');
});

describe('plugin_maint_check_host type dispatch', function () {
	it('queries plugin_maint_hosts with type 1 for a Cacti host', function () {
		maint_test_queue('db_fetch_assoc_prepared', []);

		expect(plugin_maint_check_cacti_host(5))->toBeFalse();

		$call = $GLOBALS['__test_db_calls'][0];
		expect($call['fn'])->toBe('db_fetch_assoc_prepared');
		expect($call['params'])->toBe([1, 5]);
	});

	it('accepts the numeric-string host ID Cacti core actually passes via the is_device_in_maintenance hook', function () {
		maint_test_queue('db_fetch_assoc_prepared', []);

		expect(plugin_maint_check_cacti_host('5'))->toBeFalse();

		$call = $GLOBALS['__test_db_calls'][0];
		expect($call['params'])->toBe([1, 5]);
	});

	it('queries plugin_maint_hosts with type 2 for a WebSeer URL', function () {
		maint_test_queue('db_fetch_assoc_prepared', []);

		expect(plugin_maint_check_webseer_url(7))->toBeFalse();

		$call = $GLOBALS['__test_db_calls'][0];
		expect($call['params'])->toBe([2, 7]);
	});

	it('queries plugin_maint_hosts with type 3 for a Servcheck test', function () {
		maint_test_queue('db_fetch_assoc_prepared', []);

		expect(plugin_maint_check_servcheck_test(9))->toBeFalse();

		$call = $GLOBALS['__test_db_calls'][0];
		expect($call['params'])->toBe([3, 9]);
	});

	it('returns false when no schedules are associated with the host', function () {
		maint_test_queue('db_fetch_assoc_prepared', []);

		expect(plugin_maint_check_host(1, 5))->toBeFalse();
	});

	it('returns true as soon as one associated schedule is currently active', function () {
		$now = time();

		maint_test_queue('db_fetch_assoc_prepared', [
			['schedule' => '42'],
		]);
		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now - 100,
			'etime' => $now + 100,
		]);

		expect(plugin_maint_check_host(1, 5))->toBeTrue();
	});

	it('returns false when the only associated schedule is not currently active', function () {
		$now = time();

		maint_test_queue('db_fetch_assoc_prepared', [
			['schedule' => '42'],
		]);
		maint_test_queue('db_fetch_row_prepared', [
			'mtype' => 1,
			'stime' => $now + 100,
			'etime' => $now + 200,
		]);

		expect(plugin_maint_check_host(1, 5))->toBeFalse();
	});
});

describe('request guards for maint.php', function () {
	afterEach(function () {
		unset($_SERVER['REQUEST_METHOD']);
	});

	it('treats only a POST as a state-changing request', function (?string $method, bool $expected) {
		unset($_SERVER['REQUEST_METHOD']);

		if ($method !== null) {
			$_SERVER['REQUEST_METHOD'] = $method;
		}

		expect(maint_request_is_post())->toBe($expected);
	})->with([
		'POST'    => ['POST', true],
		'GET'     => ['GET', false],
		'HEAD'    => ['HEAD', false],
		'missing' => [null, false],
	]);

	it('drops the wildcard id 0 and anything that is not a positive id', function () {
		expect(maint_filter_object_ids(['0', 0, '7', 9, '7', '-1', '1.5', ' 3', '', true]))->toBe([7, 9]);
	});

	it('returns no ids for a selection that is not a list', function () {
		expect(maint_filter_object_ids(false))->toBe([]);
		expect(maint_filter_object_ids('7'))->toBe([]);
	});

	it('accepts only the schedule types and intervals the edit form offers', function (int $mtype, int $minterval, bool $expected) {
		expect(maint_valid_schedule_timing($mtype, $minterval))->toBe($expected);
	})->with([
		'one time'             => [1, 0, true],
		'daily'                => [2, 86400, true],
		'weekly'               => [2, 604800, true],
		'recurring, undefined' => [2, 0, false],
		'recurring, hourly'    => [2, 3600, false],
		'unknown type'         => [3, 86400, false],
	]);
});