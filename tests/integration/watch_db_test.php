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

const HMIB_WATCH_TEST_TABLES = array('host', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun', 'plugin_hmib_watch', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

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
