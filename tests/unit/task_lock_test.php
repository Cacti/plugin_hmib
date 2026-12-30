<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Mutual exclusion of the main run and of one Device's collection
 * (Cacti/plugin_syslog#502). includes/locks.php holds a task in Cacti's
 * process registry when it can admit one holder across a cluster; the sites in
 * poller_hmib.php and hmib.php keep their named locks otherwise.
 *
 * The processes table is the fake in tests/support/registry.php. This file
 * declares the registry function of Cacti 1.2.32 and later, whose answer each
 * test sets; the cases of older Cacti name a missing function in its place
 * (task_lock_older_cacti()), and every test starts from the same state.
 */

require_once __DIR__ . '/../support/registry.php';

if (!defined('HMIB_TASK_TIMEOUT')) {
	define('HMIB_TASK_TIMEOUT', 1200);
}

if (!function_exists('cacti_process_registry_ensure_table')) {
	function cacti_process_registry_ensure_table() {
		return $GLOBALS['__registry_core_ready'] ?? false;
	}
}

if (!function_exists('register_process')) {
	function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
		$GLOBALS['__registered'][] = array($tasktype, $taskname, $taskid, $pid, $timeout);

		return $GLOBALS['__registry']->insert($tasktype, $taskname, (int) $taskid, (int) $pid);
	}
}

/** Report a named lock statement, answering GET_LOCK() with $answer. */
function task_lock_named($answer = '1'): void {
	$GLOBALS['__named'] = array();

	foreach (array('db_fetch_cell', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, function ($sql) {
			return str_contains($sql, '_LOCK(');
		}, function ($sql, $params) use ($answer) {
			$GLOBALS['__named'][] = trim(substr($sql, 7, strpos($sql, '(') - 7));

			return str_contains($sql, 'GET_LOCK') ? $answer : 1;
		});
	}
}

/** The statements of one kind the registry was sent. */
function task_lock_sent(string $prefix): array {
	return array_values(array_filter($GLOBALS['__registry']->log, function ($entry) use ($prefix) {
		return str_starts_with($entry[0], $prefix);
	}));
}

/** The registry row this process owns for a task, if any. */
function task_lock_owned(string $task, int $taskid): ?int {
	return $GLOBALS['hmib_task_rows'][$task][$taskid] ?? null;
}

/** Run as on Cacti before 1.2.32, whose core has no registry function. */
function task_lock_older_cacti(): void {
	$GLOBALS['hmib_task_registry_core']     = 'task_lock_no_such_function';
	$GLOBALS['hmib_task_registry_hostname'] = 'task_lock_no_such_function';
}

/** Stand-in for cacti_process_registry_hostname() of Cacti 1.3.0. */
function task_lock_registry_hostname(): string {
	return 'poller-a';
}

/** Run $site in a PHP child with the registry ready or not, ending as $end says, and return its output. */
function task_lock_child(string $site, bool $ready, string $end): string {
	$source    = plugin_test_read_source('poller_hmib.php');
	$functions = '';

	foreach (array('hmib_poller_lock', 'hmib_poller_unlock', 'hmib_host_lock') as $name) {
		preg_match('/^function ' . $name . '\(.*?^}\n/ms', $source, $match);
		$functions .= $match[0];
	}

	$script = tempnam(sys_get_temp_dir(), 'hmib');

	file_put_contents($script, '<?php
const HMIB_TASK_TIMEOUT = 1200;
$config = array("poller_id" => 1, "library_path" => ' . var_export($GLOBALS['config']['library_path'], true) . ');
function cacti_process_registry_ensure_table() { return ' . var_export($ready, true) . '; }
function cacti_process_registry_hostname() { return "poller-a"; }
function register_process($type, $task, $taskid, $pid, $timeout) { return true; }
function db_execute_prepared($sql, $params) { print preg_replace("/\s+/", " ", $sql) . " " . json_encode($params) . "\n"; return true; }
function db_fetch_insert_id() { return 77; }
function db_fetch_cell($sql) { print "$sql\n"; return 1; }
function db_fetch_cell_prepared($sql, $params) { print "$sql " . json_encode($params) . "\n"; return 1; }
require ' . var_export(realpath(__DIR__ . '/../../includes/locks.php'), true) . ';
require ' . var_export(realpath(__DIR__ . '/../../includes/remote.php'), true) . ';
' . $functions . '
print "locked " . var_export(' . $site . ', true) . "\n";
' . $end . "\n");

	try {
		exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($script) . ' 2>&1', $output);
	} finally {
		unlink($script);
	}

	return implode("\n", $output);
}

/**
 * Loads hmib_host_lock() in a namespace of its own, where the shutdown
 * function it registers can be caught and run by a test.
 */
function task_lock_load_captured(): void {
	if (function_exists('HmibShutdown\\hmib_host_lock')) {
		return;
	}

	$source = plugin_test_read_source('poller_hmib.php');

	preg_match('/^function hmib_host_lock\(.*?^}\n/ms', $source, $match, PREG_OFFSET_CAPTURE);

	$path = tempnam(sys_get_temp_dir(), 'hmib');

	try {
		// one line, so that the function starts on line 2 as the line map expects
		file_put_contents($path, '<?php namespace HmibShutdown; function register_shutdown_function(callable $callback) { $GLOBALS["__shutdown"][] = $callback; }' . "\n" . $match[0][0]);

		// as hmib_test_define_function() does, so that the lines count for poller_hmib.php
		$start = 1 + substr_count(substr($source, 0, $match[0][1]), "\n");

		$GLOBALS['__hmib_function_map'][$path] = array('poller_hmib.php', $start, $start + substr_count($match[0][0], "\n") - 1);

		require $path;
	} finally {
		unlink($path);
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/locks.php';
	require_once __DIR__ . '/../../includes/remote.php';

	foreach (array('hmib_poller_lock', 'hmib_poller_unlock', 'hmib_host_lock') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}

	hmib_test_define_function('hmib.php', 'hmib_host_poll_running');

	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/poller.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stub;
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['hmib_task_registry_converted'], $GLOBALS['hmib_task_rows']);

	$GLOBALS['__registry']            = new HmibFakeRegistry();
	$GLOBALS['__test_pdo']            = $GLOBALS['__registry'];
	$GLOBALS['__registry_core_ready'] = true;
	$GLOBALS['__registered']          = array();
	$GLOBALS['__named']               = array();
	$GLOBALS['config']['poller_id']   = 1;
	$GLOBALS['__clock']               = array('now' => 1000.0, 'slept' => 0.0, 'on_sleep' => null);

	// A core that converts the table and records each row's host.
	$GLOBALS['hmib_task_registry_hostname'] = 'task_lock_registry_hostname';

	$GLOBALS['hmib_task_lock_clock'] = function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['__clock']['now']   += $usec / 1000000;
			$GLOBALS['__clock']['slept'] += $usec / 1000000;

			if ($GLOBALS['__clock']['on_sleep'] !== null) {
				($GLOBALS['__clock']['on_sleep'])();
			}
		}

		return $GLOBALS['__clock']['now'];
	};
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['__test_pdo'], $GLOBALS['hmib_task_registry_core'], $GLOBALS['hmib_task_registry_hostname'], $GLOBALS['hmib_task_lock_clock'], $GLOBALS['hmib_task_registry_converted'], $GLOBALS['hmib_task_rows'], $GLOBALS['config']['poller_id']);
	$GLOBALS['__registry_core_ready'] = false;
	$GLOBALS['__affected_rows']       = 0;
});

/* Cacti 1.2.29 to 1.2.31: no registry function in core; the registry is used once the README conversion is done. */

it('keeps the named locks on older Cacti while the processes table is not converted', function () {
	task_lock_older_cacti();

	expect(hmib_task_registry_ready())->toBeFalse();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeNull();
	expect(hmib_task_held('host', 7))->toBeNull();
	expect(task_lock_sent('INSERT'))->toBe(array());
});

it('trusts only an InnoDB table with the unique task key on older Cacti, and asks once per process', function (?array $state, bool $converted) {
	task_lock_older_cacti();
	$GLOBALS['__registry']->state = $state;

	expect(hmib_task_registry_converted())->toBe($converted);

	$GLOBALS['__registry']->state = array('engine' => $converted ? 'MEMORY' : 'InnoDB', 'task_key' => $converted ? 0 : 3);

	expect(hmib_task_registry_ready())->toBe($converted);
	expect(task_lock_sent('SELECT t.ENGINE'))->toHaveCount(1);
})->with(array(
	'converted'            => array(array('engine' => 'InnoDB', 'task_key' => 3), true),
	'engine in lower case' => array(array('engine' => 'innodb', 'task_key' => '3'), true),
	'still MEMORY'         => array(array('engine' => 'MEMORY', 'task_key' => 3), false),
	'no unique task key'   => array(array('engine' => 'InnoDB', 'task_key' => 0), false),
	'no processes table'   => array(null, false),
));

it('takes a task with INSERT IGNORE on a converted table on older Cacti, and owns its row by the insert id', function () {
	task_lock_older_cacti();
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect(task_lock_sent('INSERT IGNORE INTO processes')[0][1])->toBe(array('hmib', 'host', 7, getmypid(), 1200));
	expect($GLOBALS['__registered'])->toBe(array());
	expect(task_lock_owned('host', 7))->toBe(100);
});

/* Cacti 1.3.0 with Cacti/cacti#9353: no ensure_table(), but core's register_process() records each row's host. */

it('on Cacti 1.3.0 registers through core once the upgrade converted the table, keeping the insert id', function () {
	task_lock_older_cacti();
	$GLOBALS['hmib_task_registry_hostname'] = 'task_lock_registry_hostname';
	$GLOBALS['__registry']->state           = array('engine' => 'InnoDB', 'task_key' => 3);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect($GLOBALS['__registered'])->toBe(array(array('hmib', 'host', 7, getmypid(), 1200)));
	expect(task_lock_sent('INSERT'))->toBe(array());
	expect(task_lock_owned('host', 7))->toBe(100);
});

/* Cacti 1.2.32 and later, and 1.3.0 once upgraded: core reports the table ready. */

it('keeps the named locks on Cacti 1.2.x whose registry prunes the rows of other hosts', function () {
	$GLOBALS['hmib_task_registry_hostname'] = 'task_lock_no_such_function';
	task_lock_named();

	expect(hmib_task_registry_ready())->toBeFalse();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeNull();
	expect(hmib_task_held('host', 7))->toBeNull();
	expect(hmib_poller_lock())->toBeTrue();
	expect($GLOBALS['__named'])->toBe(array('GET_LOCK'));
	expect($GLOBALS['__registered'])->toBe(array());
});

it('follows Cacti on whether the table can be used', function () {
	$GLOBALS['__registry_core_ready'] = false;
	$GLOBALS['__registry']->state     = array('engine' => 'InnoDB', 'task_key' => 3);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeNull();
	expect(hmib_task_held('host', 7))->toBeNull();
	expect(task_lock_sent('SELECT t.ENGINE'))->toBe(array());
});

it('registers through Cacti and owns the task by the row id it reads back', function () {
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect($GLOBALS['__registered'][0])->toBe(array('hmib', 'host', 7, getmypid(), 1200));
	expect(task_lock_sent('INSERT'))->toBe(array());
	expect(task_lock_owned('host', 7))->toBe(100);
	expect(hmib_task_held('host', 7))->toBeTrue();
	expect(hmib_task_held('host', 8))->toBeFalse();

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect(task_lock_owned('host', 7))->toBe(100);

	hmib_task_unlock('host', 7);

	expect(hmib_task_held('host', 7))->toBeFalse();
	expect(task_lock_owned('host', 7))->toBeNull();
	$deletes = task_lock_sent('DELETE');

	expect(end($deletes)[1])->toBe(array(100, 'hmib', 'host', 7));
});

it('counts a won insert as busy when its id cannot be read, and leaves the row to expire', function ($insert_id) {
	$GLOBALS['__registry']->insert_id = $insert_id;

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect(task_lock_owned('host', 7))->toBeNull();
	expect($GLOBALS['__registry']->rows)->toHaveCount(1);
	expect(task_lock_sent('SELECT id'))->toBe(array());

	hmib_task_unlock('host', 7);

	expect($GLOBALS['__registry']->rows)->toHaveCount(1);
})->with(array('no id' => array(false), 'zero' => array('0'), 'negative' => array(-1)));

it('does not release a successor with the same pid on another host', function () {
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();

	// Its entry expired and another host's worker, with the same pid, took the task.
	$GLOBALS['__registry']->rows = array();
	$successor                   = $GLOBALS['__registry']->hold('host', 7, getmypid());

	hmib_task_unlock('host', 7);

	expect(array_column($GLOBALS['__registry']->rows, 'id'))->toBe(array($successor));
});

it('releases nothing for a task it does not hold', function () {
	$GLOBALS['__registry']->hold('host', 7, getmypid());

	hmib_task_unlock('host', 7);

	expect(task_lock_sent('DELETE'))->toBe(array());
	expect($GLOBALS['__registry']->rows)->toHaveCount(1);
});

it('retires an expired entry on age alone, whatever its process', function () {
	$GLOBALS['__registry']->hold('host', 7, getmypid() + 1, true);

	expect(hmib_task_held('host', 7))->toBeFalse();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect(array_column($GLOBALS['__registry']->rows, 'pid'))->toBe(array(getmypid()));
});

it('reports busy when another process retires the expired entry first, or takes the task right after it', function (string $race) {
	$GLOBALS['__registry']->hold('host', 7, 999999999, true);
	$GLOBALS['__registry']->{$race} = function () {
		$GLOBALS['__registry']->rows = array();
		$GLOBALS['__registry']->hold('host', 7, 4242);
	};

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect(array_column($GLOBALS['__registry']->rows, 'pid'))->toBe(array(4242));
	expect(task_lock_owned('host', 7))->toBeNull();
})->with(array(
	'retired first'         => array('before_delete'),
	'taken after the sweep' => array('after_delete'),
));

it('never probes the pid of an expired holder: after a failover it can name another process', function () {
	$GLOBALS['__registry']->hold('poller', 3, getmypid() === 1 ? 2 : 1, true);

	expect(hmib_task_lock('poller', 3, 0, 1200))->toBeTrue();
	expect(task_lock_sent('SELECT'))->toBe(array());
});

it('waits for another holder up to the wait, without real time', function () {
	$GLOBALS['__registry']->hold('host', 7, 4242);

	expect(hmib_task_lock('host', 7, 5, 1200))->toBeFalse();
	expect($GLOBALS['__clock']['slept'])->toBe(5.0);

	$GLOBALS['__clock']['slept']    = 0.0;
	$GLOBALS['__clock']['on_sleep'] = function () {
		$GLOBALS['__registry']->rows = array();
	};

	expect(hmib_task_lock('host', 7, 5, 1200))->toBeTrue();
	expect($GLOBALS['__clock']['slept'])->toBe(0.25);
});

it('renews the lease of its own row only, and reports it lost once the row is gone', function () {
	expect(hmib_task_renew('host', 7))->toBeNull();
	expect(task_lock_sent('UPDATE'))->toBe(array());

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	$GLOBALS['__registry']->rows[0]['expired'] = true;

	expect(hmib_task_renew('host', 7))->toBeTrue();
	expect($GLOBALS['__registry']->rows[0]['expired'])->toBeFalse();
	expect(task_lock_sent('UPDATE')[0][1])->toBe(array(100, 'hmib', 'host', 7));

	// A renewal in the same second changes no row, but the row is still there.
	$GLOBALS['__registry']->same_second = true;

	expect(hmib_task_renew('host', 7))->toBeTrue();

	// A failed UPDATE extended nothing, though the row is still there.
	$GLOBALS['__registry']->fail_update = true;

	expect(hmib_task_renew('host', 7))->toBeFalse();
	expect(task_lock_sent('SELECT COUNT(*)'))->toHaveCount(1);

	$GLOBALS['__registry']->fail_update = false;
	$GLOBALS['__registry']->rows        = array();
	$GLOBALS['__registry']->hold('host', 7, getmypid());

	expect(hmib_task_renew('host', 7))->toBeFalse();
});

it('reads the real clock by default', function () {
	unset($GLOBALS['hmib_task_lock_clock']);

	$before = microtime(true);

	expect(hmib_task_lock_clock(0))->toBeGreaterThanOrEqual($before);
});

it('loads core\'s lib/poller.php before deciding, so a web request decides as the collectors do', function () {
	$library = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-' . getmypid();
	$saved   = $GLOBALS['config']['library_path'];

	if (!is_dir($library)) {
		mkdir($library, 0777, true);
	}

	file_put_contents($library . '/poller.php', "<?php\n\$GLOBALS['__poller_loaded'] = true;\n");
	$GLOBALS['config']['library_path'] = $library;

	try {
		hmib_task_registry_ready();
	} finally {
		$GLOBALS['config']['library_path'] = $saved;
		unlink($library . '/poller.php');
		rmdir($library);
	}

	expect($GLOBALS['__poller_loaded'] ?? false)->toBeTrue();
});

/* The sites. */

it('holds the main run in the registry, or reports it busy, without a named lock', function () {
	task_lock_named();

	expect(hmib_poller_lock())->toBeTrue();
	expect($GLOBALS['__registry']->find(null, 'hmib', 'poller', 1, getmypid()))->toHaveCount(1);
	expect(hmib_poller_lock())->toBeFalse();

	// An expired entry goes on age alone, whatever its pid.
	$GLOBALS['__registry']->rows = array();
	$GLOBALS['__registry']->hold('poller', 1, getmypid(), true);

	expect(hmib_poller_lock())->toBeTrue();
	expect($GLOBALS['__named'])->toBe(array());
});

it('releases the main run from whichever lock it took', function () {
	task_lock_named();

	expect(hmib_task_lock('poller', 3, 0, 1200))->toBeTrue();
	$GLOBALS['__registry']->hold('poller', 4, getmypid());

	hmib_poller_unlock(true, 3);

	expect(array_column($GLOBALS['__registry']->rows, 'taskid'))->toBe(array(4));
	expect($GLOBALS['__named'])->toBe(array());

	hmib_poller_unlock(false, 3);

	expect($GLOBALS['__named'])->toBe(array('RELEASE_LOCK'));
	expect(array_column($GLOBALS['__registry']->rows, 'taskid'))->toBe(array(4));
});

it('keeps the named main run lock when the registry is not ready', function ($answer, bool $locked) {
	$GLOBALS['__registry_core_ready'] = false;
	task_lock_named($answer);

	expect(hmib_poller_lock())->toBe($locked);
	expect($GLOBALS['__named'])->toBe(array('GET_LOCK'));
	expect($GLOBALS['__registered'])->toBe(array());
})->with(array('free' => array('1', true), 'held' => array('0', false), 'error' => array(null, false)));

it('holds a Device in the registry, or reports it busy, without a named lock', function () {
	task_lock_named();

	expect(hmib_host_lock(49))->toBeTrue();
	expect($GLOBALS['__registry']->find(null, 'hmib', 'host', 49, getmypid()))->toHaveCount(1);
	expect(hmib_host_lock(49))->toBeFalse();

	// A Poll Now may run on another web server, so an expired entry goes on age.
	$GLOBALS['__registry']->rows = array();
	$GLOBALS['__registry']->hold('host', 49, getmypid(), true);

	expect(hmib_host_lock(49))->toBeTrue();
	expect($GLOBALS['__named'])->toBe(array());
});

it('releases the Device lock when its process ends, unless the main server is lost', function (bool $lost, int $left) {
	task_lock_load_captured();
	$GLOBALS['__shutdown'] = array();

	expect(\HmibShutdown\hmib_host_lock(49))->toBeTrue();
	expect($GLOBALS['__shutdown'])->toHaveCount(1);

	$GLOBALS['hmib_main_lost'] = $lost;

	try {
		$GLOBALS['__shutdown'][0]();
	} finally {
		unset($GLOBALS['hmib_main_lost'], $GLOBALS['__shutdown']);
	}

	expect($GLOBALS['__registry']->find(null, 'hmib', 'host', 49, getmypid()))->toHaveCount($left);
})->with(array('connected' => array(false, 0), 'main lost' => array(true, 1)));

it('keeps the named Device lock when the registry is not ready', function ($answer, bool $locked) {
	$GLOBALS['__registry_core_ready'] = false;
	task_lock_named($answer);

	expect(hmib_host_lock(49))->toBe($locked);
	expect($GLOBALS['__named'])->toBe(array('GET_LOCK'));
	expect($GLOBALS['__registered'])->toBe(array());
})->with(array('free' => array('1', true), 'held' => array('0', false)));

it('reports a running Device collection from the registry once it is ready', function () {
	task_lock_named();

	expect(hmib_host_poll_running(49))->toBeFalse();

	$GLOBALS['__registry']->hold('host', 49, 4242);

	expect(hmib_host_poll_running(49))->toBeTrue();
	expect(hmib_host_poll_running(50))->toBeFalse();

	$GLOBALS['__registry']->rows = array();
	$GLOBALS['__registry']->hold('host', 49, 4242, true);

	expect(hmib_host_poll_running(49))->toBeFalse();
	expect($GLOBALS['__named'])->toBe(array());
});

it('asks the named Device lock for a running collection when the registry is not ready', function () {
	$GLOBALS['__registry_core_ready'] = false;
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', '1234');

	expect(hmib_host_poll_running(49))->toBeTrue();

	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', null);

	expect(hmib_host_poll_running(49))->toBeFalse();
});

it('gives a registry lock back by its row id when its process ends, however it ends', function (string $site, string $task, string $end) {
	$output = task_lock_child($site, true, $end);

	expect($output)->toContain('locked true');
	expect($output)->toContain('DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? [77,"hmib",' . $task . ']');
	expect($output)->not->toContain('Warning');
	expect($output)->not->toContain('_LOCK(');
})->with(array(
	'main run, done'      => array('hmib_poller_lock()', '"poller",1', ''),
	'main run, exit'      => array('hmib_poller_lock()', '"poller",1', 'exit(0);'),
	'main run, exception' => array('hmib_poller_lock()', '"poller",1', 'throw new RuntimeException("boom");'),
	'Device, done'        => array('hmib_host_lock(49)', '"host",49', ''),
	'Device, exit'        => array('hmib_host_lock(49)', '"host",49', 'exit(0);'),
	'Device, exception'   => array('hmib_host_lock(49)', '"host",49', 'throw new RuntimeException("boom");'),
));

it('releases the named main run lock when its process ends', function (string $end) {
	$output = task_lock_child('hmib_poller_lock()', false, $end);

	expect($output)->toContain('locked true');
	expect($output)->toContain("SELECT RELEASE_LOCK(CONCAT('hmib_poller_', DATABASE(), '_', ?)) [1]");
	expect($output)->not->toContain('DELETE FROM processes');
})->with(array('done' => array(''), 'exit' => array('exit(0);'), 'exception' => array('throw new RuntimeException("boom");')));
