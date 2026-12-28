<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Replays memory readings of watched processes through
 * hmib_watch_memory_evaluate() against MariaDB, with the time of each reading
 * given, so that days of growth take no longer than minutes of it.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_WATCH_MEMORY_TEST_TABLES = array('host', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_hrSWRun', 'plugin_hmib_watch',
	'plugin_hmib_watch_memory', 'plugin_hmib_watch_history', 'plugin_hmib_watch_breaches', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

// Any whole day will do.
const HMIB_T0 = 1700006400;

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
	$GLOBALS['__test_config'] = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555', 'hmib_hrSWRunPerf_freq' => '60', 'poller_interval' => '60');
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_WATCH_MEMORY_TEST_TABLES);
	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);

	hmib_fx_host(9001, 'one');
	hmib_fx_system(9001, 0, 'Linux', '.1.3');
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_config'] = array();
	unset($GLOBALS['__test_format_i18n']);

	if (isset($GLOBALS['__hmib_config_restore'])) {
		$GLOBALS['config'] = $GLOBALS['__hmib_config_restore'];
		unset($GLOBALS['__hmib_config_restore']);
	}

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_WATCH_MEMORY_TEST_TABLES);
	}
});

/** Adds rule 1, for nginx on any Device. */
function hmib_test_memory_insert(array $values) {
	$values += array('id' => 1, 'name' => 'nginx', 'enabled' => 'on');

	hmib_test_sql('INSERT INTO plugin_hmib_watch (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
}

/** One collection at a time after HMIB_T0 that finds these nginx processes: pid => MB. */
function hmib_test_memory_collect(int $after, array $processes, string $outcome = 'ok') {
	hmib_test_sql('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9001');

	foreach ($processes as $pid => $mb) {
		hmib_fx_process(9001, $pid, 'nginx', array('memory' => (int) round($mb * 1024)));
	}

	hmib_watch_memory_evaluate(array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1), array('hrSWRunPerf' => $outcome), HMIB_T0 + $after);
}

/** A collection every $step seconds from $from up to and with $to, with the MB that $mb gives for each. */
function hmib_test_memory_replay(int $from, int $to, int $step, callable $mb, int $pid = 10) {
	for ($at = $from; $at <= $to; $at += $step) {
		hmib_test_memory_collect($at, array($pid => $mb($at)));
	}
}

/** The transitions written so far, as kind:transition. */
function hmib_test_memory_transitions(): array {
	return hmib_test_sql("SELECT CONCAT(a.kind, ':', o.transition) FROM plugin_hmib_alarm_outbox AS o INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id ORDER BY o.id")->fetchAll(PDO::FETCH_COLUMN);
}

function hmib_test_memory_alarm(): array {
	return hmib_test_sql('SELECT * FROM plugin_hmib_alarms ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
}

function hmib_test_memory_count(string $table): int {
	return (int) hmib_test_sql("SELECT COUNT(*) FROM $table")->fetchColumn();
}

it('raises sustained use only after the whole time without a break, and recovers below the clear level', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 600, 'sustained_severity' => 'critical'));

	hmib_test_memory_replay(0, 300, 60, fn () => 150);
	hmib_test_memory_collect(360, array(10 => 100)); // at the limit is not over it
	hmib_test_memory_replay(420, 960, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(1020, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	$alarm = hmib_test_memory_alarm();
	expect(array($alarm['severity'], $alarm['subject'], (float) $alarm['value'], (float) $alarm['threshold']))->toBe(array('critical', '1', 150.0, 100.0));

	// between 90% and 100% of the limit it stays open
	hmib_test_memory_collect(1080, array(10 => 95));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_test_memory_collect(1140, array(10 => 90));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('starts the sustained time again after a gap, but not after a few missed collections', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 600));

	// 2 missed collections are allowed
	foreach (array(0, 180, 360, 540) as $at) {
		hmib_test_memory_collect($at, array(10 => 150));
	}

	hmib_test_memory_collect(560, array(), 'failed');
	hmib_test_memory_collect(900, array(10 => 150));
	hmib_test_memory_collect(1080, array(10 => 150));
	hmib_test_memory_collect(1260, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(1440, array(10 => 150));
	hmib_test_memory_collect(1500, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
});

it('raises repeated use at the set number of breaches within the window', function () {
	hmib_test_memory_insert(array('repeated_mb' => 100, 'repeated_count' => 3, 'repeated_window' => 3600));

	hmib_test_memory_replay(0, 3600, 600, fn (int $at) => in_array($at, array(0, 1200, 3600), true) ? 150 : 50);
	// the breach at 0 is an hour old by 3600, so there were two
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(4200, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_repeated:raised'));
	expect(hmib_test_memory_alarm()['severity'])->toBe('minor');
	expect((int) hmib_test_memory_alarm()['value'])->toBe(3);

	hmib_test_memory_collect(4800, array(10 => 50));
	expect(hmib_test_memory_transitions())->toBe(array('memory_repeated:raised', 'memory_repeated:recovered'));
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(2);
});

it('measures all processes together and names them as such', function () {
	$GLOBALS['__test_format_i18n'] = true;

	hmib_test_memory_insert(array('memory_measure' => 'total', 'sustained_mb' => 100, 'sustained_time' => 60, 'repeated_mb' => 100, 'repeated_count' => 2, 'repeated_window' => 3600));

	hmib_test_memory_collect(0, array(10 => 60, 11 => 60));
	hmib_test_memory_collect(60, array(10 => 60, 11 => 60));

	expect(hmib_test_sql('SELECT summary FROM plugin_hmib_alarms ORDER BY kind')->fetchAll(PDO::FETCH_COLUMN))->toBe(array(
		'one: memory of all 2 nginx processes was over 100 MB 2 times in 1h, now 120 MB',
		'one: memory of all 2 nginx processes is 120 MB, limit 100 MB for 1m',
	));
});

it('raises a slow leak over days, and not before the whole period has passed', function () {
	hmib_test_memory_insert(array('growth_percent' => 20, 'growth_min_mb' => 50, 'growth_period' => 14 * 86400));

	// 400 MB plus 10 MB a day: 13 days between the averaged days are 130 MB, 32%
	hmib_test_memory_replay(0, 14 * 86400 - 3600, 3600, fn (int $at) => 400 + 10 * $at / 86400);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(14 * 86400, array(10 => 540));
	expect(hmib_test_memory_transitions())->toBe(array('memory_growth:raised'));

	$alarm = hmib_test_memory_alarm();
	expect($alarm['severity'])->toBe('warning');
	expect(round((float) $alarm['value']))->toBe(32.0);
	expect((float) $alarm['threshold'])->toBe(20.0);

	// The leak stops: it recovers once growth over the period falls below 18%.
	hmib_test_memory_replay(14 * 86400 + 3600, 28 * 86400, 3600, fn () => 540);
	expect(hmib_test_memory_transitions())->toBe(array('memory_growth:raised', 'memory_growth:recovered'));

	// History is kept for the period and the average before it.
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBeLessThanOrEqual(15 * 24 + 1);
});

it('does not take a daily cycle or a small rise for growth', function () {
	hmib_test_memory_insert(array('growth_percent' => 20, 'growth_min_mb' => 50, 'growth_period' => 3 * 86400));
	hmib_test_memory_insert(array('id' => 2, 'growth_percent' => 20, 'growth_min_mb' => 500, 'growth_period' => 3 * 86400));

	hmib_test_memory_replay(0, 5 * 86400, 3600, fn (int $at) => 300 + 200 * sin($at / 86400 * 2 * M_PI));
	expect(hmib_test_memory_transitions())->toBe(array());

	// 300 MB to 600 MB is over 20%, but only rule 1 asks for no more than 50 MB
	hmib_test_memory_replay(5 * 86400 + 3600, 6 * 86400, 3600, fn () => 600);
	expect(hmib_test_memory_transitions())->toBe(array('memory_growth:raised'));
	expect(hmib_test_memory_alarm()['subject'])->toBe('1');
});

it('says when growth will reach the sustained limit', function () {
	$GLOBALS['__test_format_i18n'] = true;
	hmib_test_memory_insert(array('growth_percent' => 20, 'growth_period' => 14 * 86400, 'sustained_mb' => 800, 'sustained_time' => 600));
	hmib_test_memory_replay(0, 14 * 86400, 3600, fn (int $at) => 400 + 10 * $at / 86400);

	$event = json_decode(hmib_test_sql('SELECT payload FROM plugin_hmib_alarm_outbox')->fetchColumn(), true);

	// 540 MB now, 10 MB a day
	expect($event['summary'])->toBe('one: memory of nginx (largest of 1) changed by 32.2% in 14d, from 405 MB to 535 MB');
	expect($event['details'])->toBe('Compares the average at the start of the period with the average at its end. The rate is 10.0 MB a day. At this rate it reaches the limit of 800 MB in about 26 days.');
});

it('ignores readings during the warm-up for every condition', function () {
	hmib_test_memory_insert(array('memory_warmup' => 3600, 'sustained_mb' => 100, 'sustained_time' => 600, 'repeated_mb' => 100, 'repeated_count' => 2, 'repeated_window' => 7200, 'growth_percent' => 20, 'growth_period' => 7200));

	hmib_test_memory_replay(0, 3540, 60, fn () => 500);
	expect(hmib_test_memory_transitions())->toBe(array());
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBe(0);
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(0);

	hmib_test_memory_replay(3600, 4200, 60, fn () => 500);
	expect(hmib_test_memory_transitions())->toBe(array('memory_repeated:raised', 'memory_sustained:raised'));
});

it('recovers on a restart, forgets the history and warms up again', function () {
	hmib_test_memory_insert(array('memory_warmup' => 600, 'sustained_mb' => 100, 'sustained_time' => 600, 'growth_percent' => 20, 'growth_period' => 7200));

	hmib_test_memory_replay(0, 1200, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBeGreaterThan(0);

	hmib_test_memory_replay(1260, 2400, 60, fn () => 150, 77);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
	expect((int) hmib_test_sql('SELECT MIN(start) FROM plugin_hmib_watch_history')->fetchColumn())->toBeGreaterThanOrEqual(HMIB_T0 + 1800);

	hmib_test_memory_collect(2460, array(77 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered', 'memory_sustained:raised'));
});

it('recovers on a restart without a warm-up too, and measures the new process at once', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 120, 'growth_percent' => 20, 'growth_period' => 7200, 'repeated_mb' => 100, 'repeated_count' => 100, 'repeated_window' => 86400));
	hmib_test_memory_replay(0, 7200, 60, fn (int $at) => 150 + $at / 60);
	expect(hmib_test_memory_transitions())->toEqualCanonicalizing(array('memory_growth:raised', 'memory_sustained:raised', 'memory_repeated:raised'));

	hmib_test_memory_collect(7260, array(77 => 150));
	expect(array_slice(hmib_test_memory_transitions(), 3))->toEqualCanonicalizing(array('memory_growth:recovered', 'memory_sustained:recovered', 'memory_repeated:recovered'));
	expect(hmib_test_memory_alarm()['summary'])->toContain('was restarted');
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBe(1);
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(1);

	hmib_test_memory_collect(7320, array(77 => 150));
	expect(hmib_test_memory_transitions())->toHaveCount(6);
	hmib_test_memory_collect(7380, array(77 => 150));
	expect(array_slice(hmib_test_memory_transitions(), 6))->toBe(array('memory_sustained:raised'));
});

it('recovers when the process stops, and an open alarm outlasts a lost history', function () {
	hmib_test_memory_insert(array('memory_warmup' => 600, 'sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 660, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	// as on a remote that has just been cut off: nothing says the process restarted
	hmib_test_sql('DELETE FROM plugin_hmib_watch_memory');
	hmib_test_memory_collect(720, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_test_memory_collect(780, array());
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));

	// nothing to follow, nothing to store
	hmib_test_sql('DELETE FROM plugin_hmib_watch_memory');
	hmib_test_memory_collect(840, array());
	expect(hmib_test_memory_count('plugin_hmib_watch_memory'))->toBe(0);
});

it('takes a reading of 0 as no reading', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);
	hmib_test_memory_collect(120, array(10 => 0));

	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
});

it('closes the alarms and drops the data of a rule or condition that no longer applies', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60, 'repeated_mb' => 100, 'repeated_count' => 1, 'repeated_window' => 600, 'growth_percent' => 20, 'growth_period' => 7200));
	hmib_test_memory_insert(array('id' => 2, 'min_count' => 1));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toBe(array('memory_repeated:raised', 'memory_sustained:raised'));

	hmib_test_sql('UPDATE plugin_hmib_watch SET repeated_mb = 0 WHERE id = 1');
	hmib_test_memory_collect(120, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_repeated:raised', 'memory_sustained:raised', 'memory_repeated:recovered'));

	hmib_test_sql('UPDATE plugin_hmib_watch SET host_id = 9002 WHERE id = 1');
	hmib_test_memory_collect(180, array(10 => 150));
	expect(array_slice(hmib_test_memory_transitions(), 3))->toBe(array('memory_sustained:recovered'));

	foreach (array('memory', 'history', 'breaches') as $table) {
		expect(hmib_test_memory_count('plugin_hmib_watch_' . $table))->toBe(0);
	}
});

it('forgets what a rule measured when it is removed', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60, 'repeated_mb' => 100, 'repeated_count' => 1, 'repeated_window' => 600, 'growth_percent' => 20, 'growth_period' => 7200));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	hmib_watch_rule_removed(1);
	expect(array_slice(hmib_test_memory_transitions(), 2))->toEqualCanonicalizing(array('memory_sustained:recovered', 'memory_repeated:recovered'));

	foreach (array('memory', 'history', 'breaches') as $table) {
		expect(hmib_test_memory_count('plugin_hmib_watch_' . $table))->toBe(0);
	}
});

it('starts over after a change of what is measured, and only recounts after a new limit', function () {
	$rule = array('sustained_mb' => 100, 'sustained_time' => 60, 'repeated_mb' => 100, 'repeated_count' => 9, 'repeated_window' => 6000, 'growth_percent' => 20, 'growth_period' => 7200);
	hmib_test_memory_insert($rule);
	hmib_test_memory_replay(0, 120, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	$old   = hmib_test_sql('SELECT * FROM plugin_hmib_watch')->fetch(PDO::FETCH_ASSOC);
	$state = fn () => array_map('intval', hmib_test_sql('SELECT since, over_since FROM plugin_hmib_watch_memory')->fetch(PDO::FETCH_NUM) ?: array());

	hmib_watch_memory_rule_changed($old, array('description' => 'new', 'growth_percent' => 30) + $old);
	expect($state())->toBe(array(HMIB_T0, HMIB_T0));
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(3);

	hmib_watch_memory_rule_changed($old, array('sustained_mb' => 120) + $old);
	expect($state())->toBe(array(HMIB_T0, 0));
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(3);

	hmib_watch_memory_rule_changed($old, array('repeated_mb' => 120) + $old);
	expect(hmib_test_memory_count('plugin_hmib_watch_breaches'))->toBe(0);
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBe(1);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_watch_memory_rule_changed($old, array('memory_measure' => 'total') + $old);
	expect($state())->toBe(array());
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBe(0);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('changes nothing when a read fails or the collection was not good', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	foreach (array('failed', 'empty') as $outcome) {
		hmib_test_memory_collect(120, array(), $outcome);
	}

	foreach (array('plugin_hmib_hrSystem', 'FROM plugin_hmib_watch', 'FROM plugin_hmib_alarms', 'FROM plugin_hmib_hrSWRun') as $read) {
		hmib_test_reset_db_mocks();
		hmib_test_mock_db($read === 'plugin_hmib_hrSystem' ? 'db_fetch_row_prepared' : 'db_fetch_assoc_prepared', $read, false);
		hmib_test_memory_collect(180, array());
	}

	hmib_test_reset_db_mocks();
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
	expect((int) hmib_test_sql('SELECT last_seen FROM plugin_hmib_watch_memory')->fetchColumn())->toBe(HMIB_T0 + 60);
});

it('adds the memory columns to an older watch rule table and keeps its rules', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, min_count) VALUES (5, 'sshd', 2)");

	// a scratch copy stands in for the older table
	foreach (array('memory_measure', 'memory_warmup', 'growth_percent', 'growth_min_mb', 'growth_period', 'growth_severity', 'sustained_mb', 'sustained_time',
		'sustained_severity', 'repeated_mb', 'repeated_count', 'repeated_window', 'repeated_severity', 'graph', 'notify', 'email') as $column) {
		hmib_test_sql("ALTER TABLE plugin_hmib_watch DROP COLUMN $column");
	}

	hmib_watch_setup();
	hmib_watch_setup();

	$rule = hmib_test_sql('SELECT * FROM plugin_hmib_watch')->fetch(PDO::FETCH_ASSOC);
	expect(array($rule['name'], (int) $rule['min_count'], $rule['memory_measure'], $rule['graph'], $rule['notify']))->toBe(array('sshd', 2, 'largest', '', 'on'));
	expect(hmib_watch_memory_kinds($rule))->toBe(array());
});
