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
	foreach (array('health', 'thresholds', 'alarms', 'remote', 'thold') as $file) {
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
	$GLOBALS['__th_rows']               = array();
	$GLOBALS['__th_storage']            = array();
	$GLOBALS['__th_cpu']                = array();

	// Alarm rows that follow the INSERTs and UPDATEs made to them.
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', function ($sql, $params) {
		hmib_test_th_replay();

		return $GLOBALS['__th_rows'][$params[0]] ?? array();
	});
	// raised or with a streak, as the evaluation reads them
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT kind, subject', function () {
		hmib_test_th_replay();

		return array_values(array_filter($GLOBALS['__th_rows'], function ($row) {
			return $row['status'] === 'raised' || $row['streak'] > 0;
		}));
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
	unset($GLOBALS['__test_format_i18n']);
	unset($GLOBALS['__th_rows'], $GLOBALS['__th_storage'], $GLOBALS['__th_cpu']);
});

/**
 * Rebuilds the fake alarm rows from the writes made so far.
 *
 * @return void
 */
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

/**
 * The fake alarms that are raised.
 *
 * @return array Rows keyed by alarm key.
 */
function hmib_test_th_open(): array {
	hmib_test_th_replay();

	return array_filter($GLOBALS['__th_rows'], function ($row) {
		return $row['status'] === 'raised';
	});
}

/**
 * 'transition key severity' of every event written, in order.
 *
 * @return string[]
 */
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

/**
 * A plugin_hmib_hrStorage row.
 *
 * @param int    $index       The storage index.
 * @param int    $type        The plugin_hmib_types id.
 * @param string $description The volume.
 * @param int    $size        Size in units.
 * @param int    $used        Used units.
 *
 * @return array
 */
function hmib_test_th_volume(int $index, int $type, string $description, int $size, int $used): array {
	return array('index' => $index, 'type' => $type, 'description' => $description, 'size' => $size, 'used' => $used, 'allocationUnits' => 1024);
}

/**
 * Evaluates the thresholds of Device 5, up unless overridden.
 *
 * @param array $outcomes collector => outcome.
 * @param array $host     Host row overrides.
 *
 * @return string[] Every event written so far.
 */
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

it('never alerts on a mounted ISO, which is always full, but keeps NFS', function () {
	$rows = array(
		hmib_test_th_volume(1, 38, '/media/cdrom', 100, 100),
		hmib_test_th_volume(2, 39, '/media/iso', 100, 100),
		hmib_test_th_volume(3, 40, '/mnt/nfs', 100, 100),
	);

	expect(array_column(hmib_storage_candidates($rows, null), 'index'))->toBe(array(3));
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

/**
 * bsnmpd (pfSense): the largest "RAM" row is a full kernel zone, not the RAM.
 *
 * @param string|false $ram_kb The hrMemorySize read, false for a failed read.
 *
 * @return void
 */
function hmib_test_th_pfsense($ram_kb): void {
	hmib_test_mock_db('db_fetch_row_prepared', 'SELECT hrMemorySize FROM plugin_hmib_hrSystem', $ram_kb === false ? false : array('hrMemorySize' => $ram_kb));
	$GLOBALS['__th_storage'] = array(
		array('index' => 1, 'type' => 12, 'description' => 'Real Memory Metrics', 'size' => 198052, 'used' => 195277, 'allocationUnits' => 4096),
		array('index' => 2, 'type' => 12, 'description' => 'UMA: pf states', 'size' => 2147483647, 'used' => 2147483647, 'allocationUnits' => 1240),
	);
}

it('raises no memory alarm when no RAM row has the RAM size the agent reports', function () {
	hmib_test_th_pfsense('8160760');

	expect(hmib_test_th_run())->toBe(array());
});

it('leaves memory alone, and says so, when the RAM size cannot be read', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(1, 12, 'Physical memory', 1000, 800));
	hmib_test_th_run();

	// Read as no size, the failure took the full kernel zone for the RAM: critical.
	hmib_test_th_pfsense(false);

	expect(hmib_test_th_run())->toBe(array('raised memory warning'));
	expect($GLOBALS['__test_cacti_log'])->toBe(array('WARNING: Device[5] memory thresholds not evaluated: unable to read the collected rows'));
});

it('evaluates cpu as the average hrProcessor load', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'), array('load' => '50'));

	hmib_test_th_run(array('hrProcessor' => 'ok'));
	expect(hmib_test_th_run(array('hrProcessor' => 'ok')))->toBe(array('raised cpu warning'));
});

it('raises a cpu alarm only after two collections in a row at or over a level', function () {
	$load = function (string $load): array {
		$GLOBALS['__th_cpu'] = array(array('load' => $load));

		return hmib_test_th_run(array('hrProcessor' => 'ok'));
	};

	expect($load('95'))->toBe(array());
	// a healthy collection starts the count again
	expect($load('10'))->toBe(array());
	expect($load('95'))->toBe(array());
	expect($load('95'))->toBe(array('raised cpu critical'));
	expect($load('10'))->toBe(array('raised cpu critical', 'recovered cpu clear'));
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

it('skips down devices', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	expect(hmib_test_th_run(array('hrStorage' => 'ok'), array('status' => '1')))->toBe(array());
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
	hmib_test_th_run(array('hrProcessor' => 'ok'));

	hmib_threshold_mode_sync();
	expect(hmib_test_th_events())->toHaveCount(1);

	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_threshold_mode_sync();

	expect(hmib_test_th_events())->toBe(array('raised cpu critical', 'recovered cpu clear'));
});

it('closes an alarm raised after the hand over on the next run', function () {
	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_threshold_mode_sync();

	// a worker that read the mode just before thold was enabled
	hmib_alarm_apply(array('id' => '5', 'poller_id' => 1), 'cpu', '', 'critical', array());
	hmib_threshold_mode_sync();

	expect(hmib_test_th_events())->toBe(array('raised cpu critical', 'recovered cpu clear'));
});

it('evaluates natively and imports nothing into a thold older than 2.0', function () {
	unset($GLOBALS['hmib_thold_version']);
	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_config', '1.8.2');
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	try {
		expect(hmib_test_th_run())->toBe(array('raised storage:31 critical'));

		hmib_threshold_mode_sync();

		// the alarm stays hmib's, and thold is never touched
		expect(hmib_test_th_events())->toBe(array('raised storage:31 critical'));
		expect(preg_grep('/thold/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	} finally {
		unset($GLOBALS['hmib_thold_version']);
	}
});

it('ignores an invalid stored pattern quietly', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => '([');
	$GLOBALS['__th_storage']  = array(hmib_test_th_volume(31, 14, '/var', 100, 99));

	$warnings = array();
	set_error_handler(function ($errno, $message) use (&$warnings) {
		// an @-silenced warning is not one
		if (error_reporting() & $errno) {
			$warnings[] = $message;
		}

		return true;
	});
	// the harness leaves E_WARNING off, which would hide an unsilenced warning too
	$level  = error_reporting(E_ALL);
	$events = hmib_test_th_run();
	error_reporting($level);
	restore_error_handler();

	expect($events)->toBe(array('raised storage:31 critical'));
	expect($warnings)->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('gives 70 and 90 to levels never saved', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '75'));

	hmib_test_th_run(array('hrProcessor' => 'ok'));
	expect(hmib_test_th_run(array('hrProcessor' => 'ok')))->toBe(array('raised cpu warning'));
});

it('raises nothing for levels saved blank and closes what was open', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));
	hmib_test_th_run();
	$GLOBALS['__test_config'] = array('hmib_alert_storage_warning' => '', 'hmib_alert_storage_critical' => '');

	$expected = array('raised storage:31 critical', 'recovered storage:31 clear');

	expect(hmib_test_th_run())->toBe($expected);
	expect(hmib_test_th_run())->toBe($expected);
});

it('updates from critical back to warning', function () {
	foreach (array(95, 75) as $used) {
		$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, $used));
		hmib_test_th_run();
	}

	expect(hmib_test_th_events())->toBe(array('raised storage:31 critical', 'updated storage:31 warning'));
});

it('keeps an open alarm when the storage rows cannot be read', function () {
	$GLOBALS['__th_storage'] = array(hmib_test_th_volume(31, 14, '/var', 100, 99));
	hmib_test_th_run();
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrStorage', false);

	expect(hmib_test_th_run())->toBe(array('raised storage:31 critical'));
});

/**
 * 'summary | threshold' of every event written, in order.
 *
 * @return string[]
 */
function hmib_test_th_texts(): array {
	$texts = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'], 'INSERT INTO plugin_hmib_alarm_outbox')) {
			$event   = json_decode($call['params'][4], true);
			$texts[] = $event['summary'] . ' | ' . $event['context']['threshold'];
		}
	}

	return $texts;
}

it('writes the levels that are on into the alert, and the one crossed', function () {
	$GLOBALS['__test_format_i18n'] = true;
	$GLOBALS['__test_config']      = array('hmib_alert_cpu_warning' => '70.5', 'hmib_alert_cpu_critical' => '85.5');

	foreach (array('90', '90', '75', '10') as $load) {
		$GLOBALS['__th_cpu'] = array(array('load' => $load));
		hmib_test_th_run(array('hrProcessor' => 'ok'));
	}

	expect(hmib_test_th_texts())->toBe(array(
		'CPU at 90.0% on host five (warning 70.5%, critical 85.5%) | 85.5',
		'CPU at 75.0% on host five (warning 70.5%, critical 85.5%) | 70.5',
		'CPU at 10.0% on host five (warning 70.5%, critical 85.5%) | 70.5',
	));
});

it('leaves a level that is off out of the alert', function (string $off, string $on, string $text) {
	$GLOBALS['__test_format_i18n'] = true;
	$GLOBALS['__test_config']      = array('hmib_alert_cpu_' . $off => '');

	foreach (array('95', '95', '10') as $load) {
		$GLOBALS['__th_cpu'] = array(array('load' => $load));
		hmib_test_th_run(array('hrProcessor' => 'ok'));
	}

	expect(hmib_test_th_texts())->toBe(array(
		"CPU at 95.0% on host five ($text) | $on",
		"CPU at 10.0% on host five ($text) | $on",
	));
})->with(array(
	array('warning', '90', 'critical 90.0%'),
	array('critical', '70', 'warning 70.0%'),
));

it('knows the main poller', function () {
	global $config;

	$before = $config;
	unset($config['poller_id']);
	expect(hmib_is_main())->toBeTrue();
	$config['poller_id'] = '2';
	expect(hmib_is_main())->toBeFalse();
	$config = $before;
});

it('keeps an open alarm, and says so, when the processor rows cannot be read', function () {
	$GLOBALS['__th_cpu'] = array(array('load' => '100'));
	hmib_test_th_run(array('hrProcessor' => 'ok'));
	hmib_test_th_run(array('hrProcessor' => 'ok'));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrProcessor', false);

	expect(hmib_test_th_run(array('hrProcessor' => 'ok')))->toBe(array('raised cpu critical'));
	expect($GLOBALS['__test_cacti_log'])->toBe(array('WARNING: Device[5] CPU thresholds not evaluated: unable to read the collected rows'));
});

it('calls no thold outdated while thold is disabled', function () {
	unset($GLOBALS['hmib_thold_version']);
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_config', '1.8.2');

	expect(hmib_thold_outdated())->toBeNull();
});
