<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for Poll Now: the Dashboard endpoints in hmib.php that start a
 * forced collection of one Device and report on it, and the per-Device summary
 * update in poller_hmib.php that a manual poll runs afterwards. The functions
 * are cut out of their source files as in PollerHmibCheckHostTest.php.
 */

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!function_exists('csrf_check')) {
	function csrf_check($fatal = true) {
		return $GLOBALS['__csrf_ok'] ?? true;
	}
}

if (!function_exists('api_plugin_user_realm_auth')) {
	function api_plugin_user_realm_auth($file = '') {
		return in_array($file, $GLOBALS['__realms'] ?? array(), true);
	}
}

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__exec_background'][] = $filename . $args;
	}
}

if (!function_exists('get_username')) {
	function get_username($user_id) {
		return 'admin';
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/health.php';

	foreach (array('hmib_can_poll_now', 'hmib_host_poll_running', 'hmib_dashboard_host_exists', 'hmib_dashboard_poll_start', 'hmib_dashboard_poll_status') as $fn) {
		hmib_test_define_function('hmib.php', $fn);
	}

	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');

	// hmib_dashboard_poll_start() include_once()s core's lib/poller.php.
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/poller.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stub;
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__exec_background'] = array();
	$GLOBALS['__csrf_ok']         = true;
	$GLOBALS['__realms']          = array('hmib_types.php');
	$GLOBALS['__test_request']    = array('device' => '49');
	$GLOBALS['__test_config']     = array('hmib_enabled' => 'on', 'path_php_binary' => '/usr/bin/php');
	$_SERVER['REQUEST_METHOD']    = 'POST';

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_hmib_hrSystem', '1');
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', null);
	hmib_test_mock_db('db_fetch_cell', 'UNIX_TIMESTAMP()', '1796092800');
});

afterEach(function () {
	$GLOBALS['__test_request'] = array();
	$GLOBALS['__test_config']  = array();
	unset($_SERVER['REQUEST_METHOD']);
});

it('starts a forced manual collection of the Device in the background', function () {
	$result = json_decode(hmib_dashboard_poll_start(), true);

	expect($result)->toBe(array('ok' => true, 'since' => 1796092800));
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($GLOBALS['__exec_background'][0])->toContain('/plugins/hmib/poller_hmib.php --host-id=49 --force --manual');
});

it('starts nothing for a request that is not a CSRF-checked POST', function () {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	expect(json_decode(hmib_dashboard_poll_start(), true))->toHaveKey('error');

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$GLOBALS['__csrf_ok']      = false;

	expect(json_decode(hmib_dashboard_poll_start(), true))->toHaveKey('error');
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('starts nothing for a user without the Host MIB Admin realm', function () {
	$GLOBALS['__realms'] = array('hmib.php');

	expect(json_decode(hmib_dashboard_poll_start(), true)['error'])->toContain('Host MIB Admin');
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('starts nothing for a Device hmib does not know', function () {
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_hmib_hrSystem', '0');

	expect(json_decode(hmib_dashboard_poll_start(), true))->toHaveKey('error');
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('starts nothing while the Device is already being collected or polling is off', function () {
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', '1234');

	expect(json_decode(hmib_dashboard_poll_start(), true)['error'])->toContain('already being polled');

	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', null);
	$GLOBALS['__test_config']['hmib_enabled'] = '';

	expect(json_decode(hmib_dashboard_poll_start(), true)['error'])->toContain('disabled');
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('reports a poll as running while the Device lock is held', function () {
	$GLOBALS['__test_request']['since'] = '1796092800';
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', '1234');

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => true, 'done' => false));
});

it('reports a poll as done once the lock is free and the system group was collected since it started', function () {
	$GLOBALS['__test_request']['since'] = '1796092800';
	$GLOBALS['__status_params']         = null;
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_db('db_fetch_cell_prepared', function ($sql, $params) {
		if (strpos($sql, 'FROM plugin_hmib_collector_status') === false) {
			return false;
		}

		$GLOBALS['__status_params'] = $params;

		return true;
	}, '1');

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => false, 'done' => true));
	expect($GLOBALS['__status_params'])->toBe(array(49, 1796092800));
});

it('limits every summary update to the Device after a manual poll', function () {
	$GLOBALS['__stats_sql'] = '';

	hmib_test_mock_db('db_fetch_assoc', 'plugin_hmib_hrSystemTypes', array(
		array('id' => 18, 'sysDescrMatch' => 'Linux', 'sysObjectID' => '.1.3.6.1.4.1.8072'),
	));
	hmib_test_mock_db('db_fetch_assoc', function ($sql, $params) {
		if (strpos($sql, 'plugin_hmib_hrProcessor') === false) {
			return false;
		}

		$GLOBALS['__stats_sql'] = $sql;

		return true;
	}, array());

	ob_start();
	hmib_update_summaries(49);
	ob_end_clean();

	// CPU figures are read for the Device only; the memory, OS type and
	// down-Device writes are limited to it too.
	expect($GLOBALS['__stats_sql'])->toMatch('/host_id = 49/');

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect($sql)->toHaveCount(3);

	foreach ($sql as $statement) {
		expect($statement)->toMatch('/host_id = 49/');
	}
});

it('updates the summaries of every Device on a main run', function () {
	ob_start();
	hmib_update_summaries();
	ob_end_clean();

	foreach (array_column($GLOBALS['__test_db_calls'], 'sql') as $statement) {
		expect($statement)->not->toMatch('/host_id = \d/');
	}
});
