<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the table collector collectHostIndexedOid() in
 * poller_hmib.php, cut out of the source as in poller_hmib_check_host_test.php.
 * The SNMP walks answer from $GLOBALS['__walks'], keyed by OID.
 */

// The collectors note what a cut-off run changed.
require_once __DIR__ . '/../../includes/remote_sync.php';

if (!function_exists('debug')) {
	function debug($message) {
	}
}

require_once __DIR__ . '/../support/snmp.php';

if (!function_exists('array_rekey')) {
	function array_rekey($array, $key, $key_value) {
		return array();
	}
}

if (!function_exists('db_get_table_column_types')) {
	function db_get_table_column_types($table) {
		// The first file loaded defines it for all: tests/integration/hmib_sql_db_test.php needs name and the performance columns.
		// A test that needs a table's own columns sets them in $GLOBALS['__test_column_types'].
		return $GLOBALS['__test_column_types'][$table] ?? array('description' => array('type' => 'varchar(128)'), 'load' => array('type' => 'int(10)'), 'name' => array('type' => 'varchar(64)'), 'perfCPU' => array('type' => 'int(10) unsigned'), 'perfMemory' => array('type' => 'int(10) unsigned'));
	}
}

const HMIB_TEST_STORAGE_TREE = array(
	'baseOID'     => '.1.3.6.1.2.1.25.2.3',
	'index'       => '.1.3.6.1.2.1.25.2.3.1.1',
	'description' => '.1.3.6.1.2.1.25.2.3.1.3',
);

beforeAll(function () {
	require_once __DIR__ . '/../../includes/health.php';

	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_request_failed');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_error_text');
	hmib_test_define_function('poller_hmib.php', 'hmib_splitBaseIndex');
	hmib_test_define_function('poller_hmib.php', 'collectHostIndexedOid');
	hmib_test_define_function('poller_hmib.php', 'collect_hrStorage', 'hmib_real_collect_hrStorage');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__walks']         = array();
	$GLOBALS['__gets']          = array();
	$GLOBALS['__walk_error']    = '';
	$GLOBALS['snmp_errors']     = 0;
});

afterEach(function () {
	$GLOBALS['snmp_error'] = '';
});

function hmib_test_storage_host() {
	return array('id' => 7, 'description' => 'seven', 'hostname' => 'h7', 'snmp_community' => 'public', 'snmp_version' => 2,
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
		'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'max_oids' => 10);
}

function hmib_test_status_writes() {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'plugin_hmib_collector_status') !== false;
	}));
}

function hmib_test_table_writes() {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'plugin_hmib_hrStorage') !== false;
	}));
}

it('leaves the stored rows alone when every walk of the table comes back empty and the agent does not answer', function () {
	$host = hmib_test_storage_host();

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	expect(hmib_test_table_writes())->toBe(array());
});

it('removes the stored rows when the table is empty on an agent that answers', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__gets']['.1.3.6.1.2.1.1.3.0'] = '4210614';

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	$writes = hmib_test_table_writes();

	expect(array_column($writes, 'sql'))->toBe(array(
		'UPDATE plugin_hmib_hrStorage SET present = 0 WHERE host_id = ?',
		'DELETE FROM plugin_hmib_hrStorage WHERE present = 0 AND host_id = ?',
	));
	expect($GLOBALS['snmp_errors'])->toBe(0);
});

it('leaves the stored rows alone when a walk of the table fails', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__walks']['.1.3.6.1.2.1.25.2.3.1.3'] = array(array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.1', 'value' => '/'));
	$GLOBALS['__walk_error']                       = 'Timeout';

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	expect(hmib_test_table_writes())->toBe(array());
	expect($GLOBALS['snmp_errors'])->toBe(2);
});

it('replaces the stored rows of the device when the walk answers', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__walks']['.1.3.6.1.2.1.25.2.3.1.3'] = array(array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.1', 'value' => '/'));

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	$writes = hmib_test_table_writes();

	expect(array_column($writes, 'fn'))->toBe(array('db_execute_prepared', 'db_execute_prepared', 'db_execute_prepared'));
	expect($writes[0]['sql'])->toBe('UPDATE plugin_hmib_hrStorage SET present = 0 WHERE host_id = ?');
	expect($writes[0]['params'])->toBe(array(7));
	expect($writes[1]['params'])->toBe(array(7, 1, '/'));
	expect($writes[2]['sql'])->toBe('DELETE FROM plugin_hmib_hrStorage WHERE present = 0 AND host_id = ?');
	expect($writes[2]['params'])->toBe(array(7));
});

it('keeps the stored rows, and records a failed collection, when the database refuses the new ones', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__walks']['.1.3.6.1.2.1.25.2.3.1.3'] = array(array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.1', 'value' => '/'));
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_hrStorage', false);

	expect(collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage'))->toBe('failed');
	expect(preg_grep('/^DELETE/', array_column(hmib_test_table_writes(), 'sql')))->toBe(array());

	$writes = hmib_test_status_writes();

	expect($writes)->toHaveCount(1);
	expect(array_slice($writes[0]['params'], 0, 5))->toBe(array(7, 'hrStorage', 'failed', 0, 'Database error, see the Cacti log'));
});

it('asks once per device whether it runs Linux, not once per processor row', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__linux_checks'] = 0;

	foreach (array('db_fetch_cell', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, 'Linux', function ($sql, $params) {
			$GLOBALS['__linux_checks']++;

			return '0';
		});
	}

	foreach (range(1, 4) as $cpu) {
		$GLOBALS['__walks']['.1.3.6.1.2.1.25.3.3.1'][] = array('oid' => '.1.3.6.1.2.1.25.3.3.1.1.' . $cpu, 'value' => '.0.0');
	}

	collectHostIndexedOid($host, array('baseOID' => '.1.3.6.1.2.1.25.3.3.1', 'load' => '.1.3.6.1.2.1.25.3.3.1.2'), 'plugin_hmib_hrProcessor', 'hrProcessor');

	expect($GLOBALS['__linux_checks'])->toBe(1);
});

it('stores the processor load from the UCD CPU counters when a Linux agent has no hrProcessorLoad', function ($user, $system, $load) {
	$host = hmib_test_storage_host();

	hmib_test_mock_db('db_fetch_cell_prepared', 'Linux', function ($sql, $params) {
		return '1';
	});

	$GLOBALS['__gets']['.1.3.6.1.4.1.2021.11.9.0']  = $user;
	$GLOBALS['__gets']['.1.3.6.1.4.1.2021.11.10.0'] = $system;

	foreach (range(1, 2) as $cpu) {
		$GLOBALS['__walks']['.1.3.6.1.2.1.25.3.3.1'][] = array('oid' => '.1.3.6.1.2.1.25.3.3.1.1.' . $cpu, 'value' => '.0.0');
	}

	collectHostIndexedOid($host, array('baseOID' => '.1.3.6.1.2.1.25.3.3.1', 'load' => '.1.3.6.1.2.1.25.3.3.1.2'), 'plugin_hmib_hrProcessor', 'hrProcessor');

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT INTO plugin_hmib_hrProcessor') !== false;
	}));

	expect($inserts)->toHaveCount(1);
	expect($inserts[0]['params'])->toBe(array(7, 1, $load, 7, 2, $load));
})->with(array(
	'numeric counters'  => array('12', '8', 20),
	'counters unknown'  => array('U', 'U', 0),
));

it('records a failed collection with the SNMP error when a walk fails', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__walk_error'] = 'Timeout: No Response from h7';

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	$writes = hmib_test_status_writes();

	expect($writes)->toHaveCount(1);
	expect(array_slice($writes[0]['params'], 0, 5))->toBe(array(7, 'hrStorage', 'failed', 0, 'Timeout: No Response from h7'));
});

it('records an empty collection when the agent answers but the table has no rows', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__gets']['.1.3.6.1.2.1.1.3.0'] = '4210614';

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	$writes = hmib_test_status_writes();

	expect($writes)->toHaveCount(1);
	expect(array_slice($writes[0]['params'], 0, 4))->toBe(array(7, 'hrStorage', 'empty', 0));
});

it('records a successful collection with the number of rows', function () {
	$host = hmib_test_storage_host();

	$GLOBALS['__walks']['.1.3.6.1.2.1.25.2.3.1.3'] = array(
		array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.1', 'value' => '/'),
		array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.2', 'value' => '/home'),
	);

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	$writes = hmib_test_status_writes();

	expect($writes)->toHaveCount(1);
	expect(array_slice($writes[0]['params'], 0, 4))->toBe(array(7, 'hrStorage', 'ok', 2));
});

it('gives the SNMP error, a timeout a GET returned, or no answer as the reason a request failed', function () {
	$GLOBALS['snmp_error'] = ' Timeout: No Response from host ';

	expect(hmib_snmp_error_text(array()))->toBe('Timeout: No Response from host');

	$GLOBALS['snmp_error'] = '';

	expect(hmib_snmp_error_text('Timeout: No Response from host'))->toBe('Timeout');
	expect(hmib_snmp_error_text(false))->toBe('No answer');
});

it('records the start of the collection attempt with the status', function (string $error) {
	$host = hmib_test_storage_host() + array('hmib_attempt_start' => 1000);

	$GLOBALS['__walks']['.1.3.6.1.2.1.25.2.3.1.3'] = array(array('oid' => '.1.3.6.1.2.1.25.2.3.1.3.1', 'value' => '/'));
	$GLOBALS['__walk_error']                       = $error;

	collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');

	expect(hmib_test_status_writes()[0]['params'])->toContain(1000);
})->with(array('ok' => '', 'failed' => 'Timeout'));

/**
 * Walk answers for one hrStorage row, without the given columns.
 *
 * @param string[] $without Column names whose walk returns nothing.
 *
 * @return array The tree the collector walks.
 */
function hmib_test_storage_walks(array $without): array {
	$tree    = array('baseOID' => '.1.3.6.1.2.1.25.2.3');
	$columns = array('index', 'type', 'description', 'allocationUnits', 'size', 'used', 'failures');

	foreach ($columns as $i => $column) {
		$tree[$column] = '.1.3.6.1.2.1.25.2.3.1.' . ($i + 1);

		if (!in_array($column, $without, true)) {
			$GLOBALS['__walks'][$tree[$column]] = array(array('oid' => $tree[$column] . '.1', 'value' => '1'));
		}
	}

	return $tree;
}

it('fails the collection when a column alerting needs comes back empty', function (string $column) {
	$host = hmib_test_storage_host();

	expect(collectHostIndexedOid($host, hmib_test_storage_walks(array($column)), 'plugin_hmib_hrStorage', 'hrStorage'))->toBe('failed');
	expect(hmib_test_table_writes())->toBe(array());
	expect(hmib_test_status_writes()[0]['params'][2])->toBe('failed');
})->with(array('type', 'description', 'allocationUnits', 'size', 'used'));

it('walks the filesystems after the storage, and leaves their outcome on the host row', function () {
	global $hrStorage, $hrFS;

	$host = hmib_test_storage_host();
	$hrFS = array('index' => '.1.3.6.1.2.1.25.3.8.1.1', 'mountPoint' => '.1.3.6.1.2.1.25.3.8.1.2', 'access' => '.1.3.6.1.2.1.25.3.8.1.5');

	$hrStorage = hmib_test_storage_walks(array());

	foreach ($hrFS as $oid) {
		$GLOBALS['__walks'][$oid] = array(array('oid' => $oid . '.1', 'value' => '1'));
	}

	expect(hmib_real_collect_hrStorage($host))->toBe('ok');
	expect($host['hmib_fs_outcome'])->toBe('ok');

	// Without the storage, the filesystems are not walked.
	$GLOBALS['__walks'] = array();
	$hrStorage          = hmib_test_storage_walks(array('used'));

	expect(hmib_real_collect_hrStorage($host))->toBe('failed');
	expect($host['hmib_fs_outcome'])->toBe('failed');
});

it('notes the mounts a cut-off run read, to send them to main, and not those of a failed read', function () {
	global $hrStorage, $hrFS;

	$host = hmib_test_storage_host();
	$hrFS = array('index' => '.1.3.6.1.2.1.25.3.8.1.1', 'mountPoint' => '.1.3.6.1.2.1.25.3.8.1.2', 'access' => '.1.3.6.1.2.1.25.3.8.1.5');
	$note = fn (): array => array_values(array_filter($GLOBALS['__test_db_calls'], fn (array $call): bool => str_contains($call['sql'], 'sync_outbox')));

	$GLOBALS['hmib_cut_off'] = true;

	try {
		$hrStorage = hmib_test_storage_walks(array());

		foreach ($hrFS as $oid) {
			$GLOBALS['__walks'][$oid] = array(array('oid' => $oid . '.1', 'value' => '1'));
		}

		expect(hmib_real_collect_hrStorage($host))->toBe('ok');
		expect(array_column($note(), 'params'))->toBe(array(array('mounts', 7)));

		$GLOBALS['__test_db_calls'] = array();
		unset($GLOBALS['__walks'][$hrFS['access']]);

		expect(hmib_real_collect_hrStorage($host))->toBe('ok');
		expect($host['hmib_fs_outcome'])->toBe('failed');
		expect($note())->toBe(array());

		// A note that cannot be written is logged: main then dates the mounts from its next read.
		$GLOBALS['__walks'][$hrFS['access']] = array(array('oid' => $hrFS['access'] . '.1', 'value' => '1'));
		$GLOBALS['__test_cacti_log']         = array();
		$GLOBALS['__test_db_error']          = 'server has gone away';
		hmib_test_mock_db('db_execute_prepared', 'INSERT IGNORE INTO plugin_hmib_sync_outbox', false);

		expect(hmib_real_collect_hrStorage($host))->toBe('ok');
		expect($GLOBALS['__test_cacti_log'])->toBe(array('WARNING: Device[7] filesystems not noted to send to the main server: server has gone away'));
	} finally {
		$GLOBALS['hmib_cut_off'] = false;
		unset($GLOBALS['__test_db_error']);
	}
});

it('fails the filesystem collection when a mount lacks its access, though another has it', function () {
	$tree = array('index' => '.1.3.6.1.2.1.25.3.8.1.1', 'mountPoint' => '.1.3.6.1.2.1.25.3.8.1.2', 'access' => '.1.3.6.1.2.1.25.3.8.1.5');
	$host = hmib_test_storage_host();

	foreach ($tree as $column => $oid) {
		$GLOBALS['__walks'][$oid] = array(array('oid' => $oid . '.1', 'value' => '1'));

		if ($column != 'access') {
			$GLOBALS['__walks'][$oid][] = array('oid' => $oid . '.2', 'value' => '2');
		}
	}

	expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrFS', 'hrFS', false))->toBe('failed');
	expect(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn (string $sql): bool => str_contains($sql, 'INSERT INTO plugin_hmib_hrFS')))->toBe(array());
});

it('stores the table of an agent without the index or allocation failure columns', function () {
	$host = hmib_test_storage_host();

	expect(collectHostIndexedOid($host, hmib_test_storage_walks(array('index', 'failures')), 'plugin_hmib_hrStorage', 'hrStorage'))->toBe('ok');
});

/**
 * Walk answers for one running process, without the given columns.
 *
 * @param string[] $without Column names whose walk returns nothing.
 *
 * @return array The tree the collector walks.
 */
function hmib_test_swrun_walks(array $without): array {
	$tree    = array('baseOID' => '.1.3.6.1.2.1.25.4.2.1');
	$columns = array('index' => 1, 'name' => 2, 'path' => 4, 'parameters' => 5, 'type' => 6, 'status' => 7);

	foreach ($columns as $column => $i) {
		$tree[$column] = '.1.3.6.1.2.1.25.4.2.1.' . $i;

		if (!in_array($column, $without, true)) {
			$GLOBALS['__walks'][$tree[$column]] = array(array('oid' => $tree[$column] . '.1', 'value' => '1'));
		}
	}

	return $tree;
}

it('fails the process collection when only the name column comes back empty', function () {
	$host = hmib_test_storage_host();

	expect(collectHostIndexedOid($host, hmib_test_swrun_walks(array('name')), 'plugin_hmib_hrSWRun', 'hrSWRun'))->toBe('failed');
	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'], 'plugin_hmib_hrSWRun');
	}))->toBe(array());
	expect(hmib_test_status_writes()[0]['params'][2])->toBe('failed');
});

it('fails the performance collection when the CPU or the memory column comes back empty', function (string $empty, string $answered) {
	$tree = array('perfCPU' => '.1.3.6.1.2.1.25.5.1.1.1', 'perfMemory' => '.1.3.6.1.2.1.25.5.1.1.2');
	$host = hmib_test_storage_host();

	$GLOBALS['__walks'][$tree[$answered]] = array(array('oid' => $tree[$answered] . '.1', 'value' => '1'));

	// stored, the missing column would read as processes that use no memory, or
	// as a CPU counter at 0 that the next collection measures a spike from
	expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWRun', 'hrSWRunPerf'))->toBe('failed');
	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'], 'plugin_hmib_hrSWRun');
	}))->toBe(array());
})->with(array('CPU' => array('perfCPU', 'perfMemory'), 'memory' => array('perfMemory', 'perfCPU')));

it('collects processes as before with every name, or with no rows at all', function (array $without, string $outcome) {
	$host = hmib_test_storage_host();

	$GLOBALS['__gets']['.1.3.6.1.2.1.1.3.0'] = '4210614';

	expect(collectHostIndexedOid($host, hmib_test_swrun_walks($without), 'plugin_hmib_hrSWRun', 'hrSWRun'))->toBe($outcome);
})->with(array(
	'healthy'                       => array(array(), 'ok'),
	'no path or parameters columns' => array(array('path', 'parameters'), 'ok'),
	'no rows'                       => array(array('index', 'name', 'path', 'parameters', 'type', 'status'), 'empty'),
));

it('reports a failed collection, and writes nothing, for a Device row that is gone', function () {
	$host = array();

	// the debug line reads the description of the missing row
	set_error_handler(static fn (): bool => true);

	try {
		$result = collectHostIndexedOid($host, HMIB_TEST_STORAGE_TREE, 'plugin_hmib_hrStorage', 'hrStorage');
	} finally {
		restore_error_handler();
	}

	expect($result)->toBe('failed');
	expect(hmib_test_table_writes())->toBe(array());
	expect(hmib_test_status_writes())->toBe(array());
});

it('stores an empty text, not a 0, for a column a row has no answer for', function () {
	$host = hmib_test_storage_host();
	$text = array('type' => 'varchar(64)');

	$GLOBALS['__test_column_types'] = array('plugin_hmib_hrSWRun' => array('name' => $text, 'path' => $text, 'parameters' => $text, 'type' => array('type' => 'int(10)'), 'status' => array('type' => 'int(10)')));

	try {
		$tree = hmib_test_swrun_walks(array());

		// the process started after the walk of the names
		$GLOBALS['__walks'][$tree['status']][] = array('oid' => $tree['status'] . '.2', 'value' => '1');

		expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWRun', 'hrSWRun'))->toBe('ok');
	} finally {
		unset($GLOBALS['__test_column_types']);
	}

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'INSERT INTO plugin_hmib_hrSWRun')));

	// host, index, then the columns in the order of the table
	expect($inserts)->toHaveCount(1)
		->and(array_slice($inserts[0]['params'], -7))->toBe(array(7, 2, '', '', '', 0, '1'));
});
