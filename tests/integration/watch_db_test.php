<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the watch list statements of includes/watch.php against MariaDB.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_WATCH_TEST_TABLES = array('host', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun', 'plugin_hmib_watch', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}


	// creating the plugin tables include_once()s core's lib/database.php
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");

	$GLOBALS['__hmib_config_restore'] = $GLOBALS['config'];
	$GLOBALS['config']['library_path'] = $stub;

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']  = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
	$GLOBALS['hmib_on_behalf'] = false;
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_WATCH_TEST_TABLES);
	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_config'] = array();

	if (isset($GLOBALS['__hmib_config_restore'])) {
		$GLOBALS['config'] = $GLOBALS['__hmib_config_restore'];
		unset($GLOBALS['__hmib_config_restore']);
	}

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_WATCH_TEST_TABLES);
	}
});

function hmib_test_watch_insert(int $id, int $type, int $host_id, string $enabled = 'on') {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_type_id, host_id, enabled) VALUES (?, 'nginx', ?, ?, ?)", array($id, $type, $host_id, $enabled));
}

function hmib_test_watch_status(): array {
	return hmib_test_sql("SELECT subject, status FROM plugin_hmib_alarms ORDER BY CAST(subject AS UNSIGNED)")->fetchAll(PDO::FETCH_KEY_PAIR);
}

it('selects, raises and recovers rules against the database', function () {
	hmib_fx_host(9001, 'one');
	hmib_fx_system(9001, 3, 'Linux', '.1.3');
	hmib_fx_process(9001, 1, 'sshd');

	hmib_test_watch_insert(1, 0, 0);
	hmib_test_watch_insert(2, 3, 0);
	hmib_test_watch_insert(3, 0, 9001);
	hmib_test_watch_insert(4, 4, 0);
	hmib_test_watch_insert(5, 0, 9002);
	hmib_test_watch_insert(6, 0, 0, '');

	expect(array_map('intval', array_column(hmib_watch_rules_for_host(9001, 3), 'id')))->toBe(array(1, 2, 3));

	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	hmib_watch_evaluate($host, 'ok');
	hmib_watch_evaluate($host, 'ok');

	expect(hmib_test_watch_status())->toBe(array(1 => 'raised', 2 => 'raised', 3 => 'raised'));

	// The Device changes OS type, one rule is disabled and another is removed.
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 4 WHERE host_id = 9001');
	hmib_test_sql("UPDATE plugin_hmib_watch SET enabled = '' WHERE id = 3");
	hmib_watch_evaluate($host, 'ok');

	expect(hmib_test_watch_status())->toBe(array(1 => 'raised', 2 => 'cleared', 3 => 'cleared', 4 => 'cleared'));

	hmib_watch_rule_removed(1);

	expect(hmib_test_watch_status()[1])->toBe('cleared');
});
