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

// This file loads first, so these stand for every unit test: keep them the same
// as in discovery_test.php, with Cacti core's parameters.
if (!function_exists('debug')) {
	function debug($message) {
		$GLOBALS['__debug_out'][] = (string) $message;
	}
}

require_once __DIR__ . '/../support/snmp.php';

beforeAll(function () {
	foreach (array('health', 'locks', 'events', 'thresholds', 'alarms', 'watch') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}

	hmib_test_define_function('poller_hmib.php', 'checkHost');
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_request_failed');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_error_text');
	hmib_test_define_function('poller_hmib.php', 'collect_hrSystem', 'hmib_real_collect_hrSystem');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['__test_config']           = array('hmib_alert_collection_failures' => '3', 'hmib_hrSWRun_freq' => '300',
		'hmib_hrStorage_freq' => '300', 'hmib_hrProcessor_freq' => '300', 'hmib_hrSWRunPerf_freq' => '300');
	$GLOBALS['__walks']                 = array();
	$GLOBALS['__gets']                  = array();
	$GLOBALS['__walk_error']            = '';
	$GLOBALS['snmp_errors']             = 0;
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

	// The alarms raised or with a streak, as evaluation reads them.
	hmib_test_mock_db('db_fetch_assoc_prepared', "kind = 'collection_failed'", function () {
		$rows = array();

		foreach (array('hrSystem', 'hrSWRun', 'hrSWRunPerf', 'hrStorage', 'hrProcessor') as $subject) {
			$row = hmib_test_coll_row($subject);

			if (($row['status'] ?? '') === 'raised' || ($row['streak'] ?? 0) > 0) {
				$rows[] = array('subject' => $subject, 'status' => $row['status']);
			}
		}

		return $rows;
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'LEFT JOIN host', function ($sql, $params) {
		$subject = end($params);

		return in_array($subject, hmib_test_coll_open(), true) ? array(array('host_id' => 5, 'kind' => 'collection_failed',
			'subject' => $subject, 'summary' => '', 'hostname' => 'h5', 'description' => 'host five', 'poller_id' => 1)) : array();
	});

	$cache = &hmib_collector_status_cache();
	$cache = array();
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	$GLOBALS['snmp_error']              = '';
	unset($GLOBALS['__real_hrSystem'], $GLOBALS['__hrswrun_status'], $GLOBALS['__has_hr_mib'], $GLOBALS['manual'], $GLOBALS['__alarm_rows']);
});

function hmib_test_coll_host(array $extra = array()): array {
	return $extra + array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => 1, 'status' => '3');
}

function hmib_test_coll_row(string $subject): array {
	return db_fetch_row_prepared('SELECT * FROM plugin_hmib_alarms WHERE alarm_key = ? FOR UPDATE', array('hmib:5:collection_failed:' . $subject));
}

/** The subjects whose alarm is raised. */
function hmib_test_coll_open(): array {
	return array_values(array_filter(array('hrSystem', 'hrSWRun', 'hrSWRunPerf', 'hrStorage', 'hrProcessor'), function ($subject) {
		return (hmib_test_coll_row($subject)['status'] ?? '') === 'raised';
	}));
}

/** A watch rule that applies to the Device. */
function hmib_test_coll_rule(): void {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array(array('id' => '7', 'name' => 'nginx')));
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

it('counts hrSWRun only when a watch rule applies', function () {
	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array());

	hmib_test_mock_db('db_fetch_row_prepared', 'hrs.host_type', array('host_type' => '4'));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', function ($sql, $params) {
		expect($params)->toBe(array(5, 4));

		return array(array('id' => '7'));
	});

	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array('raised hrSWRun'));
});

it('counts hrSWRunPerf only when a watch rule has a memory condition', function () {
	hmib_test_coll_rule();
	expect(hmib_test_coll_run(array('hrSWRunPerf' => 'failed')))->toBe(array());

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array(array('id' => '7', 'name' => 'nginx'),
		array('id' => '8', 'name' => 'nginx', 'sustained_mb' => '100', 'sustained_time' => '600')));
	expect(hmib_test_coll_run(array('hrSWRunPerf' => 'failed')))->toBe(array('raised hrSWRunPerf'));
});

it('writes nothing for a failed hrSWRun when the watch rules cannot be read', function (string $function, string $query) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array(array('id' => '7')));
	hmib_test_mock_db($function, $query, false);

	expect(hmib_test_coll_run(array('hrSWRun' => 'failed')))->toBe(array());
	expect($GLOBALS['__alarm_rows'])->toBe(array());
})->with(array(
	array('db_fetch_row_prepared', 'hrs.host_type'),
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

it('neither counts nor recovers an empty hrSystem', function () {
	hmib_test_coll_run(array('hrSystem' => 'failed'));
	$before = hmib_test_coll_row('hrSystem');

	expect(hmib_test_coll_run(array('hrSystem' => 'empty')))->toBe(array('raised hrSystem'));
	expect(hmib_test_coll_row('hrSystem'))->toBe($before);
});

/** Raises one collector's alarm with everything applying. */
function hmib_test_coll_raise(string $collector): void {
	hmib_test_coll_rule();

	expect(hmib_test_coll_run(array($collector => 'failed')))->toBe(array('raised ' . $collector));
}

/** Evaluates a cycle in which the collector did not run, then one forced failure. */
function hmib_test_coll_expect_closed(string $collector): void {
	hmib_alarms_evaluate_collection(hmib_test_coll_host(), array());

	expect(hmib_test_coll_events())->toBe(array('raised ' . $collector, 'recovered ' . $collector));

	$outbox = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'], 'INSERT INTO plugin_hmib_alarm_outbox');
	}));

	expect(json_decode($outbox[1]['params'][4], true)['details'])->toBe('collector no longer checked');

	// Nor does it come back.
	expect(hmib_test_coll_run(array($collector => 'failed')))->toHaveCount(2);
}

it('closes the hrSWRun alarm once no watch rule applies', function () {
	hmib_test_coll_raise('hrSWRun');
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', array());

	hmib_test_coll_expect_closed('hrSWRun');
});

it('closes a threshold table alarm once thold takes over', function (string $collector) {
	hmib_test_coll_raise($collector);
	$GLOBALS['__test_disabled_plugins'] = array();

	hmib_test_coll_expect_closed($collector);
})->with(array('hrStorage', 'hrProcessor'));

it('closes an alarm once its collector is disabled', function (string $collector, ?array $type_row) {
	hmib_test_coll_raise($collector);

	if ($type_row === null) {
		$GLOBALS['__test_config']['hmib_' . $collector . '_freq'] = '-1';
	} else {
		hmib_test_mock_db('db_fetch_row_prepared', 'hrs.host_type', $type_row);
	}

	hmib_test_coll_expect_closed($collector);
})->with(array(
	'globally'            => array('hrStorage', null),
	'for the OS type'     => array('hrStorage', array('host_type' => '4', 'hrStorage_freq' => '-1')),
	'processes, globally' => array('hrSWRun', null),
));

it('keeps open alarms when it cannot tell whether the collector is still checked', function (string $function, string $query) {
	hmib_test_coll_raise('hrSWRun');
	hmib_test_mock_db($function, $query, false);

	hmib_alarms_evaluate_collection(hmib_test_coll_host(), array());

	expect(hmib_test_coll_events())->toBe(array('raised hrSWRun'));
})->with(array(
	array('db_fetch_assoc_prepared', 'SELECT subject'),
	array('db_fetch_row_prepared', 'hrs.host_type'),
	array('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch'),
));

it('ignores collectors no alarm depends on', function () {
	expect(hmib_test_coll_run(array('hrDevices' => 'failed', 'hrSWInstalled' => 'empty')))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('writes nothing for healthy collectors without an alarm row', function () {
	hmib_test_coll_rule();
	$GLOBALS['__test_config'] += array('hmib_hrSWRun_freq' => '300');

	hmib_alarms_evaluate_collection(hmib_test_coll_host(), array('hrSystem' => 'ok', 'hrSWRun' => 'ok', 'hrStorage' => 'ok', 'hrProcessor' => 'ok'));

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array());
});

it('recovers on the next ok outcome', function () {
	hmib_test_coll_run(array('hrSystem' => 'failed', 'hrStorage' => 'failed'));

	// thold takes over, or a watch rule goes away: an ok still recovers.
	$GLOBALS['__test_disabled_plugins'] = array();

	expect(array_slice(hmib_test_coll_run(array('hrSystem' => 'ok', 'hrStorage' => 'ok'), 1), 2))
		->toBe(array('recovered hrStorage', 'recovered hrSystem'));
});

it('starts counting again after an ok', function () {
	hmib_test_coll_run(array('hrSystem' => 'failed'), 2);
	hmib_test_coll_run(array('hrSystem' => 'ok'), 1);

	expect(hmib_test_coll_run(array('hrSystem' => 'failed'), 2))->toBe(array());
});

/** checkHost() for Device 5 with the collectors replaced by recorders. */
function hmib_test_coll_check(string $system_status, array $config = array()): void {
	$GLOBALS['__test_config'] = $config + array_fill_keys(array('hmib_hrDevices_freq', 'hmib_hrSWRun_freq', 'hmib_hrSWRunPerf_freq',
		'hmib_hrSWInstalled_freq', 'hmib_hrStorage_freq', 'hmib_hrProcessor_freq'), '0');
	$GLOBALS['__test_config']['hmib_alert_collection_failures'] = $config['hmib_alert_collection_failures'] ?? '1';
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

it('raises when the real hrSystem walk times out on a Device that is up', function () {
	// Core answers a timed out walk with no rows and no error; only the GET fails.
	$GLOBALS['hrSystem']        = array('date' => '.1.3.6.1.2.1.25.1.2.0');
	$recorded                   = array();

	$host = hmib_test_coll_host(array_fill_keys(array('snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), ''));

	hmib_test_coll_check('unused');
	$GLOBALS['__real_hrSystem'] = true;
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', $host);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT collector, status', function () use (&$recorded) {
		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (str_contains($call['sql'], 'INSERT INTO plugin_hmib_collector_status')) {
				$recorded = array(array('collector' => $call['params'][1], 'status' => $call['params'][2]));
			}
		}

		return $recorded;
	});
	$GLOBALS['__test_db_calls']                                 = array();
	$GLOBALS['__alarm_rows']                                    = array();
	$GLOBALS['__test_config']['hmib_alert_collection_failures'] = '2';

	foreach (array(1, 2) as $run) {
		$cache = &hmib_collector_status_cache();
		$cache = array();

		checkHost(5);

		expect($recorded)->toBe(array(array('collector' => 'hrSystem', 'status' => 'failed')));
		expect(hmib_test_coll_row('hrSystem')['streak'])->toBe($run);
	}

	expect(hmib_test_coll_events())->toBe(array('raised hrSystem'));
});

it('records empty when the agent answers but has no Host Resources MIB, and stores the RAM size of one that has', function () {
	$GLOBALS['__gets']['.1.3.6.1.2.1.1.3.0'] = '12345';
	$GLOBALS['hrSystem']                    = array();

	$host = hmib_test_coll_host(array_fill_keys(array('snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), ''));

	expect(hmib_real_collect_hrSystem($host))->toBeFalse();

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'], 'INSERT INTO plugin_hmib_collector_status');
	}));

	expect($writes[0]['params'][2])->toBe('empty');

	$GLOBALS['hrSystem']                         = array('processes' => '.1.3.6.1.2.1.25.1.6.0', 'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0');
	$GLOBALS['__walks']['.1.3.6.1.2.1.25.1']     = array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '120'));
	// With HOST-RESOURCES-MIB loaded on the poller, the raw answer keeps its type and unit.
	foreach (array(array('8160760', '8160760'), array('INTEGER: 16321520 KBytes', '16321520')) as [$answer, $size]) {
		$GLOBALS['__gets']['.1.3.6.1.2.1.25.2.2.0'] = $answer;
		$GLOBALS['__test_db_calls']                  = array();

		expect(hmib_real_collect_hrSystem($host))->toBeTrue();
		expect(array_merge(...array_column($GLOBALS['__test_db_calls'], 'params')))->toContain($size);
	}
});

it('clears the host uptime of a full answer without it, and the RAM size of an agent that lacks it', function (string $mib2_error) {
	$GLOBALS['hrSystem'] = array('uptime' => '.1.3.6.1.2.1.25.1.1.0', 'processes' => '.1.3.6.1.2.1.25.1.6.0', 'hrMemorySize' => '.1.3.6.1.2.1.25.2.2.0', 'sysName' => '.1.3.6.1.2.1.1.5.0');
	$GLOBALS['__walks']  = array(
		'.1.3.6.1.2.1.25.1' => array(array('oid' => '.1.3.6.1.2.1.25.1.6.0', 'value' => '120')),
		'.1.3.6.1.2.1.1'    => $mib2_error === '' ? array(array('oid' => '.1.3.6.1.2.1.1.5.0', 'value' => 'six')) : array(),
	);
	$GLOBALS['__gets']   = array('.1.3.6.1.2.1.25.2.2.0' => 'No Such Instance currently exists at this OID');

	$host = hmib_test_coll_host(array_fill_keys(array('snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'max_oids'), ''));

	expect(hmib_real_collect_hrSystem($host))->toBeTrue();

	$update = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'UPDATE plugin_hmib_hrSystem SET')))[0];

	expect($update['sql'])->toContain('hrMemorySize = ?');
	// A partial answer, such as an empty MIB-II system group, keeps the uptime.
	expect(str_contains($update['sql'], 'uptime = ?'))->toBe($mib2_error === '');
})->with(array('full answer' => array(''), 'empty MIB-II system group' => array('empty')));

it('records no hrSystem outcome, without a warning, when the status cannot be read', function () {
	$warnings = array();

	set_error_handler(function ($number, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'SELECT collector, status', false);

	$status = hmib_get_collector_status(5);

	restore_error_handler();

	expect($status)->toBe(array());
	expect($warnings)->toBe(array());
});

it('raises hrSWRun through the poller after the configured failed walks where a watch rule applies', function () {
	hmib_test_coll_rule();

	foreach (array(1, 2, 3) as $run) {
		expect(hmib_test_coll_events())->toBe(array());

		$cache = &hmib_collector_status_cache();
		$cache = array();

		hmib_test_coll_check('ok', array('hmib_hrSWRun_freq' => '300', 'hmib_alert_collection_failures' => '3'));
	}

	expect(hmib_test_coll_events())->toBe(array('raised hrSWRun'));
});

it('asks a core that has db_current_connection() whether a transaction is open', function () {
	// Declared here, so that the tests before this one run as on a core without it; it finds the same connection.
	if (!function_exists('db_current_connection')) {
		function db_current_connection($log = true) {
			global $database_sessions, $database_hostname, $database_port, $database_default;

			return $GLOBALS['__test_current_connection'] ?? $database_sessions["$database_hostname:$database_port:$database_default"] ?? false;
		}
	}

	$GLOBALS['__test_current_connection'] = new class {
		public function inTransaction(): bool {
			return true;
		}
	};

	try {
		expect(hmib_alarm_in_transaction())->toBeTrue();
	} finally {
		unset($GLOBALS['__test_current_connection']);
	}
});
