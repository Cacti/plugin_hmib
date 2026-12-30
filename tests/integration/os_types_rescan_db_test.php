<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the repair of rescan_types() against MariaDB: the Devices of a deleted
 * OS type, and of the placeholder types a rescan deletes, get no type, so that
 * they are matched again; Devices of a type that exists keep it.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_OS_RESCAN_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/types.php';
	hmib_test_define_function('hmib_types.php', 'rescan_types');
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
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_OS_RESCAN_TEST_TABLES);
	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);
	$_SESSION                     = array();
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);

	if (isset($GLOBALS['__hmib_config_restore'])) {
		$GLOBALS['config'] = $GLOBALS['__hmib_config_restore'];
		unset($GLOBALS['__hmib_config_restore']);
	}

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_OS_RESCAN_TEST_TABLES);
	}
});

function hmib_test_rescan_types(): array {
	return array_map('intval', hmib_test_sql('SELECT host_id, host_type FROM plugin_hmib_hrSystem ORDER BY host_id')->fetchAll(PDO::FETCH_KEY_PAIR));
}

it('sets only the Devices of a missing type back to no type', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');
	hmib_fx_system(9001, 22, 'Linux box', '.1.3.99');
	hmib_fx_system(9002, 41, 'Haiku box', '.1.3.98');
	hmib_fx_system(9003, 0, 'Haiku box', '.1.3.98');

	hmib_clear_missing_host_types();

	expect(hmib_test_rescan_types())->toBe(array(9001 => 22, 9002 => 0, 9003 => 0));
});

it('matches again the Devices of a deleted type and of the placeholder types it deletes', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');
	hmib_fx_type(40, '.1.3.77', 'Box', 'New Type', 'Unknown');
	hmib_fx_system(9001, 41, 'Linux box', '.1.3.99');
	hmib_fx_system(9002, 40, 'Box', '.1.3.77');

	rescan_types();

	$types = hmib_test_rescan_types();

	expect($types[9001])->toBe(22);
	expect($types[9002])->toBe(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = 40')->fetchColumn())->toBe(0);
	expect((int) hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE name = 'New Type' AND sysObjectID = '.1.3.77'")->fetchColumn())->toBe(1);
});
