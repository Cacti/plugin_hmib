<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs hmib_os_types_setup() against MariaDB, as an upgrade does on an install
 * that already has OS types of its own.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_OS_TYPES_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch');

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
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_OS_TYPES_TEST_TABLES);
	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);

	if (isset($GLOBALS['__hmib_config_restore'])) {
		$GLOBALS['config'] = $GLOBALS['__hmib_config_restore'];
		unset($GLOBALS['__hmib_config_restore']);
	}

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_OS_TYPES_TEST_TABLES);
	}
});

/** The name of the type the collector gives a Device: the last that matches, in id order. */
function hmib_test_os_type_name(string $sysObjectID, string $sysDescr): string {
	return (string) hmib_test_sql("SELECT name FROM plugin_hmib_hrSystemTypes
		WHERE ? LIKE CONCAT(sysObjectID, '%') AND ? LIKE CONCAT('%', sysDescrMatch, '%')
		ORDER BY id DESC
		LIMIT 1", array($sysObjectID, $sysDescr))->fetchColumn();
}

function hmib_test_os_type_id(string $sysDescrMatch): int {
	return (int) hmib_test_sql('SELECT id FROM plugin_hmib_hrSystemTypes WHERE sysDescrMatch = ?', array($sysDescrMatch))->fetchColumn();
}

it('keeps the OS types an install had that are the same as new ones after the more generic new ones', function () {
	$windows = '.1.3.6.1.4.1.311.1.1.3.1';
	$linux   = '.1.3.6.1.4.1.8072.3.2.10';

	// Stock types, then three an administrator added that the defaults now have too.
	hmib_test_sql("INSERT INTO plugin_hmib_hrSystemTypes (id, sysObjectID, sysDescrMatch, name, version) VALUES
		(17, ?, 'Windows Version 6.3', 'Windows 2016 Server', '2016'),
		(18, ?, 'Linux', 'Linux', 'Linux'),
		(30, ?, 'Windows Version 6.3 (Build 2', 'Win 11 desktops', '11'),
		(31, ?, 'Linux%uek%', 'Oracle Linux', 'OL'),
		(32, ?, 'Linux%amzn2023%', 'Amazon Linux 2023', '2023')", array($windows . '.2', $linux, $windows . '.1', $linux, $linux));
	hmib_fx_system(9001, 30, 'Windows Version 6.3 (Build 26100 Multiprocessor Free)', $windows . '.1');
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_type_id) VALUES (1, 'oracle', 31)");

	hmib_os_types_setup();

	// builds without a type of their own, which only the generic types match
	expect(hmib_test_os_type_name($windows . '.1', 'Software: Windows Version 6.3 (Build 26400 Multiprocessor Free)'))->toBe('Win 11 desktops');
	expect(hmib_test_os_type_name($windows . '.2', 'Software: Windows Version 6.3 (Build 26100 Multiprocessor Free)'))->toBe('Windows Server');
	expect(hmib_test_os_type_name($linux, 'Linux ora01 4.14.35-2047.543.3.el7uek.x86_64'))->toBe('Oracle Linux');
	expect(hmib_test_os_type_name($linux, 'Linux ip-10-0-0-2 6.1.72-96.166.amzn2023.x86_64'))->toBe('Amazon Linux 2023');
	expect(hmib_test_os_type_name($linux, 'Linux ip-10-0-0-1 5.10.205-195.807.amzn2.x86_64'))->toBe('Amazon Linux 2');

	// Their Devices and watch rules move with them.
	expect((int) hmib_test_sql('SELECT host_type FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBe(hmib_test_os_type_id('Windows Version 6.3 (Build 2'));
	expect((int) hmib_test_sql('SELECT host_type_id FROM plugin_hmib_watch WHERE id = 1')->fetchColumn())->toBe(hmib_test_os_type_id('Linux%uek%'));

	// No id is taken twice, now or by the next type.
	hmib_test_sql("INSERT INTO plugin_hmib_hrSystemTypes (sysObjectID, sysDescrMatch, name, version) VALUES ('.1.3', 'Haiku', 'Haiku', 'R1')");
	expect((int) hmib_test_sql('SELECT COUNT(DISTINCT id) - COUNT(*) FROM plugin_hmib_hrSystemTypes')->fetchColumn())->toBe(0);
	expect(hmib_test_os_type_id('Haiku'))->toBe((int) hmib_test_sql('SELECT MAX(id) FROM plugin_hmib_hrSystemTypes')->fetchColumn());

	// Run again, it changes nothing.
	$ids = hmib_test_sql('SELECT sysDescrMatch, id FROM plugin_hmib_hrSystemTypes ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
	hmib_os_types_setup();
	expect(hmib_test_sql('SELECT sysDescrMatch, id FROM plugin_hmib_hrSystemTypes ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR))->toBe($ids);
});
