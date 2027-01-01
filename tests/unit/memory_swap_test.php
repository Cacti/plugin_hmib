<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Swap counted once, and memory use that the agent does not report kept
 * unknown (NULL) instead of 0: the calculation, the summary the poller writes,
 * the nullable column on install, upgrade and every collection, and how the
 * pages, the forecast and the alarms treat it.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/summary.php';
	require_once __DIR__ . '/../../includes/baseline.php';

	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_system');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_card_state');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_gauge');
	hmib_test_define_function('hmib.php', 'hmib_dashboard_card_body');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
});

/** A plugin_hmib_hrStorage row of Device 5. */
function hmib_test_mem_row(int $type, string $description, int $units, int $size, int $used, int $host_id = 5): array {
	return array('host_id' => $host_id, 'type' => $type, 'description' => $description, 'size' => $size, 'used' => $used, 'allocationUnits' => $units);
}

/** Net-SNMP on the Proxmox host of the lab: 15.5G RAM and 8G swap, 51% of the swap in use. */
function hmib_test_mem_proxmox(int $host_id = 5): array {
	return array(
		hmib_test_mem_row(12, 'Physical memory', 1024, 16252928, 9000000, $host_id),
		hmib_test_mem_row(13, 'Virtual memory', 1024, 24641536, 18974000, $host_id),
		hmib_test_mem_row(13, 'Swap space', 1024, 8388608, 4278190, $host_id),
	);
}

/** A pfSense (bsnmpd) agent: kernel zones and partial metrics as RAM, 8 GB of RAM in hrMemorySize. */
function hmib_test_mem_pfsense(int $host_id = 5): array {
	return array(
		hmib_test_mem_row(12, 'Real Memory Metrics', 4096, 198052, 195277, $host_id),
		hmib_test_mem_row(12, 'UMA: pf Ethernet anchors', 1240, 2147483647, 0, $host_id),
		hmib_test_mem_row(13, 'Swap:/dev/gpt/swap1', 4096, 262112, 0, $host_id),
	);
}

/** Runs the summaries of Device 5 on the given storage rows and RAM size (KB, false for a failed read), and returns the memory and swap write. */
function hmib_test_mem_summarise(array $rows, $ram_kb = 0): array {
	hmib_test_mock_db('db_fetch_assoc_prepared', "description IN ('Memory buffers', 'Cached memory')", $rows);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'hrMemorySize > 0', $ram_kb === false ? false : ($ram_kb > 0 ? array(array('host_id' => '5', 'hrMemorySize' => (string) $ram_kb)) : array()));

	ob_start();

	try {
		hmib_update_summaries(5);
	} finally {
		ob_end_clean();
	}

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO plugin_hmib_hrSystem (host_id, memUsed, swapSize, swapUsed)')));

	expect($writes)->toHaveCount(1);

	return $writes[0]['params'];
}

it('counts only the swap rows when net-snmp also lists its virtual memory', function () {
	$swap = hmib_swap_usage(hmib_test_mem_proxmox());

	expect($swap['size'])->toEqual(8388608 * 1024.0);
	expect($swap['percent'])->toEqualWithDelta(51.0, 0.01);
});

it('matches the swap rows by their description, in any case', function () {
	$swap = hmib_swap_usage(array(
		hmib_test_mem_row(13, 'Virtual memory', 1024, 1572864, 900000),
		hmib_test_mem_row(13, 'SWAP space', 1024, 524288, 57672),
	));

	expect($swap['size'])->toEqual(524288 * 1024.0);
	expect($swap['percent'])->toEqualWithDelta(11.0, 0.01);
	expect(hmib_swap_usage(hmib_test_mem_pfsense())['size'])->toEqual(262112 * 4096.0);
});

it('takes every virtual memory row when none is named swap, as on Windows', function () {
	$swap = hmib_swap_usage(array(
		hmib_test_mem_row(12, 'Physical Memory', 65536, 130000, 65000),
		hmib_test_mem_row(13, 'Virtual Memory', 65536, 200000, 50000),
	));

	expect($swap['size'])->toEqual(200000 * 65536.0);
	expect($swap['percent'])->toEqual(25.0);
});

it('takes the use of several swap rows as their used bytes over their size, not a sum of percentages', function () {
	$swap = hmib_swap_usage(array(
		hmib_test_mem_row(13, 'Swap space', 1024, 1000, 1000),
		hmib_test_mem_row(13, 'Swap:/dev/sdb', 4096, 1000, 0),
	));

	expect($swap['size'])->toEqual(1000 * 1024.0 + 1000 * 4096.0);
	expect($swap['percent'])->toEqual(20.0);
});

it('reports no swap without a virtual memory row or with size 0', function () {
	expect(hmib_swap_usage(array()))->toBe(array('size' => 0.0, 'percent' => 0.0));
	expect(hmib_swap_usage(array(hmib_test_mem_row(13, 'Swap space', 1024, 0, 0))))->toBe(array('size' => 0.0, 'percent' => 0.0));
});

it('stores the swap of the Proxmox host once', function () {
	[$host_id, $mem, $swap_size, $swap_used] = hmib_test_mem_summarise(hmib_test_mem_proxmox(), 16252928);

	expect($host_id)->toBe(5);
	expect($swap_size)->toBe(8388608 * 1024);
	expect($swap_used)->toEqualWithDelta(51.0, 0.01);
	expect($mem)->toBeFloat();

	// The memory size statement no longer writes the swap.
	$sizes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], '(host_id, memSize)')));
	expect($sizes)->toHaveCount(1);
	expect($sizes[0]['sql'])->not->toContain('swap');
});

it('takes memory use as unknown when no RAM row has the RAM size the agent reports', function () {
	expect(hmib_memory_used_percent(hmib_test_mem_pfsense(), 8160760 * 1024.0))->toBeNull();
	// Without hrMemorySize the largest row is taken, as before.
	expect(hmib_memory_used_percent(hmib_test_mem_pfsense()))->toBe(0.0);
});

it('stores an unknown memory use when the RAM sizes cannot be read', function () {
	// Read as no size, the failure took the empty kernel zone for the RAM: 0%.
	expect(hmib_test_mem_summarise(hmib_test_mem_pfsense(), false)[1])->toBeNull();
});

it('takes an hrMemorySize at the Integer32 cap as not reported, as on a host of more than 2 TiB', function () {
	// 3 TiB of RAM: the agent answers the cap of 2147483647 KB
	$rows = array(hmib_test_mem_row(12, 'Physical memory', 1024, 3221225472, 1610612736));

	expect(hmib_memory_used_percent($rows, 2147483647 * 1024.0))->toBe(50.0);
	expect(hmib_memory_used_percent($rows, 2147483646 * 1024.0))->toBeNull();
});

it('stores an unknown memory use for the Devices that are down or disabled', function () {
	hmib_test_mem_summarise(hmib_test_mem_proxmox(), 16252928);

	$down = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'WHERE host_status IN (0,1)')));

	expect($down)->toHaveCount(1);
	expect($down[0]['sql'])->toContain('memUsed=NULL')->not->toContain('memUsed=0');
});

it('keeps the memory use of a RAM row of about the reported size', function () {
	$rows = array(
		hmib_test_mem_row(12, 'Physical memory', 1024, 1000000, 500000),
		hmib_test_mem_row(12, 'MALLOC', 1024, 100, 90),
	);

	expect(hmib_memory_used_percent($rows, 1000000 * 1024.0))->toBe(50.0);
	expect(hmib_memory_used_percent($rows, 1050000 * 1024.0))->toBe(50.0);
	expect(hmib_memory_used_percent($rows, 2000000 * 1024.0))->toBeNull();
});

it('stores NULL, not 0, as the memory use of a pfSense Device', function () {
	[$host_id, $mem] = hmib_test_mem_summarise(hmib_test_mem_pfsense(), 8160760);

	expect($host_id)->toBe(5);
	expect($mem)->toBeNull();
});

it('stores NULL as the memory use of a Device without a RAM row', function () {
	[, $mem, $swap_size] = hmib_test_mem_summarise(array(hmib_test_mem_row(13, 'Swap space', 1024, 100, 50)));

	expect($mem)->toBeNull();
	expect($swap_size)->toEqual(100 * 1024.0);
});

it('stores NULL, and no swap, for an up Device whose last walk, also one before this run, gave no RAM or swap rows', function () {
	$asked = array();
	hmib_test_mock_db('db_fetch_assoc_prepared', "cs.collector = 'hrStorage'", function ($sql, $params) use (&$asked) {
		$asked = array($sql, $params);

		return array(array('host_id' => '5'));
	});

	[$host_id, $mem, $swap_size, $swap_used] = hmib_test_mem_summarise(array());

	expect($host_id)->toBe(5);
	expect($mem)->toBeNull();
	expect($swap_size)->toBe(0);
	expect($swap_used)->toBe(0.0);

	// Only a successful walk, of a Device that is up.
	expect($asked[0])->toContain("cs.status IN ('ok', 'empty')")->toContain('hrs.host_status >= 2')->not->toContain('last_attempt');
	expect($asked[1])->toBe(array(5));
});

it('writes no memory use for a Device that was not walked and has no rows', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', "description IN ('Memory buffers', 'Cached memory')", array());

	ob_start();
	hmib_update_summaries(5);
	ob_end_clean();

	expect(preg_grep('/\(host_id, memUsed/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('creates memUsed as nullable on install and for a remote\'s local tables', function () {
	hmib_tables_create();

	$create = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_contains($sql, 'CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSystem`')));

	expect($create)->toHaveCount(1);
	expect($create[0])->toContain('`memUsed` FLOAT NULL default NULL')->not->toContain('`memUsed` FLOAT NOT NULL');
});

it('lets an existing memUsed column be NULL, keeping the stored values', function () {
	hmib_test_mock_db('db_fetch_row', "SHOW COLUMNS FROM `plugin_hmib_hrSystem` WHERE Field = 'memUsed'", array('Field' => 'memUsed', 'Type' => 'float', 'Null' => 'NO', 'Default' => '0'));

	hmib_hrsystem_setup();

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect($sql)->toContain('ALTER TABLE `plugin_hmib_hrSystem` MODIFY `memUsed` FLOAT NULL default NULL');
	// No stored 0 is rewritten.
	expect(preg_grep('/^\s*(UPDATE|DELETE)/i', $sql))->toBe(array());
});

it('leaves a memUsed column that is already nullable, or missing, alone', function (array $column) {
	hmib_test_mock_db('db_fetch_row', "SHOW COLUMNS FROM `plugin_hmib_hrSystem` WHERE Field = 'memUsed'", $column);

	hmib_hrsystem_setup();

	expect(preg_grep('/memUsed/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
})->with(array(
	'nullable' => array(array('Field' => 'memUsed', 'Type' => 'float', 'Null' => 'YES', 'Default' => null)),
	'missing'  => array(array()),
));

it('makes memUsed nullable on upgrade and on every collection', function () {
	$setup  = plugin_test_read_source('setup.php');
	$poller = plugin_test_read_source('poller_hmib.php');

	expect(preg_match('/^function hmib_check_upgrade\(.*?^}\n/ms', $setup, $upgrade))->toBe(1);
	expect($upgrade[0])->toContain('hmib_hrsystem_setup();');
	expect(preg_match('/^function process_hosts\(.*?^}\n/ms', $poller, $run))->toBe(1);
	expect($run[0])->toContain('hmib_hrsystem_setup();');
});

it('shows an unknown percentage as N/A, without a percent sign', function () {
	expect(hmib_percent_or_na(null))->toBe('N/A');
	expect(hmib_percent_or_na(''))->toBe('N/A');
	expect(hmib_percent_or_na('42.4'))->toBe('42%');
	expect(hmib_percent_or_na(0.0))->toBe('0%');
	expect(hmib_percent_or_na('7.256', 2))->toBe('7.26%');
});

it('never prints N/A% in the Devices and OS type views', function () {
	$source = plugin_test_read_source('hmib.php');

	expect(preg_match("/'N\\/A'\s*:\s*round\(\\\$row\['(mem|swap)Used'\]/", $source))->toBe(0);
	expect(preg_match("/round\(\\\$row\['(avg|max)(Mem|Swap)'\],\s*2\)\s*\.\s*'%'/", $source))->toBe(0);
	expect($source)->toContain("hmib_percent_or_na(\$row['memUsed'], 0)");
});

it('shows an unknown memory use on the Device Dashboard as N/A, uncoloured', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', array(
		'host_id' => '9101', 'host_status' => '3', 'memSize' => '8356618240', 'memUsed' => null, 'swapSize' => '0', 'swapUsed' => '0',
	));

	expect(hmib_dashboard_card_state('memory', 9101))->toBe('');

	$body = hmib_dashboard_card_body('memory', 9101);

	expect($body)->toContain('>N/A<')->not->toContain('N/A%')->not->toContain('>0.0%<');
});

it('makes no out-of-memory forecast from an unknown memory use', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'SELECT memSize, memUsed FROM plugin_hmib_hrSystem', array('memSize' => '8356618240', 'memUsed' => null));

	expect(hmib_baseline_forecast(5, 1000.0))->toBe('');

	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_fetch_row_prepared', 'SELECT memSize, memUsed FROM plugin_hmib_hrSystem', array('memSize' => '8356618240', 'memUsed' => '50'));

	expect(hmib_baseline_forecast(5, 1000.0))->not->toBe('');
});
