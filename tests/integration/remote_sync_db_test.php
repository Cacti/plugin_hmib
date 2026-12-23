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

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	defined('HMIB_TASK_TIMEOUT') || define('HMIB_TASK_TIMEOUT', 1200);

	foreach (array('process_hosts', 'hmib_poller_lock', 'hmib_poller_unlock', 'hmib_launch_workers', 'hmib_wait_workers') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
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
	unset($GLOBALS['__test_pdo'], $GLOBALS['__test_hooks'], $GLOBALS['hmib_task_registry_converted']);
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

it('sends the configuration without maint windows while maint is disabled', function () {
	$remote = hmib_test_sync_servers();
	$main   = $GLOBALS['__test_pdo'];
	$maint  = array();

	$GLOBALS['__test_disabled_plugins'] = array('maint');

	foreach (array('db_fetch_assoc', 'db_fetch_assoc_prepared', 'db_fetch_row', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, function ($sql, $params) use (&$maint) {
			if (str_contains($sql . implode('', $params), 'maint')) {
				$maint[] = $sql;
			}

			return false;
		}, null);
	}

	hmib_test_replicate($remote);

	foreach (array('plugin_hmib_types', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch') as $table) {
		expect(hmib_test_rows_on($remote, "SELECT * FROM $table ORDER BY id"))->not->toBe(array())->toBe(hmib_test_rows_on($main, "SELECT * FROM $table ORDER BY id"));
	}

	expect($GLOBALS['__test_config']['hmib_remote_sent_3'])->toHaveLength(64);
	expect($maint)->toBe(array());
	expect(preg_grep('/plugin_maint_/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

const HMIB_STATE_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_collector_status', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

/**
 * Makes this remote 3, connected, with Devices of its own (9002, 9003), one
 * main collects (9001) and a deleted one (9004), each with a state and an open
 * alarm on main. The local server holds an earlier copy, of Device 9005.
 *
 * @param string[] $real_main  Tables main has in the test database itself.
 * @param string[] $real_local Tables the local server has there.
 *
 * @return PDO[] The main and the local server.
 */
function hmib_test_state_servers(array $real_main = array(), array $real_local = array()): array {
	$main  = hmib_test_local_server(array_diff(array_merge(HMIB_STATE_TEST_TABLES, array('host', 'settings', 'plugin_hmib_processes')), $real_main));
	$local = hmib_test_local_server(array_diff(array_merge(HMIB_STATE_TEST_TABLES, array('plugin_hmib_sync_outbox', 'settings')), $real_local));

	hmib_test_remote_servers('online', 3, $local, $main);
	hmib_remote_use_main_db();

	$main->exec("DELETE FROM settings WHERE name = 'hmib_instance_uuid'");
	$main->exec("INSERT INTO settings (name, value) VALUES ('hmib_instance_uuid', 'of main')");
	$main->exec("INSERT INTO host (id, description, poller_id, deleted) VALUES (9001, 'main', 1, ''), (9002, 'a', 3, ''), (9003, 'b', 3, ''), (9004, 'gone', 3, 'on')");

	foreach (array(9001, 9002, 9003, 9004) as $id) {
		hmib_test_state_rows($main, $id);
		expect(hmib_alarm_apply(array('id' => $id, 'poller_id' => $id === 9001 ? 1 : 3), 'cpu', '', 'critical', array()))->toBe('raised');
	}

	hmib_test_state_rows($local, 9005);
	$local->exec("INSERT INTO plugin_hmib_alarms (id, alarm_key, host_id) VALUES (1, 'hmib:9005:cpu', 9005)");
	$local->exec("INSERT INTO plugin_hmib_alarm_outbox (id, alarm_id, host_id, payload) VALUES (1, 1, 9005, '{}')");
	$local->exec("INSERT INTO settings (name, value) VALUES ('hmib_instance_uuid', 'of the remote'), ('hmib_remote_state', '1')");

	$GLOBALS['__test_db_calls'] = array();

	return array($main, $local);
}

/** Gives a Device a row in each collection state table, with times in the past. */
function hmib_test_state_rows(PDO $server, int $host_id): void {
	$server->exec("INSERT INTO plugin_hmib_hrSystem (host_id, host_type, date) VALUES ($host_id, 20, FROM_UNIXTIME(1700000000))");
	$server->exec("INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids, up, since) VALUES ($host_id, 'sshd', '7,8', 1, 1690000000), ($host_id, 'cron', '9', 0, 1)");
	$server->exec("INSERT INTO plugin_hmib_collector_status (host_id, collector, last_attempt, last_success) VALUES ($host_id, 'hrSWRun', FROM_UNIXTIME(1700000060), FROM_UNIXTIME(1700000000)), ($host_id, 'hrStorage', FROM_UNIXTIME(1700000060), NULL)");
}

/** Everything the state copy may change on a server. */
function hmib_test_state_of(PDO $server): array {
	$state = array('settings' => hmib_test_rows_on($server, "SELECT name, value FROM settings WHERE name IN ('hmib_instance_uuid', 'hmib_remote_state') ORDER BY name"));

	foreach (HMIB_STATE_TEST_TABLES as $table) {
		$state[$table] = hmib_test_rows_on($server, "SELECT * FROM $table ORDER BY 1, 2");
	}

	return $state;
}

/** The outbox rows of a server, as "device kind transition state", oldest first. */
function hmib_test_outbox_of(PDO $server): array {
	return array_column(hmib_test_rows_on($server, "SELECT CONCAT_WS(' ', o.host_id, a.kind, o.transition, o.state) AS line
		FROM plugin_hmib_alarm_outbox AS o
		INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id
		ORDER BY o.id"), 'line');
}

it('copies only its own Devices\' state', function () {
	[$main, $local] = hmib_test_state_servers();

	expect(hmib_sync_state_copy())->toBeTrue();

	foreach (HMIB_STATE_TEST_TABLES as $table) {
		$rows = hmib_test_rows_on($local, "SELECT * FROM $table ORDER BY 1, 2");

		expect(array_values(array_unique(array_column($rows, 'host_id'))))->toEqual(array(9002, 9003));
		expect($rows)->toBe(hmib_test_rows_on($main, "SELECT * FROM $table WHERE host_id IN (9002, 9003) ORDER BY 1, 2"));
	}

	expect(array_column(hmib_test_rows_on($local, 'SELECT id FROM plugin_hmib_alarms ORDER BY id'), 'id'))->toEqual(array(2, 3));
	expect((int) hmib_test_rows_on($local, "SELECT value FROM settings WHERE name = 'hmib_remote_state'")[0]['value'])->toBeGreaterThan(time() - 60)->toBeLessThanOrEqual(time());

	// The rest of the run goes on in main's database, outside a transaction.
	expect(hmib_test_default_connection())->toBe($main);
	expect($main->inTransaction())->toBeFalse();
	expect(hmib_test_rows_on($main, "SELECT value FROM settings WHERE name = 'hmib_remote_state'"))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('takes main\'s instance id', function () {
	[, $local] = hmib_test_state_servers();

	hmib_sync_state_copy();

	expect(hmib_test_rows_on($local, "SELECT value FROM settings WHERE name = 'hmib_instance_uuid'"))->toBe(array(array('value' => 'of main')));
});

it('copies the raise of an open alarm and what is still to send', function () {
	[$main, $local] = hmib_test_state_servers();
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'delivered'");

	$change = fn (int $id, string $kind, ?string $want) => hmib_alarm_apply(array('id' => $id, 'poller_id' => 3), $kind, '', $want, array());

	// 9002 cpu: recovered, not sent yet. 9003 cpu: open, all of it sent, in its second episode.
	$change(9002, 'cpu', 'major');
	$change(9003, 'cpu', null);
	$change(9003, 'cpu', 'critical');
	$change(9003, 'cpu', 'major');
	// 9002 memory: closed and sent.
	$change(9002, 'memory', 'critical');
	$change(9002, 'memory', null);
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'delivered'");
	$change(9002, 'cpu', null);
	// Reboots, which follow no raise: the first is sent.
	hmib_alarm_occurrence(array('id' => 9002, 'poller_id' => 3), 'device_reboot', 'warning', array());
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'delivered' WHERE transition = 'occurrence'");
	hmib_alarm_occurrence(array('id' => 9002, 'poller_id' => 3), 'device_reboot', 'warning', array());

	expect(hmib_sync_state_copy())->toBeTrue();

	expect(hmib_test_outbox_of($local))->toBe(array(
		'9002 cpu raised delivered',
		'9002 cpu updated delivered',
		'9003 cpu raised delivered',
		'9003 cpu updated delivered',
		'9002 cpu recovered pending',
		'9002 device_reboot occurrence pending',
	));
});

it('sends from the copy what the connected run would have sent', function () {
	[$main, $local] = hmib_test_state_servers();
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'suppressed' WHERE host_id = 9002");
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'delivered', poller_id = 1 WHERE host_id = 9003");

	// Raised in maintenance, recovered and raised again: two episodes, the first with a row still to send.
	$cpu = fn (int $id, ?string $want) => hmib_alarm_apply(array('id' => $id, 'poller_id' => 3), 'cpu', '', $want, array());
	$cpu(9002, null);
	$cpu(9002, 'critical');

	$sent   = array();
	$submit = function (array $event) use (&$sent) {
		$sent[] = $event;

		return array('status' => 'accepted');
	};

	expect(hmib_sync_state_copy())->toBeTrue();

	$raise = json_decode($main->query('SELECT payload FROM plugin_hmib_alarm_outbox ORDER BY id DESC LIMIT 1')->fetchColumn(), true);

	hmib_remote_go_local();
	$counts = hmib_alarms_dispatch(3, $submit, fn () => false);

	// The recovery of a suppressed raise is not sent; the second raise is, as main has it.
	expect($counts['suppressed'])->toBe(1);
	expect($sent)->toBe(array($raise));

	// The next change goes on from main's sequence, and to the collector that raised it.
	expect($cpu(9002, null))->toBe('recovered');
	expect($cpu(9003, null))->toBe('recovered');
	expect(hmib_test_rows_on($local, 'SELECT sequence FROM plugin_hmib_alarms ORDER BY id'))->toEqual(array(array('sequence' => 4), array('sequence' => 2)));
	expect(hmib_test_rows_on($local, 'SELECT poller_id FROM plugin_hmib_alarm_outbox ORDER BY id DESC LIMIT 2'))->toEqual(array(array('poller_id' => 1), array('poller_id' => 3)));
	expect($main->query('SELECT sequence FROM plugin_hmib_alarms WHERE id = 2')->fetchColumn())->toEqual(3);
});

/** Runs the main run's process_hosts() with no Device to collect. */
function hmib_test_connected_run(PDO $main): void {
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/poller.php', "<?php\n");

	$main->exec("UPDATE host SET disabled = 'on'");
	$GLOBALS['config']['library_path']       = $stub;
	$GLOBALS['hmib_task_registry_converted'] = false;
	$GLOBALS['start']                        = microtime(true);
	$GLOBALS['seed']                         = 77;

	ob_start();

	try {
		process_hosts();
	} finally {
		ob_end_clean();
	}
}

it('sends the recovery of a delivered raise when maintenance starts while cut off', function () {
	[$main, $local] = hmib_test_state_servers();

	$sent     = array();
	$in_maint = false;

	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['__test_hooks']            = array(
		'is_device_in_maintenance' => array(function () use (&$in_maint) {
			return $in_maint;
		}),
		'alarmmanager_submit'      => array(function (array $envelope) use (&$sent) {
			$sent[] = $envelope['event']['alarm_key'] . ' ' . $envelope['event']['transition'];

			return array('status' => 'accepted') + $envelope;
		}),
	);

	hmib_test_connected_run($main);
	expect($sent)->toContain('hmib:9002:cpu raised');

	$sent     = array();
	$in_maint = true;

	hmib_remote_go_local();
	expect(hmib_alarm_apply(array('id' => 9002, 'poller_id' => 3), 'cpu', '', null, array()))->toBe('recovered');
	hmib_alarms_dispatch(3);

	expect(preg_grep('/^9002 /', hmib_test_outbox_of($local)))->toBe(array('9002 cpu raised delivered', 2 => '9002 cpu recovered delivered'));
	expect($sent)->toBe(array('hmib:9002:cpu recovered'));
	expect(hmib_test_rows_on($local, "SELECT suppressed, raise_delivered FROM plugin_hmib_alarms WHERE alarm_key = 'hmib:9002:cpu'"))->toEqual(array(array('suppressed' => 0, 'raise_delivered' => 1)));
	expect(preg_grep('/WARNING|ERROR/', $GLOBALS['__test_cacti_log']))->toBe(array());
});

it('keeps the previous copy when a read or write fails', function (string $fn, string $needle, bool $on_local = false) {
	[$main, $local] = hmib_test_state_servers();
	$before = hmib_test_state_of($local);
	$zones  = array(hmib_test_rows_on($main, 'SELECT @@session.time_zone'), hmib_test_rows_on($local, 'SELECT @@session.time_zone'));

	hmib_test_mock_db($fn, fn ($sql, $params, $conn) => str_contains($sql, $needle) && $conn === ($on_local ? $local : $main), false);
	$GLOBALS['__test_db_error'] = 'server has gone away';

	$copied = hmib_sync_state_copy();
	unset($GLOBALS['__test_db_error']);
	hmib_test_reset_db_mocks();

	expect($copied)->toBeFalse();
	expect(hmib_test_state_of($local))->toBe($before);
	expect(array(hmib_test_rows_on($main, 'SELECT @@session.time_zone'), hmib_test_rows_on($local, 'SELECT @@session.time_zone')))->toBe($zones);
	expect($main->inTransaction())->toBeFalse();
	expect($local->inTransaction())->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING')->toContain('server has gone away');
})->with(array(
	'time zone of main'        => array('db_fetch_cell', 'time_zone'),
	'time zone of the remote'  => array('db_fetch_cell', 'time_zone', true),
	'setting the time zone'    => array('db_execute', 'SET time_zone', true),
	'snapshot'                 => array('db_execute', 'START TRANSACTION'),
	'read of hrSystem'         => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSystem'),
	'read of hrSWRun_state'    => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state'),
	'read of collector_status' => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_collector_status'),
	'read of alarms'           => array('db_fetch_assoc_prepared', 'SELECT * FROM plugin_hmib_alarms'),
	'read of alarm_outbox'     => array('db_fetch_assoc_prepared', 'SELECT o.*'),
	'read of the instance id'  => array('db_fetch_assoc_prepared', 'FROM settings'),
	'read of the sync outbox'  => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_sync_outbox', true),
	'delete'                   => array('db_execute_prepared', 'DELETE FROM `plugin_hmib_alarms`', true),
	'insert'                   => array('db_execute_prepared', 'INSERT INTO `plugin_hmib_alarm_outbox`', true),
	'settings'                 => array('db_execute_prepared', 'REPLACE INTO `settings`', true),
	'commit'                   => array('db_execute_prepared', 'COMMIT', true),
));

it('keeps the previous copy of the same alarms when a write fails', function () {
	// Real tables, see hmib_test_local_server().
	$real = array('plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');
	hmib_test_snapshot($real);

	try {
		[, $local] = hmib_test_state_servers(array(), $real);
		$alarms = fn (): array => array_intersect_key(hmib_test_state_of($local), array_flip($real));

		expect(hmib_sync_state_copy())->toBeTrue();
		$before = $alarms();

		hmib_alarm_apply(array('id' => 9002, 'poller_id' => 3), 'cpu', '', null, array());
		hmib_test_mock_db('db_execute_prepared', fn ($sql, $params, $conn) => $sql === 'COMMIT' && $conn === $local, false);

		expect(hmib_sync_state_copy())->toBeFalse();
		expect($alarms())->toBe($before);
		expect($before['plugin_hmib_alarms'])->toHaveCount(2);

		hmib_test_reset_db_mocks();
		expect(hmib_sync_state_copy())->toBeTrue();
		expect(array_column($alarms()['plugin_hmib_alarms'], 'status'))->toBe(array('cleared', 'raised'));
	} finally {
		hmib_test_restore($real);
	}
});

it('refuses to overwrite changes not sent yet', function () {
	[, $local] = hmib_test_state_servers();
	$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES ('alarm', 1)");
	$before = hmib_test_state_of($local);

	expect(hmib_sync_state_copy())->toBeFalse();

	expect(hmib_test_state_of($local))->toBe($before);
	expect(hmib_test_rows_on($local, 'SELECT entity FROM plugin_hmib_sync_outbox'))->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING');
});

it('keeps times across servers in different time zones', function (string $zone) {
	[$main, $local] = hmib_test_state_servers();
	$main->exec("SET time_zone = '$zone'");
	$local->exec("SET time_zone = '-05:00'");
	$main->exec('UPDATE plugin_hmib_alarms SET first_raised = FROM_UNIXTIME(1700000000 + id)');

	expect(hmib_sync_state_copy())->toBeTrue();

	foreach (array(
		'SELECT UNIX_TIMESTAMP(first_raised) AS a, UNIX_TIMESTAMP(last_changed) AS b FROM plugin_hmib_alarms WHERE host_id IN (9002, 9003) ORDER BY id',
		'SELECT UNIX_TIMESTAMP(created) AS a, UNIX_TIMESTAMP(updated) AS b FROM plugin_hmib_alarm_outbox WHERE host_id IN (9002, 9003) ORDER BY id',
		'SELECT UNIX_TIMESTAMP(date) AS a FROM plugin_hmib_hrSystem WHERE host_id IN (9002, 9003) ORDER BY host_id',
		'SELECT UNIX_TIMESTAMP(last_attempt) AS a, UNIX_TIMESTAMP(last_success) AS b FROM plugin_hmib_collector_status WHERE host_id IN (9002, 9003) ORDER BY host_id, collector',
	) as $sql) {
		expect(hmib_test_rows_on($local, $sql))->not->toBe(array())->toBe(hmib_test_rows_on($main, $sql));
	}

	expect($main->query('SELECT @@session.time_zone')->fetchColumn())->toBe($zone);
	expect($local->query('SELECT @@session.time_zone')->fetchColumn())->toBe('-05:00');
})->with(array('main on UTC' => array('+00:00'), 'neither on UTC' => array('+02:00')));

it('gives each session its time zone back, also when the work fails', function () {
	[$main, $local] = hmib_test_state_servers();
	$main->exec("SET time_zone = '+02:00'");
	$local->exec("SET time_zone = '-05:00'");
	$zones = fn (): array => array($main->query('SELECT @@session.time_zone')->fetchColumn(), $local->query('SELECT @@session.time_zone')->fetchColumn());

	expect(hmib_sync_in_utc(array($main, $local), $zones))->toBe(array('+00:00', '+00:00'));
	expect($zones())->toBe(array('+02:00', '-05:00'));

	expect(fn () => hmib_sync_in_utc(array($main, $local), fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class, 'boom');
	expect($zones())->toBe(array('+02:00', '-05:00'));
});

it('copies alarms and their events as of one moment', function () {
	$shared = array('plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');
	hmib_test_snapshot($shared);

	try {
		[$main, $local] = hmib_test_state_servers($shared);
		$other  = hmib_test_open();
		$before = hmib_test_outbox_of($main);

		// Another process changes an alarm between the two reads.
		hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql) use ($other) {
			if (str_contains($sql, 'SELECT o.*')) {
				$other->exec("INSERT INTO plugin_hmib_alarm_outbox (alarm_id, host_id, transition, payload) SELECT id, host_id, 'recovered', '{}' FROM plugin_hmib_alarms");
			}

			return false;
		}, null);

		expect(hmib_sync_state_copy())->toBeTrue();

		expect(hmib_test_outbox_of($main))->toHaveCount(2 * cacti_sizeof($before));
		expect(array_column(hmib_test_rows_on($local, 'SELECT transition FROM plugin_hmib_alarm_outbox'), 'transition'))->toBe(array('raised', 'raised'));
	} finally {
		hmib_test_restore($shared);
	}
});

it('writes its copy in batches of 200, with no statement logged', function () {
	[$main, $local] = hmib_test_state_servers();
	$main->exec('INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids) VALUES ' . implode(', ', array_map(fn ($i) => "(9002, 'p$i', '$i')", range(1, 397))));

	expect(hmib_sync_state_copy())->toBeTrue();

	// 397 and the 2 rows each of the two Devices.
	expect(hmib_test_rows_on($local, 'SELECT name FROM plugin_hmib_hrSWRun_state'))->toHaveCount(401);
	expect(array_map(fn ($call) => cacti_sizeof($call['params']) / 6, array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO `plugin_hmib_hrSWRun_state`')))))->toEqual(array(200, 200, 1));
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => ($call['log'] ?? true) !== false))->toBe(array());
});
