<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the memory conditions of watch rules in includes/watch.php:
 * durations, what is measured, restart and warm-up tracking, and growth.
 */

beforeAll(function () {
	foreach (array('health', 'locks', 'events', 'alarms', 'watch') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
});

function hmib_test_memory_rule(array $extra = array()): array {
	return $extra + array('id' => '7', 'name' => 'nginx', 'match_type' => 'exact', 'memory_measure' => 'largest', 'memory_warmup' => '0',
		'growth_percent' => '0', 'growth_min_mb' => '0', 'growth_period' => '0', 'sustained_mb' => '0', 'sustained_time' => '0',
		'repeated_mb' => '0', 'repeated_count' => '0', 'repeated_window' => '0');
}

it('reads a duration of minutes, hours or days', function (string $text, ?int $seconds) {
	expect(hmib_duration_seconds($text))->toBe($seconds);
})->with(array(
	array('30m', 1800), array(' 24H ', 86400), array('14 d', 1209600), array('', 0), array('0m', 0),
	array('30', null), array('m', null), array('-5m', null), array('1.5h', null), array('5m3', null), array("5m\n5m", null), array('99999999d', null),
));

it('writes a duration in its largest whole unit', function (int $seconds, string $text) {
	expect(hmib_duration_text($seconds))->toBe($text);
	expect(hmib_duration_seconds($text))->toBe($seconds);
})->with(array(array(0, ''), array(1800, '30m'), array(5400, '90m'), array(7200, '2h'), array(1209600, '14d')));

it('takes a condition as set only when all it needs is set', function () {
	$rule = hmib_test_memory_rule();

	expect(hmib_watch_memory_kinds($rule))->toBe(array());
	expect(hmib_watch_memory_kinds(hmib_test_memory_rule(array('growth_percent' => '20'))))->toBe(array());
	expect(hmib_watch_memory_kinds(hmib_test_memory_rule(array('repeated_mb' => '5', 'repeated_count' => '2'))))->toBe(array());
	expect(hmib_watch_memory_kinds(hmib_test_memory_rule(array('growth_percent' => '20', 'growth_period' => '60'))))->toBe(array('memory_growth'));
	expect(hmib_watch_memory_kinds(hmib_test_memory_rule(array('sustained_mb' => '5', 'sustained_time' => '60', 'repeated_mb' => '5', 'repeated_count' => '2', 'repeated_window' => '60'))))
		->toBe(array('memory_sustained', 'memory_repeated'));
	// a row from before the columns existed
	expect(hmib_watch_memory_kinds(array('id' => 1)))->toBe(array());
});

it('measures the largest matching process or their total', function () {
	$processes = array(
		array('index' => '10', 'name' => 'nginx', 'perfMemory' => '300'),
		array('index' => '11', 'name' => 'nginx', 'perfMemory' => '500'),
		array('index' => '12', 'name' => 'nginx-debug', 'perfMemory' => '900'),
	);

	expect(hmib_watch_memory_reading($processes, hmib_test_memory_rule()))->toBe(array('pids' => array(10, 11), 'kb' => 500, 'name' => 'nginx'));
	expect(hmib_watch_memory_reading($processes, hmib_test_memory_rule(array('memory_measure' => 'total'))))->toBe(array('pids' => array(10, 11), 'kb' => 800, 'name' => 'nginx'));
	// a wildcard names the process that is largest
	expect(hmib_watch_memory_reading($processes, hmib_test_memory_rule(array('name' => 'nginx*', 'match_type' => 'wildcard'))))
		->toBe(array('pids' => array(10, 11, 12), 'kb' => 900, 'name' => 'nginx-debug'));
	expect(hmib_watch_memory_reading(array(), hmib_test_memory_rule()))->toBe(array('pids' => array(), 'kb' => 0, 'name' => ''));
});

it('starts the warm-up when a process is first seen and again when none of its processes survives', function () {
	$first = hmib_watch_memory_track(null, array(10, 11), 1000);
	expect($first)->toBe(array('pids' => array(10, 11), 'since' => 1000, 'restarted' => 0));

	// one worker of the pool was replaced
	$same = hmib_watch_memory_track($first, array(11, 12), 2000);
	expect($same)->toBe(array('pids' => array(11, 12), 'since' => 1000, 'restarted' => 0));

	$again = hmib_watch_memory_track($same, array(20), 3000);
	expect($again)->toBe(array('pids' => array(20), 'since' => 3000, 'restarted' => 1));
	expect(hmib_watch_memory_track($again, array(20), 4000))->toBe($again);
});

it('compares the averages at both ends of the period', function () {
	$window = array('first' => 0, 'from_total' => 2048 * 4, 'from_readings' => 4, 'to_total' => 3072 * 2, 'to_readings' => 2);

	// 1024 KB more between averages that are 14 - 1 days apart
	expect(hmib_watch_memory_growth($window, 14 * 86400, 86400, 14 * 86400))
		->toBe(array('from' => 2048.0, 'to' => 3072.0, 'percent' => 50.0, 'per_day' => 1024 / (13 * 86400) * 86400));
});

it('cannot tell the growth without readings at both ends or over the whole period', function (array $change) {
	$window = $change + array('first' => 0, 'from_total' => 100, 'from_readings' => 1, 'to_total' => 300, 'to_readings' => 1);

	expect(hmib_watch_memory_growth($window, 86400, 3600, 86400))->toBeNull();
})->with(array(
	'nothing stored'     => array(array('first' => null)),
	'too little history' => array(array('first' => 1)),
	'no start'           => array(array('from_total' => null, 'from_readings' => null)),
	'no end'             => array(array('to_total' => null, 'to_readings' => 0)),
	'zero at the start'  => array(array('from_total' => 0)),
));

it('averages over the set time, but never more than half the period', function () {
	expect(hmib_watch_memory_average(14 * 86400))->toBe(86400);
	expect(hmib_watch_memory_average(7200))->toBe(3600);

	$GLOBALS['__test_config']['hmib_alert_process_average'] = '6h';
	expect(hmib_watch_memory_average(14 * 86400))->toBe(21600);

	foreach (array('', '0m', 'x') as $unusable) {
		$GLOBALS['__test_config']['hmib_alert_process_average'] = $unusable;
		expect(hmib_watch_memory_average(14 * 86400))->toBe(86400);
	}
});

it('keeps hourly averages, or finer ones when the averaging time is short', function () {
	expect(hmib_watch_memory_bucket(86400))->toBe(3600);
	expect(hmib_watch_memory_bucket(3600))->toBe(900);
	expect(hmib_watch_memory_bucket(120))->toBe(60);
});

it('takes the clear level and the missed collections from the settings', function () {
	expect(hmib_watch_memory_clear_share())->toBe(0.9);
	expect(hmib_watch_memory_max_gap(60))->toBe(210);

	$GLOBALS['__test_config'] = array('hmib_alert_process_clear' => '75', 'hmib_alert_process_missed' => '0', 'poller_interval' => '300');
	expect(hmib_watch_memory_clear_share())->toBe(0.75);
	// a collection cannot come more often than the poller runs
	expect(hmib_watch_memory_max_gap(60))->toBe(450);

	$GLOBALS['__test_config'] = array('hmib_alert_process_clear' => '', 'hmib_alert_process_missed' => 'x');
	expect(hmib_watch_memory_clear_share())->toBe(0.9);
	expect(hmib_watch_memory_max_gap(60))->toBe(210);
});

it('names the memory alarms', function () {
	require_once __DIR__ . '/../../includes/summary.php';

	foreach (array('process_restart', ...array_keys(HMIB_WATCH_MEMORY_KINDS)) as $kind) {
		expect(HMIB_ALARM_KINDS)->toContain($kind);
		expect(strlen($kind))->toBeLessThanOrEqual(20);
		expect(hmib_alarm_kind_label($kind))->not->toBe($kind);
	}
});
