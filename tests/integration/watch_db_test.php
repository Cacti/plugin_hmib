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

const HMIB_WATCH_TEST_TABLES = array('host', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_hrSWRun_events', 'plugin_hmib_watch', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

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

it('sends nothing for a rule with notifications off, except the recovery of an alarm already sent', function () {
	hmib_fx_host(9001, 'one');
	hmib_test_watch_insert(1, 0, 0);
	hmib_test_watch_insert(2, 0, 0);
	hmib_test_sql("UPDATE plugin_hmib_watch SET notify = '' WHERE id = 2");

	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	$sent = array();
	$send = function () use (&$sent) {
		hmib_alarms_dispatch(1, function (array $event) use (&$sent) {
			$sent[] = $event['alarm_key'] . ' ' . $event['transition'];

			return array('status' => 'accepted');
		}, fn () => false);
	};
	$apply = fn (string $kind, string $rule, ?string $want) => hmib_alarm_apply($host, $kind, $rule, $want, array('summary' => 's'));

	$apply('process_missing', '1', 'major');
	$apply('process_missing', '2', 'major');
	$apply('memory_growth', '2', 'major');
	// an alarm of another kind whose subject is the id of the rule
	$apply('storage', '2', 'major');
	$send();
	expect($sent)->toBe(array('hmib:9001:process_missing:1 raised', 'hmib:9001:storage:2 raised'));
	expect(hmib_test_sql("SELECT status FROM plugin_hmib_alarms WHERE kind = 'memory_growth'")->fetchColumn())->toBe('raised');

	// Rule 1 is turned off once its alarm was sent; rule 2 is deleted, so nothing marks it any more.
	$sent = array();
	hmib_test_sql("UPDATE plugin_hmib_watch SET notify = '' WHERE id = 1");
	hmib_test_sql('DELETE FROM plugin_hmib_watch WHERE id = 2');
	hmib_watch_rule_removed(2);
	$apply('process_missing', '1', null);
	$send();
	expect($sent)->toBe(array('hmib:9001:process_missing:1 recovered'));

	// Turned on again while open: its update is sent, so its recovery is too.
	$sent = array();
	$apply('process_missing', '1', 'major');
	$send();
	hmib_test_sql("UPDATE plugin_hmib_watch SET notify = 'on' WHERE id = 1");
	$apply('process_missing', '1', 'critical');
	$send();
	$apply('process_missing', '1', null);
	$send();
	expect($sent)->toBe(array('hmib:9001:process_missing:1 updated', 'hmib:9001:process_missing:1 recovered'));
});

it('keeps pending watch events muted when deleting a rule but recovers an earlier delivery', function () {
	hmib_fx_host(9001, 'one');
	hmib_test_watch_insert(1, 0, 0);
	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	$apply = fn (string $kind, string $severity) => hmib_alarm_apply($host, $kind, '1', $severity, array('summary' => 's'));
	$send = fn () => hmib_alarms_dispatch(1, fn () => array('status' => 'accepted'), fn () => false);

	$apply('process_missing', 'major');
	$send();
	hmib_test_sql("UPDATE plugin_hmib_watch SET notify = '' WHERE id = 1");
	$apply('process_missing', 'critical');
	$apply('memory_growth', 'major');
	$apply('storage', 'major');
	expect(hmib_watch_delete(hmib_test_sql('SELECT * FROM plugin_hmib_watch WHERE id = 1')->fetch(PDO::FETCH_ASSOC)))->toBeTrue();
	$send();

	$events = hmib_test_sql("SELECT CONCAT(a.kind, ':', o.transition, ':', o.state) FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id ORDER BY o.id")->fetchAll(PDO::FETCH_COLUMN);
	expect($events)->toEqualCanonicalizing(array(
		'process_missing:raised:delivered',
		'process_missing:updated:skipped',
		'process_missing:recovered:delivered',
		'memory_growth:raised:skipped',
		'memory_growth:recovered:skipped',
		'storage:raised:delivered',
	));
});

it('emails alarms while Alarm Manager is not enabled, and their recovery also after that', function () {
	hmib_fx_host(9001, 'one');
	$host  = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	$apply = fn (string $subject, ?string $want) => hmib_alarm_apply($host, 'storage', $subject, $want, array('summary' => 'disk ' . $subject));
	$send  = fn () => hmib_alarms_dispatch(1, fn () => array('status' => 'accepted'), fn () => false);
	$state = fn () => hmib_test_sql('SELECT state FROM plugin_hmib_alarm_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

	try {
		// Alarm Manager has disk a open before it is disabled.
		$apply('a', 'major');
		$send();
		$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
		$GLOBALS['__test_config']['hmib_alert_email'] = 'bad@example.com, ops@example.com';
		$GLOBALS['__test_format_i18n'] = true;
		$GLOBALS['__test_mails'] = array();
		$GLOBALS['__test_mail_errors'] = array('bad@example.com' => 'refused', 'ops@example.com' => 'down');

		$apply('a', null);
		$apply('b', 'major');
		$apply('c', 'major');
		expect($send()['retry'])->toBe(2);
		// disk c is not tried once the mail of disk b failed
		expect(array_column($GLOBALS['__test_mails'], 1))->toBe(array('Host MIB major: disk b', 'Host MIB major: disk b'));
		expect($state())->toBe(array('delivered', 'pending', 'pending', 'pending'));

		// One accepted address is enough.
		unset($GLOBALS['__test_mail_errors']['ops@example.com']);
		expect($send()['delivered'])->toBe(2);
		expect($state())->toBe(array('delivered', 'pending', 'emailed', 'emailed'));
		expect(end($GLOBALS['__test_mails'])[2])->toContain('disk c')->toContain('one (h)')->toContain('Severity: major');

		$GLOBALS['__test_disabled_plugins'] = array();
		$GLOBALS['__test_mails']            = array();
		$apply('b', null);
		$send();
		expect($state())->toBe(array('delivered', 'delivered', 'emailed', 'emailed', 'emailed'));
		expect(array_column($GLOBALS['__test_mails'], 1))->toBe(array('Host MIB recovered: disk b', 'Host MIB recovered: disk b'));
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_mails'], $GLOBALS['__test_mail_errors'], $GLOBALS['__test_format_i18n']);
	}
});

it('sends a recovery only where the alarm was sent, whichever of its events that was', function () {
	hmib_fx_host(9001, 'one');
	$host  = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	$apply = fn (string $subject, ?string $want) => hmib_alarm_apply($host, 'storage', $subject, $want, array('summary' => 'disk ' . $subject));
	$send  = fn () => hmib_alarms_dispatch(1, fn () => array('status' => 'accepted'), fn () => false);
	$state = fn (string $subject) => hmib_test_sql('SELECT o.state FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id WHERE a.subject = ? ORDER BY o.id', array($subject))->fetchAll(PDO::FETCH_COLUMN);
	$am    = function (bool $on) {
		$GLOBALS['__test_disabled_plugins'] = $on ? array() : array('alarmmanager');
	};

	try {
		$GLOBALS['__test_mails'] = $GLOBALS['__test_mail_errors'] = array();

		// The mail server is down for a day: nobody heard of disk a.
		$am(false);
		$GLOBALS['__test_config']['hmib_alert_email'] = 'ops@example.com';
		$GLOBALS['__test_mail_errors'] = array('ops@example.com' => 'down');
		$apply('a', 'major');
		hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET created = NOW() - INTERVAL 2 DAY');
		$send();
		$GLOBALS['__test_mails'] = $GLOBALS['__test_mail_errors'] = array();
		$apply('a', null);
		$send();
		expect($state('a'))->toBe(array('failed', 'skipped'));
		expect($GLOBALS['__test_mails'])->toBe(array());

		// Raises nobody was told of; the update of disk b is emailed, that of disk c goes to Alarm Manager.
		$GLOBALS['__test_config']['hmib_alert_email'] = '';
		$apply('b', 'major');
		$apply('c', 'major');
		$send();
		$GLOBALS['__test_config']['hmib_alert_email'] = 'ops@example.com';
		$apply('b', 'critical');
		$send();
		$am(true);
		$apply('c', 'critical');
		$send();

		// Retention must not drop the updates that tell where the open alarms went.
		hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET updated = NOW() - INTERVAL 60 DAY');
		hmib_alarms_prune(30);

		$apply('b', null);
		$send();
		expect($state('b'))->toBe(array('skipped', 'emailed', 'emailed'));

		$am(false);
		$apply('c', null);
		$send();
		expect($state('c'))->toBe(array('skipped', 'delivered', 'pending'));

		$am(true);
		$send();
		expect($state('c'))->toBe(array('skipped', 'delivered', 'delivered'));
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_mails'], $GLOBALS['__test_mail_errors']);
	}
});

it('emails a rule to its own addresses, and a failure there does not hold up other rules', function () {
	hmib_fx_host(9001, 'one');
	hmib_test_watch_insert(1, 0, 0);
	hmib_test_watch_insert(2, 0, 0);
	hmib_test_sql("UPDATE plugin_hmib_watch SET email = 'web@example.com' WHERE id = 1");
	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);

	try {
		$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
		$GLOBALS['__test_config']['hmib_alert_email'] = 'ops@example.com';
		$GLOBALS['__test_mails'] = array();
		$GLOBALS['__test_mail_errors'] = array('web@example.com' => 'refused');

		foreach (array('1', '2') as $rule) {
			hmib_alarm_apply($host, 'process_missing', $rule, 'major', array('summary' => 's'));
		}

		$counts = hmib_alarms_dispatch(1, null, fn () => false);
		expect(array_column($GLOBALS['__test_mails'], 0))->toBe(array('web@example.com', 'ops@example.com'));
		expect(array($counts['retry'], $counts['delivered']))->toBe(array(1, 1));
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_mails'], $GLOBALS['__test_mail_errors']);
	}
});

it('expires all overdue alarms for a failing list after one mail attempt', function () {
	hmib_fx_host(9001, 'one');
	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);

	try {
		$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
		$GLOBALS['__test_config']['hmib_alert_email'] = 'ops@example.com';
		$GLOBALS['__test_mails'] = array();
		$GLOBALS['__test_mail_errors'] = array('ops@example.com' => 'refused');

		foreach (array('a', 'b') as $subject) {
			hmib_alarm_apply($host, 'storage', $subject, 'major', array('summary' => 's'));
		}

		hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET created = NOW() - INTERVAL 25 HOUR, attempts = 2');
		hmib_alarm_apply($host, 'storage', 'c', 'major', array('summary' => 's'));
		$counts = hmib_alarms_dispatch(1, null, fn () => false);

		expect($GLOBALS['__test_mails'])->toHaveCount(1);
		expect($counts['failed'])->toBe(2);
		expect(hmib_test_sql("SELECT CONCAT(state, ':', attempts, ':', last_error) FROM plugin_hmib_alarm_outbox ORDER BY id")->fetchAll(PDO::FETCH_COLUMN))
			->toBe(array('failed:3:refused', 'failed:2:refused', 'pending:0:'));
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_mails'], $GLOBALS['__test_mail_errors']);
	}
});

it('emails the rest of an episode where its alarm went, also once the rule is gone or has other addresses', function () {
	hmib_fx_host(9001, 'one');
	hmib_test_watch_insert(1, 0, 0);
	hmib_test_watch_insert(2, 0, 0);
	hmib_test_sql("UPDATE plugin_hmib_watch SET email = 'web@example.com'");
	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	$send = fn () => hmib_alarms_dispatch(1, fn () => throw new RuntimeException('must not submit'), fn () => false);

	try {
		$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
		$GLOBALS['__test_config']['hmib_alert_email'] = '';
		$GLOBALS['__test_mails'] = array();

		foreach (array('1', '2') as $rule) {
			hmib_alarm_apply($host, 'process_missing', $rule, 'major', array('summary' => 's'));
		}

		$send();

		// Rule 1 is deleted and rule 2 gets other addresses, while Alarm Manager is back.
		hmib_test_sql('DELETE FROM plugin_hmib_watch WHERE id = 1');
		hmib_watch_rule_removed(1);
		hmib_test_sql("UPDATE plugin_hmib_watch SET email = 'other@example.com' WHERE id = 2");
		hmib_alarm_apply($host, 'process_missing', '2', null, array('summary' => 's'));
		$GLOBALS['__test_disabled_plugins'] = array();
		$send();

		expect(array_column($GLOBALS['__test_mails'], 0))->toBe(array_fill(0, 4, 'web@example.com'));
		expect(hmib_test_sql('SELECT CONCAT(state, " ", email) FROM plugin_hmib_alarm_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe(array_fill(0, 4, 'emailed web@example.com'));
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_mails']);
	}
});

/** One collection of the Device: its processes as name => pid, then its events and restart alarms. */
function hmib_test_restart_collect(int $time, array $processes) {
	hmib_test_sql('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9001');

	foreach ($processes as $name => $pid) {
		hmib_fx_process(9001, $pid, $name);
	}

	hmib_track_process_events(9001, $time);
	hmib_watch_restart_evaluate(array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1), hmib_watch_rules_for_host(9001, 0), $time);
}

/** A Device with one watch rule, changed as given. Returns the time of its first collection. */
function hmib_test_restart_rule(string $set): int {
	hmib_fx_host(9001, 'one');
	hmib_test_watch_insert(1, 0, 0);
	hmib_test_sql("UPDATE plugin_hmib_watch SET $set");

	return time() - 86400;
}

/** Five other processes, enough for a reboot to be told from a restart. */
function hmib_test_restart_others(int $pid): array {
	return array('a' => $pid, 'b' => $pid + 1, 'c' => $pid + 2, 'd' => $pid + 3, 'e' => $pid + 4);
}

/** The transitions of the restart alarm so far. */
function hmib_test_restart_sent(): array {
	return hmib_test_sql('SELECT transition FROM plugin_hmib_alarm_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
}

it('raises when a process restarts, keeps one alarm while it crashes and recovers once it is up long enough', function () {
	$t = hmib_test_restart_rule("restart_uptime = 900, restart_severity = 'critical'");

	hmib_test_restart_collect($t, array('nginx' => 10));
	hmib_test_restart_collect($t + 300, array('nginx' => 10));
	expect(hmib_test_restart_sent())->toBe(array());

	hmib_test_restart_collect($t + 7500, array('nginx' => 11));
	expect(hmib_test_restart_sent())->toBe(array('raised'));
	expect(hmib_test_sql('SELECT kind, severity, value, threshold FROM plugin_hmib_alarms')->fetchAll(PDO::FETCH_NUM))->toEqual(array(array('process_restart', 'critical', 0, 900)));
	expect(hmib_test_sql('SELECT summary FROM plugin_hmib_alarms')->fetchColumn())->toContain('restarted after running for');

	// again, then stopped, and back
	hmib_test_restart_collect($t + 7800, array('nginx' => 12));
	hmib_test_restart_collect($t + 8100, array('sshd' => 1));
	hmib_test_restart_collect($t + 9900, array('sshd' => 1));
	hmib_test_restart_collect($t + 10200, array('nginx' => 13));
	hmib_test_restart_collect($t + 10500, array('nginx' => 13));
	hmib_test_restart_collect($t + 10800, array('nginx' => 13));
	expect(hmib_test_restart_sent())->toBe(array('raised'));

	hmib_test_restart_collect($t + 11100, array('nginx' => 13));
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered'));

	hmib_test_restart_collect($t + 11700, array('nginx' => 13));
	expect(hmib_test_restart_sent())->toHaveCount(2);
});

it('raises for a process that starts for the first time, and not for a Device reboot', function () {
	$t = hmib_test_restart_rule('restart_uptime = 900');

	hmib_test_restart_collect($t, hmib_test_restart_others(100));
	hmib_test_restart_collect($t + 300, hmib_test_restart_others(100));
	hmib_test_restart_collect($t + 600, hmib_test_restart_others(100) + array('nginx' => 10));
	expect(hmib_test_restart_sent())->toBe(array('raised'));
	expect(hmib_test_sql('SELECT summary FROM plugin_hmib_alarms')->fetchColumn())->toContain('started less than');

	hmib_test_restart_collect($t + 900, hmib_test_restart_others(100) + array('nginx' => 10));
	hmib_test_restart_collect($t + 1800, hmib_test_restart_others(100) + array('nginx' => 10));
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered'));

	// a reboot, after which nginx comes up one collection later than the rest
	hmib_test_restart_collect($t + 9000, hmib_test_restart_others(200));
	hmib_test_restart_collect($t + 9300, hmib_test_restart_others(200) + array('nginx' => 20));

	foreach (array(9600, 9900, 10200, 10500) as $later) {
		hmib_test_restart_collect($t + $later, hmib_test_restart_others(200) + array('nginx' => 20));
	}

	expect(hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_hrSWRun_events WHERE event = 'reboot'")->fetchColumn())->toEqual(1);
	expect(hmib_test_restart_sent())->toHaveCount(2);

	// a restart after that is one again
	hmib_test_restart_collect($t + 10800, hmib_test_restart_others(200) + array('nginx' => 21));
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered', 'raised'));
});

it('counts the uptime from the collection that first saw the process', function () {
	$t = hmib_test_restart_rule('restart_uptime = 60');

	hmib_test_restart_collect($t, hmib_test_restart_others(100));
	hmib_test_restart_collect($t + 300, hmib_test_restart_others(100));
	hmib_test_restart_collect($t + 600, hmib_test_restart_others(100) + array('nginx' => 10));
	hmib_test_restart_collect($t + 900, hmib_test_restart_others(100) + array('nginx' => 10));
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered'));

	// first seen within the minimum uptime after a reboot, and up after it
	hmib_test_sql('UPDATE plugin_hmib_watch SET restart_uptime = 900');
	hmib_test_restart_collect($t + 9000, hmib_test_restart_others(200));
	hmib_test_restart_collect($t + 9600, hmib_test_restart_others(200) + array('nginx' => 20));
	hmib_test_restart_collect($t + 9900, hmib_test_restart_others(200) + array('nginx' => 20));
	hmib_test_restart_collect($t + 10200, hmib_test_restart_others(200) + array('nginx' => 20));

	expect(hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_hrSWRun_events WHERE event = 'reboot'")->fetchColumn())->toEqual(1);
	expect(hmib_test_restart_sent())->toHaveCount(2);
});

it('keeps the alarm of a wildcard rule while the process that restarted is gone', function () {
	$t = hmib_test_restart_rule("name = 'php*', match_type = 'wildcard', restart_uptime = 900");

	hmib_test_restart_collect($t, array('php-a' => 1, 'php-b' => 2));
	hmib_test_restart_collect($t + 300, array('php-a' => 1, 'php-b' => 2));
	hmib_test_restart_collect($t + 600, array('php-a' => 1, 'php-b' => 3));
	expect(hmib_test_restart_sent())->toBe(array('raised'));

	// php-a is healthy all along, php-b crashes, comes back and crashes again
	hmib_test_restart_collect($t + 900, array('php-a' => 1));
	hmib_test_restart_collect($t + 1200, array('php-a' => 1, 'php-b' => 4));
	hmib_test_restart_collect($t + 1500, array('php-a' => 1));
	hmib_test_restart_collect($t + 1800, array('php-a' => 1));
	expect(hmib_test_restart_sent())->toBe(array('raised'));

	// no start for the whole minimum uptime: it is over
	hmib_test_restart_collect($t + 2100, array('php-a' => 1));
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered'));
});

it('says how long the restarted process ran, not one whose name differs in case', function () {
	$t = hmib_test_restart_rule('restart_uptime = 900');

	hmib_test_restart_collect($t, array('sshd' => 1, 'NGINX' => 2));
	hmib_test_restart_collect($t + 300, array('sshd' => 1, 'NGINX' => 2));
	hmib_test_restart_collect($t + 7200, array('sshd' => 1));
	hmib_test_restart_collect($t + 7500, array('sshd' => 1, 'nginx' => 3));

	expect(hmib_test_restart_sent())->toBe(array('raised'));
	expect(hmib_test_sql('SELECT summary FROM plugin_hmib_alarms')->fetchColumn())->toContain('started less than');
});

it('evaluates restarts with the watch lists, and closes the alarm of a rule without a minimum uptime', function () {
	hmib_fx_host(9001, 'one');
	hmib_fx_process(9001, 11, 'nginx');
	hmib_test_watch_insert(1, 0, 0);
	hmib_test_sql('UPDATE plugin_hmib_watch SET restart_uptime = 900');
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWRun_state (host_id, name, pids, up, since, is_new) VALUES (9001, 'nginx', '11', 1, UNIX_TIMESTAMP(), 1)");

	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	hmib_watch_evaluate($host, 'ok');
	expect(hmib_test_restart_sent())->toBe(array('raised'));

	// with its notifications off the alarm shows, but is not sent
	hmib_test_sql("UPDATE plugin_hmib_watch SET notify = ''");
	hmib_alarms_dispatch(1, fn (array $event): array => array('status' => 'accepted'), fn () => false);
	expect(hmib_test_sql('SELECT state FROM plugin_hmib_alarm_outbox')->fetchColumn())->toBe('skipped');

	hmib_test_sql('UPDATE plugin_hmib_watch SET restart_uptime = 0');
	hmib_watch_evaluate($host, 'ok');
	expect(hmib_test_restart_sent())->toBe(array('raised', 'recovered'));
});
