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
 * Collection health: the outcome of the last run of every collector for every
 * Device, so the UI can tell "the Device has none" from "the agent did not
 * give us any".  The poller records one row per Device and collector in
 * plugin_hmib_collector_status; the Devices tab, the Device Dashboard and the
 * empty lists read it back.
 *
 * Status values:
 *   ok     the walk answered with rows
 *   empty  the agent answered, but the table came back with no rows; on a real
 *          host this is nearly always an SNMP view that hides the table
 *   failed the walk failed or timed out, or the database refused its rows; the
 *          rows of the last good walk are kept
 * A collector with no row has not run since the Device was added, or since the
 * main poller deleted its rows and its row here while the Device was down or
 * disabled (process_hosts() in poller_hmib.php), so that it runs again as soon
 * as the Device is back.
 */

/**
 * Creates the collector status table when it does not exist yet. Called on
 * install, on upgrade and at the start of every main poller run, so a source
 * update that keeps the version number still gets the table.
 *
 * @return void
 */
function hmib_collector_status_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_collector_status` (
		`host_id` int(10) unsigned NOT NULL,
		`collector` varchar(20) NOT NULL,
		`status` varchar(10) NOT NULL default '',
		`row_count` int(10) unsigned NOT NULL default '0',
		`message` varchar(255) NOT NULL default '',
		`last_attempt` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`last_success` timestamp NULL default NULL,
		PRIMARY KEY (`host_id`, `collector`),
		INDEX `status` (`status`))
		ENGINE=InnoDB
		COMMENT='Outcome of the last run of each Host MIB collector per Device';");
}

/**
 * The collectors in display order, with the Host MIB tab that shows their
 * data and the OID they walk.
 *
 * @return array<string, array{label: string, tab: string, oid: string}>
 */
function hmib_collectors(): array {
	return [
		'hrSystem'      => ['label' => __('System', 'hmib'),                         'tab' => 'devices',  'oid' => '.1.3.6.1.2.1.25.1'],
		'hrSWRun'       => ['label' => __('Running Processes', 'hmib'),              'tab' => 'running',  'oid' => '.1.3.6.1.2.1.25.4.2'],
		'hrSWRunPerf'   => ['label' => __('Process CPU and Memory', 'hmib'),         'tab' => 'running',  'oid' => '.1.3.6.1.2.1.25.5.1'],
		'hrStorage'     => ['label' => __('Storage', 'hmib'),                        'tab' => 'storage',  'oid' => '.1.3.6.1.2.1.25.2.3'],
		'hrDevices'     => ['label' => __('Hardware', 'hmib'),                       'tab' => 'hardware', 'oid' => '.1.3.6.1.2.1.25.3.2'],
		'hrProcessor'   => ['label' => __('Processors', 'hmib'),                     'tab' => 'hardware', 'oid' => '.1.3.6.1.2.1.25.3.3'],
		'hrSWInstalled' => ['label' => __('Installed Software', 'hmib'),             'tab' => 'software', 'oid' => '.1.3.6.1.2.1.25.6.3'],
	];
}

/**
 * Records the outcome of one collector run for a Device. The last success time
 * only moves on an 'ok' run, so a failing collector shows how stale its data is.
 * The last attempt is when the collection started, so a slow walk does not push
 * the next due time back; the last success is when it was recorded.
 *
 * @param int    $host_id   The Cacti host id.
 * @param string $collector A key of hmib_collectors().
 * @param string $status    'ok', 'empty' or 'failed'.
 * @param int    $row_count The number of rows the walk returned.
 * @param string $message   The reason of a failure, if any; shortened to fit.
 * @param int|null $attempted When the attempt started, or null for now.
 *
 * @return void
 */
function hmib_record_collector_status(int $host_id, string $collector, string $status, int $row_count = 0, string $message = '', ?int $attempted = null): void {
	db_execute_prepared('INSERT INTO plugin_hmib_collector_status
		(host_id, collector, status, row_count, message, last_attempt, last_success)
		VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(COALESCE(?, UNIX_TIMESTAMP())), IF(? = \'ok\', NOW(), NULL))
		ON DUPLICATE KEY UPDATE
			status = VALUES(status),
			row_count = VALUES(row_count),
			message = VALUES(message),
			last_attempt = VALUES(last_attempt),
			last_success = IF(VALUES(status) = \'ok\', NOW(), last_success)',
		[$host_id, $collector, $status, max(0, $row_count), substr(trim($message), 0, 255), $attempted, $status]);
}

/**
 * The collection frequency of one collector for a Device: the override of its
 * OS type when set, otherwise the global setting.
 *
 * @param string     $collector A key of hmib_collectors().
 * @param array|null $type_row  The Device's plugin_hmib_hrSystemTypes row, or null.
 *
 * @return int Seconds; 0 or less means the collector is disabled.
 */
function hmib_collector_frequency(string $collector, ?array $type_row): int {
	return (int) ($type_row[$collector . '_freq'] ?? read_config_option('hmib_' . $collector . '_freq'));
}

/**
 * Whether a collector should run now, judged from its last attempt, so a
 * failing table keeps its own pace.
 *
 * @param string|null $last_attempt When it last ran, or null when never.
 * @param int         $frequency    Seconds; 0 or less means disabled.
 * @param int         $now          The current Unix time.
 * @param bool        $force        Whether to run regardless, as with --force.
 *
 * @return bool
 */
function hmib_collector_due(?string $last_attempt, int $frequency, int $now, bool $force): bool {
	if ($force) {
		return true;
	}

	// 30 seconds of slack: a run starting slightly early must not skip a whole interval.
	return $frequency > 0 && ($last_attempt === null || $now - strtotime($last_attempt) >= $frequency - 30);
}

/**
 * When each collector of a Device last ran.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return array<string, string> collector => ISO 8601 time.
 */
function hmib_collector_last_attempts(int $host_id): array {
	$rows = db_fetch_assoc_prepared('SELECT collector, UNIX_TIMESTAMP(last_attempt) AS attempted
		FROM plugin_hmib_collector_status
		WHERE host_id = ?',
		[$host_id]);

	$attempts = [];

	foreach ((array) $rows as $row) {
		// With the offset, so the database and PHP time zones need not match.
		$attempts[$row['collector']] = date('c', (int) $row['attempted']);
	}

	return $attempts;
}

/**
 * Whether the status table exists yet. The poller creates it on its next run
 * after an update, and the pages must work before that.
 *
 * @return bool
 */
function hmib_collector_status_available(): bool {
	// Only a table that exists is remembered; a missing one is asked again.
	static $available = false;

	if (!$available) {
		$available = (bool) db_table_exists('plugin_hmib_collector_status');
	}

	return $available;
}

/**
 * The per-request cache of collector rows, host id => rows keyed by collector.
 * hmib_get_collector_status() fills it one Device at a time, and
 * hmib_get_collection_summaries() for a page of Devices at once.
 *
 * @return array<int, array<string, array<string, mixed>>>
 */
function &hmib_collector_status_cache(): array {
	static $cache = [];

	return $cache;
}

/**
 * The recorded collector rows of a Device, keyed by collector.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return array<string, array<string, mixed>>
 */
function hmib_get_collector_status(int $host_id): array {
	$cache = &hmib_collector_status_cache();

	if (!hmib_collector_status_available()) {
		return [];
	}

	if (!isset($cache[$host_id])) {
		$rows = db_fetch_assoc_prepared('SELECT collector, status, row_count, message, last_attempt, last_success
			FROM plugin_hmib_collector_status
			WHERE host_id = ?',
			[$host_id]);

		// A failed read is not cached as a Device without rows.
		if (!is_array($rows)) {
			return [];
		}

		$cache[$host_id] = [];

		foreach ($rows as $row) {
			$cache[$host_id][$row['collector']] = $row;
		}
	}

	return $cache[$host_id];
}

/**
 * The collection summaries of the given Devices, for list pages. Reads the
 * status rows of only those Devices, in one query, and keeps them for
 * hmib_get_collector_status(), so the tooltips of the page need no further
 * query. A Device without rows is remembered as having none.
 *
 * @param array<int|string> $host_ids The Cacti host ids shown on the page.
 *
 * @return array<int, string> host id => summary (see hmib_collection_summary()).
 */
function hmib_get_collection_summaries(array $host_ids): array {
	$host_ids = array_values(array_unique(array_filter(array_map('intval', $host_ids), function ($id) {
		return $id > 0;
	})));

	if (!cacti_sizeof($host_ids) || !hmib_collector_status_available()) {
		return [];
	}

	$rows = db_fetch_assoc_prepared('SELECT host_id, collector, status, row_count, message, last_attempt, last_success
		FROM plugin_hmib_collector_status
		WHERE host_id IN (' . implode(', ', array_fill(0, cacti_count($host_ids), '?')) . ')',
		$host_ids);

	$by_host = array_fill_keys($host_ids, []);

	foreach ((array) $rows as $row) {
		$by_host[(int) $row['host_id']][$row['collector']] = $row;
	}

	$cache     = &hmib_collector_status_cache();
	$summaries = [];

	foreach ($by_host as $host_id => $statuses) {
		$cache[$host_id] = $statuses;

		if (cacti_sizeof($statuses)) {
			$summaries[$host_id] = hmib_collection_summary($statuses);
		}
	}

	return $summaries;
}

/**
 * Whether a Device's hrSystem row means the agent gave no Host Resources data
 * at all, so the poller skipped every other collector. A system walk that
 * returned rows but failed part way, for example on the MIB-II system group,
 * does not: the other collectors still ran.
 *
 * @param array|null $row The hrSystem status row, or null when it has not run.
 *
 * @return bool
 */
function hmib_system_unavailable(?array $row): bool {
	return $row !== null && $row['status'] !== 'ok' && (int) ($row['row_count'] ?? 0) === 0;
}

/**
 * Reduces a Device's collector rows to one word:
 *   failing  the agent gives no Host Resources system data, so nothing else
 *            is collected
 *   partial  at least one collector failed or came back empty
 *   ok       every collector that has run returned data
 *   pending  nothing has been collected yet
 *
 * @param array<string, array<string, mixed>> $statuses Rows keyed by collector.
 *
 * @return string
 */
function hmib_collection_summary(array $statuses): string {
	if (!cacti_sizeof($statuses)) {
		return 'pending';
	}

	if (hmib_system_unavailable($statuses['hrSystem'] ?? null)) {
		return 'failing';
	}

	foreach ($statuses as $row) {
		if ($row['status'] === 'failed' || $row['status'] === 'empty') {
			return 'partial';
		}
	}

	return 'ok';
}

/**
 * The label and the shared pill class of a summary word.
 *
 * @param string $summary See hmib_collection_summary().
 *
 * @return array{label: string, class: string}
 */
function hmib_collection_summary_display(string $summary): array {
	switch ($summary) {
		case 'ok':
			return ['label' => __('OK', 'hmib'), 'class' => 'ccPill--up'];
		case 'partial':
			return ['label' => __('Incomplete', 'hmib'), 'class' => 'ccPill--warn'];
		case 'failing':
			return ['label' => __('Failing', 'hmib'), 'class' => 'ccPill--down'];
		default:
			return ['label' => __('Pending', 'hmib'), 'class' => 'ccPill--none'];
	}
}

/**
 * The plain-language explanation of one collector's state, or '' when it
 * returned data.
 *
 * @param string     $collector A key of hmib_collectors().
 * @param array|null $row       Its status row, or null when it has not run.
 *
 * @return string
 */
function hmib_collector_status_explanation(string $collector, ?array $row): string {
	$collectors = hmib_collectors();
	$oid        = $collectors[$collector]['oid'] ?? '';

	if ($row === null) {
		return __('Not collected yet. Each collector runs at its own frequency (Settings > Host MIB); use Poll Now on the Device Dashboard to collect everything now.', 'hmib');
	}

	switch ($row['status']) {
		case 'empty':
			if ($collector === 'hrSystem') {
				return __('The agent answers SNMP but returns nothing under %s, so the other collectors are skipped. It may not support the Host Resources MIB, or its SNMP view may hide it.', $oid, 'hmib');
			}

			return __('The agent answered but returned no rows for %s. Its SNMP view most likely does not include the Host Resources MIB; see examples/snmpd.conf.example.', $oid, 'hmib');
		case 'failed':
			$reason = $row['message'] !== '' ? $row['message'] : __('no answer', 'hmib');

			if ($collector === 'hrSystem' && hmib_system_unavailable($row)) {
				return __('The agent did not answer for %s (%s), so the other collectors are skipped. Check the Device\'s SNMP settings and that it is reachable.', $oid, $reason, 'hmib');
			}

			if ($collector === 'hrSystem') {
				return __('Part of the system information walk failed (%s), so some system fields may be out of date. The other collectors still ran.', $reason, 'hmib');
			}

			return __('The walk of %s failed (%s). The rows from the last successful collection are shown.', $oid, $reason, 'hmib');
	}

	return '';
}

/**
 * The text to show in a list that is filtered to one Device and has no rows:
 * why the collector feeding that list has nothing, or '' when it is fine and
 * the list is genuinely empty.
 *
 * @param int      $host_id    The Device the list is filtered to.
 * @param string[] $collectors The collectors that feed the list.
 *
 * @return string
 */
function hmib_collection_empty_reason(int $host_id, array $collectors): string {
	if ($host_id <= 0 || !hmib_collector_status_available()) {
		return '';
	}

	$statuses = hmib_get_collector_status($host_id);

	// When the system group gives nothing, nothing else runs, so explain that first.
	if (hmib_system_unavailable($statuses['hrSystem'] ?? null)) {
		return hmib_collector_status_explanation('hrSystem', $statuses['hrSystem']);
	}

	foreach ($collectors as $collector) {
		$row = $statuses[$collector] ?? null;

		if ($row === null || $row['status'] !== 'ok') {
			return hmib_collector_status_explanation($collector, $row);
		}
	}

	return '';
}

/*
 * Poll Now run tracking. Each Poll Now gets a random token, and its state is
 * kept in a settings row named after the Device and the token, as
 * '<state>:<unix time>':
 *   queued   the Dashboard started the worker, which has not taken the
 *            Device's collection lock yet
 *   running  the worker holds the lock and is collecting
 *   done     the worker finished collecting and updating the summaries
 *   schema   the memory summary migration is not ready; retry Poll Now
 *   busy     another collection of the Device held the lock, so the worker
 *            did nothing
 * The Dashboard's status check removes the row once it has reported the
 * outcome; the main poller run removes rows a closed Dashboard left behind.
 */

/** How long a Poll Now may stay queued before it is taken not to have started. */
const HMIB_POLL_START_TIMEOUT = 60;

/** How long a finished or abandoned Poll Now row is kept, in seconds. */
const HMIB_POLL_RUN_RETENTION = 86400;

/**
 * Whether a string is a Poll Now token: 16 hexadecimal digits.
 *
 * @param string $token The token.
 *
 * @return bool
 */
function hmib_poll_token_valid(string $token): bool {
	return strlen($token) === 16 && ctype_xdigit($token);
}

/**
 * The settings row name of a Poll Now run.
 *
 * @param int    $host_id The Device.
 * @param string $token   The run's token.
 *
 * @return string
 */
function hmib_poll_run_name(int $host_id, string $token): string {
	return 'hmib_poll_run_' . $host_id . '_' . $token;
}

/**
 * Registers a new Poll Now run of a Device as queued.
 *
 * @param int $host_id The Device.
 *
 * @return string The run's token, to pass to the worker and the status check.
 */
function hmib_poll_run_start(int $host_id): string {
	$token = bin2hex(random_bytes(8));

	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)',
		[hmib_poll_run_name($host_id, $token), 'queued:' . time()]);

	return $token;
}

/**
 * Moves a Poll Now run to a new state. Does nothing for a scheduled run, which
 * has no token, or for a run whose row is gone.
 *
 * @param int    $host_id The Device.
 * @param string $token   The run's token, or '' for a scheduled run.
 * @param string $state   'running', 'done', 'busy' or 'schema'.
 *
 * @return void
 */
function hmib_poll_run_mark(int $host_id, string $token, string $state): void {
	if (!hmib_poll_token_valid($token)) {
		return;
	}

	db_execute_prepared('UPDATE settings SET value = ? WHERE name = ?',
		[$state . ':' . time(), hmib_poll_run_name($host_id, $token)]);
}

/**
 * The state of a Poll Now run.
 *
 * @param int    $host_id The Device.
 * @param string $token   The run's token.
 *
 * @return array{state: string, time: int}|null Null when the run is unknown.
 */
function hmib_poll_run_state(int $host_id, string $token): ?array {
	$value = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?',
		[hmib_poll_run_name($host_id, $token)]);

	if (!is_string($value) || strpos($value, ':') === false) {
		return null;
	}

	[$state, $time] = explode(':', $value, 2);

	return ['state' => $state, 'time' => (int) $time];
}

/**
 * Forgets a Poll Now run once its outcome has been reported.
 *
 * @param int    $host_id The Device.
 * @param string $token   The run's token.
 *
 * @return void
 */
function hmib_poll_run_clear(int $host_id, string $token): void {
	db_execute_prepared('DELETE FROM settings WHERE name = ?', [hmib_poll_run_name($host_id, $token)]);
}

/**
 * Removes the Poll Now rows whose Dashboard was closed before it reported on
 * them. Called by the main poller run.
 *
 * @return void
 */
function hmib_poll_runs_prune(): void {
	db_execute_prepared("DELETE FROM settings
		WHERE name LIKE 'hmib\\_poll\\_run\\_%'
		AND CAST(SUBSTRING_INDEX(value, ':', -1) AS UNSIGNED) < ?",
		[time() - HMIB_POLL_RUN_RETENTION]);
}
