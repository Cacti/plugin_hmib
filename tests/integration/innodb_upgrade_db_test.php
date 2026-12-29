<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs hmib_convert_innodb() against MariaDB: the plugin tables of an older
 * install are MyISAM and are converted on upgrade. See tests/support/db.php
 * for the connection; the tests skip when no Cacti schema is reachable.
 */

require_once __DIR__ . '/../support/db.php';

const HMIB_INNODB_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_hrSWRun', 'plugin_hmib_hrSWRun_state');

/**
 * The storage engine of every plugin table.
 *
 * @return array<string, string> Engine by table name.
 */
function hmib_test_engines(): array {
	return hmib_test_sql("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_hmib\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
}

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;

	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');
	hmib_test_define_function('associate_os_type.php', 'process_hosts', 'hmib_test_associate_process_hosts');
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_INNODB_TEST_TABLES);

	$GLOBALS['__test_pdo']       = hmib_test_connect();
	$GLOBALS['__test_cacti_log'] = array();
});

afterEach(function () {
	unset($GLOBALS['__test_pdo']);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_INNODB_TEST_TABLES);
	}
});

it('converts MyISAM plugin tables and leaves the MEMORY table', function () {
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSystem ENGINE=MyISAM');
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSWRun ENGINE=MyISAM');
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name) VALUES (9001, 1, 'sshd')");

	$converted = hmib_convert_innodb();

	expect($converted)->toContain('plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun')
		->not->toContain('plugin_hmib_processes');

	$engines = hmib_test_engines();

	expect($engines['plugin_hmib_processes'])->toBe('MEMORY');
	unset($engines['plugin_hmib_processes']);
	expect(array_unique(array_values($engines)))->toBe(array('InnoDB'));
	expect(hmib_test_sql('SELECT name FROM plugin_hmib_hrSWRun WHERE host_id = 9001')->fetchColumn())->toBe('sshd');
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('plugin_hmib_hrSWRun', 'seconds');
});

it('warns about a table it cannot convert, and goes on', function () {
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSystem ENGINE=MyISAM');
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSWRun ENGINE=MyISAM');
	hmib_test_mock_db('db_execute', 'ALTER TABLE `plugin_hmib_hrSystem`', false);

	try {
		expect(hmib_convert_innodb())->toContain('plugin_hmib_hrSWRun')->not->toContain('plugin_hmib_hrSystem');
		expect($GLOBALS['__test_cacti_log'])->toContain('WARNING: Could not convert table plugin_hmib_hrSystem to InnoDB');
	} finally {
		hmib_test_sql('ALTER TABLE plugin_hmib_hrSystem ENGINE=InnoDB');
	}
});

it('is a no-op the second time', function () {
	hmib_convert_innodb();

	$GLOBALS['__test_db_calls']  = array();
	$GLOBALS['__test_cacti_log'] = array();

	expect(hmib_convert_innodb())->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toBeEmpty();
});

// InnoDB returns rows in primary key order, so the later rule must win by id.
it('lets the later of two overlapping host type rules win', function (Closure $classify) {
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSystemTypes ENGINE=InnoDB');
	hmib_test_sql("INSERT INTO plugin_hmib_hrSystemTypes (id, sysObjectID, sysDescrMatch, name, version) VALUES
		(1, '.1.3.9', 'Linux', 'Older', '1'), (2, '.1.3', 'Linux', 'Newer', '1')");
	hmib_test_sql("INSERT INTO plugin_hmib_hrSystem (host_id, host_status, sysObjectID, sysDescr) VALUES (9001, 3, '.1.3.9.1', 'Linux box')");

	ob_start();
	$classify();
	ob_end_clean();

	expect((int) hmib_test_sql('SELECT host_type FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBe(2);
})->with(array(
	'poller summaries'  => array(fn () => hmib_update_summaries(9001)),
	'associate_os_type' => array(fn () => hmib_test_associate_process_hosts()),
));

it('creates the running processes table with an index by Device', function () {
	unset($GLOBALS['__test_pdo']);
	$GLOBALS['__test_db_calls'] = array();

	hmib_setup_table();

	$create = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_contains($sql, '`plugin_hmib_hrSWRun` (')));
	expect($create)->toHaveCount(1);
	expect($create[0])->toContain('INDEX `host_id` (`host_id`)');
});

// The collector marks and prunes a Device's processes by host_id; without the
// index each Device scanned, and on InnoDB locked, every Device's rows.
it('adds the Device index to the running processes table on upgrade, once', function () {
	if (hmib_test_sql("SHOW KEYS FROM plugin_hmib_hrSWRun WHERE Key_name = 'host_id'")->fetch() !== false) {
		hmib_test_sql('ALTER TABLE plugin_hmib_hrSWRun DROP INDEX host_id');
	}

	hmib_hrswrun_index_setup();

	$plan = hmib_test_sql('EXPLAIN UPDATE plugin_hmib_hrSWRun SET present = 0 WHERE host_id = 9001')->fetch(PDO::FETCH_ASSOC);
	expect($plan['key'])->toBe('host_id');

	$GLOBALS['__test_db_calls'] = array();
	hmib_hrswrun_index_setup();
	expect(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_contains($sql, 'ALTER')))->toBeEmpty();
});

it('dates the running processes of an earlier version from their process events on upgrade, once', function () {
	hmib_test_sql('ALTER TABLE plugin_hmib_hrSWRun DROP COLUMN first_seen');
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name) VALUES (9001, 11, 'sshd'), (9001, 12, 'sshd'), (9001, 13, 'cron'), (9001, 14, 'top')");
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids, up, since) VALUES (9001, 'sshd', '11,12', 1, 1700000000), (9001, 'cron', '13', 0, 0)");

	hmib_hrswrun_index_setup();

	$seen = fn (): array => hmib_test_sql('SELECT `index`, IF(UNIX_TIMESTAMP(first_seen) > UNIX_TIMESTAMP() - 60, 0, UNIX_TIMESTAMP(first_seen)) AS since
		FROM plugin_hmib_hrSWRun WHERE host_id = 9001 ORDER BY `index`')->fetchAll(PDO::FETCH_KEY_PAIR);

	// Not up yet, or not followed at all: from the upgrade.
	expect($seen())->toEqual(array(11 => 1700000000, 12 => 1700000000, 13 => 0, 14 => 0));
	expect(hmib_test_sql("SHOW COLUMNS FROM plugin_hmib_hrSWRun")->fetchAll(PDO::FETCH_COLUMN))
		->toBe(array('host_id', 'index', 'name', 'path', 'parameters', 'type', 'status', 'perfCPU', 'perfMemory', 'first_seen', 'cpu_percent', 'perf_time', 'present'));

	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET first_seen = NOW() WHERE `index` = 11');
	hmib_hrswrun_index_setup();

	expect($seen()[11])->toEqual(0);
});
