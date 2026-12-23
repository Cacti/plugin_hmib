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
	unset($GLOBALS['__test_pdo']);
	$GLOBALS['__test_disabled_plugins'] = array();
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

/**
 * Makes this the main poller, with its own copy of every table the sync reads,
 * one remote (3) and OS types, watch rules and maint windows to send, and
 * returns the remote's local server. $drop names remote tables to leave out.
 */
function hmib_test_sync_servers(array $drop = array()): PDO {
	$tables = array('plugin_hmib_types', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch', 'settings');

	unset($GLOBALS['database_sessions'], $GLOBALS['local_db_cnn_id'], $GLOBALS['remote_db_cnn_id']);
	$GLOBALS['config']['poller_id'] = 1;

	$main                  = hmib_test_local_server(array_merge($tables, array('host', 'poller')));
	$GLOBALS['__test_pdo'] = $main;

	$main->exec("DELETE FROM settings WHERE name LIKE 'hmib%'");
	$main->exec('CREATE TEMPORARY TABLE plugin_maint_hosts (type int(6) NOT NULL, host int(12) NOT NULL, schedule int(12) NOT NULL,
		PRIMARY KEY (type, schedule, host)) ENGINE=InnoDB');
	$main->exec('CREATE TEMPORARY TABLE plugin_maint_schedules (id int(11) NOT NULL AUTO_INCREMENT, name varchar(128) COLLATE utf8mb4_unicode_ci,
		etime int(22) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

	$main->exec("INSERT INTO plugin_hmib_types (id, oid, description) VALUES (7, '.1.3.6.1.2.1.25.2.1.4', 'Fixed Disk')");
	$main->exec("INSERT INTO plugin_hmib_hrSystemTypes (id, name, version, sysObjectID, sysDescrMatch, hrSWRun_freq) VALUES (20, 'Ubuntu', 'ubuntu', '.1.3', 'Linux%', 600)");
	$main->exec("INSERT INTO plugin_hmib_watch (name) VALUES ('sshd'), ('cron')");
	$main->exec("INSERT INTO host (id, description, poller_id, deleted) VALUES (9001, 'mine', 3, ''), (9002, 'other', 2, '')");
	$main->exec("INSERT INTO poller (id, name, disabled) VALUES (1, 'main', ''), (3, 'remote', '')");
	$main->exec("INSERT INTO plugin_maint_schedules (id, name, etime) VALUES (1, 'all', 100), (2, 'mine', 200), (3, 'other', 300)");
	$main->exec('INSERT INTO plugin_maint_hosts (type, host, schedule) VALUES (1, 0, 1), (1, 9001, 2), (1, 9002, 3), (2, 9001, 3)');

	$remote = hmib_test_local_server(array_values(array_diff($tables, $drop)));
	$remote->exec("DELETE FROM settings WHERE name LIKE 'hmib%'");

	// The remote has no maint tables yet. Core's own tables may exist in the shared test database.
	hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn) => $conn === $remote && str_starts_with($sql, 'SHOW TABLES')
		&& (str_contains($params[0], 'maint') || in_array(stripslashes($params[0]), $drop, true)), '');

	$GLOBALS['__test_config'] = array('hmib_remote_collection' => 'on');

	return $remote;
}

/** Runs core's replicate_out hook for poller 3. */
function hmib_test_replicate(PDO $remote, string $class = 'all', int $poller_id = 3): array {
	$data = array('remote_poller_id' => $poller_id, 'rcnn_id' => $remote, 'class' => $class);

	expect(hmib_replicate_out($data))->toBe($data);

	return $data;
}

/** All rows of one query on a server. */
function hmib_test_rows_on(PDO $server, string $sql): array {
	return $server->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

it('sends OS types, watch lists and maint windows to a remote', function () {
	$remote = hmib_test_sync_servers();
	$main   = $GLOBALS['__test_pdo'];

	$remote->exec("INSERT INTO plugin_hmib_watch (name) VALUES ('stale')");

	hmib_test_replicate($remote);

	foreach (array('plugin_hmib_types', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch') as $table) {
		expect(hmib_test_rows_on($remote, "SELECT * FROM $table ORDER BY id"))->toBe(hmib_test_rows_on($main, "SELECT * FROM $table ORDER BY id"));
	}

	expect(hmib_test_rows_on($remote, 'SELECT hrSWRun_freq FROM plugin_hmib_hrSystemTypes WHERE id = 20'))->toEqual(array(array('hrSWRun_freq' => 600)));
	expect(hmib_test_rows_on($remote, 'SELECT type, host, schedule FROM plugin_maint_hosts ORDER BY schedule'))->toEqual(array(
		array('type' => 1, 'host' => 0, 'schedule' => 1),
		array('type' => 1, 'host' => 9001, 'schedule' => 2),
	));
	expect(array_column(hmib_test_rows_on($remote, 'SELECT id FROM plugin_maint_schedules ORDER BY id'), 'id'))->toEqual(array(1, 2));

	$creates = preg_grep('/^CREATE/', array_column($GLOBALS['__test_db_calls'], 'sql'));
	expect($creates)->toHaveCount(2);
	expect(preg_grep('/COLLATE|AUTO_INCREMENT=/i', $creates))->toBe(array());

	$digest = hmib_sync_config(3)['digest'];

	expect($digest)->toHaveLength(64);
	expect(hmib_test_rows_on($remote, "SELECT value FROM settings WHERE name = 'hmib_remote_config'"))->toBe(array(array('value' => $digest)));
	expect($GLOBALS['__test_config']['hmib_remote_sent_3'])->toBe($digest);
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('makes a maint table anew when its columns differ', function () {
	$remote = hmib_test_sync_servers();
	$remote->exec('CREATE TEMPORARY TABLE plugin_maint_hosts (type int(6) NOT NULL) ENGINE=InnoDB');
	$remote->exec('CREATE TEMPORARY TABLE plugin_maint_schedules (id int(11) NOT NULL) ENGINE=InnoDB');
	hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn) => $conn === $remote && str_contains($params[0] ?? '', 'maint'), 'there');

	hmib_test_replicate($remote);

	expect(hmib_test_rows_on($remote, 'SELECT * FROM plugin_maint_hosts'))->toHaveCount(2);
	expect(hmib_test_rows_on($remote, 'SELECT * FROM plugin_maint_schedules'))->toHaveCount(2);
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('keeps the previous copy when a write fails', function () {
	$remote = hmib_test_sync_servers();
	$remote->exec("INSERT INTO plugin_hmib_types (id, oid, description) VALUES (1, '.1', 'old')");
	$remote->exec("INSERT INTO plugin_hmib_watch (name) VALUES ('old')");
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO `plugin_hmib_watch`', false);

	hmib_test_replicate($remote);

	expect(array_column(hmib_test_rows_on($remote, 'SELECT description FROM plugin_hmib_types'), 'description'))->toBe(array('old'));
	expect(array_column(hmib_test_rows_on($remote, 'SELECT name FROM plugin_hmib_watch'), 'name'))->toBe(array('old'));
	expect(hmib_test_rows_on($remote, "SELECT value FROM settings WHERE name = 'hmib_remote_config'"))->toBe(array());
	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_remote_sent_3');
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('ERROR');
});

it('sends nothing when a read fails', function (string $needle) {
	$remote = hmib_test_sync_servers();
	$remote->exec("INSERT INTO plugin_hmib_watch (name) VALUES ('old')");
	hmib_test_mock_db('db_fetch_assoc_prepared', $needle, false);

	hmib_test_replicate($remote);

	expect(array_column(hmib_test_rows_on($remote, 'SELECT name FROM plugin_hmib_watch'), 'name'))->toBe(array('old'));
	expect(preg_grep('/^(DELETE|INSERT|REPLACE|CREATE|DROP)/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_remote_sent_3');
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);

	// Nor is main's check misled: it neither asks for a sync nor records one.
	$GLOBALS['__test_cacti_log'] = array();
	hmib_sync_request();

	expect(preg_grep('/requires_sync/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_remote_asked_3');
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
})->with(array(
	'watch rules'   => 'FROM plugin_hmib_watch',
	'maint windows' => 'FROM plugin_maint_hosts',
	'settings'      => 'FROM settings',
));

it('writes nothing when it should not', function (Closure $arrange, string $class = 'all', int $poller_id = 3, array $drop = array()) {
	$remote = hmib_test_sync_servers($drop);
	$arrange();

	hmib_test_replicate($remote, $class, $poller_id);

	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_remote_sent_3');
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
})->with(array(
	'setting off'           => array(function () {
		$GLOBALS['__test_config'] = array();
	}),
	'class settings'        => array(function () {}, 'settings'),
	'poller 1'              => array(function () {}, 'all', 1),
	'remote tables missing' => array(function () {}, 'all', 3, array('plugin_hmib_watch')),
	'on a remote'           => array(function () {
		$GLOBALS['config']['poller_id'] = 3;
	}),
));

it('asks for a sync only when something changed', function () {
	$remote = hmib_test_sync_servers();
	$main   = $GLOBALS['__test_pdo'];

	$asks = function () use ($main): bool {
		$main->exec("UPDATE poller SET requires_sync = ''");
		hmib_sync_request();

		return $main->query('SELECT requires_sync FROM poller WHERE id = 3')->fetchColumn() === 'on';
	};

	expect($asks())->toBeTrue();
	expect($asks())->toBeFalse();

	// Undelivered after 300 seconds.
	$GLOBALS['__test_config']['hmib_remote_asked_3'] = hmib_sync_config(3)['digest'] . ':' . (time() - 301);
	expect($asks())->toBeTrue();

	hmib_test_replicate($remote);
	$GLOBALS['__test_config']['hmib_remote_asked_3'] = '';
	expect($asks())->toBeFalse();

	foreach (array(
		"INSERT INTO plugin_hmib_watch (name) VALUES ('nginx')",
		'UPDATE plugin_maint_schedules SET etime = 999 WHERE id = 2',
		"INSERT INTO settings (name, value) VALUES ('hmib_alert_cpu_warning', '55')",
	) as $change) {
		$main->exec($change);

		expect($asks())->toBeTrue();
		expect($asks())->toBeFalse();
	}

	expect($main->query('SELECT requires_sync FROM poller WHERE id = 1')->fetchColumn())->toBe('');
});

it('reports no rows changed for a statement a fixture answers', function () {
	$remote = hmib_test_sync_servers();
	db_execute("INSERT INTO plugin_hmib_watch (name) VALUES ('a')");
	expect(db_affected_rows())->toBe(1);

	hmib_test_mock_db('db_execute', 'DELETE', false);
	db_execute('DELETE FROM plugin_hmib_watch');

	expect(db_affected_rows())->toBe(0);
});

it('can set the sync outbox up twice in one process', function () {
	unset($GLOBALS['database_sessions'], $GLOBALS['local_db_cnn_id']);
	$GLOBALS['__test_pdo'] = hmib_test_connect();
	// Core keeps its first answer for a table, "missing" included.
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_sync_outbox', false);

	hmib_sync_setup();
	hmib_sync_setup();

	expect(preg_grep('/^CREATE/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('logs no statement of the transaction, so that core never retries one outside it', function () {
	$remote = hmib_test_sync_servers();
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO `plugin_hmib_watch`', false);
	$GLOBALS['__test_db_error'] = 'Deadlock found';

	hmib_test_replicate($remote);
	unset($GLOBALS['__test_db_error']);

	$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => ($call['conn'] ?? null) === $remote));
	$sql   = array_column($calls, 'sql');
	$inside = array_slice($calls, array_search('START TRANSACTION', $sql, true));

	expect(end($sql))->toBe('ROLLBACK');
	expect(array_filter($inside, fn ($call) => ($call['log'] ?? true) !== false))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('Deadlock found');
});

it('writes the settings the digest describes, over stale ones', function () {
	$remote = hmib_test_sync_servers();
	$main   = $GLOBALS['__test_pdo'];
	$query  = "SELECT name, value FROM settings WHERE name IN ('hmib_instance_uuid', 'hmib_alert_storage_ignore_valid') ORDER BY name";

	$main->exec("INSERT INTO settings (name, value) VALUES ('hmib_instance_uuid', 'new-uuid'), ('hmib_alert_storage_ignore_valid', '^/new')");
	$remote->exec("INSERT INTO settings (name, value) VALUES ('hmib_instance_uuid', 'old-uuid'), ('hmib_alert_storage_ignore_valid', '^/old')");

	hmib_test_replicate($remote);

	expect(hmib_test_rows_on($remote, $query))->toHaveCount(2)->toBe(hmib_test_rows_on($main, $query));
});

/** Gives the remote maint tables with other columns, and a delivered copy. */
function hmib_test_old_maint_tables(PDO $remote): void {
	$remote->exec('CREATE TEMPORARY TABLE plugin_maint_hosts (type int(6) NOT NULL) ENGINE=InnoDB');
	$remote->exec('CREATE TEMPORARY TABLE plugin_maint_schedules (id int(11) NOT NULL) ENGINE=InnoDB');
	$remote->exec("INSERT INTO settings (name, value) VALUES ('hmib_remote_config', 'old')");
	hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn) => $conn === $remote && str_contains($params[0] ?? '', 'maint'), 'there');
	$GLOBALS['__test_config']['hmib_remote_sent_3'] = 'old';
}

it('refuses the half copy when a write fails after a maint table was made anew', function () {
	$remote = hmib_test_sync_servers();
	hmib_test_old_maint_tables($remote);
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO `plugin_hmib_watch`', false);

	hmib_test_replicate($remote);

	expect(hmib_test_rows_on($remote, "SELECT value FROM settings WHERE name = 'hmib_remote_config'"))->toBe(array());
	// Not delivered, so that main asks again even when the digest is the old one.
	expect($GLOBALS['__test_config']['hmib_remote_sent_3'])->toBe('');
});

it('keeps a maint table it cannot first mark as a half copy', function () {
	$remote = hmib_test_sync_servers();
	hmib_test_old_maint_tables($remote);
	hmib_test_mock_db('db_execute', "name = 'hmib_remote_config'", false);

	hmib_test_replicate($remote);

	expect(preg_grep('/^DROP/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('does not make a maint table anew for integer display widths', function () {
	$remote = hmib_test_sync_servers();
	$main   = $GLOBALS['__test_pdo'];

	foreach (array('plugin_maint_hosts', 'plugin_maint_schedules') as $table) {
		$remote->exec($main->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1]);
	}

	hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn) => $conn === $remote && str_contains($params[0] ?? '', 'maint'), 'there');
	// Main answers as MySQL 8.0.19 and later do: int, not int(11).
	hmib_test_mock_db('db_fetch_assoc', fn ($sql, $params, $conn) => $conn !== $remote && str_starts_with($sql, 'SHOW COLUMNS'),
		fn ($sql) => array_map(fn ($column) => array('Type' => preg_replace('/int\(\d+\)/', 'int', $column['Type'])) + $column, $main->query($sql)->fetchAll(PDO::FETCH_ASSOC)));

	hmib_test_replicate($remote);

	expect(preg_grep('/^(DROP|CREATE)/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});
