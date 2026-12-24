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
 * One Host MIB run over the benchmark devices, and its result. Run it from an
 * installed plugin: plugins/hmib/tests/bench/.
 *   gated: every table due except installed software; under 60 seconds.
 *   sweep: only installed software (and the system group, which every run
 *          collects) due; under 300 seconds.
 * The due tables are chosen by setting the last attempt of the benchmark
 * devices only, and the master runs without --force. Exits 0 only when every
 * device was collected, every table was ok, and the run was inside its limit.
 */

// tests/ can sit inside the web root on a git-clone install.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

require_once __DIR__ . '/bench_devices.php';

const HMIB_BENCH_LIMITS = ['gated' => 60, 'sweep' => 300];

/**
 * The collectors a run of the given mode must run.
 *
 * @param string             $mode 'gated' or 'sweep'.
 * @param array<int, string> $all  Every collector.
 *
 * @return array<int, string>
 */
function hmib_bench_due(string $mode, array $all): array {
	return array_values(array_filter($all, function ($collector) use ($mode) {
		return $collector == 'hrSystem' || ($mode == 'sweep') == ($collector == 'hrSWInstalled');
	}));
}

/**
 * Whether a run passes its gate.
 *
 * @param string $mode    'gated' or 'sweep'.
 * @param int    $count   The devices expected.
 * @param int    $devices The devices whose due collectors all ran.
 * @param float  $seconds The run time.
 * @param int    $failed  Collectors that failed.
 * @param int    $empty   Collectors that returned nothing.
 *
 * @return bool
 */
function hmib_bench_passes(string $mode, int $count, int $devices, float $seconds, int $failed, int $empty): bool {
	return $devices == $count && $failed == 0 && $empty == 0 && $seconds < HMIB_BENCH_LIMITS[$mode];
}

/**
 * Waits while auto discovery is due, so the scheduled poller runs it and it
 * stays out of the timed window. Its settings are only read.
 *
 * @return void
 */
function hmib_bench_wait_for_discovery(): void {
	$setting = function (string $name): string {
		return (string) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$name]);
	};

	$frequency = (int) $setting('hmib_autodiscovery_freq');

	if ($setting('hmib_autodiscovery') != 'on' || $frequency <= 0) {
		return;
	}

	for ($attempt = 0; $attempt < 120; $attempt++) {
		if (time() - (int) $setting('hmib_autodiscovery_lastrun') < $frequency - 5) {
			return;
		}

		sleep(5);
	}

	print "WARNING: Auto discovery is still due and runs inside the timed window\n";
}

/**
 * Runs the benchmark once and prints its result.
 *
 * @param string $mode  'gated' or 'sweep'.
 * @param int    $count The number of benchmark devices.
 *
 * @return int The exit code.
 */
function hmib_bench_run(string $mode, int $count): int {
	global $config;

	$site_id = hmib_bench_row_id('sites');

	// Site 0 is every Device without a site: never write for it.
	if (!$site_id || !db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE site_id = ?', [$site_id])) {
		print "ERROR: There are no benchmark devices, run 'bench_devices.php add' first\n";

		return 1;
	}

	$all     = array_keys(hmib_collectors());
	$due     = hmib_bench_due($mode, $all);
	$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($config['base_path'] . '/plugins/hmib/poller_hmib.php') . ' -M 2>&1';

	// The scheduled run may hold the poller lock; wait for it, up to ten
	// minutes, and set the due tables again, as it may have collected them.
	for ($attempt = 0; $attempt < 300; $attempt++) {
		// Here, as discovery can fall due while the lock is held.
		hmib_bench_wait_for_discovery();

		foreach ($all as $collector) {
			// A day ahead is never due, however long the run waits.
			$when = in_array($collector, $due, true) ? "'2000-01-01'" : 'NOW() + INTERVAL 1 DAY';

			db_execute_prepared("INSERT INTO plugin_hmib_collector_status (host_id, collector, last_attempt)
				SELECT id, ?, $when FROM host WHERE site_id = ?
				ON DUPLICATE KEY UPDATE last_attempt = VALUES(last_attempt)",
				[$collector, $site_id]);
		}

		$since  = db_fetch_cell('SELECT NOW()');
		$output = (string) shell_exec($command);

		if (!str_contains($output, 'is still running')) {
			break;
		}

		sleep(2);
	}

	if (!str_contains($output, 'Host Mib Polling Completed')) {
		print "ERROR: The run did not complete\n$output";

		return 1;
	}

	$stats = (string) db_fetch_cell("SELECT value FROM settings WHERE name = 'stats_hmib'");

	if (!preg_match('/Time:([\d.]+) Processes:(\d+)/', $stats, $m)) {
		print "ERROR: Unreadable stats_hmib: $stats\n";

		return 1;
	}

	// Only rows this run wrote: the excluded ones are dated in the future.
	$from = 'FROM plugin_hmib_collector_status AS cs
		INNER JOIN host AS h ON h.id = cs.host_id
		WHERE h.site_id = ? AND cs.last_attempt >= ?
		AND cs.collector IN (' . implode(',', array_fill(0, count($due), '?')) . ')';

	$params = array_merge([$site_id, $since], $due);

	// The master passes its start to the workers, which record it as the last
	// attempt, so rows of this run are never older than $since.
	$devices = (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM (
		SELECT cs.host_id $from
		GROUP BY cs.host_id
		HAVING COUNT(*) = " . count($due) . ') AS collected', $params);

	$failed = (int) db_fetch_cell_prepared("SELECT COUNT(*) $from AND cs.status = 'failed'", $params);
	$empty  = (int) db_fetch_cell_prepared("SELECT COUNT(*) $from AND cs.status NOT IN ('ok', 'failed')", $params);

	print "mode=$mode devices=$devices seconds={$m[1]} failed=$failed max_workers={$m[2]} empty=$empty\n";

	return hmib_bench_passes($mode, $count, $devices, (float) $m[1], $failed, $empty) ? 0 : 1;
}

if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
	try {
		$options = hmib_bench_parse_args(array_slice($_SERVER['argv'], 1), ['count', 'mode']);
	} catch (InvalidArgumentException $e) {
		print 'ERROR: ' . $e->getMessage() . "\n";

		exit(1);
	}

	$mode = $options['mode'] ?? 'gated';

	if (!isset($options['count'], HMIB_BENCH_LIMITS[$mode])) {
		print "usage: bench_run.php --count=N [--mode=gated|sweep]\n";

		exit(1);
	}

	chdir(__DIR__ . '/../../../..');

	include './include/cli_check.php';

	require_once $config['base_path'] . '/plugins/hmib/includes/health.php';

	exit(hmib_bench_run($mode, (int) $options['count']));
}
