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

require_once __DIR__ . '/../support/remote.php';
require_once __DIR__ . '/../support/e2e.php';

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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../includes/health.php';
	require_once __DIR__ . '/../../includes/locks.php';
	require_once __DIR__ . '/../../includes/events.php';
	require_once __DIR__ . '/../../includes/thresholds.php';
	require_once __DIR__ . '/../../includes/remote.php';
	require_once __DIR__ . '/../../includes/alarms.php';
	require_once __DIR__ . '/../../includes/watch.php';
	require_once __DIR__ . '/../../includes/remote_sync.php';
	require_once __DIR__ . '/../../includes/thold.php';

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	defined('HMIB_DISCOVERY_TIMEOUT') || define('HMIB_DISCOVERY_TIMEOUT', 0.4);
	defined('HMIB_TASK_TIMEOUT') || define('HMIB_TASK_TIMEOUT', 1200);

	foreach (array('process_hosts', 'hmib_poller_lock', 'hmib_poller_unlock', 'runCollector', 'autoDiscoverHosts', 'hmib_launch_workers', 'process_host', 'hmib_wait_workers', 'hmib_update_summaries', 'process_graphs') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
});

beforeEach(function () {
	hmib_test_remote_save();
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
	hmib_test_remote_restore();
	unset($GLOBALS['hmib_task_registry_converted'], $GLOBALS['__test_released_core']);
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

// What set_config_option() leaves of the settings cache, for $GLOBALS['__test_released_core'].
dataset('cores', array('newest core' => false, 'released core' => true));

/**
 * Runs poller_hmib.php as a subprocess in a fake Cacti tree.
 *
 * @param string[] $args      Command line arguments.
 * @param array    $harness   poller_id, connection and settings for the stub bootstrap; answers,
 *                            what a query containing the key returns; lost_at, the text in a launch
 *                            or a statement from which on the main server is out of reach, and
 *                            lost_skip, how many of them pass before it is.
 *
 * @return array{exit: int, out: string, log: array<int, array>, asked_main: bool} asked_main: whether it
 *                            tried to connect to the main server.
 */
function hmib_test_poller_script(array $args, array $harness): array {
	$root = sys_get_temp_dir() . '/hmib-remote-' . bin2hex(random_bytes(6));
	$hmib = $root . '/plugins/hmib';

	mkdir($hmib . '/includes', 0700, true);
	mkdir($root . '/include', 0700);
	mkdir($root . '/lib', 0700);

	foreach (array('poller_hmib.php', 'setup.php', 'INFO') as $file) {
		copy(__DIR__ . '/../../' . $file, $hmib . '/' . $file);
	}

	foreach (glob(__DIR__ . '/../../includes/*.php') as $file) {
		copy($file, $hmib . '/includes/' . basename($file));
	}

	foreach (array('poller.php', 'snmp.php', 'ping.php', 'database.php', 'functions.php') as $file) {
		file_put_contents($root . '/lib/' . $file, "<?php\n");
	}

	// Stands in for include/global.php on a remote: both servers connected, settings primed from the local one.
	file_put_contents($root . '/include/cli_check.php', <<<'PHP'
<?php
define('POLLER_VERBOSITY_MEDIUM', 3);
define('COPYRIGHT_YEARS', '');
$__harness = json_decode(getenv('HMIB_TEST_HARNESS'), true);
$config    = array('poller_id' => $__harness['poller_id'], 'connection' => $__harness['connection'], 'base_path' => dirname(__DIR__), 'library_path' => dirname(__DIR__) . '/lib', 'config_options_array' => array('log_verbosity' => '1', 'hmib_enabled' => 'local copy'));

// A remote always tries to connect to main, unless its caller asked for no connection.
if ($config['poller_id'] > 1) {
	if (($conn_mode ?? '') === 'offline') {
		$config['connection'] = 'offline';
	} else {
		touch(getenv('HMIB_TEST_LOG') . '.main');
	}
}

foreach (array('default', 'hostname', 'username', 'password', 'port', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca') as $__field) {
	${'database_' . $__field}  = 'local_' . $__field;
	${'rdatabase_' . $__field} = 'main_' . $__field;
}

// These extensions are not loaded here, and the plugin declares its connections as PDO.
if (!function_exists('ctype_xdigit')) {
	function ctype_xdigit($text) { return preg_match('/^[0-9a-f]+$/i', $text) === 1; }
}

if (!class_exists('PDO')) {
	class PDO {}
}

class Hmib_Harness_Connection extends PDO {
	public function __construct(public string $name) {}
	public function inTransaction(): bool { return false; }
}

$local_db_cnn_id   = new Hmib_Harness_Connection('local');
$remote_db_cnn_id  = $config['connection'] === 'online' ? new Hmib_Harness_Connection('main') : false;
$database_sessions = array('local_hostname:local_port:local_default' => $local_db_cnn_id, 'main_hostname:main_port:main_default' => $remote_db_cnn_id);
$__lost            = false;

function hmib_harness_log(array $entry) {
	file_put_contents(getenv('HMIB_TEST_LOG'), json_encode($entry) . "\n", FILE_APPEND);
}

function hmib_harness_default() {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	return ($database_sessions["$database_hostname:$database_port:$database_default"] ?? false) ?: null;
}

function hmib_harness_lost($text) {
	static $seen = 0;

	return $GLOBALS['__lost'] = $GLOBALS['__lost'] || (strpos($text, $GLOBALS['__harness']['lost_at'] ?? 'never') !== false && $seen++ >= ($GLOBALS['__harness']['lost_skip'] ?? 0));
}

function hmib_harness_db($fn, $sql, $default, $log, $conn) {
	$db   = ($conn ?: hmib_harness_default())->name;
	$lost = $db === 'main' && hmib_harness_lost($sql);

	hmib_harness_log(array('fn' => $fn, 'sql' => $sql, 'db' => $db, 'logged' => $log, 'lost' => $lost));

	if ($lost) {
		return false;
	}

	foreach ($GLOBALS['__harness']['answers'] ?? array() as $needle => $answer) {
		if (strpos($sql, $needle) !== false) {
			return $answer;
		}
	}

	return $default;
}

function db_execute($sql, $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, true, $log, $conn); }
function db_execute_prepared($sql, $params = array(), $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, true, $log, $conn); }
function db_fetch_assoc($sql, $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, array(), $log, $conn); }
function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, array(), $log, $conn); }
function db_fetch_row($sql, $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, array(), $log, $conn); }
function db_fetch_row_prepared($sql, $params = array(), $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, array(), $log, $conn); }
function db_fetch_cell($sql, $col = '', $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, '', $log, $conn); }
function db_fetch_cell_prepared($sql, $params = array(), $col = '', $log = true, $conn = false) { return hmib_harness_db(__FUNCTION__, $sql, '', $log, $conn); }
function db_table_exists($table) { return true; }
function db_index_exists($table, $index) { return true; }
function db_column_exists($table, $column) { return true; }
function db_affected_rows() { return 1; }
function db_fetch_insert_id() { return 77; }
function db_error() { return ''; }

// Like core, a setting without a row has the default that the config_settings hook gave it, or else is null.
function read_config_option($name, $force = false) {
	global $config, $settings;

	$value = $GLOBALS['__harness']['settings'][$name] ?? array_merge(...array_values($settings ?? array()))[$name]['default'] ?? null;

	hmib_harness_log(array('fn' => 'read_config_option', 'name' => $name, 'value' => $value, 'db' => hmib_harness_default()->name, 'cached' => array_keys((array) ($config['config_options_array'] ?? array()))));

	return $value;
}

// Like core, a write empties the CLI settings cache, or replaces it as released versions do, and is always logged.
function set_config_option($name, $value) {
	global $config;

	$db = hmib_harness_default()->name;

	hmib_harness_log(array('fn' => 'set_config_option', 'name' => $name, 'db' => $db, 'logged' => true, 'lost' => $db === 'main' && hmib_harness_lost($name)));
	$config['config_options_array'] = $GLOBALS['__harness']['released_core'] ? $value : array();
}

function exec_background($filename, $args = '') { hmib_harness_lost($args); hmib_harness_log(array('fn' => 'exec_background', 'args' => $args)); }
// Only the system group answers.
function cacti_snmp_walk(...$args) { return $args[2] === '.1.3.6.1.2.1.25.1' ? array(array('oid' => '.1.3.6.1.2.1.25.1.5.0', 'value' => '2')) : false; }
function cacti_snmp_get(...$args) { return 'U'; }
function cacti_snmp_get_raw(...$args) { return 'U'; }
function db_get_table_column_types($table) { return array(); }
function array_rekey($array, $key, $values) { return array(); }
function api_plugin_is_enabled($plugin) { return $plugin === 'hmib'; }
function api_plugin_db_add_column($plugin, $table, $column) {}
function api_plugin_db_table_create($plugin, $table, $data) { db_execute("CREATE TABLE `$table`"); }
function cacti_sizeof($array) { return is_countable($array) ? count($array) : 0; }
function cacti_log($message) { hmib_harness_log(array('fn' => 'cacti_log', 'message' => $message)); }
function get_current_page() { return basename($_SERVER['SCRIPT_NAME']); }
function __($text) { return $text; }

// As api_plugin_run_plugin_hook() does for a plugin without an offline capability in its INFO.
if ($config['poller_id'] == 1 || $config['connection'] === 'online') {
	require_once dirname(__DIR__) . '/plugins/hmib/setup.php';
	hmib_config_arrays();
	hmib_config_settings();
}
PHP);

	$log = $root . '/calls.log';
	touch($log);

	$options     = array('-n', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr');
	$environment = array('HMIB_TEST_HARNESS' => json_encode($harness + array('released_core' => !empty($GLOBALS['__test_released_core']))), 'HMIB_TEST_LOG' => $log);
	$coverage    = hmib_e2e_php_options();

	// The copy's lines count as the plugin's. -n leaves pcov out, and no setting names its file.
	if ($coverage !== array() && preg_match('~/\S*pcov\.so~', (string) file_get_contents('/proc/self/maps'), $pcov)) {
		hmib_e2e_tag(test()->name());
		array_push($options, '-d', 'extension=' . $pcov[0], ...$coverage);
		$environment += array('HMIB_COVERAGE_DIR' => getenv('HMIB_COVERAGE_DIR'), 'HMIB_COVERAGE_PREFIXES' => $hmib);
	}

	try {
		$process = proc_open(array_merge(array(PHP_BINARY), $options, array($hmib . '/poller_hmib.php'), $args), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($process);

		return array('exit' => $exit, 'out' => $out . $err, 'log' => array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($log)))), 'asked_main' => file_exists($log . '.main'));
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
 * @param callable|null $mocks     Adds mocks that take precedence over these.
 *
 * @return array<int, array{fn: string, sql: string, params: array, statements: int, added: int}>
 *         The fetches made, each with the number of statements and columns added before it.
 */
function hmib_test_process_hosts(int $poller_id, array $hosts, ?callable $mocks = null): array {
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

/** The database calls of a script run; every one when $lost is null, else those made while main was, or was not, out of reach. */
function hmib_test_script_calls(array $run, ?bool $lost = null): array {
	return array_values(array_filter($run['log'], fn ($entry) => isset($entry['lost']) && ($lost === null || $entry['lost'] === $lost)));
}

/** Where a script run marked that it lost main, once for each time. */
function hmib_test_script_marks(array $run): array {
	return array_values(array_column(array_filter($run['log'], fn ($entry) => str_contains($entry['sql'] ?? '', 'INTO settings') && str_contains($entry['sql'], 'hmib_remote_lost')), 'db'));
}

/** What a script run launched. */
function hmib_test_script_launches(array $run): array {
	return array_values(array_column(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'exec_background'), 'args'));
}

/** The answer that has a script find Device 30, of this remote and up. */
function hmib_test_script_device(): array {
	return array('FROM host WHERE id = ?' => array_fill_keys(array('snmp_community', 'snmp_version', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1') + array('id' => '30', 'description' => 'd30', 'hostname' => 'h30', 'poller_id' => '3', 'status' => '3'));
}

/** A remote with collection and discovery on, Devices to collect and to discover, and every lock free. */
function hmib_test_remote_harness(string $connection, array $collect, array $discover = array()): array {
	return array(
		'poller_id'  => 3,
		'connection' => $connection,
		'settings'   => array('hmib_enabled' => 'on', 'hmib_remote_collection' => 'on', 'hmib_concurrent_processes' => '5', 'hmib_autodiscovery' => 'on', 'hmib_autodiscovery_freq' => '300', 'hmib_autodiscovery_lastrun' => '1', 'hmib_autodiscovery_lastrun_3' => '1'),
		'answers'    => array(
			'GET_LOCK'                        => '1',
			'@@session.time_zone'             => '+00:00',
			'FROM plugin_hmib_hrSystem AS hm' => array_map(fn ($id) => array('host_id' => $id, 'description' => "d$id", 'hostname' => "h$id"), $collect),
			'WHERE hs.host_id IS NULL'        => array_map(fn ($id) => array('id' => $id), $discover),
		),
	);
}

it('collects into the local database while cut off', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

	hmib_test_remote_servers('offline');

	expect(hmib_remote_use_main_db())->toBeFalse();
	expect(hmib_test_default_connection())->toBe('local connection');

	$harness = hmib_test_remote_harness('offline', array('30'), array('40'));
	$copies  = array('hmib_remote_config' => '2');
	$run     = hmib_test_poller_script(array('-M'), array('answers' => $copies + $harness['answers']) + $harness);

	expect($run['exit'])->toBe(0);
	expect(preg_grep('/main Cacti database/', explode("\n", $run['out'])))->toHaveCount(1);
	expect($run['out'])->toContain("NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB is collecting into the local database\n");
	expect($run['out'])->toContain('NOTE: Host Mib Polling Completed')->not->toContain('PHP ');
	expect(array_unique(array_filter(array_column($run['log'], 'db'))))->toBe(array('local'));

	// Its workers go where it went.
	$launches = hmib_test_script_launches($run);
	expect($launches)->toHaveCount(2);
	expect($launches[0])->toContain('--discover-host=40 ')->toEndWith(' --cut-off');
	expect($launches[1])->toContain('--host-id=30 ')->toEndWith(' --cut-off');

	// Without the copies it has no Devices or rules to work from.
	$run = hmib_test_poller_script(array('-M'), $harness);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toBe("NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB collection skipped\n");
	expect(array_unique(array_filter(array_column($run['log'], 'db'))))->toBe(array('local'));
	expect(array_unique(array_column($run['log'], 'fn')))->not->toContain('db_execute', 'db_execute_prepared', 'set_config_option');
})->with('cores');

it('takes the mode from the master', function () {
	$online  = hmib_test_remote_harness('online', array());
	$offline = hmib_test_remote_harness('offline', array());

	foreach (array('--host-id=30', '--discover-host=30') as $worker) {
		// The master was cut off; main is back since, or its outbox was not sent.
		$run = hmib_test_poller_script(array($worker, '--seed=7', '--cut-off'), $online);

		expect($run['exit'])->toBe(0);
		expect($run['out'])->toBe('');
		expect(array_unique(array_filter(array_column($run['log'], 'db'))))->toBe(array('local'));
		expect(array_filter($run['log'], fn ($entry) => str_starts_with($entry['sql'] ?? '', 'REPLACE INTO plugin_hmib_processes')))->toHaveCount(1);

		// The master was connected, or this is a Poll Now.
		$run = hmib_test_poller_script(array($worker, '--manual'), $offline);

		expect($run['exit'])->toBe(0);
		expect($run['out'])->toStartWith('WARNING: ')->toContain('Device[30]');
		expect(substr_count($run['out'], "\n"))->toBe(1);
		expect($run['log'])->toBe(array());
	}

	$run = hmib_test_poller_script(array('--host-id=30', '--cut-off=0'), $online);

	expect($run['out'])->toStartWith('ERROR: Invalid Parameter --cut-off=0');
	expect($run['log'])->toBe(array());
});

it('connects to the main server in every process but the workers of a cut-off run', function (array $args, bool $asks) {
	$run = hmib_test_poller_script($args, hmib_test_remote_harness('online', array()));

	expect($run['exit'])->toBe(0);
	expect($run['asked_main'])->toBe($asks);
})->with(array(
	'a main run'                 => array(array('-M'), true),
	'a collector'                => array(array('--host-id=30'), true),
	'a discovery worker'         => array(array('--discover-host=30'), true),
	'a cut-off collector'        => array(array('--host-id=30', '--cut-off'), false),
	'a cut-off discovery worker' => array(array('--discover-host=30', '--cut-off'), false),
	'an invalid switch'          => array(array('--host-id=30', '--cut-off=0'), true),
));

it('collects a Device while cut off, though core skips the hook that sets the OID maps', function (string $connection) {
	$harness             = hmib_test_remote_harness($connection, array());
	$harness['answers'] += hmib_test_script_device();

	$run = hmib_test_poller_script(array('--host-id=30', '--cut-off'), $harness);

	expect($run['out'])->toBe('');
	expect($run['exit'])->toBe(0);

	$stored = array_values(array_filter($run['log'], fn ($entry) => ($entry['sql'] ?? '') === 'UPDATE plugin_hmib_hrSystem SET users = ? WHERE host_id = ?'));
	expect(array_column($stored, 'db'))->toBe(array('local'));
})->with(array('offline', 'recovery', 'main answers again' => 'online'));

it('reads a setting without a row as its default while cut off', function (string $connection, array $args, array $defaults) {
	$harness             = hmib_test_remote_harness($connection, array());
	$harness['settings'] = array('hmib_enabled' => 'on', 'hmib_remote_collection' => 'on');
	$harness['answers'] += hmib_test_script_device() + array('hmib_remote_config' => '2');

	$run   = hmib_test_poller_script($args, $harness);
	$reads = array_column(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'read_config_option'), 'value', 'name');

	expect($run['exit'])->toBe(0);
	expect(array_intersect_key($reads, $defaults))->toEqual($defaults);
})->with(array(
	'a main run'                => array('offline', array('-M'), array('hmib_autodiscovery' => 'on', 'hmib_concurrent_processes' => '10', 'hmib_events_retention_days' => '30')),
	'a main run in recovery'    => array('recovery', array('-M'), array('hmib_autodiscovery' => 'on', 'hmib_concurrent_processes' => '10', 'hmib_events_retention_days' => '30')),
	// A frequency of null would turn the collector off.
	'a collector'               => array('offline', array('--host-id=30', '--cut-off'), array('hmib_hrStorage_freq' => '3600', 'hmib_alert_collection_failures' => '3')),
	'a collector, main is back' => array('online', array('--host-id=30', '--cut-off'), array('hmib_hrStorage_freq' => '3600', 'hmib_alert_collection_failures' => '3')),
));

it('only sends what is left while the setting is off', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

	$harness             = array('settings' => array('hmib_enabled' => 'on')) + hmib_test_remote_harness('online', array('30'));
	$harness['answers'] += array('SHOW TABLES LIKE' => 'the table');

	$run = hmib_test_poller_script(array('-M'), $harness);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toBe('');
	expect(array_values(array_filter($run['log'], fn ($entry) => preg_match('/^(db_execute|set_config)/', $entry['fn']) && !str_starts_with($entry['sql'] ?? '', 'SET SESSION '))))->toBe(array());
	expect(preg_grep('/GET_LOCK/', array_column($run['log'], 'sql')))->toBe(array());

	// Main holds an alarm that this remote has to send or close.
	$harness['answers'] = array('SELECT EXISTS' => '1') + $harness['answers'];
	$run                = hmib_test_poller_script(array('-M'), $harness);
	$sql                = array_column($run['log'], 'sql');

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toBe('');
	expect(array_values(array_unique(array_column(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'set_config_option'), 'name'))))->toBe(array('hmib_poller_heartbeat_3'));

	$sending = array_values(array_filter($run['log'], fn ($entry) => str_contains($entry['sql'] ?? '', "WHERE state = 'pending' AND poller_id = ?") && str_contains($entry['sql'], 'LIMIT 500')));
	expect(array_column($sending, 'db'))->toBe(array('main'));
	expect(preg_grep('/CREATE TABLE|plugin_hmib_hrSystem/', $sql))->toBe(array());
	expect(hmib_test_script_launches($run))->toBe(array());
})->with('cores');

it('stops a connected run when the main database goes away', function (bool $released, string $lost_at, int $launches, int $copies, array $discover = array(), int $skip = 0) {
	$GLOBALS['__test_released_core'] = $released;

	$harness = array('lost_at' => $lost_at, 'lost_skip' => $skip) + hmib_test_remote_harness('online', array('30', '31'), $discover);

	$run   = hmib_test_poller_script(array('-M'), $harness);
	$calls = hmib_test_script_calls($run);
	$late  = hmib_test_script_calls($run, true);

	expect($run['exit'])->toBe(0);
	expect($late)->not->toBe(array());

	// Core answers a logged statement on a lost connection with a slow reconnect.
	expect(array_filter($late, fn ($entry) => $entry['logged']))->toBe(array());

	expect(hmib_test_script_launches($run))->toHaveCount($launches);
	expect(preg_grep('/CONSISTENT SNAPSHOT/', array_column($calls, 'sql')))->toHaveCount($copies);
	expect(preg_grep('/LIMIT 500/', array_column($calls, 'sql')))->toBe(array());

	expect(hmib_test_script_marks($run))->toBe(array('local'));

	// A failed copy has a line of its own.
	$log = array_column($run['log'], 'message');
	expect(preg_grep('/^WARNING.*main Cacti database/', $log))->toHaveCount(1);
	expect(preg_grep('/^(WARNING|ERROR)/', $log))->toHaveCount(1 + $copies);
	expect($run['out'])->not->toContain('No free collector')->not->toContain('Stopped waiting')->not->toContain('AutoDiscovery stopped');
	expect(str_contains($run['out'], 'All Hosts Launched'))->toBe($copies + $skip > 0);
	expect(str_contains($run['out'], 'All Processes Complete'))->toBe($copies > 0);
})->with('cores')->with(array(
	'while launching'    => array('--host-id=30 ', 1, 0),
	'at the last launch' => array('--host-id=31 ', 2, 0),
	'while waiting'      => array('SELECT 1', 2, 0, array(), 4), // past the checks after discovery, before each launch and after the last
	'while discovering'  => array('--discover-host=40 ', 1, 0, array('40', '41')),
	'in the state copy'  => array('CONSISTENT SNAPSHOT', 2, 1),
));

it('leaves main alone once a worker has lost it', function () {
	$harness              = hmib_test_remote_harness('online', array());
	$harness['settings'] += array('hmib_hrStorage_freq' => '300', 'hmib_hrProcessor_freq' => '300');
	$harness['answers']  += hmib_test_script_device() + array('information_schema.TABLES' => array('engine' => 'InnoDB', 'task_key' => 3));

	$args = array('--host-id=30', '--manual', '--poll-token=0123456789abcdef');
	$kept = hmib_test_poller_script($args, $harness);

	expect($kept['exit'])->toBe(0);
	expect(preg_grep('/^DELETE FROM processes\s+WHERE id = /', array_column($kept['log'], 'sql')))->toHaveCount(1);
	expect(hmib_test_script_marks($kept))->toBe(array());

	$run  = hmib_test_poller_script($args, array('lost_at' => 'SELECT 1') + $harness);
	$late = hmib_test_script_calls($run, true);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toBe('');
	// Only the check itself: no mark, summary, lock or row clean-up.
	expect(array_column($late, 'logged', 'sql'))->toBe(array('SELECT 1' => false));
	expect(preg_grep('/settings SET value/', array_column($run['log'], 'sql')))->toHaveCount(1);

	// The next connected run removes its row and its lock; the warning is a main run's.
	expect(hmib_test_script_marks($run))->toBe(array('local'));
	expect(preg_grep('/main Cacti database/', array_column($run['log'], 'message')))->toBe(array());
});

it('writes no last heartbeat to a main server it lost', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

	$harness = hmib_test_remote_harness('online', array());
	$beats   = fn (array $run) => array_column(array_filter($run['log'], fn ($entry) => ($entry['name'] ?? '') === 'hmib_poller_heartbeat_3'), 'lost');

	$kept = hmib_test_poller_script(array('-M'), $harness);
	$lost = hmib_test_poller_script(array('-M'), array('lost_at' => 'LIMIT 500') + $harness);

	expect($lost['exit'])->toBe(0);
	expect($beats($lost))->toBe(array_slice($beats($kept), 1));
	expect(hmib_test_script_marks($lost))->toBe(array('local'));
	expect(hmib_test_script_marks($kept))->toBe(array());
})->with('cores');

it('selects only its own hosts on a remote', function () {
	$params = array();

	hmib_test_remote_servers('online');

	expect(hmib_poller_hosts_sql($params))->toBe("host.deleted = '' AND host.poller_id = ?");
	expect($params)->toBe(array(3));
	expect(hmib_host_collector(3))->toBe(3);

	$fetches = hmib_test_process_hosts(3, array(
		array('host_id' => '30', 'description' => 'thirty', 'hostname' => 'h30'),
	));

	$query = array_values(array_filter($fetches, fn ($call) => strpos($call['sql'], 'FROM plugin_hmib_hrSystem AS hm') !== false));

	expect($query)->toHaveCount(1);
	expect($query[0]['sql'])->toContain("host.deleted = '' AND host.poller_id = ?");
	expect($query[0]['params'])->toBe(array(3));
	expect(hmib_test_ran($fetches, 'FROM poller'))->toBeFalse();
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($GLOBALS['__exec_background'][0])->toContain('--host-id=30 ');
});

it('lets main collect every Device while the setting is off', function () {
	$params = array();
	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', array(array('id' => '3')));
	expect(hmib_poller_hosts_sql($params))->toBe("host.deleted = ''");
	expect($params)->toBe(array());
	expect(hmib_host_collector(3))->toBe(1);
});

it('leaves the Devices of enabled remotes to them while the setting is on', function () {
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	hmib_test_mock_db('db_fetch_assoc', "FROM poller WHERE id > 1 AND disabled = ''", array(array('id' => '3'), array('id' => '4')));
	$params = array();
	expect(hmib_poller_hosts_sql($params))->toBe("host.deleted = '' AND host.poller_id NOT IN (?, ?)");
	expect($params)->toBe(array(3, 4));
	expect(array_map('hmib_host_collector', array(0, 1, 3, 9)))->toBe(array(1, 1, 3, 1));
});

it('logs a failed read of the pollers, whose Devices main then collects', function () {
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', false);

	expect(hmib_active_remotes())->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('treats a remote as active only while its heartbeat is fresh', function () {
	$GLOBALS['__test_config'] = array('poller_interval' => '60', 'hmib_poller_heartbeat_3' => (string) (time() - 30), 'hmib_poller_heartbeat_4' => (string) (time() - 181));

	expect(hmib_remote_active(3))->toBeTrue();
	expect(hmib_remote_active(4))->toBeFalse();
	expect(hmib_remote_active(5))->toBeFalse();
});

/** Whether the threshold alarms were closed for thold, which hmib_threshold_mode_sync() does in thold mode. */
function hmib_test_closed_for_thold(array $fetches): bool {
	foreach ($fetches as $call) {
		if (strpos($call['sql'], "a.status = 'raised' AND a.kind IN") !== false && array_slice($call['params'], 0, count(HMIB_THRESHOLD_KINDS)) === HMIB_THRESHOLD_KINDS) {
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
	// Each poller closes the alarms of the Devices it collects.
	expect(hmib_test_ran($remote, 'SELECT DISTINCT a.host_id'))->toBeTrue();
	expect(hmib_test_ran($remote, 'SELECT DISTINCT poller_id'))->toBeFalse();
	expect(preg_grep('/poller_graphs\.php/', $GLOBALS['__exec_background']))->toBe(array());
	expect(hmib_test_closed_for_thold($remote))->toBeTrue();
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

it('closes level alarms on a remote after a switch to thold', function () {
	$GLOBALS['__test_disabled_plugins'] = array('maint', 'alarmmanager');

	$remote = hmib_test_process_hosts(3, array(), function () {
		hmib_test_mock_db('db_table_exists', 'thold_template', true);
	});

	expect(hmib_test_closed_for_thold($remote))->toBeTrue();

	// Importing templates, creating thresholds and syncing their lists stay on main.
	expect(hmib_test_ran($remote, 'FROM thold_template'))->toBeFalse();
	expect(hmib_test_ran($remote, 'FROM data_local'))->toBeFalse();
	expect(hmib_test_ran($remote, 'UPDATE thold_data'))->toBeFalse();
});

it('takes a run lock on main only as the main poller', function () {
	$GLOBALS['hmib_task_registry_converted'] = false;
	$GLOBALS['config']['poller_id']          = 1;
	$GLOBALS['config']['library_path']       = hmib_test_lib_stub();
	$locks = array();

	hmib_test_mock_db('db_fetch_cell_prepared', 'GET_LOCK', function ($sql, $params) use (&$locks) {
		$locks[] = array($sql, $params);

		return '1';
	});

	expect(hmib_poller_lock())->toBeTrue();
	expect($locks[0][0])->toContain("CONCAT('hmib_poller_', DATABASE(), '_', ?)");
	expect($locks[0][1])->toBe(array(1));

	// One of a remote would outlive a lost link; hmib_remote_begin() holds a local one.
	$GLOBALS['config']['poller_id'] = 3;
	$locks                          = array();

	foreach (array(false, true) as $registry) {
		$GLOBALS['hmib_task_registry_converted'] = $registry;

		expect(hmib_poller_lock())->toBeTrue();
	}

	expect($locks)->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('sets up its session on the main server, but none of the main poller or of a cut-off run there', function (int $poller_id, string $connection, array $args, array $settings) {
	$harness = array('poller_id' => $poller_id) + hmib_test_remote_harness($connection, array('30'));
	$run     = hmib_test_poller_script($args, array('answers' => array('hmib_remote_config' => '2') + $harness['answers']) + $harness);

	expect($run['exit'])->toBe(0);

	$calls = hmib_test_script_calls($run);
	$sets  = array_filter($calls, fn ($entry) => str_starts_with($entry['sql'] ?? '', 'SET SESSION '));

	expect(array_map(fn ($entry) => $entry['db'] . ': ' . $entry['sql'], array_values($sets)))->toBe($settings);

	// Before anything else there, so that no lock or transaction comes first.
	if ($connection === 'online' && $poller_id > 1) {
		expect(array_key_first($sets))->toBe(array_key_first(array_filter($calls, fn ($entry) => $entry['db'] === 'main')));
	}
})->with(array(
	'a connected main run'         => array(3, 'online', array('-M'), array('main: SET SESSION wait_timeout = 600', 'main: SET SESSION sql_mode = ?', 'local: SET SESSION wait_timeout = 1200')),
	'a connected collector'        => array(3, 'online', array('--host-id=30'), array('main: SET SESSION wait_timeout = 600', 'main: SET SESSION sql_mode = ?')),
	'a connected discovery worker' => array(3, 'online', array('--discover-host=30'), array('main: SET SESSION wait_timeout = 600', 'main: SET SESSION sql_mode = ?')),
	'a cut-off main run'           => array(3, 'offline', array('-M'), array('local: SET SESSION wait_timeout = 1200')),
	'a cut-off collector'          => array(3, 'online', array('--host-id=30', '--cut-off'), array()),
	'the main poller'              => array(1, 'online', array('-M'), array()),
	'a collector of main'          => array(1, 'online', array('--host-id=30'), array()),
));

it('limits how long the workers of a remote wait for an answer', function (int $poller_id, string $options) {
	$GLOBALS['config']['poller_id'] = $poller_id;
	$GLOBALS['__test_config']       = array('path_php_binary' => '/usr/bin/php');
	$GLOBALS['start']               = 5;
	$GLOBALS['forcerun']            = $GLOBALS['debug'] = false;

	process_host(30, 7, 9);
	process_host(30, 7, 9, 'discover-host');

	$script = '/usr/bin/php -q ' . $options . $GLOBALS['config']['base_path'] . '/plugins/hmib/poller_hmib.php ';

	expect($GLOBALS['__exec_background'])->toBe(array($script . '--host-id=30 --start=5 --seed=7 --key=9', $script . '--discover-host=30 --start=5 --seed=7 --key=9'));
})->with(array('main' => array(1, ''), 'remote' => array(3, '-d mysqlnd.net_read_timeout=120 ')));

it('names per poller the settings each poller keeps', function () {
	$GLOBALS['config']['poller_id'] = 3;
	expect(hmib_poller_setting('stats_hmib'))->toBe('stats_hmib_3');

	$GLOBALS['config']['poller_id'] = 1;
	expect(hmib_poller_setting('stats_hmib'))->toBe('stats_hmib');
});

it('keeps its own paths when a setting it writes empties the settings cache', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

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
})->with('cores');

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

	expect($update[0]['params'])->toBe($throws ? array('pending', 1, 'boom', '', 5) : array('delivered', 1, '', '', 5));
})->with(array('returns' => array(false), 'throws' => array(true)));

it('writes its heartbeat as soon as it holds the run lock, and while its earlier run holds it', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

	$seen = null;

	hmib_test_process_hosts(3, array(), function () use (&$seen) {
		hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSystem AS hm', function () use (&$seen) {
			$seen = array_key_exists('hmib_poller_heartbeat_3', hmib_test_written());

			return array();
		});
	});

	expect($seen)->toBeTrue();

	// The lock is refused: this poller's previous run is still collecting.
	$harness            = hmib_test_remote_harness('online', array('30'));
	$harness['answers'] = array("GET_LOCK(CONCAT('hmib_remote_run_" => '0') + $harness['answers'];

	$run = hmib_test_poller_script(array('-M'), $harness);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toContain('Another Host Mib Collector is still running');

	$writes = array_values(array_filter($run['log'], fn ($entry) => $entry['fn'] === 'set_config_option'));

	expect(array_column($writes, 'name'))->toBe(array('hmib_poller_heartbeat_3'));
	expect($writes[0]['db'])->toBe('main');
})->with('cores');

it('ends a run while collectors of this poller are at work, and leaves their rows alone', function (int $poller_id, string $connection) {
	$harness            = array('poller_id' => $poller_id) + hmib_test_remote_harness($connection, array('30'), array('40'));
	// None of this run's own, so that a run that goes on does not wait for them.
	$harness['answers'] = array('hmib_remote_config' => '2', 'plugin_hmib_processes WHERE poller_id = ? AND taskid' => '0',
		'SELECT COUNT(*) FROM plugin_hmib_processes WHERE poller_id = ?' => '1') + $harness['answers'];

	$run = hmib_test_poller_script(array('-M'), $harness);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toEndWith("WARNING: Another Host Mib Collector is still running!  Exiting\n");
	expect(hmib_test_script_launches($run))->toBe(array());

	$sql = array_column($run['log'], 'sql');

	expect(preg_grep('/FROM plugin_hmib_hrSystem|FROM host/', $sql))->toBe(array());
	// Only the rows of collectors that have died.
	expect(array_values(preg_grep('/^(DELETE|REPLACE|INSERT|UPDATE)\b.*plugin_hmib_processes/s', $sql)))
		->toBe(array('DELETE FROM plugin_hmib_processes WHERE (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started)) > ?'));
})->with(array(
	'the main poller'    => array(1, 'online'),
	'a connected remote' => array(3, 'online'),
	'a cut-off remote'   => array(3, 'offline'),
));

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

it('makes the collectors of a down or disabled Device due again, after deleting its rows', function () {
	$remote = hmib_test_process_hosts(3, array());

	expect(hmib_test_ran($remote, 'DELETE FROM plugin_hmib_collector_status'))->toBeFalse();

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();

	// Device 1 is up, 2 is down, 3 is disabled: read once, so a Device that comes back
	// meanwhile keeps both its rows and their last attempts.
	hmib_test_process_hosts(1, array(), function () {
		hmib_test_mock_db('db_fetch_assoc_prepared', 'OR host.status=1', array(array('id' => '2'), array('id' => '3')));
	});

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'WHERE host_id IN (?, ?)') || str_contains($call['sql'], 'AND host_id IN (?, ?)')));

	expect($deletes)->toHaveCount(5);
	expect(array_unique(array_map('json_encode', array_column($deletes, 'params'))))->toBe(array(json_encode(array('2', '3'))));
	expect($deletes[4]['sql'])->toContain('DELETE FROM plugin_hmib_collector_status');

	// The statements on SQLite: Device 1 is up, 2 is down, 3 is disabled.
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->exec('CREATE TABLE host (id INTEGER, disabled TEXT, status INTEGER)');
	$pdo->exec("INSERT INTO host VALUES (1, '', 3), (2, '', 1), (3, 'on', 0)");
	$pdo->exec('CREATE TABLE plugin_hmib_collector_status (host_id INTEGER, collector TEXT, last_attempt TEXT)');

	$collectors = array('hrSystem', 'hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor');

	$pdo->exec('CREATE TABLE plugin_hmib_hrSWRun AS SELECT id AS host_id FROM host');
	$pdo->exec('CREATE TABLE plugin_hmib_hrDevices AS SELECT id AS host_id FROM host');
	$pdo->exec('CREATE TABLE plugin_hmib_hrStorage AS SELECT id AS host_id FROM host');
	$pdo->exec('CREATE TABLE plugin_hmib_hrProcessor AS SELECT id AS host_id FROM host');

	foreach (array(1, 2, 3) as $host_id) {
		foreach ($collectors as $collector) {
			$pdo->prepare("INSERT INTO plugin_hmib_collector_status VALUES (?, ?, datetime('now'))")->execute(array($host_id, $collector));
		}
	}

	foreach ($deletes as $delete) {
		$pdo->prepare($delete['sql'])->execute($delete['params']);
	}

	$left = function (int $host_id) use ($pdo): array {
		$query = $pdo->prepare('SELECT collector FROM plugin_hmib_collector_status WHERE host_id = ? ORDER BY collector');
		$query->execute(array($host_id));

		return $query->fetchAll(PDO::FETCH_COLUMN);
	};

	$all = $collectors;
	sort($all);

	expect($left(1))->toBe($all);
	expect($left(2))->toBe(array('hrSWInstalled', 'hrSystem'));
	expect($left(3))->toBe(array('hrSWInstalled', 'hrSystem'));
	expect(array_map('intval', $pdo->query('SELECT DISTINCT host_id FROM plugin_hmib_hrStorage')->fetchAll(PDO::FETCH_COLUMN)))->toBe(array(1));

	// A collector without a last attempt is due at once; one tried a minute ago waits out its hour.
	expect(hmib_collector_due(null, 3600, time(), false))->toBeTrue();
	expect(hmib_collector_due(date('c', time() - 60), 3600, time(), false))->toBeFalse();
});

it('applies the retention to local rows while cut off', function (bool $released) {
	$GLOBALS['__test_released_core'] = $released;

	$retention = array('DELETE FROM plugin_hmib_hrSWRun_events', 'DELETE o FROM plugin_hmib_alarm_outbox');

	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();
	$connected = hmib_test_process_hosts(3, array());

	foreach ($retention as $needle) {
		expect(hmib_test_ran($connected, $needle))->toBeFalse();
	}

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array('hmib_events_retention_days' => '7', 'hmib_history_retention_days' => '90');
	hmib_remote_go_local();
	$cut_off = hmib_test_process_hosts(3, array());

	foreach ($retention as $needle) {
		$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], $needle)));

		expect($calls)->toHaveCount(1);
		expect($calls[0]['params'])->toBe(array(7));
		expect($calls[0]['conn'])->toBe('local connection');
	}

	// The rest stays main's.
	foreach (array('DELETE FROM plugin_hmib_hrSWRun_last_seen', 'SELECT DISTINCT poller_id', 'cpuPercent') as $needle) {
		expect(hmib_test_ran($cut_off, $needle))->toBeFalse();
	}
})->with('cores');

it('copies its state before it sends its alarms, and again once it handled one', function (bool $released, int $poller_id, string $setting, bool $cut_off, int $pending, int $copies) {
	$GLOBALS['__test_released_core'] = $released;

	hmib_test_remote_servers($cut_off ? 'offline' : 'online', $poller_id);
	$cut_off ? hmib_remote_go_local() : hmib_remote_use_main_db();
	$GLOBALS['__test_config'] = array('hmib_remote_collection' => $setting);

	$row     = array('id' => 5, 'alarm_id' => 7, 'host_id' => 30, 'transition' => 'raised', 'payload' => '{}', 'attempts' => 0, 'created_ts' => time());
	$fetches = hmib_test_process_hosts($poller_id, array(), function () use ($pending, $row) {
		hmib_test_mock_db('db_fetch_cell', '@@session.time_zone', '-05:00');
		hmib_test_mock_db('db_fetch_assoc_prepared', "state = 'pending' AND poller_id = ?", array_fill(0, $pending, $row));
	});

	$sql     = array_column($GLOBALS['__test_db_calls'], 'sql');
	$copy    = array_keys($sql, 'START TRANSACTION WITH CONSISTENT SNAPSHOT', true);
	$handled = array_keys(preg_grep('/^UPDATE plugin_hmib_alarm_outbox SET state/', $sql));
	$sending = array_values(array_filter($fetches, fn ($call) => str_contains($call['sql'], "state = 'pending' AND poller_id = ?")));

	expect($sending)->toHaveCount(1);
	expect($handled)->toHaveCount($pending);
	expect($copy)->toHaveCount($copies);
	expect(hmib_test_ran($fetches, '@@session.time_zone'))->toBe($copies > 0);

	if ($copies > 0) {
		expect($copy[0])->toBeLessThan($sending[0]['statements']);
	}

	if ($copies > 1) {
		expect($copy[1])->toBeGreaterThan($handled[0]);
	}

	// The run goes on, though these servers are only names and every copy fails.
	expect(preg_grep('/^WARNING/', $GLOBALS['__test_cacti_log']))->toHaveCount($copies);
})->with('cores')->with(array(
	'a remote with nothing to send'  => array(3, 'on', false, 0, 1),
	'a remote that handles an alarm' => array(3, 'on', false, 1, 2),
	'a remote with the setting off'  => array(3, '', false, 1, 0),
	'a remote that is cut off'       => array(3, 'on', true, 1, 0),
	'main'                           => array(1, 'on', false, 1, 0),
));

it('cleans only its own down Devices while a remote is disconnected', function () {
	$GLOBALS['hmib_cut_off'] = true;

	try {
		$fetches = hmib_test_process_hosts(3, array(), function () {
			hmib_test_mock_db('db_fetch_assoc_prepared', 'OR host.status=1', array(array('id' => '30')));
		});
	} finally {
		unset($GLOBALS['hmib_cut_off']);
	}

	$gone = array_values(array_filter($fetches, fn ($call) => str_contains($call['sql'], 'OR host.status=1')));

	expect($gone)->toHaveCount(1);
	expect($gone[0]['sql'])->toContain("(disabled='on' OR host.status=1) AND host.deleted = '' AND host.poller_id = ?");
	expect($gone[0]['params'])->toBe(array(3));
	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'host_id IN (?)')));

	expect($deletes)->toHaveCount(5);
	foreach ($deletes as $call) {
		expect($call['params'])->toBe(array('30'));
	}
});
