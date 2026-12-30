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
require_once __DIR__ . '/../support/collectors.php';

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	defined('HMIB_TASK_TIMEOUT') || define('HMIB_TASK_TIMEOUT', 1200);

	foreach (array('process_hosts', 'hmib_poller_lock', 'hmib_poller_unlock', 'hmib_launch_workers', 'hmib_wait_workers', 'checkHost', 'hmib_host_lock_renew') as $fn) {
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
	unset($GLOBALS['__test_pdo'], $GLOBALS['__test_hooks'], $GLOBALS['hmib_task_registry_converted'], $GLOBALS['hmib_task_registry_core']);
	$GLOBALS['__test_disabled_plugins'] = array();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();
	hmib_test_reset_db_mocks();
});

/** The rows a query returns on the remote's local server. */
function hmib_test_local_rows(string $sql): array {
	return $GLOBALS['local_db_cnn_id']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** Makes the local alarm outbox one from before the event ids, and so before the addresses. */
function hmib_test_drop_event_ids(): void {
	$GLOBALS['local_db_cnn_id']->exec('ALTER TABLE plugin_hmib_alarm_outbox DROP INDEX event_id, DROP COLUMN event_id, DROP COLUMN email');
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
	expect(hmib_test_local_rows('SELECT id FROM plugin_hmib_hrSystemTypes'))->toHaveCount(28 + cacti_sizeof(hmib_os_types()));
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

it('stores a value out of range as core does, though the main server is strict', function () {
	$main = hmib_test_local_server(array('plugin_hmib_hrStorage'));
	$main->exec("SET SESSION sql_mode = 'TRADITIONAL,ONLY_FULL_GROUP_BY,NO_AUTO_VALUE_ON_ZERO,PIPES_AS_CONCAT'");

	hmib_test_remote_servers('online', 3, $GLOBALS['local_db_cnn_id'], $main);
	expect(hmib_remote_use_main_db())->toBeTrue();

	// A negative size, as an agent reports one over 2 TB.
	$store = fn () => db_execute_prepared('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, size) VALUES (9002, 1, ?), (9002, 2, ?)', array(-5, 7));
	expect($store)->toThrow(PDOException::class, 'Out of range');

	hmib_remote_sql_mode();

	expect($store())->toBeTrue();
	expect($main->query('SELECT size FROM plugin_hmib_hrStorage ORDER BY `index`')->fetchAll(PDO::FETCH_COLUMN))->toEqual(array(0, 7));

	// The server's other modes stay.
	$modes = explode(',', $main->query('SELECT @@sql_mode')->fetchColumn());
	expect(array_intersect($modes, array('STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY', 'NO_AUTO_VALUE_ON_ZERO')))->toBe(array());
	expect($modes)->toContain('PIPES_AS_CONCAT', 'NO_ENGINE_SUBSTITUTION');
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

it('logs what it could not do to a maint table, and marks no copy as sent', function (bool $old, Closure $fail, string $error, string $sent) {
	$remote = hmib_test_sync_servers();

	if ($old) {
		hmib_test_old_maint_tables($remote);
	}

	$fail($remote);

	hmib_test_replicate($remote);

	expect($GLOBALS['__test_cacti_log'])->toBe(array('ERROR: Unable to send the Host MIB configuration to Data Collector 3: ' . $error));
	expect($GLOBALS['__test_config']['hmib_remote_sent_3'] ?? '')->toBe($sent);
})->with(array(
	'read its columns' => array(true, fn (PDO $remote) => hmib_test_mock_db('db_fetch_assoc', fn ($sql, $params, $conn) => $conn === $remote && str_starts_with($sql, 'SHOW COLUMNS'), false), 'unable to read the columns of plugin_maint_hosts', 'old'),
	'drop it'          => array(true, fn () => hmib_test_mock_db('db_execute', 'DROP TABLE `plugin_maint_', false), 'unable to drop plugin_maint_hosts', ''),
	'create it'        => array(false, fn () => hmib_test_mock_db('db_execute', fn ($sql) => preg_match('/^CREATE (TEMPORARY )?TABLE `plugin_maint_/', $sql) === 1, false), 'unable to create plugin_maint_hosts', ''),
));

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

const HMIB_STATE_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_hrFS', 'plugin_hmib_collector_status', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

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
	$tables = array_merge(HMIB_STATE_TEST_TABLES, array('settings', 'plugin_hmib_hrSWRun', 'plugin_hmib_hrSWRun_events'));
	$main   = hmib_test_local_server(array_diff(array_merge($tables, array('host', 'plugin_hmib_processes', 'processes')), $real_main));
	$local  = hmib_test_local_server(array_diff(array_merge($tables, array('plugin_hmib_sync_outbox', 'plugin_hmib_processes')), $real_local));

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
	// A writable mount: cut off, the remote compares the next read with it.
	$server->exec("INSERT INTO plugin_hmib_hrFS (host_id, `index`, mountPoint, access, storageIndex) VALUES ($host_id, 1, '/data', 1, 31)");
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
	$main->exec("UPDATE host SET disabled = 'on'");
	$GLOBALS['config']['library_path']       = hmib_test_lib_stub();
	$GLOBALS['hmib_task_registry_converted'] ??= false;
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

/**
 * The servers of hmib_test_state_servers(), with every alarm of main sent and
 * the remote holding its copy of them.
 *
 * @param string[] $real_local Tables the local server has in the test database itself.
 * @param string[] $real_main  Tables main has there.
 *
 * @return PDO[] The main and the local server.
 */
function hmib_test_upload_servers(array $real_local = array(), array $real_main = array()): array {
	[$main, $local] = hmib_test_state_servers($real_main, $real_local);

	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'delivered'");
	$main->exec('UPDATE plugin_hmib_alarms SET raise_delivered = 1');
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';

	expect(hmib_sync_state_copy())->toBeTrue();
	$GLOBALS['__test_db_calls'] = array();

	return array($main, $local);
}

/** Runs $work as a run that is cut off from the main server, then reconnects. */
function hmib_test_cut_off(callable $work): mixed {
	hmib_remote_go_local();

	try {
		return $work();
	} finally {
		$GLOBALS['hmib_cut_off'] = false;
		hmib_remote_use_main_db();
	}
}

/** Runs $work as the main poller, with remote collection on or off. */
function hmib_test_as_main(callable $work, string $remote_collection = 'on'): mixed {
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['__test_config']['hmib_remote_collection'] = $remote_collection;

	try {
		return $work();
	} finally {
		$GLOBALS['config']['poller_id'] = 3;
		$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	}
}

/** Applies one sample to an alarm of Device 9002, which remote 3 collects. */
function hmib_test_sample(string $kind, ?string $want, array $detail = array()): ?string {
	return hmib_alarm_apply(array('id' => 9002, 'poller_id' => 3), $kind, '', $want, $detail);
}

/** Sends a poller's pending alarms and returns what its Alarm Manager got, as "key transition". */
function hmib_test_deliver(int $poller_id = 3, bool $in_maint = false): array {
	$sent = array();

	hmib_alarms_dispatch($poller_id, function (array $event) use (&$sent) {
		$sent[] = $event['alarm_key'] . ' ' . $event['transition'];

		return array('status' => 'accepted');
	}, fn () => $in_maint);

	return $sent;
}

/** What the remote noted to send, as "entity id", oldest first. */
function hmib_test_notes(PDO $local): array {
	return array_column(hmib_test_rows_on($local, "SELECT CONCAT(entity, ' ', entity_id) AS note FROM plugin_hmib_sync_outbox ORDER BY id"), 'note');
}

/** Everything the upload may change on main. */
function hmib_test_main_state(PDO $main): array {
	return hmib_test_state_of($main) + array('events' => hmib_test_rows_on($main, 'SELECT * FROM plugin_hmib_hrSWRun_events ORDER BY id'));
}

/** Replaces the running processes of Device 9002, given as name => process id. */
function hmib_test_running(PDO $server, array $processes): void {
	$server->exec('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9002');

	foreach ($processes as $name => $pid) {
		$server->exec("INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name) VALUES (9002, $pid, '$name')");
	}
}

/** Gives the remote $count process events of Device 9002, noted to send, a second apart. */
function hmib_test_noted_events(PDO $local, int $count): void {
	foreach (range(1, $count) as $i) {
		$local->exec("INSERT INTO plugin_hmib_hrSWRun_events (host_id, name, event, time) VALUES (9002, 'p$i', 'stop', FROM_UNIXTIME(1700000000 + $i))");
		$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES ('event', LAST_INSERT_ID())");
	}
}

it('notes nothing while connected', function () {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($main, array('sshd' => 70, 'cron' => 9));

	expect(hmib_sync_note('alarm', 7))->toBeTrue();
	expect(hmib_test_sample('memory', 'critical'))->toBe('raised');
	expect(hmib_test_deliver())->toBe(array('hmib:9002:memory raised'));
	expect(array_column(hmib_track_process_events(9002), 'event'))->toBe(array('restart'));

	expect(preg_grep('/sync_outbox/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect(hmib_test_notes($local))->toBe(array());
});

it('notes each change of a cut-off run once', function () {
	[, $local] = hmib_test_upload_servers();
	hmib_test_running($local, array('sshd' => 70, 'cron' => 9));

	hmib_test_cut_off(function () use ($local) {
		// Counts towards a raise, raises and changes only its value.
		hmib_alarm_apply(array('id' => 9002, 'poller_id' => 3), 'memory', '', 'critical', array(), 2);
		expect(hmib_test_notes($local))->toBe(array('alarm 4'));
		hmib_test_sample('memory', 'critical');
		hmib_test_sample('memory', 'critical');
		expect(hmib_test_notes($local))->toBe(array('alarm 4', 'delivery 4'));

		hmib_track_process_events(9002);
		expect(hmib_test_notes($local))->toBe(array('alarm 4', 'delivery 4', 'event 1', 'baseline 9002'));
	});

	// The process state is written once too, not copied as on a connected run.
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['conn'] === $local && str_starts_with($call['sql'], 'DELETE FROM plugin_hmib_hrSWRun_state')))->toHaveCount(1);
});

it('undoes an alarm whose change cannot be noted', function (string $entity) {
	[, $local] = hmib_test_upload_servers();
	$before = hmib_test_state_of($local);

	hmib_test_mock_db('db_execute_prepared', fn ($sql, $params) => str_contains($sql, 'plugin_hmib_sync_outbox') && $params[0] === $entity, false);
	$GLOBALS['__test_db_error'] = 'lock wait';

	expect(hmib_test_cut_off(fn () => hmib_test_sample('memory', 'critical')))->toBeNull();
	expect(hmib_test_cut_off(fn () => hmib_test_sample('cpu', null)))->toBeNull();
	unset($GLOBALS['__test_db_error']);

	expect(hmib_test_state_of($local))->toBe($before);
	expect(hmib_test_notes($local))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array('ERROR: Unable to store alarm hmib:9002:memory: lock wait', 'ERROR: Unable to store alarm hmib:9002:cpu: lock wait'));
})->with(array('alarm', 'delivery'));

it('stores the process changes of a cut-off run whole or not at all', function (string $needle, ?string $entity = null) {
	// A real table, as the rollback restores rows that were deleted and inserted again.
	$real = array('plugin_hmib_hrSWRun_state');
	hmib_test_snapshot($real);

	try {
		[, $local] = hmib_test_upload_servers($real);
		$state  = fn (): array => hmib_test_rows_on($local, 'SELECT * FROM plugin_hmib_hrSWRun_state WHERE host_id = 9002 ORDER BY name');
		$before = $state();
		hmib_test_running($local, array('sshd' => 70, 'cron' => 9));

		$failing = fn ($sql, $params) => str_starts_with($sql, $needle) && ($entity === null || $params[0] === $entity);
		hmib_test_mock_db('db_execute', $failing, false);
		hmib_test_mock_db('db_execute_prepared', $failing, false);
		$GLOBALS['__test_db_error'] = 'lock wait';

		expect(hmib_test_cut_off(fn () => hmib_track_process_events(9002)))->toBe(array());
		unset($GLOBALS['__test_db_error']);
		hmib_test_reset_db_mocks();

		expect(hmib_test_rows_on($local, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toBe(array());
		expect(hmib_test_notes($local))->toBe(array());
		expect($before)->toHaveCount(2)->toBe($state());
		expect($local->inTransaction())->toBeFalse();
		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING')->toContain('Device[9002]')->toContain('lock wait');

		// All but START TRANSACTION, and nothing goes on after the failure.
		$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => ($call['conn'] ?? null) === $local));
		$start = array_search('START TRANSACTION', array_column($calls, 'sql'), true);
		expect(array_filter(array_slice($calls, $start + 1), fn ($call) => ($call['log'] ?? true) !== false))->toBe(array());
		expect(str_starts_with($calls[count($calls) - 2]['sql'], $needle))->toBeTrue();
		expect(end($calls)['sql'])->toBe('ROLLBACK');

		// The next collection finds the change again.
		expect(array_column(hmib_test_cut_off(fn () => hmib_track_process_events(9002)), 'event'))->toBe(array('restart'));
		expect(hmib_test_cut_off(fn () => hmib_track_process_events(9002)))->toBe(array());
		expect(hmib_test_rows_on($local, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toHaveCount(1);
		expect(hmib_test_notes($local))->toHaveCount(2);
		expect($state())->not->toBe($before);
	} finally {
		hmib_test_restore($real);
	}
})->with(array(
	'event'         => array('INSERT INTO plugin_hmib_hrSWRun_events'),
	'event note'    => array('INSERT IGNORE INTO plugin_hmib_sync_outbox', 'event'),
	'old state'     => array('DELETE FROM plugin_hmib_hrSWRun_state'),
	'new state'     => array('INSERT INTO plugin_hmib_hrSWRun_state'),
	'baseline note' => array('INSERT IGNORE INTO plugin_hmib_sync_outbox', 'baseline'),
	'commit'        => array('COMMIT'),
));

it('records process changes without a transaction while connected', function () {
	[$main] = hmib_test_upload_servers();
	hmib_test_running($main, array('sshd' => 70, 'cron' => 9));
	hmib_test_mock_db('db_execute_prepared', 'DELETE FROM plugin_hmib_hrSWRun_state', false);
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_hrSWRun_state', true);

	// As before, a failed statement stops neither the others nor the events.
	expect(array_column(hmib_track_process_events(9002), 'event'))->toBe(array('restart'));
	expect(array_map(fn ($call) => array(substr($call['sql'], 0, 24), $call['log'] ?? true), $GLOBALS['__test_db_calls']))->toBe(array(
		array('INSERT INTO plugin_hmib_', true),
		array('DELETE FROM plugin_hmib_', true),
		array('INSERT INTO plugin_hmib_', true),
	));
});

it('logs a change of the dispatcher that cannot be noted', function () {
	[, $local] = hmib_test_upload_servers();
	hmib_test_sample('memory', 'critical');
	expect(hmib_sync_state_copy())->toBeTrue();
	hmib_test_mock_db('db_execute_prepared', fn ($sql, $params) => str_contains($sql, 'plugin_hmib_sync_outbox') && $params[0] === 'delivery', false);
	$GLOBALS['__test_db_error'] = 'lock wait';

	expect(hmib_test_cut_off(fn () => hmib_test_deliver()))->toHaveCount(1);
	unset($GLOBALS['__test_db_error']);

	expect(array_values(preg_grep('/^WARNING/', $GLOBALS['__test_cacti_log'])))->toBe(array('WARNING: Change of delivery 5 not noted for the main server: lock wait'));
	expect(hmib_test_notes($local))->toBe(array('alarm 5'));
});

it('sends an alarm raised while cut off, and its recovery once', function () {
	[$main, $local] = hmib_test_upload_servers();
	// Main has given the next alarm id to another Device's alarm.
	$other = "SELECT * FROM plugin_hmib_alarms WHERE id = 4 AND alarm_key = 'hmib:9004:cpu'";
	$before = hmib_test_rows_on($main, $other);

	$sent = hmib_test_cut_off(function () {
		expect(hmib_test_sample('memory', 'critical', array('summary' => 'high', 'value' => 97.5)))->toBe('raised');

		return hmib_test_deliver();
	});

	expect(array_column(hmib_test_rows_on($local, "SELECT id FROM plugin_hmib_alarms WHERE kind = 'memory'"), 'id'))->toEqual(array(4));
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_notes($local))->toBe(array());
	expect($before)->toHaveCount(1)->toBe(hmib_test_rows_on($main, $other));

	$alarm = "SELECT status, severity, episode, sequence, streak, value, summary, raise_delivered, UNIX_TIMESTAMP(first_raised) AS raised FROM plugin_hmib_alarms WHERE kind = 'memory'";
	expect(hmib_test_rows_on($main, $alarm))->toHaveCount(1)->toBe(hmib_test_rows_on($local, $alarm));

	expect(hmib_sync_state_copy())->toBeTrue();
	expect(hmib_test_sample('memory', null))->toBe('recovered');
	array_push($sent, ...hmib_test_deliver());

	expect($sent)->toBe(array('hmib:9002:memory raised', 'hmib:9002:memory recovered'));
	expect(hmib_test_rows_on($main, "SELECT status, sequence FROM plugin_hmib_alarms WHERE kind = 'memory'"))->toEqual(array(array('status' => 'cleared', 'sequence' => 2)));
	expect(hmib_test_rows_on($main, "SELECT o.transition, o.state, o.poller_id FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id WHERE a.kind = 'memory' ORDER BY o.id"))->toEqual(array(
		array('transition' => 'raised', 'state' => 'delivered', 'poller_id' => 3),
		array('transition' => 'recovered', 'state' => 'delivered', 'poller_id' => 3),
	));
	expect($GLOBALS['__test_cacti_log'])->each->not->toMatch('/WARNING|ERROR/');
});

it('recovers while cut off an alarm raised while connected', function () {
	[$main, $local] = hmib_test_upload_servers();

	hmib_test_sample('memory', 'critical');
	$sent = hmib_test_deliver();
	expect(hmib_sync_state_copy())->toBeTrue();

	array_push($sent, ...hmib_test_cut_off(function () {
		expect(hmib_test_sample('memory', null))->toBe('recovered');

		return hmib_test_deliver();
	}));

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_sync_state_copy())->toBeTrue();
	array_push($sent, ...hmib_test_deliver());

	expect($sent)->toBe(array('hmib:9002:memory raised', 'hmib:9002:memory recovered'));
	expect(hmib_test_rows_on($main, "SELECT status, sequence FROM plugin_hmib_alarms WHERE kind = 'memory'"))->toEqual(array(array('status' => 'cleared', 'sequence' => 2)));
	expect(preg_grep('/memory/', hmib_test_outbox_of($main)))->toBe(array(4 => '9002 memory raised delivered', 5 => '9002 memory recovered delivered'));
});

it('sends what the dispatcher changes while cut off', function () {
	[$main, $local] = hmib_test_upload_servers();
	$status = "SELECT status, suppressed, raise_delivered FROM plugin_hmib_alarms WHERE kind = 'memory'";

	hmib_test_sample('memory', 'critical');
	expect(hmib_sync_state_copy())->toBeTrue();

	// Suppressed by maintenance.
	expect(hmib_test_cut_off(fn () => hmib_test_deliver(3, true)))->toBe(array());
	expect(hmib_test_notes($local))->toHaveCount(2);
	expect(hmib_sync_send())->toBeTrue();
	expect(preg_grep('/memory/', hmib_test_outbox_of($main)))->toBe(array(4 => '9002 memory raised suppressed'));
	expect(hmib_test_rows_on($main, $status))->toEqual(array(array('status' => 'raised', 'suppressed' => 1, 'raise_delivered' => 0)));

	// Maintenance ended: armed again.
	expect(hmib_test_cut_off(fn () => hmib_test_deliver()))->toBe(array());
	expect(hmib_test_notes($local))->toHaveCount(1);
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, $status))->toEqual(array(array('status' => 'cleared', 'suppressed' => 1, 'raise_delivered' => 0)));
});

it('keeps the order of an alarm\'s events on main', function () {
	[$main] = hmib_test_upload_servers();

	hmib_test_cut_off(function () {
		foreach (array('major', 'critical', null, 'major') as $want) {
			expect(hmib_test_sample('memory', $want))->not->toBeNull();
		}
	});

	expect(hmib_sync_send())->toBeTrue();

	$rows = hmib_test_rows_on($main, "SELECT payload FROM plugin_hmib_alarm_outbox WHERE state = 'pending' ORDER BY id");
	expect(array_map(fn ($row) => json_decode($row['payload'], true)['sequence'], $rows))->toBe(array(1, 2, 3, 4));
	expect(hmib_test_deliver())->toBe(array('hmib:9002:memory raised', 'hmib:9002:memory updated', 'hmib:9002:memory recovered', 'hmib:9002:memory raised'));
});

/** Gives Device 9002 six processes that were up on each server and now run with other process ids. */
function hmib_test_rebooted(PDO ...$servers): void {
	$running = fn (int $pid): array => array('a' => $pid, 'b' => $pid + 1, 'c' => $pid + 2, 'd' => $pid + 3, 'e' => $pid + 4, 'f' => $pid + 5);

	foreach ($servers as $server) {
		$server->exec('DELETE FROM plugin_hmib_hrSWRun_state WHERE host_id = 9002');

		foreach ($running(10) as $name => $pid) {
			$server->exec("INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids, up, since) VALUES (9002, '$name', '$pid', 1, 1700000000)");
		}

		hmib_test_running($server, $running(20));
	}
}

it('does not record or alert the outage twice', function () {
	[$main, $local] = hmib_test_upload_servers();
	$others  = 'SELECT * FROM plugin_hmib_hrSWRun_state WHERE host_id != 9002 ORDER BY host_id, name';
	$before  = hmib_test_rows_on($main, $others);
	$now     = time();
	hmib_test_rebooted($main, $local);

	expect(array_column(hmib_test_cut_off(fn () => hmib_track_process_events(9002, $now)), 'event'))->toBe(array('reboot'));
	expect(hmib_sync_send())->toBeTrue();

	expect(hmib_track_process_events(9002, $now + 60))->toBe(array());
	expect(hmib_test_rows_on($main, 'SELECT host_id, name, event, instances_before, instances_after, up_seconds FROM plugin_hmib_hrSWRun_events'))->toEqual(array(
		array('host_id' => 9002, 'name' => '', 'event' => 'reboot', 'instances_before' => 6, 'instances_after' => 0, 'up_seconds' => null),
	));
	expect(hmib_test_rows_on($main, $others))->toBe($before);

	// The remote keeps no event it has sent.
	expect(hmib_test_rows_on($local, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toBe(array());
	expect(hmib_test_notes($local))->toBe(array());
});

/** The process events of a server, as "event name", oldest first. */
function hmib_test_events_of(PDO $server): array {
	return array_column(hmib_test_rows_on($server, "SELECT CONCAT(event, ' ', name) AS line FROM plugin_hmib_hrSWRun_events ORDER BY id"), 'line');
}

it('does not record a stop twice when the link drops before the run ends', function () {
	[$main, $local] = hmib_test_upload_servers();
	$now = time();

	foreach (array($main, $local) as $server) {
		hmib_test_running($server, array('cron' => 9));
	}

	// No copy at the end of this run.
	expect(array_column(hmib_track_process_events(9002, $now - 60), 'event'))->toBe(array('stop'));

	$again = hmib_test_cut_off(fn () => hmib_track_process_events(9002, $now));
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_events_of($main))->toBe(array('stop sshd'));
	expect($again)->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('stores the process state of a connected run in its local database at once', function () {
	[$main, $local] = hmib_test_upload_servers();
	$state  = 'SELECT * FROM plugin_hmib_hrSWRun_state WHERE host_id IN (9002, 9003) ORDER BY host_id, name';
	$before = array_diff_key(hmib_test_state_of($local), array('plugin_hmib_hrSWRun_state' => 0));
	hmib_test_running($main, array('cron' => 9));
	hmib_track_process_events(9002);

	// The one of that Device, and nothing else.
	expect(hmib_test_rows_on($local, $state))->toHaveCount(3)->toBe(hmib_test_rows_on($main, $state));
	expect(array_diff_key(hmib_test_state_of($local), array('plugin_hmib_hrSWRun_state' => 0)))->toBe($before);
	expect(hmib_test_notes($local))->toBe(array());
});

it('records a stop of the outage once when the link dropped before the run ended', function () {
	[$main, $local] = hmib_test_upload_servers();
	$now = time();
	hmib_test_running($main, array('cron' => 9));
	hmib_track_process_events(9002, $now - 120);

	// cron is up since the run that was cut short.
	hmib_test_running($local, array('other' => 5));
	hmib_test_cut_off(function () use ($now) {
		hmib_track_process_events(9002, $now - 60);
		hmib_track_process_events(9002, $now);
	});

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_events_of($main))->toBe(array('stop sshd', 'stop cron', 'start other'));
	expect(hmib_test_events_of($local))->toBe(array());
});

it('alerts a reboot while cut off when the link dropped before the run ended', function (bool $stored) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_rebooted($main, $local);
	$now   = time();
	$ids   = fn (PDO $server): array => array_column(hmib_test_rows_on($server, "SELECT o.event_id FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id WHERE a.kind = 'device_reboot'"), 'event_id');
	$alarm = fn () => hmib_alarm_occurrence(array('id' => 9002, 'poller_id' => 3), 'device_reboot', 'warning', array());

	expect(array_column(hmib_track_process_events(9002, $now - 60), 'event'))->toBe(array('reboot'));

	if ($stored) {
		$alarm();
	}

	$on_main = $ids($main);
	expect($on_main)->toHaveCount($stored ? 1 : 0);

	hmib_test_cut_off(function () use ($now, $alarm) {
		expect(array_column(hmib_track_process_events(9002, $now), 'event'))->toBe(array('reboot'));
		$alarm();
		expect(hmib_test_deliver())->toBe(array('hmib:9002:device_reboot occurrence'));
	});

	$sent = $ids($local);
	expect($sent)->toHaveCount(1);
	expect($stored ? $on_main : $sent)->toBe($sent);

	// Main has it once, as delivered.
	expect(hmib_sync_send())->toBeTrue();
	expect($ids($main))->toBe($sent);
	expect(hmib_test_rows_on($main, "SELECT id FROM plugin_hmib_alarms WHERE kind = 'device_reboot'"))->toHaveCount(1);
	expect(hmib_test_deliver())->toBe(array());
})->with(array('after its alarm was stored' => true, 'before its alarm was stored' => false));

it('leaves the local process state alone when main refuses a write', function (string $refused) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($main, array('cron' => 9));
	$before = hmib_test_state_of($local);

	hmib_test_mock_db('db_execute_prepared', fn ($sql, $params, $conn) => $conn === $main && str_contains($sql, 'plugin_hmib_hrSWRun_'), fn ($sql) => !str_starts_with($sql, $refused));

	expect(array_column(hmib_track_process_events(9002), 'event'))->toBe(array('stop'));
	expect(hmib_test_state_of($local))->toBe($before);
	expect(array_column($GLOBALS['__test_db_calls'], 'conn'))->toBe(array($main, $main, $main));
})->with(array(
	'event'     => array('INSERT INTO plugin_hmib_hrSWRun_events'),
	'old state' => array('DELETE FROM plugin_hmib_hrSWRun_state'),
	'new state' => array('INSERT INTO plugin_hmib_hrSWRun_state'),
));

it('goes on when the local process state cannot be written', function (string $needle) {
	// A real table, see hmib_test_local_server().
	$real = array('plugin_hmib_hrSWRun_state');
	hmib_test_snapshot($real);

	try {
		[$main, $local] = hmib_test_upload_servers($real);
		$state  = 'SELECT * FROM plugin_hmib_hrSWRun_state ORDER BY host_id, name';
		$before = hmib_test_rows_on($local, $state);
		hmib_test_running($main, array('cron' => 9));

		hmib_test_mock_db('db_execute_prepared', fn ($sql, $params, $conn) => $conn === $local && str_starts_with($sql, $needle), false);
		$GLOBALS['__test_db_error'] = 'lock wait';

		expect(array_column(hmib_track_process_events(9002), 'event'))->toBe(array('stop'));
		unset($GLOBALS['__test_db_error']);

		expect(hmib_test_events_of($main))->toBe(array('stop sshd'));
		expect(hmib_test_rows_on($main, 'SELECT name FROM plugin_hmib_hrSWRun_state WHERE host_id = 9002'))->toBe(array(array('name' => 'cron')));
		expect($before)->toHaveCount(4)->toBe(hmib_test_rows_on($local, $state));
		expect($local->inTransaction())->toBeFalse();
		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING')->toContain('Device[9002]')->toContain('lock wait');

		// Core neither logs nor retries, and nothing but the rollback follows the failure.
		$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['conn'] === $local));
		expect(array_filter($calls, fn ($call) => ($call['log'] ?? true) !== false))->toBe(array());
		expect(preg_grep('/^' . $needle . '/', array_column($calls, 'sql')))->toHaveCount(1);
		expect($calls[count($calls) - 2]['sql'])->toStartWith($needle);
		expect(end($calls)['sql'])->toBe('ROLLBACK');
	} finally {
		hmib_test_restore($real);
	}
})->with(array('START TRANSACTION', 'DELETE FROM', 'INSERT INTO', 'COMMIT'));

it('writes the process state to main alone', function (Closure $track) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($main, array('cron' => 9));
	$before = hmib_test_state_of($local);

	expect(array_column($track($local), 'event'))->toBe(array('stop'));
	expect(hmib_test_state_of($local))->toBe($before);
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['conn'] === $local))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
})->with(array(
	'on main'              => array(fn () => hmib_test_as_main(fn () => hmib_track_process_events(9002))),
	'setting off'          => array(function () {
		$GLOBALS['__test_config']['hmib_remote_collection'] = '';

		return hmib_track_process_events(9002);
	}),
	'without local tables' => array(function (PDO $local) {
		hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn, $log) => $conn === $local && !$log && str_starts_with($sql, 'SHOW TABLES'), '');

		return hmib_track_process_events(9002);
	}),
));

it('tells process names apart that the database takes for one', function (string $first, string $second, array $stored, bool $cut_off) {
	[$main, $local] = hmib_test_upload_servers();
	$server = $cut_off ? $local : $main;
	$state  = fn (PDO $server): array => array_column(hmib_test_rows_on($server, 'SELECT name, pids FROM plugin_hmib_hrSWRun_state WHERE host_id = 9002 ORDER BY name'), 'pids', 'name');
	$events = 'SELECT host_id, name, event, instances_before, instances_after, up_seconds, time FROM plugin_hmib_hrSWRun_events ORDER BY id';

	foreach (array($main, $local) as $each) {
		// As core sets it, so that an event's name cut within a character is stored.
		$each->exec("SET SESSION sql_mode = ''");
		$each->exec('DELETE FROM plugin_hmib_hrSWRun_state WHERE host_id = 9002');
	}

	$collect = function (array $running) use ($server, $cut_off): array {
		hmib_test_running($server, $running);
		$track = fn (): array => hmib_track_process_events(9002);

		return array_map(fn ($event) => $event['event'] . ' ' . $event['name'], $cut_off ? hmib_test_cut_off($track) : $track());
	};

	// Known, then up; then both restart while another process stops.
	expect($collect(array($first => 10, $second => 20, 'other' => 30)))->toBe(array());
	expect($collect(array($first => 10, $second => 20, 'other' => 30)))->toBe(array());
	expect($state($server))->toEqualCanonicalizing((count($stored) === 1 ? array('10,20') : array('10', '20')) + array(2 => '30'));

	$found = $collect(array($first => 11, $second => 21));
	expect($found)->toEqualCanonicalizing(array('stop other', ...array_map(fn ($name) => 'restart ' . $name, $stored)));
	expect($state($server))->toEqual(array_combine($stored, count($stored) === 1 ? array('11,21') : array('11', '21')));

	// Up with what a cut-off run noted, or down with the copy of a connected one.
	expect($cut_off ? hmib_sync_send() : hmib_sync_state_copy())->toBeTrue();
	expect($state($cut_off ? $main : $local))->toBe($state($server));
	expect(hmib_test_rows_on($main, $events))->toHaveCount(count($found));

	// The next collection finds nothing new.
	hmib_test_running($main, array($first => 11, $second => 21));
	expect(hmib_track_process_events(9002))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
})->with(array(
	'case'            => array('Agent', 'agent', array('Agent', 'agent')),
	'trailing space'  => array('agent', 'agent ', array('agent', 'agent ')),
	'accent'          => array('café', 'cafe', array('café', 'cafe')),
	// Byte 64 is the first half of a character.
	'the same 64 bytes' => array('x' . str_repeat('é', 32) . 'A', 'x' . str_repeat('é', 32) . 'B', array(substr('x' . str_repeat('é', 32), 0, 64))),
))->with(array('connected' => false, 'cut off' => true));

it('converts a remote\'s own time column and, on every run, main\'s', function () {
	[$main, $local] = hmib_test_state_servers();
	$null = fn (PDO $server): string => hmib_test_rows_on($server, "SHOW COLUMNS FROM plugin_hmib_hrSystem WHERE Field = 'date'")[0]['Null'];

	foreach (array($main, $local) as $server) {
		$server->exec('ALTER TABLE plugin_hmib_hrSystem MODIFY `date` timestamp NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP');
	}

	// A remote's own tables, on every run while it collects.
	hmib_remote_tables();
	expect($null($local))->toBe('YES');
	expect($null($main))->toBe('NO');

	// Main's, on every run of any poller, whatever version is installed.
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_connected_run($main);
	expect($null($main))->toBe('YES');
});

it('converts a process state table with the names as text, and keeps its rows', function () {
	[$main, $local] = hmib_test_state_servers();
	$type = fn (PDO $server): string => hmib_test_rows_on($server, "SHOW COLUMNS FROM plugin_hmib_hrSWRun_state WHERE Field = 'name'")[0]['Type'];
	$rows = fn (PDO $server): array => hmib_test_rows_on($server, 'SELECT * FROM plugin_hmib_hrSWRun_state ORDER BY host_id, name');

	foreach (array($main, $local) as $server) {
		$server->exec('ALTER TABLE plugin_hmib_hrSWRun_state MODIFY name varchar(64) NOT NULL');
		$server->exec("INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids) VALUES (9005, 'café', '1')");
	}

	$before = array($rows($main), $rows($local));

	// A remote's own tables, on every run while it collects.
	hmib_remote_tables();
	expect($type($local))->toBe('varbinary(64)');
	expect($type($main))->toBe('varchar(64)');

	// Main's, on every run of any poller, whatever version is installed.
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_connected_run($main);
	expect($type($main))->toBe('varbinary(64)');

	expect(array($rows($main), $rows($local)))->toBe($before);

	// Once only.
	$GLOBALS['__test_db_calls'] = array();
	hmib_process_events_setup();
	expect(preg_grep('/^ALTER/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('adds the CPU columns of the running processes to a remote\'s own table and, on every run, to main\'s', function () {
	[$main, $local] = hmib_test_state_servers();
	$columns = fn (PDO $server): array => array_column(hmib_test_rows_on($server, "SHOW COLUMNS FROM plugin_hmib_hrSWRun WHERE Field IN ('cpu_percent', 'perf_time')"), 'Field');

	// Tables from before the columns, which a version kept the same never upgrades.
	foreach (array($main, $local) as $server) {
		$server->exec('ALTER TABLE plugin_hmib_hrSWRun DROP COLUMN cpu_percent, DROP COLUMN perf_time');
	}

	hmib_remote_tables();
	expect($columns($local))->toBe(array('cpu_percent', 'perf_time'));
	expect($columns($main))->toBe(array());

	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_connected_run($main);
	expect($columns($main))->toBe(array('cpu_percent', 'perf_time'));
});

it('adds the RAM size column to a remote\'s own table and, on every run, to main\'s', function () {
	[$main, $local] = hmib_test_state_servers();
	$has = fn (PDO $server): bool => cacti_sizeof(hmib_test_rows_on($server, "SHOW COLUMNS FROM plugin_hmib_hrSystem WHERE Field = 'hrMemorySize'")) > 0;

	foreach (array($main, $local) as $server) {
		$server->exec('ALTER TABLE plugin_hmib_hrSystem DROP COLUMN hrMemorySize');
	}

	// A remote's own tables, on every run while it collects.
	hmib_remote_tables();
	expect($has($local))->toBeTrue();
	expect($has($main))->toBeFalse();

	// Main's, on every run of any poller, whatever version is installed.
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_connected_run($main);
	expect($has($main))->toBeTrue();
});

it('sends the rest after a failure part way', function () {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_noted_events($local, 250);

	$batches = 0;
	$insert  = function ($sql, $params, $conn) use (&$batches, $main) {
		return $conn === $main && str_contains($sql, 'INTO `plugin_hmib_hrSWRun_events`') && ++$batches === 2;
	};
	hmib_test_mock_db('db_execute_prepared', $insert, false);

	expect(hmib_sync_send())->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING');
	expect(hmib_test_notes($local))->toHaveCount(50);
	expect(hmib_test_rows_on($local, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toHaveCount(50);
	expect(hmib_test_rows_on($main, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toHaveCount(200);

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_notes($local))->toBe(array());
	expect(array_column(hmib_test_rows_on($main, 'SELECT name FROM plugin_hmib_hrSWRun_events ORDER BY id'), 'name'))->toBe(array_map(fn ($i) => "p$i", range(1, 250)));

	// One statement for the events of a batch: 200, 50 refused, 50.
	expect($batches)->toBe(3);
});

it('does not duplicate a batch whose acknowledgement was lost', function (string $fn, string $lost) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($local, array('sshd' => 70, 'cron' => 9));

	hmib_test_cut_off(function () {
		hmib_test_sample('memory', 'critical');
		hmib_test_deliver();
		hmib_test_sample('memory', 'major');
		hmib_track_process_events(9002);
	});

	$notes = hmib_test_notes($local);
	expect($notes)->toHaveCount(5);

	hmib_test_mock_db($fn, fn ($sql, $params, $conn) => $conn === $local && str_starts_with($sql, $lost), false);
	expect(hmib_sync_send())->toBeFalse();
	hmib_test_reset_db_mocks();

	expect(preg_grep('/^WARNING/', $GLOBALS['__test_cacti_log']))->toHaveCount(1);
	expect(hmib_test_notes($local))->toBe($notes);
	expect($main->inTransaction())->toBeFalse();
	expect($local->inTransaction())->toBeFalse();

	// Main has the batch all the same.
	$sent = hmib_test_main_state($main);
	expect($sent['events'])->toHaveCount(1);
	expect(preg_grep('/memory/', hmib_test_outbox_of($main)))->toBe(array(4 => '9002 memory raised delivered', 5 => '9002 memory updated pending'));

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_main_state($main))->toBe($sent);
	expect(hmib_test_notes($local))->toBe(array());
})->with(array(
	'delete of the notes'  => array('db_execute_prepared', 'DELETE FROM plugin_hmib_sync_outbox'),
	'delete of the events' => array('db_execute_prepared', 'DELETE FROM plugin_hmib_hrSWRun_events'),
	'commit'               => array('db_execute_prepared', 'COMMIT'),
));

it('sends nothing of a batch when a statement fails', function (string $fn, string $needle, bool $on_local = false) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($local, array('sshd' => 70, 'cron' => 9));

	hmib_test_cut_off(function () {
		hmib_test_sample('memory', 'critical');
		hmib_test_sample('cpu', null);
		hmib_track_process_events(9002);
		hmib_sync_note('mounts', 9002);
	});

	// Without the baseline and mounts, whose rows are deleted and inserted again: see hmib_test_local_server().
	$alarms = fn (): array => array_diff_key(hmib_test_main_state($main), array('plugin_hmib_hrSWRun_state' => 0, 'plugin_hmib_hrFS' => 0));
	$before = $alarms();
	$notes  = hmib_test_notes($local);
	$zones  = array(hmib_test_rows_on($main, 'SELECT @@session.time_zone'), hmib_test_rows_on($local, 'SELECT @@session.time_zone'));

	hmib_test_mock_db($fn, fn ($sql, $params, $conn) => str_contains($sql, $needle) && $conn === ($on_local ? $local : $main), false);
	$GLOBALS['__test_db_error'] = 'server has gone away';

	$sent = hmib_sync_send();
	unset($GLOBALS['__test_db_error']);

	expect($sent)->toBeFalse();
	expect($alarms())->toBe($before);
	expect(hmib_test_notes($local))->toBe($notes);
	expect(array(hmib_test_rows_on($main, 'SELECT @@session.time_zone'), hmib_test_rows_on($local, 'SELECT @@session.time_zone')))->toBe($zones);
	expect($main->inTransaction())->toBeFalse();
	expect($local->inTransaction())->toBeFalse();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING')->toContain('server has gone away');
	// Core would retry a logged statement outside the rolled back transaction.
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'sync_outbox') && ($call['log'] ?? true) !== false))->toBe(array());
})->with(array(
	'time zone of main'        => array('db_fetch_cell', 'time_zone'),
	'read of the notes'        => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_sync_outbox', true),
	'lock of the notes'        => array('db_fetch_assoc_prepared', 'FOR UPDATE', true),
	'read of the alarms'       => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarms', true),
	'read of the deliveries'   => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarm_outbox', true),
	'read of the events'       => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_events', true),
	'read of the baseline'     => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', true),
	'read of the mounts'       => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrFS', true),
	'lock of main\'s alarm'    => array('db_fetch_assoc_prepared', 'FOR UPDATE'),
	'new alarm'                => array('db_execute_prepared', 'INTO `plugin_hmib_alarms`'),
	'known alarm'              => array('db_execute_prepared', 'UPDATE plugin_hmib_alarms'),
	'delivery'                 => array('db_execute_prepared', 'INTO `plugin_hmib_alarm_outbox`'),
	'main\'s events'           => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_events'),
	'event'                    => array('db_execute_prepared', 'INTO `plugin_hmib_hrSWRun_events`'),
	'main\'s Devices'          => array('db_fetch_assoc_prepared', 'FROM host'),
	'baseline'                 => array('db_execute_prepared', 'INTO `plugin_hmib_hrSWRun_state`'),
	'mounts'                   => array('db_execute_prepared', 'INTO `plugin_hmib_hrFS`'),
	'commit'                   => array('db_execute_prepared', 'COMMIT'),
));

it('leaves main\'s newer alarm alone', function () {
	[$main, $local] = hmib_test_upload_servers();
	$alarm = "SELECT * FROM plugin_hmib_alarms WHERE alarm_key = 'hmib:9002:cpu'";

	$local->exec("UPDATE plugin_hmib_alarms SET sequence = 3 WHERE alarm_key = 'hmib:9002:cpu'");
	$main->exec("UPDATE plugin_hmib_alarms SET sequence = 5, severity = 'info' WHERE alarm_key = 'hmib:9002:cpu'");
	$before = hmib_test_rows_on($main, $alarm);

	expect(hmib_test_cut_off(fn () => hmib_test_sample('cpu', 'major')))->toBe('updated');
	expect(array_column(hmib_test_rows_on($local, $alarm), 'sequence'))->toEqual(array(4));

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, $alarm))->toBe($before);
	expect(hmib_test_notes($local))->toBe(array());
});

it('replaces the row main has of the same event', function () {
	[$main] = hmib_test_upload_servers();

	// Written by a run that lost the link before it copied its state.
	expect(hmib_test_sample('memory', 'major', array('summary' => 'never copied')))->toBe('raised');
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET attempts = 3, last_error = 'x', created = FROM_UNIXTIME(1700000000), updated = FROM_UNIXTIME(1700000000) WHERE state = 'pending'");

	hmib_test_cut_off(function () {
		expect(hmib_test_sample('memory', 'critical', array('summary' => 'while cut off')))->toBe('raised');
		expect(hmib_test_deliver())->toBe(array('hmib:9002:memory raised'));
	});

	expect(hmib_sync_send())->toBeTrue();

	$rows = hmib_test_rows_on($main, "SELECT o.*, a.severity, UNIX_TIMESTAMP(o.created) AS made, UNIX_TIMESTAMP(o.updated) AS changed
		FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id WHERE a.kind = 'memory'");
	expect($rows)->toHaveCount(1);
	expect($rows[0])->toMatchArray(array('transition' => 'raised', 'state' => 'delivered', 'last_error' => '', 'severity' => 'critical'));
	expect($rows[0]['attempts'])->toEqual(1);
	expect(json_decode($rows[0]['payload'], true)['summary'])->toBe('while cut off');
	expect(min($rows[0]['made'], $rows[0]['changed']))->toBeGreaterThan(time() - 60);
});

it('keeps the collector of an event with its payload', function (string $state, int $collector, string $summary) {
	[$main] = hmib_test_upload_servers();

	// Raised by main too, which collects every Device while the setting is off there.
	expect(hmib_test_as_main(fn () => hmib_test_sample('memory', 'major', array('summary' => 'by main')), ''))->toBe('raised');
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = '$state' WHERE state = 'pending'");

	hmib_test_cut_off(function () {
		expect(hmib_test_sample('memory', 'critical', array('summary' => 'by the remote')))->toBe('raised');
		expect(hmib_test_deliver())->toHaveCount(1);
	});
	expect(hmib_sync_send())->toBeTrue();

	$rows = hmib_test_rows_on($main, "SELECT o.poller_id, o.state, o.payload FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id WHERE a.kind = 'memory'");
	expect($rows)->toHaveCount(1);
	expect($rows[0]['state'])->toBe('delivered');
	expect($rows[0]['poller_id'])->toEqual($collector);
	expect(json_decode($rows[0]['payload'], true))->toMatchArray(array('collector_id' => $collector, 'summary' => $summary));
})->with(array(
	'main has it pending'   => array('pending', 3, 'by the remote'),
	'main has delivered it' => array('delivered', 1, 'by main'),
));

it('keeps a raise main has delivered, which the remote then suppressed', function () {
	[$main] = hmib_test_upload_servers();
	hmib_test_sample('memory', 'critical');
	expect(hmib_sync_state_copy())->toBeTrue();

	// Delivered after the copy; then the link is lost and maintenance starts.
	expect(hmib_test_deliver())->toBe(array('hmib:9002:memory raised'));
	expect(hmib_test_cut_off(fn () => hmib_test_deliver(3, true)))->toBe(array());

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_outbox_of($main))->toContain('9002 memory raised delivered');
	expect(hmib_test_rows_on($main, "SELECT raise_delivered FROM plugin_hmib_alarms WHERE kind = 'memory'"))->toEqual(array(array('raise_delivered' => 1)));

	expect(hmib_sync_state_copy())->toBeTrue();
	expect(hmib_test_sample('memory', null))->toBe('recovered');
	expect(hmib_test_deliver())->toBe(array('hmib:9002:memory recovered'));
});

it('raises again after maintenance a raise main suppressed during the outage', function () {
	[$main] = hmib_test_upload_servers();
	expect(hmib_test_as_main(fn () => hmib_test_sample('memory', 'critical'), ''))->toBe('raised');
	expect(hmib_sync_state_copy())->toBeTrue();

	expect(hmib_test_as_main(fn () => hmib_test_deliver(1, true)))->toBe(array());
	// Still raised for the remote, which only counts on.
	expect(hmib_test_cut_off(fn () => hmib_test_sample('memory', 'critical')))->toBeNull();
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, "SELECT status, streak, suppressed FROM plugin_hmib_alarms WHERE kind = 'memory'"))->toEqual(array(array('status' => 'raised', 'streak' => 2, 'suppressed' => 1)));

	expect(hmib_test_as_main(fn () => hmib_test_deliver(1)))->toBe(array());
	expect(hmib_test_sample('memory', 'critical'))->toBe('raised');
	expect(hmib_test_deliver())->toBe(array('hmib:9002:memory raised'));
});

it('takes the remote\'s flags for a new episode', function () {
	[$main] = hmib_test_upload_servers();
	$main->exec('UPDATE plugin_hmib_alarms SET suppressed = 1');

	hmib_test_cut_off(function () {
		expect(hmib_test_sample('cpu', null))->toBe('recovered');
		expect(hmib_test_sample('cpu', 'critical'))->toBe('raised');
	});
	expect(hmib_sync_send())->toBeTrue();

	expect(hmib_test_rows_on($main, "SELECT status, episode, suppressed, raise_delivered FROM plugin_hmib_alarms WHERE alarm_key = 'hmib:9002:cpu'"))
		->toEqual(array(array('status' => 'raised', 'episode' => 2, 'suppressed' => 0, 'raise_delivered' => 0)));
});

it('takes the remote\'s flags for an occurrence', function () {
	[$main]  = hmib_test_upload_servers();
	$reboot  = fn () => hmib_alarm_occurrence(array('id' => 9002, 'poller_id' => 3), 'device_reboot', 'warning', array());
	$flag    = "SELECT suppressed FROM plugin_hmib_alarms WHERE kind = 'device_reboot'";

	$reboot();
	hmib_test_deliver(3, true);
	expect(hmib_test_rows_on($main, $flag))->toEqual(array(array('suppressed' => 1)));
	expect(hmib_sync_state_copy())->toBeTrue();

	// The badge is that of the latest occurrence, and no episode tells them apart.
	hmib_test_cut_off(function () use ($reboot) {
		$reboot();
		hmib_test_deliver();
	});
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, $flag))->toEqual(array(array('suppressed' => 0)));
});

it('reads the alarms of a batch at once, and locks no others on main', function () {
	// A real table, as another process of main has a connection of its own.
	$real = array('plugin_hmib_alarms');
	hmib_test_snapshot($real);

	try {
		[$main] = hmib_test_upload_servers(array(), $real);
		hmib_test_cut_off(function () {
			// Enough for the optimizer to prefer a scan of main's few alarms.
			foreach (range(1, 20) as $volume) {
				hmib_alarm_apply(array('id' => 9002, 'poller_id' => 3), 'storage', (string) $volume, 'major', array());
			}
		});

		$other = hmib_test_open();
		$other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		$other->exec('SET innodb_lock_wait_timeout = 1');
		$reads = 0;
		hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params, $conn) use (&$reads, $main) {
			$reads += $conn === $main && str_contains($sql, 'plugin_hmib_alarms') ? 1 : 0;

			return false;
		}, null);
		hmib_test_mock_db('db_execute_prepared', function ($sql, $params, $conn) use ($main, $other) {
			if ($conn === $main && $sql === 'COMMIT') {
				$other->exec("UPDATE plugin_hmib_alarms SET streak = 7 WHERE alarm_key = 'hmib:9001:cpu'");
			}

			return false;
		}, null);

		expect(hmib_sync_send())->toBeTrue();
		expect($reads)->toBe(1);
		expect(hmib_test_rows_on($main, "SELECT streak FROM plugin_hmib_alarms WHERE alarm_key = 'hmib:9001:cpu'"))->toEqual(array(array('streak' => 7)));
		expect(hmib_test_rows_on($main, "SELECT id FROM plugin_hmib_alarms WHERE host_id = 9002 AND kind = 'storage'"))->toHaveCount(20);
	} finally {
		hmib_test_restore($real);
	}
});

it('hands an alarm owned by main to main', function () {
	[$main, $local] = hmib_test_upload_servers();
	$main->exec("UPDATE plugin_hmib_alarm_outbox SET poller_id = 1 WHERE host_id = 9002");
	expect(hmib_sync_state_copy())->toBeTrue();

	expect(hmib_test_cut_off(function () {
		expect(hmib_test_sample('cpu', null))->toBe('recovered');

		return hmib_test_deliver();
	}))->toBe(array());
	expect(hmib_test_outbox_of($local))->toContain('9002 cpu recovered pending');

	$notes = hmib_test_rows_on($local, 'SELECT entity, entity_id FROM plugin_hmib_sync_outbox');

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_outbox_of($main))->toContain('9002 cpu recovered pending');

	$GLOBALS['config']['poller_id'] = 1;
	expect(hmib_test_deliver(1))->toBe(array('hmib:9002:cpu recovered'));
	$GLOBALS['config']['poller_id'] = 3;

	// Sent up again, because the acknowledgement was lost, it is not delivered again.
	foreach ($notes as $note) {
		$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES ('{$note['entity']}', {$note['entity_id']})");
	}

	$before = hmib_test_main_state($main);
	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_main_state($main))->toBe($before);
	expect(hmib_test_outbox_of($main))->toContain('9002 cpu recovered delivered');
});

it('keeps an event\'s time across servers in different time zones', function (string $zone) {
	[$main, $local] = hmib_test_upload_servers();
	$main->exec("SET time_zone = '$zone'");
	$local->exec("SET time_zone = '-05:00'");
	hmib_test_noted_events($local, 1);

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, 'SELECT UNIX_TIMESTAMP(time) AS t FROM plugin_hmib_hrSWRun_events'))->toEqual(array(array('t' => 1700000001)));
})->with(array('main on UTC' => array('+00:00'), 'neither on UTC' => array('+02:00')));

it('sends every event main does not have, names compared exactly', function () {
	[$main, $local] = hmib_test_upload_servers();
	$values = "(9002, 'App', 'stop', 3, 0, 120, FROM_UNIXTIME(1700000000)), (9002, 'app', 'stop', 1, 0, NULL, FROM_UNIXTIME(1700000000)),
		(9002, 'App', 'start', 0, 1, NULL, FROM_UNIXTIME(1700000000)), (9002, 'App', 'stop', 1, 0, 60, FROM_UNIXTIME(1700000060)), (9003, 'App', 'stop', 1, 0, 0, FROM_UNIXTIME(1700000000))";
	$columns = 'host_id, name, event, instances_before, instances_after, up_seconds, time';

	// The first one is on main already.
	$main->exec("INSERT INTO plugin_hmib_hrSWRun_events ($columns) VALUES (9002, 'App', 'stop', 3, 0, 120, FROM_UNIXTIME(1700000000))");
	$local->exec("INSERT INTO plugin_hmib_hrSWRun_events ($columns) VALUES $values");
	$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) SELECT 'event', id FROM plugin_hmib_hrSWRun_events ORDER BY id");
	$events = hmib_test_rows_on($local, "SELECT $columns FROM plugin_hmib_hrSWRun_events ORDER BY id");

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, "SELECT $columns FROM plugin_hmib_hrSWRun_events ORDER BY id"))->toHaveCount(5)->toBe($events);
});

it('sends the mounts a cut-off run read, so that main keeps when one turned read-only', function () {
	[$main, $local] = hmib_test_upload_servers();

	hmib_test_cut_off(function () use ($local) {
		$local->exec("UPDATE plugin_hmib_hrFS SET access = 2, ro_since = FROM_UNIXTIME(1700000300) WHERE host_id = 9002");
		expect(hmib_sync_note('mounts', 9002))->toBeTrue();
	});

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_rows_on($main, 'SELECT host_id, mountPoint, access, UNIX_TIMESTAMP(ro_since) AS ro_since FROM plugin_hmib_hrFS WHERE host_id IN (9002, 9003) ORDER BY host_id'))
		->toEqual(array(
			array('host_id' => 9002, 'mountPoint' => '/data', 'access' => 2, 'ro_since' => 1700000300),
			array('host_id' => 9003, 'mountPoint' => '/data', 'access' => 1, 'ro_since' => null),
		));
	expect(hmib_test_notes($local))->toBe(array());
});

it('only acknowledges the baseline of a Device it no longer collects', function (Closure $arrange) {
	[$main, $local] = hmib_test_upload_servers();
	hmib_test_running($local, array('sshd' => 70, 'cron' => 9));
	$baseline = hmib_test_state_of($main)['plugin_hmib_hrSWRun_state'];

	hmib_test_cut_off(function () {
		hmib_test_sample('memory', 'critical');
		hmib_track_process_events(9002);
	});
	$arrange($main);

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_notes($local))->toBe(array());
	expect(hmib_test_state_of($main)['plugin_hmib_hrSWRun_state'])->toBe($baseline);
	// Everything else goes up.
	expect(hmib_test_outbox_of($main))->toContain('9002 memory raised pending');
	expect(hmib_test_rows_on($main, 'SELECT event FROM plugin_hmib_hrSWRun_events'))->toBe(array(array('event' => 'restart')));
})->with(array(
	'setting off'          => array(function () {
		$GLOBALS['__test_config']['hmib_remote_collection'] = '';
	}),
	'moved to another one' => array(fn (PDO $main) => $main->exec('UPDATE host SET poller_id = 2 WHERE id = 9002')),
	'removed'              => array(fn (PDO $main) => $main->exec("UPDATE host SET deleted = 'on' WHERE id = 9002")),
));

it('acknowledges changes whose local row is gone', function () {
	[$main, $local] = hmib_test_upload_servers();
	$before = hmib_test_main_state($main);
	$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES ('alarm', 77), ('delivery', 77), ('event', 77), ('baseline', 9077)");

	expect(hmib_sync_send())->toBeTrue();
	expect(hmib_test_notes($local))->toBe(array());
	expect(hmib_test_main_state($main))->toBe($before);
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('loses no change noted while its batch is on the way', function (Closure $moment) {
	// Real tables, as a collector left over from the cut-off run has a connection of its own.
	$real = array('plugin_hmib_alarms', 'plugin_hmib_alarm_outbox', 'plugin_hmib_sync_outbox');
	hmib_test_snapshot($real);

	try {
		[$main, $local] = hmib_test_upload_servers($real);
		$streak = "SELECT streak FROM plugin_hmib_alarms WHERE alarm_key = 'hmib:9002:cpu'";
		$other  = hmib_test_open();
		$other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		$other->exec('SET innodb_lock_wait_timeout = 1');

		$change = function () use ($local, $other): void {
			$name = 'local_hostname:local_port:local_default';
			$GLOBALS['database_sessions'][$name] = $other;

			try {
				hmib_test_cut_off(fn () => hmib_test_sample('cpu', 'critical'));
			} finally {
				$GLOBALS['database_sessions'][$name] = $local;
			}
		};

		// A full batch, whose locks do not reach the end of the table.
		$change();
		$local->exec("INSERT INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES " . implode(', ', array_map(fn ($i) => "('event', 9000$i)", range(100, 350))));
		expect(hmib_test_rows_on($local, $streak))->toEqual(array(array('streak' => 2)));

		$ran = 0;
		hmib_test_mock_db('db_fetch_assoc_prepared', $during = function ($sql, $params, $conn) use (&$ran, $moment, $change, $main, $local) {
			if (!$ran && $moment($sql, $conn === $main, $conn === $local)) {
				$ran++;
				$change();
			}

			return false;
		}, null);
		hmib_test_mock_db('db_execute_prepared', $during, null);

		expect(hmib_sync_send())->toBeTrue();
		expect($ran)->toBe(1);
		hmib_test_reset_db_mocks();

		// Either it is on main, or it waited for the batch and was refused.
		expect(hmib_test_notes($local))->toBe(array());
		expect(hmib_test_rows_on($main, $streak))->toBe(hmib_test_rows_on($local, $streak));

		// Once the batch is through, the change is stored and goes up.
		$change();
		expect(hmib_test_notes($local))->toHaveCount(1);
		expect(hmib_sync_send())->toBeTrue();
		expect(hmib_test_rows_on($main, $streak))->toBe(hmib_test_rows_on($local, $streak));
	} finally {
		hmib_test_restore($real);
	}
})->with(array(
	'before the lock'       => array(fn (string $sql, bool $main, bool $local) => $local && str_contains($sql, 'FOR UPDATE')),
	'before main\'s commit' => array(fn (string $sql, bool $main) => $main && $sql === 'COMMIT'),
	'before the delete'     => array(fn (string $sql, bool $main, bool $local) => $local && str_starts_with($sql, 'DELETE FROM plugin_hmib_sync_outbox')),
));

it('raises missing processes but no levels in thold mode while cut off', function (bool $thold, array $raised) {
	// Every hmib table is the local server's own here, see beforeEach().
	$local = $GLOBALS['local_db_cnn_id'];
	$host  = array('id' => 9002, 'status' => 3, 'hostname' => 'h', 'description' => 'two', 'poller_id' => 3);

	$local->exec("INSERT INTO plugin_hmib_hrSystem (host_id, host_type) VALUES (9002, 0)");
	$local->exec("INSERT INTO plugin_hmib_watch (id, name, enabled) VALUES (5, 'nginx', 'on')");
	$local->exec("INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, size, used) VALUES (9002, 1, 14, '/', 100, 99)");
	hmib_test_running($local, array('sshd' => 7));

	$GLOBALS['hmib_thold_version']       = '2.1';
	$GLOBALS['__test_disabled_plugins'] = $thold ? array() : array('thold');

	try {
		hmib_remote_go_local();

		foreach (array(1, 2) as $run) {
			hmib_watch_evaluate($host, 'ok');
			hmib_alarms_after_collection($host, array('hrSWRun' => 'ok', 'hrStorage' => 'ok'));
		}
	} finally {
		unset($GLOBALS['hmib_thold_version']);
	}

	expect(array_column(hmib_test_rows_on($local, "SELECT kind FROM plugin_hmib_alarms WHERE status = 'raised' ORDER BY kind"), 'kind'))->toBe($raised);
	// Each raise is noted, as an alarm and as its delivery.
	expect(hmib_test_notes($local))->toHaveCount(2 * cacti_sizeof($raised));
})->with(array(
	'thold'  => array(true, array('process_missing')),
	'native' => array(false, array('process_missing', 'storage')),
));

/**
 * The servers of hmib_test_upload_servers() for a run that is about to start:
 * both local copies are there, and nothing is left to send or close.
 *
 * @return PDO[] The main and the local server.
 */
function hmib_test_idle_servers(): array {
	[$main, $local] = hmib_test_upload_servers();

	$local->exec("INSERT INTO settings (name, value) VALUES ('hmib_remote_config', 'digest')");
	$main->exec("UPDATE plugin_hmib_alarms SET status = 'cleared' WHERE host_id != 9001");
	// Main's own: an open alarm, raised by this remote once and by main last, with its raise still to send.
	$main->exec("INSERT INTO plugin_hmib_alarm_outbox (alarm_id, host_id, poller_id, transition, payload)
		SELECT id, 9001, 1, 'raised', '{}' FROM plugin_hmib_alarms WHERE host_id = 9001");
	$GLOBALS['__test_cacti_log']       = array();
	$GLOBALS['__test_config_writes']   = array();
	$GLOBALS['config']['library_path'] = hmib_test_lib_stub();

	return array($main, $local);
}

/** Starts a run of this remote as poller_hmib.php does, and returns its mode and what it printed. */
function hmib_test_begin(string $connection, PDO $main, PDO $local): array {
	hmib_test_remote_servers($connection, 3, $local, $main);
	unset($GLOBALS['hmib_cut_off']);
	$GLOBALS['__test_db_calls'] = array();

	ob_start();

	try {
		return array(hmib_remote_begin(hmib_remote_use_main_db()), ob_get_contents());
	} finally {
		ob_end_clean();
	}
}

/** Takes the main server out of reach: the check of the link fails. */
function hmib_test_lose_main(): void {
	hmib_test_mock_db('db_fetch_cell', fn ($sql) => $sql === 'SELECT 1', false);
}

/** The connection that holds this remote's run lock, 0 for none. */
function hmib_test_run_lock(): int {
	return (int) hmib_test_sql("SELECT IS_USED_LOCK(CONCAT('hmib_remote_run_', DATABASE()))")->fetchColumn();
}

const HMIB_TEST_SKIPPED = "NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB collection skipped\n";
const HMIB_TEST_CUT_OFF = "NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB is collecting into the local database\n";
const HMIB_TEST_RUNNING = "WARNING: Another Host Mib Collector is still running!  Exiting\n";

it('starts a remote run in the right mode', function (string $connection, string $setting, Closure $arrange, string $mode, string $out = '', bool $cut_off = false, int $unsent = 0, int $sent = 0) {
	[$main, $local] = hmib_test_idle_servers();
	$GLOBALS['__test_config']['hmib_remote_collection'] = $setting;
	$arrange($main, $local);

	$connected = $connection === 'online';
	$idle      = $mode === 'stop' && $unsent === 0;

	expect(hmib_test_begin($connection, $main, $local))->toBe(array($mode, $out));

	expect(hmib_is_cut_off())->toBe($cut_off);
	expect(hmib_test_default_connection())->toBe($cut_off || !$connected ? $local : $main);
	expect(hmib_test_notes($local))->toHaveCount($unsent);
	expect(hmib_test_rows_on($main, 'SELECT id FROM plugin_hmib_hrSWRun_events'))->toHaveCount($sent);

	if ($idle) {
		expect($GLOBALS['__test_db_calls'])->toBe(array());
	}

	// Tables only with the setting on, the lock for as long as the run lasts.
	expect(preg_grep('/^CREATE/', array_column($GLOBALS['__test_db_calls'], 'sql')) !== array())->toBe($setting === 'on' && !$idle);
	expect(hmib_test_run_lock() > 0)->toBe(!$idle);

	// Main sees that Host MIB runs here; a failed upload is logged.
	expect(array_unique(array_column($GLOBALS['__test_config_writes'], 0)))->toBe($connected && !$idle ? array('hmib_poller_heartbeat_3') : array());
	expect(preg_grep('/^WARNING/', $GLOBALS['__test_cacti_log']))->toHaveCount($unsent);
})->with(array(
	'connected, off, nothing left'          => array('online', '', hmib_test_no_state(...), 'stop'),
	'connected, off, unsent changes'        => array('online', '', hmib_test_unsent(...), 'deliver', '', false, 0, 1),
	'connected, off, a row to send'         => array('online', '', function (PDO $main) {
		$main->exec("UPDATE plugin_hmib_alarm_outbox SET state = 'pending' WHERE host_id = 9002");
	}, 'deliver'),
	'connected, off, an open alarm'         => array('online', '', function (PDO $main) {
		$main->exec("UPDATE plugin_hmib_alarms SET status = 'raised' WHERE host_id = 9002");
	}, 'deliver'),
	'connected, off, upload failed'         => array('online', '', hmib_test_unsendable(...), 'stop', '', false, 1),
	'connected, on, nothing unsent'         => array('online', 'on', fn () => null, 'collect'),
	'connected, on, sent in full'           => array('online', 'on', hmib_test_unsent(...), 'collect', '', false, 0, 1),
	'connected, on, upload failed'          => array('online', 'on', hmib_test_unsendable(...), 'collect', HMIB_TEST_CUT_OFF, true, 1),
	'connected, on, upload failed, no copy' => array('online', 'on', function (PDO $main, PDO $local) {
		hmib_test_unsendable($main, $local);
		hmib_test_no_state($main, $local);
	}, 'stop', HMIB_TEST_SKIPPED, false, 1),
	'cut off, off'                          => array('offline', '', fn () => null, 'stop', HMIB_TEST_SKIPPED),
	'cut off, on, no configuration'         => array('offline', 'on', function (PDO $main, PDO $local) {
		$local->exec("DELETE FROM settings WHERE name = 'hmib_remote_config'");
	}, 'stop', HMIB_TEST_SKIPPED),
	'cut off, on, no state'                 => array('offline', 'on', hmib_test_no_state(...), 'stop', HMIB_TEST_SKIPPED),
	'cut off, on, both copies'              => array('offline', 'on', fn () => null, 'collect', HMIB_TEST_CUT_OFF, true),
	'in recovery, on, both copies'          => array('recovery', 'on', fn () => null, 'collect', HMIB_TEST_CUT_OFF, true),
));

/** Leaves a change of an outage to send. */
function hmib_test_unsent(PDO $main, PDO $local): void {
	hmib_test_noted_events($local, 1);
}

/** Leaves a change of an outage that main refuses. */
function hmib_test_unsendable(PDO $main, PDO $local): void {
	hmib_test_noted_events($local, 1);
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO `plugin_hmib_hrSWRun_events`', false);
}

/** Leaves no copied state, as after a run with the setting off. */
function hmib_test_no_state(PDO $main, PDO $local): void {
	$local->exec("DELETE FROM settings WHERE name = 'hmib_remote_state'");
}

it('collects on main without the lock and tables of a remote', function () {
	hmib_test_idle_servers();
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	$GLOBALS['__test_db_calls'] = array();

	expect(hmib_test_as_main(fn () => hmib_remote_begin(true)))->toBe('collect');
	expect(hmib_test_run_lock())->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_config_writes'])->toBe(array());
});

it('creates nothing and asks nothing of missing tables while the setting is off', function () {
	[$main, $local] = hmib_test_idle_servers();
	hmib_test_no_state($main, $local);
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';

	$asked = array();
	hmib_test_mock_db('db_fetch_cell_prepared', function ($sql, $params, $conn) use (&$asked, $local) {
		$asked[] = $sql;

		return $conn === $local && str_starts_with($sql, 'SHOW TABLES');
	}, '');

	expect(hmib_test_begin('online', $main, $local))->toBe(array('stop', ''));

	$main->exec("UPDATE plugin_hmib_alarms SET status = 'raised' WHERE host_id = 9002");

	expect(hmib_test_begin('online', $main, $local))->toBe(array('deliver', ''));
	expect(preg_grep('/FROM plugin_hmib_(sync_outbox|processes)/', $asked))->toBe(array());
	expect(preg_grep('/^CREATE/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('forgets its copied state while the setting is off', function () {
	[$main, $local] = hmib_test_idle_servers();
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';

	expect(hmib_test_begin('online', $main, $local))->toBe(array('stop', ''));
	expect(hmib_test_rows_on($local, "SELECT name FROM settings WHERE name LIKE 'hmib\\_remote\\_%'"))->toBe(array(array('name' => 'hmib_remote_config')));
	expect(array_column($GLOBALS['__test_db_calls'], 'conn'))->toBe(array($local));

	expect(hmib_test_begin('online', $main, $local))->toBe(array('stop', ''));
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('keeps its copied state when main goes away while it reads the setting', function () {
	[$main, $local] = hmib_test_idle_servers();

	// Core's read_config_option() answers a failed read with ''.
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';
	hmib_test_lose_main();

	$began = hmib_test_begin('online', $main, $local);
	expect(array_column(hmib_test_rows_on($local, "SELECT name FROM settings WHERE name IN ('hmib_remote_config', 'hmib_remote_state') ORDER BY name"), 'name'))->toBe(array('hmib_remote_config', 'hmib_remote_state'));
	expect($began)->toBe(array('stop', HMIB_TEST_SKIPPED));

	// The outage lasts; the local copy of the setting says on.
	unset($GLOBALS['hmib_main_lost']);
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';

	expect(hmib_test_begin('offline', $main, $local))->toBe(array('collect', HMIB_TEST_CUT_OFF));
	expect(hmib_is_cut_off())->toBeTrue();
});

it('holds one lock for connected and cut-off runs', function (string $first, string $second) {
	[$main, $local] = hmib_test_idle_servers();
	$id = (int) $local->query('SELECT CONNECTION_ID()')->fetchColumn();

	expect(hmib_test_begin($first, $main, $local)[0])->toBe('collect');
	expect(hmib_test_run_lock())->toBe($id);

	// The connection may sit idle while the workers run.
	expect((int) $local->query('SELECT @@session.wait_timeout')->fetchColumn())->toBe(HMIB_TASK_TIMEOUT);

	// The run's own locks come and go on it, or on main's.
	$GLOBALS['__test_disabled_plugins'] = array('maint', 'alarmmanager', 'thold');
	hmib_test_connected_run($main);
	expect(hmib_test_run_lock())->toBe($id);

	// The next run, another process, before the first one ends.
	$other = hmib_test_local_server(array('settings', 'plugin_hmib_sync_outbox', 'plugin_hmib_processes'));
	$other->exec("INSERT INTO settings (name, value) VALUES ('hmib_remote_config', '1'), ('hmib_remote_state', '1')");
	hmib_test_noted_events($other, 1);
	$GLOBALS['__test_config_writes'] = array();

	expect(hmib_test_begin($second, $main, $other))->toBe(array('stop', HMIB_TEST_RUNNING));
	expect(hmib_is_cut_off())->toBeFalse();
	expect(hmib_test_notes($other))->toHaveCount(1);
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array());
	expect(array_column($GLOBALS['__test_config_writes'], 0))->toBe($second === 'online' ? array('hmib_poller_heartbeat_3') : array());
})->with(array(
	'a slow cut-off run, then a connected one' => array('offline', 'online'),
	'a slow connected run, then a cut-off one' => array('online', 'offline'),
));

it('waits for a collector left over from a cut-off run', function (string $connection, string $setting) {
	[$main, $local] = hmib_test_idle_servers();
	$GLOBALS['__test_config']['hmib_remote_collection'] = $setting;
	hmib_test_noted_events($local, 1);
	$local->exec('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id, started) VALUES (4242, 7, 3, NOW() - INTERVAL 500 SECOND)');

	expect(hmib_test_begin($connection, $main, $local))->toBe(array('stop', HMIB_TEST_RUNNING));
	expect(hmib_test_notes($local))->toHaveCount(1);
	expect(array_column($GLOBALS['__test_config_writes'], 0))->toBe($connection === 'online' ? array('hmib_poller_heartbeat_3') : array());

	// One that died is no reason to wait.
	$local->exec('UPDATE plugin_hmib_processes SET started = NOW() - INTERVAL 601 SECOND');

	expect(hmib_test_begin($connection, $main, $local)[0])->toBe($setting === 'on' ? 'collect' : 'deliver');
	expect(hmib_test_notes($local))->toHaveCount($connection === 'online' ? 0 : 1);
})->with(array(
	'connected'                  => array('online', 'on'),
	'connected, the setting off' => array('online', ''),
	'cut off'                    => array('offline', 'on'),
));

it('clears its stale process rows on main after the link was lost', function () {
	[$main, $local] = hmib_test_idle_servers();
	$main->exec('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (101, 7, 3), (2147483649, 7, 3), (101, 8, 1)');
	$pollers = fn () => array_column(hmib_test_rows_on($main, 'SELECT poller_id FROM plugin_hmib_processes ORDER BY poller_id'), 'poller_id');
	$marks   = fn () => hmib_test_rows_on($local, "SELECT name FROM settings WHERE name = 'hmib_remote_lost'");

	// Without the mark a Poll Now may own one of them.
	expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
	expect($pollers())->toEqual(array(1, 3, 3));

	expect(hmib_remote_run_lost())->toBeFalse();
	expect($marks())->toBe(array());

	hmib_test_lose_main();
	expect(hmib_remote_run_lost())->toBeTrue();
	hmib_test_reset_db_mocks();
	unset($GLOBALS['hmib_main_lost']);
	expect($marks())->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('WARNING');

	// Cut off, main's rows are out of reach.
	expect(hmib_test_begin('offline', $main, $local)[0])->toBe('collect');
	expect($pollers())->toEqual(array(1, 3, 3));
	expect($marks())->toHaveCount(1);

	// Main refuses: the next run tries again.
	hmib_test_mock_db('db_execute_prepared', 'DELETE FROM plugin_hmib_processes', false);
	hmib_test_begin('online', $main, $local);
	expect($marks())->toHaveCount(1);
	hmib_test_reset_db_mocks();

	expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
	expect($pollers())->toEqual(array(1));
	expect($marks())->toBe(array());
});

it('is held up by no lock a lost run left on main', function (bool $registry) {
	[$main, $local] = hmib_test_idle_servers();

	// As on a Cacti without registry functions of its own.
	$GLOBALS['hmib_task_registry_core']      = 'hmib_test_no_such_function';
	$GLOBALS['hmib_task_registry_converted'] = $registry;
	$GLOBALS['__test_disabled_plugins']      = array('maint', 'alarmmanager', 'thold');

	$dead = hmib_test_open();
	expect((int) $dead->query("SELECT GET_LOCK(CONCAT('hmib_poller_', DATABASE(), '_3'), 0)")->fetchColumn())->toBe(1);
	$main->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout) VALUES
		(101, 'hmib', 'poller', 3, 1200), (102, 'hmib', 'host', 9002, 1200), (103, 'hmib', 'host', 9001, 1200), (104, 'other', 'host', 9003, 1200)");
	$main->exec('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (102, 7, 3)');

	$entries = fn () => array_column(hmib_test_rows_on($main, 'SELECT pid FROM processes ORDER BY pid'), 'pid');
	$marks   = fn () => hmib_test_rows_on($local, "SELECT name FROM settings WHERE name = 'hmib_remote_lost'");

	// Without the mark a Poll Now may hold a Device.
	expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
	expect($entries())->toEqual(array(101, 102, 103, 104));

	$local->exec("INSERT INTO settings (name, value) VALUES ('hmib_remote_lost', '1')");

	if ($registry) {
		// Main refuses: the next run tries again.
		hmib_test_mock_db('db_execute_prepared', 'FROM processes', false);
		expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
		expect($marks())->toHaveCount(1);
		hmib_test_reset_db_mocks();
	}

	expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
	expect($marks())->toBe(array());

	// Those of other pollers' Devices and of other plugins stay, and named locks have no entry.
	expect($entries())->toEqual($registry ? array(101, 103, 104) : array(101, 102, 103, 104));

	// Either would make process_hosts() exit, and the test run with it.
	expect(hmib_poller_lock())->toBeTrue();
	expect(hmib_test_rows_on($main, 'SELECT pid FROM plugin_hmib_processes'))->toBe(array());

	hmib_test_connected_run($main);
	expect(array_column($GLOBALS['__test_config_writes'], 0))->toContain('stats_hmib_3');
})->with(array('named locks' => array(false), 'the registry' => array(true)));

it('cleans up after a Poll Now that lost the link, which has no main run', function () {
	[$main, $local] = hmib_test_idle_servers();

	$GLOBALS['hmib_task_registry_core']      = 'hmib_test_no_such_function';
	$GLOBALS['hmib_task_registry_converted'] = true;
	$GLOBALS['__test_disabled_plugins']      = array('maint', 'alarmmanager', 'thold');
	$GLOBALS['forcerun']                     = true;
	$GLOBALS['manual']                       = true;
	$GLOBALS['start']                        = $GLOBALS['key'] = '';
	$GLOBALS['seed']                         = 77;

	$left = fn () => array(
		cacti_sizeof(hmib_test_rows_on($main, 'SELECT pid FROM plugin_hmib_processes')),
		cacti_sizeof(hmib_test_rows_on($main, "SELECT pid FROM processes WHERE tasktype = 'hmib' AND taskid = 9002")),
	);

	expect(hmib_test_default_connection())->toBe($main);
	expect(hmib_task_lock('host', 9002, 0, HMIB_TASK_TIMEOUT))->toBeTrue();
	hmib_test_lose_main();
	expect(checkHost(9002))->toBeFalse();
	expect(hmib_main_known_lost())->toBeTrue();
	expect($left())->toBe(array(1, 1));

	// The process ends, and main is back.
	unset($GLOBALS['hmib_task_rows'], $GLOBALS['hmib_main_lost'], $GLOBALS['forcerun'], $GLOBALS['manual']);
	hmib_test_reset_db_mocks();

	expect(hmib_test_begin('online', $main, $local)[0])->toBe('collect');
	expect($left())->toBe(array(0, 0));

	hmib_test_connected_run($main);
	expect(array_column($GLOBALS['__test_config_writes'], 0))->toContain('stats_hmib_3');
	expect(preg_grep('/^(WARNING|ERROR)/', $GLOBALS['__test_cacti_log']))->toBe(array());
});

it('creates the filesystem table and the hardware columns in a remote\'s own database and, on every run, in main\'s', function () {
	[$main, $local] = hmib_test_state_servers();
	$columns = fn (PDO $server): int => cacti_sizeof(hmib_test_rows_on($server, "SHOW COLUMNS FROM plugin_hmib_hrDevices WHERE Field IN ('ifIndex', 'diskMedia', 'diskRemovable', 'diskCapacity')"));
	$table   = fn (): bool => hmib_test_sql("SHOW TABLES LIKE 'plugin\\_hmib\\_hrFS'")->fetchColumn() !== false;

	// Each server gets a hardware table of its own. The filesystem table is one for both, so only its creation is seen.
	foreach (array($main, $local) as $server) {
		$server->exec(preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $server->query('SHOW CREATE TABLE plugin_hmib_hrDevices')->fetch(PDO::FETCH_NUM)[1]));
		$server->exec('ALTER TABLE plugin_hmib_hrDevices DROP COLUMN ifIndex, DROP COLUMN diskMedia, DROP COLUMN diskRemovable, DROP COLUMN diskCapacity');
	}

	hmib_test_snapshot(array('plugin_hmib_hrFS'));

	try {
		hmib_test_sql('DROP TABLE plugin_hmib_hrFS');

		hmib_remote_tables();
		expect(array($table(), $columns($local), $columns($main)))->toBe(array(true, 4, 0));

		hmib_test_sql('DROP TABLE plugin_hmib_hrFS');

		$GLOBALS['__test_disabled_plugins'] = array('thold');
		hmib_test_connected_run($main);
		expect(array($table(), $columns($main)))->toBe(array(true, 4));
	} finally {
		hmib_test_create_plugin_tables();
		hmib_test_restore(array('plugin_hmib_hrFS'));
	}
});
