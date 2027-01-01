<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the plugin's own SQL against a real Cacti schema in MariaDB, which the
 * stubbed unit tests cannot do: statement syntax, key collisions, column
 * widths under strict mode, and the effect of the WHERE clauses.
 *
 * The functions under test are cut out of the plugin source and executed
 * with the db_* stubs bridged to a PDO connection (see tests/bootstrap-unit.php).
 * The connection settings and the table copy-and-restore are in
 * tests/support/db.php. The tests are skipped when no Cacti schema is
 * reachable or HMIB_TEST_DB=0 is set. Every table a test touches is copied
 * aside first and restored afterwards, so a Cacti install in the same
 * database keeps its rows.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/snmp.php';

if (!function_exists('debug')) {
	function debug($message) {
	}
}

if (!function_exists('array_rekey')) {
	function array_rekey($array, $key, $key_value) {
		return array();
	}
}

// As in tests/unit/poller_hmib_indexed_oid_test.php, which defines it first in a full run.
if (!function_exists('db_get_table_column_types')) {
	function db_get_table_column_types($table) {
		// A test that needs a table's own columns sets them in $GLOBALS['__test_column_types'].
		return $GLOBALS['__test_column_types'][$table] ?? array('description' => array('type' => 'varchar(128)'), 'load' => array('type' => 'int(10)'), 'name' => array('type' => 'varchar(64)'), 'perfCPU' => array('type' => 'int(10) unsigned'), 'perfMemory' => array('type' => 'int(10) unsigned'));
	}
}

const HMIB_SQL_TEST_TABLES = array(
	'graph_local',
	'host',
	'plugin_hmib_collector_status',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWInstalled',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_events',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrSWInstalled_events',
	'plugin_hmib_processes',
);

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/permissions.php';
	require_once __DIR__ . '/../../includes/summary.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;

	hmib_test_define_function('hmib.php', 'hmib_get_graph_url');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_system');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_card_body');
	hmib_test_define_function('hmib_types.php', 'rescan_types');
	hmib_test_define_function('poller_hmib.php', 'runCollector');
	hmib_test_define_function('poller_hmib.php', 'checkHost');
	// The unit tests define it too, but the coverage job runs this directory on its own.
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_request_failed');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_error_text');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_date');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_ticks');
	hmib_test_define_function('poller_hmib.php', 'hmib_splitBaseIndex');
	hmib_test_define_function('poller_hmib.php', 'collectHostIndexedOid');

	// tests/unit/poller_hmib_check_host_test.php replaces collect_hrSystem() with a recorder.
	hmib_test_define_function('poller_hmib.php', 'collect_hrSystem', 'hmib_test_collect_hrSystem');
	// tests/support/collectors.php replaces collect_hrStorage() with a stub.
	hmib_test_define_function('poller_hmib.php', 'collect_hrStorage', 'hmib_test_collect_hrStorage');
	hmib_test_define_function('poller_hmib.php', 'collect_hrSWInstalled', 'hmib_test_collect_hrSWInstalled');
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see the header of this file).');
	}

	$GLOBALS['__hmib_sql_mode'] = hmib_test_sql('SELECT @@SESSION.sql_mode')->fetchColumn();

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();

	hmib_test_snapshot(HMIB_SQL_TEST_TABLES);

	$GLOBALS['__test_pdo']      = hmib_test_connect();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__affected_rows'] = 0;
	$GLOBALS['__test_config']   = array();
	$GLOBALS['__collected']     = array();
	$_SESSION                   = array();
});

afterEach(function () {
	unset($GLOBALS['__test_pdo']);

	if (isset($GLOBALS['__hmib_sql_mode'])) {
		hmib_test_sql('SET SESSION sql_mode = ?', array($GLOBALS['__hmib_sql_mode']));
	}

	if (hmib_test_connect() === null) {
		return;
	}

	hmib_test_restore(HMIB_SQL_TEST_TABLES);

	$GLOBALS['__test_config'] = array();
});

dataset('sql modes', array(
	'strict'               => 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',
	'not strict'           => '',
	'strict with full group by' => 'STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY',
));

/**
 * A Device for the collectors, with every SNMP setting they pass on.
 *
 * @return array
 */
function hmib_test_walk_host() {
	return array('id' => 9001, 'description' => 'one') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');
}

function hmib_test_graph_ids($link) {
	return preg_match('/graph_add=([0-9,]+)/', $link, $match) ? $match[1] : null;
}

it('finds graphs by data query, index and device in the graph table', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index) VALUES
		(1, 1, 12, 'a'), (2, 2, 12, \"o'neil\"), (3, 1, 99, 'a')");
	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id, host_type) VALUES (1, 7), (2, 8)');

	expect(hmib_test_graph_ids(hmib_get_graph_url(12, 0, 0, "o'neil", 't', false)))->toBe('2');
	expect(hmib_test_graph_ids(hmib_get_graph_url(12, 0, 0, '', 't', false)))->toBe('1,2');
	expect(hmib_test_graph_ids(hmib_get_graph_url(12, 0, 1, '', 't', false)))->toBe('1');
	expect(hmib_test_graph_ids(hmib_get_graph_url(12, 8, 0, '', 't', false)))->toBe('2');
	expect(hmib_get_graph_url(12, 0, 0, 'missing', 't', false))->toBe('t');
})->with('sql modes');

it('counts Summary processes with the filter fragment the page appends', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name, path) VALUES
		(1, 1, 'sshd', '/usr/sbin/sshd'), (2, 1, 'sshd', '/usr/sbin/sshd'),
		(1, 2, 'System Idle Process', ''), (3, 1, '', ''), (3, 2, 'cron', '/usr/sbin/cron')");

	$source = plugin_test_read_source('hmib.php');

	preg_match('/db_fetch_cell_prepared\("(SELECT COUNT\(DISTINCT hrswr\.name\).*?)", \$sql_params\)/s', $source, $count_sql);
	preg_match('/\$sql_where = \'(AND \(.*?\))\';/s', $source, $fragment);

	expect($count_sql)->not->toBe(array());
	expect($fragment)->not->toBe(array());

	// $sql_host is empty for a user who may see every Device.
	$unfiltered = str_replace(array('$sql_host', '$sql_where'), '', $count_sql[1]);
	$filtered   = str_replace(array('$sql_host', '$sql_where'), array('', $fragment[1]), $count_sql[1]);

	expect((int) hmib_test_sql($unfiltered)->fetchColumn())->toBe(2);
	expect((int) hmib_test_sql($filtered, array('%sshd%', '%sshd%', '%sshd%'))->fetchColumn())->toBe(1);
	expect((int) hmib_test_sql($filtered, array('%/usr/sbin/%', '%/usr/sbin/%', '%/usr/sbin/%'))->fetchColumn())->toBe(2);
})->with('sql modes');

it('rescans host types without key errors, long values or reclassifying typed devices', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// Device 5 has type 9: a rescan sets a Device back to 0 only when its type is gone
	hmib_test_sql("INSERT INTO plugin_hmib_hrSystemTypes (id, sysObjectID, sysDescrMatch, name, version) VALUES
		(9, '.1.3.5', 'Windows 11', 'Windows 11', '11'),
		(20, '.1.3.5', 'Windows', 'Windows', '1'),
		(21, '.1.3.50', \"it's quoted\", 'Quoted', '1'),
		(22, '.1.3.99', 'Linux', 'Linux', '1')");

	$long = str_repeat('x', 150);

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id, host_type, sysDescr, sysObjectID) VALUES
		(1, 0, ?, ?), (2, 0, ?, ?), (3, 0, ?, ?), (4, 0, ?, ?), (5, 9, ?, ?), (6, 0, ?, ?), (7, 0, ?, ?)', array(
		'Linux box', '.1.3.99', 'Linux box', '.1.3.99', $long, '.1.3.77', '', '',
		'Windows 11', '.1.3.5', $long, '.1.3.77', 'Linux box', '.1.3.99'));

	rescan_types();

	$types = hmib_test_sql('SELECT host_id, host_type FROM plugin_hmib_hrSystem ORDER BY host_id')->fetchAll(PDO::FETCH_KEY_PAIR);

	expect($types[1])->toBe(22);
	expect($types[2])->toBe(22);
	expect($types[7])->toBe(22);
	expect($types[5])->toBe(9);
	expect($types[3])->toBeGreaterThan(22);
	expect($types[4])->toBe(0);

	$added = hmib_test_sql("SELECT sysObjectID, sysDescrMatch FROM plugin_hmib_hrSystemTypes WHERE name = 'New Type'")->fetchAll();

	expect($added)->toHaveCount(1);
	expect($added[0]['sysObjectID'])->toBe('.1.3.77');
	expect(strlen($added[0]['sysDescrMatch']))->toBe(100);

	rescan_types();

	expect(hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE name = 'New Type'")->fetchColumn())->toBe(1);
})->with('sql modes');

it('adds the performance interval to the stored time seen only when it was collected', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name) VALUES (5, 1, 'sshd'), (5, 2, 'cron')");
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array('id' => '5', 'description' => 'host five', 'hostname' => 'h5'));

	$GLOBALS['start'] = 1000000.0;
	$GLOBALS['seed']  = 77;
	$GLOBALS['key']   = '';

	$due     = array('hmib_hrSWRunPerf_freq' => '300');
	$not_due = array('hmib_hrSWRunPerf_freq' => '-1');
	$zero    = array();

	foreach (array('hrDevices', 'hrSWRun', 'hrSWInstalled', 'hrStorage', 'hrProcessor') as $name) {
		$zero['hmib_' . $name . '_freq'] = '0';
	}

	$total = function () {
		return hmib_test_sql("SELECT total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 5 AND name = 'sshd'")->fetchColumn();
	};

	$GLOBALS['__test_config'] = array_merge($zero, $due);
	// no interval came before the first collection
	checkHost(5);
	expect((int) $total())->toBe(0);

	hmib_test_sql("INSERT INTO plugin_hmib_collector_status (host_id, collector, status, last_attempt) VALUES (5, 'hrSWRunPerf', 'ok', FROM_UNIXTIME(999700))");
	checkHost(5);
	checkHost(5);

	expect((int) $total())->toBe(600);

	$GLOBALS['__test_config'] = array_merge($zero, $not_due);
	checkHost(5);

	expect((int) $total())->toBe(600);
})->with('sql modes');

it('keeps when a process id was first seen, and its CPU sample, until another process takes the id', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$host = hmib_test_walk_host();
	$tree = array('baseOID' => '.1.3.6.1.2.1.25.4.2.1', 'index' => '.1.3.6.1.2.1.25.4.2.1.1', 'name' => '.1.3.6.1.2.1.25.4.2.1.2');

	foreach (array('index' => array(11 => '11', 12 => '12', 13 => '13'), 'name' => array(11 => 'sshd', 12 => 'cron', 13 => 'nginx')) as $column => $values) {
		foreach ($values as $index => $value) {
			$GLOBALS['__walks'][$tree[$column]][] = array('oid' => $tree[$column] . '.' . $index, 'value' => $value);
		}
	}

	try {
		// 13 was stored first by the performance collection, without a name.
		hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name, first_seen, cpu_percent, perf_time) VALUES
			(9001, 11, 'sshd', '2026-01-01 00:00:00', 12.5, 1000), (9001, 12, 'httpd', '2026-01-01 00:00:00', 80, 1000), (9001, 13, '', '2026-01-01 00:00:00', NULL, 1000)");

		expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWRun', 'hrSWRun'))->toBe('ok');

		$rows = hmib_test_sql('SELECT `index`, name, first_seen > NOW() - INTERVAL 1 MINUTE AS reset, cpu_percent, perf_time FROM plugin_hmib_hrSWRun WHERE host_id = 9001 ORDER BY `index`')->fetchAll(PDO::FETCH_ASSOC);

		// cron does not show the CPU httpd used, nor is its counter measured against httpd's.
		expect($rows)->toEqual(array(
			array('index' => 11, 'name' => 'sshd', 'reset' => 0, 'cpu_percent' => 12.5, 'perf_time' => 1000),
			array('index' => 12, 'name' => 'cron', 'reset' => 1, 'cpu_percent' => null, 'perf_time' => null),
			array('index' => 13, 'name' => 'nginx', 'reset' => 1, 'cpu_percent' => null, 'perf_time' => 1000),
		));
	} finally {
		$GLOBALS['__walks'] = array();
	}
})->with('sql modes');

it('records the software installed, upgraded or removed on a Device from its second collection', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$GLOBALS['hrSWInstalled'] = array('baseOID' => '.1.3.6.1.2.1.25.6.3.1', 'index' => '.1.3.6.1.2.1.25.6.3.1.1', 'name' => '.1.3.6.1.2.1.25.6.3.1.2');

	// Net-SNMP numbers the packages anew after each change.
	$collect = function (array $names, string $error = '', array $columns = array('index', 'name')): string {
		$GLOBALS['__walk_error'] = $error;

		foreach (array('index', 'name') as $column) {
			$GLOBALS['__walks'][$GLOBALS['hrSWInstalled'][$column]] = array();

			foreach (in_array($column, $columns, true) ? $names : array() as $i => $name) {
				$GLOBALS['__walks'][$GLOBALS['hrSWInstalled'][$column]][] = array('oid' => $GLOBALS['hrSWInstalled'][$column] . '.' . ($i + 1), 'value' => $column == 'name' ? $name : (string) ($i + 1));
			}
		}

		$host = hmib_test_walk_host();

		return hmib_test_collect_hrSWInstalled($host);
	};
	$events = fn (): array => hmib_test_sql('SELECT event, name, previous FROM plugin_hmib_hrSWInstalled_events WHERE host_id = 9001 ORDER BY id')->fetchAll(PDO::FETCH_NUM);

	try {
		expect($collect(array('bash_5.2-1_amd64', 'vim_9.1_amd64')))->toBe('ok');
		expect($events())->toBe(array());

		expect($collect(array('curl_8.5.0-2_amd64', 'bash_5.2-2_amd64')))->toBe('ok');
		expect($events())->toBe(array(array('installed', 'curl_8.5.0-2_amd64', ''), array('upgraded', 'bash_5.2-2_amd64', 'bash_5.2-1_amd64'), array('removed', 'vim_9.1_amd64', '')));

		// A failed collection keeps the stored software and records nothing.
		expect($collect(array('curl_8.5.0-2_amd64'), 'Timeout'))->toBe('failed');
		expect($collect(array('curl_8.5.0-2_amd64', 'bash_5.2-2_amd64')))->toBe('ok');
		expect($events())->toHaveCount(3);

		// So does one with the package numbers but not their names.
		expect($collect(array('curl_8.5.0-2_amd64', 'bash_5.2-2_amd64'), '', array('index')))->toBe('failed');
		expect($collect(array('curl_8.5.0-2_amd64', 'bash_5.2-2_amd64')))->toBe('ok');
		expect($events())->toHaveCount(3);
	} finally {
		$GLOBALS['__walks']      = array();
		$GLOBALS['__walk_error'] = '';
	}
})->with('sql modes');

it('keeps the stored software when the agent leaves out the name of one package', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$name = '.1.3.6.1.2.1.25.6.3.1.2';
	$type = '.1.3.6.1.2.1.25.6.3.1.4';

	$GLOBALS['hrSWInstalled']       = array('baseOID' => '.1.3.6.1.2.1.25.6.3.1', 'index' => '.1.3.6.1.2.1.25.6.3.1.1', 'name' => $name, 'type' => $type);
	$GLOBALS['__test_column_types'] = array('plugin_hmib_hrSWInstalled' => hmib_test_column_types('plugin_hmib_hrSWInstalled'));

	$collect = function (array $names) use ($name, $type): string {
		$GLOBALS['__walks'][$name] = array();
		$GLOBALS['__walks'][$type] = array(array('oid' => "$type.1", 'value' => '4'), array('oid' => "$type.2", 'value' => '4'));

		foreach ($names as $index => $value) {
			$GLOBALS['__walks'][$name][] = array('oid' => "$name.$index", 'value' => $value);
		}

		$host = hmib_test_walk_host();

		return hmib_test_collect_hrSWInstalled($host);
	};
	$stored = fn (): array => hmib_test_sql('SELECT name FROM plugin_hmib_hrSWInstalled WHERE host_id = 9001 ORDER BY `index`')->fetchAll(PDO::FETCH_COLUMN);
	$health = fn (): array => hmib_test_sql("SELECT status, message FROM plugin_hmib_collector_status WHERE host_id = 9001 AND collector = 'hrSWInstalled'")->fetch(PDO::FETCH_NUM);

	$GLOBALS['__test_format_i18n'] = true;

	try {
		expect($collect(array(1 => 'bash_5.2-1_amd64', 2 => 'vim_9.1_amd64')))->toBe('ok');

		expect($collect(array(1 => 'bash_5.2-1_amd64')))->toBe('failed');
		expect($stored())->toBe(array('bash_5.2-1_amd64', 'vim_9.1_amd64'));
		expect($health())->toBe(array('failed', 'No data for column name'));

		expect($collect(array(1 => 'bash_5.2-1_amd64', 2 => 'vim_9.1_amd64')))->toBe('ok');
		expect($health()[0])->toBe('ok');
		expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWInstalled_events WHERE host_id = 9001')->fetchColumn())->toBe(0);
	} finally {
		$GLOBALS['__walks']            = $GLOBALS['__test_column_types'] = array();
		$GLOBALS['__test_format_i18n'] = false;
	}
})->with('sql modes');

it('lists only the restarts of the last 24 hours of the Device on the Recently Restarted card', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	expect(hmib_dashboard_card_body('restarts', 9001))->toContain('No process restarted in the last 24 hours.');

	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun_events (host_id, name, event, time) VALUES
		(9001, 'sshd', 'restart', NOW() - INTERVAL 3 HOUR),
		(9001, 'sshd', 'restart', NOW() - INTERVAL 1 HOUR),
		(9001, 'SSHD', 'restart', NOW() - INTERVAL 2 HOUR),
		(9001, 'cron', 'restart', NOW() - INTERVAL 2 DAY),
		(9001, 'httpd', 'stop', NOW() - INTERVAL 1 HOUR),
		(9002, 'nginx', 'restart', NOW() - INTERVAL 1 HOUR)");

	// Names that differ only in case are two processes, though the collation compares them equal.
	expect(hmib_dashboard_card_body('restarts', 9001))
		->toContain('<td>sshd</td><td class="hmibDashNum" data-sort-value="2">2</td>')
		->toContain('<td>SSHD</td><td class="hmibDashNum" data-sort-value="1">1</td>')
		->not->toContain('cron')
		->not->toContain('httpd')
		->not->toContain('nginx');
})->with('sql modes');

it('lists the restarts of the last 24 hours of the Devices of the OS type on the Fleet card', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO host (id, hostname, description) VALUES (9001, 'h1', 'alpha'), (9002, 'h2', 'beta'), (9003, 'h3', 'gamma')");
	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id, host_type) VALUES (9001, 9001), (9002, 9001), (9003, 9002)');

	// The OS type 9001 is this test's own, so no other test has memoized its aggregates.
	expect(hmib_summary_card_body('restarts', 9001))->toContain('No process restarted in the last 24 hours.');

	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun_events (host_id, name, event, time) VALUES
		(9001, 'sshd', 'restart', NOW() - INTERVAL 3 HOUR),
		(9001, 'sshd', 'restart', NOW() - INTERVAL 1 HOUR),
		(9001, 'SSHD', 'restart', NOW() - INTERVAL 4 HOUR),
		(9002, 'cron', 'restart', NOW() - INTERVAL 2 HOUR),
		(9002, 'old', 'restart', NOW() - INTERVAL 2 DAY),
		(9001, 'httpd', 'stop', NOW() - INTERVAL 1 HOUR),
		(9003, 'nginx', 'restart', NOW() - INTERVAL 1 HOUR)");

	$html = hmib_summary_card_body('restarts', 9001);

	expect($html)->toContain('<td>alpha</td><td>sshd</td><td class="hmibDashNum" data-sort-value="2">2</td>')
		->toContain('<td>alpha</td><td>SSHD</td><td class="hmibDashNum" data-sort-value="1">1</td>')
		->toContain('<td>beta</td><td>cron</td>')
		->not->toContain('old')
		->not->toContain('httpd')
		->not->toContain('nginx');
	expect(strpos($html, 'sshd'))->toBeLessThan(strpos($html, 'cron'));

	// An Intropage panel of two rows: the header and the more line leave none, so one row is kept.
	$panel = hmib_summary_card_body('restarts', 9001, array(), 2);

	expect($panel)->toContain('sshd')->not->toContain('cron')->toContain('+2 more');
})->with('sql modes');

/**
 * Runs one performance collection of Device 9001, whose agent answers these
 * CPU counters, by process index.
 *
 * @param array $counters Process index => hrSWRunPerfCPU.
 *
 * @return string The outcome, as collectHostIndexedOid().
 */
function hmib_test_perf_collect(array $counters): string {
	$host = array('id' => 9001, 'description' => 'one') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');
	$tree = array('baseOID' => '.1.3.6.1.2.1.25.5.1.1', 'perfCPU' => '.1.3.6.1.2.1.25.5.1.1.1', 'perfMemory' => '.1.3.6.1.2.1.25.5.1.1.2');
	$walk = fn (string $oid, array $values) => array_map(fn ($i) => array('oid' => $oid . '.' . $i, 'value' => (string) $values[$i]), array_keys($values));

	$GLOBALS['__walks'][$tree['perfCPU']]    = $walk($tree['perfCPU'], $counters);
	$GLOBALS['__walks'][$tree['perfMemory']] = $walk($tree['perfMemory'], array_fill_keys(array_keys($counters), 10));

	try {
		return collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWRun', 'hrSWRunPerf');
	} finally {
		$GLOBALS['__walks'] = array();
	}
}

it('measures the CPU of each process id between two performance collections', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// 11 was measured 100 seconds ago, the counter of 12 went down, 13 was never measured.
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name, perfCPU, perf_time) VALUES
		(9001, 11, 'busy', 1000, UNIX_TIMESTAMP() - 100), (9001, 12, 'reused', 5000, UNIX_TIMESTAMP() - 100), (9001, 13, 'fresh', 0, NULL)");

	expect(hmib_test_perf_collect(array(11 => 6000, 12 => 4000, 13 => 300)))->toBe('ok');

	$rows = hmib_test_sql('SELECT `index`, cpu_percent, perf_time > UNIX_TIMESTAMP() - 60 AS stamped FROM plugin_hmib_hrSWRun WHERE host_id = 9001 ORDER BY `index`')->fetchAll(PDO::FETCH_ASSOC);

	// 5000 centiseconds over 100 or 101 seconds.
	expect((float) $rows[0]['cpu_percent'])->toBeGreaterThanOrEqual(49.0)->toBeLessThanOrEqual(50.0);
	expect($rows[1]['cpu_percent'])->toBeNull();
	expect($rows[2]['cpu_percent'])->toBeNull();
	expect(array_map('intval', array_column($rows, 'stamped')))->toBe(array(1, 1, 1));
})->with('sql modes');

it('measures a process the performance collection stored first at its next collection', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// The process list collection has not stored 14 yet.
	expect(hmib_test_perf_collect(array(14 => 1000)))->toBe('ok');
	expect(hmib_test_sql('SELECT perf_time > UNIX_TIMESTAMP() - 60 FROM plugin_hmib_hrSWRun WHERE host_id = 9001 AND `index` = 14')->fetchColumn())->toEqual(1);

	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET perf_time = perf_time - 100 WHERE host_id = 9001');

	expect(hmib_test_perf_collect(array(14 => 6000)))->toBe('ok');
	expect((float) hmib_test_sql('SELECT cpu_percent FROM plugin_hmib_hrSWRun WHERE host_id = 9001 AND `index` = 14')->fetchColumn())->toBeGreaterThanOrEqual(49.0)->toBeLessThanOrEqual(50.0);
})->with('sql modes');

it('keeps the last CPU % of a process, and the counter it was measured to, when the agent answers again within 30 seconds', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// A Poll Now 10 seconds after a collection: Net-SNMP answers from its cache,
	// an agent without a cache with a counter that moved on.
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name, perfCPU, cpu_percent, perf_time) VALUES (9001, 11, 'busy', 6000, 42.5, UNIX_TIMESTAMP() - 10)");

	foreach (array(6000, 7000) as $counter) {
		expect(hmib_test_perf_collect(array(11 => $counter)))->toBe('ok');

		$row = hmib_test_sql('SELECT cpu_percent, perfCPU, UNIX_TIMESTAMP() - perf_time AS age FROM plugin_hmib_hrSWRun WHERE host_id = 9001')->fetch(PDO::FETCH_ASSOC);

		expect((float) $row['cpu_percent'])->toBe(42.5);
		expect((int) $row['perfCPU'])->toBe(6000);
		expect((int) $row['age'])->toBeGreaterThanOrEqual(10);
	}

	// The next collection measures from that sample: 6000 centiseconds over 60 or 61 seconds.
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET perf_time = perf_time - 50 WHERE host_id = 9001');

	expect(hmib_test_perf_collect(array(11 => 12000)))->toBe('ok');
	expect((float) hmib_test_sql('SELECT cpu_percent FROM plugin_hmib_hrSWRun WHERE host_id = 9001')->fetchColumn())->toBeGreaterThanOrEqual(98.0)->toBeLessThanOrEqual(100.0);
})->with('sql modes');

it('stores the RAM size the agent reports, keeps it when the agent does not answer it, and clears it when the agent lacks it', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO plugin_hmib_hrSystem (host_id, sysName) VALUES (6, 'six')");

	// The part of the map hmib_config_arrays() sets; calling it would run the upgrade check.
	$GLOBALS['hrSystem'] = array(
		'processes'    => '.1.3.6.1.2.1.25.1.6.0',
		'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0',
		'sysName'      => '.1.3.6.1.2.1.1.5.0',
	);

	$host = array('id' => 6, 'description' => 'host six') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');

	$GLOBALS['__walk_error'] = '';
	$GLOBALS['snmp_errors']  = 0;
	$GLOBALS['__walks']      = array(
		'.1.3.6.1.2.1.25.1' => array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '120')),
		'.1.3.6.1.2.1.1'    => array(array('oid' => '.1.3.6.1.2.1.1.5.0', 'value' => 'six')),
	);

	$memory = fn () => (int) hmib_test_sql('SELECT hrMemorySize FROM plugin_hmib_hrSystem WHERE host_id = 6')->fetchColumn();

	try {
		$GLOBALS['__gets'] = array('.1.3.6.1.2.1.25.2.2.0' => 'INTEGER: 8160760');

		expect(hmib_test_collect_hrSystem($host))->toBeTrue();
		expect($memory())->toBe(8160760);
		// The collection status counts the two walks' rows, as before.
		expect((int) hmib_test_sql("SELECT row_count FROM plugin_hmib_collector_status WHERE host_id = 6 AND collector = 'hrSystem'")->fetchColumn())->toBe(2);

		foreach (array('U', '0', '', 'Timeout: No Response') as $answer) {
			$GLOBALS['__gets'] = array('.1.3.6.1.2.1.25.2.2.0' => $answer);

			expect(hmib_test_collect_hrSystem($host))->toBeTrue();
			expect($memory())->toBe(8160760);
		}

		// With HOST-RESOURCES-MIB loaded on the poller the answer keeps its unit, and a RAM change is stored.
		$GLOBALS['__gets'] = array('.1.3.6.1.2.1.25.2.2.0' => 'INTEGER: 16321520 KBytes');

		expect(hmib_test_collect_hrSystem($host))->toBeTrue();
		expect($memory())->toBe(16321520);

		// Only an explicit missing-object response clears the stored size.
		$GLOBALS['__gets'] = array('.1.3.6.1.2.1.25.2.2.0' => 'No Such Object available on this agent at this OID');

		expect(hmib_test_collect_hrSystem($host))->toBeTrue();
		expect($memory())->toBe(0);
	} finally {
		$GLOBALS['__walks'] = array();
		$GLOBALS['__gets']  = array();
	}
})->with('sql modes');

it('keeps the last success of the system collection when the MIB-II system group comes back empty', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	hmib_test_sql("INSERT INTO plugin_hmib_hrSystem (host_id, sysName, sysDescr) VALUES (6, 'old-name', 'old descr')");

	// The part of the map hmib_config_arrays() sets; calling it would run the upgrade check.
	$GLOBALS['hrSystem'] = array(
		'processes'    => '.1.3.6.1.2.1.25.1.6.0',
		'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0',
		'sysName'      => '.1.3.6.1.2.1.1.5.0',
	);

	$host = array('id' => 6, 'description' => 'host six', 'hostname' => 'h6', 'snmp_community' => 'public', 'snmp_version' => 2,
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
		'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'max_oids' => 10);

	$status = function () {
		return hmib_test_sql("SELECT status, row_count, message, last_success FROM plugin_hmib_collector_status WHERE host_id = 6 AND collector = 'hrSystem'")->fetch(PDO::FETCH_ASSOC);
	};

	$system = function () {
		$row = hmib_test_sql('SELECT sysName, processes FROM plugin_hmib_hrSystem WHERE host_id = 6')->fetch(PDO::FETCH_ASSOC);

		return array($row['sysName'], (int) $row['processes']);
	};

	$GLOBALS['__walk_error'] = '';
	$GLOBALS['snmp_errors']  = 0;
	$GLOBALS['__walks']      = array(
		'.1.3.6.1.2.1.25.1' => array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '120')),
		'.1.3.6.1.2.1.1'    => array(array('oid' => '.1.3.6.1.2.1.1.5.0', 'value' => 'new-name')),
	);

	expect(hmib_test_collect_hrSystem($host))->toBeTrue();

	$first = $status();

	expect($first['status'])->toBe('ok');
	expect((int) $first['row_count'])->toBe(2);
	expect($first['last_success'])->not->toBeNull();
	expect($system())->toBe(array('new-name', 120));

	// Move the recorded success into the past, so a new one would show.
	hmib_test_sql("UPDATE plugin_hmib_collector_status SET last_success = '2026-01-01 00:00:00' WHERE host_id = 6");

	// The Host Resources group answers, the MIB-II system group answers with nothing.
	$GLOBALS['__walks'] = array(
		'.1.3.6.1.2.1.25.1' => array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '130')),
	);

	// The other collectors still run.
	expect(hmib_test_collect_hrSystem($host))->toBeTrue();

	$second = $status();

	expect($second['status'])->toBe('failed');
	expect((int) $second['row_count'])->toBe(1);
	expect($second['message'])->toBe('MIB-II system group returned no rows');
	expect($second['last_success'])->toBe('2026-01-01 00:00:00');
	expect($system())->toBe(array('new-name', 130));
	expect($GLOBALS['snmp_errors'])->toBe(0);

	$statuses = array('hrSystem' => $second + array('last_attempt' => null));

	expect(hmib_collection_summary($statuses))->toBe('partial');
	expect(hmib_collector_status_explanation('hrSystem', $second))->toContain('The other collectors still ran.');
})->with('sql modes');

it('stores the time and uptimes of a Device as a walk answers them, and keeps the time when the row is written again', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$host = array('id' => 7, 'description' => 'host seven') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id) VALUES (7)');

	// The part of the map hmib_config_arrays() sets; calling it would run the upgrade check.
	$GLOBALS['hrSystem'] = array(
		'uptime'       => '.1.3.6.1.2.1.25.1.1.0',
		'date'         => '.1.3.6.1.2.1.25.1.2.0',
		'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0',
		'sysUptime'    => '.1.3.6.1.2.1.1.3.0',
	);

	$system = function () {
		$row = hmib_test_sql('SELECT UNIX_TIMESTAMP(date) AS time, uptime, sysUptime FROM plugin_hmib_hrSystem WHERE host_id = 7')->fetch(PDO::FETCH_ASSOC);

		return array($row['time'] === null ? null : (int) $row['time'], (int) $row['uptime'], (int) $row['sysUptime']);
	};

	// As Cacti walks a pfSense agent: 2026-12-28 22:56:15.8 at UTC-5, up 22 days, 5:24:36.65.
	$GLOBALS['__walk_error'] = '';
	$GLOBALS['__walks']      = array(
		'.1.3.6.1.2.1.25.1' => array(
			array('oid' => '.1.3.6.1.2.1.25.1.1.0', 'value' => '22:5:24:36.65'),
			array('oid' => '.1.3.6.1.2.1.25.1.2.0', 'value' => '07 EA 0C 1C 16 38 0F 08 2D 05 00'),
		),
		'.1.3.6.1.2.1.1' => array(array('oid' => '.1.3.6.1.2.1.1.3.0', 'value' => '0:13:14:07.00')),
	);

	expect(hmib_test_collect_hrSystem($host))->toBeTrue();
	expect($system())->toBe(array(1798516575, 192027665, 4764700));

	// The summaries write the row between collections.
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET cpuPercent = 5 WHERE host_id = 7');
	expect($system())->toBe(array(1798516575, 192027665, 4764700));

	// An agent that does not know its time answers zeros.
	$GLOBALS['__walks']['.1.3.6.1.2.1.25.1'][0]['value'] = 'not ticks';
	$GLOBALS['__walks']['.1.3.6.1.2.1.25.1'][1]['value'] = '00 00 00 00 00 00 00 00 00 00 00';

	expect(hmib_test_collect_hrSystem($host))->toBeTrue();
	expect($system())->toBe(array(null, 0, 4764700));
})->with('sql modes');

/**
 * Answers the walks of the installed software of Device 9003, one package per name.
 *
 * @param array<string, string> $packages Each name, with its DateAndTime as Cacti walks it.
 *
 * @return array The Device and the OID tree of the table.
 */
function hmib_test_package_walks(array $packages): array {
	$tree = array('baseOID' => '.1.3.6.1.2.1.25.6.3.1', 'index' => '.1.3.6.1.2.1.25.6.3.1.1', 'name' => '.1.3.6.1.2.1.25.6.3.1.2', 'date' => '.1.3.6.1.2.1.25.6.3.1.5');
	$rows = range(1, cacti_sizeof($packages));

	foreach (array('index' => $rows, 'name' => array_keys($packages), 'date' => array_values($packages)) as $column => $values) {
		$GLOBALS['__walks'][$tree[$column]] = array_map(fn ($value, int $row): array => array('oid' => $tree[$column] . '.' . $row, 'value' => (string) $value), $values, $rows);
	}

	return array(array('id' => 9003, 'description' => 'three') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1'), $tree);
}

it('stores when each package was installed, and keeps it when the rows are marked for the next collection', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// As Cacti walks Net-SNMP on Debian: 2026-03-30 01:57:28 UTC, and a date the agent does not know.
	[$host, $tree] = hmib_test_package_walks(array('openssl_3.5.4-1_amd64' => '07 EA 03 1E 01 39 1C 00 2B 00 00', 'firmware' => '00 00 01 01 00 00 00 00'));

	$dates = function () {
		$rows = hmib_test_sql('SELECT name, UNIX_TIMESTAMP(date) AS time FROM plugin_hmib_hrSWInstalled WHERE host_id = 9003 ORDER BY `index`')->fetchAll(PDO::FETCH_KEY_PAIR);

		return array_map(fn ($time) => $time === null ? null : (int) $time, $rows);
	};

	try {
		expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWInstalled', 'hrSWInstalled'))->toBe('ok');
		expect($dates())->toBe(array('openssl_3.5.4-1_amd64' => 1774835848, 'firmware' => null));

		// Each collection first marks the rows it may remove.
		hmib_test_sql('UPDATE plugin_hmib_hrSWInstalled SET present = 0 WHERE host_id = 9003');
		expect($dates())->toBe(array('openssl_3.5.4-1_amd64' => 1774835848, 'firmware' => null));
	} finally {
		$GLOBALS['__walks'] = array();
	}
})->with('sql modes');

it('stores the two times of the hour the clocks go back apart, in a session with summer time', function () {
	if (hmib_test_sql("SELECT CONVERT_TZ('2026-01-01 00:00:00', '+00:00', 'America/Toronto')")->fetchColumn() === null) {
		test()->markTestSkipped('The database has no named time zones.');
	}

	$zone = hmib_test_sql('SELECT @@session.time_zone')->fetchColumn();

	// 2026-11-01 1:30 in Toronto, before (UTC-4) and after (UTC-5) the clocks go back.
	[$host, $tree] = hmib_test_package_walks(array('before' => '07 EA 0B 01 01 1E 00 00 2D 04 00', 'after' => '07 EA 0B 01 01 1E 00 00 2D 05 00'));

	$GLOBALS['hrSystem'] = array('date' => '.1.3.6.1.2.1.25.1.2.0', 'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0');
	$GLOBALS['__walks']['.1.3.6.1.2.1.25.1'] = array(array('oid' => '.1.3.6.1.2.1.25.1.2.0', 'value' => '07 EA 0B 01 01 1E 00 00 2D 05 00'));

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id) VALUES (9003)');
	hmib_test_sql("SET time_zone = 'America/Toronto'");

	try {
		expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrSWInstalled', 'hrSWInstalled'))->toBe('ok');
		expect(hmib_test_collect_hrSystem($host))->toBeTrue();

		expect(array_map('intval', hmib_test_sql('SELECT name, UNIX_TIMESTAMP(date) FROM plugin_hmib_hrSWInstalled WHERE host_id = 9003 ORDER BY `index`')->fetchAll(PDO::FETCH_KEY_PAIR)))
			->toBe(array('before' => 1793511000, 'after' => 1793514600));
		expect((int) hmib_test_sql('SELECT UNIX_TIMESTAMP(date) FROM plugin_hmib_hrSystem WHERE host_id = 9003')->fetchColumn())->toBe(1793514600);
		// The session is back in its own time zone.
		expect(hmib_test_sql('SELECT @@session.time_zone')->fetchColumn())->toBe('America/Toronto');
	} finally {
		hmib_test_sql('SET time_zone = ?', array($zone));
		$GLOBALS['__walks'] = array();
	}
});

it('converts the time columns that reset on every write of their row, and keeps their times', function () {
	$column = fn (string $table): array => hmib_test_sql("SHOW COLUMNS FROM $table WHERE Field = 'date'")->fetch(PDO::FETCH_ASSOC);
	$tables = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSWInstalled');

	try {
		foreach ($tables as $table) {
			hmib_test_sql("ALTER TABLE $table MODIFY `date` timestamp NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP");
		}

		hmib_test_sql("INSERT INTO plugin_hmib_hrSystem (host_id, date) VALUES (8, '2026-03-30 01:57:28')");
		hmib_test_sql("INSERT INTO plugin_hmib_hrSWInstalled (host_id, `index`, name, date) VALUES (8, 1, 'openssl', '2026-03-30 01:57:28')");

		hmib_date_columns_setup();

		foreach ($tables as $table) {
			expect($column($table))->toMatchArray(array('Null' => 'YES', 'Default' => null, 'Extra' => ''));
			expect(hmib_test_sql("SELECT date FROM $table WHERE host_id = 8")->fetchColumn())->toBe('2026-03-30 01:57:28');
		}

		// Once only.
		$GLOBALS['__test_db_calls'] = array();
		hmib_date_columns_setup();
		expect(preg_grep('/^ALTER/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	} finally {
		foreach ($tables as $table) {
			hmib_test_sql("ALTER TABLE $table MODIFY `date` timestamp NULL default NULL");
		}
	}
});

it('keeps a slow table on pace when its walk outlasts the slack', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	// The collection started 40 seconds before its walk was recorded.
	$start = time() - 40;
	$host  = array('id' => 6, 'description' => 'host six', 'hostname' => 'h6', 'snmp_community' => 'public', 'snmp_version' => 2,
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
		'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'max_oids' => 10,
		'hmib_attempt_start' => $start);

	$GLOBALS['__walk_error'] = '';
	$GLOBALS['__walks']      = array();

	// Twice: the insert and the update of the status row.
	hmib_test_collect_hrSystem($host);
	hmib_test_collect_hrSystem($host);

	$attempts = hmib_collector_last_attempts(6);

	expect(strtotime($attempts['hrSystem']))->toBe($start);
	expect(hmib_collector_due($attempts['hrSystem'], 60, $start + 60, false))->toBeTrue();

	// The last success stays the time the collection finished.
	hmib_record_collector_status(6, 'hrStorage', 'ok', 1, '', $start);

	expect((int) hmib_test_sql("SELECT UNIX_TIMESTAMP(last_success) - UNIX_TIMESTAMP(last_attempt) FROM plugin_hmib_collector_status WHERE host_id = 6 AND collector = 'hrStorage'")->fetchColumn())->toBeGreaterThanOrEqual(40);
})->with('sql modes');

it('keeps the stored volumes, and their open alarm, when the database refuses the new ones', function () {
	$tables = array('plugin_hmib_hrStorage', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');
	$host   = array('id' => 9001, 'description' => 'one', 'poller_id' => 1, 'status' => 3) + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');
	$tree   = array();

	foreach (array('type', 'description', 'allocationUnits', 'size', 'used') as $i => $column) {
		$tree[$column]                      = '.1.3.6.1.2.1.25.2.3.1.' . ($i + 2);
		$GLOBALS['__walks'][$tree[$column]] = array(array('oid' => $tree[$column] . '.31', 'value' => '1'));
	}

	$GLOBALS['__test_config']           = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['database_sessions']       = array('::' => $GLOBALS['__test_pdo']);
	hmib_test_snapshot($tables);

	try {
		hmib_test_sql("INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used) VALUES (9001, 31, 14, '/var', 1024, 100, 95)");
		hmib_alarms_after_collection($host, array('hrStorage' => 'ok'));

		$open   = fn (): array => hmib_test_sql("SELECT kind, subject FROM plugin_hmib_alarms WHERE status = 'raised'")->fetchAll(PDO::FETCH_ASSOC);
		$stored = fn (): array => hmib_test_sql('SELECT `index`, description, used FROM plugin_hmib_hrStorage')->fetchAll(PDO::FETCH_ASSOC);
		$alarm  = array(array('kind' => 'storage', 'subject' => '31'));
		$volume = array(array('index' => 31, 'description' => '/var', 'used' => 95));

		expect($open())->toBe($alarm);

		hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_hrStorage', false);
		hmib_alarms_after_collection($host, array('hrStorage' => collectHostIndexedOid($host, $tree, 'plugin_hmib_hrStorage', 'hrStorage')));

		expect($stored())->toEqual($volume);
		expect($open())->toBe($alarm);
		expect(hmib_test_sql('SELECT collector, status, last_success FROM plugin_hmib_collector_status')->fetchAll(PDO::FETCH_ASSOC))
			->toBe(array(array('collector' => 'hrStorage', 'status' => 'failed', 'last_success' => null)));
	} finally {
		hmib_test_restore($tables);
		$GLOBALS['__walks']                 = array();
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['database_sessions']);
	}
});

/** The column types of a table, as core's db_get_table_column_types() returns them. */
function hmib_test_column_types(string $table): array {
	$types = array();

	foreach (hmib_test_sql("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $column) {
		$types[$column['Field']] = array('type' => $column['Type']);
	}

	return $types;
}

/** Has each column of a table walk answer its rows: index => column => value. */
function hmib_test_table_walks(array $tree, array $rows): void {
	foreach ($tree as $column => $oid) {
		$GLOBALS['__walks'][$oid] = array();

		foreach ($rows as $index => $row) {
			if (isset($row[$column])) {
				$GLOBALS['__walks'][$oid][] = array('oid' => $oid . '.' . $index, 'value' => (string) $row[$column]);
			}
		}
	}
}

/** The filesystem table's columns, as setup.php maps them. */
const HMIB_TEST_FS_TREE = array(
	'baseOID'          => '.1.3.6.1.2.1.25.3.8.1',
	'index'            => '.1.3.6.1.2.1.25.3.8.1.1',
	'mountPoint'       => '.1.3.6.1.2.1.25.3.8.1.2',
	'remoteMountPoint' => '.1.3.6.1.2.1.25.3.8.1.3',
	'type'             => '.1.3.6.1.2.1.25.3.8.1.4',
	'access'           => '.1.3.6.1.2.1.25.3.8.1.5',
	'storageIndex'     => '.1.3.6.1.2.1.25.3.8.1.7',
);

it('stores the filesystems with the storage, without a collection status of their own, and keeps them when storage fails', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$tables = array('plugin_hmib_hrStorage', 'plugin_hmib_hrFS');
	$host   = array('id' => 9004, 'description' => 'four') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');

	$GLOBALS['hrStorage'] = array('baseOID' => '.1.3.6.1.2.1.25.2.3', 'index' => '.1.3.6.1.2.1.25.2.3.1.1', 'type' => '.1.3.6.1.2.1.25.2.3.1.2',
		'description' => '.1.3.6.1.2.1.25.2.3.1.3', 'allocationUnits' => '.1.3.6.1.2.1.25.2.3.1.4', 'size' => '.1.3.6.1.2.1.25.2.3.1.5', 'used' => '.1.3.6.1.2.1.25.2.3.1.6');
	$GLOBALS['hrFS'] = HMIB_TEST_FS_TREE;
	$GLOBALS['__test_column_types'] = array_combine($tables, array_map('hmib_test_column_types', $tables));
	$filesystems = fn (): array => hmib_test_sql('SELECT `index`, mountPoint, remoteMountPoint, access, storageIndex, ro_since FROM plugin_hmib_hrFS WHERE host_id = 9004 ORDER BY `index`')->fetchAll(PDO::FETCH_ASSOC);

	hmib_test_snapshot($tables);

	try {
		hmib_test_table_walks($GLOBALS['hrStorage'], array(
			31 => array('index' => 31, 'type' => '.1.3.6.1.2.1.25.2.1.4', 'description' => '/', 'allocationUnits' => 4096, 'size' => 1000, 'used' => 500),
		));
		hmib_test_table_walks(HMIB_TEST_FS_TREE, array(
			1 => array('index' => 1, 'mountPoint' => '/', 'remoteMountPoint' => '', 'type' => '.1.3.6.1.2.1.25.3.9.23', 'access' => 1, 'storageIndex' => 31),
			2 => array('index' => 2, 'mountPoint' => '/srv', 'remoteMountPoint' => 'nas:/export', 'type' => '.1.3.6.1.2.1.25.3.9.14', 'access' => 2, 'storageIndex' => 0),
		));

		expect(hmib_test_collect_hrStorage($host))->toBe('ok');
		expect($host['hmib_fs_outcome'])->toBe('ok');

		$stored = array(
			array('index' => 1, 'mountPoint' => '/', 'remoteMountPoint' => '', 'access' => 1, 'storageIndex' => 31, 'ro_since' => null),
			array('index' => 2, 'mountPoint' => '/srv', 'remoteMountPoint' => 'nas:/export', 'access' => 2, 'storageIndex' => 0, 'ro_since' => null),
		);

		expect($filesystems())->toEqual($stored);
		expect(hmib_test_sql('SELECT collector FROM plugin_hmib_collector_status WHERE host_id = 9004')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('hrStorage'));

		// No storage, no filesystem walk: the filesystems stay as they were.
		$GLOBALS['__walks'][$GLOBALS['hrStorage']['used']] = array();
		hmib_test_table_walks(HMIB_TEST_FS_TREE, array());

		expect(hmib_test_collect_hrStorage($host))->toBe('failed');
		expect($host['hmib_fs_outcome'])->toBe('failed');
		expect($filesystems())->toEqual($stored);
	} finally {
		hmib_test_restore($tables);
		$GLOBALS['__walks'] = $GLOBALS['__test_column_types'] = array();
	}
})->with('sql modes');

it('dates when a mount seen writable turns read-only, and only then', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$host = array('id' => 9004, 'description' => 'four') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');

	$GLOBALS['__test_column_types'] = array('plugin_hmib_hrFS' => hmib_test_column_types('plugin_hmib_hrFS'));

	// index => [mount, access] per collection; returns index => ro_since (null, 'old' or 'now')
	$collect = function (array $mounts): array {
		$rows = array();

		foreach ($mounts as $index => $mount) {
			$rows[$index] = array('index' => $index, 'mountPoint' => $mount[0], 'access' => $mount[1], 'remoteMountPoint' => $mount[2] ?? null);
		}

		hmib_test_table_walks(HMIB_TEST_FS_TREE, $rows);

		expect(collectHostIndexedOid($GLOBALS['__fs_host'], HMIB_TEST_FS_TREE, 'plugin_hmib_hrFS', 'hrFS', false))->toBe('ok');

		return hmib_test_sql("SELECT `index`, CASE WHEN ro_since IS NULL THEN NULL WHEN ro_since < NOW() - INTERVAL 1 DAY THEN 'old' ELSE 'now' END AS since
			FROM plugin_hmib_hrFS WHERE host_id = 9004 ORDER BY `index`")->fetchAll(PDO::FETCH_KEY_PAIR);
	};

	$GLOBALS['__fs_host'] = $host;
	hmib_test_snapshot(array('plugin_hmib_hrFS'));

	try {
		// Read-only from the start, as systemd's credential mounts are: never dated.
		expect($collect(array(1 => array('/data', 1), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));
		expect($collect(array(1 => array('/data', 2), 2 => array('/run/credentials', 2))))->toBe(array(1 => 'now', 2 => null));

		// Kept while it stays read-only.
		hmib_test_sql("UPDATE plugin_hmib_hrFS SET ro_since = NOW() - INTERVAL 3 DAY WHERE host_id = 9004 AND `index` = 1");
		expect($collect(array(1 => array('/data', 2), 2 => array('/run/credentials', 2))))->toBe(array(1 => 'old', 2 => null));

		expect($collect(array(1 => array('/data', 1), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));

		// Another mount taking a writable mount's index is not a change to read-only.
		expect($collect(array(1 => array('/mnt/cdrom', 2), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));

		// Nor is another export mounted on a writable one's path.
		expect($collect(array(1 => array('/srv', 1, 'nas:/export'), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));
		expect($collect(array(1 => array('/srv', 2, 'backup:/export'), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));

		// Nor is a mount without a path, which cannot be told from another one on its index.
		expect($collect(array(1 => array('', 1), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));
		expect($collect(array(1 => array('', 2), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));

		// A read without the mount or the access of each one keeps the stored mounts and their dates.
		expect($collect(array(1 => array('/data', 1), 2 => array('/run/credentials', 2))))->toBe(array(1 => null, 2 => null));
		expect($collect(array(1 => array('/data', 2), 2 => array('/run/credentials', 2))))->toBe(array(1 => 'now', 2 => null));

		foreach (array('mountPoint', 'access') as $column) {
			hmib_test_table_walks(HMIB_TEST_FS_TREE, array(1 => array('index' => 1, 'mountPoint' => '/data', 'access' => 1)));
			$GLOBALS['__walks'][HMIB_TEST_FS_TREE[$column]] = array();

			expect(collectHostIndexedOid($GLOBALS['__fs_host'], HMIB_TEST_FS_TREE, 'plugin_hmib_hrFS', 'hrFS', false))->toBe('failed');
		}

		// So does one that has them for another mount only.
		foreach (array('mountPoint', 'access') as $column) {
			$rows = array(1 => array('index' => 1, 'mountPoint' => '/data', 'access' => 1), 2 => array('index' => 2, 'mountPoint' => '/run/credentials', 'access' => 2));
			unset($rows[1][$column]);
			hmib_test_table_walks(HMIB_TEST_FS_TREE, $rows);

			expect(collectHostIndexedOid($GLOBALS['__fs_host'], HMIB_TEST_FS_TREE, 'plugin_hmib_hrFS', 'hrFS', false))->toBe('failed');
		}

		expect(hmib_test_sql('SELECT mountPoint, access, ro_since IS NOT NULL FROM plugin_hmib_hrFS WHERE host_id = 9004 AND `index` = 1')->fetch(PDO::FETCH_NUM))->toEqual(array('/data', 2, 1));

		expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_collector_status WHERE host_id = 9004')->fetchColumn())->toEqual(0);
	} finally {
		hmib_test_restore(array('plugin_hmib_hrFS'));
		$GLOBALS['__walks'] = $GLOBALS['__test_column_types'] = array();
		unset($GLOBALS['__fs_host']);
	}
})->with('sql modes');

it('stores the media, size and removability of a disk and the interface of a network device', function (string $mode) {
	hmib_test_sql('SET SESSION sql_mode = ?', array($mode));

	$host = array('id' => 9004, 'description' => 'four') + array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username',
		'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), '1');
	$tree = array('baseOID' => '.1.3.6.1.2.1.25.3.2.1', 'index' => '.1.3.6.1.2.1.25.3.2.1.1', 'description' => '.1.3.6.1.2.1.25.3.2.1.3',
		'ifIndex' => '.1.3.6.1.2.1.25.3.4.1.1', 'diskMedia' => '.1.3.6.1.2.1.25.3.6.1.2', 'diskRemovable' => '.1.3.6.1.2.1.25.3.6.1.3', 'diskCapacity' => '.1.3.6.1.2.1.25.3.6.1.4');

	$GLOBALS['__test_column_types'] = array('plugin_hmib_hrDevices' => hmib_test_column_types('plugin_hmib_hrDevices'));
	hmib_test_snapshot(array('plugin_hmib_hrDevices'));

	try {
		// As pfSense answers: a 59.6 GB fixed hard disk, and em0 as interface 1.
		hmib_test_table_walks($tree, array(
			124 => array('index' => 124, 'description' => 'ada0', 'diskMedia' => 3, 'diskRemovable' => 2, 'diskCapacity' => 62522712),
			2   => array('index' => 2, 'description' => 'em0', 'ifIndex' => 1),
		));

		expect(collectHostIndexedOid($host, $tree, 'plugin_hmib_hrDevices', 'hrDevices'))->toBe('ok');
		expect(hmib_test_sql('SELECT `index`, description, ifIndex, diskMedia, diskRemovable, diskCapacity FROM plugin_hmib_hrDevices WHERE host_id = 9004 ORDER BY `index`')->fetchAll(PDO::FETCH_ASSOC))->toEqual(array(
			array('index' => 2, 'description' => 'em0', 'ifIndex' => 1, 'diskMedia' => 0, 'diskRemovable' => 0, 'diskCapacity' => 0),
			array('index' => 124, 'description' => 'ada0', 'ifIndex' => 0, 'diskMedia' => 3, 'diskRemovable' => 2, 'diskCapacity' => 62522712),
		));
	} finally {
		hmib_test_restore(array('plugin_hmib_hrDevices'));
		$GLOBALS['__walks'] = $GLOBALS['__test_column_types'] = array();
	}
})->with('sql modes');
