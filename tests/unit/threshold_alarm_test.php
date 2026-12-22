<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the native threshold alarms and the hand over to thold.
 */

beforeAll(function () {
	foreach (array('health', 'thresholds', 'alarms', 'remote') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_config_writes']    = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['__test_config']           = array();
	$GLOBALS['hmib_on_behalf']          = false;
	$GLOBALS['__th_rows']               = array();
	$GLOBALS['__th_storage']            = array();
	$GLOBALS['__th_cpu']                = array();

	// Alarm rows that follow the INSERTs and UPDATEs made to them.
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', function ($sql, $params) {
		hmib_test_th_replay();

		return $GLOBALS['__th_rows'][$params[0]] ?? array();
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT kind, subject', function () {
		return array_values(hmib_test_th_open());
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'LEFT JOIN host', function ($sql, $params) {
		$kinds   = array_values(array_intersect($params, HMIB_THRESHOLD_KINDS));
		$by_subj = str_contains($sql, 'a.subject = ?');
		$rows    = array();

		foreach (hmib_test_th_open() as $row) {
			if (in_array($row['kind'], $kinds, true) && (!$by_subj || $row['subject'] === end($params))) {
				$rows[] = $row + array('host_id' => 5, 'summary' => '', 'hostname' => 'h5', 'description' => 'host five', 'poller_id' => 1);
			}
		}

		return $rows;
	});
	hmib_test_mock_db('db_fetch_row', 'COUNT(*) AS alarms', function () {
		return array('alarms' => count(hmib_test_th_open()));
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrStorage', function () {
		return $GLOBALS['__th_storage'];
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrProcessor', function () {
		return $GLOBALS['__th_cpu'];
	});
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	unset($GLOBALS['__th_rows'], $GLOBALS['__th_storage'], $GLOBALS['__th_cpu']);
});

/** Applies the alarm writes made so far to the fake rows. */
function hmib_test_th_replay(): void {
	$rows = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_starts_with($call['sql'], 'INSERT INTO plugin_hmib_alarms')) {
			list($key, $host_id, $kind, $subject) = $call['params'];
			$rows[$key] ??= array('id' => count($rows) + 1, 'alarm_key' => $key, 'host_id' => $host_id, 'kind' => $kind,
				'subject' => $subject, 'status' => 'cleared', 'severity' => '', 'episode' => 0, 'sequence' => 0, 'streak' => 0, 'summary' => '');
		} elseif (str_starts_with($call['sql'], 'UPDATE plugin_hmib_alarms')) {
			foreach ($rows as &$row) {
				if ($row['id'] === end($call['params'])) {
					list($row['status'], $row['severity'], $row['episode'], $row['sequence'], $row['streak']) = $call['params'];
				}
			}

			unset($row);
		}
	}

	$GLOBALS['__th_rows'] = $rows;
}

function hmib_test_th_open(): array {
	hmib_test_th_replay();

	return array_filter($GLOBALS['__th_rows'], function ($row) {
		return $row['status'] === 'raised';
	});
}

/** 'transition key severity' of every event written, in order. */
function hmib_test_th_events(): array {
	$events = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'], 'INSERT INTO plugin_hmib_alarm_outbox')) {
			$event    = json_decode($call['params'][4], true);
			$events[] = $event['transition'] . ' ' . substr($event['alarm_key'], strlen('hmib:5:')) . ' ' . $event['severity'];
		}
	}

	return $events;
}

function hmib_test_th_volume(int $index, int $type, string $description, int $size, int $used): array {
	return array('index' => $index, 'type' => $type, 'description' => $description, 'size' => $size, 'used' => $used, 'allocationUnits' => 1024);
}

function hmib_test_th_run(array $outcomes = array('hrStorage' => 'ok'), array $host = array()): array {
	hmib_alarms_evaluate_thresholds($host + array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => 1, 'status' => '3'), $outcomes);

	return hmib_test_th_events();
}

it('treats filesystem-typed rows as disks', function () {
	$rows = array(
		hmib_test_th_volume(1, 29, '/var', 100, 10),
		hmib_test_th_volume(2, 30, '/tmp (tmpfs)', 100, 10),
		hmib_test_th_volume(3, 14, '/', 100, 10),
		hmib_test_th_volume(4, 51, '/data', 100, 10),
		hmib_test_th_volume(5, 12, 'Physical memory', 100, 10),
		hmib_test_th_volume(6, 52, 'other', 100, 10),
	);

	expect(array_column(hmib_storage_candidates($rows, hmib_storage_regex(HMIB_STORAGE_IGNORE_DEFAULT)), 'index'))->toBe(array(1, 3, 4));
});

it('skips zero-size rows', function () {
	expect(hmib_storage_candidates(array(hmib_test_th_volume(1, 14, '/', 0, 0)), null))->toBe(array());
	expect(hmib_storage_percent(hmib_test_th_volume(1, 14, '/', 0, 0)))->toBeNull();
});

it('handles signed overflow', function () {
	expect(hmib_storage_percent(hmib_test_th_volume(1, 14, '/', -1000, 1073741824)))
		->toEqualWithDelta(1073741824 / 2147484647 * 100, 0.0001);
	expect(hmib_storage_percent(hmib_test_th_volume(1, 14, '/', -1000, -500)))
		->toEqualWithDelta(2147484147 / 2147484647 * 100, 0.0001);
	// still a candidate although the stored size is negative
	expect(hmib_storage_candidates(array(hmib_test_th_volume(1, 14, '/', -1000, 1)), null))->toHaveCount(1);
});

it('raises warning then updates to critical then recovers', function () {
	foreach (array(75, 95, 50) as $used) {
		$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, $used));
		hmib_test_th_run();
	}

	expect(hmib_test_th_events())->toBe(array('raised storage:31 warning', 'updated storage:31 critical', 'recovered storage:31 clear'));
});

it('writes nothing for healthy volumes without an open alarm', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 10));

	hmib_test_th_run();

	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('alarms on memory without buffers and cache', function () {
	$GLOBALS['__th_storage'] = array(
		hmib_test_th_volume(1, 12, 'Physical memory', 1000, 950),
		hmib_test_th_volume(6, 11, 'Cached memory', 200, 200),
	);

	expect(hmib_test_th_run())->toBe(array('raised memory warning'));
});

it('evaluates cpu as the average hrProcessor load', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'), array('load' => '50'));

	expect(hmib_test_th_run(array('hrProcessor' => 'ok')))->toBe(array('raised cpu warning'));
});

it('evaluates only the tables collected ok', function (array $outcomes) {
	$GLOBALS['__th_cpu']     = array(array('load' => '100'));
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	expect(hmib_test_th_run($outcomes))->toBe(array());
})->with(array(array(array()), array(array('hrStorage' => 'failed', 'hrProcessor' => 'empty'))));

it('closes the alarm of a volume that disappears, only on an ok collection', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/mnt', 100, 99));
	hmib_test_th_run();
	$GLOBALS['__th_storage'] = array();

	expect(hmib_test_th_run(array('hrStorage' => 'failed')))->toHaveCount(1);
	expect(hmib_test_th_run())->toBe(array('raised storage:31 critical', 'recovered storage:31 clear'));
});

it('raises nothing without a threshold and closes what was open', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'));
	hmib_test_th_run(array('hrProcessor' => 'ok'));
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '0', 'hmib_alert_cpu_critical' => '0');

	$expected = array('raised cpu critical', 'recovered cpu clear');

	expect(hmib_test_th_run(array()))->toBe($expected);
	expect(hmib_test_th_run(array('hrProcessor' => 'ok')))->toBe($expected);
});

it('takes a level of 0 as not set', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '0');

	expect(hmib_threshold_severity(50, 'cpu'))->toBeNull();
	expect(hmib_threshold_severity(95, 'cpu'))->toBe('critical');
});

it('closes an alarm once its collector is disabled', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'));
	hmib_test_th_run(array('hrProcessor' => 'ok'));

	$GLOBALS['__test_config'] = array('hmib_hrProcessor_freq' => '300');
	expect(hmib_test_th_run(array()))->toHaveCount(1);

	$GLOBALS['__test_config'] = array('hmib_hrProcessor_freq' => '-1');
	expect(hmib_test_th_run(array()))->toBe(array('raised cpu critical', 'recovered cpu clear'));
});

it('writes nothing when a read fails, and logs it once', function (string $query) {
	$GLOBALS['__th_cpu']     = array(array('load' => '100'));
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));
	hmib_test_mock_db('db_fetch_assoc_prepared', $query, false);

	$events = hmib_test_th_run(array('hrStorage' => 'ok', 'hrProcessor' => 'ok'));

	expect(array_values(preg_grep('/storage/', $events)))->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
})->with(array('FROM plugin_hmib_hrStorage', 'SELECT kind, subject'));

it('skips down devices and collections made for a remote', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	expect(hmib_test_th_run(array('hrStorage' => 'ok'), array('status' => '1')))->toBe(array());
	$GLOBALS['hmib_on_behalf'] = true;
	expect(hmib_test_th_run())->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('does nothing in thold mode', function () {
	$GLOBALS['__test_disabled_plugins'] = array();
	$GLOBALS['__th_storage']            = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	expect(hmib_test_th_run())->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('is reached at the end of a collection', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	hmib_alarms_after_collection(array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => 1, 'status' => '3'), array('hrStorage' => 'ok'));

	expect(hmib_test_th_events())->toBe(array('raised storage:31 critical'));
});

it('closes threshold alarms when thold is enabled', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'));
	hmib_test_th_run(array('hrProcessor' => 'ok'));

	hmib_threshold_mode_sync();
	expect($GLOBALS['__test_config']['hmib_threshold_mode_last'])->toBe('native');
	expect(hmib_test_th_events())->toHaveCount(1);

	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_threshold_mode_sync();

	expect(hmib_test_th_events())->toBe(array('raised cpu critical', 'recovered cpu clear'));
	expect($GLOBALS['__test_config']['hmib_threshold_mode_last'])->toBe('thold');

	// only on the change, not on every run
	$GLOBALS['__test_db_calls'] = array();
	hmib_threshold_mode_sync();
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('tries the hand over again while alarms are still open', function () {
	hmib_test_mock_db('db_fetch_row', 'COUNT(*) AS alarms', false);
	$GLOBALS['__test_disabled_plugins'] = array();

	hmib_threshold_mode_sync();

	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_threshold_mode_last');
});

it('ignores an invalid stored pattern quietly', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => '([');
	$GLOBALS['__th_storage']  = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	// swallows the warning the @ on the compile check already hides
	set_error_handler(function () {
		return true;
	});
	$events = hmib_test_th_run();
	restore_error_handler();

	expect($events)->toBe(array('raised storage:31 critical'));
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('knows the main poller', function () {
	global $config;

	$before = $config;
	unset($config['poller_id']);
	expect(hmib_is_main())->toBeTrue();
	$config['poller_id'] = '2';
	expect(hmib_is_main())->toBeFalse();
	$config = $before;
});
