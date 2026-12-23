<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Remote data collectors (includes/remote.php and the main run of
 * poller_hmib.php): the switch to the main database, the hosts each poller
 * collects, and the steps only the main poller runs.
 *
 * The script's own top level is run as a subprocess in a fake Cacti tree
 * whose include/cli_check.php stands in for Cacti's bootstrap and logs every
 * database call and setting read; process_hosts() is cut out of the source as
 * in poller_hmib_check_host_test.php.
 */

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__exec_background'][] = $filename . $args;
	}
}

if (!function_exists('debug')) {
	function debug($message) {
		$GLOBALS['__debug_out'][] = (string) $message;
	}
}

const HMIB_REMOTE_TEST_FIELDS = array('default', 'hostname', 'username', 'password', 'port', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca');

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../includes/health.php';
	require_once __DIR__ . '/../../includes/locks.php';
	require_once __DIR__ . '/../../includes/events.php';
	require_once __DIR__ . '/../../includes/thresholds.php';
	require_once __DIR__ . '/../../includes/remote.php';
	require_once __DIR__ . '/../../includes/alarms.php';
	require_once __DIR__ . '/../../includes/watch.php';

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	defined('HMIB_DISCOVERY_TIMEOUT') || define('HMIB_DISCOVERY_TIMEOUT', 0.4);
	defined('HMIB_TASK_TIMEOUT') || define('HMIB_TASK_TIMEOUT', 1200);

	foreach (array('process_hosts', 'hmib_poller_lock', 'hmib_poller_unlock', 'runCollector', 'autoDiscoverHosts', 'hmib_launch_workers', 'process_host', 'hmib_wait_workers', 'hmib_update_summaries', 'process_graphs') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
});

beforeEach(function () {
	$GLOBALS['__remote_restore'] = array('config' => $GLOBALS['config']);

	foreach (array('database_', 'rdatabase_') as $prefix) {
		foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
			$GLOBALS['__remote_restore']['globals'][$prefix . $field] = $GLOBALS[$prefix . $field] ?? null;
		}
	}

	hmib_test_reset_db_mocks();
	unset($GLOBALS['hmib_local_db'], $GLOBALS['hmib_local_paths'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_config_writes']    = array();
	$GLOBALS['__exec_background']       = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_disabled_plugins'] = array('maint', 'alarmmanager', 'thold');
});

afterEach(function () {
	$GLOBALS['config'] = $GLOBALS['__remote_restore']['config'];

	foreach ($GLOBALS['__remote_restore']['globals'] as $name => $value) {
		if ($value === null) {
			unset($GLOBALS[$name]);
		} else {
			$GLOBALS[$name] = $value;
		}
	}

	unset($GLOBALS['hmib_local_db'], $GLOBALS['hmib_local_paths'], $GLOBALS['database_sessions'], $GLOBALS['hmib_on_behalf'], $GLOBALS['hmib_task_registry_converted']);
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

/** Sets up a remote's two servers: config.php's local one and the main one. */
function hmib_test_remote_servers(string $connection, int $poller_id = 3): void {
	$GLOBALS['config']['poller_id']  = $poller_id;
	$GLOBALS['config']['connection'] = $connection;

	foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
		$GLOBALS['database_' . $field]  = 'local_' . $field;
		$GLOBALS['rdatabase_' . $field] = 'main_' . $field;
	}

	$GLOBALS['database_sessions'] = array(
		'local_hostname:local_port:local_default' => 'local connection',
		'main_hostname:main_port:main_default'    => 'main connection',
	);
}

/** The connection Cacti's db_* functions use when none is passed. */
function hmib_test_default_connection(): ?string {
	return $GLOBALS['database_sessions'][$GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default']] ?? null;
}

/**
 * Runs poller_hmib.php as a subprocess in a fake Cacti tree.
 *
 * @param string[] $args      Command line arguments.
 * @param array    $harness   poller_id, connection and settings for the stub bootstrap.
 *
 * @return array{exit: int, out: string, log: array<int, array>}
 */
function hmib_test_poller_script(array $args, array $harness): array {
	$root = sys_get_temp_dir() . '/hmib-remote-' . bin2hex(random_bytes(6));
	$hmib = $root . '/plugins/hmib';

	mkdir($hmib . '/includes', 0700, true);
	mkdir($root . '/include', 0700);
	mkdir($root . '/lib', 0700);

	copy(__DIR__ . '/../../poller_hmib.php', $hmib . '/poller_hmib.php');

	foreach (glob(__DIR__ . '/../../includes/*.php') as $file) {
		copy($file, $hmib . '/includes/' . basename($file));
	}

	foreach (array('poller.php', 'snmp.php', 'ping.php') as $file) {
		file_put_contents($root . '/lib/' . $file, "<?php\n");
	}

	// Stands in for include/global.php on a remote: both servers connected, settings primed from the local one.
	file_put_contents($root . '/include/cli_check.php', <<<'PHP'
<?php
$__harness = json_decode(getenv('HMIB_TEST_HARNESS'), true);
$config    = array('poller_id' => $__harness['poller_id'], 'connection' => $__harness['connection'], 'base_path' => dirname(__DIR__), 'library_path' => dirname(__DIR__) . '/lib', 'config_options_array' => array('log_verbosity' => '1', 'hmib_enabled' => 'local copy'));

foreach (array('default', 'hostname', 'username', 'password', 'port', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca') as $__field) {
	${'database_' . $__field}  = 'local_' . $__field;
	${'rdatabase_' . $__field} = 'main_' . $__field;
}

$database_sessions = array('local_hostname:local_port:local_default' => 'local', 'main_hostname:main_port:main_default' => 'main');

function hmib_harness_log(array $entry) {
	file_put_contents(getenv('HMIB_TEST_LOG'), json_encode($entry) . "\n", FILE_APPEND);
}

function hmib_harness_db($fn, $sql) {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	hmib_harness_log(array('fn' => $fn, 'sql' => $sql, 'db' => $database_sessions["$database_hostname:$database_port:$database_default"] ?? null));
}

function db_execute($sql) { hmib_harness_db(__FUNCTION__, $sql); return true; }
function db_execute_prepared($sql, $params = array()) { hmib_harness_db(__FUNCTION__, $sql); return true; }
function db_fetch_assoc($sql) { hmib_harness_db(__FUNCTION__, $sql); return array(); }
function db_fetch_assoc_prepared($sql, $params = array()) { hmib_harness_db(__FUNCTION__, $sql); return array(); }
function db_fetch_row($sql) { hmib_harness_db(__FUNCTION__, $sql); return array(); }
function db_fetch_row_prepared($sql, $params = array()) { hmib_harness_db(__FUNCTION__, $sql); return array(); }
function db_fetch_cell($sql) { hmib_harness_db(__FUNCTION__, $sql); return ''; }
function db_fetch_cell_prepared($sql, $params = array()) { hmib_harness_db(__FUNCTION__, $sql); return ''; }

function read_config_option($name, $force = false) {
	global $config, $database_hostname, $database_port, $database_default, $database_sessions;

	hmib_harness_log(array('fn' => 'read_config_option', 'name' => $name, 'db' => $database_sessions["$database_hostname:$database_port:$database_default"] ?? null, 'cached' => array_keys($config['config_options_array'] ?? array()), 'on_behalf' => $GLOBALS['hmib_on_behalf'] ?? null));

	return $GLOBALS['__harness']['settings'][$name] ?? '';
}

// Like core, a write empties the CLI settings cache.
function set_config_option($name, $value) {
	global $config, $database_hostname, $database_port, $database_default, $database_sessions;

	hmib_harness_log(array('fn' => 'set_config_option', 'name' => $name, 'db' => $database_sessions["$database_hostname:$database_port:$database_default"] ?? null));
	$config['config_options_array'] = array();
}

function api_plugin_is_enabled($plugin) { return true; }
function cacti_sizeof($array) { return is_countable($array) ? count($array) : 0; }
function cacti_log($message) { hmib_harness_log(array('fn' => 'cacti_log', 'message' => $message)); }
function __($text) { return $text; }
PHP);

	$log = $root . '/calls.log';
	touch($log);

	try {
		$process = proc_open(array_merge(array(PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $hmib . '/poller_hmib.php'), $args), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array('HMIB_TEST_HARNESS' => json_encode($harness), 'HMIB_TEST_LOG' => $log));
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($process);

		return array('exit' => $exit, 'out' => $out . $err, 'log' => array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($log)))));
	} finally {
		exec('rm -rf ' . escapeshellarg($root));
	}
}

/**
 * Runs the main run's process_hosts() as poller $poller_id with a mocked
 * database, recording every fetch.
 *
 * @param int           $poller_id This poller.
 * @param array         $hosts     The rows the hosts query returns.
 * @param int[]         $on_behalf The hosts hmib_on_behalf_hosts() finds.
 * @param callable|null $mocks     Adds mocks that take precedence over these.
 *
 * @return array<int, array{fn: string, sql: string, params: array, statements: int, added: int}>
 *         The fetches made, each with the number of statements and columns added before it.
 */
function hmib_test_process_hosts(int $poller_id, array $hosts, array $on_behalf = array(), ?callable $mocks = null): array {
	$GLOBALS['config']['library_path'] = hmib_test_lib_stub();
	$GLOBALS['config']['poller_id']    = $poller_id;
	$GLOBALS['hmib_task_registry_converted'] = false;
	$GLOBALS['start']    = microtime(true);
	$GLOBALS['seed']     = 77;
	$GLOBALS['forcerun'] = false;
	$GLOBALS['debug']    = false;
	$GLOBALS['__test_config'] += array('path_php_binary' => '/usr/bin/php', 'hmib_concurrent_processes' => '5', 'hmib_autopurge' => 'on', 'poller_interval' => '60');

	hmib_test_mock_db('db_fetch_cell', 'GET_LOCK', '1');
	hmib_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', '1');
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_hmib_processes', 0);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSystem AS hm', $hosts);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT id FROM host', array_map(fn ($id) => array('id' => $id), $on_behalf));
	hmib_test_mock_db('db_fetch_assoc', 'SELECT id FROM poller', array(array('id' => '3'), array('id' => '4')));

	if ($mocks !== null) {
		$mocks();
	}

	$fetches = array();

	foreach (array('db_fetch_assoc', 'db_fetch_assoc_prepared', 'db_fetch_row', 'db_fetch_row_prepared', 'db_fetch_cell', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, function ($sql, $params) use ($fn, &$fetches) {
			$fetches[] = array('fn' => $fn, 'sql' => $sql, 'params' => $params, 'statements' => count($GLOBALS['__test_db_calls']), 'added' => count($GLOBALS['__test_added_columns'] ?? array()));

			return false;
		}, null);
	}

	ob_start();

	try {
		process_hosts();
	} finally {
		ob_end_clean();
	}

	return $fetches;
}

/** An empty stand-in for core's lib/, which the lock and setup code include. */
function hmib_test_lib_stub(): string {
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/poller.php', "<?php\n");
	file_put_contents($stub . '/database.php', "<?php\n");

	return $stub;
}

/** Whether a fetch or statement containing $needle was made. */
function hmib_test_ran(array $fetches, string $needle): bool {
	foreach (array_merge($fetches, $GLOBALS['__test_db_calls']) as $call) {
		if (strpos($call['sql'], $needle) !== false) {
			return true;
		}
	}

	return false;
}

/** The settings written, by name. */
function hmib_test_written(): array {
	return array_column($GLOBALS['__test_config_writes'], 1, 0);
}

it('switches the default connection to the main database when online', function () {
	hmib_test_remote_servers('online');
	$GLOBALS['config']['config_options_array'] = array('log_verbosity' => '1', 'path_php_binary' => '/usr/bin/php');

	// This poller's own paths are kept, like core's replication keeps them.
	hmib_test_mock_db('db_fetch_assoc', 'FROM settings', array(array('name' => 'path_php_binary', 'value' => '/opt/php/bin/php')));

	expect(hmib_remote_use_main_db())->toBeTrue();

	foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
		expect($GLOBALS['database_' . $field])->toBe('main_' . $field);
	}

	expect(hmib_test_default_connection())->toBe('main connection');
	expect($GLOBALS['config']['config_options_array'])->toBe(array('path_php_binary' => '/opt/php/bin/php'));

	// Around the Alarm Manager call, and back.
	hmib_remote_use_local_db();

	foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
		expect($GLOBALS['database_' . $field])->toBe('local_' . $field);
	}

	expect(hmib_test_default_connection())->toBe('local connection');

	hmib_remote_restore_main_db();

	expect(hmib_test_default_connection())->toBe('main connection');
	expect($GLOBALS['database_ssl_ca'])->toBe('main_ssl_ca');
});

it('leaves the main poller on its own database', function () {
	hmib_test_remote_servers('online', 1);

	expect(hmib_remote_use_main_db())->toBeTrue();
	hmib_remote_use_local_db();
	hmib_remote_restore_main_db();

	expect(hmib_test_default_connection())->toBe('local connection');
	expect($GLOBALS['database_hostname'])->toBe('local_hostname');
});

it('reads no setting before it points at the main database', function () {
	$run = hmib_test_poller_script(array('-M'), array('poller_id' => 3, 'connection' => 'online', 'settings' => array()));

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toContain('WARNING: The Host Mib Collection is Down!');

	$reads = array_values(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'read_config_option'));

	expect($reads)->not->toBe(array());

	foreach ($reads as $read) {
		expect($read['db'])->toBe('main');
	}

	// The values primed from the local copy are gone before the first read.
	expect($reads[0]['cached'])->toBe(array());

	// Only this poller's paths are read locally; everything else goes to main.
	$local = array_values(array_filter($run['log'], fn ($entry) => ($entry['db'] ?? '') === 'local'));

	expect($local)->toHaveCount(1);
	expect($local[0]['sql'])->toStartWith('SELECT name, value FROM settings');
});

it('exits without errors when the remote is offline', function () {
	hmib_test_remote_servers('offline');

	expect(hmib_remote_use_main_db())->toBeFalse();
	expect(hmib_test_default_connection())->toBe('local connection');

	$run = hmib_test_poller_script(array('-M'), array('poller_id' => 3, 'connection' => 'offline', 'settings' => array('hmib_enabled' => 'on')));

	expect($run['exit'])->toBe(0);
	expect(preg_match_all('/^NOTE: /m', $run['out']))->toBe(1);
	expect(trim($run['out']))->toStartWith('NOTE: ');
	expect($run['log'])->toBe(array());
});

it('takes --on-behalf only as a bare switch', function () {
	$settings = array('poller_id' => 1, 'connection' => 'online', 'settings' => array());

	$run = hmib_test_poller_script(array('--host-id=5', '--on-behalf'), $settings);
	expect($run['log'][0]['on_behalf'])->toBeTrue();

	$run = hmib_test_poller_script(array('--host-id=5'), $settings);
	expect($run['log'][0]['on_behalf'])->toBeFalse();

	$run = hmib_test_poller_script(array('--host-id=5', '--on-behalf=0'), $settings);
	expect($run['out'])->toContain('ERROR: Invalid Parameter --on-behalf=0');
	expect($run['log'])->toBe(array());
});

it('selects only its own hosts on a remote', function () {
	$params = array();

	hmib_test_remote_servers('online');

	expect(hmib_poller_hosts_sql($params))->toBe("host.deleted = '' AND host.poller_id = ?");
	expect($params)->toBe(array(3));
	expect(hmib_on_behalf_hosts())->toBe(array());

	$fetches = hmib_test_process_hosts(3, array(
		array('host_id' => '30', 'description' => 'thirty', 'hostname' => 'h30'),
	));

	$query = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], 'FROM plugin_hmib_hrSystem AS hm') !== false));

	expect($query)->toHaveCount(1);
	expect($query[0]['sql'])->toContain("host.deleted = '' AND host.poller_id = ?");
	expect($query[0]['params'])->toBe(array(3));
	expect(hmib_test_ran($fetches, 'FROM poller'))->toBeFalse();
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($GLOBALS['__exec_background'][0])->toContain('--host-id=30 ')->not->toContain('--on-behalf');
});

it('collects for remotes without a fresh heartbeat on main, without alarm counting', function () {
	$GLOBALS['__test_config'] = array('poller_interval' => '60', 'hmib_poller_heartbeat_3' => (string) (time() - 30), 'hmib_poller_heartbeat_4' => (string) (time() - 181));

	expect(hmib_remote_active(3))->toBeTrue();
	expect(hmib_remote_active(4))->toBeFalse();
	expect(hmib_remote_active(5))->toBeFalse();

	$fetches = hmib_test_process_hosts(1, array(
		array('host_id' => '10', 'description' => 'ten', 'hostname' => 'h10'),
		array('host_id' => '40', 'description' => 'forty', 'hostname' => 'h40'),
	), array(40));

	// Every host but those of remotes that run hmib themselves.
	$query = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], 'FROM plugin_hmib_hrSystem AS hm') !== false));

	expect($query[0]['sql'])->toContain("host.deleted = '' AND host.poller_id NOT IN (?)");
	expect($query[0]['params'])->toBe(array(3));

	$behalf = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], 'SELECT id FROM host') !== false));

	expect($behalf[0]['sql'])->toContain('poller_id > 1');
	expect($behalf[0]['params'])->toBe(array(3));

	$launched = implode("\n", $GLOBALS['__exec_background']);

	expect($launched)->toMatch('/--host-id=10 (?!.*--on-behalf).*$/m');
	expect($launched)->toMatch('/--host-id=40 .*--on-behalf/');

	// A worker started with --on-behalf counts nothing towards an alarm.
	$GLOBALS['hmib_on_behalf'] = true;
	$GLOBALS['__test_db_calls'] = array();

	hmib_alarms_after_collection(array('id' => 40, 'status' => 3, 'hostname' => 'h40', 'description' => 'forty', 'poller_id' => 4), array('hrSystem' => 'failed'));

	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

/** Whether the threshold alarms were closed for thold, which hmib_threshold_mode_sync() does in thold mode. */
function hmib_test_closed_for_thold(array $fetches): bool {
	foreach ($fetches as $call) {
		if (strpos($call['sql'], "a.status = 'raised' AND a.kind IN") !== false && $call['params'] === HMIB_THRESHOLD_KINDS) {
			return true;
		}
	}

	return false;
}

it('runs summaries, purge, graphs and Intropage only on main', function () {
	// thold enabled, so the threshold mode sync has something to do
	$GLOBALS['__test_disabled_plugins'] = array('maint', 'alarmmanager');

	$remote = hmib_test_process_hosts(3, array());

	expect(hmib_test_ran($remote, 'cpuPercent'))->toBeFalse();
	expect(hmib_test_ran($remote, 'WHERE host.id IS NULL'))->toBeFalse();
	expect(hmib_test_ran($remote, 'DELETE o FROM plugin_hmib_alarm_outbox'))->toBeFalse();
	expect(hmib_test_ran($remote, 'SELECT DISTINCT a.host_id'))->toBeFalse();
	expect(hmib_test_ran($remote, 'SELECT DISTINCT poller_id'))->toBeFalse();
	expect(preg_grep('/poller_graphs\.php/', $GLOBALS['__exec_background']))->toBe(array());
	expect(hmib_test_closed_for_thold($remote))->toBeFalse();
	expect(hmib_test_written())->not->toHaveKey('stats_hmib');
	expect(hmib_test_written())->toHaveKey('stats_hmib_3');
	expect(hmib_test_written()['hmib_poller_heartbeat_3'])->toBeGreaterThanOrEqual(time() - 5);

	// The remote sends its own rows.
	$outbox = array_values(array_filter($remote, fn ($call) => strpos($call['sql'], "WHERE state = 'pending' AND poller_id = ?") !== false));

	expect($outbox[0]['params'])->toBe(array(3));

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']      = array();
	$GLOBALS['__test_config_writes'] = array();
	$GLOBALS['__exec_background']    = array();
	$GLOBALS['__test_config']        = array();

	$main = hmib_test_process_hosts(1, array());

	expect(hmib_test_ran($main, 'cpuPercent'))->toBeTrue();
	expect(hmib_test_ran($main, 'WHERE host.id IS NULL'))->toBeTrue();
	expect(hmib_test_ran($main, 'DELETE o FROM plugin_hmib_alarm_outbox'))->toBeTrue();
	expect(hmib_test_ran($main, 'SELECT DISTINCT a.host_id'))->toBeTrue();
	expect(hmib_test_ran($main, 'SELECT DISTINCT poller_id'))->toBeTrue();
	expect(preg_grep('/poller_graphs\.php/', $GLOBALS['__exec_background']))->toHaveCount(1);
	expect(hmib_test_closed_for_thold($main))->toBeTrue();
	expect(hmib_test_written())->toHaveKey('stats_hmib');
	expect(hmib_test_written())->toHaveKey('hmib_poller_heartbeat_1');
});

it('keeps the main run lock of each poller apart', function () {
	$GLOBALS['hmib_task_registry_converted'] = false;
	$GLOBALS['config']['poller_id']          = 3;
	$GLOBALS['config']['library_path']       = hmib_test_lib_stub();
	$locks = array();

	hmib_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', function ($sql, $params) use (&$locks) {
		$locks[] = array($sql, $params);

		return '1';
	});

	expect(hmib_poller_lock())->toBeTrue();
	expect($locks[0][0])->toContain("CONCAT('hmib_poller_', DATABASE(), '_', ?)");
	expect($locks[0][1])->toBe(array(3));
});

it('names per poller the settings each poller keeps', function () {
	$GLOBALS['config']['poller_id'] = 3;
	expect(hmib_poller_setting('stats_hmib'))->toBe('stats_hmib_3');

	$GLOBALS['config']['poller_id'] = 1;
	expect(hmib_poller_setting('stats_hmib'))->toBe('stats_hmib');
});

it('keeps its own paths when a setting it writes empties the settings cache', function () {
	hmib_test_remote_servers('online');
	hmib_test_mock_db('db_fetch_assoc', 'FROM settings', array(array('name' => 'path_php_binary', 'value' => '/opt/remote/bin/php')));

	expect(hmib_remote_use_main_db())->toBeTrue();

	hmib_test_reset_db_mocks();

	// main's binary, which this remote does not have; discovery is due, so its last run is written
	$GLOBALS['__test_config'] = array('path_php_binary' => '/usr/bin/php', 'hmib_autodiscovery' => 'on', 'hmib_autodiscovery_freq' => '300', 'hmib_autodiscovery_lastrun_3' => '0');

	hmib_test_process_hosts(3, array(
		array('host_id' => '30', 'description' => 'thirty', 'hostname' => 'h30'),
	));

	expect(hmib_test_written())->toHaveKey('hmib_autodiscovery_lastrun_3');
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($GLOBALS['__exec_background'][0])->toStartWith('/opt/remote/bin/php -q ');
	expect(read_config_option('path_php_binary'))->toBe('/opt/remote/bin/php');

	// Alarm Manager may write a setting on the local database.
	hmib_remote_use_local_db();
	set_config_option('alarmmanager_last', '1');
	hmib_remote_restore_main_db();

	expect(read_config_option('path_php_binary'))->toBe('/opt/remote/bin/php');
});

it('sends the alarms of a remote through its local database, then goes back to main', function (bool $throws) {
	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();

	$GLOBALS['__test_disabled_plugins'] = array('maint', 'thold');

	hmib_test_mock_db('db_fetch_assoc_prepared', "WHERE state = 'pending' AND poller_id = ?", array(
		array('id' => 5, 'alarm_id' => 7, 'host_id' => 30, 'transition' => 'raised', 'payload' => json_encode(array('alarm_key' => 'hmib:30:cpu', 'episode_id' => 1)), 'attempts' => 0, 'created_ts' => time()),
	));

	$seen   = array();
	$counts = hmib_alarms_dispatch(3, function (array $event) use (&$seen, $throws) {
		$seen[] = hmib_test_default_connection();

		if ($throws) {
			throw new RuntimeException('boom');
		}

		return array('status' => 'accepted');
	}, fn (int $host_id) => false);

	expect($seen)->toBe(array('local connection'));
	expect(hmib_test_default_connection())->toBe('main connection');
	expect($GLOBALS['database_ssl_ca'])->toBe('main_ssl_ca');
	expect($counts[$throws ? 'retry' : 'delivered'])->toBe(1);

	$update = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'UPDATE plugin_hmib_alarm_outbox SET state') === 0));

	expect($update[0]['params'])->toBe($throws ? array('pending', 1, 'boom', 5) : array('delivered', 1, '', 5));
})->with(array('returns' => array(false), 'throws' => array(true)));

it('writes its heartbeat as soon as it holds the run lock, and while its earlier run holds it', function () {
	$seen = null;

	hmib_test_process_hosts(3, array(), array(), function () use (&$seen) {
		hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSystem AS hm', function () use (&$seen) {
			$seen = array_key_exists('hmib_poller_heartbeat_3', hmib_test_written());

			return array();
		});
	});

	expect($seen)->toBeTrue();

	// The lock is refused: this poller's previous run is still collecting.
	$run = hmib_test_poller_script(array('-M'), array('poller_id' => 3, 'connection' => 'online', 'settings' => array('hmib_enabled' => 'on')));

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toContain('Another Host Mib Collector is still running');

	$writes = array_values(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'set_config_option'));

	expect(array_column($writes, 'name'))->toBe(array('hmib_poller_heartbeat_3'));
	expect($writes[0]['db'])->toBe('main');
});

it('decides once per run which remotes main collects for', function () {
	$GLOBALS['__test_config'] = array('poller_interval' => '60', 'hmib_poller_heartbeat_3' => (string) time(), 'hmib_poller_heartbeat_4' => (string) (time() - 600));

	hmib_test_process_hosts(1, array(), array(), function () {
		// Remote 4's first heartbeat lands just after main read the host list.
		hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSystem AS hm', function () {
			$GLOBALS['__test_config']['hmib_poller_heartbeat_4'] = (string) time();

			return array(
				array('host_id' => '10', 'description' => 'ten', 'hostname' => 'h10'),
				array('host_id' => '40', 'description' => 'forty', 'hostname' => 'h40'),
			);
		});

		// the hosts of remotes, as the database answers for the pollers left out
		hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT id FROM host', function ($sql, $params) {
			return array_values(array_map(fn ($id) => array('id' => $id), array_keys(array_diff(array(30 => 3, 40 => 4), $params))));
		});
	});

	$launched = implode("\n", $GLOBALS['__exec_background']);

	expect($launched)->toMatch('/--host-id=10 (?!.*--on-behalf).*$/m');
	expect($launched)->toMatch('/--host-id=40 .*--on-behalf/');
});

it('sets up the shared tables one poller at a time', function (int $poller_id) {
	$GLOBALS['__test_added_columns'] = array();

	$fetches = hmib_test_process_hosts($poller_id, array());
	$lock    = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], "GET_LOCK(CONCAT('hmib_setup_', DATABASE())") !== false));
	$release = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], "RELEASE_LOCK(CONCAT('hmib_setup_', DATABASE()))") !== false));

	expect($lock)->toHaveCount(1);
	expect($release)->toHaveCount(1);

	$creates = array_keys(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'CREATE TABLE') !== false));

	expect($creates)->not->toBe(array());
	expect(min($creates))->toBeGreaterThanOrEqual($lock[0]['statements']);
	expect(max($creates))->toBeLessThan($release[0]['statements']);

	// every column is added under the lock
	expect($lock[0]['added'])->toBe(0);
	expect($release[0]['added'])->toBe(count($GLOBALS['__test_added_columns']));
	expect($release[0]['added'])->toBeGreaterThan(0);
})->with(array('remote' => array(3), 'main' => array(1)));

it('leaves the fleet-wide cleanup to main', function () {
	$GLOBALS['__test_config'] = array('hmib_history_retention_days' => '90');

	$remote = hmib_test_process_hosts(3, array());

	foreach (array('OR host.status=1', 'DELETE FROM plugin_hmib_hrSWRun_events', 'DELETE FROM plugin_hmib_hrSWRun_last_seen', 'hmib\_poll\_run') as $needle) {
		expect(hmib_test_ran($remote, $needle))->toBeFalse();
	}

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array('hmib_history_retention_days' => '90');

	$main = hmib_test_process_hosts(1, array());

	foreach (array('OR host.status=1', 'DELETE FROM plugin_hmib_hrSWRun_events', 'DELETE FROM plugin_hmib_hrSWRun_last_seen', 'hmib\_poll\_run') as $needle) {
		expect(hmib_test_ran($main, $needle))->toBeTrue();
	}
});
