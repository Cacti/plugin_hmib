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
 * The processes table is a fake connection behind the db_* stubs (see
 * tests/bootstrap-unit.php) that answers the statements of includes/locks.php.
 * The registry functions of Cacti 1.2.32 are declared part way through this
 * file by task_lock_declare_core(): the tests before it run as on older Cacti.
 */

if (!defined('HMIB_TASK_TIMEOUT')) {
	define('HMIB_TASK_TIMEOUT', 1200);
}

if (!class_exists('HmibFakeRegistry')) {
	/** The rows of the processes table, and the state the README query reports. */
	class HmibFakeRegistry {
		public array $rows = array();
		public ?array $state = array('engine' => 'MEMORY', 'task_key' => 0);
		public array $log = array();

		/** Run by the next DELETE before or after it removes rows: another process at work. */
		public $before_delete = null;
		public $after_delete  = null;

		public function prepare(string $sql): HmibFakeRegistryStatement {
			return new HmibFakeRegistryStatement($this, $sql);
		}

		public function insert(string $type, string $task, int $taskid, int $pid): bool {
			if ($this->find($type, $task, $taskid)) {
				return false;
			}

			$this->rows[] = array('tasktype' => $type, 'taskname' => $task, 'taskid' => $taskid, 'pid' => $pid, 'expired' => false);

			return true;
		}

		public function find(string $type, string $task, int $taskid, ?int $pid = null, ?bool $expired = null): array {
			return array_filter($this->rows, function ($row) use ($type, $task, $taskid, $pid, $expired) {
				return $row['tasktype'] === $type && $row['taskname'] === $task && $row['taskid'] === $taskid
					&& ($pid === null || $row['pid'] === $pid) && ($expired === null || $row['expired'] === $expired);
			});
		}

		public function remove(array $rows): int {
			$this->rows = array_values(array_diff_key($this->rows, $rows));

			return count($rows);
		}

		public function hold(string $task, int $taskid, int $pid, bool $expired = false): void {
			$this->rows[] = array('tasktype' => 'hmib', 'taskname' => $task, 'taskid' => $taskid, 'pid' => $pid, 'expired' => $expired);
		}
	}

	class HmibFakeRegistryStatement {
		private array $result = array();
		private int $count    = 0;

		public function __construct(private HmibFakeRegistry $registry, private string $sql) {
		}

		public function execute(array $params): bool {
			$registry        = $this->registry;
			$registry->log[] = array($this->sql, $params);

			if (str_contains($this->sql, 'information_schema')) {
				$this->result = $registry->state === null ? array() : array($registry->state);
			} elseif (str_starts_with($this->sql, 'INSERT IGNORE INTO processes')) {
				$this->count = $registry->insert($params[0], $params[1], (int) $params[2], (int) $params[3]) ? 1 : 0;
			} else {
				// Every other statement of locks.php picks the expired entries but the held-check.
				$rows = $registry->find($params[0], $params[1], (int) $params[2], isset($params[3]) ? (int) $params[3] : null, !str_contains($this->sql, '>= UNIX_TIMESTAMP()'));

				if (str_starts_with($this->sql, 'DELETE')) {
					if ($registry->before_delete !== null) {
						($registry->before_delete)();
						$registry->before_delete = null;
						$rows = $registry->find($params[0], $params[1], (int) $params[2], isset($params[3]) ? (int) $params[3] : null, true);
					}

					$this->count = $registry->remove($rows);

					if ($registry->after_delete !== null) {
						($registry->after_delete)();
						$registry->after_delete = null;
					}
				} elseif (str_starts_with($this->sql, 'SELECT pid')) {
					$this->result = array_map(function ($row) {
						return array('pid' => $row['pid']);
					}, array_values($rows));
				} else {
					$this->result = array(array('held' => count($rows)));
				}
			}

			return true;
		}

		public function rowCount(): int {
			return $this->count;
		}

		public function fetchColumn() {
			return $this->result ? reset($this->result[0]) : false;
		}

		public function fetch($mode = null) {
			return $this->result[0] ?? false;
		}

		public function fetchAll($mode = null): array {
			return $this->result;
		}
	}
}

if (!function_exists('register_process')) {
	function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
		$GLOBALS['__registered'][] = array($tasktype, $taskname, $taskid, $pid, $timeout);

		return $GLOBALS['__registry']->insert($tasktype, $taskname, (int) $taskid, (int) $pid);
	}
}

if (!function_exists('unregister_process')) {
	function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
		if (isset($GLOBALS['__registry'])) {
			$GLOBALS['__registry']->remove($GLOBALS['__registry']->find($tasktype, $taskname, (int) $taskid, (int) $pid));
		}

		return true;
	}
}

/** Declare the registry functions of Cacti 1.2.32 and later, from here on. */
function task_lock_declare_core(): void {
	if (!function_exists('cacti_process_registry_ensure_table')) {
		function cacti_process_registry_ensure_table() {
			return $GLOBALS['__registry_core_ready'] ?? false;
		}
	}

	if (!function_exists('cacti_process_signalable')) {
		function cacti_process_signalable($pid, $permission_denied_is_alive = true) {
			return in_array((int) $pid, $GLOBALS['__alive'] ?? array(), true);
		}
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
$config = array("poller_id" => 3, "library_path" => ' . var_export($GLOBALS['config']['library_path'], true) . ');
function cacti_process_registry_ensure_table() { return ' . var_export($ready, true) . '; }
function register_process($type, $task, $taskid, $pid, $timeout) { return true; }
function unregister_process($type, $task, $taskid, $pid) { print "unregister $type $task $taskid " . ($pid === getmypid() ? "self" : $pid) . "\n"; }
function db_fetch_cell($sql) { print "$sql\n"; return 1; }
function db_fetch_cell_prepared($sql, $params) { print "$sql\n"; return 1; }
require ' . var_export(realpath(__DIR__ . '/../../includes/locks.php'), true) . ';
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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/locks.php';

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
	unset($GLOBALS['hmib_task_registry_converted']);

	$GLOBALS['__registry']            = new HmibFakeRegistry();
	$GLOBALS['__test_pdo']            = $GLOBALS['__registry'];
	$GLOBALS['__registry_core_ready'] = false;
	$GLOBALS['__alive']               = array();
	$GLOBALS['__registered']          = array();
	$GLOBALS['__named']               = array();
	$GLOBALS['config']['poller_id']   = 3;
	$GLOBALS['__clock']               = array('now' => 1000.0, 'slept' => 0.0, 'on_sleep' => null);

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
	unset($GLOBALS['__test_pdo'], $GLOBALS['hmib_task_lock_clock'], $GLOBALS['hmib_task_registry_converted'], $GLOBALS['config']['poller_id']);
	$GLOBALS['__registry_core_ready'] = false;
	$GLOBALS['__affected_rows']       = 0;
});

/* Cacti before 1.2.32: the registry is used once the README conversion is done. */

it('keeps the named locks while the processes table is not converted', function () {
	expect(function_exists('cacti_process_registry_ensure_table'))->toBeFalse();

	expect(hmib_task_registry_ready())->toBeFalse();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeNull();
	expect(hmib_task_held('host', 7))->toBeNull();
	expect(task_lock_sent('INSERT'))->toBe(array());
});

it('trusts only an InnoDB table with the unique task key, and asks once per process', function (?array $state, bool $converted) {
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

it('takes a free task with INSERT IGNORE on a converted table and gives only its own entry back', function () {
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect(task_lock_sent('INSERT IGNORE INTO processes')[0][1])->toBe(array('hmib', 'host', 7, getmypid(), 1200));
	expect(hmib_task_held('host', 7))->toBeTrue();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect(hmib_task_held('host', 8))->toBeFalse();

	$GLOBALS['__registry']->hold('host', 8, 4242);
	hmib_task_unlock('host', 8);
	hmib_task_unlock('host', 7);

	expect(hmib_task_held('host', 7))->toBeFalse();
	expect(hmib_task_held('host', 8))->toBeTrue();
});

it('retires an expired entry on age alone, whatever its process', function () {
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);
	$GLOBALS['__registry']->hold('host', 7, getmypid() + 1, true);

	expect(hmib_task_held('host', 7))->toBeFalse();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect(array_column($GLOBALS['__registry']->rows, 'pid'))->toBe(array(getmypid()));
});

it('reports busy when another process retires the expired entry first, or takes the task right after it', function (bool $local, string $race) {
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);
	$GLOBALS['__registry']->hold('host', 7, 999999999, true);
	$GLOBALS['__registry']->{$race} = function () {
		$GLOBALS['__registry']->rows = array();
		$GLOBALS['__registry']->hold('host', 7, 4242);
	};

	expect(hmib_task_lock('host', 7, 0, 1200, $local))->toBeFalse();
	expect(array_column($GLOBALS['__registry']->rows, 'pid'))->toBe(array(4242));
})->with(array(
	'retired first, by age'         => array(false, 'before_delete'),
	'retired first, local'          => array(true, 'before_delete'),
	'taken after the sweep, by age' => array(false, 'after_delete'),
	'taken after the sweep, local'  => array(true, 'after_delete'),
));

it('keeps an expired entry of a local task while its process runs, probing it with posix', function (int $pid, bool $acquired) {
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);
	$GLOBALS['__registry']->hold('poller', 3, $pid === 0 ? getmypid() : $pid, true);

	expect(function_exists('cacti_process_signalable'))->toBeFalse();
	expect(hmib_task_lock('poller', 3, 0, 1200, true))->toBe($acquired);
	expect(task_lock_sent('DELETE'))->toHaveCount($acquired ? 1 : 0);
})->with(array(
	'running'                    => array(0, false),
	'running under another user' => array(1, false),
	'exited'                     => array(999999999, true),
));

it('waits for another holder up to the wait, without real time', function () {
	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);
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

it('reads the real clock by default', function () {
	unset($GLOBALS['hmib_task_lock_clock']);

	$before = microtime(true);

	expect(hmib_task_lock_clock(0))->toBeGreaterThanOrEqual($before);
});

/* Cacti 1.2.32 and later: from here on core's registry functions exist. */

it('follows Cacti when it can convert the table, and registers through it', function () {
	task_lock_declare_core();

	$GLOBALS['__registry']->state = array('engine' => 'InnoDB', 'task_key' => 3);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeNull();

	$GLOBALS['__registry_core_ready'] = true;
	$GLOBALS['__registry']->state     = array('engine' => 'MEMORY', 'task_key' => 0);

	expect(hmib_task_lock('host', 7, 0, 1200))->toBeTrue();
	expect(hmib_task_lock('host', 7, 0, 1200))->toBeFalse();
	expect($GLOBALS['__registered'][0])->toBe(array('hmib', 'host', 7, getmypid(), 1200));
	expect(task_lock_sent('SELECT t.ENGINE'))->toBe(array());
	expect(task_lock_sent('INSERT'))->toBe(array());
});

it('asks Cacti whether the process of an expired local entry still runs', function (bool $alive) {
	$GLOBALS['__registry_core_ready'] = true;
	$GLOBALS['__alive']               = $alive ? array(4242) : array();
	$GLOBALS['__registry']->hold('poller', 3, 4242, true);

	expect(hmib_task_lock('poller', 3, 0, 1200, true))->toBe(!$alive);
})->with(array('running' => array(true), 'exited' => array(false)));

it('holds the main run in the registry on this poller, or reports it busy, without a named lock', function () {
	$GLOBALS['__registry_core_ready'] = true;
	task_lock_named();

	expect(hmib_poller_lock())->toBeTrue();
	expect($GLOBALS['__registry']->find('hmib', 'poller', 3, getmypid()))->toHaveCount(1);
	expect(hmib_poller_lock())->toBeFalse();

	$GLOBALS['__registry']->rows = array();
	$GLOBALS['__registry']->hold('poller', 3, 4242, true);
	$GLOBALS['__alive'] = array(4242);

	expect(hmib_poller_lock())->toBeFalse();
	expect($GLOBALS['__named'])->toBe(array());
});

it('releases the main run from whichever lock it took', function () {
	task_lock_named();
	$GLOBALS['__registry']->hold('poller', 3, getmypid());
	$GLOBALS['__registry']->hold('poller', 4, getmypid());

	hmib_poller_unlock(true, 3);

	expect(array_column($GLOBALS['__registry']->rows, 'taskid'))->toBe(array(4));
	expect($GLOBALS['__named'])->toBe(array());

	hmib_poller_unlock(false, 3);

	expect($GLOBALS['__named'])->toBe(array('RELEASE_LOCK'));
	expect(array_column($GLOBALS['__registry']->rows, 'taskid'))->toBe(array(4));
});

it('keeps the named main run lock when the registry is not ready', function ($answer, bool $locked) {
	task_lock_named($answer);

	expect(hmib_poller_lock())->toBe($locked);
	expect($GLOBALS['__named'])->toBe(array('GET_LOCK'));
	expect(task_lock_sent('INSERT'))->toBe(array());
	expect($GLOBALS['__registered'])->toBe(array());
})->with(array('free' => array('1', true), 'held' => array('0', false), 'error' => array(null, false)));

it('holds a Device in the registry, or reports it busy, without a named lock', function () {
	$GLOBALS['__registry_core_ready'] = true;
	task_lock_named();

	expect(hmib_host_lock(49))->toBeTrue();
	expect($GLOBALS['__registry']->find('hmib', 'host', 49, getmypid()))->toHaveCount(1);
	expect(hmib_host_lock(49))->toBeFalse();

	// A Poll Now may run on another web server, so an expired entry goes on age.
	$GLOBALS['__registry']->rows = array();
	$GLOBALS['__registry']->hold('host', 49, 4242, true);
	$GLOBALS['__alive'] = array(4242);

	expect(hmib_host_lock(49))->toBeTrue();
	expect($GLOBALS['__named'])->toBe(array());
});

it('keeps the named Device lock when the registry is not ready', function ($answer, bool $locked) {
	task_lock_named($answer);

	expect(hmib_host_lock(49))->toBe($locked);
	expect($GLOBALS['__named'])->toBe(array('GET_LOCK'));
	expect($GLOBALS['__registered'])->toBe(array());
})->with(array('free' => array('1', true), 'held' => array('0', false)));

it('reports a running Device collection from the registry once it is ready', function () {
	$GLOBALS['__registry_core_ready'] = true;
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
	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', '1234');

	expect(hmib_host_poll_running(49))->toBeTrue();

	hmib_test_mock_db('db_fetch_cell_prepared', 'IS_USED_LOCK', null);

	expect(hmib_host_poll_running(49))->toBeFalse();
});

it('gives a registry lock back when its process ends, however it ends', function (string $site, string $task, string $end) {
	$output = task_lock_child($site, true, $end);

	expect($output)->toContain('locked true');
	expect($output)->toContain("unregister hmib $task self");
	expect($output)->not->toContain('Warning');
	expect($output)->not->toContain('_LOCK(');
})->with(array(
	'main run, done'      => array('hmib_poller_lock()', 'poller 3', ''),
	'main run, exit'      => array('hmib_poller_lock()', 'poller 3', 'exit(0);'),
	'main run, exception' => array('hmib_poller_lock()', 'poller 3', 'throw new RuntimeException("boom");'),
	'Device, done'        => array('hmib_host_lock(49)', 'host 49', ''),
	'Device, exit'        => array('hmib_host_lock(49)', 'host 49', 'exit(0);'),
	'Device, exception'   => array('hmib_host_lock(49)', 'host 49', 'throw new RuntimeException("boom");'),
));

it('releases the named main run lock when its process ends', function (string $end) {
	$output = task_lock_child('hmib_poller_lock()', false, $end);

	expect($output)->toContain('locked true');
	expect($output)->toContain("SELECT RELEASE_LOCK(CONCAT('hmib_poller_', DATABASE()))");
	expect($output)->not->toContain('unregister');
})->with(array('done' => array(''), 'exit' => array('exit(0);'), 'exception' => array('throw new RuntimeException("boom");')));
