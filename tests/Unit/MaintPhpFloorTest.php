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
 * The plugin's minimum PHP version is declared as `php` in INFO and enforced
 * by setup.php. Cacti reads no PHP requirement from INFO, but it honours a
 * false return from plugin_maint_install() (the plugin is left needing
 * configuration with its hooks disabled) and from plugin_maint_check_config()
 * (enable is refused).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_cacti_log'] = [];
	$_SERVER['PHP_SELF']         = '/graphs.php';
});

it('reports every PHP release below 8.0 as unsupported', function (int $version_id) {
	expect(maint_php_supported($version_id))->toBeFalse();
})->with([
	'PHP 7.4.33' => [70433],
	'PHP 7.4.99' => [70499],
]);

it('reports PHP 8.0 and later as supported', function (int $version_id) {
	expect(maint_php_supported($version_id))->toBeTrue();
})->with([
	'PHP 8.0.0' => [80000],
	'PHP 8.2.36' => [80236],
	'PHP 8.6.0' => [80600],
]);

it('checks the running interpreter when no version is given', function () {
	expect(maint_php_supported())->toBe(PHP_VERSION_ID >= 80000);
});

it('words the message as a PHP requirement', function () {
	// The unit bootstrap's __() returns the text without filling in the
	// placeholders, so only the wording is checked here; the versions are
	// passed as __() arguments, which Cacti's own __() substitutes.
	expect(maint_php_unsupported_message(70433))->toContain('Maintenance requires PHP %s or later');
});

it('declares the same minimum in INFO as the code enforces', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['php'] ?? null)->toBe('8.0');
	expect(maint_php_supported(80000))->toBeTrue();
	expect(maint_php_supported(79999))->toBeFalse();
});

it('keeps the Cacti floor unchanged', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['compat'])->toBe('1.2.29');
});

it('refuses to install on an unsupported PHP before registering anything', function () {
	expect(plugin_maint_install(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('Maintenance requires PHP');
});

it('refuses to be enabled on an unsupported PHP and logs why', function () {
	expect(plugin_maint_check_config(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('Maintenance requires PHP');
});

it('refuses to upgrade on an unsupported PHP', function () {
	expect(plugin_maint_upgrade(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('accepts a supported PHP without logging', function () {
	expect(plugin_maint_check_config(80000))->toBeTrue();
	expect($GLOBALS['__test_cacti_log'])->toBeEmpty();
});
