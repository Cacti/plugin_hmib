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
 * are cut out of their source files as in poller_hmib_check_host_test.php.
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
	require_once __DIR__ . '/../../includes/locks.php';
	require_once __DIR__ . '/../../includes/remote.php';
	require_once __DIR__ . '/../../includes/permissions.php';
	require_once __DIR__ . '/../../includes/thresholds.php';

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
});

/** Make the settings row of the run the status check asks about hold $values in turn. */
function hmib_test_poll_run(...$values) {
	$GLOBALS['__test_request']['token'] = '0123456789abcdef';
	$GLOBALS['__poll_run_values']       = $values;

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM settings', function () {
		return count($GLOBALS['__poll_run_values']) > 1 ? array_shift($GLOBALS['__poll_run_values']) : $GLOBALS['__poll_run_values'][0];
	});
}

/** The statements that removed the run's settings row. */
function hmib_test_poll_run_cleared() {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['sql'] === 'DELETE FROM settings WHERE name = ?' && $call['params'] === array('hmib_poll_run_49_0123456789abcdef');
	}));
}

afterEach(function () {
	$GLOBALS['__test_request'] = array();
	$GLOBALS['__test_config']  = array();
	unset($_SERVER['REQUEST_METHOD'], $_SESSION['sess_user_id'], $GLOBALS['__test_simple_device_perms'], $GLOBALS['__test_allowed_devices']);
	hmib_allowed_hosts(true);
});

/** Make the current user one whose Device permissions allow only $hosts. */
function hmib_test_poll_restrict(array $hosts) {
	$GLOBALS['__test_config']['auth_method'] = '1';
	$GLOBALS['__test_simple_device_perms']   = false;
	$_SESSION['sess_user_id']                = 5;

	hmib_test_allow_devices($hosts);

	hmib_allowed_hosts(true);
}

it('refuses to poll, or report on, a Device the user may not see', function () {
	hmib_test_poll_restrict(array(7));
	hmib_test_poll_run('running:' . time());

	expect(json_decode(hmib_dashboard_poll_start(), true)['error'])->toBe('No device selected.');
	expect(json_decode(hmib_dashboard_poll_status(), true)['error'])->toBe('Invalid request. Please try again.');
	expect($GLOBALS['__exec_background'])->toBe(array());
});

it('polls a Device the user is allowed to see', function () {
	hmib_test_poll_restrict(array(7, 49));

	expect(json_decode(hmib_dashboard_poll_start(), true)['ok'])->toBeTrue();
});

it('limits how long a Poll Now started on a remote waits for an answer', function (int $poller_id, string $options) {
	$saved = $GLOBALS['config'];

	$GLOBALS['config']['poller_id'] = $poller_id;

	try {
		$token = json_decode(hmib_dashboard_poll_start(), true)['token'];
	} finally {
		$GLOBALS['config'] = $saved;
	}

	expect($GLOBALS['__exec_background'])->toBe(array('/usr/bin/php -q ' . $options . $saved['base_path'] . '/plugins/hmib/poller_hmib.php --host-id=49 --force --manual --poll-token=' . $token));
})->with(array('main' => array(1, ''), 'remote' => array(3, '-d mysqlnd.net_read_timeout=120 ')));

it('starts a forced manual collection of the Device in the background, tracked by a new run', function () {
	$result = json_decode(hmib_dashboard_poll_start(), true);

	expect($result['ok'])->toBeTrue();
	expect(hmib_poll_token_valid($result['token']))->toBeTrue();
	expect($GLOBALS['__exec_background'])->toHaveCount(1);
	expect($GLOBALS['__exec_background'][0])->toContain('/plugins/hmib/poller_hmib.php --host-id=49 --force --manual --poll-token=' . $result['token']);

	$queued = $GLOBALS['__test_db_calls'][0];

	expect($queued['sql'])->toBe('REPLACE INTO settings (name, value) VALUES (?, ?)');
	expect($queued['params'][0])->toBe('hmib_poll_run_49_' . $result['token']);
	expect($queued['params'][1])->toStartWith('queued:');
});

it('gives every poll its own run', function () {
	$first  = json_decode(hmib_dashboard_poll_start(), true)['token'];
	$second = json_decode(hmib_dashboard_poll_start(), true)['token'];

	expect($first)->not->toBe($second);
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

it('refuses a status check without a valid run', function (string $token) {
	$GLOBALS['__test_request']['token'] = $token;

	expect(json_decode(hmib_dashboard_poll_status(), true))->toHaveKey('error');
})->with(array('missing' => array(''), 'not hexadecimal' => array('0123456789abcdeg'), 'too short' => array('0123abcd')));

it('reports a run that is no longer recorded', function () {
	hmib_test_poll_run(false);

	expect(json_decode(hmib_dashboard_poll_status(), true)['error'])->toContain('no longer known');
});

it('reports a queued run as running until it has waited too long to start', function () {
	hmib_test_poll_run('queued:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => true, 'done' => false));
	expect(hmib_test_poll_run_cleared())->toBe(array());

	hmib_test_poll_run('queued:' . (time() - HMIB_POLL_START_TIMEOUT - 1));

	expect(json_decode(hmib_dashboard_poll_status(), true)['error'])->toContain('did not start');
	expect(hmib_test_poll_run_cleared())->toHaveCount(1);
});

it('reports a run as running while its worker holds the Device lock', function () {
	hmib_test_poll_run('running:' . time());
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', '1234');

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => true, 'done' => false));
});

it('reports a run as done only once its worker has marked it so, and forgets it', function () {
	hmib_test_poll_run('done:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => false, 'done' => true));
	expect(hmib_test_poll_run_cleared())->toHaveCount(1);
});

it('reports a run that finished between reading its state and checking the lock as done', function () {
	hmib_test_poll_run('running:' . time(), 'done:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('running' => false, 'done' => true));
});

it('reports a run whose worker died before finishing as failed, not done', function () {
	hmib_test_poll_run('running:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true)['error'])->toContain('stopped before it finished');
	expect(hmib_test_poll_run_cleared())->toHaveCount(1);
});

it('reports a run that found the Device already being collected', function () {
	hmib_test_poll_run('busy:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true)['error'])->toContain('already being polled');
	expect(hmib_test_poll_run_cleared())->toHaveCount(1);
});

it('limits every summary update to the Device after a manual poll', function () {
	$GLOBALS['__stats_sql'] = '';

	hmib_test_mock_db('db_fetch_assoc', 'plugin_hmib_hrSystemTypes', array(
		array('id' => 18, 'sysDescrMatch' => 'Linux', 'sysObjectID' => '.1.3.6.1.4.1.8072'),
	));
	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		if (strpos($sql, 'plugin_hmib_hrProcessor') === false) {
			return false;
		}

		$GLOBALS['__stats_sql'] = array($sql, $params);

		return true;
	}, array());

	ob_start();
	hmib_update_summaries(49);
	ob_end_clean();

	// CPU figures are read for the Device only; the memory, the reported
	// memory size, OS type and down-Device writes are limited to it too, with the id bound.
	expect($GLOBALS['__stats_sql'][0])->toMatch('/host_id = \?/');
	expect($GLOBALS['__stats_sql'][1])->toBe(array(49));

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(4);

	foreach ($calls as $call) {
		expect($call['fn'])->toBe('db_execute_prepared');
		expect($call['sql'])->toMatch('/host_id = \?/');
		expect($call['sql'])->not->toContain('49');
		expect(end($call['params']))->toBe(49);
	}
});

it('writes the CPU figures of many Devices in batches of 200', function () {
	$stats = array();

	for ($id = 1; $id <= 201; $id++) {
		$stats[] = array('host_id' => $id, 'host_status' => 3, 'cpuPercent' => 10, 'numCpus' => 2);
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_hrProcessor', $stats);

	ob_start();
	hmib_update_summaries();
	ob_end_clean();

	$inserts = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return strpos($sql, 'INSERT INTO plugin_hmib_hrSystem') !== false && strpos($sql, 'numCpus=VALUES(numCpus)') !== false;
	}));

	expect($inserts)->toHaveCount(2);
	expect(substr_count($inserts[0], '), ('))->toBe(199);
	expect($inserts[1])->toContain('(201, 3, 10, 2)');
});

it('updates the summaries of every Device on a main run', function () {
	ob_start();
	hmib_update_summaries();
	ob_end_clean();

	foreach (array_column($GLOBALS['__test_db_calls'], 'sql') as $statement) {
		expect($statement)->not->toMatch('/host_id = \d/');
	}
});

it('asks for a retry when the memory summary migration is not ready', function () {
	hmib_test_poll_run('schema:' . time());

	expect(json_decode(hmib_dashboard_poll_status(), true))->toBe(array('error' => 'The memory summary upgrade is not ready. Please retry Poll Now.'));
	expect(hmib_test_poll_run_cleared())->toHaveCount(1);
});
