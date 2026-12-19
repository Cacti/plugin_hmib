<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The script server sources of the data query packages in templates/
 * (Cacti/plugin_hmib#37). A process name comes from the monitored host, so it
 * must be bound, never pasted into the SQL.
 */

beforeAll(function () {
	$called_by_script_server = true;

	foreach (array('ss_hmib_apps', 'ss_hmib_sum_apps', 'ss_hmib_htypes') as $script) {
		require_once __DIR__ . '/../../templates/scripts/' . $script . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__script_sql'] = array();

	foreach (array('db_fetch_cell', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, function () {
			return true;
		}, function ($sql, $params) {
			$GLOBALS['__script_sql'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

			return array_key_exists('__script_value', $GLOBALS) ? $GLOBALS['__script_value'] : '5';
		});
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_hrSWRun_last_seen', array(array('name' => 'a'), array('name' => "it's")));
	hmib_test_mock_db('db_fetch_assoc', 'plugin_hmib_hrSWRun_last_seen', array(array('name' => 'a'), array('name' => "it's")));
	hmib_test_mock_db('db_fetch_assoc', function ($sql) {
		return str_contains($sql, 'hrst.id') && !str_contains($sql, 'AS value');
	}, array(array('id' => '2'), array('id' => '7')));
	hmib_test_mock_db('db_fetch_assoc', 'AS value', array(array('id' => '7', 'value' => 'Linux')));
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['__script_value']);
});

it('binds the process name and Device of a get', function () {
	expect(ss_hmib_apps('12', 'get', 'perfCpu', "it's' OR 1=1 -- \n"))->toBe('5');
	expect(ss_hmib_sum_apps('get', 'running', "it's"))->toBe('5');

	expect($GLOBALS['__script_sql'][0])->toBe(array('SELECT SUM(perfCpu) FROM plugin_hmib_hrSWRun WHERE name = ? AND host_id = ?', array("it's' OR 1=1 -- ", 12)));
	expect($GLOBALS['__script_sql'][1])->toBe(array('SELECT COUNT(*) FROM plugin_hmib_hrSWRun WHERE name = ?', array("it's")));
});

it('answers 0 for a process that is not running and U for an unknown column', function () {
	$GLOBALS['__script_value'] = null;

	expect(ss_hmib_apps(12, 'get', 'perfMemory', 'a'))->toBe('0');
	expect(ss_hmib_apps(12, 'get', 'bogus', 'a'))->toBe('U');
	expect(ss_hmib_sum_apps('get', 'bogus', 'a'))->toBe('U');
	expect(ss_hmib_htypes('get', 'bogus', '7'))->toBe('U');
	expect($GLOBALS['__script_sql'])->toHaveCount(1);
});

it('prints one line per index for index and query, and counts them for num_indexes', function () {
	foreach (array(fn ($cmd, $arg) => ss_hmib_apps(12, $cmd, $arg), fn ($cmd, $arg) => ss_hmib_sum_apps($cmd, $arg)) as $script) {
		ob_start();
		$script('index', '');
		$script('query', 'appName');
		$script('query', 'bogus');
		$output = ob_get_clean();

		expect($output)->toBe("a\nit's\na!a\nit's!it's\n");
		expect($script('num_indexes', ''))->toBe(2);
	}

	ob_start();
	ss_hmib_htypes('index');
	ss_hmib_htypes('query', 'name');
	ss_hmib_htypes('query', 'bogus');
	$output = ob_get_clean();

	expect($output)->toBe("2\n7\n7!Linux\n");
	expect(ss_hmib_htypes('num_indexes'))->toBe(2);
});

it('binds the OS type of a get and counts disabled Devices of that type only', function () {
	expect(ss_hmib_htypes('get', 'disabled', '7'))->toBe('5');
	expect(ss_hmib_htypes('get', 'maxCpu', '7'))->toBe('5');
	expect(ss_hmib_htypes('get', 'up', '7 OR 1=1'))->toBe('U');

	expect($GLOBALS['__script_sql'][0])->toBe(array("SELECT COUNT(*) FROM plugin_hmib_hrSystem AS hrs INNER JOIN host ON host.id = hrs.host_id WHERE (host.disabled = 'on' OR host.status = 0) AND hrs.host_type = ?", array(7)));
	expect($GLOBALS['__script_sql'][1])->toBe(array('SELECT MAX(cpuPercent) FROM plugin_hmib_hrSystem AS hrs WHERE hrs.host_type = ?', array(7)));
	expect($GLOBALS['__script_sql'])->toHaveCount(2);
});

it('asks for the index count in every packaged script query', function (string $file) {
	$xml = simplexml_load_file(__DIR__ . '/../../templates/resource/script_server/' . $file);

	expect((string) $xml->arg_num_indexes)->toBe('num_indexes');
})->with(array('hmib_apps.xml', 'hmib_sum_apps.xml', 'hmib_host_types.xml'));
