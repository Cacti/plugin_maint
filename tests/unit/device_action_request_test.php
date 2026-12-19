<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the host.php device actions in setup.php: request values
 * come through the core request helpers, a GET changes nothing, and a user
 * without the Maintenance Schedules realm can neither see nor run the actions.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']     = [];
	$GLOBALS['__test_stub_queue']   = [];
	$GLOBALS['__test_messages']     = [];
	$GLOBALS['__test_realm_checks'] = [];

	$_REQUEST = [];
	$_POST    = [];

	$_SERVER['REQUEST_METHOD'] = 'POST';
});

afterEach(function () {
	$_REQUEST = [];
	$_POST    = [];

	unset($_SERVER['REQUEST_METHOD']);
});

/**
 * Sets request fields the way PHP does for a form POST.
 *
 * @param array<string, string> $fields
 *
 * @return void
 */
function maint_unit_post(array $fields) {
	$_POST    = $fields;
	$_REQUEST = $fields;
}

/**
 * @param string $fn
 *
 * @return array<int, array<string, mixed>>
 */
function maint_unit_calls($fn) {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($fn) {
		return $call['fn'] === $fn;
	}));
}

describe('quick maintenance action', function () {
	it('stores the posted name, type and interval and links the selected devices', function () {
		maint_unit_post([
			'maint_schedule_name' => "  Patch 'core' ; night  ",
			'maint_mtype'         => '2',
			'maint_minterval'     => '604800',
			'selected_items'      => serialize(['7', '9']),
		]);
		maint_test_queue('db_fetch_insert_id', 42);

		expect(maint_device_action_execute('maint'))->toBeTrue();

		$insert = maint_unit_calls('db_execute_prepared')[0];

		expect($insert['sql'])->toContain('INSERT INTO plugin_maint_schedules');
		expect($insert['params'][0])->toBe("Patch 'core' ; night");
		expect($insert['params'][1])->toBe(2);
		expect($insert['params'][4])->toBe(604800);

		$links = array_slice(maint_unit_calls('db_execute_prepared'), 1);

		expect(array_column($links, 'params'))->toBe([[7, 42], [9, 42]]);
		expect($GLOBALS['__test_messages'][0]['id'])->toBe('maint_created');
	});

	it('falls back to the default name, a one time window and no devices', function () {
		maint_test_queue('db_fetch_insert_id', 5);

		expect(maint_device_action_execute('maint'))->toBeTrue();

		$calls = maint_unit_calls('db_execute_prepared');

		expect($calls)->toHaveCount(1);
		expect($calls[0]['params'][0])->toBe('Quick Maintenance');
		expect($calls[0]['params'][1])->toBe(1);
		expect($calls[0]['params'][4])->toBe(0);
	});

	it('uses the default name for a blank name and a day for an unknown interval', function () {
		maint_unit_post([
			'maint_schedule_name' => '   ',
			'maint_mtype'         => '2',
			'maint_minterval'     => '60',
		]);

		maint_device_action_execute('maint');

		$params = maint_unit_calls('db_execute_prepared')[0]['params'];

		expect($params[0])->toBe('Quick Maintenance');
		expect($params[4])->toBe(86400);
	});

	it('uses a day when a recurring window has no interval', function () {
		maint_unit_post(['maint_mtype' => '2']);

		maint_device_action_execute('maint');

		expect(maint_unit_calls('db_execute_prepared')[0]['params'][4])->toBe(86400);
	});

	it('ignores the interval of a one time window', function () {
		maint_unit_post(['maint_mtype' => '1', 'maint_minterval' => '604800']);

		maint_device_action_execute('maint');

		expect(maint_unit_calls('db_execute_prepared')[0]['params'][4])->toBe(0);
	});

	it('stops on a non-numeric schedule type before writing anything', function () {
		maint_unit_post(['maint_mtype' => '2 OR 1']);

		expect(fn () => maint_device_action_execute('maint'))->toThrow(RuntimeException::class, 'maint_mtype');
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('creates the schedule but links nothing when the selection is not a list of ids', function () {
		maint_unit_post(['selected_items' => serialize(['1 OR 1=1'])]);
		maint_test_queue('db_fetch_insert_id', 3);

		maint_device_action_execute('maint');

		expect(maint_unit_calls('db_execute_prepared'))->toHaveCount(1);
		expect($GLOBALS['__test_messages'][0]['id'])->toBe('maint_created');
	});

	it('strips HTML angle brackets from the schedule name', function () {
		maint_unit_post(['maint_schedule_name' => '<b>Night</b> window']);
		maint_test_queue('db_fetch_insert_id', 3);

		maint_device_action_execute('maint');

		expect(maint_unit_calls('db_execute_prepared')[0]['params'][0])->toBe('bNight/b window');
	});

	it('never links the all-devices wildcard host 0', function () {
		maint_unit_post(['selected_items' => serialize(['0', '7'])]);
		maint_test_queue('db_fetch_insert_id', 3);

		maint_device_action_execute('maint');

		$links = array_slice(maint_unit_calls('db_execute_prepared'), 1);

		expect(array_column($links, 'params'))->toBe([[7, 3]]);
	});
});

describe('add to schedule action', function () {
	it('links the selected devices to the chosen schedule', function () {
		maint_unit_post([
			'maint_schedule_id' => '12',
			'selected_items'    => serialize(['0', '4']),
		]);
		maint_test_queue('db_fetch_cell_prepared', '12');
		maint_test_queue('db_fetch_cell_prepared', 'Weekly');

		expect(maint_device_action_execute('maint_add_to_schedule'))->toBeTrue();

		$calls = maint_unit_calls('db_execute_prepared');

		expect($calls)->toHaveCount(1);
		expect($calls[0]['params'])->toBe([4, 12]);
		expect($GLOBALS['__test_messages'][0]['id'])->toBe('maint_added');
	});

	it('refuses a missing, zero or unknown schedule id', function (array $fields) {
		maint_unit_post($fields + ['selected_items' => serialize(['4'])]);

		expect(maint_device_action_execute('maint_add_to_schedule'))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	})->with([
		'missing' => [[]],
		'zero'    => [['maint_schedule_id' => '0']],
		'unknown' => [['maint_schedule_id' => '99']],
	]);

	it('stops on a non-numeric schedule id', function () {
		maint_unit_post(['maint_schedule_id' => '1;']);

		expect(fn () => maint_device_action_execute('maint_add_to_schedule'))->toThrow(RuntimeException::class, 'maint_schedule_id');
	});
});

describe('request method and unknown actions', function () {
	it('changes nothing for a GET request', function (string $action) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_REQUEST                  = ['maint_schedule_id' => '12', 'selected_items' => serialize(['4'])];
		maint_test_queue('db_fetch_cell_prepared', '12');

		expect(maint_device_action_execute($action))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
		expect($GLOBALS['__test_messages'])->toBe([]);
	})->with(['maint', 'maint_add_to_schedule']);

	it('changes nothing without a request method', function () {
		unset($_SERVER['REQUEST_METHOD']);

		expect(maint_device_action_execute('maint'))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

	it('leaves actions of other plugins alone', function () {
		expect(maint_device_action_execute('1'))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
		expect($GLOBALS['__test_realm_checks'])->toBe([]);
	});
});

describe('maintenance realm', function () {
	it('checks the Maintenance Schedules realm before acting', function () {
		maint_device_action_execute('maint');

		expect($GLOBALS['__test_realm_checks'])->toBe(['maint.php']);
	});

	it('refuses both actions to a user without the realm', function (string $action) {
		maint_unit_post(['maint_schedule_id' => '12', 'selected_items' => serialize(['4'])]);
		maint_test_queue('api_user_realm_auth', false);
		maint_test_queue('db_fetch_cell_prepared', '12');

		expect(maint_device_action_execute($action))->toBeFalse();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
		expect(array_column($GLOBALS['__test_messages'], 'id'))->toBe(['permission_denied']);
	})->with(['maint', 'maint_add_to_schedule']);

	it('offers the actions only to a user with the realm', function () {
		expect(maint_device_action_array([1 => 'Delete']))->toHaveKeys(['maint', 'maint_add_to_schedule']);

		maint_test_queue('api_user_realm_auth', false);

		expect(maint_device_action_array([1 => 'Delete']))->toBe([1 => 'Delete']);
	});

	it('renders no confirmation for a user without the realm', function (string $action) {
		maint_test_queue('api_user_realm_auth', false);

		$save = ['drp_action' => $action, 'host_array' => ['4']];

		ob_start();
		$result = maint_device_action_prepare($save);
		$output = ob_get_clean();

		expect($result)->toBe($save);
		expect($output)->toBe('');
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	})->with(['maint', 'maint_add_to_schedule']);

	it('still renders the confirmation for a user with the realm', function () {
		ob_start();
		maint_device_action_prepare(['drp_action' => 'maint_add_to_schedule', 'host_array' => []]);
		$output = ob_get_clean();

		expect($output)->toContain("name='maint_schedule_id'");
	});

	it('leaves the confirmation of other actions alone without the realm', function () {
		maint_test_queue('api_user_realm_auth', false);

		ob_start();
		maint_device_action_prepare(['drp_action' => '1']);

		expect(ob_get_clean())->toBe('');
		expect($GLOBALS['__test_realm_checks'])->toBe([]);
	});

	it('shows the device page links only to a user with the realm', function () {
		maint_test_queue('get_filter_request_var:id', '6');

		ob_start();
		maint_device_edit_top_links();
		$allowed = ob_get_clean();

		maint_test_queue('get_filter_request_var:id', '6');
		maint_test_queue('api_user_realm_auth', false);

		ob_start();
		maint_device_edit_top_links();
		$denied = ob_get_clean();

		expect($allowed)->toContain('maint_add_to_schedule');
		expect($denied)->toBe('');
	});
});

it('reads no request superglobals in setup.php', function () {
	$source = plugin_test_read_source('setup.php');

	expect($source)->not->toMatch('/\$_(POST|GET|REQUEST)\b/');
});
