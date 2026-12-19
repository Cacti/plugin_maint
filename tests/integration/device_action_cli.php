<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs maint_device_action_execute() inside a real Cacti CLI bootstrap so the
 * integration tests exercise core's request helpers, realm checks and
 * database layer. Usage:
 *
 *   php device_action_cli.php <user id> <action> <JSON object of POST fields>
 *
 * Prints a JSON object with the hook's return value and the raised messages.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

chdir(dirname(__DIR__, 4));

require './include/cli_check.php';
require_once $config['base_path'] . '/plugins/maint/setup.php';

$_SESSION['sess_user_id']  = (int) $argv[1];
$_SERVER['REQUEST_METHOD'] = 'POST';

$_POST    = json_decode($argv[3], true);
$_REQUEST = $_POST;

$result = maint_device_action_execute($argv[2]);

print json_encode([
	'result'   => $result,
	'messages' => array_keys($_SESSION['sess_messages'] ?? []),
]);
