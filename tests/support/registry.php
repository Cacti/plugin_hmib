<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A fake processes table for tests/unit/task_lock_test.php. Set as
 * $GLOBALS['__test_pdo'], it receives the statements of includes/locks.php
 * from the db_* stubs of tests/bootstrap-unit.php and answers them.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

if (!class_exists('HmibFakeRegistry')) {
	/** The rows of the processes table, and the state the README query reports. */
	class HmibFakeRegistry {
		public array $rows       = array();
		public ?array $state     = array('engine' => 'MEMORY', 'task_key' => 0);
		public array $log        = array();
		public int $next_id      = 100;
		public bool $same_second = false;
		public bool $fail_update = false;

		/** The id db_fetch_insert_id() reports for the last insert; null reports the real one. */
		public $insert_id       = null;
		public int $last_insert = 0;

		/** Run by the next DELETE before or after it removes rows: another process at work. */
		public $before_delete = null;
		public $after_delete  = null;

		public function prepare(string $sql): HmibFakeRegistryStatement {
			return new HmibFakeRegistryStatement($this, $sql);
		}

		public function insert(string $type, string $task, int $taskid, int $pid): bool {
			if ($this->find(null, $type, $task, $taskid)) {
				return false;
			}

			$this->last_insert = $this->next_id;
			$this->rows[]      = array('id' => $this->next_id++, 'tasktype' => $type, 'taskname' => $task, 'taskid' => $taskid, 'pid' => $pid, 'expired' => false);

			return true;
		}

		public function find(?int $id, string $type, string $task, int $taskid, ?int $pid = null, ?bool $expired = null): array {
			return array_filter($this->rows, function ($row) use ($id, $type, $task, $taskid, $pid, $expired) {
				return ($id === null || $row['id'] === $id)
					&& $row['tasktype'] === $type && $row['taskname'] === $task && $row['taskid'] === $taskid
					&& ($pid === null || $row['pid'] === $pid) && ($expired === null || $row['expired'] === $expired);
			});
		}

		public function remove(array $rows): int {
			$this->rows = array_values(array_diff_key($this->rows, $rows));

			return count($rows);
		}

		/** Add a holder of a Host MIB task, and return its row id. */
		public function hold(string $task, int $taskid, int $pid, bool $expired = false): int {
			$this->rows[] = array('id' => $this->next_id, 'tasktype' => 'hmib', 'taskname' => $task, 'taskid' => $taskid, 'pid' => $pid, 'expired' => $expired);

			return $this->next_id++;
		}
	}

	class HmibFakeRegistryStatement {
		private array $result = array();
		private int $count    = 0;

		public function __construct(private HmibFakeRegistry $registry, private string $sql) {
		}

		public function execute(array $params): bool {
			$registry        = $this->registry;
			$sql             = $this->sql;
			$registry->log[] = array($sql, $params);

			if (str_contains($sql, 'information_schema')) {
				$this->result = $registry->state === null ? array() : array($registry->state);

				return true;
			}

			if (str_starts_with($sql, 'INSERT IGNORE INTO processes')) {
				$this->count = $registry->insert($params[0], $params[1], (int) $params[2], (int) $params[3]) ? 1 : 0;

				return true;
			}

			// Statements keyed by a row id bind it first, then the task.
			$by_id   = str_contains($sql, 'WHERE id = ?');
			$key     = $by_id ? array_slice($params, 1, 3) : array_slice($params, 0, 3);
			$id      = $by_id ? (int) $params[0] : null;
			$pid     = !$by_id && isset($params[3]) ? (int) $params[3] : null;
			$expired = str_contains($sql, '< UNIX_TIMESTAMP()') ? true : (str_contains($sql, '>= UNIX_TIMESTAMP()') ? false : null);
			$select  = function () use ($registry, $id, $key, $pid, $expired) {
				return $registry->find($id, $key[0], $key[1], (int) $key[2], $pid, $expired);
			};
			$rows    = $select();

			if (str_starts_with($sql, 'DELETE')) {
				if ($registry->before_delete !== null) {
					($registry->before_delete)();
					$registry->before_delete = null;
					$rows                    = $select();
				}

				$this->count = $registry->remove($rows);

				if ($registry->after_delete !== null) {
					($registry->after_delete)();
					$registry->after_delete = null;
				}
			} elseif (str_starts_with($sql, 'UPDATE')) {
				if ($registry->fail_update) {
					return false;
				}

				foreach (array_keys($rows) as $index) {
					$registry->rows[$index]['expired'] = false;
				}

				$this->count = $registry->same_second ? 0 : count($rows);
			} elseif (str_starts_with($sql, 'SELECT id, pid')) {
				$this->result = array_map(function ($row) {
					return array('id' => $row['id'], 'pid' => $row['pid']);
				}, array_values($rows));
			} elseif (str_starts_with($sql, 'SELECT id')) {
				$this->result = array_map(function ($row) {
					return array('id' => $row['id']);
				}, array_values($rows));
			} else {
				$this->result = array(array('held' => count($rows)));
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

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		$registry = $GLOBALS['__test_pdo'] ?? null;

		if (!$registry instanceof HmibFakeRegistry) {
			return false;
		}

		return $registry->insert_id ?? $registry->last_insert;
	}
}
