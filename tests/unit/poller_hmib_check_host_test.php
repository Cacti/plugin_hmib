<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the per-device worker in poller_hmib.php.
 *
 * The script chdir()s, includes cli_check.php and runs at the top level, so
 * it cannot be included. checkHost() and runCollector() are cut out of the
 * source and defined here, with the collectors replaced by recorders.
 */

require_once __DIR__ . '/../support/collectors.php';

// Unset settings read as '' from the stub; the poller treats them as numbers.
function hmib_test_collector_defaults() {
	$defaults = array();

	foreach (array('hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor') as $name) {
		$defaults['hmib_' . $name . '_freq'] = '0';
	}

	return $defaults;
}

/** Gives the Device a last attempt of now for each of the collectors. */
function hmib_test_just_attempted(string ...$collectors) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_attempt)', array_map(function ($collector) {
		return array('collector' => $collector, 'attempted' => (string) (int) $GLOBALS['start']);
	}, $collectors));
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../includes/health.php';
	require_once __DIR__ . '/../../includes/locks.php';
	require_once __DIR__ . '/../../includes/events.php';
	require_once __DIR__ . '/../../includes/thresholds.php';
	require_once __DIR__ . '/../../includes/remote.php';
	require_once __DIR__ . '/../../includes/alarms.php';
	require_once __DIR__ . '/../../includes/watch.php';

	hmib_test_define_function('poller_hmib.php', 'runCollector');
	hmib_test_define_function('poller_hmib.php', 'checkHost');
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew');
	hmib_test_define_function('poller_hmib.php', 'hmib_collect_device');
	hmib_test_define_function('poller_hmib.php', 'hmib_update_summaries');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__collected']     = array();
	$GLOBALS['__has_hr_mib']    = true;
	$GLOBALS['__test_config']   = hmib_test_collector_defaults();
	$GLOBALS['forcerun']        = false;
	$GLOBALS['start']           = 1000000.0;
	$GLOBALS['seed']            = 77;
	$GLOBALS['key']             = '';
	$GLOBALS['manual']          = false;

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array('id' => '5', 'description' => 'host five', 'hostname' => 'h5'));
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
	unset($GLOBALS['__has_hr_mib'], $GLOBALS['manual'], $GLOBALS['hmib_task_rows']);
});

it('renews the Device lease before each due collector, and stops without further writes once it is lost', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrDevices_freq' => '300', 'hmib_hrSWRun_freq' => '300', 'hmib_hrStorage_freq' => '300'));
	$GLOBALS['hmib_task_rows']['host'][5] = 77;
	$GLOBALS['__affected_rows']           = 0;
	$GLOBALS['__lease']                   = array('1', '0');

	hmib_test_mock_db('db_fetch_cell_prepared', 'SELECT COUNT(*)', function ($sql, $params) {
		expect($params)->toBe(array(77, 'hmib', 'host', 5));

		return array_shift($GLOBALS['__lease']);
	});

	ob_start();
	$complete = checkHost(5);
	$output   = ob_get_clean();

	$statements = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect($complete)->toBeFalse();
	expect($GLOBALS['__collected'])->toBe(array('hrSystem', 'hrDevices'));
	expect($output)->toContain('Device[5] lock was lost');
	expect(array_filter($statements, function ($sql) {
		return str_starts_with($sql, 'UPDATE processes');
	}))->toHaveCount(2);
	expect(hmib_test_last_seen_call())->toBeNull();
	expect(end($statements))->toContain('DELETE FROM plugin_hmib_processes');
});

it('stops at the next check when the main database goes away', function (array $answers, array $collected) {
	$config = $GLOBALS['config'];

	$GLOBALS['config']['poller_id'] = 3;
	$GLOBALS['local_db_cnn_id']     = 'local connection';
	$GLOBALS['__test_config']       = array_merge(hmib_test_collector_defaults(), array('hmib_hrDevices_freq' => '300', 'hmib_hrSWRun_freq' => '300', 'hmib_hrStorage_freq' => '300', 'hmib_alert_collection_failures' => '1'));
	$before                         = null;

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => '3', 'status' => '3'));
	hmib_test_mock_db('db_fetch_cell', fn ($sql, $params, $conn, $log) => $sql === 'SELECT 1' && $log === false, function () use (&$answers, &$before) {
		$before = cacti_sizeof($GLOBALS['__test_db_calls']);

		return array_shift($answers);
	});

	try {
		expect(checkHost(5))->toBeFalse();
	} finally {
		$GLOBALS['config'] = $config;
		unset($GLOBALS['hmib_main_lost'], $GLOBALS['local_db_cnn_id']);
	}

	expect($GLOBALS['__collected'])->toBe($collected);
	expect($answers)->toBe(array());

	// No alarm, no use time and no row clean-up on a dead connection, only the mark for the next run.
	$late = array_slice($GLOBALS['__test_db_calls'], $before);
	expect(array_column($late, 'conn'))->toBe(array('local connection'));
	expect($late[0]['sql'])->toContain('hmib_remote_lost');

	// The main poller has nothing to lose.
	hmib_test_mock_db('db_fetch_cell', 'SELECT 1', false);
	expect(checkHost(5))->toBeTrue();
	expect(hmib_main_lost())->toBeFalse();
})->with(array(
	'before a collector'       => array(array('1', false), array('hrSystem', 'hrDevices')),
	'after the last collector' => array(array('1', '1', '1', false), array('hrSystem', 'hrDevices', 'hrSWRun', 'hrStorage')),
));

it('collects as before under a named Device lock, which needs no renewal', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrDevices_freq' => '300', 'hmib_hrSWRun_freq' => '300'));

	expect(checkHost(5))->toBeTrue();
	expect($GLOBALS['__collected'])->toBe(array('hrSystem', 'hrDevices', 'hrSWRun'));
});

it('marks a Poll Now done after collecting and updating the Device summaries', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '300';
	$GLOBALS['__summaries']                        = 0;

	// A source update that kept the version: memUsed cannot be NULL yet.
	hmib_test_mock_db('db_fetch_cell', 'GET_LOCK', '1');
	hmib_test_mock_db('db_fetch_row', "Field = 'memUsed'", function () {
		$migrated = cacti_sizeof(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'MODIFY `memUsed` FLOAT NULL'))) > 0;

		return array('Field' => 'memUsed', 'Null' => $migrated ? 'YES' : 'NO');
	});
	hmib_test_mock_db('db_fetch_assoc_prepared', 'cpuPercent', function () {
		$GLOBALS['__summaries'] += cacti_sizeof(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'MODIFY `memUsed` FLOAT NULL'))) ? 1 : 100;

		return array();
	});

	hmib_collect_device(5, '0123456789abcdef', true);

	$marks = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['sql'] === 'UPDATE settings SET value = ? WHERE name = ?';
	}));

	expect(array_map(function ($call) {
		return strtok($call['params'][0], ':');
	}, $marks))->toBe(array('running', 'done'));
	// The summaries ran once, after the column takes NULL.
	expect($GLOBALS['__summaries'])->toBe(1);
});

it('marks a Poll Now busy, without summaries, once the Device lock is lost', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '300';
	$GLOBALS['hmib_task_rows']['host'][5]           = 77;
	$GLOBALS['__affected_rows']                      = 0;
	$GLOBALS['__summaries']                          = 0;

	hmib_test_mock_db('db_fetch_cell_prepared', 'SELECT COUNT(*)', '0');
	hmib_test_mock_db('db_fetch_assoc_prepared', 'cpuPercent', function () {
		$GLOBALS['__summaries']++;

		return array();
	});

	ob_start();
	hmib_collect_device(5, '0123456789abcdef', true);
	ob_end_clean();

	$marks = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['sql'] === 'UPDATE settings SET value = ? WHERE name = ?';
	}));

	expect(array_map(function ($call) {
		return strtok($call['params'][0], ':');
	}, $marks))->toBe(array('running', 'busy'));
	expect($GLOBALS['__summaries'])->toBe(0);
});

/** The bound LIKE pattern that keeps batch job names out of the process history. */
function hmib_test_batch_prefix() {
	return substr((string) time(), 0, 3) . '%';
}

function hmib_test_last_seen_call() {
	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'], 'plugin_hmib_hrSWRun_last_seen') !== false && strpos($call['sql'], 'INSERT') !== false) {
			return $call;
		}
	}

	return null;
}

it('treats a missing last run or frequency as not due unless the run is forced', function () {
	expect(runCollector(100.0, null, null))->toBeFalse();
	expect(runCollector(100.0, null, 60))->toBeTrue();
	expect(runCollector(100.0, 90.0, 60))->toBeFalse();
	expect(runCollector(200.0, 90.0, 60))->toBeTrue();

	$GLOBALS['forcerun'] = true;

	expect(runCollector(100.0, 90.0, 60))->toBeTrue();
});

it('adds the performance interval to the time seen total when the performance collector ran, but not the first time', function (?string $before, string $now, int $added) {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRunPerf_freq' => '300'));
	$GLOBALS['__perf_outcome'] = $now;

	if ($before !== null) {
		hmib_test_just_attempted('hrSWRunPerf');
		hmib_test_mock_db('db_fetch_cell_prepared', "collector = 'hrSWRunPerf'", $before);
		$GLOBALS['start'] += 300;
	}

	checkHost(5);
	unset($GLOBALS['__perf_outcome']);

	expect($GLOBALS['__collected'])->toContain('hrSWRunPerf');
	expect(hmib_test_last_seen_call()['params'])->toBe(array($added, '5', hmib_test_batch_prefix()));
})->with(array(
	'ran before'                        => array('ok', 'ok', 300),
	'new, or was down'                  => array(null, 'ok', 0),
	'first good one after a failed one' => array('failed', 'ok', 0),
	'failed now'                        => array('ok', 'failed', 0),
));

it('refreshes the time seen of every process on a Poll Now without adding use time, poll after poll', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRunPerf_freq' => '300'));
	hmib_test_just_attempted('hrSWRunPerf');
	$GLOBALS['forcerun']      = true;
	$GLOBALS['manual']        = true;

	// Two Poll Now clicks a second apart: the performance collector runs both
	// times, as the run is forced, but neither adds the scheduled interval.
	foreach (array(1000000.0, 1000001.0) as $start) {
		$GLOBALS['start']           = $start;
		$GLOBALS['__collected']     = array();
		$GLOBALS['__test_db_calls'] = array();

		checkHost(5);

		$call = hmib_test_last_seen_call();

		expect($GLOBALS['__collected'])->toContain('hrSWRunPerf');
		expect($call['params'])->toBe(array(0, '5', hmib_test_batch_prefix()));
		expect($call['sql'])->toContain('last_seen=NOW()');
	}
});

it('adds nothing to the time seen total when the performance collector was not due', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRunPerf_freq' => '3600'));
	hmib_test_just_attempted('hrSWRunPerf');

	checkHost(5);

	expect($GLOBALS['__collected'])->not->toContain('hrSWRunPerf');
	expect(hmib_test_last_seen_call()['params'])->toBe(array(0, '5', hmib_test_batch_prefix()));
});

it('runs each collector only when its own interval is due', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array(
		'hmib_hrDevices_freq' => '60',
		'hmib_hrStorage_freq' => '3600',
	));
	hmib_test_just_attempted('hrStorage');

	checkHost(5);

	expect($GLOBALS['__collected'])->toBe(array('hrSystem', 'hrDevices'));
});

it('removes the launch placeholder and registers its own process lock', function () {
	$GLOBALS['key'] = '123';

	checkHost(5);

	$calls = array_slice($GLOBALS['__test_db_calls'], 0, 2);

	expect($calls[0])->toBe(array('fn' => 'db_execute_prepared', 'sql' => 'REPLACE INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (?, ?, ?)', 'params' => array(getmypid(), 77, 1)));
	expect($calls[1])->toBe(array('fn' => 'db_execute_prepared', 'sql' => 'DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', 'params' => array('123', 1)));
});

it('does nothing for a device that no longer exists', function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', false);

	checkHost(5);

	expect($GLOBALS['__collected'])->toBe(array());
	expect(hmib_test_last_seen_call())->toBeNull();
});

it('skips the other collectors and drops its lock when the device has no Host Resources MIB', function () {
	$GLOBALS['__has_hr_mib'] = false;
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrDevices_freq' => '300', 'hmib_hrStorage_freq' => '300'));

	checkHost(5);

	$calls = $GLOBALS['__test_db_calls'];

	expect($GLOBALS['__collected'])->toBe(array('hrSystem'));
	expect(hmib_test_last_seen_call())->toBeNull();
	expect(end($calls))->toBe(array('fn' => 'db_execute_prepared', 'sql' => "DELETE FROM plugin_hmib_processes\n\t\t\t\tWHERE pid = ? AND poller_id = ?", 'params' => array(getmypid(), 1)));
});

it('binds the batch job prefix when it removes the odd process history entries', function () {
	checkHost(5);

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'DELETE FROM plugin_hmib_hrSWRun_last_seen') !== false;
	}));

	expect($deletes)->toHaveCount(1);
	expect($deletes[0]['fn'])->toBe('db_execute_prepared');
	expect($deletes[0]['sql'])->toBe("DELETE FROM plugin_hmib_hrSWRun_last_seen WHERE name='' OR name LIKE ?");
	expect($deletes[0]['params'])->toBe(array(hmib_test_batch_prefix()));
});

function hmib_test_event_inserts() {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT INTO plugin_hmib_hrSWRun_events') !== false;
	}));
}

function hmib_test_mock_stopped_nginx() {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', array(
		array('name' => 'sshd', 'pids' => '100', 'up' => '1', 'since' => '1', 'is_new' => '0'),
		array('name' => 'nginx', 'pids' => '300', 'up' => '1', 'since' => '1', 'is_new' => '0'),
	));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'System Idle Process', array(
		array('name' => 'sshd', 'index' => '100'),
	));
}

it('records process events after a running-process collection that returned rows', function () {
	$GLOBALS['__test_config']   = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRun_freq' => '60'));
	$GLOBALS['__hrswrun_status'] = 'ok';
	hmib_test_mock_stopped_nginx();

	checkHost(5);

	$inserts = hmib_test_event_inserts();

	expect($inserts)->toHaveCount(1);
	expect(array_slice($inserts[0]['params'], 0, 3))->toBe(array(5, 'nginx', 'stop'));
});

it('records no process events on a Poll Now of a remote\'s Device', function (string $setting, int $poller_id, bool $records) {
	$GLOBALS['__test_config']    = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRun_freq' => '60', 'hmib_remote_collection' => $setting));
	$GLOBALS['__hrswrun_status'] = 'ok';
	$GLOBALS['manual']           = true;
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array('id' => '5', 'description' => 'host five', 'hostname' => 'h5', 'poller_id' => (string) $poller_id));
	hmib_test_mock_stopped_nginx();

	checkHost(5);
	unset($GLOBALS['__hrswrun_status']);

	$writes = array_filter($GLOBALS['__test_db_calls'], fn ($call) => preg_match('/plugin_hmib_hrSWRun_(events|state)\b/', $call['sql']) === 1);

	expect(cacti_sizeof($writes) > 0)->toBe($records);
})->with(array(
	'setting on, remote Device'  => array('on', 3, false),
	'setting off, remote Device' => array('', 3, true),
	'setting on, main Device'    => array('on', 1, true),
));

it('records no process events when the running-process collection failed or was empty', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrSWRun_freq' => '60'));
	hmib_test_mock_stopped_nginx();

	foreach (array('failed', 'empty') as $status) {
		$GLOBALS['__hrswrun_status'] = $status;

		checkHost(5);
	}

	expect(hmib_test_event_inserts())->toBe(array());
	unset($GLOBALS['__hrswrun_status']);
});

it('collects at the frequency of the Device OS type, and adds that interval to the time seen', function () {
	$GLOBALS['__test_config'] = array_merge(hmib_test_collector_defaults(), array('hmib_hrDevices_freq' => '300', 'hmib_hrSWRunPerf_freq' => '300'));
	hmib_test_mock_db('db_fetch_row_prepared', 'plugin_hmib_hrSystemTypes', array('hrDevices_freq' => '-1', 'hrSWRunPerf_freq' => '3600', 'hrStorage_freq' => '60'));

	hmib_test_just_attempted('hrSWRunPerf');
	hmib_test_mock_db('db_fetch_cell_prepared', "collector = 'hrSWRunPerf'", 'ok');
	$GLOBALS['start'] += 3600;

	checkHost(5);

	expect($GLOBALS['__collected'])->toBe(array('hrSystem', 'hrSWRunPerf', 'hrStorage'));
	expect(hmib_test_last_seen_call()['params'])->toBe(array(3600, '5', hmib_test_batch_prefix()));
});

it('stamps a scheduled worker with the master run start', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '300';

	checkHost(5);

	expect($GLOBALS['__attempt_start'])->toBe(1000000);
});

it('stamps a worker without a master start with the Device run start', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '300';
	$GLOBALS['start']                              = '';

	$before = time();

	checkHost(5);

	expect($GLOBALS['__attempt_start'])->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());
});

it('measures due time from run start to run start', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '300';

	// This run started 100 seconds before the check, and 240 after the last one.
	$GLOBALS['start'] = (float) (time() - 100);

	hmib_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_attempt)', array(array('collector' => 'hrDevices', 'attempted' => (string) (time() - 340))));

	checkHost(5);

	expect($GLOBALS['__collected'])->not->toContain('hrDevices');
});

it('keeps a table on pace when the device moves in the queue', function () {
	$GLOBALS['__test_config']['hmib_hrDevices_freq'] = '60';

	// Late in the queue of the first run, early in the queue of the next.
	$first            = time() - 100;
	$GLOBALS['start'] = (float) $first;

	checkHost(5);

	hmib_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_attempt)', array(array('collector' => 'hrDevices', 'attempted' => (string) $GLOBALS['__attempt_start'])));
	$GLOBALS['start']       = (float) ($first + 60);
	$GLOBALS['__collected'] = array();

	checkHost(5);

	expect($GLOBALS['__collected'])->toContain('hrDevices');
});

it('updates the other summaries when the memory rows cannot be read', function () {
	// false is a failed query: no foreach warning, and no memory written from it
	hmib_test_mock_db('db_fetch_assoc_prepared', "description IN ('Memory buffers', 'Cached memory')", false);
	$warnings = array();
	set_error_handler(function ($errno, $message) use (&$warnings) {
		$warnings[] = $message;

		return true;
	});

	try {
		hmib_update_summaries(5);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe(array());
	expect(preg_grep('/\(host_id, memUsed\)/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
	expect(preg_grep('/memUsed=NULL/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toHaveCount(1);
});

// Otherwise the run waits for the lock until HMIB_MAX_RUNTIME, and no run starts meanwhile.
it('releases its process lock when its Device was deleted after the run listed it', function () {
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM host', array());

	expect(checkHost(5))->toBeTrue();

	$locks = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'plugin_hmib_processes')));
	expect($locks)->toHaveCount(2);
	expect($locks[0]['sql'])->toStartWith('REPLACE INTO plugin_hmib_processes');
	expect($locks[1]['sql'])->toStartWith('DELETE FROM plugin_hmib_processes');
	expect($locks[1]['params'][0])->toBe(getmypid());
	expect($GLOBALS['__collected'])->toBe(array());
});

it('requires the schema lock for migration and refuses summaries until the column is nullable', function ($lock, string $nullable, string $state, bool $migrates) {
	hmib_test_mock_db('db_fetch_cell', 'GET_LOCK', $lock);
	hmib_test_mock_db('db_fetch_row', "Field = 'memUsed'", array('Null' => $nullable));

	ob_start();
	hmib_collect_device(5, '0123456789abcdef', true);
	ob_end_clean();

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');
	$marks = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['sql'] === 'UPDATE settings SET value = ? WHERE name = ?'));

	expect(strtok(end($marks)['params'][0], ':'))->toBe($state);
	expect(cacti_sizeof(preg_grep('/MODIFY `memUsed`/', $sql)) > 0)->toBe($migrates);
	expect(cacti_sizeof(preg_grep('/SET users=0/', $sql)) > 0)->toBe($state === 'done');
})->with(array(
	'lock timed out' => array('0', 'NO', 'schema', false),
	'lock failed' => array(null, 'NO', 'schema', false),
	'migration failed' => array('1', 'NO', 'schema', true),
	'other worker finished migration' => array('0', 'YES', 'done', false),
));
