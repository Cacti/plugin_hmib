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
 * OS type are matched again; surviving placeholders keep their IDs and
 * assignments throughout the rescan. Also adds OS
 * types while another request adds one with the same patterns or id.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_OS_RESCAN_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/types.php';
	hmib_test_define_function('hmib_types.php', 'rescan_types');
	hmib_test_define_function('hmib_types.php', 'hmib_host_type_save');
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
	$GLOBALS['__test_raised_messages'] = array();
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

it('repairs deleted types without releasing surviving placeholder IDs', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');
	hmib_fx_type(40, '.1.3.77', 'Box', 'New Type', 'Unknown');
	hmib_fx_system(9001, 41, 'Linux box', '.1.3.99');
	hmib_fx_system(9002, 40, 'Box', '.1.3.77');

	// An import interleaved before any write must still find the surviving ID reserved.
	hmib_test_mock_db('db_execute_prepared', function ($sql) {
		expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = 40')->fetchColumn())->toBe(1);

		return false;
	}, null);

	rescan_types();

	$types = hmib_test_rescan_types();

	expect($types[9001])->toBe(22);
	expect($types[9002])->toBe(40);
	// The surviving placeholder keeps its ID reserved throughout the rescan.
	expect(hmib_test_sql("SELECT id FROM plugin_hmib_hrSystemTypes WHERE name = 'New Type' AND sysObjectID = '.1.3.77'")->fetchAll(PDO::FETCH_COLUMN))->toBe(array(40));
	expect(array_column($GLOBALS['__test_raised_messages'], 0))->not->toContain('hmib_rescan_rules');
});

it('names the watch rules of a placeholder it removes, as its Devices have another type now', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');
	hmib_fx_type(45, '.1.3.99', 'Linux box', 'New Type', 'Unknown');
	hmib_fx_system(9001, 45, 'Linux box', '.1.3.99');
	hmib_test_sql("INSERT INTO plugin_hmib_watch (name, host_type_id, enabled) VALUES ('sshd', 45, 'on')");

	rescan_types();

	expect(hmib_test_rescan_types()[9001])->toBe(22);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = 45')->fetchColumn())->toBe(0);
	expect(array_column($GLOBALS['__test_raised_messages'], 0))->toContain('hmib_rescan_rules');
});

it('creates a type and returns its id', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');

	$id = hmib_host_type_save(0, 'Haiku', 'R1', 'Haiku', '.1.3.98');

	expect($id)->toBeGreaterThan(22);
	expect(hmib_test_sql('SELECT name FROM plugin_hmib_hrSystemTypes WHERE id = ?', array($id))->fetchColumn())->toBe('Haiku');
});

it('leaves a type alone that took the same patterns after the check', function () {
	hmib_fx_type(22, '.1.3.99', 'Linux', 'Linux', '1');
	// the check ran before the other request added its type
	hmib_test_mock_db('db_fetch_row_prepared', 'AND id != ?', array());
	hmib_test_connect()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

	try {
		expect(hmib_host_type_save(0, 'Haiku', 'R1', 'Linux', '.1.3.99'))->toBe(0);
	} finally {
		hmib_test_connect()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	}

	expect(hmib_test_sql('SELECT id, name FROM plugin_hmib_hrSystemTypes')->fetchAll(PDO::FETCH_KEY_PAIR))->toEqual(array(22 => 'Linux'));
});

it('adds a type with an id only while no other type has that id', function () {
	$type = array('id' => 40, 'name' => 'Haiku', 'version' => 'R1', 'sysDescrMatch' => 'Haiku', 'sysObjectID' => '.1.3.98');

	expect(hmib_host_type_insert($type))->toBeTrue();
	expect(hmib_host_type_insert(array_merge($type, array('sysDescrMatch' => 'Plan 9'))))->toBeFalse();
	expect(hmib_test_sql('SELECT id, sysDescrMatch FROM plugin_hmib_hrSystemTypes')->fetchAll(PDO::FETCH_KEY_PAIR))->toEqual(array(40 => 'Haiku'));
});
