<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/alarms.php: the raise/update/recover rules, the
 * Alarm Manager event and the statements written for one alarm change.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/alarms.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_cacti_log'] = array();
	$GLOBALS['__test_config']   = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
});

afterAll(function () {
	$GLOBALS['__test_config'] = array();
});

function hmib_test_alarm_row(array $values = array()): array {
	return $values + array('id' => 7, 'host_id' => 3, 'alarm_key' => 'hmib:3:cpu', 'kind' => 'cpu', 'status' => 'cleared',
		'severity' => '', 'episode' => 0, 'sequence' => 0, 'streak' => 0, 'summary' => '', 'value' => null, 'threshold' => null);
}

function hmib_test_alarm_calls(string $needle): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($needle) {
		return strpos($call['sql'], $needle) !== false;
	}));
}

it('builds alarm keys with and without a subject', function () {
	expect(hmib_alarm_key(3, 'cpu'))->toBe('hmib:3:cpu');
	expect(hmib_alarm_key(3, 'storage', '31'))->toBe('hmib:3:storage:31');
});

it('raises only after the required streak', function () {
	$first = hmib_alarm_decide(null, 'major', 2);
	expect($first)->toBe(array('transition' => null, 'streak' => 1));

	$second = hmib_alarm_decide(array('status' => 'cleared', 'severity' => 'major', 'streak' => 1), 'major', 2);
	expect($second)->toBe(array('transition' => 'raised', 'streak' => 2));
});

it('sends updated when severity changes while raised', function () {
	$row = array('status' => 'raised', 'severity' => 'warning', 'streak' => 1);

	expect(hmib_alarm_decide($row, 'critical', 1)['transition'])->toBe('updated');
	expect(hmib_alarm_decide($row, 'warning', 1)['transition'])->toBeNull();
});

it('recovers on the first clear sample and resets the streak', function () {
	$row = array('status' => 'raised', 'severity' => 'major', 'streak' => 4);

	expect(hmib_alarm_decide($row, null, 2))->toBe(array('transition' => 'recovered', 'streak' => 0));
});

it('does nothing when clear and already cleared', function () {
	expect(hmib_alarm_decide(null, null, 1))->toBe(array('transition' => null, 'streak' => 0));
	expect(hmib_alarm_decide(array('status' => 'cleared', 'severity' => '', 'streak' => 1), null, 2))
		->toBe(array('transition' => null, 'streak' => 0));
});

it('records a reboot as a single occurrence', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row(array('alarm_key' => 'hmib:3:device_reboot', 'kind' => 'device_reboot', 'sequence' => 4, 'episode' => 4)));

	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', array(array('id' => '2')));

	hmib_alarm_occurrence(array('id' => 3, 'hostname' => 'h3', 'description' => 'three', 'poller_id' => 2), 'device_reboot', 'warning', array('summary' => 'h3 rebooted'));

	$outbox = hmib_test_alarm_calls('INSERT INTO plugin_hmib_alarm_outbox');
	expect($outbox)->toHaveCount(1);
	expect($outbox[0]['params'][2])->toBe(2);
	expect($outbox[0]['params'][3])->toBe('occurrence');

	$event = json_decode($outbox[0]['params'][4], true);
	expect($event['transition'])->toBe('occurrence');
	expect($event['severity'])->toBe('warning');
	expect($event['sequence'])->toBe(5);

	$update = hmib_test_alarm_calls('UPDATE plugin_hmib_alarms');
	expect($update[0]['params'][0])->toBe('cleared');
	expect($update[0]['params'][3])->toBe(5);
	expect($update[0]['params'][2])->toBe(4);
});

it('records occurrences for reboots only', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row());

	hmib_alarm_occurrence(array('id' => 3), 'cpu', 'warning', array());

	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('builds an event Alarm Manager accepts', function () {
	// Alarm Manager 1.0.1 includes/events.php, alarmmanager_validate_event().
	$required = array('event_id', 'source', 'source_instance', 'resource_id', 'alarm_key', 'episode_id', 'sequence', 'transition', 'severity', 'occurred_at', 'collector_id', 'device', 'summary', 'details', 'context');

	$alarm = array('alarm_key' => 'hmib:3:cpu', 'host_id' => '3', 'kind' => 'cpu', 'episode' => '2', 'sequence' => '6', 'severity' => 'critical');
	$host  = array('id' => '3', 'hostname' => 'h3', 'description' => str_repeat('é', 400));
	$event = hmib_alarm_event($alarm, 'recovered', $host, array('summary' => 'ok', 'value' => 12.5, 'threshold' => 90), 2, 1796000000);

	expect(array_keys($event))->toBe($required);
	expect($event['severity'])->toBe('clear');
	expect($event['sequence'])->toBeInt()->toBe(6);
	expect($event['episode_id'])->toBe('2');
	expect($event['collector_id'])->toBe(2);
	expect($event['source'])->toBe('hmib');
	expect($event['resource_id'])->toBe('device:3');
	expect($event['occurred_at'])->toBe('2026-11-30T00:53:20Z');
	expect($event['event_id'])->toBe(hash('sha256', '11111111-2222-4333-8444-555555555555|hmib:3:cpu|6'));
	expect($event['device']['id'])->toBe(3);
	expect(strlen($event['device']['description']))->toBeLessThanOrEqual(512);
	expect($event['context'])->toBe(array('rule_name' => '', 'rule_type' => 'hmib-cpu', 'metric' => '', 'metric_value' => '12.5', 'threshold' => '90'));
	expect(hmib_alarm_event($alarm, 'raised', $host, array(), 1, 1796000000)['severity'])->toBe('critical');
});

it('rolls back and logs once when the row cannot be locked or written', function () {
	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', 'major', array()))->toBeNull();

	expect(hmib_test_alarm_calls('ROLLBACK'))->toHaveCount(1);
	expect(hmib_test_alarm_calls('COMMIT'))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('writes nothing for a clear sample of an alarm never seen', function () {
	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', null, array()))->toBeNull();

	expect(hmib_test_alarm_calls('INSERT'))->toBe(array());
	expect(hmib_test_alarm_calls('UPDATE plugin_hmib_alarms'))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('creates the instance UUID without ever overwriting one', function () {
	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_config_writes'] = array();

	hmib_alarms_setup();

	$insert = hmib_test_alarm_calls('INSERT IGNORE INTO settings');
	expect($insert)->toHaveCount(1);
	expect($insert[0]['params'][0])->toMatch('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/');
	expect($GLOBALS['__test_config_writes'])->toBe(array());
});

it('puts the stored summary in a recovery that brings none', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row(array('status' => 'raised', 'severity' => 'major', 'summary' => 'CPU high on h3')));

	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', null, array()))->toBe('recovered');

	$event = json_decode(hmib_test_alarm_calls('INSERT INTO plugin_hmib_alarm_outbox')[0]['params'][4], true);
	expect($event['summary'])->toBe('CPU high on h3');
});

it('treats a failed row read as a failure, not as no alarm', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', false);

	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', null, array()))->toBeNull();

	expect(hmib_test_alarm_calls('ROLLBACK'))->toHaveCount(1);
	expect(hmib_test_alarm_calls('COMMIT'))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('creates the row with a statement that takes an exclusive lock', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row());

	hmib_alarm_apply(array('id' => 3), 'cpu', '', 'major', array());

	expect(hmib_test_alarm_calls('INTO plugin_hmib_alarms')[0]['sql'])->toContain('ON DUPLICATE KEY UPDATE id = id');
});

it('rolls the alarm back when its outbox row cannot be written', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row());
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_alarm_outbox', false);

	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', 'major', array()))->toBeNull();

	expect(hmib_test_alarm_calls('UPDATE plugin_hmib_alarms'))->toHaveCount(1);
	expect(hmib_test_alarm_calls('ROLLBACK'))->toHaveCount(1);
	expect(hmib_test_alarm_calls('COMMIT'))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('lets core retry no statement of the alarm transaction', function (bool $fails) {
	$seen = array();

	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', hmib_test_alarm_row(array('status' => 'raised', 'severity' => 'major')));
	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', array(array('id' => '2')));
	$GLOBALS['__test_config']['hmib_remote_collection'] = 'on';
	$GLOBALS['__test_db_error'] = 'Deadlock found';

	if ($fails) {
		hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_alarm_outbox', false);
	}

	foreach (array('db_execute', 'db_execute_prepared', 'db_fetch_row_prepared', 'db_fetch_cell_prepared', 'db_fetch_assoc') as $fn) {
		hmib_test_mock_db($fn, function ($sql, $params, $conn, $log) use (&$seen) {
			$seen[] = array(strtok($sql, " \n") . (str_contains($sql, 'FROM poller') ? ' poller' : ''), $log);

			return false;
		}, null);
	}

	expect(hmib_alarm_apply(array('id' => 3, 'poller_id' => 2), 'cpu', '', null, array()))->toBe($fails ? null : 'recovered');
	unset($GLOBALS['__test_db_error']);

	// With logging, core retries a deadlocked statement outside the transaction the server has rolled
	// back. START TRANSACTION keeps it, as it also lets core reconnect.
	$start = array_search(array('START', true), $seen, true);
	expect($start)->toBeInt();
	expect(array_slice($seen, $start + 1))->toBe(array_map(fn ($verb) => array($verb, false),
		array('SELECT', 'UPDATE', 'SELECT', 'INSERT', $fails ? 'ROLLBACK' : 'COMMIT')));
	expect($GLOBALS['__test_cacti_log'])->toBe($fails ? array('ERROR: Unable to store alarm hmib:3:cpu: Deadlock found') : array());
})->with(array('stored' => array(false), 'refused' => array(true)));

it('keeps a safe subject and hashes one Alarm Manager would reject', function (string $subject) {
	$key = hmib_alarm_key(3, 'storage', $subject);

	expect($key)->toMatch('#\A[A-Za-z0-9_.:@/-]+\z#');
	expect(strlen($key))->toBeLessThanOrEqual(191);
	expect($key)->toEndWith('.' . substr(sha1($subject), 0, 8));
	// Passing the stored subject back, as hmib_alarms_close() does, finds the same alarm.
	expect(hmib_alarm_key(3, 'storage', hmib_alarm_subject($subject)))->toBe($key);
	expect(strlen(hmib_alarm_subject($subject)))->toBeLessThanOrEqual(64);
})->with(array(
	'windows volume' => 'C:\\ Label:Data  Serial Number 1a2b',
	'too long'       => '/var/lib/docker/' . str_repeat('a', 300),
	'non-ascii'      => '/mnt/données',
));

it('leaves a subject in the allowed characters alone', function () {
	expect(hmib_alarm_key(3, 'storage', '/var/lib/docker'))->toBe('hmib:3:storage:/var/lib/docker');
	expect(hmib_alarm_key(3, 'storage', 'C:\\'))->not->toBe(hmib_alarm_key(3, 'storage', 'C: '));
});

it('refuses a severity Alarm Manager does not know', function () {
	expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', 'urgent', array()))->toBeNull();
	hmib_alarm_occurrence(array('id' => 3), 'device_reboot', 'clear', array());

	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(2);
});

it('finds an open transaction on the Cacti connection without asking the server', function () {
	$GLOBALS['database_sessions'] = array('::' => new class () {
		public function inTransaction(): bool {
			return true;
		}
	});

	try {
		expect(hmib_alarm_apply(array('id' => 3), 'cpu', '', 'major', array()))->toBeNull();
	} finally {
		unset($GLOBALS['database_sessions']);
	}

	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('asks for @@in_transaction only on MariaDB', function (string $version, bool $asks) {
	$queries = array();

	hmib_test_mock_db('db_fetch_cell', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return false;
	}, false);
	hmib_test_mock_db('db_fetch_cell', 'SELECT VERSION()', $version);

	hmib_alarm_apply(array('id' => 3), 'cpu', '', null, array());

	expect(in_array('SELECT @@in_transaction', $queries, true))->toBe($asks);
})->with(array(
	'mysql'   => array('8.0.36', false),
	'mariadb' => array('10.11.6-MariaDB-0ubuntu', true),
));

it('closes nothing when the open alarms cannot be read', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarms', false);

	expect(hmib_alarms_close(array('cpu'), 'gone'))->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toHaveCount(0);
});

it('uses the Cacti count wrapper', function () {
	expect(preg_match('/(?<![\w_])count\(/', plugin_test_read_source('includes/alarms.php')))->toBe(0);
});

it('adds the outbox alarm_id index to a table that lacks it, and only then', function (array $indexes, int $alters) {
	$GLOBALS['__test_indexes'] = $indexes;

	try {
		hmib_alarms_setup();
	} finally {
		unset($GLOBALS['__test_indexes']);
	}

	expect(hmib_test_alarm_calls('ALTER TABLE `plugin_hmib_alarm_outbox` ADD INDEX `alarm_id` (`alarm_id`, `id`)'))->toHaveCount($alters);
	expect(hmib_test_alarm_calls('CREATE TABLE IF NOT EXISTS `plugin_hmib_alarm_outbox`')[0]['sql'])->toContain('INDEX `alarm_id` (`alarm_id`, `id`)');
})->with(array(
	'missing' => array(array(), 1),
	'present' => array(array('plugin_hmib_alarm_outbox.alarm_id'), 0),
));
