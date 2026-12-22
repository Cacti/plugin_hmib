<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for collection-failure alarms in includes/alarms.php and the
 * outcomes checkHost() hands to them.
 */

require_once __DIR__ . '/../support/collectors.php';

beforeAll(function () {
	foreach (array('health', 'locks', 'events', 'thresholds', 'alarms', 'watch') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}

	hmib_test_define_function('poller_hmib.php', 'checkHost');
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['__test_config']           = array('hmib_alert_collection_failures' => '3');
	$GLOBALS['hmib_on_behalf']          = false;
	$GLOBALS['__alarm_rows']            = array();

	// Alarm rows that follow the INSERTs and UPDATEs made to them.
	hmib_test_mock_db('db_fetch_row_prepared', 'FOR UPDATE', function ($sql, $params) {
		$key  = $params[0];
		$rows = &$GLOBALS['__alarm_rows'];
		$last = null;

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (str_starts_with($call['sql'], 'INSERT INTO plugin_hmib_alarms') && $call['params'][0] === $key && !isset($rows[$key])) {
				$rows[$key] = array('id' => count($rows) + 1, 'alarm_key' => $key, 'host_id' => 5, 'kind' => 'collection_failed',
					'status' => 'cleared', 'severity' => '', 'episode' => 0, 'sequence' => 0, 'streak' => 0, 'summary' => '');
			}
		}

		if (!isset($rows[$key])) {
			return array();
		}

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (str_starts_with($call['sql'], 'UPDATE plugin_hmib_alarms') && end($call['params']) === $rows[$key]['id']) {
				list($rows[$key]['status'], $rows[$key]['severity'], $rows[$key]['episode'], $rows[$key]['sequence'], $rows[$key]['streak']) = $call['params'];
			}
		}

		return $rows[$key];
	});

	$cache = &hmib_collector_status_cache();
	$cache = array();
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	unset($GLOBALS['__hrswrun_status'], $GLOBALS['__has_hr_mib'], $GLOBALS['manual'], $GLOBALS['__alarm_rows']);
});

function hmib_test_coll_host(array $extra = array()): array {
	return $extra + array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => 1, 'status' => '3');
}

/** 'transition subject' of every outbox row written, in order. */
function hmib_test_coll_events(): array {
	$events = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_contains($call['sql'], 'INSERT INTO plugin_hmib_alarm_outbox')) {
			$event    = json_decode($call['params'][4], true);
			$events[] = $event['transition'] . ' ' . substr($event['alarm_key'], strlen('hmib:5:collection_failed:'));
		}
	}

	return $events;
}

/** Runs the same outcomes $times times and returns the events so far. */
function hmib_test_coll_run(array $outcomes, int $times = 3, array $host = array()): array {
	for ($i = 0; $i < $times; $i++) {
		hmib_alarms_evaluate_collection(hmib_test_coll_host($host), $outcomes);
	}

	return hmib_test_coll_events();
}

it('raises after the configured failures while the device is up', function () {
	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 2))->toBe(array());
	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 1))->toBe(array('raised hrSystem'));
	expect($GLOBALS['__alarm_rows']['hmib:5:collection_failed:hrSystem']['severity'])->toBe('major');
});

it('falls back to 3 failures when the setting is not a number of at least 1', function (string $setting) {
	$GLOBALS['__test_config']['hmib_alert_collection_failures'] = $setting;

	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 2))->toBe(array());
	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 1))->toBe(array('raised hrSystem'));
})->with(array('', 'many', '0', '-2'));

it('honours a setting of 1', function () {
	$GLOBALS['__test_config']['hmib_alert_collection_failures'] = '1';

	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 1))->toBe(array('raised hrSystem'));
});

it('ignores devices Cacti shows as down', function () {
	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 3, array('status' => '1')))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());

	// Nor does a good collection recover anything while it is down.
	hmib_test_coll_run(array('hrSystem' => 'failed'));
	$GLOBALS['__test_db_calls'] = array();

	expect(hmib_test_coll_run(array('hrSystem' => 'ok'), 1, array('status' => '1')))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('does not count collections made on behalf of a remote', function () {
	$GLOBALS['hmib_on_behalf'] = true;

	expect(hmib_test_coll_run(array('hrSystem' => 'failed')))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('counts hrSWRun only when a watch rule applies', function () {
	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array());

	hmib_test_mock_db('db_fetch_row_prepared', 'SELECT host_type', array('host_type' => '4'));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', function ($sql, $params) {
		expect($params)->toBe(array(5, 4));

		return array(array('id' => '7'));
	});

	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array('raised hrSWRun'));
});

it('writes nothing for a failed hrSWRun when the watch rules cannot be read', function (string $function, string $query) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array(array('id' => '7')));
	hmib_test_mock_db($function, $query, false);

	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array());
	expect($GLOBALS['__alarm_rows'])->toBe(array());
})->with(array(
	array('db_fetch_row_prepared', 'SELECT host_type'),
	array('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch'),
));

it('counts hrStorage and hrProcessor only in native threshold mode', function () {
	$GLOBALS['__test_disabled_plugins'] = array();

	expect(hmib_test_coll_run(array('hrStorage' => 'failed', 'hrProcessor' => 'failed')))->toBe(array());

	$GLOBALS['__test_disabled_plugins'] = array('thold');

	expect(hmib_test_coll_run(array('hrStorage' => 'failed', 'hrProcessor' => 'failed')))->toBe(array('raised hrStorage', 'raised hrProcessor'));
});

it('treats empty like failed for dependent tables but not for hrSystem', function () {
	expect(hmib_test_coll_run(array('hrSystem' => 'empty', 'hrStorage' => 'empty')))->toBe(array('raised hrStorage'));
});

it('ignores collectors no alarm depends on', function () {
	expect(hmib_test_coll_run(array('hrDevices' => 'failed', 'hrSWInstalled' => 'empty', 'hrSWRunPerf' => 'failed')))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('recovers on the next ok outcome', function () {
	hmib_test_coll_run(array('hrSystem' => 'failed', 'hrStorage' => 'failed'));

	// thold takes over, or a watch rule goes away: an ok still recovers.
	$GLOBALS['__test_disabled_plugins'] = array();

	expect(array_slice(hmib_test_coll_run(array('hrSystem' => 'ok', 'hrStorage' => 'ok'), 1), 2))
		->toBe(array('recovered hrSystem', 'recovered hrStorage'));
});

it('starts counting again after an ok', function () {
	hmib_test_coll_run(array('hrSystem' => 'failed'), 2);
	hmib_test_coll_run(array('hrSystem' => 'ok'), 1);

	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 2))->toBe(array());
});

/** checkHost() for Device 5 with the collectors replaced by recorders. */
function hmib_test_coll_check(string $system_status, array $config = array()): void {
	$GLOBALS['__test_config'] += $config + array_fill_keys(array('hmib_hrDevices_freq', 'hmib_hrSWRun_freq', 'hmib_hrSWRunPerf_freq',
		'hmib_hrSWInstalled_freq', 'hmib_hrStorage_freq', 'hmib_hrProcessor_freq'), '0');
	$GLOBALS['__test_config']['hmib_alert_collection_failures'] = '1';
	$GLOBALS['forcerun'] = false;
	$GLOBALS['start']    = 1000000.0;
	$GLOBALS['seed']     = 77;
	$GLOBALS['key']      = '';

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', hmib_test_coll_host());
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT collector, status', array(
		array('collector' => 'hrSystem', 'status' => $system_status),
		// Left over from an earlier run: not due now, so not this cycle's outcome.
		array('collector' => 'hrProcessor', 'status' => 'failed'),
	));

	checkHost(5);
}

it('evaluates the collectors run this cycle at the end of a Device', function () {
	$GLOBALS['__hrswrun_status'] = 'ok';

	hmib_test_coll_check('failed', array('hmib_hrStorage_freq' => '300', 'hmib_hrSWRun_freq' => '300'));

	// hrProcessor's stored 'failed' is from an earlier cycle: it is not counted.
	expect(hmib_test_coll_events())->toBe(array('raised hrSystem', 'raised hrStorage'));
});

it('hands the storage and processor outcomes to the alarms', function () {
	hmib_test_coll_check('ok', array('hmib_hrStorage_freq' => '300', 'hmib_hrProcessor_freq' => '300'));

	expect(hmib_test_coll_events())->toBe(array('raised hrStorage', 'raised hrProcessor'));
});

it('evaluates a Device without the Host Resources MIB before returning', function () {
	$GLOBALS['__has_hr_mib'] = false;

	hmib_test_coll_check('failed');

	expect(hmib_test_coll_events())->toBe(array('raised hrSystem'));
});

it('never evaluates on a Poll Now', function (bool $has_mib) {
	$GLOBALS['__has_hr_mib'] = $has_mib;
	$GLOBALS['manual']       = true;

	hmib_test_coll_check('failed', array('hmib_hrStorage_freq' => '300'));

	expect(hmib_test_coll_events())->toBe(array());
	expect($GLOBALS['__alarm_rows'])->toBe(array());
})->with(array(true, false));
