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
 * One forced Host MIB run with every table due, and its result. Run it from
 * an installed plugin: plugins/hmib/tests/bench/. Exits 0 only when all the
 * benchmark devices were collected, nothing failed, and the run took under
 * the 60 second polling window.
 */

// tests/ can sit inside the web root on a git-clone install.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

$options = getopt('', ['count:']);
$count   = (int) ($options['count'] ?? 0);

if ($count < 1) {
	print "usage: bench_run.php --count=N\n";

	exit(1);
}

chdir(__DIR__ . '/../../../..');

include './include/cli_check.php';

require_once $config['base_path'] . '/plugins/hmib/includes/health.php';

$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($config['base_path'] . '/plugins/hmib/poller_hmib.php') . ' -M -f 2>&1';

// The scheduled run may hold the poller lock; wait for it, up to two minutes.
for ($attempt = 0; $attempt < 60; $attempt++) {
	$since  = db_fetch_cell('SELECT NOW()');
	$output = (string) shell_exec($command);

	if (!str_contains($output, 'is still running')) {
		break;
	}

	sleep(2);
}

if (!str_contains($output, 'Host Mib Polling Completed')) {
	print "ERROR: The run did not complete\n$output";

	exit(1);
}

$stats = (string) db_fetch_cell("SELECT value FROM settings WHERE name = 'stats_hmib'");

if (!preg_match('/Time:([\d.]+) Processes:(\d+)/', $stats, $m)) {
	print "ERROR: Unreadable stats_hmib: $stats\n";

	exit(1);
}

$params = [hmib_bench_site_id(), $since];

// A Device counts only when every collector ran for it in this run.
$devices = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM (
	SELECT cs.host_id
	FROM plugin_hmib_collector_status AS cs
	INNER JOIN host AS h ON h.id = cs.host_id
	WHERE h.site_id = ? AND cs.last_attempt >= ?
	GROUP BY cs.host_id
	HAVING COUNT(*) >= ' . count(hmib_collectors()) . ') AS collected', $params);

$failed = (int) db_fetch_cell_prepared("SELECT COUNT(*)
	FROM plugin_hmib_collector_status AS cs
	INNER JOIN host AS h ON h.id = cs.host_id
	WHERE h.site_id = ? AND cs.last_attempt >= ? AND cs.status = 'failed'", $params);

print "devices=$devices seconds={$m[1]} failed=$failed max_workers={$m[2]}\n";

exit($devices == $count && $failed == 0 && $m[1] < 60 ? 0 : 1);

/**
 * The id of the benchmark site.
 *
 * @return int
 */
function hmib_bench_site_id(): int {
	return (int) db_fetch_cell("SELECT id FROM sites WHERE name = 'hmib-bench'");
}
