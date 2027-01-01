<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * hmib_update_summaries() against a real schema: RAM use excludes buffers and
 * cache, swap is counted once, and a memory use the agent does not report is NULL.
 */

require_once __DIR__ . '/../support/db.php';

const HMIB_MEMORY_TEST_TABLES = array(
	'host',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrStorage',
	'plugin_hmib_hrProcessor',
	'plugin_hmib_collector_status',
);

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');

	// hmib_setup_table() include_once()s core's database.php.
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stub;
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_MEMORY_TEST_TABLES);

	$GLOBALS['__test_pdo'] = hmib_test_connect();
});

afterEach(function () {
	unset($GLOBALS['__test_pdo']);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_MEMORY_TEST_TABLES);
	}
});

it('stores corrected memory for a Linux-like host', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');

	$rows = array(
		array(1, 12, 'Physical memory', 9216000, 1293584),
		array(2, 12, 'MALLOC', 100, 90),
		array(3, 11, 'Cached memory', 575569, 575569),
		array(4, 11, 'Memory buffers', 9216000, 0),
		array(5, 13, 'Swap space', 200, 50),
	);

	foreach ($rows as $row) {
		hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used)
			VALUES (9001, ?, ?, ?, 1024, ?, ?)', $row);
	}

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	$system = hmib_test_sql('SELECT memSize, memUsed, swapSize, swapUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetch();

	expect((float) $system['memUsed'])->toEqualWithDelta(7.79, 0.001);
	expect((float) $system['memSize'])->toEqual(9216000 * 1024);
	expect((float) $system['swapSize'])->toEqual(200 * 1024);
	expect((float) $system['swapUsed'])->toEqual(25);
});

it('takes the RAM size from hrMemorySize, as bsnmpd also lists kernel memory zones as RAM', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'FreeBSD', '.1.3.6');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET hrMemorySize = 8160760 WHERE host_id = 9001');

	// As a pfSense agent answers: the zone's 2147483647 items of 1240 bytes make 2.66 TB of "RAM".
	$rows = array(
		array(1, 12, 'Real Memory Metrics', 4096, 198052, 195277),
		array(2, 12, 'UMA: pf Ethernet anchors', 1240, 2147483647, 0),
		array(3, 13, 'Swap:/dev/gpt/swap1', 4096, 262112, 0),
	);

	foreach ($rows as $row) {
		hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used)
			VALUES (9001, ?, ?, ?, ?, ?, ?)', $row);
	}

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	expect((float) hmib_test_sql('SELECT memSize FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toEqual(8160760 * 1024);
});

it('counts the swap once when net-snmp also lists its virtual memory', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');

	$rows = array(
		array(1, 12, 'Physical memory', 16252928, 9000000),
		array(2, 13, 'Virtual memory', 24641536, 18974000),
		array(3, 13, 'Swap space', 8388608, 4278190),
	);

	foreach ($rows as $row) {
		hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used)
			VALUES (9001, ?, ?, ?, 1024, ?, ?)', $row);
	}

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	$system = hmib_test_sql('SELECT swapSize, swapUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetch();

	expect((float) $system['swapSize'])->toEqual(8388608 * 1024);
	expect((float) $system['swapUsed'])->toEqualWithDelta(51.0, 0.01);
});

it('stores NULL as the memory use of a bsnmpd agent, which does not report it', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'FreeBSD', '.1.3.6');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET hrMemorySize = 8160760 WHERE host_id = 9001');

	$rows = array(
		array(1, 12, 'Real Memory Metrics', 4096, 198052, 195277),
		array(2, 12, 'UMA: pf Ethernet anchors', 1240, 2147483647, 0),
	);

	foreach ($rows as $row) {
		hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used)
			VALUES (9001, ?, ?, ?, ?, ?, ?)', $row);
	}

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	expect(hmib_test_sql('SELECT memUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBeNull();
});

it('lets an upgraded memUsed column be NULL and keeps the values stored', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');
	hmib_test_sql("ALTER TABLE plugin_hmib_hrSystem MODIFY `memUsed` FLOAT NOT NULL default '0'");
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET memUsed = 0 WHERE host_id = 9001');

	try {
		hmib_hrsystem_setup();

		$column = hmib_test_sql("SHOW COLUMNS FROM plugin_hmib_hrSystem WHERE Field = 'memUsed'")->fetch();

		expect($column['Null'])->toBe('YES');
		// The stored 0 stays: no upgrade rewrites it.
		expect(hmib_test_sql('SELECT memUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->not->toBeNull();
	} finally {
		hmib_test_sql('ALTER TABLE plugin_hmib_hrSystem MODIFY `memUsed` FLOAT NULL default NULL');
	}
});

it('keeps the size of the RAM row when hrMemorySize is at its cap', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET hrMemorySize = 2147483647 WHERE host_id = 9001');
	// 3 TiB of RAM, in units of 4 KB
	hmib_test_sql("INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used) VALUES (9001, 1, 12, 'Physical memory', 4096, 805306368, 402653184)");

	ob_start();
	hmib_update_summaries();
	ob_end_clean();

	$system = hmib_test_sql('SELECT memSize, memUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetch();

	expect((float) $system['memSize'])->toEqual(805306368 * 4096);
	expect((float) $system['memUsed'])->toEqual(50);
});

it('clears the memory and swap of a Device whose walk before this run gave no such rows', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET memUsed = 40, swapSize = 1024, swapUsed = 30 WHERE host_id = 9001');
	hmib_test_sql("INSERT INTO plugin_hmib_collector_status (host_id, collector, status, last_attempt) VALUES (9001, 'hrStorage', 'ok', NOW() - INTERVAL 1 MINUTE)");

	$saved            = $GLOBALS['start'] ?? null;
	$GLOBALS['start'] = microtime(true);

	ob_start();
	hmib_update_summaries();
	ob_end_clean();

	$GLOBALS['start'] = $saved;

	expect(hmib_test_sql('SELECT memUsed, swapSize, swapUsed FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetch(PDO::FETCH_NUM))->toEqual(array(null, 0, 0));
});

it('clears stale RAM capacity only after a successful walk without RAM or swap', function (string $status, int $ram_kb, int $expected) {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 0, 'Linux', '.1.3.6');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_status = 3, memSize = 123456, hrMemorySize = ? WHERE host_id = 9001', array($ram_kb));
	hmib_test_sql("INSERT INTO plugin_hmib_collector_status (host_id, collector, status) VALUES (9001, 'hrStorage', ?)", array($status));
	// Cache alone must not count as a RAM-capacity row.
	hmib_test_sql("INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description) VALUES (9001, 1, 11, 'Cached memory')");

	ob_start();
	hmib_update_summaries(9001);
	ob_end_clean();

	expect((int) hmib_test_sql('SELECT memSize FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBe($expected);
})->with(array(
	'empty walk' => array('empty', 0, 0),
	'non-RAM rows only' => array('ok', 0, 0),
	'failed walk' => array('failed', 0, 123456),
	'known system RAM size' => array('empty', 100, 102400),
	'capped system RAM size' => array('empty', 2147483647, 0),
));
