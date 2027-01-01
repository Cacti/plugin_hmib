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
 * tests/ can end up inside the web root on a git-clone install. This file
 * loads Cacti's autoloader and defines stubs, so it must do nothing when a
 * web server is asked for it.
 */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

/*
 * Test bootstrap.
 *
 * HMIB's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a network, and the database only when a
 * test sets $GLOBALS['__test_pdo'] (see hmib_test_pdo_run()): each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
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

require_once __DIR__ . '/support/coverage.php';

if (hmib_cov_enabled()) {
	hmib_cov_register();
}

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * hmib's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls'] = array();
$GLOBALS['__test_db_fixtures'] = array();

if (!function_exists('hmib_test_mock_db')) {
	function hmib_test_mock_db($fn, $match, $result) {
		$GLOBALS['__test_db_fixtures'][] = array('fn' => $fn, 'match' => $match, 'result' => $result);
	}
}

if (!function_exists('hmib_test_reset_db_mocks')) {
	function hmib_test_reset_db_mocks() {
		$GLOBALS['__test_db_fixtures'] = array();
	}
}

/*
 * The default connection, found as core does: the $database_* globals name it
 * in $database_sessions. Null when a test sets neither.
 */
if (!function_exists('hmib_test_default_connection')) {
	function hmib_test_default_connection() {
		return $GLOBALS['database_sessions'][($GLOBALS['database_hostname'] ?? '') . ':' . ($GLOBALS['database_port'] ?? '') . ':' . ($GLOBALS['database_default'] ?? '')] ?? null;
	}
}

/*
 * The database a statement runs on: the connection passed, else the default
 * one, else $GLOBALS['__test_pdo']. Null when the test has no database.
 */
if (!function_exists('hmib_test_pdo')) {
	function hmib_test_pdo($db_conn = false) {
		$db_conn = $db_conn ?: hmib_test_default_connection();

		return $db_conn instanceof PDO ? $db_conn : ($GLOBALS['__test_pdo'] ?? null);
	}
}

// A fixture's callables also get the connection, the one passed or else the default one, and whether core would log.
if (!function_exists('hmib_test_db_result')) {
	function hmib_test_db_result($fn, $sql, $params, $default, $db_conn = false, $log = true) {
		$conn = $db_conn ?: hmib_test_default_connection();

		foreach (array_reverse($GLOBALS['__test_db_fixtures']) as $fixture) {
			if ($fixture['fn'] !== $fn) {
				continue;
			}

			$match = $fixture['match'];

			if (is_callable($match)) {
				if (!$match($sql, $params, $conn, $log)) {
					continue;
				}
			} elseif (strpos($sql, $match) === false) {
				continue;
			}

			$result = $fixture['result'];

			// The statement did not run, so the count of the one before it goes.
			if (str_starts_with($fn, 'db_execute') && ($pdo = hmib_test_pdo($db_conn)) !== null) {
				$GLOBALS['__affected_rows_on'] ??= new WeakMap();
				$GLOBALS['__affected_rows_on'][$pdo] = 0;
			}

			return is_callable($result) ? $result($sql, $params, $conn, $log) : $result;
		}

		if (hmib_test_pdo($db_conn) !== null) {
			return hmib_test_pdo_fetch($fn, $sql, $params, $default, $db_conn);
		}

		return $default;
	}
}

/*
 * Database-backed tests (tests/integration/hmib_sql_db_test.php) set
 * $GLOBALS['__test_pdo'] to a PDO connection. While it is set, the db_*
 * stubs below run their SQL against it instead of returning canned values,
 * unless a hmib_test_mock_db() fixture matches first. A test with two servers
 * puts their connections in $database_sessions; see tests/support/remote.php.
 */
if (!function_exists('hmib_test_pdo_run')) {
	function hmib_test_pdo_run($sql, $params, $db_conn = false) {
		$pdo       = hmib_test_pdo($db_conn);
		$statement = $pdo->prepare($sql);

		$GLOBALS['__test_pdo_executed'] = $statement->execute(array_values($params));

		// Like core, each connection keeps its own count.
		$GLOBALS['__affected_rows_on'] ??= new WeakMap();
		$GLOBALS['__affected_rows_on'][$pdo] = $statement->rowCount();

		return $statement;
	}
}

if (!function_exists('hmib_test_pdo_fetch')) {
	function hmib_test_pdo_fetch($fn, $sql, $params, $default, $db_conn = false) {
		if ($fn === 'db_table_exists') {
			return hmib_test_pdo_run('SHOW TABLES LIKE ?', array($sql), $db_conn)->fetchColumn() !== false;
		}

		$statement = hmib_test_pdo_run($sql, $params, $db_conn);

		if (strpos($fn, 'db_execute') === 0) {
			return $GLOBALS['__test_pdo_executed'];
		}

		if (substr($fn, -5) === '_cell' || substr($fn, -14) === '_cell_prepared') {
			$value = $statement->fetchColumn();

			return $value === false ? $default : $value;
		}

		if (strpos($fn, '_row') !== false) {
			$row = $statement->fetch(PDO::FETCH_ASSOC);

			return $row === false ? array() : $row;
		}

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	}
}

if (!function_exists('db_affected_rows')) {
	// Without a database, a test sets the count in $GLOBALS['__affected_rows'].
	function db_affected_rows($db_conn = false) {
		$pdo = hmib_test_pdo($db_conn);

		return $pdo === null ? ($GLOBALS['__affected_rows'] ?? 0) : ($GLOBALS['__affected_rows_on'][$pdo] ?? 0);
	}
}

if (!function_exists('db_fetch_insert_id')) {
	// The id of a test database's last insert, or that of the fake processes table of tests/support/registry.php.
	function db_fetch_insert_id($db_conn = false) {
		$pdo = hmib_test_pdo($db_conn);

		if ($pdo instanceof HmibFakeRegistry) {
			return $pdo->insert_id ?? $pdo->last_insert;
		}

		return $pdo instanceof PDO ? $pdo->lastInsertId() : false;
	}
}

/*
 * Records a statement, with the connection it runs on under 'conn' when one is
 * passed or $database_sessions has the default one, and runs it. A test makes
 * one statement fail with a hmib_test_mock_db() fixture, also on a database.
 */
if (!function_exists('hmib_test_db_execute')) {
	function hmib_test_db_execute($fn, $sql, $params, $db_conn, $log = true) {
		$conn = $db_conn ?: hmib_test_default_connection();

		$GLOBALS['__test_db_calls'][] = array('fn' => $fn, 'sql' => $sql, 'params' => $params) + ($conn ? array('conn' => $conn) : array()) + ($log ? array() : array('log' => false));

		return hmib_test_db_result($fn, $sql, $params, true, $db_conn, $log);
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql, $log = true, $db_conn = false) {
		return hmib_test_db_execute('db_execute', $sql, array(), $db_conn, $log);
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return hmib_test_db_execute('db_execute_prepared', $sql, $params, $db_conn, $log);
	}
}

if (!function_exists('db_error')) {
	// A test sets the text of the last error in $GLOBALS['__test_db_error'].
	function db_error() {
		return $GLOBALS['__test_db_error'] ?? '';
	}
}

if (!function_exists('db_qstr')) {
	function db_qstr($value, $db_conn = false) {
		$pdo = hmib_test_pdo($db_conn);

		if ($pdo !== null) {
			return $pdo->quote((string) $value);
		}

		return "'" . addslashes((string) $value) . "'";
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql, $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_assoc', $sql, array(), array(), $db_conn, $log);
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_assoc_prepared', $sql, $params, array(), $db_conn, $log);
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql, $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_row', $sql, array(), array(), $db_conn, $log);
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_row_prepared', $sql, $params, array(), $db_conn, $log);
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_cell', $sql, array(), '', $db_conn, $log);
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
		return hmib_test_db_result('db_fetch_cell_prepared', $sql, $params, '', $db_conn, $log);
	}
}

if (!function_exists('db_index_exists')) {
	// Without a database, a test lists existing indexes as "table.index" in $GLOBALS['__test_indexes'].
	function db_index_exists($table, $index, $log = true, $db_conn = false) {
		if (hmib_test_pdo($db_conn) !== null) {
			return hmib_test_pdo_run("SHOW KEYS FROM `$table` WHERE Key_name = ?", array($index), $db_conn)->fetch() !== false;
		}

		return in_array($table . '.' . $index, $GLOBALS['__test_indexes'] ?? array(), true);
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column, $log = true, $db_conn = false) {
		return hmib_test_pdo($db_conn) !== null
			&& hmib_test_pdo_run("SHOW COLUMNS FROM `$table` WHERE Field = ?", array($column), $db_conn)->fetch() !== false;
	}
}

if (!function_exists('db_table_exists')) {
	/*
	 * A temporary table never hides a real one from this question, so a test
	 * that needs a table to be missing mocks it: hmib_test_mock_db(
	 * 'db_table_exists', fn ($table, $params, $conn) => ..., false).
	 */
	function db_table_exists($table, $log = true, $db_conn = false) {
		return hmib_test_db_result('db_table_exists', $table, array(), false, $db_conn);
	}
}

// One column definition of core's api_plugin_db_*() calls, as SQL.
if (!function_exists('hmib_test_column_sql')) {
	function hmib_test_column_sql($column) {
		$default = $column['default'] ?? null;

		return "`{$column['name']}` {$column['type']}"
			. (isset($column['unsigned']) ? ' unsigned' : '')
			. (($column['NULL'] ?? null) === false ? ' NOT NULL' : '')
			. ($default === null ? '' : ' DEFAULT ' . ($default === 'CURRENT_TIMESTAMP' ? $default : db_qstr($default)))
			. (isset($column['auto_increment']) ? ' AUTO_INCREMENT' : '')
			. (isset($column['after']) ? ' AFTER `' . $column['after'] . '`' : '');
	}
}

/*
 * Like core, these two work on the default connection only. They leave out the
 * plugin_db_changes row core writes for uninstall.
 */
if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		$GLOBALS['__test_added_columns'][] = array($table, $data);

		if (hmib_test_pdo() !== null && !db_column_exists($table, $data['name'])) {
			db_execute("ALTER TABLE `$table` ADD " . hmib_test_column_sql($data));
		}

		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_created_tables'][] = $table;

		if (db_table_exists($table)) {
			return;
		}

		$lines   = array_map('hmib_test_column_sql', $data['columns']);
		$lines[] = "PRIMARY KEY (`{$data['primary']}`)";

		foreach (array('KEY' => $data['keys'] ?? array(), 'UNIQUE KEY' => $data['unique_keys'] ?? array()) as $type => $keys) {
			foreach ($keys as $key) {
				$lines[] = "$type `{$key['name']}` (`" . implode('`, `', (array) $key['columns']) . '`)';
			}
		}

		db_execute("CREATE TABLE `$table` (" . implode(', ', $lines) . ") ENGINE={$data['type']}");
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

if (!function_exists('api_plugin_is_enabled')) {
	// A test lists plugins in $GLOBALS['__test_disabled_plugins'] to turn them off.
	function api_plugin_is_enabled($plugin) {
		return !in_array($plugin, $GLOBALS['__test_disabled_plugins'] ?? array(), true);
	}
}

if (!function_exists('api_user_realm_auth')) {
	function api_user_realm_auth($filename = '') {
		return true;
	}
}

if (!function_exists('send_mail')) {
	// $GLOBALS['__test_mail_errors'][$to] makes the mail to an address fail.
	function send_mail($to, $from, $subject, $body, $attachments = '', $headers = '', $html = false) {
		$GLOBALS['__test_mails'][] = array($to, $subject, $body);

		return $GLOBALS['__test_mail_errors'][$to] ?? '';
	}
}

if (!function_exists('api_plugin_hook_function')) {
	// A test lists the callables answering a hook, in order, in $GLOBALS['__test_hooks'][$name].
	function api_plugin_hook_function($name, $parm = null) {
		foreach ($GLOBALS['__test_hooks'][$name] ?? array() as $function) {
			$parm = $function($parm);
		}

		return $parm;
	}
}

$GLOBALS['__test_enabled_hooks_calls'] = array();

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['__test_enabled_hooks_calls'][] = $plugin;

		return true;
	}
}

if (!function_exists('get_current_page')) {
	function get_current_page() {
		return isset($GLOBALS['__test_current_page']) ? $GLOBALS['__test_current_page'] : '';
	}
}

if (!function_exists('test_set_current_page')) {
	function test_set_current_page($page) {
		$GLOBALS['__test_current_page'] = $page;
	}
}

if (!function_exists('read_config_option')) {
	// Like core's CLI, a value in $config['config_options_array'] wins, unless $force.
	function read_config_option($name, $force = false) {
		// Like core, null for a setting never saved, which differs from one saved blank.
		return ($force ? null : $GLOBALS['config']['config_options_array'][$name] ?? null) ?? $GLOBALS['__test_config'][$name] ?? null;
	}
}

if (!function_exists('set_config_option')) {
	// Like core, the new value is what a later read_config_option() returns,
	// and the CLI settings cache is emptied (lib/functions.php set_config_option()).
	// Cacti 1.2.31 and older leave the value itself in place of the cache: a test
	// sets $GLOBALS['__test_released_core'] for that.
	function set_config_option($config_name, $value, $remote = false) {
		$GLOBALS['__test_config_writes'][] = array($config_name, $value);
		$GLOBALS['__test_config'][$config_name] = $value;
		$GLOBALS['config']['config_options_array'] = empty($GLOBALS['__test_released_core']) ? array() : $value;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	// variadic like core's __(), which takes printf arguments before the domain
	function __($text, ...$args) {
		// A test that checks a message sets this; the last argument is the domain.
		if (!empty($GLOBALS['__test_format_i18n']) && cacti_sizeof($args) > 1) {
			return vsprintf($text, array_slice($args, 0, -1));
		}

		return $text;
	}
}

if (!function_exists('__esc')) {
	function __esc($text, ...$args) {
		return htmlspecialchars(__($text, ...$args), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('cacti_count')) {
	function cacti_count($array) {
		return is_array($array) || $array instanceof Countable ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	// Same parameters as core; every realm is allowed in the unit tests.
	function is_realm_allowed($realm, $check_user = false) {
		return true;
	}
}

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = '', $force = false) {
		return $GLOBALS['__test_user_settings'][$name] ?? $default;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value, $user = -1) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]);
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0, $baseu = 1024) {
		return number_format((float) $number, (int) $decimals);
	}
}

if (!function_exists('get_policies')) {
	function get_policies($user_id) {
		return array(array('id' => $user_id, 'type' => 'user', 'policy_hosts' => 2));
	}
}

if (!function_exists('get_policy_where')) {
	// Records the call; the policy itself is Cacti's and is not reproduced here.
	function get_policy_where($graph_auth_method, $policies, $sql_where) {
		$GLOBALS['__test_policy_where_calls'][] = array($graph_auth_method, $policies, $sql_where);

		return $sql_where . ' AND (hmib_test_policy)';
	}
}

if (!function_exists('hmib_test_allow_devices')) {
	// Make the device list query of includes/permissions.php return $ids.
	function hmib_test_allow_devices(array $ids) {
		$GLOBALS['__test_allowed_devices'] = $ids;

		hmib_test_mock_db('db_fetch_assoc', 'hmib_test_policy', function () {
			return array_map(function ($id) {
				return array('id' => (string) $id);
			}, $GLOBALS['__test_allowed_devices'] ?? array());
		});
	}
}


if (!function_exists('raise_message')) {
	// Records each message, so a test can check what the user is told.
	function raise_message($id, $text = '', $level = 0) {
		$GLOBALS['__test_raised_messages'][] = array($id, $text, $level);
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return '';
	}
}

if (!function_exists('get_nfilter_request_var')) {
	// A test sets $GLOBALS['__test_request'] to give a request variable a value.
	function get_nfilter_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('get_filter_request_var')) {
	// Same parameters as core; the request is never set in the unit tests.
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
		return '';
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

// As core's include/global_constants.php.
if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 1);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 3);
}

if (!defined('MESSAGE_LEVEL_WARN')) {
	define('MESSAGE_LEVEL_WARN', 2);
}

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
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
 * Define one function from a plugin source file that cannot be included.
 *
 * hmib.php, hmib_types.php, poller_hmib.php and poller_graphs.php chdir(),
 * include Cacti's auth or CLI bootstrap, or exit at the top level, so a test
 * cannot include them. The function is cut out of the source text and defined
 * here, so the test runs the production code rather than a copy of it. The
 * text is written to a private temporary file, required, and deleted.
 *
 * @param string      $file  Plugin-relative source file.
 * @param string      $name  Function to define.
 * @param string|null $alias Name to define it under instead, for a function
 *                           that another test file replaces with a stub.
 *
 * @return void
 */
if (!function_exists('hmib_test_define_function')) {
	function hmib_test_define_function($file, $name, $alias = null) {
		if (function_exists($alias ?? $name)) {
			return;
		}

		$source = plugin_test_read_source($file);

		if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}\n/ms', $source, $match, PREG_OFFSET_CAPTURE)) {
			throw new RuntimeException("Unable to locate {$name}() in {$file}");
		}

		$start = 1 + substr_count(substr($source, 0, $match[0][1]), "\n");
		$match = array($match[0][0]);

		if ($alias !== null) {
			$match[0] = 'function ' . $alias . substr($match[0], strlen('function ' . $name));
		}

		// tempnam() creates the file exclusively with mode 0600; the path is
		// built from nothing a request or the source file can influence.
		$path = tempnam(sys_get_temp_dir(), 'hmib');

		if ($path === false) {
			throw new RuntimeException("Unable to create a temporary file for {$name}()");
		}

		try {
			file_put_contents($path, "<?php\n" . $match[0]);

			// Lets tests/support/coverage.php report the function's lines, its first to its last, under the real file.
			$GLOBALS['__hmib_function_map'][$path] = array($file, $start, $start + substr_count($match[0], "\n") - 1);

			require $path;
		} finally {
			unlink($path);
		}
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
function hmib_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}
