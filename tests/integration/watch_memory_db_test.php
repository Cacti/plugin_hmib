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

const HMIB_WATCH_MEMORY_TEST_TABLES = array('host', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_hrSWRun', 'plugin_hmib_watch', 'plugin_hmib_collector_status',
	'plugin_hmib_watch_memory', 'plugin_hmib_watch_history', 'plugin_hmib_watch_breaches', 'plugin_hmib_watch_recent', 'plugin_hmib_watch_baseline', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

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
	$GLOBALS['__test_config'] = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555', 'hmib_hrSWRun_freq' => '600', 'hmib_hrSWRunPerf_freq' => '60', 'poller_interval' => '60');
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_WATCH_MEMORY_TEST_TABLES);
	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);

	hmib_fx_host(9001, 'one');
	hmib_fx_system(9001, 0, 'Linux', '.1.3');
	hmib_record_collector_status(9001, 'hrSWRun', 'ok');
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

it('counts growth from the first measured second after warm-up and keeps one row per slice', function () {
	hmib_test_memory_insert(array('growth_percent' => 20, 'growth_period' => 120, 'memory_warmup' => 60));
	hmib_test_memory_collect(0, array(10 => 100));
	hmib_test_memory_collect(119, array(10 => 100));
	hmib_test_memory_collect(180, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(239, array(10 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_growth:raised'));
	expect(hmib_test_memory_count('plugin_hmib_watch_history'))->toBe(2);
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

it('takes a process that matches again after a stop as a new one, even with the same id', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 300));
	hmib_test_memory_replay(0, 300, 60, fn () => 150);
	hmib_test_memory_collect(360, array());
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));

	// its time over the limit starts again with it
	hmib_test_memory_replay(420, 660, 60, fn () => 150);
	expect(hmib_test_memory_transitions())->toHaveCount(2);
	expect((int) hmib_test_sql('SELECT since FROM plugin_hmib_watch_memory')->fetchColumn())->toBe(HMIB_T0 + 420);

	hmib_test_memory_collect(720, array(10 => 150));
	expect(hmib_test_memory_transitions())->toHaveCount(3);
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

it('waits for process names after a failed scheduled walk before recovering a total memory alarm', function () {
	hmib_test_memory_insert(array('memory_measure' => 'total', 'sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_collect(0, array(10 => 75, 11 => 75));
	hmib_test_memory_collect(60, array(10 => 75, 11 => 75));

	// Only one worker still has its name. The second worker was replaced.
	hmib_test_sql('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9001 AND `index` = 11');
	hmib_fx_process(9001, 12, '', array('memory' => 75 * 1024));
	$host = array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1);
	hmib_record_collector_status(9001, 'hrSWRun', 'failed');
	hmib_watch_memory_evaluate($host, array('hrSWRun' => 'failed', 'hrSWRunPerf' => 'ok'), HMIB_T0 + 120);
	// The next performance walk runs before names have been refreshed.
	hmib_watch_memory_evaluate($host, array('hrSWRunPerf' => 'ok'), HMIB_T0 + 180);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
	expect((int) hmib_test_sql('SELECT last_seen FROM plugin_hmib_watch_memory')->fetchColumn())->toBe(HMIB_T0 + 60);

	hmib_record_collector_status(9001, 'hrSWRun', 'ok', 2);
	hmib_test_memory_collect(240, array(10 => 35, 12 => 35));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('adds the memory columns to an older watch rule table and keeps its rules', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, min_count) VALUES (5, 'sshd', 2)");

	// a scratch copy stands in for the older table
	foreach (array('memory_measure', 'memory_warmup', 'growth_percent', 'growth_min_mb', 'growth_period', 'growth_severity', 'sustained_mb', 'sustained_time',
		'sustained_severity', 'repeated_mb', 'repeated_count', 'repeated_window', 'repeated_severity', 'graph', 'notify', 'email',
		'rapid_percent', 'rapid_min_mb', 'rapid_time', 'rapid_severity', 'rapid_manual', 'baseline_percent', 'baseline_min_mb', 'baseline_time', 'baseline_learn', 'baseline_severity', 'restart_uptime', 'restart_severity') as $column) {
		hmib_test_sql("ALTER TABLE plugin_hmib_watch DROP COLUMN $column");
	}

	hmib_watch_setup();
	hmib_watch_setup();

	$rule = hmib_test_sql('SELECT * FROM plugin_hmib_watch')->fetch(PDO::FETCH_ASSOC);
	expect(array($rule['name'], (int) $rule['min_count'], $rule['memory_measure'], $rule['graph'], $rule['notify'], $rule['rapid_manual'], $rule['baseline_severity']))->toBe(array('sshd', 2, 'largest', '', 'on', 'on', 'warning'));
	expect(hmib_watch_memory_kinds($rule))->toBe(array());
});

/** Adds rule 1 with a baseline learned over an hour and an alarm 20% and 50 MB above it for 10 minutes. */
function hmib_test_baseline_insert(array $values = array()) {
	hmib_test_memory_insert($values + array('baseline_percent' => 20, 'baseline_min_mb' => 50, 'baseline_time' => 600, 'baseline_learn' => 3600));
}

/** Adds rule 1 for a climb of 10% and 50 MB within an hour. */
function hmib_test_rapid_insert(array $values = array()) {
	hmib_test_memory_insert($values + array('rapid_percent' => 10, 'rapid_min_mb' => 50, 'rapid_time' => 3600));
}

function hmib_test_baseline_row(): array {
	return hmib_test_sql('SELECT * FROM plugin_hmib_watch_baseline')->fetch(PDO::FETCH_ASSOC);
}

function hmib_test_baseline_rule(): array {
	return hmib_test_sql('SELECT * FROM plugin_hmib_watch WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
}

function hmib_test_baseline_status(): string {
	return hmib_baseline_status(hmib_test_baseline_row(), hmib_test_baseline_rule());
}

it('learns a baseline once, alarms when memory stays above it, and recovers near normal', function () {
	$GLOBALS['__test_format_i18n'] = true;
	$GLOBALS['__test_config']['hmib_hrSWRunPerf_freq'] = '300';
	hmib_test_baseline_insert();

	// 490 and 510 MB in turn
	$normal = fn (int $at) => 500 + ($at / 300 % 2 ? 10 : -10);
	hmib_test_memory_replay(0, 3300, 300, $normal);
	expect(hmib_test_baseline_status())->toBe('learning');

	hmib_test_memory_collect(3600, array(10 => 490));
	expect(hmib_test_baseline_status())->toBe('ready');

	$row = hmib_test_baseline_row();
	expect(round($row['kb'] / 1024))->toBe(499.0);
	expect(array($row['low'] / 1024, $row['high'] / 1024, (int) $row['learned']))->toEqual(array(490, 510, HMIB_T0 + 3600));

	// 598.8 MB is the limit; one reading below it starts the 10 minutes again
	hmib_test_memory_replay(3900, 4200, 300, fn () => 650);
	hmib_test_memory_collect(4500, array(10 => 598));
	hmib_test_memory_replay(4800, 5100, 300, fn () => 650);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_collect(5400, array(10 => 650));
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised'));
	expect(hmib_test_memory_alarm()['summary'])->toBe('one: memory of nginx (largest of 1) is 650 MB. Now 30.2% above its baseline of 499 MB (usually 490 to 510 MB)');
	expect(hmib_test_memory_alarm()['severity'])->toBe('warning');

	// 90% of the limit is 539 MB
	hmib_test_memory_collect(5700, array(10 => 545));
	expect(hmib_test_memory_transitions())->toHaveCount(1);
	hmib_test_memory_collect(6000, array(10 => 495));
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised', 'memory_baseline:recovered'));
	expect(hmib_test_memory_alarm()['summary'])->toContain('below its baseline');

	// nothing but an administrator changes it
	expect(array_slice(hmib_test_baseline_row(), 0, 9))->toBe(array_slice($row, 0, 9));
});

it('waits out the warm-up, and keeps the baseline through a restart, which closes the alarm', function () {
	hmib_test_baseline_insert(array('memory_warmup' => 600));
	hmib_test_memory_replay(0, 540, 60, fn () => 900);
	expect(hmib_test_baseline_status())->toBe('waiting');

	hmib_test_memory_replay(600, 4200, 60, fn () => 500);
	expect((int) hmib_test_baseline_row()['kb'])->toBe(500 * 1024);

	hmib_test_memory_replay(4260, 4860, 60, fn () => 700);
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised'));

	hmib_test_memory_replay(4920, 6060, 60, fn () => 700, 77);
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised', 'memory_baseline:recovered'));

	hmib_test_memory_collect(6120, array(77 => 700));
	expect(hmib_test_memory_transitions())->toHaveCount(3);
	expect((int) hmib_test_baseline_row()['kb'])->toBe(500 * 1024);

	// a stop closes it too, and a reading of 0 is no reading
	hmib_test_memory_collect(6180, array(77 => 0));
	expect(hmib_test_memory_transitions())->toHaveCount(3);
	hmib_test_memory_collect(6240, array());
	expect(hmib_test_memory_transitions())->toHaveCount(4);
});

it('does not count time without readings as learned', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_collect(0, array(10 => 500));
	hmib_test_memory_collect(7200, array(10 => 500));

	// 2 missed collections and a half of a minute each
	expect((int) hmib_test_baseline_row()['seconds'])->toBe(210);
	expect(hmib_test_baseline_status())->toBe('learning');
});

it('asks an administrator about a baseline that climbed while it was learned', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 3600, 60, fn (int $at) => 500 + $at / 18);
	expect(hmib_test_baseline_status())->toBe('rising');

	hmib_test_memory_replay(3660, 4800, 60, fn () => 1000);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_baseline_accept(hmib_test_baseline_rule(), 9001, 'sean');
	expect(hmib_test_baseline_status())->toBe('ready');
	expect(hmib_test_baseline_row()['changed_by'])->toBe('sean');

	hmib_test_memory_replay(4860, 5460, 60, fn () => 1000);
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised'));

	// only one that waits for it can be accepted
	hmib_baseline_accept(hmib_test_baseline_rule(), 9001, 'other');
	expect(hmib_test_baseline_row()['changed_by'])->toBe('sean');
});

it('raises rapid growth and keeps it open until someone clears it', function () {
	$GLOBALS['__test_config']['hmib_hrSWRunPerf_freq'] = '300';
	$GLOBALS['__test_format_i18n'] = true;
	hmib_test_rapid_insert();
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET memSize = 4294967296, memUsed = 75 WHERE host_id = 9001');

	hmib_test_memory_replay(0, 3600, 300, fn () => 500);
	// 1 MB a minute: 60 MB in an hour, 12%
	hmib_test_memory_replay(3900, 6600, 300, fn (int $at) => 500 + ($at - 3600) / 60);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_replay(6900, 7800, 300, fn (int $at) => 500 + ($at - 3600) / 60);
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised'));

	$event = json_decode(hmib_test_sql('SELECT payload FROM plugin_hmib_alarm_outbox')->fetchColumn(), true);
	expect($event['summary'])->toMatch('/^one: memory of nginx \(largest of 1\) changed by 1[0-9.]+% in 1h, from 50\d MB to 5\d\d MB$/');
	// 1024 MB free, at 50 MB an hour between the averages
	expect($event['details'])->toContain('runs out of memory in about 20 hours');

	// neither a drop, nor a restart, nor a stop closes it
	hmib_test_memory_replay(8100, 12000, 300, fn () => 400);
	expect(hmib_test_memory_alarm()['summary'])->toContain('Open until someone clears it');
	hmib_test_memory_collect(12300, array(77 => 400));
	hmib_test_memory_collect(12600, array());
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised'));

	hmib_baseline_clear(hmib_test_baseline_rule(), 9001, 'sean');
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised', 'memory_rapid:recovered'));
	expect(json_decode(hmib_test_sql('SELECT payload FROM plugin_hmib_alarm_outbox ORDER BY id DESC LIMIT 1')->fetchColumn(), true)['details'])->toBe('cleared by sean');
	expect(hmib_test_memory_count('plugin_hmib_watch_recent'))->toBe(0);

	// it climbs as much again
	hmib_test_memory_replay(12900, 20400, 300, fn (int $at) => 400 + ($at - 12900) / 60, 77);
	expect(array_slice(hmib_test_memory_transitions(), 2))->toBe(array('memory_rapid:raised'));
});

it('lets rapid growth recover by itself when the rule says so', function () {
	hmib_test_rapid_insert(array('rapid_manual' => '', 'rapid_severity' => 'major'));
	hmib_test_memory_replay(0, 3600, 300, fn () => 500);
	hmib_test_memory_replay(3900, 4800, 300, fn () => 600);
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised'));
	expect(hmib_test_memory_alarm()['severity'])->toBe('major');

	hmib_test_memory_replay(5100, 9000, 300, fn () => 600);
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised', 'memory_rapid:recovered'));

	hmib_test_memory_replay(9300, 10200, 300, fn () => 800);
	expect(hmib_test_memory_transitions())->toHaveCount(3);
	hmib_test_memory_collect(10500, array(77 => 800));
	expect(hmib_test_memory_transitions())->toHaveCount(4);
});

it('does not take a climb within the usual range for rapid growth', function () {
	$GLOBALS['__test_config']['hmib_hrSWRunPerf_freq'] = '300';
	$GLOBALS['__test_format_i18n'] = true;
	hmib_test_baseline_insert(array('rapid_percent' => 10, 'rapid_min_mb' => 50, 'rapid_time' => 3600, 'baseline_percent' => 100, 'baseline_learn' => 14400));

	// between 400 and 600 MB, an hour each way
	$cycle = fn (int $at) => 500 - 100 * cos($at / 3600 * M_PI);
	hmib_test_sql("UPDATE plugin_hmib_watch SET rapid_percent = 500");
	hmib_test_memory_replay(0, 14400, 300, $cycle);
	expect(hmib_test_baseline_status())->toBe('ready');
	hmib_test_sql("UPDATE plugin_hmib_watch SET rapid_percent = 10");

	hmib_test_memory_replay(14700, 21600, 300, $cycle);
	expect(hmib_test_memory_transitions())->toBe(array());

	hmib_test_memory_replay(21900, 25200, 300, fn (int $at) => 400 + ($at - 21600) / 12);
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised'));
	expect(hmib_test_memory_alarm()['summary'])->toContain('above its baseline of 498 MB (usually 400 to 600 MB)');
});

it('leaves out the forecast when the Device is far from full or its memory is unknown', function (?int $size, float $rate, string $text) {
	$GLOBALS['__test_format_i18n'] = true;
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET memSize = ?, memUsed = 50 WHERE host_id = 9001', array($size));

	expect(hmib_baseline_forecast(9001, $rate))->toBe($text);
})->with(array(
	'unknown size' => array(0, 1.0, ''),
	'no climb'     => array(8 * 1024 ** 3, 0.0, ''),
	'a year'       => array(8 * 1024 ** 3, 0.1, ''),
	'days'         => array(8 * 1024 ** 3, 10.0, 'At this rate the Device runs out of memory in about 5 days.'),
	'within hours' => array(8 * 1024 ** 3, 10000.0, 'At this rate the Device runs out of memory in about 1 hours.'),
));

it('does not raise a cleared baseline alarm again until memory climbs as much again', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	hmib_test_memory_replay(3660, 4260, 60, fn () => 700);
	hmib_baseline_clear(hmib_test_baseline_rule(), 9001, 'sean');
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised', 'memory_baseline:recovered'));

	// 20% over 700 MB is 840 MB
	hmib_test_memory_replay(4320, 6000, 60, fn () => 830);
	expect(hmib_test_memory_transitions())->toHaveCount(2);
	hmib_test_memory_replay(6060, 6660, 60, fn () => 850);
	expect(array_slice(hmib_test_memory_transitions(), 2))->toBe(array('memory_baseline:raised'));

	// once back to normal the clearing is over
	hmib_test_memory_collect(6720, array(10 => 500));
	hmib_test_memory_replay(6780, 7380, 60, fn () => 700);
	expect(array_slice(hmib_test_memory_transitions(), 3))->toBe(array('memory_baseline:recovered', 'memory_baseline:raised'));
	expect((int) hmib_test_baseline_row()['kb'])->toBe(500 * 1024);
});

it('needs a rapid climb above where it was cleared, until the process restarts', function () {
	hmib_test_rapid_insert();
	hmib_test_memory_replay(0, 3600, 300, fn () => 500);
	hmib_test_memory_replay(3900, 4800, 300, fn () => 600);
	hmib_baseline_clear(hmib_test_baseline_rule(), 9001, 'sean');
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised', 'memory_rapid:recovered'));

	// down to 540 MB for an hour, then back to where it was cleared
	hmib_test_memory_replay(5100, 8700, 300, fn () => 540);
	hmib_test_memory_replay(9000, 9900, 300, fn () => 600);
	expect(hmib_test_memory_transitions())->toHaveCount(2);

	// 10% and 50 MB above that
	hmib_test_memory_replay(10200, 11100, 300, fn () => 670);
	expect(array_slice(hmib_test_memory_transitions(), 2))->toBe(array('memory_rapid:raised'));

	// a new process climbs from where it starts
	hmib_baseline_clear(hmib_test_baseline_rule(), 9001, 'sean');
	hmib_test_memory_replay(11400, 15000, 300, fn () => 500, 77);
	hmib_test_memory_replay(15300, 16200, 300, fn () => 600, 77);
	expect(array_slice(hmib_test_memory_transitions(), 3))->toBe(array('memory_rapid:recovered', 'memory_rapid:raised'));
});

it('starts the time above the baseline again when its limit changes', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);

	// 8 minutes over the limit of 600 MB, and under the next one of 750 MB
	hmib_test_memory_replay(3660, 4140, 60, fn () => 700);
	$old      = hmib_test_baseline_rule();
	$revision = (int) hmib_test_baseline_row()['revision'];

	hmib_test_sql('UPDATE plugin_hmib_watch SET baseline_percent = 50');
	hmib_watch_memory_rule_changed($old, hmib_test_baseline_rule());
	expect(array_map('intval', array_intersect_key(hmib_test_baseline_row(), array('over_since' => 0, 'revision' => 0))))->toBe(array('revision' => $revision + 1, 'over_since' => 0));

	hmib_test_memory_replay(4200, 4740, 60, fn () => 800);
	expect(hmib_test_memory_transitions())->toBe(array());
	hmib_test_memory_collect(4800, array(10 => 800));
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised'));
});

it('learns again when asked to, keeping who asked and the value before', function () {
	hmib_test_baseline_insert(array('rapid_percent' => 10, 'rapid_time' => 1800));
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	hmib_test_memory_replay(3660, 4260, 60, fn () => 700);
	expect(hmib_test_memory_transitions())->toEqualCanonicalizing(array('memory_baseline:raised', 'memory_rapid:raised'));

	hmib_baseline_relearn(hmib_test_baseline_rule(), 9001, 'sean');
	expect(array_slice(hmib_test_memory_transitions(), 2))->toEqualCanonicalizing(array('memory_baseline:recovered', 'memory_rapid:recovered'));

	$row = hmib_test_baseline_row();
	expect(array($row['state'], (int) $row['previous_kb'], $row['changed_by'], (int) $row['kb'], (int) $row['readings'], (int) $row['learned']))->toBe(array('learning', 500 * 1024, 'sean', 0, 0, 0));

	// asked for twice, the value before is still that of the last baseline
	hmib_baseline_relearn(hmib_test_baseline_rule(), 9001, 'other');
	hmib_test_memory_replay(4320, 7920, 60, fn () => 700);
	$row = hmib_test_baseline_row();
	expect(array($row['state'], (int) $row['previous_kb'], $row['changed_by'], (int) $row['kb']))->toBe(array('ready', 500 * 1024, 'other', 700 * 1024));
	expect(hmib_test_memory_transitions())->toHaveCount(4);
});

it('does not overwrite what an administrator changed during a collection', function () {
	$GLOBALS['__test_format_i18n'] = true;
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	$before = hmib_test_baseline_row();

	hmib_baseline_relearn(hmib_test_baseline_rule(), 9001, 'sean');
	hmib_baseline_store(array(1, 9001), hmib_baseline_load(array(1, 9001), $before));
	expect(hmib_test_baseline_status())->toBe('learning');
	expect(hmib_test_baseline_row()['released'])->toContain('sean');
});

it('closes the alarm of another collector at its next collection', function () {
	hmib_test_rapid_insert();
	hmib_test_memory_replay(0, 3600, 300, fn () => 500);
	hmib_test_memory_replay(3900, 4800, 300, fn () => 600);
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised'));

	// what is left when this server may not close it
	hmib_test_sql("UPDATE plugin_hmib_watch_baseline SET released = 'cleared by sean', revision = revision + 1");
	hmib_test_sql('DELETE FROM plugin_hmib_watch_recent');
	hmib_test_memory_collect(5100, array(10 => 600));
	expect(hmib_test_memory_transitions())->toBe(array('memory_rapid:raised', 'memory_rapid:recovered'));
	expect(hmib_test_baseline_row()['released'])->toBe('');

	hmib_test_memory_collect(5400, array(10 => 600));
	expect(hmib_test_memory_transitions())->toHaveCount(2);
});

it('keeps a baseline of other processes out of use until it is learned again', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	hmib_test_memory_replay(3660, 4260, 60, fn () => 700);

	$old = hmib_test_baseline_rule();
	hmib_test_sql("UPDATE plugin_hmib_watch SET memory_measure = 'total'");
	hmib_watch_memory_rule_changed($old, hmib_test_baseline_rule());
	expect(hmib_test_baseline_status())->toBe('outdated');
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised', 'memory_baseline:recovered'));

	hmib_test_memory_replay(4320, 9000, 60, fn () => 700);
	expect(hmib_test_baseline_status())->toBe('outdated');
	expect((int) hmib_test_baseline_row()['kb'])->toBe(500 * 1024);
	expect(hmib_test_memory_transitions())->toHaveCount(2);

	hmib_baseline_relearn(hmib_test_baseline_rule(), 9001, 'sean');
	hmib_test_memory_replay(9060, 12660, 60, fn () => 700);
	expect(hmib_test_baseline_status())->toBe('ready');
});

it('closes the alarm but keeps the baseline when the check or the rule is turned off', function () {
	hmib_test_baseline_insert(array('sustained_mb' => 9000, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	hmib_test_memory_replay(3660, 4260, 60, fn () => 700);

	hmib_test_sql('UPDATE plugin_hmib_watch SET baseline_percent = 0');
	hmib_test_memory_replay(4320, 5100, 60, fn () => 700);
	expect(hmib_test_memory_transitions())->toBe(array('memory_baseline:raised', 'memory_baseline:recovered'));

	hmib_test_sql('UPDATE plugin_hmib_watch SET baseline_percent = 20');
	hmib_test_memory_replay(5160, 5760, 60, fn () => 700);
	expect(hmib_test_memory_transitions())->toHaveCount(3);

	hmib_watch_rule_removed(1);
	expect(hmib_test_memory_transitions())->toHaveCount(4);
	expect((int) hmib_test_baseline_row()['kb'])->toBe(500 * 1024);
	expect(hmib_test_memory_count('plugin_hmib_watch_recent'))->toBe(0);
});

it('leaves the baselines alone when they cannot be read', function () {
	hmib_test_baseline_insert();
	hmib_test_memory_replay(0, 60, 60, fn () => 500);

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch_baseline', false);
	hmib_test_memory_collect(120, array(10 => 500));
	hmib_test_reset_db_mocks();

	expect((int) hmib_test_baseline_row()['readings'])->toBe(2);
});

/**
 * A collection that finds these nginx processes (pid => MB), with the process
 * ids in $unnamed as the performance walk stores a process it sees first: with
 * no name or status. The name walk runs in this collection when $names is set,
 * and otherwise last succeeded $age seconds ago.
 */
function hmib_test_memory_walks(int $after, array $named, array $unnamed = array(), bool $names = false, int $age = 600) {
	hmib_test_sql('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9001');
	hmib_test_sql("UPDATE plugin_hmib_collector_status SET last_success = NOW() - INTERVAL ? SECOND WHERE host_id = 9001 AND collector = 'hrSWRun'", array($age));

	foreach ($named as $pid => $mb) {
		hmib_fx_process(9001, $pid, 'nginx', array('memory' => (int) round($mb * 1024), 'status' => 1));
	}

	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET first_seen = NOW() - INTERVAL 1 HOUR WHERE host_id = 9001');

	foreach ($unnamed as $pid => $mb) {
		hmib_fx_process(9001, $pid, '', array('memory' => (int) round($mb * 1024)));
	}

	$outcomes = array('hrSWRunPerf' => 'ok') + ($names ? array('hrSWRun' => 'ok') : array());

	hmib_watch_memory_evaluate(array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1), $outcomes, HMIB_T0 + $after);
}

function hmib_test_memory_state(): array {
	$row = hmib_test_sql('SELECT pids, since, restarted, over_since FROM plugin_hmib_watch_memory')->fetch(PDO::FETCH_NUM);

	return array($row[0], (int) $row[1] - HMIB_T0, (int) $row[2], (int) $row[3] === 0 ? 0 : (int) $row[3] - HMIB_T0);
}

it('keeps the alarms and process ids while a restarted process has no name yet', function () {
	hmib_test_baseline_insert(array('sustained_mb' => 600, 'sustained_time' => 60));

	hmib_test_memory_replay(0, 3600, 60, fn () => 500);
	hmib_test_memory_replay(3660, 4320, 60, fn () => 800);
	$open  = array('memory_sustained:raised', 'memory_baseline:raised');
	expect(hmib_test_memory_transitions())->toBe($open);
	$state = hmib_test_memory_state();

	hmib_test_memory_walks(4380, array(), array(20 => 800));
	hmib_test_memory_walks(4440, array(), array(20 => 800));
	expect(hmib_test_memory_transitions())->toBe($open);
	expect(hmib_test_memory_state())->toBe($state);

	// the name walk counts the one restart
	hmib_test_memory_walks(4500, array(20 => 800), array(), true);
	expect(hmib_test_memory_state())->toBe(array('20', 4500, 1, 4500));
	expect(hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_alarms WHERE summary LIKE '%is not running'")->fetchColumn())->toBe(0);
});

it('recovers a process that stopped once the name walk has seen the new processes', function () {
	$GLOBALS['__test_format_i18n'] = true;

	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	hmib_test_memory_walks(120, array(), array(30 => 5));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_test_memory_walks(180, array(), array(30 => 5), true);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
	expect(hmib_test_memory_alarm()['summary'])->toBe('one: nginx is not running');
	expect(hmib_test_memory_state()[0])->toBe('');
});

it('does not wait for processes that the name walk saw and left without a name', function (int $status, int $since_seen, int $since_walk) {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	hmib_test_sql('DELETE FROM plugin_hmib_hrSWRun WHERE host_id = 9001');
	hmib_fx_process(9001, 30, '', array('status' => $status));
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET first_seen = NOW() - INTERVAL ? SECOND WHERE host_id = 9001', array($since_seen));
	hmib_test_sql("UPDATE plugin_hmib_collector_status AS c INNER JOIN plugin_hmib_hrSWRun AS p ON p.host_id = c.host_id SET c.last_success = p.first_seen + INTERVAL ? SECOND WHERE c.collector = 'hrSWRun'", array($since_seen - $since_walk));

	hmib_watch_memory_evaluate(array('id' => 9001, 'description' => 'one', 'hostname' => 'h', 'poller_id' => 1), array('hrSWRunPerf' => 'ok'), HMIB_T0 + 120);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
})->with(array(
	'with a status, seen in the second of the walk' => array(2, 600, 600),
	// an agent that reports no status
	'without a status, seen before the walk'        => array(0, 3600, 600),
));

it('waits for a name walk only while one is coming', function (string $global, ?int $os_type, int $age, bool $waits) {
	$GLOBALS['__test_config']['hmib_hrSWRun_freq'] = $global;

	if ($os_type !== null) {
		hmib_fx_type(5, '.1.3', 'Linux', 'Linux');
		hmib_test_sql('UPDATE plugin_hmib_hrSystemTypes SET hrSWRun_freq = ? WHERE id = 5', array($os_type));
		hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 5 WHERE host_id = 9001');
	}

	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	hmib_test_memory_walks(120, array(), array(30 => 5), false, $age);
	expect(hmib_test_memory_transitions())->toBe($waits ? array('memory_sustained:raised') : array('memory_sustained:raised', 'memory_sustained:recovered'));
})->with(array(
	// 2 missed collections of 600 seconds: 2100 seconds
	'late'                        => array('600', null, 2000, true),
	'overdue'                     => array('600', null, 2200, false),
	'disabled'                    => array('-1', null, 60, false),
	'disabled for the OS type'    => array('600', -1, 60, false),
	'enabled only for the OS type' => array('-1', 600, 60, true),
));

it('judges as before when the name walk runs in the same collection', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_replay(0, 60, 60, fn () => 150);

	// forked between the two walks
	hmib_test_memory_walks(120, array(), array(30 => 5), true);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('judges a rule that still matches a process on those, and counts no restart for a lost worker', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));

	hmib_test_memory_walks(0, array(10 => 150, 11 => 150), array(), true);
	hmib_test_memory_walks(60, array(10 => 150), array(12 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
	expect(hmib_test_memory_state())->toBe(array('10', 0, 0, 0));

	hmib_test_memory_walks(120, array(10 => 150, 12 => 150), array(), true);
	expect(array_slice(hmib_test_memory_state(), 0, 3))->toBe(array('10,12', 0, 0));

	hmib_test_memory_walks(180, array(10 => 50), array(13 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('raises but does not recover a total while new processes have no name yet', function () {
	hmib_test_memory_insert(array('memory_measure' => 'total', 'sustained_mb' => 150, 'sustained_time' => 60));

	hmib_test_memory_walks(0, array(10 => 80, 11 => 80), array(30 => 5));
	hmib_test_memory_walks(60, array(10 => 80, 11 => 80), array(30 => 5));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	// a worker was replaced, then load moved to one forked beside the others
	hmib_test_memory_walks(120, array(10 => 40), array(12 => 120));
	hmib_test_memory_walks(180, array(10 => 40, 11 => 40), array(12 => 120));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_test_memory_walks(240, array(10 => 40, 11 => 40, 12 => 40), array(), true);
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
});

it('counts no time in which nothing was measured towards a time over a limit', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 600));

	hmib_test_memory_walks(0, array(10 => 150), array(), true);

	// missing from the performance walks for half an hour, and back with the same id
	foreach (range(60, 1740, 60) as $at) {
		hmib_test_memory_walks($at, array(), array(20 => 5));
	}

	hmib_test_memory_walks(1800, array(10 => 150), array(), true);
	expect(hmib_test_memory_transitions())->toBe(array());
	expect(hmib_test_memory_state())->toBe(array('10', 0, 0, 1800));
});

it('does not wait for ever when the walks are never in the same collection', function (string $measure) {
	$GLOBALS['__test_format_i18n'] = true;

	hmib_test_memory_insert(array('memory_measure' => $measure, 'sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_walks(0, array(10 => 150), array(30 => 5));
	hmib_test_memory_walks(60, array(10 => 150), array(30 => 5));

	// stopped, with a new process at every collection; 2 missed of 600 seconds
	hmib_test_memory_walks(2160, array(), array(30 => 5));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));

	hmib_test_memory_walks(2220, array(), array(30 => 5));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
	expect(hmib_test_memory_alarm()['summary'])->toBe('one: nginx is not running');
})->with(array('largest', 'total'));

it('waits as long as a performance collection that is the slower one takes', function () {
	$GLOBALS['__test_config']['hmib_hrSWRunPerf_freq'] = '3600';
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_walks(0, array(10 => 150), array(), true);
	hmib_test_memory_walks(3600, array(10 => 150), array(), true);

	hmib_test_memory_walks(7200, array(), array(20 => 150));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised'));
});

it('ends the alarms of a restarted total while another process has no name yet', function () {
	$GLOBALS['__test_format_i18n'] = true;

	hmib_test_memory_insert(array('memory_measure' => 'total', 'sustained_mb' => 100, 'sustained_time' => 60));
	hmib_test_memory_walks(0, array(10 => 150), array(), true);
	hmib_test_memory_walks(60, array(10 => 150), array(), true);

	// a name walk of its own has named the new process
	hmib_test_memory_walks(120, array(20 => 50), array(30 => 5));
	expect(hmib_test_memory_transitions())->toBe(array('memory_sustained:raised', 'memory_sustained:recovered'));
	expect(hmib_test_memory_alarm()['summary'])->toBe('one: nginx was restarted');
});

it('sees a dip of the surviving workers while a new one has no name yet', function () {
	hmib_test_memory_insert(array('sustained_mb' => 100, 'sustained_time' => 600));

	hmib_test_memory_walks(0, array(10 => 150, 11 => 150), array(), true);

	// worker 11 is recycled, and the other is under the limit for a while
	foreach (range(60, 540, 60) as $at) {
		hmib_test_memory_walks($at, array(10 => $at === 300 ? 50 : 150), array(12 => 50));
	}

	hmib_test_memory_walks(600, array(10 => 150, 12 => 150), array(), true);
	expect(hmib_test_memory_transitions())->toBe(array());
	expect(hmib_test_memory_state())->toBe(array('10,12', 0, 0, 360));
});
