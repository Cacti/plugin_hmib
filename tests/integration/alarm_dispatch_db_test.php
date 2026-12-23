<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the dispatcher of includes/alarms.php against MariaDB, delivering through
 * a stub alarmmanager_submit hook.
 */

require_once __DIR__ . '/../support/db.php';

const HMIB_DISPATCH_TEST_TABLES = array('host', 'settings', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

function hmib_test_alarm_submit_hook(array $envelope): array {
	$GLOBALS['__test_submitted'][]      = $envelope;
	$GLOBALS['__test_submit_in_txn'][] = $GLOBALS['__test_pdo']->inTransaction();
	$envelope['status']            = 'accepted';

	return $envelope;
}

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

afterAll(function () {
	unset($GLOBALS['__test_submit_in_txn']);
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']    = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555', 'hmib_remote_collection' => 'on');
	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', array(array('id' => '2'), array('id' => '3'), array('id' => '4')));
	$GLOBALS['__test_submitted'] = array();
	$GLOBALS['__test_submit_in_txn'] = array();
	$GLOBALS['__test_poller']    = $GLOBALS['config']['poller_id'] ?? null;

	// hmib_setup_table() include_once()s core's database.php.
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");
	$GLOBALS['config']['library_path'] = $stub;
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_DISPATCH_TEST_TABLES);
	$GLOBALS['__test_pdo']         = hmib_test_connect();
	$GLOBALS['__test_db_calls']    = array();
	$GLOBALS['database_sessions']  = array('::' => $GLOBALS['__test_pdo']);

	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9001, 'h1', 'one', 1)");
	$GLOBALS['__test_hooks'] = array('alarmmanager_submit' => array('hmib_test_alarm_submit_hook'));
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions'], $GLOBALS['__test_hooks']);
	$GLOBALS['__test_config']      = array();
	$GLOBALS['config']['poller_id'] = $GLOBALS['__test_poller'] ?? 1;
	unset($GLOBALS['__test_poller']);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_DISPATCH_TEST_TABLES);
	}
});

function hmib_test_dispatch_apply(?string $want, int $id = 9001, int $poller_id = 1): ?string {
	$host = array('id' => $id, 'hostname' => 'h1', 'description' => 'one', 'poller_id' => $poller_id);

	return hmib_alarm_apply($host, 'cpu', '', $want, array('summary' => 'CPU "high" – 95%', 'value' => 95, 'threshold' => 90));
}

function hmib_test_dispatch_column(string $sql): array {
	return hmib_test_sql($sql)->fetchAll(PDO::FETCH_COLUMN);
}

it('delivers end to end through a stub alarmmanager_submit hook', function () {
	hmib_test_dispatch_apply('critical');
	$stored = json_decode(hmib_test_dispatch_column('SELECT payload FROM plugin_hmib_alarm_outbox')[0], true);

	expect(hmib_alarms_dispatch(2)['delivered'])->toBe(0);
	expect(hmib_alarms_dispatch(1)['delivered'])->toBe(1);
	expect($GLOBALS['__test_submit_in_txn'])->toBe(array(false));
	expect($GLOBALS['__test_submitted'])->toBe(array(array('contract_version' => 1, 'status' => 'unhandled', 'event' => $stored)));
	expect($stored['alarm_key'])->toBe('hmib:9001:cpu');
	expect(hmib_test_dispatch_column('SELECT state FROM plugin_hmib_alarm_outbox'))->toBe(array('delivered'));
	expect((int) hmib_test_dispatch_column('SELECT raise_delivered FROM plugin_hmib_alarms')[0])->toBe(1);

	// Nothing is sent twice.
	expect(hmib_alarms_dispatch(1)['delivered'])->toBe(0);
});

it('raises a new episode when a condition outlasts maintenance', function () {
	$in_maint = function () {
		return true;
	};
	$after = function () {
		return false;
	};

	hmib_test_dispatch_apply('critical');
	expect(hmib_alarms_dispatch(1, null, $in_maint)['suppressed'])->toBe(1);
	expect(hmib_test_dispatch_apply('critical'))->toBeNull();

	hmib_alarms_dispatch(1, null, $after);
	expect(hmib_test_dispatch_apply('critical'))->toBe('raised');
	expect(hmib_alarms_dispatch(1, null, $after)['delivered'])->toBe(1);
	expect($GLOBALS['__test_submitted'][0]['event']['episode_id'])->toBe('2');
});

it('suppresses the recovery of a raise that maintenance swallowed, and prunes old rows', function () {
	hmib_test_dispatch_apply('critical');
	hmib_alarms_dispatch(1, null, function () {
		return true;
	});
	hmib_test_dispatch_apply(null);

	expect(hmib_alarms_dispatch(1, null, function () {
		return false;
	})['suppressed'])->toBe(1);
	expect($GLOBALS['__test_submitted'])->toBe(array());

	hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET updated = NOW() - INTERVAL 31 DAY WHERE transition = \'raised\'');
	hmib_alarms_prune(30);
	expect(hmib_test_dispatch_column('SELECT transition FROM plugin_hmib_alarm_outbox'))->toBe(array('recovered'));
	expect(hmib_test_dispatch_column('SELECT COUNT(*) FROM plugin_hmib_alarms'))->toEqual(array(1));
});

it('shows a reboot as suppressed only while its latest occurrence was', function () {
	$host       = array('id' => 9001, 'hostname' => 'h1', 'description' => 'one', 'poller_id' => 1);
	$suppressed = function (): int {
		return (int) hmib_test_dispatch_column("SELECT suppressed FROM plugin_hmib_alarms WHERE kind = 'device_reboot'")[0];
	};

	hmib_alarm_occurrence($host, 'device_reboot', 'warning', array('summary' => 'rebooted in maintenance'));
	expect(hmib_alarms_dispatch(1, null, fn () => true)['suppressed'])->toBe(1);
	expect($suppressed())->toBe(1);

	hmib_alarm_occurrence($host, 'device_reboot', 'warning', array('summary' => 'rebooted'));
	expect(hmib_alarms_dispatch(1, null, fn () => false)['delivered'])->toBe(1);
	expect($suppressed())->toBe(0);
});

it('re-arms main-sent and poller 0 alarms, even after their rows aged past retention', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9002, 'h2', 'two', 0), (9003, 'h3', 'three', 2)");
	hmib_test_dispatch_apply('critical', 9002, 0);
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';
	hmib_test_dispatch_apply('critical', 9003, 2);
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';

	expect(hmib_alarms_dispatch(1, null, fn () => true)['suppressed'])->toBe(2);
	hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET updated = NOW() - INTERVAL 31 DAY');
	hmib_alarms_prune(30);
	hmib_alarms_dispatch(1, null, fn () => false);

	expect(hmib_test_dispatch_column('SELECT status FROM plugin_hmib_alarms ORDER BY host_id'))->toBe(array('cleared', 'cleared'));
});

it('keeps the raise of an open or unsent alarm when pruning', function () {
	hmib_test_dispatch_apply('critical');
	hmib_alarms_dispatch(1, null, fn () => false);
	hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET updated = NOW() - INTERVAL 31 DAY');

	hmib_alarms_prune(30);
	expect(hmib_test_dispatch_column('SELECT transition FROM plugin_hmib_alarm_outbox'))->toBe(array('raised'));

	hmib_test_dispatch_apply(null);
	hmib_alarms_prune(30);
	expect(hmib_test_dispatch_column('SELECT transition FROM plugin_hmib_alarm_outbox ORDER BY id'))->toBe(array('raised', 'recovered'));
});

it('closes the alarms of a deleted device and sends their recovery', function () {
	hmib_test_dispatch_apply('critical');
	expect(hmib_alarms_dispatch(1, null, fn () => false)['delivered'])->toBe(1);
	expect(hmib_alarms_close_removed())->toBe(0);

	hmib_test_sql('DELETE FROM host WHERE id = 9001');

	expect(hmib_alarms_close_removed())->toBe(1);
	expect(hmib_test_dispatch_column('SELECT status FROM plugin_hmib_alarms'))->toBe(array('cleared'));
	expect(hmib_alarms_dispatch(1, null, fn () => false)['delivered'])->toBe(1);

	$event = $GLOBALS['__test_submitted'][1]['event'];
	expect($event['transition'])->toBe('recovered');
	expect($event['details'])->toBe('device removed');
	expect($event['collector_id'])->toBe(1);
});

/** A submit that fails until $GLOBALS['__test_submit_ok'] is set. */
function hmib_test_flaky_submit(array $event): array {
	$GLOBALS['__test_sent'][] = array($event['transition'], $event['collector_id'], $event['sequence']);

	return array('status' => empty($GLOBALS['__test_submit_ok']) ? 'failed' : 'accepted', 'error' => 'storage_failure');
}

it('keeps the transitions of an alarm with the collector that raised it', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9003, 'h3', 'three', 3)");
	$GLOBALS['__test_sent']      = array();
	$GLOBALS['__test_submit_ok'] = false;

	// Raised by main with the setting off, recovered once the remote collects again.
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';
	hmib_test_dispatch_apply('critical', 9003, 3);
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	hmib_test_dispatch_apply(null, 9003, 3);

	expect(hmib_test_dispatch_column('SELECT poller_id FROM plugin_hmib_alarm_outbox ORDER BY id'))->toEqual(array(1, 1));
	expect(array_sum(hmib_alarms_dispatch(3, 'hmib_test_flaky_submit', fn () => false)))->toBe(0);

	// Main sends both, the recovery only after its raise.
	hmib_alarms_dispatch(1, 'hmib_test_flaky_submit', fn () => false);
	$GLOBALS['__test_submit_ok'] = true;
	hmib_alarms_dispatch(1, 'hmib_test_flaky_submit', fn () => false);

	expect($GLOBALS['__test_sent'])->toBe(array(array('raised', 1, 1), array('raised', 1, 1), array('recovered', 1, 2)));

	// The next episode, raised by the remote, stays the remote's even when main recovers it.
	$GLOBALS['__test_sent'] = array();
	hmib_test_dispatch_apply('critical', 9003, 3);
	$GLOBALS['__test_config']['hmib_remote_collection'] = '';
	hmib_test_dispatch_apply(null, 9003, 3);
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';

	expect(hmib_alarms_dispatch(1, 'hmib_test_flaky_submit', fn () => false)['delivered'])->toBe(0);
	expect(hmib_alarms_dispatch(3, 'hmib_test_flaky_submit', fn () => false)['delivered'])->toBe(2);
	expect($GLOBALS['__test_sent'])->toBe(array(array('raised', 3, 3), array('recovered', 3, 4)));
});

it('recovers a remote-raised alarm of a deleted device through that remote', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9003, 'h3', 'three', 3)");
	hmib_test_dispatch_apply('critical', 9003, 3);
	expect(hmib_alarms_dispatch(3, null, fn () => false)['delivered'])->toBe(1);

	// Core only marks a remote's device deleted, and purges the row later.
	hmib_test_sql("UPDATE host SET deleted = 'on' WHERE id = 9003");

	$GLOBALS['config']['poller_id'] = 3;
	expect(hmib_alarms_close_removed())->toBe(1);
	$GLOBALS['config']['poller_id'] = 1;

	expect(hmib_alarms_dispatch(1, null, fn () => false)['delivered'])->toBe(0);
	expect(hmib_alarms_dispatch(3, null, fn () => false)['delivered'])->toBe(1);

	$event = $GLOBALS['__test_submitted'][1]['event'];

	// Alarm Manager checks ownership epochs only for its cacti_device source.
	expect($event['transition'])->toBe('recovered');
	expect($event['collector_id'])->toBe(3);
	expect($event['context'])->not->toHaveKey('ownership_epoch');
});

function hmib_test_raised_hosts(): array {
	return array_map('intval', hmib_test_dispatch_column("SELECT host_id FROM plugin_hmib_alarms WHERE status = 'raised' ORDER BY host_id"));
}

it('leaves the alarms of a remote\'s Devices to that remote', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9003, 'h3', 'three', 3)");

	foreach (array(9001 => 1, 9003 => 3) as $id => $poller_id) {
		hmib_alarm_apply(array('id' => $id, 'hostname' => 'h', 'description' => 'd', 'poller_id' => $poller_id), 'process_missing', '5', 'critical', array('summary' => 'gone'));
	}

	hmib_watch_rule_removed(5);
	expect(hmib_test_raised_hosts())->toBe(array(9003));

	$GLOBALS['config']['poller_id'] = 3;
	hmib_watch_rule_removed(5);
	expect(hmib_test_raised_hosts())->toBe(array());
});

it('closes a deleted Device\'s alarms from its own collector', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9003, 'h3', 'three', 3)");
	hmib_test_dispatch_apply('critical', 9003, 3);
	hmib_test_sql("UPDATE host SET deleted = 'on' WHERE id = 9003");

	expect(hmib_alarms_close_removed())->toBe(0);

	$GLOBALS['config']['poller_id'] = 3;
	expect(hmib_alarms_close_removed())->toBe(1);

	// A cut-off remote may not have the host row yet, so only main closes on a missing one.
	$GLOBALS['config']['poller_id'] = 1;
	hmib_test_dispatch_apply('critical', 9003, 3);
	hmib_test_sql('DELETE FROM host WHERE id = 9003');

	$GLOBALS['config']['poller_id'] = 3;
	expect(hmib_alarms_close_removed())->toBe(0);

	$GLOBALS['config']['poller_id'] = 1;
	expect(hmib_alarms_close_removed())->toBe(1);
});

it('fails rows that only a remote which stopped running hmib can send', function () {
	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9003, 'h3', 'three', 3), (9004, 'h4', 'four', 4)");
	$GLOBALS['__test_config'] += array('poller_interval' => '60', 'hmib_poller_heartbeat_3' => (string) time());
	$GLOBALS['__test_cacti_log'] = array();

	hmib_test_dispatch_apply('critical', 9003, 3);
	hmib_test_dispatch_apply('critical', 9004, 4);
	hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET created = NOW() - INTERVAL 25 HOUR');
	hmib_test_dispatch_apply(null, 9004, 4);

	expect(hmib_alarms_fail_orphans())->toBe(1);

	// The active remote still sends its own; the dead one's newer row waits for its day.
	expect(hmib_test_dispatch_column('SELECT CONCAT(poller_id, ":", transition, ":", state) FROM plugin_hmib_alarm_outbox ORDER BY id'))
		->toBe(array('3:raised:pending', '4:raised:failed', '4:recovered:pending'));
	expect(preg_grep('/Data Collector 4/', $GLOBALS['__test_cacti_log']))->toHaveCount(1);
});
