<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for watch lists in includes/watch.php and the poller step in
 * checkHost() that evaluates them.
 */

require_once __DIR__ . '/../support/collectors.php';

beforeAll(function () {
	foreach (array('health', 'locks', 'events', 'alarms', 'watch') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}

	hmib_test_define_function('poller_hmib.php', 'checkHost');
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
	unset($GLOBALS['__hrswrun_status'], $GLOBALS['manual']);
});

function hmib_test_watch_rule(array $extra = array()): array {
	return $extra + array('id' => '7', 'name' => 'nginx', 'match_type' => 'exact', 'host_type_id' => '0', 'host_id' => '0',
		'min_count' => '1', 'severity' => 'major', 'enabled' => 'on', 'description' => 'web');
}

/** One rule, the given processes, and an alarm row that follows the UPDATEs made to it. */
function hmib_test_watch_mocks(array $rule, array &$processes) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array($rule));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT name FROM plugin_hmib_hrSWRun', function () use (&$processes) {
		return array_map(function ($name) {
			return array('name' => $name);
		}, $processes);
	});
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', function () {
		$row = array('id' => 1, 'alarm_key' => 'hmib:5:process_missing:7', 'host_id' => 5, 'kind' => 'process_missing',
			'status' => 'cleared', 'severity' => '', 'episode' => 0, 'sequence' => 0, 'streak' => 0, 'summary' => '');

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (str_starts_with($call['sql'], 'UPDATE plugin_hmib_alarms')) {
				list($row['status'], $row['severity'], $row['episode'], $row['sequence'], $row['streak']) = $call['params'];
			}
		}

		return $row;
	});
	// raised or with a streak, as the evaluation reads the rule's alarm
	hmib_test_mock_db('db_fetch_assoc_prepared', 'streak > 0', function () {
		$row = db_fetch_row_prepared('SELECT * FROM plugin_hmib_alarms WHERE alarm_key = ? FOR UPDATE', array('hmib:5:process_missing:7'));

		return $row['status'] === 'raised' || $row['streak'] > 0 ? array(array('subject' => '7')) : array();
	});
}

/** The payloads written to the outbox, in order. */
function hmib_test_watch_events(): array {
	$events = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'], 'INSERT INTO plugin_hmib_alarm_outbox')) {
			$events[] = json_decode($call['params'][4], true);
		}
	}

	return $events;
}

function hmib_test_watch_host(): array {
	return array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => 1);
}

it('matches exact names only', function () {
	$rule = hmib_test_watch_rule();

	expect(hmib_watch_matches('nginx', $rule))->toBeTrue();
	expect(hmib_watch_matches('Nginx', $rule))->toBeFalse();
	expect(hmib_watch_matches('nginx-debug', $rule))->toBeFalse();
	expect(hmib_watch_matches('java8', hmib_test_watch_rule(array('name' => 'java*'))))->toBeFalse();
});

it('matches wildcards and treats regex characters literally', function () {
	$wild = function (string $name) {
		return hmib_test_watch_rule(array('name' => $name, 'match_type' => 'wildcard'));
	};

	expect(hmib_watch_matches('java8', $wild('java*')))->toBeTrue();
	expect(hmib_watch_matches('java', $wild('java*')))->toBeTrue();
	expect(hmib_watch_matches('Java8', $wild('java*')))->toBeFalse();
	expect(hmib_watch_matches('xjava', $wild('java*')))->toBeFalse();
	expect(hmib_watch_matches('php-fpm7', $wild('php-fpm?')))->toBeTrue();
	expect(hmib_watch_matches('php-fpm', $wild('php-fpm?')))->toBeFalse();
	expect(hmib_watch_matches('a.b', $wild('a.b')))->toBeTrue();
	expect(hmib_watch_matches('axb', $wild('a.b')))->toBeFalse();
	expect(hmib_watch_matches('(sd-pam)', $wild('(sd-*)')))->toBeTrue();
	expect(hmib_watch_matches('g++-13', $wild('g++*')))->toBeTrue();
	expect(hmib_watch_matches("nginx\n", $wild('nginx')))->toBeFalse();
});

it('selects rules for any device, the OS type, or the device', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array(hmib_test_watch_rule()));

	expect(hmib_watch_rules_for_host(5, 3))->toBe(array(hmib_test_watch_rule()));

	$call = $GLOBALS['__test_db_calls'];
	hmib_watch_setup();

	expect($GLOBALS['__test_db_calls'][count($call)]['sql'])->toContain('plugin_hmib_watch')->toContain('ENGINE=InnoDB');
});

it('raises after two missed collections and recovers when back', function () {
	$processes = array('sshd');
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	expect(hmib_test_watch_events())->toBe(array());

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	expect(array_column(hmib_test_watch_events(), 'transition'))->toBe(array('raised'));

	$processes = array('sshd', 'nginx');
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	$events = hmib_test_watch_events();
	expect(array_column($events, 'transition'))->toBe(array('raised', 'recovered'));
	expect($events[0]['severity'])->toBe('major');
	expect($events[0]['alarm_key'])->toBe('hmib:5:process_missing:7');
	expect($events[0]['summary'])->toContain('required "%s" processes running');
	expect($events[0]['context']['metric_value'])->toBe('0');
	expect($events[0]['context']['rule_name'])->toBe('nginx');
});

it('does not raise for two misses with a good collection between them', function () {
	$processes = array('sshd');
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	$processes = array('sshd', 'nginx');
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	$processes = array('sshd');
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	expect(hmib_test_watch_events())->toBe(array());
});

it('writes no alarm when a read fails', function (string $fn, string $match) {
	$processes = array('sshd');
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'w.id IS NULL', array(array('kind' => 'process_missing', 'subject' => '9')));
	hmib_test_mock_db($fn, $match, false);
	$GLOBALS['__test_cacti_log'] = array();

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	// no alarm row is locked, created or updated, and nothing is closed
	expect(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return str_contains($sql, 'FOR UPDATE') || str_contains($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_contains($sql, 'LEFT JOIN host AS h');
	}))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(2);
})->with(array(
	'OS type'   => array('db_fetch_row_prepared', 'plugin_hmib_hrSystem'),
	'orphans'   => array('db_fetch_assoc_prepared', 'w.id IS NULL'),
	'rules'     => array('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch'),
	'processes' => array('db_fetch_assoc_prepared', 'SELECT name FROM plugin_hmib_hrSWRun'),
	'alarms'    => array('db_fetch_assoc_prepared', 'streak > 0'),
));

it('writes nothing for a rule that is met and has no alarm row', function () {
	$processes = array('nginx');
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array());
});

it('counts multiple instances against min_count', function () {
	$processes = array('nginx', 'nginx');
	hmib_test_watch_mocks(hmib_test_watch_rule(array('min_count' => '3')), $processes);

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	expect(hmib_test_watch_events()[0]['context']['metric_value'])->toBe('2');

	$processes[] = 'nginx';
	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	expect(array_column(hmib_test_watch_events(), 'transition'))->toBe(array('raised', 'recovered'));
});

it('skips watch evaluation when the process walk was not ok', function () {
	$processes = array('sshd');
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);

	foreach (array('failed', 'empty') as $outcome) {
		hmib_watch_evaluate(hmib_test_watch_host(), $outcome);
	}

	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('judges nothing when no process rows can be read', function () {
	$processes = array();
	hmib_test_watch_mocks(hmib_test_watch_rule(), $processes);

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');

	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'], 'plugin_hmib_alarms (') || str_starts_with($call['sql'], 'UPDATE');
	}))->toBe(array());
});

it('recovers alarms of rules that no longer apply to the Device, and of removed rules', function () {
	$closed = array();
	hmib_test_mock_db('db_fetch_assoc_prepared', 'w.id IS NULL', array(array('kind' => 'process_restart', 'subject' => '9')));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'LEFT JOIN host AS h', function ($sql, $params) use (&$closed) {
		$closed[] = $params;

		return array();
	});

	hmib_watch_evaluate(hmib_test_watch_host(), 'ok');
	hmib_watch_rule_removed(7);

	expect($closed)->toBe(array(array('process_restart', 5, '9'), array('process_missing', 'process_restart', 'memory_growth', 'memory_sustained', 'memory_repeated', 'memory_rapid', 'memory_baseline', '7')));
});

it('leaves a muted rule and its alarms intact if skipping queued events fails', function () {
	hmib_test_mock_db('db_execute_prepared', 'UPDATE plugin_hmib_alarm_outbox', false);
	expect(hmib_watch_delete(array('id' => 7, 'notify' => '')))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
});

it('keeps measurements if the rule could not be deleted', function () {
	hmib_test_mock_db('db_execute_prepared', 'DELETE FROM plugin_hmib_watch WHERE', false);
	expect(hmib_watch_delete(array('id' => 7, 'notify' => 'on')))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
});

it('judges how long the processes of a rule have been up', function (array $states, int $rebooted, ?bool $low) {
	$rows = array_map(fn ($state) => array_combine(array('name', 'up', 'since', 'is_new'), $state), $states);
	$rule = hmib_test_watch_rule(array('name' => 'php*', 'match_type' => 'wildcard', 'restart_uptime' => '900'));

	expect(hmib_watch_restart_judge($rows, $rule, $rebooted, 10000)['low'] ?? null)->toBe($low);
})->with(array(
	'just restarted'              => array(array(array('php', 1, 10000, 1)), 0, true),
	'up a little too short'       => array(array(array('php', 1, 9101, 1)), 0, true),
	'up long enough'              => array(array(array('php', 1, 9100, 1)), 0, false),
	'seen for the first time'     => array(array(array('php', 0, 10000, 1)), 0, true),
	'not noted when first seen'   => array(array(array('php', 0, 0, 1)), 0, true),
	'ran before hmib did'         => array(array(array('php', 1, 9900, 0)), 0, false),
	'one of two restarted'        => array(array(array('php-a', 1, 100, 1), array('php-b', 1, 9900, 1)), 0, true),
	'another process'             => array(array(array('nginx', 1, 10000, 1)), 0, null),
	'nothing runs'                => array(array(), 0, null),
	'started by a reboot'         => array(array(array('php', 1, 9900, 1)), 9900, null),
	'started late after a reboot' => array(array(array('php', 1, 9900, 1)), 9200, null),
	'restarted well after it'     => array(array(array('php', 1, 9900, 1)), 9000, true),
	'up again after a reboot'     => array(array(array('php', 1, 9000, 1)), 9000, false),
	'reboot and an old one'       => array(array(array('php-a', 1, 9900, 1), array('php-b', 1, 100, 1)), 9900, null),
));

it('reports the newest start of the processes that are not up long enough', function () {
	$rows = array_map(fn ($since) => array('name' => 'php-' . $since, 'up' => 1, 'since' => $since, 'is_new' => 1), array(9500, 9900, 9700, 100));

	expect(hmib_watch_restart_judge($rows, hmib_test_watch_rule(array('name' => 'php*', 'match_type' => 'wildcard', 'restart_uptime' => '900')), 0, 10000))
		->toBe(array('low' => true, 'name' => 'php-9900', 'uptime' => 100));
});

it('writes no restart alarm when a read fails', function (string $fn, string $match) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_hrSWRun_state', array(array('name' => 'nginx', 'up' => 1, 'since' => 10000, 'is_new' => 1)));
	hmib_test_mock_db($fn, $match, false);
	$GLOBALS['__test_cacti_log'] = array();

	hmib_watch_restart_evaluate(hmib_test_watch_host(), array(hmib_test_watch_rule(array('restart_uptime' => '900', 'restart_severity' => 'minor'))), 10000);

	expect(hmib_test_watch_events())->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
})->with(array(
	'state'  => array('db_fetch_assoc_prepared', 'plugin_hmib_hrSWRun_state'),
	'reboot' => array('db_fetch_row_prepared', "event = 'reboot'"),
	'alarms' => array('db_fetch_assoc_prepared', "kind = 'process_restart'"),
));

it('sends one reboot occurrence when the process events report a reboot', function () {
	$GLOBALS['__test_config']    = array('hmib_hrSWRun_freq' => '60');
	$GLOBALS['__hrswrun_status'] = 'ok';
	$GLOBALS['__collected']      = array();
	$GLOBALS['start']            = 1000000.0;
	$GLOBALS['seed']             = 77;
	$GLOBALS['key']              = '';
	$GLOBALS['forcerun']         = false;

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', hmib_test_watch_host());
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', array('id' => 1, 'alarm_key' => 'hmib:5:device_reboot', 'host_id' => 5,
		'kind' => 'device_reboot', 'status' => 'cleared', 'severity' => '', 'episode' => 0, 'sequence' => 0, 'streak' => 0, 'summary' => ''));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', array_map(function ($i) {
		return array('name' => 'svc' . $i, 'pids' => (string) $i, 'up' => '1', 'since' => '1', 'is_new' => '0');
	}, range(1, 5)));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'System Idle Process', array_map(function ($i) {
		return array('name' => 'svc' . $i, 'index' => (string) ($i + 100));
	}, range(1, 5)));

	// A Poll Now never alarms.
	$GLOBALS['manual'] = true;
	checkHost(5);
	expect(hmib_test_watch_events())->toBe(array());

	$GLOBALS['manual'] = false;
	checkHost(5);

	$events = hmib_test_watch_events();
	expect($events)->toHaveCount(1);
	expect($events[0]['transition'])->toBe('occurrence');
	expect($events[0]['severity'])->toBe('warning');
	expect($events[0]['summary'])->toContain('appears to have rebooted');
});

it('says that alerts go to Alarm Manager, by email or nowhere', function () {
	try {
		$GLOBALS['__test_disabled_plugins'] = array();
		expect(hmib_watch_notify_text('ops@example.com'))->toContain('sent to Alarm Manager')->toContain('alarmmanager_admin.php?section=rules')->not->toContain('emailed');

		$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
		$GLOBALS['__test_format_i18n']      = true;
		expect(hmib_watch_notify_text('"<b>"@example.com,b@example.com'))->toContain('emailed to')->toContain(', b@example.com')->not->toContain('<b>');
		expect(hmib_watch_notify_text(''))->toContain('not sent anywhere');
	} finally {
		$GLOBALS['__test_disabled_plugins'] = array();
		unset($GLOBALS['__test_format_i18n']);
	}
});
