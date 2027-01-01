#!/usr/bin/php -q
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

chdir(__DIR__);
chdir('../..');

// Has core leave out its connection to the main server, which a cut-off worker does not use and may wait seconds for.
if (in_array('--cut-off', $_SERVER['argv'] ?? [], true)) {
	$conn_mode = 'offline';
}

include('./include/cli_check.php');
include_once('./lib/poller.php');

include_once('./lib/snmp.php');
include_once('./lib/ping.php');

require_once(__DIR__ . '/includes/database.php');
require_once(__DIR__ . '/includes/health.php');
require_once(__DIR__ . '/includes/locks.php');
require_once(__DIR__ . '/includes/events.php');
require_once(__DIR__ . '/includes/saved_searches.php');
require_once(__DIR__ . '/includes/thresholds.php');
require_once(__DIR__ . '/includes/thold.php');
require_once(__DIR__ . '/includes/remote.php');
require_once(__DIR__ . '/includes/alarms.php');
require_once(__DIR__ . '/includes/watch.php');
require_once(__DIR__ . '/includes/remote_sync.php');

// Collector rows older than this are left by a process that died, and the main
// run stops waiting on its collectors once this long has passed since it began.
const HMIB_MAX_RUNTIME = 600;

// Discovery runs ahead of collection, so a worker that never reports must not hold it up.
const HMIB_DISCOVERY_TIMEOUT = 45;

// A registry entry older than this counts as abandoned; well beyond either run.
const HMIB_TASK_TIMEOUT = 2 * HMIB_MAX_RUNTIME;

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $start, $seed, $forcerun;

$debug          = false;
$forcerun       = false;
$manual         = false;
$poll_token     = '';
$forcediscovery = false;
$mainrun        = false;
$host_id        = '';
$discover_id    = '';
$start          = '';
$seed           = '';
$key            = '';
$cut_off        = false;

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--host-id':
				$host_id = $value;

				break;
			case '--discover-host':
				$discover_id = $value;

				break;
			case '--seed':
				$seed = $value;

				break;
			case '--key':
				$key = $value;

				break;
			case '-f':
			case '--force':
				$forcerun = true;

				break;
			case '--manual':
				$manual = true;

				break;
			case '--poll-token':
				$poll_token = $value;

				break;
			case '-fd':
			case '--force-discovery':
				$forcediscovery = true;

				break;
			case '-M':
				$mainrun = true;

				break;
			case '-s':
			case '--start':
				$start = $value;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			case '--cut-off':
				if ($parameter === $arg) {
					$cut_off = true;

					break;
				}

				// no break, it takes no value
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit;
		}
	}
}

// Check for mandatory parameters
if (!$mainrun && $host_id == '' && $discover_id == '') {
	print "FATAL: You must specify a Cacti host-id run\n";
	exit;
}

// On a remote, everything below reads and writes the main database; global.php
// left the default connection on the local one. A worker goes where its main run
// went, whatever it finds itself.
$connected = !$cut_off && hmib_remote_use_main_db();

if ($cut_off) {
	hmib_remote_go_local();
} elseif (!$connected && !$mainrun) {
	print 'WARNING: The main Cacti database is not reachable from this Data Collector, Device[' . ($discover_id != '' ? $discover_id : $host_id) . "] is not collected\n";
	exit(0);
}

// Core skips these hooks on a remote without a connection to main; they set the OID maps and the settings' defaults.
if (!$connected) {
	require_once(__DIR__ . '/setup.php');
	hmib_config_arrays();
	hmib_config_settings();
}

// Main would keep the session of a lost link for hours, with its Device lock and
// an open transaction, whose row locks fail every upload.
if ($connected && !hmib_is_main()) {
	db_execute('SET SESSION wait_timeout = ' . HMIB_MAX_RUNTIME);
	hmib_remote_sql_mode();
}

// Do not process if not enabled
if (read_config_option('hmib_enabled') == '' || !api_plugin_is_enabled('hmib')) {
	print 'WARNING: The Host Mib Collection is Down!  Exiting' . PHP_EOL;
	exit(0);
}

// Turn SIGTERM and SIGINT into a normal exit, so the shutdown functions still
// remove the locks this run holds.
if (function_exists('pcntl_signal')) {
	$hmib_stop = function () {
		exit(1);
	};

	pcntl_async_signals(true);
	pcntl_signal(SIGTERM, $hmib_stop);
	pcntl_signal(SIGINT, $hmib_stop);
}

if ($seed == '') {
	$seed = rand();
}

// A worker without the master's --start keeps it empty; checkHost() then times
// the run from its own start.
if ($start == '' && $mainrun) {
	$start = microtime(true);
}

if ($mainrun) {
	switch (hmib_remote_begin($connected)) {
		case 'collect':
			process_hosts();

			break;
		case 'deliver':
			hmib_poller_heartbeat();
			hmib_alarms_dispatch(hmib_poller_id());

			break;
	}
} elseif ($discover_id != '') {
	hmib_discover_host((int) $discover_id);
} else {
	// A Poll Now from the Dashboard and a scheduled run can ask for the same
	// Device at once; only one of them collects it.
	if (!hmib_host_lock((int) $host_id)) {
		print "WARNING: Device[$host_id] is already being collected!  Exiting\n";

		hmib_poll_run_mark((int) $host_id, $poll_token, 'busy');

		// The main run waits for its launch placeholder; do not leave it behind.
		if ($key != '') {
			db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [$key, hmib_poller_id()]);
		}

		exit(0);
	}

	hmib_collect_device((int) $host_id, (string) $poll_token, !empty($manual));
}

exit(0);

/**
 * Determines whether a scheduled collection task is due to run, based on
 * elapsed time since its last run versus its configured frequency, or
 * whether a forced run was requested. Called from process_hosts() to
 * decide whether autodiscovery/other periodic subtasks should run this
 * cycle.
 *
 * @param float    $start     The current run's start time (from
 *                            microtime(true)).
 * @param float|null $lastrun The task's last-run time as a Unix timestamp; may
 *                            carry fractional seconds when sourced from
 *                            microtime(true). Null (an unset settings row, e.g.
 *                            a task's first run) is treated as 0.
 * @param int|null $frequency The task's configured run frequency in
 *                            seconds; 0/null disables the task.
 *
 * @return bool True if the task is due to run, false otherwise.
 *
 * @global bool $forcerun Whether this run was started with '--force',
 *                        in which case the task always runs.
 */
function runCollector(float $start, ?float $lastrun, ?int $frequency): bool {
	global $forcerun;

	// read_config_option() returns null for an unset lastrun/frequency setting
	// (e.g. a task's very first run); normalize so the typed comparison is safe.
	$lastrun   = (float) $lastrun;
	$frequency = (int) $frequency;

	if ((empty($lastrun) || ($start - $lastrun) > $frequency) && $frequency > 0 || $forcerun) {
		return true;
	} else {
		return false;
	}
}

/**
 * Prints a debug message to stdout when CLI debug output is enabled.
 * Called throughout this script to report progress during collection.
 *
 * @param string $message The debug message to print.
 *
 * @return void
 *
 * @global bool $debug Whether debug output ('--debug' CLI flag) is
 *                     enabled; when false, this function is a no-op.
 */
function debug(string $message): void {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . trim($message) . "\n";
	}
}

/**
 * Determines whether an SNMP request performed through Cacti core's SNMP
 * library failed. Combines the failure signals core exposes: an exception
 * recorded in the global $snmp_error, the 'U' unavailable marker (or
 * false/null) returned by a failed GET or by a walk called with invalid
 * parameters, and 'Timeout' text core may leave in a GET result without
 * setting $snmp_error. A walk returns a parsed (possibly empty) array;
 * an empty array is a successful empty result and is not treated as a
 * failure. Used by the poller's collectors to count SNMP failures for
 * their summary warning logs.
 *
 * @param mixed $result The value returned by cacti_snmp_get() or
 *                      cacti_snmp_walk().
 *
 * @return bool True if the request failed, false otherwise.
 *
 * @global string $snmp_error The last SNMP error message set by Cacti
 *                            core's SNMP library.
 */
function hmib_snmp_request_failed($result): bool {
	global $snmp_error;

	if (!empty($snmp_error)) {
		return true;
	}

	if ($result === false || $result === null || $result === 'U') {
		return true;
	}

	// A GET can return timeout text without setting $snmp_error; a walk
	// returns a parsed array where empty means a successful empty result.
	if (is_string($result)) {
		return stripos($result, 'Timeout') !== false;
	}

	return false;
}

/**
 * A short reason for a failed SNMP request, for the collector status: the
 * SNMP error core recorded, the timeout text a GET returned, or a generic
 * 'no answer'.
 *
 * @param mixed $result The value returned by cacti_snmp_get() or
 *                      cacti_snmp_walk().
 *
 * @return string
 *
 * @global string $snmp_error The last SNMP error message set by Cacti
 *                            core's SNMP library.
 */
function hmib_snmp_error_text($result): string {
	global $snmp_error;

	if (!empty($snmp_error)) {
		return trim((string) $snmp_error);
	}

	if (is_string($result) && stripos($result, 'Timeout') !== false) {
		return 'Timeout';
	}

	return 'No answer';
}

/**
 * Scans the enabled, SNMP-capable Cacti hosts not yet registered to detect
 * which ones support the Host Resources MIB, by launching one discovery worker per
 * host (hmib_discover_host()) within the configured concurrency limit and
 * waiting for them. Holds a process lock (a plugin_hmib_processes row with
 * taskid 0) for the duration of the scan and records the last-run time when
 * finished. Called from process_hosts() when autodiscovery is due to run.
 *
 * @param float|null $deadline Unix time to give up on discovery; the default
 *                             is HMIB_DISCOVERY_TIMEOUT seconds from now,
 *                             and never past the run's own deadline.
 *
 * @return bool Always true.
 *
 * @global float $start The run's start time, which sets the run deadline.
 * @global mixed $seed  The current run's seed, which tags its placeholders.
 */
function autoDiscoverHosts(?float $deadline = null): bool {
	global $start, $seed;

	// Only devices not yet registered, newest first: when the time runs out it is
	// not the newly added devices that are left over.
	$params = [];
	$hosts  = db_fetch_assoc_prepared("SELECT host.id
		FROM host
		LEFT JOIN plugin_hmib_hrSystem AS hs
		ON hs.host_id=host.id
		WHERE hs.host_id IS NULL
		AND host.snmp_version>0
		AND host.disabled!='on'
		AND host.status!=1
		AND " . hmib_poller_hosts_sql($params) . '
		ORDER BY host.id DESC', $params);

	debug("Starting AutoDiscovery for '" . cacti_sizeof($hosts) . "' Hosts");

	// set a process lock
	db_execute_prepared('REPLACE INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (?, 0, ?)', [getmypid(), hmib_poller_id()]);

	// a lock left behind by a scan that died would hold off every later run
	register_shutdown_function(function () {
		if (hmib_main_known_lost()) {
			return;
		}

		db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND taskid = 0 AND poller_id = ?', [getmypid(), hmib_poller_id()]);
	});

	if (cacti_sizeof($hosts)) {
		$ids      = array_column($hosts, 'id');
		$run_end  = $start + HMIB_MAX_RUNTIME;
		$deadline = min($run_end, $deadline ?? microtime(true) + HMIB_DISCOVERY_TIMEOUT);
		$seconds  = $deadline < $run_end ? HMIB_DISCOVERY_TIMEOUT : HMIB_MAX_RUNTIME;
		$launched = hmib_launch_workers($ids, 'discover-host', (int) read_config_option('hmib_concurrent_processes'), $deadline);

		if ($launched < cacti_sizeof($ids) && !hmib_main_known_lost()) {
			print 'WARNING: AutoDiscovery stopped after ' . $seconds . " seconds, the remaining hosts wait for its next run\n";
			cacti_log('WARNING: Host MIB AutoDiscovery stopped after ' . $seconds . ' seconds', false, 'HMIB');
		}

		if (hmib_wait_workers($deadline) > 0) {
			// Only discovery has launched so far, so every placeholder of this
			// seed (pid above any real one) is a discovery worker that never started.
			// The youngest may only be starting up, so they are left alone.
			db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE taskid = ? AND poller_id = ? AND pid >= 2147483648 AND started < NOW() - INTERVAL 5 SECOND', [$seed, hmib_poller_id()]);
			$dropped = db_affected_rows();

			if ($dropped > 0) {
				cacti_log("WARNING: Dropped $dropped Host MIB discovery workers that never started", false, 'HMIB');
			}
		}
	}

	if (hmib_main_known_lost()) {
		return true;
	}

	// remove the process lock
	db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [getmypid(), hmib_poller_id()]);
	set_config_option(hmib_poller_setting('hmib_autodiscovery_lastrun'), time());
	hmib_remote_keep_paths();

	return true;
}

/**
 * Discovery worker: checks one host for the Host Resources MIB and registers
 * it in plugin_hmib_hrSystem when it answers. Called from this script's main
 * flow when run with '--discover-host=N'.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return void
 *
 * @global mixed $seed The launching run's seed, which it waits on.
 * @global mixed $key  The launch placeholder to remove.
 */
function hmib_discover_host(int $host_id): void {
	global $seed, $key;

	// register before dropping the placeholder, so the main run never sees neither
	db_execute_prepared('REPLACE INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (?, ?, ?)', [getmypid(), $seed, hmib_poller_id()]);

	if ($key != '') {
		db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [$key, hmib_poller_id()]);
	}

	register_shutdown_function(function () {
		db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [getmypid(), hmib_poller_id()]);
	});

	$host = db_fetch_row_prepared("SELECT *
		FROM host
		WHERE id = ?
		AND snmp_version>0
		AND disabled!='on'
		AND status!=1", [$host_id]);

	if (!cacti_sizeof($host)) {
		return;
	}

	$snmp_errors = 0;

	debug("AutoDiscovery Check for Host '" . $host['description'] . '[' . $host['hostname'] . "]'");
	$hostMib   = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.25.1', $host['snmp_version'],
		$host['snmp_username'], $host['snmp_password'],
		$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
		$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
		read_config_option('snmp_retries'), $host['max_oids']);

	if (hmib_snmp_request_failed($hostMib)) {
		$snmp_errors++;
	}

	$system   = cacti_snmp_get($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.1.1.0', $host['snmp_version'],
		$host['snmp_username'], $host['snmp_password'],
		$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
		$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
		read_config_option('snmp_retries'));

	if (hmib_snmp_request_failed($system)) {
		$snmp_errors++;
	}

	if (cacti_sizeof($hostMib)) {
		debug("Host '" . $host['description'] . '[' . $host['hostname'] . "]' Supports Host MIB Resources");
		db_execute_prepared('INSERT INTO plugin_hmib_hrSystem
			(host_id) VALUES (?)
			ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)',
			[$host['id']]);
	}

	if ($snmp_errors > 0) {
		cacti_log("WARNING: There were $snmp_errors SNMP errors while performing autoDiscover data for Device[$host_id]", false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
	}
}

/**
 * Launches one background worker per host, holding back while $limit worker
 * rows are in plugin_hmib_processes, and stopping once a remote has lost the
 * main server. Used for both collection and discovery.
 *
 * @param int[]  $host_ids  The Cacti host ids.
 * @param string $mode      'host-id' to collect, 'discover-host' to discover.
 * @param int    $limit     How many workers of this poller may run at once.
 * @param float  $deadline  Unix time after which nothing more is launched.
 * @param array  $names     Device labels by host id, for the collection NOTE line.
 *
 * @return int How many workers were launched.
 *
 * @global mixed $seed The current run's seed, used to tag its workers.
 */
function hmib_launch_workers(array $host_ids, string $mode, int $limit, float $deadline, array $names = []): int {
	global $seed;

	// static: discovery and collection both call this, and a placeholder key must not repeat
	static $i = 0;

	$limit    = max(1, $limit);
	$launched = 0;

	foreach ($host_ids as $host_id) {
		while (true) {
			if (hmib_main_lost() || microtime(true) > $deadline) {
				return $launched;
			}

			// taskid 0 is the discovery lock, not a worker
			if (db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_processes WHERE poller_id = ? AND taskid != 0', [hmib_poller_id()]) < $limit) {
				break;
			}

			usleep(100000);
		}

		// put a placeholder in place to prevent overloads on slow systems;
		// process ids stay below 2^31, so the key cannot match a worker's own row
		$key = 2147483648 + $i++;

		db_execute_prepared('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id, started) VALUES (?, ?, ?, NOW())', [$key, $seed, hmib_poller_id()]);

		if ($mode == 'host-id') {
			print "NOTE: Launching Host Collector For: '" . ($names[$host_id] ?? "Device[$host_id]") . "'\n";
		} else {
			debug("Launching Discovery Check For Device[$host_id]");
		}

		process_host((int) $host_id, $seed, $key, $mode);
		$launched++;
		usleep(10000);
	}

	return $launched;
}

/**
 * Waits until the workers of this run have finished, or the deadline passes.
 *
 * @param float $deadline Unix time to stop waiting.
 *
 * @return int How many workers were still unfinished at the deadline; 0 also
 *             when a remote has lost the main server, which hmib_main_lost() tells.
 *
 * @global mixed $seed The current run's seed, which tags its workers.
 */
function hmib_wait_workers(float $deadline): int {
	global $seed;

	while (true) {
		if (hmib_main_lost()) {
			return 0;
		}

		$processes_left = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_processes WHERE poller_id = ? AND taskid = ?', [hmib_poller_id(), $seed]);

		if ($processes_left == 0) {
			print "NOTE: All Processes Complete\n";

			return 0;
		} elseif (microtime(true) > $deadline) {
			return $processes_left;
		}

		debug("Waiting on '$processes_left' Processes");
		usleep(500000);
	}
}

/**
 * Master process orchestrating a full Host MIB collection cycle: runs
 * autodiscovery when due, purges stale process locks, then launches a
 * background per-host collector process (process_host()) for every
 * discovered Host MIB device this poller collects (hmib_poller_hosts_sql()),
 * respecting the configured concurrency limit, and waits for all of them to
 * finish. Once complete, the main poller alone purges data for hosts removed
 * from Cacti (when auto-purge is enabled), recomputes summary statistics
 * (CPU/memory/swap) in plugin_hmib_hrSystem, re-detects host OS types, and
 * launches the graph automation process. Every poller records its heartbeat
 * once it holds the run lock and again at the end, and sends its alarms; a
 * remote that collects its own Devices copies their state to its local database
 * before that, and again when it handled any alarm. A remote that is cut off
 * does all of this in its local database, and one that loses the main server
 * stops there.
 * Called from this script's main flow when run with the '-M' (main run) flag.
 *
 * @return void
 *
 * @global float $start The run's start time (from microtime(true)),
 *                      used to decide which sub-collectors are due and
 *                      to compute overall run duration.
 * @global mixed $seed  A random value identifying this run, used to tag
 *                      and track the per-host collector processes it
 *                      launches.
 */
function process_hosts(): void {
	global $start, $seed;

	print "NOTE: Processing Hosts Begins\n";

	if (!hmib_poller_lock()) {
		print "WARNING: Another Host Mib Collector is still running!  Exiting\n";
		exit(0);
	}

	hmib_poller_heartbeat();

	// A source update that keeps the version number skips the upgrade code.
	// Every poller runs it on the main server, one at a time, or two could add the same column.
	$setup_locked = db_fetch_cell("SELECT GET_LOCK(CONCAT('hmib_setup_', DATABASE()), 60)") == 1;

	hmib_collector_status_setup();
	hmib_filesystems_setup();
	hmib_process_events_setup();
	hmib_software_events_setup();
	hmib_searches_setup();
	hmib_type_frequency_setup();
	hmib_hrsystem_setup();
	hmib_alarms_setup();
	hmib_watch_setup();
	hmib_date_columns_setup();
	hmib_processes_setup();
	hmib_hrswrun_index_setup();

	if ($setup_locked) {
		db_fetch_cell("SELECT RELEASE_LOCK(CONCAT('hmib_setup_', DATABASE()))");
	}

	hmib_threshold_mode_sync();

	if (hmib_is_main()) {
		hmib_poll_runs_prune();
		hmib_sync_request();
	}

	// Purge collectors that run longer than 10 minutes
	db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE (UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started)) > ?', [HMIB_MAX_RUNTIME]);

	// Do not process while this poller's collectors are still running
	if (db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_processes WHERE poller_id = ?', [hmib_poller_id()]) > 0) {
		print "WARNING: Another Host Mib Collector is still running!  Exiting\n";
		exit(0);
	}

	/* All time/dates will be stored in timestamps
	 * Get Autodiscovery Lastrun Information
	 */
	$auto_discovery_lastrun = read_config_option(hmib_poller_setting('hmib_autodiscovery_lastrun'));

	// Get Collection Frequencies (in seconds)
	$auto_discovery_freq = read_config_option('hmib_autodiscovery_freq');

	// Set the booleans based upon current times
	if (read_config_option('hmib_autodiscovery') == 'on') {
		print "NOTE: Auto Discovery Starting\n";

		if (runCollector($start, $auto_discovery_lastrun, $auto_discovery_freq)) {
			autoDiscoverHosts();

			if (hmib_remote_run_lost()) {
				return;
			}
		}

		print "NOTE: Auto Discovery Complete\n";
	}

	/* The hosts to scan will
	 *  1) Not be disabled,
	 *  2) Be linked to the host table
	 *  3) Be up and operational
	 *  4) Still have SNMP enabled
	 *  5) Be this poller's to collect
	 */
	$params = [];
	$hosts  = db_fetch_assoc_prepared("SELECT hm.host_id, host.description, host.hostname FROM plugin_hmib_hrSystem AS hm
		INNER JOIN host
		ON host.id=hm.host_id
		WHERE host.disabled!='on'
		AND host.status!=1
		AND host.snmp_version>0
		AND " . hmib_poller_hosts_sql($params), $params);

	// Main cleans every poller's down Devices; a disconnected collector cleans its own locally.
	// Read once, so a Device that recovers meanwhile loses both rows and attempts, or neither.
	if (hmib_is_main() || hmib_is_cut_off()) {
		$gone_params = [];
		$gone_where  = hmib_is_main() ? '' : ' AND ' . hmib_poller_hosts_sql($gone_params);
		$gone        = db_fetch_assoc_prepared("SELECT id FROM host WHERE (disabled='on' OR host.status=1)" . $gone_where, $gone_params);

		foreach (array_chunk(array_column(is_array($gone) ? $gone : [], 'id'), 1000) as $ids) {
			$in = implode(', ', array_fill(0, cacti_sizeof($ids), '?'));

			db_execute_prepared("DELETE FROM plugin_hmib_hrSWRun WHERE host_id IN ($in)", $ids);
			db_execute_prepared("DELETE FROM plugin_hmib_hrDevices WHERE host_id IN ($in)", $ids);
			db_execute_prepared("DELETE FROM plugin_hmib_hrStorage WHERE host_id IN ($in)", $ids);
			db_execute_prepared("DELETE FROM plugin_hmib_hrProcessor WHERE host_id IN ($in)", $ids);

			/* Last, after the rows: without their last attempt, the collectors of the
			 * rows deleted above are due at the first run after the Device is back,
			 * instead of after their frequency. The system and installed software
			 * collections keep their rows, and so their times.
			 */
			db_execute_prepared("DELETE FROM plugin_hmib_collector_status
				WHERE collector IN ('hrSWRun', 'hrSWRunPerf', 'hrDevices', 'hrStorage', 'hrProcessor')
				AND host_id IN ($in)", $ids);
		}
	}

	$concurrent_processes = read_config_option('hmib_concurrent_processes');

	print "NOTE: Launching Collectors Starting\n";

	$deadline = $start + HMIB_MAX_RUNTIME;
	$host_ids = [];
	$names    = [];

	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $host) {
			$host_ids[]              = $host['host_id'];
			$names[$host['host_id']] = $host['description'] . '[' . $host['hostname'] . ']';
		}
	}

	$launched = hmib_launch_workers($host_ids, 'host-id', (int) $concurrent_processes, $deadline, $names);

	if (hmib_remote_run_lost()) {
		return;
	}

	if ($launched < cacti_sizeof($host_ids)) {
		print 'WARNING: No free collector after ' . HMIB_MAX_RUNTIME . " seconds, not launching the remaining hosts\n";
	}

	print "NOTE: All Hosts Launched, proceeding to wait for completion\n";

	// wait for all processes to end or max run time
	$processes_left = hmib_wait_workers($deadline);

	if (hmib_remote_run_lost()) {
		return;
	}

	if ($processes_left > 0) {
		print "WARNING: Stopped waiting on '$processes_left' Processes after " . HMIB_MAX_RUNTIME . " seconds\n";
		cacti_log("WARNING: Stopped waiting on $processes_left Host MIB collectors after " . HMIB_MAX_RUNTIME . ' seconds', false, 'HMIB');
	}

	if (hmib_is_main() && read_config_option('hmib_autopurge') == 'on') {
		print "NOTE: Auto Purging Hosts\n";

		$dead_hosts = db_fetch_assoc('SELECT host_id FROM plugin_hmib_hrSystem AS hr
			LEFT JOIN host
			ON host.id=hr.host_id
			WHERE host.id IS NULL');

		if (cacti_sizeof($dead_hosts)) {
			foreach ($dead_hosts as $host) {
				print "Purging Host with ID '" . $host['host_id'] . "'\n";
			}

			// one statement per table covers every removed device
			foreach (['plugin_hmib_hrSWRun', 'plugin_hmib_hrSWRun_last_seen', 'plugin_hmib_hrDevices', 'plugin_hmib_hrStorage', 'plugin_hmib_hrFS', 'plugin_hmib_hrProcessor', 'plugin_hmib_hrSWInstalled', 'plugin_hmib_hrSWInstalled_events', 'plugin_hmib_collector_status', 'plugin_hmib_hrSWRun_events', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_watch_memory', 'plugin_hmib_watch_history', 'plugin_hmib_watch_breaches', 'plugin_hmib_watch_recent', 'plugin_hmib_watch_baseline', 'plugin_hmib_hrSystem'] as $table) {
				db_execute("DELETE hr FROM $table AS hr
					LEFT JOIN host
					ON host.id=hr.host_id
					WHERE host.id IS NULL");
			}
		}
	}

	hmib_alarms_close_removed();

	// The main poller does this for every poller, a remote that is cut off for its own rows.
	if (hmib_is_main() || hmib_is_cut_off()) {
		// Process and software events are kept 30 days unless set otherwise; 0 keeps them all.
		$events_days = read_config_option('hmib_events_retention_days');
		$events_days = $events_days === '' || $events_days === false || $events_days === null ? 30 : (int) $events_days;

		if ($events_days > 0) {
			db_execute_prepared('DELETE FROM plugin_hmib_hrSWRun_events WHERE time < NOW() - INTERVAL ? DAY', [$events_days]);
			db_execute_prepared('DELETE FROM plugin_hmib_hrSWInstalled_events WHERE time < NOW() - INTERVAL ? DAY', [$events_days]);
		}

		hmib_alarms_prune($events_days);
	}

	// Fleet-wide steps: the main poller runs them for every poller.
	if (hmib_is_main()) {
		// 0, the default, keeps the Use History rows for good
		$history_days = (int) read_config_option('hmib_history_retention_days');

		if ($history_days > 0) {
			db_execute_prepared('DELETE FROM plugin_hmib_hrSWRun_last_seen WHERE last_seen < NOW() - INTERVAL ? DAY', [$history_days]);
		}

		hmib_alarms_fail_orphans();

		print "NOTE: Updating Summary Statistics for Each Host\n";

		hmib_update_summaries();
	}

	// take time and log performance data
	$end = microtime(true);

	$cacti_stats = sprintf(
		'Time:%0.2f ' .
		'Processes:%s ' .
		'Hosts:%s',
		round($end - $start,2),
		$concurrent_processes,
		cacti_sizeof($hosts));

	// log to the database
	set_config_option(hmib_poller_setting('stats_hmib'), $cacti_stats);
	hmib_remote_keep_paths();

	// log to the logfile
	cacti_log('HMIB STATS: ' . $cacti_stats , true, 'SYSTEM');
	print "NOTE: Host Mib Polling Completed, $cacti_stats\n";

	// launch the graph creation process
	if (hmib_is_main()) {
		process_graphs();
	}

	// Before and after the alarms are sent, see hmib_sync_state_copy().
	$copies = !hmib_is_main() && !hmib_is_cut_off() && hmib_remote_collection();

	if ($copies) {
		hmib_sync_state_copy();

		// PDO reports a transaction as open after its connection is gone, and the sending would refuse to run inside it.
		if (hmib_remote_run_lost()) {
			return;
		}
	}

	// each poller sends its own devices' alarms
	$handled = array_sum(hmib_alarms_dispatch(hmib_poller_id()));

	if ($copies && $handled > 0) {
		hmib_sync_state_copy();
	}

	// keeps main from failing this poller's unsent alarms
	if (!hmib_main_lost()) {
		hmib_poller_heartbeat();
	}
}

/**
 * Launches a background poller_hmib.php worker process for a single host.
 * Called from hmib_launch_workers().
 *
 * @param int   $host_id The host id to work on.
 * @param mixed $seed    The current run's seed value, used to tag the
 *                       launched process.
 * @param mixed $key     The placeholder process-lock key to pass
 *                       through so the worker can remove it once it
 *                       registers its own lock.
 * @param string $mode   'host-id' to collect, 'discover-host' to discover.
 *
 * @return void
 *
 * @global array $config   Cacti global configuration array; used to
 *                         resolve the PHP binary and this plugin's
 *                         poller script path.
 * @global bool  $debug    Whether debug output is enabled, propagated
 *                         to the worker via '--debug'.
 * @global float $start    The current run's start time, propagated to
 *                         the worker via '--start'.
 * @global bool  $forcerun Whether this run was forced, propagated to
 *                         the worker via '--force'.
 */
function process_host(int $host_id, $seed, $key, string $mode = 'host-id'): void {
	global $config, $debug, $start, $forcerun;

	exec_background(read_config_option('path_php_binary'),' -q' . hmib_remote_php_options() . ' ' .
		$config['base_path'] . '/plugins/hmib/poller_hmib.php' .
		' --' . $mode . '=' . $host_id .
		' --start=' . $start .
		' --seed=' . $seed .
		' --key=' . $key .
		($forcerun ? ' --force' : '') .
		($debug ? ' --debug' : '') .
		(hmib_is_cut_off() ? ' --cut-off' : ''));
}

/**
 * Launches a background poller_graphs.php process to run graph
 * automation once all per-host data collection has completed. Called
 * from process_hosts() at the end of a collection cycle.
 *
 * @return void
 *
 * @global array $config   Cacti global configuration array; used to
 *                         resolve the PHP binary and poller_graphs.php
 *                         path.
 * @global bool  $debug    Whether debug output is enabled, propagated
 *                         via '--debug'.
 * @global float $start    Reserved/declared for parity with
 *                         process_host(); not used directly here.
 * @global bool  $forcerun Whether this run was forced, propagated via
 *                         '--force'.
 */
function process_graphs(): void {
	global $config, $debug, $start, $forcerun;

	exec_background(read_config_option('path_php_binary'),' -q ' .
		$config['base_path'] . '/plugins/hmib/poller_graphs.php' .
		($forcerun ? ' --force' : '') .
		($debug ? ' --debug' : ''));
}

/**
 * Takes the main run's lock for the rest of this process, and releases it when
 * the process ends: the run exits from several places, so a finally block
 * would not see every one. Its registry entry expires on age alone: the run
 * stops launching and waiting on collectors HMIB_MAX_RUNTIME seconds after it
 * began, well inside HMIB_TASK_TIMEOUT. A named lock is freed by the server
 * when the connection ends, so a run that dies cannot leave it behind. NULL
 * from an error counts as held.
 *
 * Only the main poller takes it. A remote's run holds the local lock of
 * hmib_remote_begin(): one on main would outlive a lost link and hold up the
 * runs after it.
 *
 * @return bool True when this run may go on.
 */
function hmib_poller_lock(): bool {
	if (!hmib_is_main()) {
		return true;
	}

	$taskid     = hmib_poller_id();
	$registered = hmib_task_lock('poller', $taskid, 0, HMIB_TASK_TIMEOUT);

	$locked = $registered ?? db_fetch_cell_prepared("SELECT GET_LOCK(CONCAT('hmib_poller_', DATABASE(), '_', ?), 0)", [$taskid]) == 1;

	if ($locked) {
		register_shutdown_function('hmib_poller_unlock', $registered !== null, $taskid);
	}

	return $locked;
}

/**
 * Releases the lock taken by hmib_poller_lock().
 *
 * @param bool $registered Whether the lock is held in the process registry.
 * @param int  $taskid     The registry task id.
 *
 * @return void
 */
function hmib_poller_unlock(bool $registered, int $taskid): void {
	if ($registered) {
		hmib_task_unlock('poller', $taskid);
	} else {
		db_fetch_cell_prepared("SELECT RELEASE_LOCK(CONCAT('hmib_poller_', DATABASE(), '_', ?))", [$taskid]);
	}
}

/**
 * Takes the per-Device collection lock for the rest of this process; hmib.php
 * asks whether it is held to show a running poll. A Poll Now starts the
 * collector from whichever web server took the request, so its registry entry
 * expires on age alone; checkHost() renews it before each collector, and it is
 * removed when the process ends. A named lock is freed by the server when the
 * connection ends, so a collector that dies cannot leave it behind.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return bool True when this process now holds the lock.
 */
function hmib_host_lock(int $host_id): bool {
	$registered = hmib_task_lock('host', $host_id, 0, HMIB_TASK_TIMEOUT);

	if ($registered) {
		register_shutdown_function(function () use ($host_id) {
			// Core would try to reconnect; hmib_remote_clear_lost() removes the entry.
			if (!hmib_main_known_lost()) {
				hmib_task_unlock('host', $host_id);
			}
		});
	}

	return $registered ?? db_fetch_cell_prepared("SELECT GET_LOCK(CONCAT('hmib_host_', DATABASE(), '_', ?), 0)", [$host_id]) == 1;
}

/**
 * Renews the per-Device lock taken by hmib_host_lock(). A named lock needs
 * nothing; a registry entry is renewed, and reported lost once another
 * worker may hold the Device.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return bool False once the lock is lost.
 */
function hmib_host_lock_renew(int $host_id): bool {
	if (hmib_task_renew('host', $host_id) !== false) {
		return true;
	}

	print "WARNING: Device[$host_id] lock was lost, stopping its collection\n";
	cacti_log(sprintf('WARNING: Device[%d] Host MIB collection lock was lost, stopping its collection', $host_id), false, 'HMIB');

	return false;
}

/**
 * Updates the figures of plugin_hmib_hrSystem that are derived from the
 * collected tables: CPU load and count from hrProcessor, memory and swap from
 * hrStorage, the OS type from the OS Types table, and the cleared usage of
 * Devices that are down. Called at the end of every main run for all Devices,
 * and by a manual poll for its own Device.
 *
 * @param int $host_id The Device to update, or 0 for every Device.
 *
 * @return void
 */
function hmib_update_summaries(int $host_id = 0): void {
	$host_where  = $host_id > 0 ? ' AND hrs.host_id = ?' : '';
	$host_params = $host_id > 0 ? [$host_id] : [];

	// update some statistics in hrSystem
	$stats = db_fetch_assoc_prepared('SELECT
		host.id AS host_id,
		host.status AS host_status,
		AVG(`load`) AS cpuPercent,
		COUNT(`load`) AS numCpus
		FROM host
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrProcessor AS hrp
		ON hrp.host_id=hrs.host_id
		WHERE 1=1' . $host_where . '
		GROUP BY host.id, host.status',
		$host_params);

	if (cacti_sizeof($stats)) {
		$sql_insert = '';

		$sql_prefix = 'INSERT INTO plugin_hmib_hrSystem
			(host_id, host_status, cpuPercent, numCpus) VALUES ';

		$sql_suffix = ' ON DUPLICATE KEY UPDATE
			host_status=VALUES(host_status),
			cpuPercent=VALUES(cpuPercent),
			numCpus=VALUES(numCpus)';

		$j = 0;

		foreach ($stats as $s) {
			$sql_insert .= (strlen($sql_insert) ? ', ' : '') . '(' .
				(int) $s['host_id'] . ', ' .
				(int) $s['host_status'] . ', ' .
				(float) $s['cpuPercent'] . ', ' .
				(int) $s['numCpus'] . ')';

			$j++;

			if (($j % 200) == 0) {
				db_execute($sql_prefix . $sql_insert . $sql_suffix);
				$sql_insert = '';
			}
		}

		if (strlen($sql_insert)) {
			db_execute($sql_prefix . $sql_insert . $sql_suffix);
		}
	}

	// update the memory size; memory and swap use follow below
	db_execute_prepared('INSERT INTO plugin_hmib_hrSystem
		(host_id, memSize)
		SELECT host_id,
		MAX(CASE WHEN type=12 THEN size * allocationUnits ELSE 0 END) AS memSize
		FROM plugin_hmib_hrStorage
		WHERE type IN(12,13)' . ($host_id > 0 ? ' AND host_id = ?' : '') . '
		GROUP BY host_id
		ON DUPLICATE KEY UPDATE
			memSize=VALUES(memSize)',
		$host_params);

	// The agent's own RAM size beats the largest RAM row: bsnmpd also lists kernel memory zones as RAM.
	// At its cap it is not the RAM size, as in hmib_memory_used_percent().
	db_execute_prepared('UPDATE plugin_hmib_hrSystem SET memSize = hrMemorySize * 1024
		WHERE hrMemorySize > 0 AND hrMemorySize < ?' . ($host_id > 0 ? ' AND host_id = ?' : ''),
		array_merge([HMIB_HRMEMORYSIZE_CAP_KB], $host_params));

	$rows = db_fetch_assoc_prepared('SELECT host_id, type, description, size, used, allocationUnits
		FROM plugin_hmib_hrStorage
		WHERE (type IN(12,13) OR description IN (\'Memory buffers\', \'Cached memory\'))' . ($host_id > 0 ? ' AND host_id = ?' : ''),
		$host_params);

	$storage = [];

	// false is a failed query: no memory to update
	foreach (is_array($rows) ? $rows : [] as $row) {
		$storage[$row['host_id']][] = $row;
	}

	// A Device up whose last walk gave no RAM or swap rows has no known memory
	// use: NULL, not the 0 or the value of an earlier walk. That walk may be
	// from before this run, as a remote's is. Down and disabled Devices are
	// cleared below.
	$walked = !is_array($rows) ? false : db_fetch_assoc_prepared("SELECT cs.host_id
		FROM plugin_hmib_collector_status AS cs
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id = cs.host_id
		WHERE cs.collector = 'hrStorage'
		AND cs.status IN ('ok', 'empty')
		AND hrs.host_status >= 2" . $host_where,
		$host_params);

	foreach (is_array($walked) ? $walked : [] as $row) {
		$storage[$row['host_id']] ??= [];

		if (!cacti_sizeof(array_filter($storage[$row['host_id']], fn ($memory_row) => in_array((int) $memory_row['type'], [12, 13], true)))) {
			db_execute_prepared('UPDATE plugin_hmib_hrSystem SET memSize = 0
				WHERE host_id = ? AND (hrMemorySize = 0 OR hrMemorySize >= ?)',
				[$row['host_id'], HMIB_HRMEMORYSIZE_CAP_KB]);
		}
	}

	// Only a RAM row of the size the agent reports is all of the RAM. When the
	// sizes cannot be read the memory use is unknown (null), not taken from the
	// largest RAM row, which on bsnmpd is a kernel zone.
	$ram_sizes = db_fetch_assoc_prepared('SELECT host_id, hrMemorySize FROM plugin_hmib_hrSystem
		WHERE hrMemorySize > 0' . ($host_id > 0 ? ' AND host_id = ?' : ''),
		$host_params);
	$ram_sizes = is_array($ram_sizes) ? array_column($ram_sizes, 'hrMemorySize', 'host_id') : null;

	foreach (array_chunk($storage, 200, true) as $chunk) {
		$params = [];

		foreach ($chunk as $id => $host_rows) {
			$swap = hmib_swap_usage($host_rows);

			// NULL is unknown: shown as N/A, and left out of averages and alarms.
			array_push($params, $id, $ram_sizes === null ? null : hmib_memory_used_percent($host_rows, (float) ($ram_sizes[$id] ?? 0) * 1024), (int) $swap['size'], $swap['percent']);
		}

		db_execute_prepared('INSERT INTO plugin_hmib_hrSystem (host_id, memUsed, swapSize, swapUsed) VALUES ' .
			implode(', ', array_fill(0, cacti_sizeof($chunk), '(?, ?, ?, ?)')) . '
			ON DUPLICATE KEY UPDATE memUsed=VALUES(memUsed), swapSize=VALUES(swapSize), swapUsed=VALUES(swapUsed)',
			$params);
	}

	print "NOTE: Detecting Host Types Based Upon Host Types Table\n";

	$types = db_fetch_assoc('SELECT * FROM plugin_hmib_hrSystemTypes ORDER BY id');

	if (cacti_sizeof($types)) {
		foreach ($types as $t) {
			db_execute_prepared('UPDATE plugin_hmib_hrSystem AS hrs SET host_type = ?
				WHERE hrs.sysDescr LIKE ?
				AND hrs.sysObjectID LIKE ?' . $host_where,
				array_merge([$t['id'], '%' . $t['sysDescrMatch'] . '%', $t['sysObjectID'] . '%'], $host_params));
		}
	}

	// for hosts that are down, clear information; their memory use is not known,
	// so it is left out of the averages
	db_execute_prepared('UPDATE plugin_hmib_hrSystem AS hrs
		SET users=0, cpuPercent=0, processes=0, memUsed=NULL, swapUsed=0, uptime=0, sysUptime=0
		WHERE host_status IN (0,1)' . $host_where,
		$host_params);
}

/**
 * Runs the full set of per-host Host MIB collectors for a single device
 * (system info, devices, running processes and their performance,
 * installed software, storage, processor), each only when its own
 * configured collection interval is due. Called from this script's main
 * flow when run with a specific '--host-id' (i.e. as a per-host worker
 * launched by process_host()).
 *
 * @param int $host_id The host id to collect data for.
 *
 * @return bool False when the Device's lock, or a remote's link to the main
 *              server, was lost part way: the remaining collectors and history
 *              writes are skipped, as another worker may now hold the Device.
 *
 * @global array $config      Cacti global configuration array (declared
 *                            but not directly used here).
 * @global float $start       The master run's start time, used to decide
 *                            which sub-collectors are due and recorded as
 *                            their last attempt; empty in a worker without
 *                            one, which then uses the time it gets here.
 * @global mixed $seed        The current run's seed value, used to
 *                            register this worker's process lock.
 * @global mixed $key         The placeholder process-lock key from the
 *                            launching process_host() call, removed
 *                            once this worker registers its own lock.
 * @global int   $snmp_errors Reset and accumulated here to track SNMP
 *                            query failures during this host's
 *                            collection.
 * @global bool  $manual      Whether this is a Poll Now ('--manual'), which
 *                            refreshes Use History without adding use time.
 */
function checkHost(int $host_id): bool {
	global $config, $start, $seed, $key, $snmp_errors, $manual;

	$snmp_errors = 0;

	// set a process lock, then remove the launch placeholder, so the main run never sees neither
	db_execute_prepared('REPLACE INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (?, ?, ?)', [getmypid(), $seed, hmib_poller_id()]);

	if ($key != '') {
		db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [$key, hmib_poller_id()]);
	}

	// obtain host information
	$host = db_fetch_row_prepared('SELECT *
		FROM host WHERE id = ?',
		[$host_id]);

	$lost = false;

	if (is_array($host) && cacti_sizeof($host)) {
		// One reference time, both for the due checks and as the last attempt, so
		// tables are timed from run start to run start, whatever the Device's
		// place in the queue or the length of the earlier walks.
		$run_start                  = (int) ($start ?: time());
		$host['hmib_attempt_start'] = $run_start;

		// Run the collectors
		cacti_log(sprintf('Running Device System Info Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		$has_mib  = collect_hrSystem($host);
		$outcomes = [];

		// collect_hrSystem() only says whether to go on; its status is recorded.
		if (empty($manual)) {
			$system = hmib_get_collector_status((int) $host['id'])['hrSystem']['status'] ?? null;

			if ($system !== null) {
				$outcomes['hrSystem'] = $system;
			}
		}

		if (!$has_mib) {
			cacti_log(sprintf('Device[%s] returned no Host Resources MIB, skipping collection', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

			if (empty($manual)) {
				hmib_alarms_after_collection($host, $outcomes);
			}

			db_execute_prepared('DELETE FROM plugin_hmib_processes
				WHERE pid = ? AND poller_id = ?',
				[getmypid(), hmib_poller_id()]);

			return true;
		}

		// Read after the system collection; the OS type may override the frequencies.
		$type_row = db_fetch_row_prepared('SELECT hrst.*
			FROM plugin_hmib_hrSystem AS hrs
			INNER JOIN plugin_hmib_hrSystemTypes AS hrst ON hrs.host_type = hrst.id
			WHERE hrs.host_id = ?',
			[$host_id]) ?: null;

		$attempts = hmib_collector_last_attempts($host_id);

		// A collection can outlast its Device's lease: renew it before each due
		// collector, and stop once it is lost to another worker, or main is lost.
		$due = function (string $collector) use ($host_id, $type_row, $attempts, $run_start, &$lost): bool {
			global $forcerun;

			if ($lost || !hmib_collector_due($attempts[$collector] ?? null, hmib_collector_frequency($collector, $type_row), $run_start, (bool) $forcerun)) {
				return false;
			}

			$lost = hmib_main_lost() || !hmib_host_lock_renew($host_id);

			return !$lost;
		};

		if ($due('hrDevices')) {
			cacti_log(sprintf('Running Device Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
			$outcomes['hrDevices'] = collect_hrDevices($host);
		}

		if ($due('hrSWRun')) {
			cacti_log(sprintf('Running Running Process Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

			// Compare with the previous collection before the performance
			// collector rewrites the same rows.
			$swrun  = $outcomes['hrSWRun'] = collect_hrSWRun($host);
			// A Poll Now of a remote's Device leaves its process events to that remote.
			$track  = $swrun === 'ok' && !(!empty($manual) && hmib_remote_collection() && $host['poller_id'] > 1);
			$events = $track ? hmib_track_process_events((int) $host['id']) : [];

			// A Poll Now never alarms.
			if (empty($manual)) {
				foreach ($events as $event) {
					if ($event['event'] === 'reboot') {
						hmib_alarm_occurrence($host, 'device_reboot', 'warning', [
							'summary' => __('%s appears to have rebooted (%d of %d long-running processes restarted)', $host['description'], $event['before'] - $event['after'], $event['before'], 'hmib')
						]);
					}
				}

				hmib_watch_evaluate($host, $swrun);
			}
		}

		$perf_seconds = 0;

		if ($due('hrSWRunPerf')) {
			cacti_log(sprintf('Running Running Process Performance Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

			// Read before the collection records its own outcome.
			$perf_before = db_fetch_cell_prepared("SELECT status FROM plugin_hmib_collector_status WHERE host_id = ? AND collector = 'hrSWRunPerf'", [$host_id]);

			$outcomes['hrSWRunPerf'] = collect_hrSWRunPerf($host);

			// Each scheduled collection stands for one collection interval of
			// use. A Poll Now is extra, so it only refreshes last_seen: counting
			// the interval again would add use time for every click. Nor does a
			// collection that failed, or the first good one of a Device, after it
			// was down or after a failed one: no sample of use came before it.
			$perf_seconds = empty($manual) && $perf_before === 'ok' && $outcomes['hrSWRunPerf'] === 'ok' ? max(0, hmib_collector_frequency('hrSWRunPerf', $type_row)) : 0;
		}

		if ($due('hrSWInstalled')) {
			cacti_log(sprintf('Running Software Install Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
			$outcomes['hrSWInstalled'] = collect_hrSWInstalled($host);
		}

		if ($due('hrStorage')) {
			cacti_log(sprintf('Running Storage Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
			$outcomes['hrStorage'] = collect_hrStorage($host);
		}

		if ($due('hrProcessor')) {
			cacti_log(sprintf('Running Processor Collection for Device[%s]', $host['id']), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
			$outcomes['hrProcessor'] = collect_hrProcessor($host);
		}

		// Main can also go away during the last collector.
		$lost = $lost || hmib_main_lost();

		if ($lost) {
			if (!hmib_main_known_lost()) {
				db_execute_prepared('DELETE FROM plugin_hmib_processes
					WHERE pid = ? AND poller_id = ?',
					[getmypid(), hmib_poller_id()]);
			}

			return false;
		}

		// Once per Device, and before the process lock goes, so the run waits for it.
		if (empty($manual)) {
			hmib_alarms_after_collection($host, $outcomes);
		}

		// compensate for batch systems
		$time = substr((string) time(), 0, 3);

		// update the most recent table
		db_execute_prepared("INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time)
			SELECT DISTINCT host_id, name, ? AS `total_time`
			FROM plugin_hmib_hrSWRun
			WHERE host_id = ?
			AND name NOT LIKE ?
			ON DUPLICATE KEY UPDATE
				last_seen=NOW(),
				total_time=total_time+VALUES(total_time)",
			[$perf_seconds, $host['id'], $time . '%']);

		// remove the process lock
		db_execute_prepared('DELETE FROM plugin_hmib_processes
			WHERE pid = ? AND poller_id = ?',
			[getmypid(), hmib_poller_id()]);

		// remove odd entries
		db_execute_prepared("DELETE FROM plugin_hmib_hrSWRun_last_seen WHERE name='' OR name LIKE ?", [$time . '%']);

		if ($snmp_errors > 0) {
			cacti_log("WARNING: Device[$host_id] experienced $snmp_errors SNMP Errors while performing data.  Increase logging to HIGH to see errors.", false, 'HMIB');
		}
	} else {
		// deleted after the run listed it: the run must not wait for this lock
		db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE pid = ? AND poller_id = ?', [getmypid(), hmib_poller_id()]);
	}

	return true;
}

/**
 * Collects one Device as a worker that holds its lock, and follows the Poll
 * Now run named by $poll_token, if any.
 *
 * @param int    $host_id    The Cacti host id.
 * @param string $poll_token The Poll Now run, or '' for a scheduled run.
 * @param bool   $manual     Whether this is a Poll Now ('--manual').
 *
 * @return void
 */
function hmib_collect_device(int $host_id, string $poll_token, bool $manual): void {
	hmib_poll_run_mark($host_id, $poll_token, 'running');

	// Another worker holds the Device now and finishes its collection, or main is out of reach.
	if (!checkHost($host_id)) {
		if (!hmib_main_known_lost()) {
			hmib_poll_run_mark($host_id, $poll_token, 'busy');
		}

		return;
	}

	// The main run updates these for every Device; a manual poll does it for
	// its own Device so the Dashboard shows the new totals straight away.
	if ($manual) {
		// After a source update that keeps the version, memUsed takes NULL only
		// once the main run changed it; a Poll Now can come first.
		$setup_locked = db_fetch_cell("SELECT GET_LOCK(CONCAT('hmib_setup_', DATABASE()), 60)") == 1;

		if ($setup_locked) {
			try {
				hmib_hrsystem_setup();
			} finally {
				db_fetch_cell("SELECT RELEASE_LOCK(CONCAT('hmib_setup_', DATABASE()))");
			}
		}

		$column = db_fetch_row("SHOW COLUMNS FROM `plugin_hmib_hrSystem` WHERE Field = 'memUsed'");

		if (($column['Null'] ?? '') !== 'YES') {
			hmib_poll_run_mark($host_id, $poll_token, 'schema');

			return;
		}

		hmib_update_summaries($host_id);
	}

	// Only now is a Poll Now finished: the Dashboard waits for this, not for
	// the lock to be free, which a worker that died part way also leaves.
	hmib_poll_run_mark($host_id, $poll_token, 'done');
}

/**
 * Queries a device's Host Resources System group and MIB-II system
 * group via SNMP, maps the returned OIDs to their plugin_hmib_hrSystem
 * column names (parsing the date field specially), and updates the
 * device's row with the collected values. Called from checkHost() for
 * every device, on every run.
 *
 * @param array $host Reference, the Cacti host row to collect data for,
 *                    providing SNMP connection settings.
 *
 * @return bool False when the device returned nothing under the
 *              hrSystem base OID, so the caller can skip the remaining
 *              Host Resources collectors; true otherwise.
 *
 * @global array $hrSystem    Map of OID => plugin_hmib_hrSystem column
 *                            name, used to translate SNMP results into
 *                            database columns.
 * @global mixed $cnn_id      Reserved/declared for parity with other
 *                            collector functions in this file; not used
 *                            directly here.
 * @global int   $snmp_errors Reserved/declared for parity with other
 *                            collector functions in this file; not used
 *                            directly here.
 */
function collect_hrSystem(array &$host): bool {
	global $hrSystem, $cnn_id, $snmp_errors;

	if (cacti_sizeof($host)) {
		debug("Polling hrSystem from '" . $host['description'] . '[' . $host['hostname'] . "]'");
		$hostMib   = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.25.1', $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids']);

		$system_failed = hmib_snmp_request_failed($hostMib);
		$error         = $system_failed ? hmib_snmp_error_text($hostMib) : '';

		if ($system_failed) {
			$snmp_errors++;
		}

		// A failed walk can return false/null; keep the merge operands arrays.
		if (!is_array($hostMib)) {
			$hostMib = array();
		}

		// Core returns an empty array, and no error, for a walk that timed out, so
		// as in collectHostIndexedOid() only a GET tells a dead agent from an
		// empty answer.
		if (!$system_failed && !cacti_sizeof($hostMib)) {
			$uptime = cacti_snmp_get($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.1.3.0', $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
				read_config_option('snmp_retries'));

			if (hmib_snmp_request_failed($uptime)) {
				$snmp_errors++;
				$system_failed = true;
				$error         = hmib_snmp_error_text($uptime);
			}
		}

		// Without the hrSystem base every other Host Resources walk would only
		// time out or come back empty.
		if (!cacti_sizeof($hostMib)) {
			hmib_record_collector_status((int) $host['id'], 'hrSystem', $system_failed ? 'failed' : 'empty', 0, $error, $host['hmib_attempt_start'] ?? null);

			return false;
		}

		$systemMib = cacti_snmp_walk($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.1', $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'), $host['max_oids']);

		$mib2_error = hmib_snmp_request_failed($systemMib) ? hmib_snmp_error_text($systemMib) : '';

		if ($mib2_error !== '') {
			$snmp_errors++;
		}

		if (!is_array($systemMib)) {
			$systemMib = array();
		}

		// An agent can answer the MIB-II system walk with nothing and no
		// error; its fields then keep their old values, so that is no success.
		if ($mib2_error === '' && !cacti_sizeof($systemMib)) {
			$mib2_error = 'MIB-II system group returned no rows';
		}

		$hostMib = array_merge($hostMib, $systemMib);

		// Only a collection where both walks answered in full counts as a
		// success; a partial one keeps the last success time where it was.
		// The other collectors still run, as the Host Resources MIB answered.
		$error = $error !== '' ? $error : $mib2_error;

		hmib_record_collector_status((int) $host['id'], 'hrSystem', $error !== '' ? 'failed' : 'ok', cacti_sizeof($hostMib), $error, $host['hmib_attempt_start'] ?? null);

		// Raw responses distinguish an absent object from an ambiguous empty failure.
		$memory = cacti_snmp_get_raw($host['hostname'], $host['snmp_community'], $hrSystem['hrMemorySize'], $host['snmp_version'],
			$host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
			read_config_option('snmp_retries'));

		if (stripos((string) $memory, 'No Such Object') !== false || stripos((string) $memory, 'No Such Instance') !== false) {
			$hostMib[] = ['oid' => $hrSystem['hrMemorySize'], 'value' => 0];
		} elseif (preg_match('/^(?:INTEGER:\s*)?(\d+)(?:\s*KBytes)?$/i', trim((string) $memory), $match) && $match[1] > 0) {
			// With HOST-RESOURCES-MIB loaded, the raw answer keeps the unit: INTEGER: 8160760 KBytes.
			$hostMib[] = ['oid' => $hrSystem['hrMemorySize'], 'value' => $match[1]];
		}

		$set_string = '';
		$set_params = [];
		$found      = [];

		// Locate the values names
		if (cacti_sizeof($hostMib)) {
			foreach ($hostMib as $mib) {
				// do some cleanup
				if (substr($mib['oid'], 0, 1) != '.') {
					$mib['oid'] = '.' . trim($mib['oid']);
				}

				if (substr($mib['value'], 0, 4) == 'OID:') {
					$mib['value'] = str_replace('OID:', '', $mib['value']);
				}

				$key = array_search($mib['oid'], $hrSystem, true);

				if ($key == 'date') {
					$mib['value'] = hmib_snmp_date($mib['value']);
				} elseif ($key == 'uptime' || $key == 'sysUptime') {
					$mib['value'] = hmib_snmp_ticks($mib['value']) ?? 0;
				}

				// $key comes from the fixed $hrSystem column map, never from the device.
				// A time is stored by its Unix time, as the session's time zone is Cacti's, not PHP's.
				if (!empty($key)) {
					$found[]     = $key;
					$set_string .= (strlen($set_string) ? ', ' : '') . $key . ($key == 'date' ? ' = FROM_UNIXTIME(?)' : ' = ?');
					$set_params[] = is_string($mib['value']) ? trim($mib['value']) : $mib['value'];
				}
			}
		}

		// A full answer without hrSystemUptime: the agent no longer reports it, so
		// the Fleet card takes the agent's uptime instead of a frozen one.
		if ($error === '' && isset($hrSystem['uptime']) && !in_array('uptime', $found, true)) {
			$set_string  .= (strlen($set_string) ? ', ' : '') . 'uptime = ?';
			$set_params[] = 0;
		}

		// Update the values
		if (strlen($set_string)) {
			$set_params[] = $host['id'];

			hmib_db_execute_utc("UPDATE plugin_hmib_hrSystem SET $set_string WHERE host_id = ?", $set_params);
		}
	}

	return true;
}

/**
 * Reads an SNMP DateAndTime (hrSystemDate, hrSWInstalledDate) as Cacti answers
 * it: hex octets from a walk, the raw octets, or the text form
 * 'Y-M-D,h:m:s.d[,+h:m]'. A time without a zone is the poller's local time.
 *
 * @param string $value The value the agent answered.
 *
 * @return int|null The Unix time, or null when the value names no valid time a
 *                  TIMESTAMP column can hold.
 */
function hmib_snmp_date(string $value): ?int {
	$text = trim($value, " \t\r\n\"");

	if (preg_match('/^[0-9a-f]{2}([ :][0-9a-f]{2}){7}(([ :][0-9a-f]{2}){3})?$/i', $text)) {
		$value = hex2bin(str_replace([' ', ':'], '', $text));
	}

	if (preg_match('/^(\d+)-(\d+)-(\d+),(\d+):(\d+):(\d+)(?:\.\d+)?(?:,([+-])(\d+):(\d+))?$/', $text, $match)) {
		$parts = array_map('intval', array_slice($match, 1, 6));
		$zone  = isset($match[7]) ? [$match[7], (int) $match[8], (int) $match[9]] : null;
	} elseif ((strlen($value) == 8 || strlen($value) == 11) && ord($value[0]) < 32) {
		// The raw octets are not trimmed: a deci-second or zone byte can be a tab or newline.
		$parts = array_values(unpack('n1y/C1m/C1d/C1h/C1i/C1s', $value));
		$zone  = strlen($value) == 11 ? [$value[8], ord($value[9]), ord($value[10])] : null;
	} else {
		return null;
	}

	[$year, $month, $day, $hour, $minute, $second] = $parts;

	// mktime() reads years 0 to 100 as 1970 to 2069, and no earlier year fits a TIMESTAMP.
	if ($year < 1970 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 60
		|| ($zone !== null && (!in_array($zone[0], ['+', '-'], true) || $zone[1] > 14 || $zone[2] > 59))) {
		return null;
	}

	if ($zone === null) {
		$time = mktime($hour, $minute, $second, $month, $day, $year);
	} else {
		$time = gmmktime($hour, $minute, $second, $month, $day, $year) - ($zone[0] == '-' ? -1 : 1) * ($zone[1] * 3600 + $zone[2] * 60);
	}

	return $time >= 1 && $time <= 2147483647 ? $time : null;
}

/**
 * Reads SNMP TimeTicks (hundredths of a second) as Cacti answers them: a number
 * from a GET, 'D:H:MM:SS.cc' from a walk, or Net-SNMP's
 * 'Timeticks: (N) D days, H:MM:SS.cc' and 'D days, H:MM:SS.cc'.
 *
 * @param string $value The value the agent answered.
 *
 * @return int|null The ticks, or null when the value is no TimeTicks.
 */
function hmib_snmp_ticks(string $value): ?int {
	$value = trim($value);

	if (preg_match('/^Timeticks: \((\d+)\)/', $value, $match)) {
		$ticks = (float) $match[1];
	} elseif (ctype_digit($value)) {
		$ticks = (float) $value;
	} elseif (preg_match('/^(?:(\d+)(?::| days?, ))?(\d+):(\d+):(\d+)(?:\.(\d+))?$/', $value, $match)) {
		$hundredths = (int) substr(str_pad($match[5] ?? '', 2, '0'), 0, 2);
		$ticks      = ((((float) $match[1] * 24 + (int) $match[2]) * 60 + (int) $match[3]) * 60 + (int) $match[4]) * 100 + $hundredths;
	} else {
		return null;
	}

	return $ticks <= 4294967295 ? (int) $ticks : null;
}

/**
 * Splits a table entry's full OID into its base table OID and trailing
 * index portion, at the last '.' separator. Called from
 * collectHostIndexedOid() while processing walked table rows.
 *
 * @param string $oid The full OID (base + index) to split.
 *
 * @return array A two-element [base, index] array, or an empty array if
 *               $oid has no '.' separator.
 */
function hmib_splitBaseIndex(string $oid): array {
	$splitIndex = [];
	$oid        = strrev($oid);
	$pos        = strpos($oid, '.');

	if ($pos !== false) {
		$index = strrev(substr($oid, 0, $pos));
		$base  = strrev(substr($oid, $pos + 1));

		return [$base, $index];
	} else {
		return $splitIndex;
	}
}

/**
 * Generic Host Resources indexed-table collector: walks every OID column
 * defined in a table's SNMP tree map for a device, reassembles the
 * per-index rows, maps known type OIDs (via plugin_hmib_types) to their
 * descriptions, and bulk-upserts the resulting rows into the target
 * table, marking rows no longer present as absent rather than deleting
 * them outright. Called from collect_hrSWRun()/collect_hrSWRunPerf()/
 * collect_hrSWInstalled()/collect_hrStorage()/collect_hrProcessor()/
 * collect_hrDevices() for each Host Resources table type.
 *
 * @param array  $host  Reference, the Cacti host row to collect data
 *                      for, providing SNMP connection settings.
 * @param array  $tree  Map of column name => OID defining the table's
 *                      SNMP structure to walk.
 * @param string $table The plugin_hmib_* database table to upsert the
 *                      collected rows into.
 * @param string $name  A display name for this table, used in debug/log
 *                      messages.
 * @param bool   $record Whether to record the outcome for collection health;
 *                       false for a table walked as part of another collector.
 *
 * @return string The outcome recorded for collection health: 'ok', 'empty'
 *                or 'failed'.
 *
 * @global mixed $cnn_id Reserved/declared for parity with other
 *                       collector functions in this file; not used
 *                       directly here.
 */
function collectHostIndexedOid(array &$host, array $tree, string $table, string $name, bool $record = true): string {
	global $cnn_id, $snmp_errors;
	static $types;

	debug("Beginning Processing for '" . $host['description'] . '[' . $host['hostname'] . "]', Table '$name'");

	if (!cacti_sizeof($types)) {
		$types = array_rekey(db_fetch_assoc('SELECT id, oid, description FROM plugin_hmib_types'), 'oid', ['id', 'description']);
	}

	$cols = db_get_table_column_types($table);

	if (cacti_sizeof($host)) {
		debug("Polling $name from '" . $host['description'] . '[' . $host['hostname'] . "]'");
		$hostMib       = [];
		$walk_failed   = false;
		$walk_error    = '';
		$empty_columns = [];

		// Columns every agent has, without which rows would be stored wrong.
		$required = [
			'hrFS'          => ['mountPoint', 'access'],
			'hrStorage'     => ['type', 'description', 'allocationUnits', 'size', 'used'],
			'hrSWInstalled' => ['name'],
			'hrSWRun'       => ['name'],
			'hrSWRunPerf'   => ['perfMemory', 'perfCPU'],
		];
		$no_data  = fn (array $columns): string => __('No data for column %s', implode(', ', $columns), 'hmib');

		foreach ($tree as $mname => $oid) {
			// baseOID is a container node, not a pollable branch.
			if ($mname == 'baseOID' && $name != 'hrProcessor') {
				continue;
			}

			$walk = cacti_snmp_walk($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
				read_config_option('snmp_retries'), $host['max_oids']);

			if (hmib_snmp_request_failed($walk)) {
				$snmp_errors++;
				$walk_failed = true;
				$walk_error  = $walk_error !== '' ? $walk_error : hmib_snmp_error_text($walk);
			}

			// A failed walk can return false/null; keep the merge operand an array.
			if (!is_array($walk)) {
				$walk = array();
			}

			if (!cacti_sizeof($walk) && in_array($mname, $required[$name] ?? [], true)) {
				$empty_columns[] = $mname;
			}

			$hostMib = array_merge($hostMib, $walk);
		}

		// Core returns an empty array for a walk that timed out as well as for an
		// empty table, so an empty answer only counts when the agent still
		// answers a GET, which core does report as failed when it times out.
		if (!$walk_failed && !cacti_sizeof($hostMib)) {
			$uptime = cacti_snmp_get($host['hostname'], $host['snmp_community'], '.1.3.6.1.2.1.1.3.0', $host['snmp_version'],
				$host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
				read_config_option('snmp_retries'));

			if (hmib_snmp_request_failed($uptime)) {
				$snmp_errors++;
				$walk_failed = true;
				$walk_error  = hmib_snmp_error_text($uptime);
			}
		}

		// An empty column amid returned rows would be stored as zeros or blanks:
		// storage and memory alarms would recover, and watched processes go missing, falsely.
		if (!$walk_failed && cacti_sizeof($empty_columns) && cacti_sizeof($hostMib)) {
			$walk_failed = true;
			$walk_error  = $no_data($empty_columns);
		}

		if ($walk_failed) {
			debug("No $name data from '" . $host['description'] . "', keeping the stored rows");

			if ($record) {
				hmib_record_collector_status((int) $host['id'], $name, 'failed', 0, $walk_error, $host['hmib_attempt_start'] ?? null);
			}

			return 'failed';
		}

		// mark for deletion
		db_execute_prepared("UPDATE $table SET present = 0 WHERE host_id = ?", [$host['id']]);

		$set_string = '';
		$values     = '';
		$sql_suffix = '';
		$sql_prefix = "INSERT INTO $table";

		// These come before the columns they compare are updated, as MySQL applies
		// the updates in order. A process id taken by another process starts its
		// running time again, and its CPU is measured anew, unless the performance
		// collection stored it first, unnamed. A mount seen writable that turns
		// read-only is dated; one read-only from the start, one without a path,
		// or another mount or export on the index, is not.
		$named      = "`name` <=> VALUES(`name`) OR `name` = ''";
		$first_seen = [
			'plugin_hmib_hrSWRun' => isset($tree['name']) ? 'first_seen=IF(`name` <=> VALUES(`name`), first_seen, NOW()), '
				. "cpu_percent=IF($named, cpu_percent, NULL), perf_time=IF($named, perf_time, NULL), " : '',
			'plugin_hmib_hrFS'    => 'ro_since=IF(VALUES(`access`) <> 2 OR VALUES(mountPoint) = \'\' OR NOT (mountPoint <=> VALUES(mountPoint) AND remoteMountPoint <=> VALUES(remoteMountPoint)), NULL, IF(`access` = 1, NOW(), ro_since)), ',
		][$table] ?? '';

		// Centiseconds of CPU per second are the percent of one core. Before perfCPU
		// is updated too, and signed, as an unsigned subtraction below 0 is an error.
		// Net-SNMP answers from a 30 second cache, so a Poll Now right after a
		// collection keeps the last measure, and the counter and time it was taken
		// at, rather than measuring 0 or from a counter newer than its time.
		$recent      = 'perf_time IS NOT NULL AND UNIX_TIMESTAMP() < perf_time + 30';
		$cpu_percent = $table == 'plugin_hmib_hrSWRun' && isset($tree['perfCPU']) ? "cpu_percent=IF($recent, cpu_percent, IF(perf_time IS NOT NULL AND VALUES(perfCPU) >= perfCPU, "
			. '(CAST(VALUES(perfCPU) AS SIGNED) - CAST(perfCPU AS SIGNED)) / (UNIX_TIMESTAMP() - CAST(perf_time AS SIGNED)), NULL)), ' : '';

		if (cacti_sizeof($tree)) {
			foreach ($tree as $bname => $oid) {
				if ($bname != 'baseOID' && $bname != 'index') {
					$values .= (strlen($values) ? '`, `' : '`') . $bname;
					$update  = '`' . $bname . '`=VALUES(`' . $bname . '`)';

					// perf_time after the counter, which reads it.
					if ($cpu_percent !== '' && $bname == 'perfCPU') {
						$update = "`perfCPU`=IF($recent, perfCPU, VALUES(perfCPU)), perf_time=IF($recent, perf_time, UNIX_TIMESTAMP())";
					}

					$sql_suffix .= (!strlen($sql_suffix) ? ' ON DUPLICATE KEY UPDATE ' . $first_seen . $cpu_percent . '`index`=VALUES(`index`), ' : ', ') . $update;
				}
			}
		}

		// A process the performance collection stores first is measured from now on.
		$perf_time = $cpu_percent !== '' ? ', UNIX_TIMESTAMP()' : '';

		$sql_prefix .= ' (`host_id`, `index`, ' . $values . '`' . ($perf_time !== '' ? ', `perf_time`' : '') . ') VALUES ';
		$sql_suffix .= ', present=1';

		// Locate the values names
		$prevIndex    = '';
		$new_array    = [];
		$wonky        = false;
		$hrProcValid  = false;
		$effective    = 0;
		$is_linux     = null;

		if (cacti_sizeof($hostMib)) {
			foreach ($hostMib as $mib) {
				// do some cleanup
				if (substr($mib['oid'], 0, 1) != '.') {
					$mib['oid'] = '.' . $mib['oid'];
				}

				if (substr($mib['value'], 0, 4) == 'OID:') {
					$mib['value'] = trim(str_replace('OID:', '', $mib['value']));
				}

				$splitIndex = hmib_splitBaseIndex($mib['oid']);

				if (cacti_sizeof($splitIndex)) {
					$index = $splitIndex[1];
					$oid   = $splitIndex[0];
					$key   = array_search($oid, $tree, true);

					// issue workaround for snmp issues
					if ($name == 'hrProcessor' && $mib['value'] == '.0.0') {
						if ($wonky) {
							$key          = 'load';
							$mib['value'] = $effective;
						} elseif (!$hrProcValid) {
							// asked once per device, not once per processor row
							if ($is_linux === null) {
								$is_linux = (bool) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_hmib_hrSystem WHERE sysDescr LIKE '%Linux%' AND host_id = ?", [$host['id']]);
							}

							if ($is_linux) {
								// look for the hrProcessorLoad value
								$temp_mib = $hostMib;

								foreach ($temp_mib as $kk => $vv) {
									if (substr_count($kk, '.1.3.6.1.2.1.25.3.3.1.2')) {
										$hrProcValid = true;
									}
								}

								if (!$hrProcValid) {
									$user = cacti_snmp_get($host['hostname'], $host['snmp_community'], '.1.3.6.1.4.1.2021.11.9.0', $host['snmp_version'],
										$host['snmp_username'], $host['snmp_password'],
										$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
										$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
										read_config_option('snmp_retries'));

									if (hmib_snmp_request_failed($user)) {
										$snmp_errors++;
									}

									$system = cacti_snmp_get($host['hostname'], $host['snmp_community'], '.1.3.6.1.4.1.2021.11.10.0', $host['snmp_version'],
										$host['snmp_username'], $host['snmp_password'],
										$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
										$host['snmp_context'], $host['snmp_port'], $host['snmp_timeout'],
										read_config_option('snmp_retries'));

									if (hmib_snmp_request_failed($system)) {
										$snmp_errors++;
									}

									if (is_numeric($user) && is_numeric($system) && cacti_sizeof($mib)) {
										$effective = (($user + $system) * 2) / (cacti_sizeof($mib));
									} else {
										$effective = 0;
									}

									$key          = 'load';
									$mib['value'] = $effective;
									$wonky        = true;
								}
							} else {
								$effective = 0;
							}
						}
					}

					if (!empty($key)) {
						if ($key == 'type') {
							$value = explode('(', $mib['value']);

							if (cacti_sizeof($value) > 1) {
								$value = trim($value[1], " \n\r)");

								if ($table != 'plugin_hmib_hrSWInstalled' && $table != 'plugin_hmib_hrSWRun') {
									$new_array[$index][$key] = (isset($types[$value]) ? $types[$value]['id'] : 0);
								} else {
									$new_array[$index][$key] = $value;
								}
							} else {
								if ($table != 'plugin_hmib_hrSWInstalled' && $table != 'plugin_hmib_hrSWRun') {
									$new_array[$index][$key] = (isset($types[$value[0]]) ? $types[$value[0]]['id'] : 0);
								} else {
									$new_array[$index][$key] = $value[0];
								}
							}
						} elseif ($key == 'date') {
							$new_array[$index][$key] = hmib_snmp_date($mib['value']);
						} elseif ($key == 'name' && $table == 'plugin_hmib_hrSWRun') {
							if (!empty($mib['value']) && $mib['value'] != 'NULL') {
								$parts                   = explode('/', $mib['value']);
								$new_array[$index][$key] = $parts[0];
							} else {
								$new_array[$index][$key] = '';
							}
						} elseif ($key == 'path' && $table == 'plugin_hmib_hrSWRun') {
							if (!empty($mib['value']) && $mib['value'] != 'NULL') {
								$new_array[$index][$key] = $mib['value'];
							} else {
								$new_array[$index][$key] = '';
							}
						} elseif ($key == 'parameters' && $table == 'plugin_hmib_hrSWRun') {
							if (!empty($mib['value']) && $mib['value'] != 'NULL') {
								$new_array[$index][$key] = $mib['value'];
							} else {
								$new_array[$index][$key] = '';
							}
						} elseif ($key != 'index') {
							if (isset($cols[$key]['type'])) {
								if (strstr($cols[$key]['type'], 'int') !== false ||
									strstr($cols[$key]['type'], 'float') !== false ||
									strstr($cols[$key]['type'], 'double') !== false ||
									strstr($cols[$key]['type'], 'decimal') !== false) {
									if (empty($mib['value'])) {
										$new_array[$index][$key] = 0;
									} else {
										$new_array[$index][$key] = $mib['value'];
									}
								} else {
									$new_array[$index][$key] = $mib['value'];
								}
							} else {
								$new_array[$index][$key] = $mib['value'];
							}
						}
					}

					if (!empty($key) && $key != 'index') {
						debug("Key:'" . $key . "', Orig:'" . $mib['oid'] . "', Val:'" . $new_array[$index][$key] . "', Index:'" . $index . "', Base:'" . $oid . "'");
					}
				} else {
					print "WARNING: Error parsing OID value\n";
				}
			}
		}

		// Mounts and packages seldom change during a walk, so a mount without its path
		// or access, or a package without its name, is a partial walk. It would date,
		// recover or close the mount, or record the package as removed, falsely. Processes
		// do come and go between the walks of their columns, so their rows are not checked.
		if ($name == 'hrFS' || $name == 'hrSWInstalled') {
			foreach ($new_array as $item) {
				$missing = array_diff($required[$name], array_keys($item));

				if (cacti_sizeof($missing)) {
					debug("Partial $name data from '" . $host['description'] . "', keeping the stored rows");

					if ($record) {
						hmib_record_collector_status((int) $host['id'], $name, 'failed', 0, $no_data($missing), $host['hmib_attempt_start'] ?? null);
					}

					return 'failed';
				}
			}
		}

		// dump the output to the database
		$sql_insert = '';
		$sql_params = [];

		if (cacti_sizeof($new_array)) {
			foreach ($new_array as $index => $item) {
				$sql_insert .= ($sql_insert != '' ? $perf_time . '), (' : '(') . '?, ?, ';

				$sql_params[] = $host['id'];
				$sql_params[] = $index;

				$i = 0;

				foreach ($tree as $key => $oid) {
					if ($key != 'baseOID' && $key != 'index') {
						// A Unix time, or null for a date the agent does not know.
						if ($key == 'date') {
							$sql_insert  .= ($i++ > 0 ? ', ' : '') . 'FROM_UNIXTIME(?)';
							$sql_params[] = $item[$key] ?? null;

							continue;
						}

						if (isset($item[$key]) && $item[$key] != '') {
							if (isset($cols[$key]['type'])) {
								if (strstr($cols[$key]['type'], 'int') !== false ||
									strstr($cols[$key]['type'], 'float') !== false ||
									strstr($cols[$key]['type'], 'double') !== false ||
									strstr($cols[$key]['type'], 'decimal') !== false) {
									if (is_numeric($item[$key])) {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = $item[$key];
									} else {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = 0;
									}
								} else {
									$sql_insert .= ($i > 0 ? ', ' : '') . '?';
									$sql_params[] = $item[$key];
								}

								$i++;
							}
						} else {
							if (isset($cols[$key])) {
								if (strstr($cols[$key]['type'], 'int') !== false ||
									strstr($cols[$key]['type'], 'float') !== false ||
									strstr($cols[$key]['type'], 'double') !== false ||
									strstr($cols[$key]['type'], 'decimal') !== false) {
									if (isset($item[$key]) && is_numeric($item[$key])) {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = $item[$key];
									} else {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = 0;
									}
								} else {
									if (isset($item[$key])) {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = $item[$key];
									} else {
										$sql_insert .= ($i > 0 ? ', ' : '') . '?';
										$sql_params[] = '';
									}
								}

								$i++;
							}
						}
					}
				}
			}

			$sql_insert .= $perf_time . ')';
		}

		// Core has logged the error. The rows stay marked, which only the DELETE below reads.
		if ($sql_insert != '' && !(isset($tree['date']) ? hmib_db_execute_utc($sql_prefix . $sql_insert . $sql_suffix, $sql_params) : db_execute_prepared($sql_prefix . $sql_insert . $sql_suffix, $sql_params))) {
			if ($record) {
				hmib_record_collector_status((int) $host['id'], $name, 'failed', 0, __('Database error, see the Cacti log', 'hmib'), $host['hmib_attempt_start'] ?? null);
			}

			return 'failed';
		}

		// remove old records
		db_execute_prepared("DELETE FROM $table WHERE present = 0 AND host_id = ?", [$host['id']]);

		$status = cacti_sizeof($new_array) ? 'ok' : 'empty';

		if ($record) {
			hmib_record_collector_status((int) $host['id'], $name, $status, cacti_sizeof($new_array), '', $host['hmib_attempt_start'] ?? null);
		}

		return $status;
	}

	return 'failed';
}

/**
 * Collects a device's running-process (hrSWRun) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return string The collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrSWRun The hrSWRun SNMP tree map (column => OID).
 */
function collect_hrSWRun(array &$host): string {
	global $hrSWRun;
	return collectHostIndexedOid($host, $hrSWRun, 'plugin_hmib_hrSWRun', 'hrSWRun');
}

/**
 * Collects a device's running-process performance data into the
 * plugin_hmib_hrSWRun table via collectHostIndexedOid(). Called from
 * checkHost() when this collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return string The collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrSWRunPerf The hrSWRunPerf SNMP tree map (column =>
 *                            OID).
 */
function collect_hrSWRunPerf(array &$host): string {
	global $hrSWRunPerf;
	return collectHostIndexedOid($host, $hrSWRunPerf, 'plugin_hmib_hrSWRun', 'hrSWRunPerf');
}

/**
 * Collects a device's installed-software (hrSWInstalled) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return string The collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrSWInstalled The hrSWInstalled SNMP tree map (column
 *                              => OID).
 */
function collect_hrSWInstalled(array &$host): string {
	global $hrSWInstalled;

	$before  = db_fetch_assoc_prepared('SELECT name FROM plugin_hmib_hrSWInstalled WHERE host_id = ?', [$host['id']]);
	$outcome = collectHostIndexedOid($host, $hrSWInstalled, 'plugin_hmib_hrSWInstalled', 'hrSWInstalled');

	// The first collection of a Device only sets what later ones compare with.
	if ($outcome === 'ok' && cacti_sizeof($before)) {
		hmib_record_software_events((int) $host['id'], array_column($before, 'name'));
	}

	return $outcome;
}

/**
 * Collects a device's storage (hrStorage) table, then its filesystems
 * (hrFSTable), via collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for; gets
 *                    hmib_fs_outcome, the filesystem outcome ('failed' when not walked).
 *
 * @return string The storage collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrStorage The hrStorage SNMP tree map (column => OID).
 * @global array $hrFS      The hrFSTable SNMP tree map (column => OID).
 */
function collect_hrStorage(array &$host): string {
	global $hrStorage, $hrFS;

	$outcome = collectHostIndexedOid($host, $hrStorage, 'plugin_hmib_hrStorage', 'hrStorage');

	// Part of the storage collection, so not a collector of its own in Collection
	// Health. Its outcome decides whether the read-only filesystem alarm is evaluated.
	$host['hmib_fs_outcome'] = 'failed';

	if ($outcome !== 'failed' && cacti_sizeof($hrFS)) {
		$host['hmib_fs_outcome'] = collectHostIndexedOid($host, $hrFS, 'plugin_hmib_hrFS', 'hrFS', false);
	}

	// Main keeps when a mount turned read-only from the mounts a cut-off run sends it.
	if ($host['hmib_fs_outcome'] !== 'failed' && !hmib_sync_note('mounts', (int) $host['id'])) {
		cacti_log('WARNING: Device[' . $host['id'] . '] filesystems not noted to send to the main server: ' . db_error(), false, 'HMIB');
	}

	return $outcome;
}

/**
 * Collects a device's processor (hrProcessor) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return string The collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrProcessor The hrProcessor SNMP tree map (column =>
 *                            OID).
 */
function collect_hrProcessor(array &$host): string {
	global $hrProcessor;
	return collectHostIndexedOid($host, $hrProcessor, 'plugin_hmib_hrProcessor', 'hrProcessor');
}

/**
 * Collects a device's devices (hrDevices) table via
 * collectHostIndexedOid(). Called from checkHost() when this
 * collector's interval is due.
 *
 * @param array $host Reference, the Cacti host row to collect data for.
 *
 * @return string The collection outcome, as collectHostIndexedOid().
 *
 * @global array $hrDevices The hrDevices SNMP tree map (column => OID).
 */
function collect_hrDevices(array &$host): string {
	global $hrDevices;
	return collectHostIndexedOid($host, $hrDevices, 'plugin_hmib_hrDevices', 'hrDevices');
}

/**
 * Prints this poller script's version and copyright banner, loading the
 * plugin's version info from setup.php if not already available. Called
 * from display_help() and when invoked with '--version'/'-v'.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate and include setup.php.
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_hmib_version')) {
		include_once($config['base_path'] . '/plugins/hmib/setup.php');
	}

	$info = plugin_hmib_version();
	print 'Host MIB Poller Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * Prints the version banner followed by this script's command-line
 * usage summary. Called when invoked with '--help'/'-h' or with
 * invalid/missing arguments.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print "\nThe main Host MIB poller process script for Cacti.\n\n";
	print "usage: \n";
	print "master process: poller_hmib.php [-M] [-f] [-fd] [-d]\n";
	print "child  process: poller_hmib.php --host-id=N [--seed=N] [-f] [--manual [--poll-token=T]] [--cut-off] [-d]\n";
	print "discovery     : poller_hmib.php --discover-host=N [--seed=N] [--cut-off] [-d]\n\n";
	print "--manual  also update the Device's CPU, memory and OS type figures, as Poll Now does\n";
	print "--poll-token  the Poll Now run to report the progress of (set by the Dashboard)\n";
	print "--cut-off  collect into this Data Collector's local database (set by its master process while the main one is out of reach)\n\n";
}
