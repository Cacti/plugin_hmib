<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Host MIB tasks that must not run twice at once (the main collector run and
 * the collection of one Device) are held in Cacti's process registry when it
 * can admit exactly one holder across a database cluster, and in GET_LOCK()
 * otherwise. See "Locks and high availability" in README.md and
 * Cacti/plugin_syslog#502.
 */

/**
 * Whether the registry can admit exactly one holder across a cluster: Cacti
 * 1.2.32 and later 1.2.x convert the processes table themselves; on Cacti
 * 1.3.0 the registry is used once its upgrade has converted the table, and on
 * Cacti 1.2.29 to 1.2.31 once an administrator converted it as the README
 * describes.
 *
 * Core's registry functions are loaded first, so a web request decides the
 * same way as the command line collectors and both take the same lock type.
 *
 * @return bool
 */
function hmib_task_registry_ready(): bool {
	global $config;

	include_once($config['library_path'] . '/poller.php');

	$core = hmib_task_registry_core();

	if (function_exists($core)) {
		return (bool) $core();
	}

	return hmib_task_registry_converted();
}

/**
 * Whether the processes table is InnoDB with the unique `task` key, checked
 * with the query the README gives. The answer is kept for the rest of the
 * process in $GLOBALS['hmib_task_registry_converted']; unit tests unset it.
 *
 * @return bool
 */
function hmib_task_registry_converted(): bool {
	if (!isset($GLOBALS['hmib_task_registry_converted'])) {
		$state = db_fetch_row("SELECT t.ENGINE AS engine,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = 'task'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = 'processes'");

		$GLOBALS['hmib_task_registry_converted'] = is_array($state) && isset($state['engine'])
			&& strcasecmp((string) $state['engine'], 'InnoDB') === 0 && (int) $state['task_key'] === 3;
	}

	return $GLOBALS['hmib_task_registry_converted'];
}

/**
 * Whether Cacti's register_process() reports its own INSERT IGNORE: Cacti
 * 1.2.32 and later 1.2.x, and 1.3.0, whose registry records each row's host
 * (Cacti/cacti#9353). Older Cacti gets the plugin's own INSERT IGNORE. Unit
 * tests name stand-ins in $GLOBALS['hmib_task_registry_core'] and
 * $GLOBALS['hmib_task_registry_hostname'].
 *
 * @return bool
 */
function hmib_task_core_registers(): bool {
	$host = $GLOBALS['hmib_task_registry_hostname'] ?? 'cacti_process_registry_hostname';

	return function_exists(hmib_task_registry_core()) || function_exists($host);
}

/**
 * The name of Cacti's cacti_process_registry_ensure_table() (1.2.32 and later
 * 1.2.x). Unit tests name a stand-in in $GLOBALS['hmib_task_registry_core'].
 *
 * @return string
 */
function hmib_task_registry_core(): string {
	return $GLOBALS['hmib_task_registry_core'] ?? 'cacti_process_registry_ensure_table';
}

/**
 * Register this process on a task. A won registration is owned by the id of
 * its row, kept in $GLOBALS['hmib_task_rows'] for the rest of the process: the
 * pid alone can name another process on another host.
 *
 * @param string $task    Task name.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool True only when this insert won.
 */
function hmib_task_register(string $task, int $taskid, int $timeout): bool {
	if (hmib_task_core_registers()) {
		$won = (bool) register_process('hmib', $task, $taskid, (int) getmypid(), $timeout);
	} else {
		db_execute_prepared('INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
			VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			['hmib', $task, $taskid, (int) getmypid(), $timeout]);

		$won = db_affected_rows() > 0;
	}

	// The id of the winning insert, read on this connection before anything else is
	// inserted; a pid read-back could find another host's process with the same pid.
	$id = $won ? db_fetch_insert_id() : false;

	if (!is_numeric($id) || (int) $id <= 0) {
		// Not provably ours: count the task as busy and let the row expire.
		return false;
	}

	$GLOBALS['hmib_task_rows'][$task][$taskid] = (int) $id;

	return true;
}

/**
 * Whether a process of this host still runs: a bare signal-0 probe, where
 * EPERM (a process of another user) also means running, and without posix
 * nothing can be shown to have exited. Cacti's cacti_process_signalable() is
 * not used, as some releases count EPERM as exited.
 *
 * @param int $pid The process id.
 *
 * @return bool
 */
function hmib_task_pid_running(int $pid): bool {
	return !function_exists('posix_kill') || posix_kill($pid, 0) || posix_get_last_error() === 1;
}

/**
 * Hold a Host MIB task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock. Once the registry is an InnoDB table with a unique task key,
 * one holder is admitted across the cluster. Otherwise the caller keeps its
 * named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. An entry older than $timeout
 * seconds is retired, so $timeout must exceed the longest legitimate run,
 * except that with $pid_is_local an expired entry is kept while its process
 * still runs.
 *
 * $pid_is_local is only for tasks that run from the command line and whose
 * $taskid is this host's poller id: the entry's pid then names a process on
 * this host and can be probed here.
 *
 * @param string $task         Task name, unique among Host MIB tasks.
 * @param int    $taskid       Task id.
 * @param int    $wait         Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout      Seconds after which the entry counts as abandoned.
 * @param bool   $pid_is_local Retire an expired entry only once its process
 *                             has exited.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function hmib_task_lock(string $task, int $taskid, int $wait, int $timeout, bool $pid_is_local = false): ?bool {
	if (!hmib_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['hmib_task_lock_clock'] ?? 'hmib_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (!hmib_task_register($task, $taskid, $timeout)) {
		if ($pid_is_local) {
			$holder = db_fetch_row_prepared('SELECT id, pid
				FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['hmib', $task, $taskid]);

			$swept = isset($holder['id'], $holder['pid']) && !hmib_task_pid_running((int) $holder['pid'])
				&& db_execute_prepared('DELETE FROM processes
					WHERE id = ?
					AND tasktype = ?
					AND taskname = ?
					AND taskid = ?
					AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
					[(int) $holder['id'], 'hmib', $task, $taskid]);
		} else {
			$swept = db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ?
				AND taskname = ?
				AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['hmib', $task, $taskid]);
		}

		if ($swept && db_affected_rows() > 0 && hmib_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}

	return true;
}

/**
 * Pause, then read the time, for hmib_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['hmib_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function hmib_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by hmib_task_lock(). Only the row this process
 * registered is removed, by its id, so a holder whose entry was retired
 * cannot release its successor, even one with the same pid on another host.
 *
 * @param string $task   Task name passed to hmib_task_lock().
 * @param int    $taskid Task id passed to hmib_task_lock().
 *
 * @return void
 */
function hmib_task_unlock(string $task, int $taskid): void {
	$id = $GLOBALS['hmib_task_rows'][$task][$taskid] ?? null;

	if ($id === null) {
		return;
	}

	unset($GLOBALS['hmib_task_rows'][$task][$taskid]);

	db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$id, 'hmib', $task, $taskid]);
}

/**
 * Renew the lease of a task this process holds in the registry, so work that
 * outlasts its timeout keeps it.
 *
 * @param string $task   Task name passed to hmib_task_lock().
 * @param int    $taskid Task id passed to hmib_task_lock().
 *
 * @return bool|null Whether the entry is still this process's, or null when
 *                   this process holds no registry entry for the task.
 */
function hmib_task_renew(string $task, int $taskid): ?bool {
	$id = $GLOBALS['hmib_task_rows'][$task][$taskid] ?? null;

	if ($id === null) {
		return null;
	}

	db_execute_prepared('UPDATE processes
		SET started = NOW(), last_update = NOW()
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$id, 'hmib', $task, $taskid]);

	if (db_affected_rows() > 0) {
		return true;
	}

	// No row changed: either the entry is gone, or it was renewed this same second.
	return db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		[$id, 'hmib', $task, $taskid]) > 0;
}

/**
 * Whether some process holds a task, for a page that only reports it. An
 * entry past its timeout no longer counts, as the next hmib_task_lock() of a
 * task without $pid_is_local retires it.
 *
 * @param string $task   Task name.
 * @param int    $taskid Task id.
 *
 * @return bool|null Whether the task is held, or null when the caller must
 *                   ask its named lock.
 */
function hmib_task_held(string $task, int $taskid): ?bool {
	if (!hmib_task_registry_ready()) {
		return null;
	}

	return db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND UNIX_TIMESTAMP(started) + timeout >= UNIX_TIMESTAMP()',
		['hmib', $task, $taskid]) > 0;
}
