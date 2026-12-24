<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The script server data hooks in setup.php (hmib_get_cpu(),
 * hmib_get_cpu_indexes() and hmib_get_disk()) take the device id and index
 * from the data input arguments. They have to reach the database as bound
 * values; the statements themselves run against MariaDB in
 * tests/integration/bound_values_db_test.php. The tests above the last one run
 * as the main server; a remote Data Collector leaves the data to SNMP.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_', true);

	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['called_by_script_server'] = true;
	$GLOBALS['__hook_queries']          = array();

	foreach (array('db_fetch_cell_prepared', 'db_fetch_assoc_prepared', 'db_fetch_cell', 'db_fetch_assoc') as $fn) {
		hmib_test_mock_db($fn, function ($sql, $params) use ($fn) {
			$GLOBALS['__hook_queries'][] = array('fn' => $fn, 'sql' => $sql, 'params' => $params);

			return false;
		}, null);
	}
});

afterEach(function () {
	unset($GLOBALS['called_by_script_server'], $GLOBALS['__hook_queries'], $GLOBALS['config']['poller_id']);
});

it('binds the device id when it reads one processor, and uses the position only as a number', function () {
	hmib_get_cpu(array('host_id' => '9', 'index' => '3'));

	expect($GLOBALS['__hook_queries'])->toHaveCount(1);
	expect($GLOBALS['__hook_queries'][0]['fn'])->toBe('db_fetch_cell_prepared');
	expect($GLOBALS['__hook_queries'][0]['params'])->toBe(array('9'));
	expect($GLOBALS['__hook_queries'][0]['sql'])->toContain('WHERE host_id = ?');
	expect($GLOBALS['__hook_queries'][0]['sql'])->toEndWith('LIMIT 3,1');
});

it('binds the device id when it averages the processors', function () {
	hmib_get_cpu(array('host_id' => '9', 'index' => '4000'));

	expect($GLOBALS['__hook_queries'][0]['fn'])->toBe('db_fetch_cell_prepared');
	expect($GLOBALS['__hook_queries'][0]['params'])->toBe(array('9'));
});

it('returns 0 without a query for a processor position that is not a plain number', function () {
	expect(hmib_get_cpu(array('host_id' => '9', 'index' => '1 UNION SELECT 1')))->toBe('0');
	expect($GLOBALS['__hook_queries'])->toBe(array());
});

it('binds the device id when it lists the processor indexes', function () {
	expect(hmib_get_cpu_indexes(array('host_id' => '9')))->toBe(array(4000 => 'Total'));

	expect($GLOBALS['__hook_queries'][0]['fn'])->toBe('db_fetch_assoc_prepared');
	expect($GLOBALS['__hook_queries'][0]['params'])->toBe(array('9'));
});

it('binds the device id and storage index for the size and the use', function (string $arg) {
	hmib_get_disk(array('host_id' => '9', 'index' => "2' OR '1'='1", 'arg' => $arg));

	expect($GLOBALS['__hook_queries'])->toHaveCount(1);
	expect($GLOBALS['__hook_queries'][0]['fn'])->toBe('db_fetch_cell_prepared');
	expect($GLOBALS['__hook_queries'][0]['params'])->toBe(array('9', "2' OR '1'='1"));
	expect($GLOBALS['__hook_queries'][0]['sql'])->not->toContain("'1'='1");
})->with(array('total', 'used'));

it('falls back to SNMP when hmib has no row', function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_', true);

	// No row, which core's db_fetch_cell_prepared() returns as false: a device not collected yet.
	hmib_test_mock_db('db_fetch_cell_prepared', 'plugin_hmib_', false);

	foreach (array(array('host_id' => '9', 'index' => '3'), array('host_id' => '9', 'index' => '4000')) as $args) {
		expect(hmib_get_cpu($args))->toBe($args);
	}

	foreach (array('total', 'used') as $arg) {
		$args = array('host_id' => '9', 'index' => '2', 'arg' => $arg);
		expect(hmib_get_disk($args))->toBe($args);
	}

	// AVG() over no rows is one NULL row.
	hmib_test_mock_db('db_fetch_cell_prepared', 'AVG(`load`)', null);
	expect(hmib_get_cpu(array('host_id' => '9', 'index' => '4000')))->toBe(array('host_id' => '9', 'index' => '4000'));

	// A stored value, a real 0 included, is still returned.
	hmib_test_mock_db('db_fetch_cell_prepared', 'hrProcessor', '0');
	expect(hmib_get_cpu(array('host_id' => '9', 'index' => '3')))->toBe('0');

	hmib_test_mock_db('db_fetch_cell_prepared', 'hrStorage', '2048');
	expect(hmib_get_disk(array('host_id' => '9', 'index' => '2', 'arg' => 'used')))->toBe('2048');
});

it('hands the arguments straight back on a remote, without asking the database', function (string $hook, array $args) {
	$GLOBALS['config']['poller_id'] = 2;

	expect($hook($args))->toBe($args);
	expect($GLOBALS['__test_db_calls'])->toBe(array());
})->with(array(
	'one processor' => array('hmib_get_cpu', array('host_id' => '9', 'index' => '3')),
	'processor average' => array('hmib_get_cpu', array('host_id' => '9', 'index' => '4000')),
	'processor indexes' => array('hmib_get_cpu_indexes', array('host_id' => '9')),
	'storage size' => array('hmib_get_disk', array('host_id' => '9', 'index' => '2', 'arg' => 'total')),
	'storage use' => array('hmib_get_disk', array('host_id' => '9', 'index' => '2', 'arg' => 'used')),
));
