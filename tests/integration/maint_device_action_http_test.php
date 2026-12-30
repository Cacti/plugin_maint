<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * tests/ ships inside the plugin directory, so this file must do nothing when
 * a web server is asked for it, or when PHP runs it outside the test runner.
 * It reads no request data and takes every setting from the environment.
 */
if (!function_exists('beforeAll')) {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
	}

	exit;
}

/*
 * Database and end-to-end coverage of the host.php device actions against a
 * running Cacti with this plugin installed: the hook run through Cacti's CLI
 * bootstrap against the real database, and real logins, CSRF tokens and
 * requests to host.php. Skipped unless these environment variables are set:
 *
 *   MAINT_E2E_HOST     host and port the web server listens on
 *   MAINT_E2E_SCHEME   scheme for that host, defaults to http
 *   MAINT_E2E_DB_HOST  database host
 *   MAINT_E2E_DB_NAME  database name
 *   MAINT_E2E_DB_USER  database user
 *   MAINT_E2E_DB_PASS  database password
 *   MAINT_E2E_CACTI    Cacti root directory; defaults to two levels above the
 *                      plugin
 *
 * The test creates local users named e2e_maint_*, devices and schedules named
 * e2e-maint-*, and removes them again. Do not run it against a production
 * installation.
 */

const MAINT_E2E_PASS = 'e2e-pass-1';

/*
 * Realm ids in user_auth_realm. The plugin realm id is 100 plus its row in
 * plugin_realms.
 */
const MAINT_E2E_REALM_DEVICES = 3;
const MAINT_E2E_REALM_CONSOLE = 8;

/**
 * Reads the environment configuration for the end-to-end tests.
 *
 * @return array<string, string>|null The settings, or null when the stack is not configured.
 */
function maint_e2e_config(): ?array {
	$host = getenv('MAINT_E2E_HOST');
	$db   = getenv('MAINT_E2E_DB_NAME');

	if ($host === false || $host === '' || $db === false || $db === '') {
		return null;
	}

	return [
		'base'  => (getenv('MAINT_E2E_SCHEME') ?: 'http') . '://' . $host,
		'dsn'   => 'mysql:host=' . (getenv('MAINT_E2E_DB_HOST') ?: '127.0.0.1') . ';dbname=' . $db,
		'user'  => (string) getenv('MAINT_E2E_DB_USER'),
		'pass'  => (string) getenv('MAINT_E2E_DB_PASS'),
		'cacti' => getenv('MAINT_E2E_CACTI') ?: dirname(__DIR__, 4),
	];
}

/**
 * Minimal cookie-keeping HTTP client; redirects are reported, not followed.
 */
final class MaintE2eClient {
	/** @var array<string, string> */
	private array $cookies = [];

	private string $base;

	public function __construct(string $base) {
		$this->base = $base;
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function request(string $method, string $path, array $fields = []): array {
		$header = "User-Agent: maint-e2e\r\n";

		foreach ($this->cookies as $name => $value) {
			$header .= "Cookie: $name=$value\r\n";
		}

		$http = [
			'method'          => $method,
			'ignore_errors'   => true,
			'follow_location' => 0,
			'timeout'         => 120,
		];

		if ($method === 'POST') {
			$header .= "Content-Type: application/x-www-form-urlencoded\r\n";
			$http['content'] = http_build_query($fields);
		}

		$http['header'] = $header;

		$stream = fopen($this->base . $path, 'rb', false, stream_context_create(['http' => $http]));
		$body   = $stream === false ? false : stream_get_contents($stream);
		// $http_response_header is deprecated in PHP 8.5 and http_get_last_response_headers() needs 8.4; stream metadata works on every version.
		$response_headers = $stream === false ? [] : stream_get_meta_data($stream)['wrapper_data'];

		if ($stream !== false) {
			fclose($stream);
		}

		$status   = 0;
		$location = '';

		foreach ($response_headers as $line) {
			if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
				$status = (int) $m[1];
			} elseif (stripos($line, 'Location:') === 0) {
				$location = trim(substr($line, 9));
			} elseif (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
				$this->cookies[$m[1]] = $m[2];
			}
		}

		return ['status' => $status, 'location' => $location, 'body' => (string) $body];
	}

	public function login(string $user, string $pass): bool {
		$page = $this->request('GET', '/index.php');

		if (!preg_match('/name=.__csrf_magic. value="([^"]+)"/', $page['body'], $m)) {
			return false;
		}

		$result = $this->request('POST', '/index.php', [
			'__csrf_magic'   => $m[1],
			'action'         => 'login',
			'login_username' => $user,
			'login_password' => $pass,
		]);

		return $result['status'] === 302;
	}

	/**
	 * Sends a POST to host.php carrying a valid CSRF token.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function post(array $fields): array {
		return $this->postTo('/host.php', $fields);
	}

	/**
	 * Sends a POST to a page carrying a valid CSRF token taken from that page.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function postTo(string $path, array $fields): array {
		$page = $this->request('GET', $path);

		preg_match('/csrfMagicToken\s*=\s*[\'"]([^\'"]+)[\'"]/', $page['body'], $m);

		$fields['__csrf_magic'] = $m[1] ?? '';

		return $this->request('POST', $path, $fields);
	}
}

function maint_e2e_db(): PDO {
	static $pdo = null;

	if ($pdo === null) {
		$config = maint_e2e_config();

		$pdo = new PDO($config['dsn'], $config['user'], $config['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	return $pdo;
}

/**
 * @param array<int, mixed> $params
 *
 * @return mixed
 */
function maint_e2e_cell(string $sql, array $params = []) {
	$stmt = maint_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

/**
 * @param array<int, mixed> $params
 *
 * @return array<int, array<string, mixed>>
 */
function maint_e2e_rows(string $sql, array $params = []): array {
	$stmt = maint_e2e_db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param array<int, mixed> $params
 */
function maint_e2e_exec(string $sql, array $params = []): void {
	maint_e2e_db()->prepare($sql)->execute($params);
}

function maint_e2e_realm(): int {
	return 100 + (int) maint_e2e_cell('SELECT id FROM plugin_realms WHERE file = ?', ['maint.php']);
}

/**
 * Creates (or recreates) a local user with exactly the given realms.
 *
 * @param int[] $realms
 */
function maint_e2e_make_user(string $name, array $realms): int {
	maint_e2e_drop_user($name);

	maint_e2e_exec(
		'INSERT INTO user_auth (username, password, realm, full_name, must_change_password, enabled, login_opts) VALUES (?, ?, 0, ?, ?, ?, 1)',
		[$name, password_hash(MAINT_E2E_PASS, PASSWORD_DEFAULT), $name, '', 'on']
	);

	$id = (int) maint_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

	foreach ($realms as $realm) {
		maint_e2e_exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [$id, $realm]);
	}

	return $id;
}

function maint_e2e_drop_user(string $name): void {
	$id = (int) maint_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$name]);

	if ($id === 0) {
		return;
	}

	foreach (['user_auth_realm', 'user_auth_perms', 'settings_user'] as $table) {
		maint_e2e_exec("DELETE FROM $table WHERE user_id = ?", [$id]);
	}

	maint_e2e_exec('DELETE FROM user_auth WHERE id = ?', [$id]);
}

function maint_e2e_make_host(string $description): int {
	maint_e2e_exec('INSERT INTO host (description, hostname) VALUES (?, ?)', [$description, $description . '.invalid']);

	return (int) maint_e2e_cell('SELECT MAX(id) FROM host WHERE description = ?', [$description]);
}

function maint_e2e_make_schedule(string $name): int {
	maint_e2e_exec('INSERT INTO plugin_maint_schedules (enabled, name, mtype, stime, etime, minterval) VALUES (?, ?, 1, ?, ?, 0)', ['on', $name, time(), time() + 3600]);

	return (int) maint_e2e_cell('SELECT MAX(id) FROM plugin_maint_schedules WHERE name = ?', [$name]);
}

function maint_e2e_cleanup(): void {
	maint_e2e_exec("DELETE FROM plugin_maint_hosts WHERE host IN (SELECT id FROM host WHERE description LIKE 'e2e-maint-%')");
	maint_e2e_exec('DELETE FROM plugin_maint_hosts WHERE schedule NOT IN (SELECT id FROM plugin_maint_schedules)');
	maint_e2e_exec("DELETE FROM plugin_maint_schedules WHERE name LIKE 'e2e-maint-%' OR name = 'Quick Maintenance'");
	maint_e2e_exec("DELETE FROM host WHERE description LIKE 'e2e-maint-%'");
}

/**
 * @return array<int, int> host ids linked to a schedule
 */
function maint_e2e_links(int $schedule): array {
	return array_map('intval', array_column(maint_e2e_rows('SELECT host FROM plugin_maint_hosts WHERE schedule = ? AND type = 1 ORDER BY host', [$schedule]), 'host'));
}

/**
 * Enables a companion plugin and creates its table, unless they already exist.
 *
 * maint.php shows a tab for each companion plugin that is enabled, and CI does
 * not install them. The tables hold only the columns that the tabs read.
 */
function maint_e2e_make_companion(string $plugin, string $table, string $columns): void {
	$undo = [];

	if ((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_config WHERE directory = ? AND status = 1', [$plugin]) === 0) {
		maint_e2e_exec('INSERT INTO plugin_config (directory, name, status) VALUES (?, ?, 1)', [$plugin, 'e2e-maint-' . $plugin]);
		$undo[] = "DELETE FROM plugin_config WHERE name = 'e2e-maint-$plugin'";
	}

	if ((int) maint_e2e_cell('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) === 0) {
		maint_e2e_exec("CREATE TABLE $table ($columns) ENGINE=InnoDB");
		$undo[] = "DROP TABLE $table";
	}

	$GLOBALS['__maint_e2e_undo'] = array_merge($GLOBALS['__maint_e2e_undo'] ?? [], $undo);
}

function maint_e2e_drop_companions(): void {
	foreach ($GLOBALS['__maint_e2e_undo'] ?? [] as $sql) {
		maint_e2e_exec($sql);
	}

	$GLOBALS['__maint_e2e_undo'] = [];
}

/**
 * Returns the logged-in client for a fixture user, logging in on first use.
 */
function maint_e2e_client(string $user): MaintE2eClient {
	static $clients = [];

	if (!isset($clients[$user])) {
		$client = new MaintE2eClient(maint_e2e_config()['base']);

		expect($client->login($user, MAINT_E2E_PASS))->toBeTrue("login as $user failed");

		$clients[$user] = $client;
	}

	return $clients[$user];
}

/**
 * Runs the device action hook through the real Cacti CLI bootstrap.
 *
 * @param array<string, mixed> $fields
 *
 * @return array{status: int, output: string, json: array<string, mixed>|null}
 */
function maint_e2e_cli(string $user, string $action, array $fields): array {
	$script = maint_e2e_config()['cacti'] . '/plugins/maint/tests/integration/device_action_cli.php';
	$id     = (int) maint_e2e_cell('SELECT id FROM user_auth WHERE username = ?', [$user]);
	$output = [];
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' -q ' . escapeshellarg($script) . ' ' . $id . ' ' . escapeshellarg($action) . ' ' . escapeshellarg((string) json_encode($fields)) . ' 2>&1', $output, $status);

	$text = implode("\n", $output);

	return ['status' => $status, 'output' => $text, 'json' => json_decode($text, true)];
}

function maint_e2e_log_size(): ?int {
	$log = maint_e2e_config()['cacti'] . '/log/cacti.log';

	return (is_file($log) && is_writable($log)) ? (int) filesize($log) : null;
}

beforeAll(function () {
	if (maint_e2e_config() === null) {
		return;
	}

	maint_e2e_make_user('e2e_maint_admin', [MAINT_E2E_REALM_CONSOLE, MAINT_E2E_REALM_DEVICES, maint_e2e_realm()]);
	maint_e2e_make_user('e2e_maint_devices', [MAINT_E2E_REALM_CONSOLE, MAINT_E2E_REALM_DEVICES]);
});

afterAll(function () {
	if (maint_e2e_config() === null) {
		return;
	}

	maint_e2e_cleanup();
	maint_e2e_drop_user('e2e_maint_admin');
	maint_e2e_drop_user('e2e_maint_devices');
});

beforeEach(function () {
	if (maint_e2e_config() === null) {
		$this->markTestSkipped('Set MAINT_E2E_HOST and MAINT_E2E_DB_NAME to run the end-to-end tests.');
	}

	maint_e2e_cleanup();

	$this->host  = maint_e2e_make_host('e2e-maint-a');
	$this->other = maint_e2e_make_host('e2e-maint-b');
	$this->log   = maint_e2e_log_size();
});

afterEach(function () {
	if (maint_e2e_config() === null || $this->log === null) {
		return;
	}

	// The validation test makes core log a backtrace on purpose.
	$handle = fopen(maint_e2e_config()['cacti'] . '/log/cacti.log', 'r+');

	if ($handle !== false) {
		ftruncate($handle, $this->log);
		fclose($handle);
	}
});

describe('device actions against the database', function () {
	it('stores a schedule name with quotes and separators as written', function () {
		$name = "e2e-maint-'quoted'; DROP TABLE host; -- \\ \"x\"";

		$run = maint_e2e_cli('e2e_maint_admin', 'maint', [
			'maint_schedule_name' => $name,
			'maint_mtype'         => '2',
			'maint_minterval'     => '604800',
			'selected_items'      => serialize([(string) $this->host, (string) $this->other]),
		]);

		expect($run['json'])->toBe(['result' => true, 'messages' => ['maint_created']], $run['output']);

		$row = maint_e2e_rows('SELECT id, enabled, mtype, minterval, etime - stime AS span FROM plugin_maint_schedules WHERE name = ?', [$name]);

		expect($row)->toHaveCount(1);
		expect($row[0])->toMatchArray(['enabled' => 'on', 'mtype' => 2, 'minterval' => 604800, 'span' => 3600]);
		expect(maint_e2e_links((int) $row[0]['id']))->toBe([$this->host, $this->other]);
		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM host WHERE id = ?', [$this->host]))->toBe(1);
	});

	it('adds devices to an existing schedule', function () {
		$schedule = maint_e2e_make_schedule('e2e-maint-existing');

		$run = maint_e2e_cli('e2e_maint_admin', 'maint_add_to_schedule', [
			'maint_schedule_id' => (string) $schedule,
			'selected_items'    => serialize([(string) $this->other]),
		]);

		expect($run['json'])->toBe(['result' => true, 'messages' => ['maint_added']], $run['output']);
		expect(maint_e2e_links($schedule))->toBe([$this->other]);
	});

	it('refuses both actions to a user with only the Devices realm', function () {
		$schedule = maint_e2e_make_schedule('e2e-maint-existing');
		$before   = (int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules');

		foreach (['maint' => ['maint_schedule_name' => 'e2e-maint-denied'], 'maint_add_to_schedule' => ['maint_schedule_id' => (string) $schedule]] as $action => $fields) {
			$run = maint_e2e_cli('e2e_maint_devices', $action, $fields + ['selected_items' => serialize([(string) $this->host])]);

			expect($run['json'])->toBe(['result' => false, 'messages' => ['permission_denied']], $run['output']);
		}

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules'))->toBe($before);
		expect(maint_e2e_links($schedule))->toBe([]);
	});

	it('stops on a non-numeric schedule type without creating a schedule', function () {
		$run = maint_e2e_cli('e2e_maint_admin', 'maint', [
			'maint_schedule_name' => 'e2e-maint-invalid',
			'maint_mtype'         => '2 OR 1=1',
		]);

		expect($run['output'])->toContain('Validation error for variable maint_mtype');
		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-invalid']))->toBe(0);
	});
});

describe('device actions over HTTP', function () {
	it('offers the maintenance actions only to a user with the realm', function () {
		$admin   = maint_e2e_client('e2e_maint_admin')->request('GET', '/host.php');
		$devices = maint_e2e_client('e2e_maint_devices')->request('GET', '/host.php');

		expect($admin['status'])->toBe(200);
		expect($admin['body'])->toContain('<option value="maint_add_to_schedule">');

		expect($devices['status'])->toBe(200);
		expect($devices['body'])->toContain('<option value="1">Delete</option>');
		expect($devices['body'])->not->toContain('maint_add_to_schedule');
	});

	it('creates a schedule and links the device for an administrator', function () {
		$result = maint_e2e_client('e2e_maint_admin')->post([
			'action'              => 'actions',
			'drp_action'          => 'maint',
			'selected_items'      => serialize([(string) $this->host]),
			'maint_schedule_name' => "e2e-maint-http 'night'",
			'maint_mtype'         => '1',
		]);

		expect($result['status'])->toBe(302);

		$id = (int) maint_e2e_cell('SELECT id FROM plugin_maint_schedules WHERE name = ?', ["e2e-maint-http 'night'"]);

		expect($id)->toBeGreaterThan(0);
		expect(maint_e2e_links($id))->toBe([$this->host]);
	});

	it('adds a device to a schedule for an administrator', function () {
		$schedule = maint_e2e_make_schedule('e2e-maint-existing');

		maint_e2e_client('e2e_maint_admin')->post([
			'action'            => 'actions',
			'drp_action'        => 'maint_add_to_schedule',
			'selected_items'    => serialize([(string) $this->other]),
			'maint_schedule_id' => (string) $schedule,
		]);

		expect(maint_e2e_links($schedule))->toBe([$this->other]);
	});

	it('refuses both actions to a user with only the Devices realm', function () {
		$schedule = maint_e2e_make_schedule('e2e-maint-existing');
		$before   = (int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules');
		$client   = maint_e2e_client('e2e_maint_devices');

		$client->post([
			'action'              => 'actions',
			'drp_action'          => 'maint',
			'selected_items'      => serialize([(string) $this->host]),
			'maint_schedule_name' => 'e2e-maint-denied',
		]);

		expect($client->request('GET', '/host.php')['body'])->toContain('Permission Denied');

		$client->post([
			'action'            => 'actions',
			'drp_action'        => 'maint_add_to_schedule',
			'selected_items'    => serialize([(string) $this->host]),
			'maint_schedule_id' => (string) $schedule,
		]);

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules'))->toBe($before);
		expect(maint_e2e_links($schedule))->toBe([]);
	});

	it('shows the schedule picker only to a user with the realm', function () {
		maint_e2e_make_schedule('e2e-maint-existing');

		$fields = [
			'action'                => 'actions',
			'drp_action'            => 'maint_add_to_schedule',
			'chk_' . $this->host    => 'on',
		];

		$admin   = maint_e2e_client('e2e_maint_admin')->post($fields);
		$devices = maint_e2e_client('e2e_maint_devices')->post($fields);

		expect($admin['body'])->toContain("name='maint_schedule_id'");
		expect($admin['body'])->toContain('e2e-maint-existing');

		expect($devices['status'])->toBe(200);
		expect($devices['body'])->not->toContain("name='maint_schedule_id'");
		expect($devices['body'])->not->toContain('e2e-maint-existing');
	});

	it('changes nothing for a GET request', function () {
		$before = (int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules');

		maint_e2e_client('e2e_maint_admin')->request('GET', '/host.php?' . http_build_query([
			'action'              => 'actions',
			'drp_action'          => 'maint',
			'selected_items'      => serialize([(string) $this->host]),
			'maint_schedule_name' => 'e2e-maint-get',
		]));

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules'))->toBe($before);
		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_hosts WHERE host = ?', [$this->host]))->toBe(0);
	});
});

describe('schedule management over HTTP', function () {
	it('changes nothing on maint.php for a GET request', function () {
		$schedule = maint_e2e_make_schedule('e2e-maint-existing');
		$client   = maint_e2e_client('e2e_maint_admin');

		$client->request('GET', '/plugins/maint/maint.php?' . http_build_query([
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-get',
			'mtype'          => '1',
			'enabled'        => 'on',
			'stime'          => '2000-01-01 00:00',
			'etime'          => '2099-01-01 00:00',
		]));

		$client->request('GET', '/plugins/maint/maint.php?' . http_build_query([
			'action'         => 'actions',
			'save_list'      => '1',
			'drp_action'     => '2',
			'selected_items' => serialize([(string) $schedule]),
		]));

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-get']))->toBe(0);
		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE id = ?', [$schedule]))->toBe(1);
	});

	it('saves and deletes schedules on maint.php for a POST request', function () {
		$client = maint_e2e_client('e2e_maint_admin');

		$client->postTo('/plugins/maint/maint.php', [
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-post',
			'mtype'          => '2',
			'minterval'      => '86400',
			'enabled'        => 'on',
			'stime'          => '2000-01-01 00:00',
			'etime'          => '2000-01-01 01:00',
		]);

		$id = (int) maint_e2e_cell('SELECT id FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-post']);

		expect($id)->toBeGreaterThan(0);

		$client->postTo('/plugins/maint/maint.php', [
			'action'         => 'actions',
			'save_list'      => '1',
			'drp_action'     => '2',
			'selected_items' => serialize([(string) $id]),
		]);

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE id = ?', [$id]))->toBe(0);
	});

	it('refuses a schedule with a bad interval or an end before its start', function (string $mtype, string $minterval, string $etime) {
		maint_e2e_client('e2e_maint_admin')->postTo('/plugins/maint/maint.php', [
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-invalid-save',
			'mtype'          => $mtype,
			'minterval'      => $minterval,
			'stime'          => '2000-01-01 00:00',
			'etime'          => $etime,
		]);

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-invalid-save']))->toBe(0);
	})->with([
		'hourly recurrence' => ['2', '3600', '2000-01-01 01:00'],
		'unknown type'      => ['3', '86400', '2000-01-01 01:00'],
		'end before start'  => ['1', '0', '1999-12-31 23:00'],
	]);

	it('refuses a schedule with a start or end that is not a date', function (string $stime, string $etime) {
		$client = maint_e2e_client('e2e_maint_admin');

		$client->postTo('/plugins/maint/maint.php', [
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-invalid-save',
			'mtype'          => '1',
			'minterval'      => '0',
			'enabled'        => 'on',
			'stime'          => $stime,
			'etime'          => $etime,
		]);

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-invalid-save']))->toBe(0);
		expect($client->request('GET', '/plugins/maint/maint.php')['body'])->toContain('Save Failed');
	})->with([
		'empty start'        => ['', '2099-01-01 00:00'],
		'unreadable start'   => ['31.12.2026 25:00', '2099-01-01 00:00'],
		'month 13'           => ['2026-13-01 10:00', '2099-01-01 00:00'],
		'empty end'          => ['2000-01-01 00:00', ''],
		'both empty'         => ['', ''],
	]);

	it('refuses a time that the clock change skips, and says why', function (string $mtype, string $stime, string $etime, string $skipped) {
		$client = maint_e2e_client('e2e_maint_admin');

		$client->postTo('/plugins/maint/maint.php', [
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-invalid-save',
			'mtype'          => $mtype,
			'minterval'      => $mtype === '2' ? '86400' : '0',
			'enabled'        => 'on',
			'stime'          => $stime,
			'etime'          => $etime,
		]);

		expect((int) maint_e2e_cell('SELECT COUNT(*) FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-invalid-save']))->toBe(0);
		expect($client->request('GET', '/plugins/maint/maint.php')['body'])->toContain($skipped . ' does not exist, because the clocks go forward');
	})->with([
		'recurring, start'         => ['2', '2030-03-10 02:00', '2030-03-10 04:00', '2030-03-10 02:00'],
		'recurring, skipped hour'  => ['2', '2030-03-10 02:00', '2030-03-10 03:00', '2030-03-10 02:00'],
		'recurring, end'           => ['2', '2030-03-10 01:00', '2030-03-10 02:30', '2030-03-10 02:30'],
		'one time, start'          => ['1', '2030-03-10 02:30', '2030-03-10 03:45', '2030-03-10 02:30'],
	]);

	it('saves an end of 24:00 as the start of the next day', function () {
		$client = maint_e2e_client('e2e_maint_admin');

		$client->postTo('/plugins/maint/maint.php', [
			'action'         => 'save',
			'save_component' => '1',
			'id'             => '0',
			'name'           => 'e2e-maint-invalid-save',
			'mtype'          => '2',
			'minterval'      => '86400',
			'enabled'        => 'on',
			'stime'          => '2030-03-10 22:00',
			'etime'          => '2030-03-10 24:00',
		]);

		expect((int) maint_e2e_cell('SELECT etime - stime FROM plugin_maint_schedules WHERE name = ?', ['e2e-maint-invalid-save']))->toBe(7200);
	});
});

describe('association tabs over HTTP', function () {
	beforeEach(function () {
		maint_e2e_make_companion('thold', 'thold_data', 'id INT AUTO_INCREMENT PRIMARY KEY, host_id INT NOT NULL');
		maint_e2e_make_companion('webseer', 'plugin_webseer_urls', "id INT AUTO_INCREMENT PRIMARY KEY, enabled CHAR(2) NOT NULL DEFAULT 'on', display_name VARCHAR(64) NOT NULL, url VARCHAR(255) NOT NULL DEFAULT '', ip VARCHAR(60) NOT NULL DEFAULT ''");
		maint_e2e_make_companion('servcheck', 'plugin_servcheck_test', "id INT AUTO_INCREMENT PRIMARY KEY, enabled CHAR(2) NOT NULL DEFAULT 'on', name VARCHAR(64) NOT NULL, hostname VARCHAR(255) NOT NULL DEFAULT '', path VARCHAR(255) NOT NULL DEFAULT ''");

		$this->schedule = maint_e2e_make_schedule('e2e-maint-tabs');
		$this->tab      = function (string $tab, string $query = '') {
			$client = maint_e2e_client('e2e_maint_admin');
			$url    = "/plugins/maint/maint.php?action=edit&tab=$tab&id={$this->schedule}";

			// The filters of the last request stay in the session, and clear=true ignores the rest of the query.
			$client->request('GET', $url . '&clear=true');

			return $client->request('GET', $url . $query)['body'];
		};
	});

	afterEach(function () {
		if (maint_e2e_config() !== null) {
			maint_e2e_exec("DELETE FROM plugin_webseer_urls WHERE display_name LIKE 'e2e-maint-%'");
			maint_e2e_exec("DELETE FROM plugin_servcheck_test WHERE name LIKE 'e2e-maint-%'");
			maint_e2e_drop_companions();
		}
	});

	it('lists an object when objects of other types with the same id are linked', function (string $tab, int $type, string $insert, string $label) {
		$id = $this->host;

		if ($insert !== '') {
			maint_e2e_exec($insert, [$id, 'e2e-maint-item']);
		}

		foreach ([1, 2, 3] as $linked) {
			maint_e2e_exec('INSERT INTO plugin_maint_hosts (type, host, schedule) VALUES (?, ?, ?)', [$linked, $id, $this->schedule]);
		}

		expect(($this->tab)($tab))->toContain('Current Schedule')->toContain($label);

		// With only the other types linked, the object is not in this schedule.
		maint_e2e_exec('DELETE FROM plugin_maint_hosts WHERE schedule = ? AND type = ?', [$this->schedule, $type]);

		expect(($this->tab)($tab, '&associated=false&rows=5000'))->toContain($label)->not->toContain('Current Schedule');
		expect(($this->tab)($tab))->not->toContain('Current Schedule');
	})->with([
		'devices'   => ['hosts', 1, '', 'e2e-maint-a'],
		'webseer'   => ['webseer', 2, 'INSERT INTO plugin_webseer_urls (id, display_name) VALUES (?, ?)', 'e2e-maint-item'],
		'servcheck' => ['servcheck', 3, 'INSERT INTO plugin_servcheck_test (id, name) VALUES (?, ?)', 'e2e-maint-item'],
	]);

	it('offers every page of the linked objects', function (string $tab, int $type, string $table, string $column) {
		for ($i = 1; $i <= 12; $i++) {
			maint_e2e_exec("INSERT INTO $table ($column) VALUES (?)", [sprintf('e2e-maint-item-%02d', $i)]);
			maint_e2e_exec("INSERT INTO plugin_maint_hosts (type, host, schedule) SELECT ?, MAX(id), ? FROM $table", [$type, $this->schedule]);
		}

		$first  = ($this->tab)($tab, '&rows=10');
		$second = maint_e2e_client('e2e_maint_admin')->request('GET', "/plugins/maint/maint.php?action=edit&tab=$tab&id={$this->schedule}&page=2")['body'];

		expect($first)->toContain('1 to 10 of 12')->toContain('e2e-maint-item-10')->not->toContain('e2e-maint-item-11');
		expect($second)->toContain('e2e-maint-item-11')->toContain('e2e-maint-item-12');
	})->with([
		'webseer'   => ['webseer', 2, 'plugin_webseer_urls', 'display_name'],
		'servcheck' => ['servcheck', 3, 'plugin_servcheck_test', 'name'],
	]);
});
