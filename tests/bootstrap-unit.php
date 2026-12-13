<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * Maint's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default, or the next
 * value queued via maint_test_queue() when a Unit test needs to control it.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version     = trim((string) file_get_contents($version));
$expected_version  = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;
// Isolated child tests need PHPUnit from the separate locked CI harness too.
// The ordinary core Composer toolchain already provides it through $autoload.
$test_autoload = getenv('CACTI_TEST_AUTOLOAD');

if ($test_autoload !== false && $test_autoload !== '') {
	if (!is_readable($test_autoload)) {
		throw new RuntimeException("Plugin test autoloader is not readable: $test_autoload");
	}

	require_once $test_autoload;
}

require_once __DIR__ . '/TestCase.php';

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * maint's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls']   = array();
$GLOBALS['__test_stub_queue'] = array();
$GLOBALS['__test_log']        = array();

/**
 * Queue a return value for the next call made to a stubbed Cacti function.
 *
 * Unit tests use this to control what the plugin's db_* calls see, since the
 * stubs below are shared, already-declared functions and cannot be
 * redeclared per test.
 *
 * @param string $fn    Stubbed function name (e.g. 'db_fetch_row_prepared').
 * @param mixed  $value Value to hand back on the next call.
 *
 * @return void
 */
function maint_test_queue($fn, $value) {
	$GLOBALS['__test_stub_queue'][$fn][] = $value;
}

/**
 * Take the next queued return value for a stubbed function, or $default if
 * nothing is queued.
 *
 * @param string $fn      Stubbed function name.
 * @param mixed  $default Fallback value.
 *
 * @return mixed
 */
function maint_test_next($fn, $default) {
	if (!empty($GLOBALS['__test_stub_queue'][$fn])) {
		return array_shift($GLOBALS['__test_stub_queue'][$fn]);
	}

	return $default;
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());

		return maint_test_next('db_execute', true);
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params);

		return maint_test_next('db_execute_prepared', true);
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_assoc', 'sql' => $sql, 'params' => array());

		return maint_test_next('db_fetch_assoc', array());
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_assoc_prepared', 'sql' => $sql, 'params' => $params);

		return maint_test_next('db_fetch_assoc_prepared', array());
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_row', 'sql' => $sql, 'params' => array());

		return maint_test_next('db_fetch_row', array());
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_row_prepared', 'sql' => $sql, 'params' => $params);

		return maint_test_next('db_fetch_row_prepared', array());
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql) {
		return maint_test_next('db_fetch_cell', '');
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return maint_test_next('db_fetch_cell_prepared', '');
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return false;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'sql' => $table, 'params' => $data);
		return true;
	}
}

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_update_table', 'sql' => $table, 'params' => $data);
		return true;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table) {
		return $GLOBALS['__test_table_exists'][$table] ?? false;
	}
}

$GLOBALS['__test_registered_hooks'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $subtype = '') {
		$GLOBALS['__test_registered_hooks'][] = array(
			'name'     => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
		);

		return true;
	}
}

$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled) {
		$GLOBALS['__test_registered_realms'][] = array(
			'name'        => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);

		return true;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return maint_test_next('read_config_option', '');
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('html_escape_request_var')) {
	function html_escape_request_var($name) {
		return htmlspecialchars(get_request_var($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	function __($text, ...$args) {
		// Cacti's __() is variadic: sprintf arguments, then the text domain last.
		return $text;
	}
}

if (!function_exists('__esc')) {
	function __esc($text, $domain = '') {
		return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$GLOBALS['__test_log'][]       = $message;
		$GLOBALS['__test_cacti_log'][] = (string) $message;
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return true;
	}
}

$GLOBALS['__test_messages'] = array();

if (!function_exists('raise_message')) {
	function raise_message($message_id, $message = '', $message_level = 0) {
		$GLOBALS['__test_messages'][] = array('id' => $message_id, 'message' => $message, 'level' => $message_level);
	}
}

if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($filename = '') {
		$GLOBALS['__test_realm_checks'][] = $filename;

		return maint_test_next('api_user_realm_auth', true);
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		return maint_test_next('db_fetch_insert_id', 0);
	}
}

if (!function_exists('date_time_format')) {
	function date_time_format() {
		return 'Y-m-d H:i:s';
	}
}

/*
 * Same acceptance rules as core: a serialized array of numeric (or empty)
 * scalars, no objects; anything else is false.
 */
if (!function_exists('sanitize_unserialize_selected_items')) {
	function sanitize_unserialize_selected_items($items) {
		if ($items == '') {
			return false;
		}

		$unstripped = stripslashes($items);

		if (!preg_match('/^a:[0-9]+:{/', $unstripped) || preg_match('/(^|;|{|})O:\+?[0-9]+:"/', $unstripped)) {
			return false;
		}

		$items = unserialize($unstripped, array('allowed_classes' => false));

		if (!is_array($items)) {
			return false;
		}

		foreach ($items as $item) {
			if (is_array($item) || (!is_numeric($item) && $item != '')) {
				return false;
			}
		}

		return $items;
	}
}

/*
 * Request helpers keep core's signatures. A queued value wins; otherwise they
 * read $_REQUEST the way core does, and get_filter_request_var() throws where
 * core would stop the request with die_html_input_error().
 */
if (!function_exists('isset_request_var')) {
	function isset_request_var($variable) {
		return isset($_REQUEST[$variable]);
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name, $default = '') {
		return maint_test_next('get_request_var:' . $name, $_REQUEST[$name] ?? $default);
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name, $default = '') {
		return maint_test_next('get_nfilter_request_var:' . $name, $_REQUEST[$name] ?? $default);
	}
}

if (!function_exists('get_filter_request_var')) {
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
		if (!empty($GLOBALS['__test_stub_queue']['get_filter_request_var:' . $name])) {
			return maint_test_next('get_filter_request_var:' . $name, '');
		}

		if (!isset($_REQUEST[$name])) {
			return $options['default'] ?? null;
		}

		$value = $_REQUEST[$name];

		if ($value === '' || $value === '0') {
			return $value;
		}

		$filtered = filter_var($value, $filter, $options);

		if ($filtered === false) {
			throw new RuntimeException("Validation error for variable $name");
		}

		return $filtered;
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 1);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!function_exists('plugin_test_read_source')) {
	function plugin_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

/**
 * Load a plugin source file at global scope.
 *
 * Some plugin files define data as file-scope variables that the rest of
 * the plugin reads as globals, and they read $config while doing so.
 * Requiring them from inside a method would make both halves of that
 * method-local, so the require happens here and any variable the file
 * introduced is published to $GLOBALS.
 *
 * @param string $path Absolute path to the file.
 *
 * @return void
 */
function maint_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}
