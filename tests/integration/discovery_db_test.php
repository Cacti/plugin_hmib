<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Which devices discovery checks and which placeholders it gives up on, run
 * against MariaDB. exec_background() is stubbed, so no worker ever starts.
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

const HMIB_DISCOVERY_TEST_TABLES = array('host', 'plugin_hmib_hrSystem', 'plugin_hmib_processes');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	// short, so the unit test of the default deadline need not wait 45 seconds
	defined('HMIB_DISCOVERY_TIMEOUT') || define('HMIB_DISCOVERY_TIMEOUT', 0.4);

	foreach (array('autoDiscoverHosts', 'hmib_launch_workers', 'hmib_wait_workers', 'process_host') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	$GLOBALS['__hmib_config_restore'] = $GLOBALS['config'];

	// creating the plugin tables include_once()s core's lib/database.php
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stub;

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_DISCOVERY_TEST_TABLES);

	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__test_cacti_log']  = array();
	$GLOBALS['__exec_background'] = array();
	$GLOBALS['__affected_rows']   = 0;
	$GLOBALS['__test_config']     = array('hmib_concurrent_processes' => '1000');
	$GLOBALS['start']             = microtime(true);
	$GLOBALS['seed']              = 77;
	$GLOBALS['forcerun']          = false;
	$GLOBALS['debug']             = false;

	foreach (array(9001 => '', 9002 => '', 9003 => '', 9004 => 'on') as $id => $disabled) {
		hmib_test_sql('INSERT INTO host (id, description, hostname, snmp_version, disabled, status) VALUES (?, ?, ?, 2, ?, 3)',
			array($id, "device$id", "device$id", $disabled));
	}

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id) VALUES (9001)');
});

afterEach(function () {
	unset($GLOBALS['__test_pdo']);

	if (hmib_test_connect() === null) {
		return;
	}

	hmib_test_restore(HMIB_DISCOVERY_TEST_TABLES);

	$GLOBALS['config']          = $GLOBALS['__hmib_config_restore'];
	$GLOBALS['__test_config']   = array();
	$GLOBALS['__affected_rows'] = 0;
});

it('checks only devices not yet registered, newest first', function () {
	autoDiscoverHosts(microtime(true) + 1);

	preg_match_all('/--discover-host=(9\d{3}) /', implode("\n", $GLOBALS['__exec_background']), $ids);

	// 9001 is registered already, 9004 is disabled
	expect($ids[1])->toBe(array('9003', '9002'));
});

it('drops only the placeholders that have had time to start', function () {
	hmib_test_sql('INSERT INTO plugin_hmib_processes (pid, taskid, started) VALUES (2147483000 + 1000, 77, NOW() - INTERVAL 10 SECOND)');

	autoDiscoverHosts(microtime(true) + 1);

	$left = (int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE taskid = 77')->fetchColumn();

	// every worker just launched is still starting; only the old one is given up on
	expect($left)->toBe(count($GLOBALS['__exec_background']))->toBeGreaterThanOrEqual(2);
	expect(preg_grep('/Dropped 1 Host MIB discovery/', $GLOBALS['__test_cacti_log']))->toHaveCount(1);
});
