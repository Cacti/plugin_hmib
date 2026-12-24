<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the worker launcher shared by collection and discovery in
 * poller_hmib.php. exec_background() is stubbed, so no process is spawned; the
 * number of running workers comes from the mocked plugin_hmib_processes count.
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

// Same parameters as Cacti core's lib/snmp.php, so the calls under test match them.
if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $bulk_walk_size = 10, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		$GLOBALS['snmp_error'] = $GLOBALS['__walk_error'] ?? '';

		return $GLOBALS['__walks'][$oid] ?? array();
	}
}

if (!function_exists('cacti_snmp_get')) {
	function cacti_snmp_get($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		return $GLOBALS['__gets'][$oid] ?? 'U';
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/remote.php';

	// the functions cut out of poller_hmib.php read its constants
	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	// short, so the test of the default deadline need not wait 45 seconds
	defined('HMIB_DISCOVERY_TIMEOUT') || define('HMIB_DISCOVERY_TIMEOUT', 0.4);

	foreach (array('hmib_launch_workers', 'process_host', 'hmib_wait_workers', 'autoDiscoverHosts', 'hmib_snmp_request_failed', 'hmib_discover_host') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
});

beforeEach(function () {
	// later tests read the plugin's own files through base_path
	$GLOBALS['__hmib_config_restore'] = $GLOBALS['config'];

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__exec_background'] = array();
	$GLOBALS['__walks']           = array();
	$GLOBALS['__walk_error']      = '';
	$GLOBALS['__gets']            = array();
	$GLOBALS['__test_config']     = array('path_php_binary' => '/usr/bin/php');
	$GLOBALS['config']['base_path'] = '/var/www/cacti';
	$GLOBALS['start']             = 1000000.0;
	$GLOBALS['seed']              = 77;
	$GLOBALS['key']               = '';
	$GLOBALS['forcerun']          = false;
	$GLOBALS['debug']             = false;
});

afterEach(function () {
	$GLOBALS['config']     = $GLOBALS['__hmib_config_restore'];
	$GLOBALS['snmp_error'] = '';
});

/**
 * Answers the running-worker count with each of $counts in turn, then the last one.
 *
 * @param int[] $counts The counts to answer with, in order.
 *
 * @return void
 */
function hmib_test_running_workers(array $counts) {
	$GLOBALS['__counts'] = $counts;

	hmib_test_mock_db('db_fetch_cell_prepared', 'taskid != 0', function ($sql, $params) {
		expect($params)->toBe(array(1));

		return count($GLOBALS['__counts']) > 1 ? array_shift($GLOBALS['__counts']) : $GLOBALS['__counts'][0];
	});
}

it('launches discovery workers up to the concurrency limit', function () {
	// two free slots, then a full pool that frees one slot
	hmib_test_running_workers(array(0, 1, 2, 1));

	$launched = hmib_launch_workers(array(5, 6, 7), 'discover-host', 2, microtime(true) + 60);

	expect($launched)->toBe(3);
	expect($GLOBALS['__exec_background'])->toHaveCount(3);
	expect($GLOBALS['__exec_background'][0])->toContain('/plugins/hmib/poller_hmib.php --discover-host=5 ')->toContain(' --seed=77 ');
	expect($GLOBALS['__exec_background'][2])->toContain('--discover-host=7 ');
	expect($GLOBALS['__counts'])->toBe(array(1));

	$keys = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'], 'INSERT INTO plugin_hmib_processes') === 0) {
			$keys[] = $call['params'][0];
		}
	}

	expect(array_unique($keys))->toHaveCount(3);
});

it('stops launching at the deadline', function () {
	hmib_test_running_workers(array(0));

	expect(hmib_launch_workers(array(5, 6), 'discover-host', 2, microtime(true) - 1))->toBe(0);
	expect($GLOBALS['__exec_background'])->toBe(array());

	// a pool that stays full is given up on once the time is up
	hmib_test_running_workers(array(2));

	expect(hmib_launch_workers(array(5), 'discover-host', 2, microtime(true) + 0.3))->toBe(0);
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('launches collection workers with --host-id', function () {
	hmib_test_running_workers(array(0));

	expect(hmib_launch_workers(array(9), 'host-id', 1, microtime(true) + 60))->toBe(1);
	expect($GLOBALS['__exec_background'][0])->toContain('/plugins/hmib/poller_hmib.php --host-id=9 ');
});

/** The host row of Device 5, for a discovery worker. */
function hmib_test_discovery_host(): array {
	return array(
		'id' => 5, 'description' => 'alpha', 'hostname' => 'alpha', 'snmp_community' => 'public',
		'snmp_version' => 2, 'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '',
		'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161,
		'snmp_timeout' => 500, 'max_oids' => 10,
	);
}

it('counts a walk that gets no answer, and does not register the Device', function () {
	$GLOBALS['__test_cacti_log'] = array();
	$GLOBALS['__walk_error']     = 'Timeout: No Response from alpha';

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', hmib_test_discovery_host());

	hmib_discover_host(5);

	// The walk and the GET of the system description.
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('There were 2 SNMP errors')->toContain('Device[5]');
	expect(preg_grep('/plugin_hmib_hrSystem/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('registers a discovery worker before dropping its placeholder, and records a Host MIB device', function () {
	$GLOBALS['key'] = '2147483648';
	$GLOBALS['__walks']['.1.3.6.1.2.1.25.1'] = array(array('oid' => '.1.3.6.1.2.1.25.1.1.0', 'value' => '1'));

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', hmib_test_discovery_host());

	hmib_discover_host(5);

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls[0]['sql'])->toStartWith('REPLACE INTO plugin_hmib_processes');
	expect($calls[0]['params'])->toBe(array(getmypid(), 77, 1));
	expect($calls[1]['params'])->toBe(array('2147483648', 1));
	expect(end($calls)['sql'])->toContain('INSERT INTO plugin_hmib_hrSystem');
	expect(end($calls)['params'])->toBe(array(5));
});

it('moves on to collection when a discovery worker never starts', function () {
	$GLOBALS['start']            = microtime(true);
	$GLOBALS['__test_cacti_log'] = array();

	// the placeholder rows left in the table, as the statements so far would leave them
	$placeholders = function () {
		$rows = 0;

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (strpos($call['sql'], 'INSERT INTO plugin_hmib_processes') === 0) {
				$rows++;
			} elseif (strpos($call['sql'], 'pid >= 2147483648') !== false) {
				$rows = 0;
			}
		}

		return $rows;
	};

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM host', array(array('id' => 5), array('id' => 6)));
	hmib_test_mock_db('db_fetch_cell', 'FROM plugin_hmib_processes', $placeholders);
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_hmib_processes', $placeholders);
	$GLOBALS['__test_config']['hmib_concurrent_processes'] = '1';
	$GLOBALS['__affected_rows'] = 1;

	// no worker ever registers: the one slot stays taken until discovery gives up
	autoDiscoverHosts(microtime(true) + 0.3);

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'pid >= 2147483648') !== false;
	}));

	expect($deletes)->toHaveCount(1);
	expect($deletes[0]['sql'])->toStartWith('DELETE FROM plugin_hmib_processes WHERE taskid = ?');
	expect($deletes[0]['params'])->toBe(array(77, 1));

	$dropped = preg_grep('/dropped \d+ Host MIB discovery/i', $GLOBALS['__test_cacti_log']);
	expect($dropped)->toHaveCount(1);

	expect(hmib_launch_workers(array(9), 'host-id', 1, microtime(true) + 0.5))->toBe(1);
	expect(end($GLOBALS['__exec_background']))->toContain('--host-id=9 ');

	unset($GLOBALS['__affected_rows']);
});

it('names collection workers from the data it is given, without a query per launch', function () {
	hmib_test_running_workers(array(0));
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', function () {
		throw new RuntimeException('the launcher queried the host table');
	});

	ob_start();
	hmib_launch_workers(array(9, 10), 'host-id', 5, microtime(true) + 60, array(9 => 'alpha[10.0.0.1]'));
	$output = ob_get_clean();

	expect($output)->toContain("Launching Host Collector For: 'alpha[10.0.0.1]'")
		->toContain("Launching Host Collector For: 'Device[10]'");
});

it('does nothing for a discovery worker whose device is gone or disabled', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array());

	hmib_discover_host(5);

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toStartWith('REPLACE INTO plugin_hmib_processes');
});

it('gives discovery HMIB_DISCOVERY_TIMEOUT seconds when no deadline is passed', function () {
	$GLOBALS['start'] = microtime(true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM host', array(array('id' => 5)));
	hmib_test_running_workers(array(0));
	hmib_test_mock_db('db_fetch_cell_prepared', 'taskid = ?', 1);

	$began = microtime(true);
	autoDiscoverHosts();
	$took = microtime(true) - $began;

	// launched, so the deadline is ahead; over well before the run's 600 seconds
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($took)->toBeGreaterThanOrEqual(HMIB_DISCOVERY_TIMEOUT)->toBeLessThan(HMIB_DISCOVERY_TIMEOUT + 2);
});
