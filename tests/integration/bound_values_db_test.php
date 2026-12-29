<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the statements that bind device, index and SNMP values against a real
 * Cacti schema: the script server data hooks in setup.php, the system
 * collector and the summary update in poller_hmib.php. A value shaped like
 * SQL has to be compared or stored as it is, never run.
 *
 * Skipped when no Cacti schema is reachable; see tests/support/db.php.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

if (!function_exists('debug')) {
	function debug($message) {
	}
}

// Same parameters as Cacti core's lib/snmp.php; answers from $GLOBALS['__walks'].
if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $bulk_walk_size = 10, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		$GLOBALS['snmp_error'] = $GLOBALS['__walk_error'] ?? '';

		return $GLOBALS['__walks'][$oid] ?? array();
	}
}

const HMIB_BOUND_TEST_TABLES = array(
	'host',
	'plugin_hmib_collector_status',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrStorage',
	'plugin_hmib_hrProcessor',
);

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_request_failed');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_error_text');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_date');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_ticks');
	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');

	// tests/unit/poller_hmib_check_host_test.php replaces collect_hrSystem() with a recorder.
	hmib_test_define_function('poller_hmib.php', 'collect_hrSystem', 'hmib_test_collect_hrSystem');
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_BOUND_TEST_TABLES);

	// The data hooks check their table first; the stub would run the name as SQL.
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_', true);

	$GLOBALS['__test_pdo']              = hmib_test_connect();
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['called_by_script_server'] = true;

	hmib_fx_processor(9001, 1, 10);
	hmib_fx_processor(9001, 2, 30);
	hmib_fx_processor(9002, 1, 90);
	hmib_fx_storage(9001, 1, '/', 100, 40, 1);
	hmib_fx_storage(9001, 2, '/var', 200, 50, 1);
	hmib_fx_storage(9002, 1, '/', 900, 800, 1);
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['called_by_script_server']);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_BOUND_TEST_TABLES);
	}
});

it('reads one processor by position and the average of a device from the stored rows', function () {
	expect(hmib_get_cpu(array('host_id' => '9001', 'index' => '1')))->toEqual(30);
	expect(hmib_get_cpu(array('host_id' => '9001', 'index' => '4000')))->toEqual(20);
});

it('answers 0 for a processor position that is not a plain number, without querying', function (string $index) {
	expect(hmib_get_cpu(array('host_id' => '9001', 'index' => $index)))->toBe('0');

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'hrProcessor') !== false))->toBe(array());
})->with(array('union' => '0,1 UNION SELECT 99', 'negative' => '-1', 'empty' => ''));

it('compares a device id shaped like SQL as a value, not as a condition', function () {
	// matching no device, the hook hands the arguments back for the SNMP fallback
	expect(hmib_get_cpu(array('host_id' => '0 OR 1=1', 'index' => '4000')))->toBe(array('host_id' => '0 OR 1=1', 'index' => '4000'));
	expect(hmib_get_cpu_indexes(array('host_id' => '0 OR 1=1')))->toBe(array(4000 => 'Total'));
});

it('lists the processor indexes of one device only', function () {
	expect(hmib_get_cpu_indexes(array('host_id' => '9001')))->toBe(array(array('index' => 1), array('index' => 2), 4000 => 'Total'));
});

it('reads the size and use of one storage index of one device', function () {
	expect(hmib_get_disk(array('host_id' => '9001', 'index' => '2', 'arg' => 'total')))->toEqual(200);
	expect(hmib_get_disk(array('host_id' => '9001', 'index' => '2', 'arg' => 'used')))->toEqual(50);
});

it('does not widen a storage lookup with an index shaped like SQL', function (string $arg) {
	expect(hmib_get_disk(array('host_id' => '9001', 'index' => '0 OR 1=1', 'arg' => $arg)))->toBe('0');
	expect(hmib_get_disk(array('host_id' => '0 OR 1=1', 'index' => '1', 'arg' => $arg)))->toBe('0');
})->with(array('total', 'used'));

it('stores system values with quotes and backslashes exactly as the device sent them', function () {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem (host_id, sysName, sysDescr) VALUES (?, ?, ?)', array(9003, 'old', 'old'));

	$GLOBALS['hrSystem'] = array(
		'sysName'     => '.1.3.6.1.2.1.1.5.0',
		'sysDescr'    => '.1.3.6.1.2.1.1.1.0',
		'sysLocation' => '.1.3.6.1.2.1.1.6.0',
	);

	$name     = "it's \\ a 'name'";
	$descr    = "Linux', sysName='hijacked";
	$location = 'rack 4"; DELETE FROM plugin_hmib_hrSystem; --';

	$GLOBALS['__walk_error'] = '';
	$GLOBALS['snmp_errors']  = 0;
	$GLOBALS['__walks']      = array(
		'.1.3.6.1.2.1.25.1' => array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '12')),
		'.1.3.6.1.2.1.1'    => array(
			array('oid' => '.1.3.6.1.2.1.1.5.0', 'value' => $name),
			array('oid' => '.1.3.6.1.2.1.1.1.0', 'value' => $descr),
			array('oid' => '.1.3.6.1.2.1.1.6.0', 'value' => $location),
		),
	);

	$host = array('id' => 9003, 'description' => 'host', 'hostname' => 'h', 'snmp_community' => 'public', 'snmp_version' => 2,
		'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '',
		'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'max_oids' => 10);

	expect(hmib_test_collect_hrSystem($host))->toBeTrue();

	expect(hmib_test_sql('SELECT sysName, sysDescr, sysLocation FROM plugin_hmib_hrSystem WHERE host_id = 9003')->fetch(PDO::FETCH_NUM))
		->toBe(array($name, $descr, $location));
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystem')->fetchColumn())->toBe(1);
});

it('limits the summary update of a manual poll to its own device', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, 'beta');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6', array('cpu' => 0, 'cpus' => 0));
	hmib_fx_system(9002, 0, 'Linux', '.1.3.6', array('cpu' => 0, 'cpus' => 0));
	hmib_fx_type(7, '.1.3.6', 'Linux', 'Linux');

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	expect(hmib_test_sql('SELECT host_id, numCpus, host_type FROM plugin_hmib_hrSystem ORDER BY host_id')->fetchAll(PDO::FETCH_NUM))
		->toEqual(array(array(9001, 2, 7), array(9002, 0, 0)));
});
