<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A remote's local tables, the event ids of the alarm outbox and the sync
 * outbox (includes/remote_sync.php), against MariaDB. A second connection with
 * shadowed tables stands in for the remote's local server, so the main tables
 * are only read.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/remote.php';

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_remote_save();

	$tables = hmib_test_sql("SHOW TABLES LIKE 'plugin\\_hmib\\_%'")->fetchAll(PDO::FETCH_COLUMN);

	// The core tables hmib_setup_table() and the alarms write to come along.
	hmib_test_remote_servers('offline', 3, hmib_test_local_server(array_merge($tables, array('settings', 'data_input_data', 'snmp_query_graph'))), hmib_test_connect());

	$GLOBALS['__test_config']    = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
	$GLOBALS['__test_db_calls']  = array();
	$GLOBALS['__test_cacti_log'] = array();
});

afterEach(function () {
	if (hmib_test_connect() !== null) {
		hmib_test_remote_restore();
	}

	// Lets the local connection, and its tables, go.
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();
	hmib_test_reset_db_mocks();
});

/** The rows a query returns on the remote's local server. */
function hmib_test_local_rows(string $sql): array {
	return $GLOBALS['local_db_cnn_id']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** Makes the local alarm outbox one from before the event ids. */
function hmib_test_drop_event_ids(): void {
	$GLOBALS['local_db_cnn_id']->exec('ALTER TABLE plugin_hmib_alarm_outbox DROP INDEX event_id, DROP COLUMN event_id');
}

it('stores each event id once', function () {
	expect(hmib_alarm_apply(array('id' => 9001, 'poller_id' => 3), 'cpu', '', 'critical', array()))->toBe('raised');

	$rows = hmib_test_local_rows('SELECT event_id, payload FROM plugin_hmib_alarm_outbox');
	expect($rows)->toHaveCount(1);
	expect($rows[0]['event_id'])->toBe(json_decode($rows[0]['payload'], true)['event_id'])->toHaveLength(64);

	expect(fn () => db_execute_prepared("INSERT INTO plugin_hmib_alarm_outbox (alarm_id, host_id, payload, event_id) VALUES (2, 9001, '{}', ?)", array($rows[0]['event_id'])))
		->toThrow(PDOException::class, 'Duplicate entry');
});

it('adds event ids to an outbox made before the column', function () {
	hmib_test_drop_event_ids();

	$ids = array();

	foreach (array(1, 2) as $sequence) {
		$event = hmib_alarm_event(array('alarm_key' => 'hmib:9001:cpu', 'host_id' => 9001, 'kind' => 'cpu', 'episode' => 1, 'sequence' => $sequence, 'severity' => 'major'), 'raised', array('id' => 9001), array(), 3, time());
		$ids[] = $event['event_id'];

		db_execute_prepared("INSERT INTO plugin_hmib_alarm_outbox (alarm_id, host_id, transition, payload) VALUES (1, 9001, 'raised', ?)", array(json_encode($event)));
	}

	hmib_alarms_setup();

	expect(array_column(hmib_test_local_rows('SELECT event_id FROM plugin_hmib_alarm_outbox ORDER BY id'), 'event_id'))->toBe($ids);
	expect(hmib_test_local_rows("SHOW KEYS FROM plugin_hmib_alarm_outbox WHERE Key_name = 'event_id' AND Non_unique = 0"))->toHaveCount(1);

	// The columns are those of a new table, in the same order.
	expect(array_column(hmib_test_local_rows('SHOW COLUMNS FROM plugin_hmib_alarm_outbox'), 'Type', 'Field'))
		->toBe(array_column(hmib_test_sql('SHOW COLUMNS FROM plugin_hmib_alarm_outbox')->fetchAll(), 'Type', 'Field'));

	// Run again, it changes nothing.
	$GLOBALS['__test_db_calls'] = array();
	hmib_alarms_setup();

	expect(preg_grep('/^(ALTER|UPDATE)/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('adds a missing column to the local tables, not to those of main', function () {
	hmib_test_drop_event_ids();
	$GLOBALS['local_db_cnn_id']->exec('ALTER TABLE plugin_hmib_hrSystemTypes DROP COLUMN hrStorage_freq');

	$uuid = "SELECT value FROM settings WHERE name = 'hmib_instance_uuid'";
	$main = hmib_test_sql($uuid)->fetchAll();

	$GLOBALS['config']['connection'] = 'online';
	expect(hmib_remote_use_main_db())->toBeTrue();

	hmib_remote_tables();

	expect(hmib_test_default_connection())->toBe(hmib_test_connect());
	expect(hmib_test_local_rows("SHOW COLUMNS FROM plugin_hmib_alarm_outbox LIKE 'event_id'"))->toHaveCount(1);
	expect(hmib_test_local_rows("SHOW COLUMNS FROM plugin_hmib_hrSystemTypes LIKE 'hrStorage_freq'"))->toHaveCount(1);

	// The local server gets an UUID of its own until main's settings reach it.
	expect(hmib_test_local_rows($uuid))->toHaveCount(1);
	expect(hmib_test_sql($uuid)->fetchAll())->toBe($main);
});

it('installs its default OS types into a table that has the frequency columns', function () {
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");
	$GLOBALS['config']['library_path'] = $stub;

	hmib_setup_table();

	expect(hmib_test_local_rows('SELECT * FROM plugin_hmib_hrSystemTypes WHERE id = 20'))->toEqual(array(array(
		'id' => 20, 'sysObjectID' => '.1.3.6.1.4.1.8072.3.2.10', 'sysDescrMatch' => 'Linux%ubuntu%', 'name' => 'Ubuntu', 'version' => 'ubuntu',
		'hrDevices_freq' => null, 'hrSWRun_freq' => null, 'hrSWRunPerf_freq' => null, 'hrSWInstalled_freq' => null, 'hrStorage_freq' => null, 'hrProcessor_freq' => null,
	)));
	expect(hmib_test_local_rows('SELECT id FROM plugin_hmib_hrSystemTypes'))->toHaveCount(28);
	expect(hmib_test_local_rows('SELECT id FROM plugin_hmib_types'))->toHaveCount(51);
});

it('keeps one sync outbox row for each changed item', function () {
	// Made anew, in the test database itself.
	unset($GLOBALS['database_sessions'], $GLOBALS['local_db_cnn_id']);
	hmib_test_sql('DROP TABLE IF EXISTS plugin_hmib_sync_outbox');
	hmib_test_create_plugin_tables();

	expect(array_column(hmib_test_sql('SHOW COLUMNS FROM plugin_hmib_sync_outbox')->fetchAll(), 'Type', 'Field'))->toBe(array(
		'id'        => 'bigint(20) unsigned',
		'entity'    => 'varchar(10)',
		'entity_id' => 'bigint(20) unsigned',
		'created'   => 'timestamp',
	));

	$local = hmib_test_local_server(array('plugin_hmib_sync_outbox'));

	$local->exec("INSERT IGNORE INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES ('alarm', 7), ('event', 7), ('alarm', 7)");

	expect($local->query('SELECT entity, entity_id FROM plugin_hmib_sync_outbox ORDER BY id')->fetchAll())->toEqual(array(
		array('entity' => 'alarm', 'entity_id' => 7),
		array('entity' => 'event', 'entity_id' => 7),
	));
	expect(hmib_test_sql('SELECT id FROM plugin_hmib_sync_outbox')->fetchAll())->toBe(array());
});

it('undoes an alarm whose outbox row the database refuses', function () {
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_alarm_outbox', false);

	expect(hmib_alarm_apply(array('id' => 9001, 'poller_id' => 3), 'cpu', '', 'critical', array()))->toBeNull();
	expect(hmib_test_local_rows('SELECT id FROM plugin_hmib_alarms'))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});
