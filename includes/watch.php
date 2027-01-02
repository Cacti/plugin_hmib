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
 * Watch lists: processes that must be running, or whose memory is watched. A
 * rule applies to any Device, to one OS type or to one Device; after each good
 * running-process collection the matching processes are counted and the
 * 'process_missing' alarm of each rule is raised or recovered. After each good
 * performance collection their memory is measured, and each memory condition of
 * a rule raises or recovers its own alarm: growth over a period, sustained use
 * over a limit, and repeated use over a limit; rapid growth and use above a learned
 * baseline are in baseline.php.
 *
 * shortcut: a restart is seen by its process ids alone, as for process events: a
 * process that gets its old id back after a reboot goes unnoticed; compare its CPU
 * time too if that turns up.
 * shortcut: a remote that is cut off from the main server has none of this history,
 * so there a new memory alarm waits for the warm-up again; sync the three tables if
 * remotes stay cut off for long.
 */

require_once(__DIR__ . '/baseline.php');

const HMIB_WATCH_MATCH_TYPES = ['exact', 'wildcard'];

const HMIB_WATCH_SEVERITIES = ['critical', 'major', 'minor', 'warning'];

const HMIB_WATCH_MEASURES = ['largest', 'total'];

// Each memory condition with the rule columns that must all be set for it to apply.
const HMIB_WATCH_MEMORY_KINDS = [
	'memory_growth'    => ['growth_percent', 'growth_period'],
	'memory_sustained' => ['sustained_mb', 'sustained_time'],
	'memory_repeated'  => ['repeated_mb', 'repeated_count', 'repeated_window'],
	'memory_rapid'     => ['rapid_percent', 'rapid_time'],
	'memory_baseline'  => ['baseline_percent', 'baseline_time', 'baseline_learn'],
];

/**
 * Creates the watch rule table and the tables of its memory conditions when they
 * do not exist yet, and adds the columns an older watch rule table lacks.
 *
 * @return void
 */
function hmib_watch_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`name` varchar(64) NOT NULL default '',
		`match_type` varchar(10) NOT NULL default 'exact',
		`host_type_id` int(10) unsigned NOT NULL default '0',
		`host_id` int(10) unsigned NOT NULL default '0',
		`min_count` int(10) unsigned NOT NULL default '1',
		`severity` varchar(10) NOT NULL default 'major',
		`enabled` char(2) NOT NULL default 'on',
		`description` varchar(255) NOT NULL default '',
		PRIMARY KEY (`id`),
		INDEX `scope` (`host_id`, `host_type_id`))
		ENGINE=InnoDB
		COMMENT='Processes that must be running';");

	// The last column stands for all of them, so that a run asks once.
	if (!db_column_exists('plugin_hmib_watch', 'restart_severity')) {
		$columns = [
			'memory_measure'     => 'largest',
			'memory_warmup'      => 0,
			'growth_percent'     => 0,
			'growth_min_mb'      => 0,
			'growth_period'      => 0,
			'growth_severity'    => 'warning',
			'sustained_mb'       => 0,
			'sustained_time'     => 0,
			'sustained_severity' => 'major',
			'repeated_mb'        => 0,
			'repeated_count'     => 0,
			'repeated_window'    => 0,
			'repeated_severity'  => 'minor',
			'graph'              => '',
			'notify'             => 'on',
			'email'              => '',
			'rapid_percent'      => 0,
			'rapid_min_mb'       => 0,
			'rapid_time'         => 0,
			'rapid_severity'     => 'warning',
			'rapid_manual'       => 'on',
			'baseline_percent'   => 0,
			'baseline_min_mb'    => 0,
			'baseline_time'      => 0,
			'baseline_learn'     => 0,
			'baseline_severity'  => 'warning',
			'restart_uptime'     => 0,
			'restart_severity'   => 'warning',
		];

		foreach ($columns as $name => $default) {
			// core takes the unsigned key as set whatever its value
			$type = is_int($default) ? ['type' => 'int(10)', 'unsigned' => true] : ['type' => ['graph' => 'char(2)', 'notify' => 'char(2)', 'rapid_manual' => 'char(2)', 'email' => 'varchar(255)'][$name] ?? 'varchar(10)'];

			api_plugin_db_add_column('hmib', 'plugin_hmib_watch', $type + ['name' => $name, 'NULL' => false, 'default' => (string) $default]);
		}
	}

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch_memory` (
		`rule_id` int(10) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`pids` mediumtext NOT NULL,
		`since` int(10) unsigned NOT NULL default '0',
		`restarted` tinyint(3) unsigned NOT NULL default '0',
		`last_seen` int(10) unsigned NOT NULL default '0',
		`over_since` int(10) unsigned NOT NULL default '0',
		PRIMARY KEY (`rule_id`, `host_id`),
		INDEX `host_id` (`host_id`))
		ENGINE=InnoDB
		COMMENT='The processes a memory rule measures, since when, and since when over its limit';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch_history` (
		`rule_id` int(10) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`start` int(10) unsigned NOT NULL,
		`total` bigint(20) unsigned NOT NULL default '0',
		`readings` int(10) unsigned NOT NULL default '0',
		PRIMARY KEY (`rule_id`, `host_id`, `start`),
		INDEX `host_id` (`host_id`))
		ENGINE=InnoDB
		COMMENT='Memory (KB) of watched processes, added up per time slice, for growth';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch_breaches` (
		`rule_id` int(10) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`time` int(10) unsigned NOT NULL,
		PRIMARY KEY (`rule_id`, `host_id`, `time`),
		INDEX `host_id` (`host_id`))
		ENGINE=InnoDB
		COMMENT='When a watched process was over the repeated memory limit of a rule';");

	hmib_baseline_setup();
}

/**
 * Whether a process name matches a rule. Case-sensitive; in a wildcard rule
 * '*' is any run of characters and '?' any one byte. Pure.
 *
 * @param string $process The running process name.
 * @param array  $rule    The rule: name and match_type.
 *
 * @return bool
 */
function hmib_watch_matches(string $process, array $rule): bool {
	if ($rule['match_type'] !== 'wildcard') {
		return $process === $rule['name'];
	}

	$pattern = str_replace(['\*', '\?'], ['.*', '.'], preg_quote($rule['name'], '/'));

	return preg_match('/\A' . $pattern . '\z/', $process) === 1;
}

/**
 * The enabled rules that apply to a Device.
 *
 * @param int $host_id   The Cacti host id.
 * @param int $host_type The Device's OS type id, 0 when unknown.
 *
 * @return array|false False when the rules cannot be read.
 */
function hmib_watch_rules_for_host(int $host_id, int $host_type): array|false {
	return db_fetch_assoc_prepared("SELECT *
		FROM plugin_hmib_watch
		WHERE enabled = 'on'
		AND host_id IN (0, ?)
		AND host_type_id IN (0, ?)
		ORDER BY id",
		[$host_id, $host_type]);
}

/**
 * Counts the processes each rule of a Device asks for and raises or recovers
 * its alarm. A walk that failed or was empty says nothing about the processes,
 * so it is never evaluated.
 *
 * Must not be called inside a transaction.
 *
 * @param array  $host          The host row.
 * @param string $swrun_outcome What collect_hrSWRun() returned.
 *
 * @return void
 */
function hmib_watch_evaluate(array $host, string $swrun_outcome): void {
	if ($swrun_outcome !== 'ok') {
		return;
	}

	$host_id = (int) $host['id'];

	// Every read comes before the first write: core returns false for a failed
	// query, and a failure must neither raise nor recover anything. A row, not a
	// cell, so that a failure differs from no row.
	$system    = db_fetch_row_prepared('SELECT host_type FROM plugin_hmib_hrSystem WHERE host_id = ?', [$host_id]);
	$host_type = (int) ($system['host_type'] ?? 0);

	// A rule moved to another scope, or a Device to another OS type, would leave
	// an alarm nothing evaluates again.
	$orphans = is_array($system) ? db_fetch_assoc_prepared("SELECT a.kind, a.subject
		FROM plugin_hmib_alarms AS a
		LEFT JOIN plugin_hmib_watch AS w
		ON w.id = a.subject AND w.enabled = 'on' AND w.host_id IN (0, ?) AND w.host_type_id IN (0, ?)
		WHERE a.host_id = ?
		AND a.kind IN ('process_missing', 'process_restart')
		AND a.status = 'raised'
		AND (w.id IS NULL OR (a.kind = 'process_restart' AND w.restart_uptime = 0))",
		[$host_id, $host_type, $host_id]) : false;

	$rules     = is_array($orphans) ? hmib_watch_rules_for_host($host_id, $host_type) : false;
	$processes = [];
	$live      = [];

	if (is_array($rules) && cacti_sizeof($rules)) {
		$processes = db_fetch_assoc_prepared('SELECT name FROM plugin_hmib_hrSWRun WHERE host_id = ?', [$host_id]);

		// raised or counting towards a raise: a rule that is met needs a write only then
		$live = db_fetch_assoc_prepared("SELECT subject
			FROM plugin_hmib_alarms
			WHERE host_id = ?
			AND kind = 'process_missing'
			AND (status = 'raised' OR streak > 0)",
			[$host_id]);
	}

	if (!is_array($rules) || !is_array($processes) || !is_array($live)) {
		cacti_log('WARNING: Watch lists of Device[' . $host_id . '] not evaluated: a database read failed', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	foreach ($orphans as $orphan) {
		hmib_alarms_close([$orphan['kind']], __('rule no longer applies', 'hmib'), $host_id, $orphan['subject']);
	}

	// An 'ok' walk has rows, so none here says nothing about missing processes.
	if (!cacti_sizeof($processes)) {
		return;
	}

	$live = array_flip(array_column($live, 'subject'));

	foreach ($rules as $rule) {
		$count = 0;

		foreach ($processes as $process) {
			$count += hmib_watch_matches((string) $process['name'], $rule) ? 1 : 0;
		}

		$min = (int) $rule['min_count'];

		// Met and no row to change: no transaction needed.
		if ($count >= $min && !isset($live[$rule['id']])) {
			continue;
		}

		$detail = [
			'summary'   => __('%s: %d of %d required "%s" processes running', $host['description'], $count, $min, $rule['name'], 'hmib'),
			'details'   => $rule['description'],
			'metric'    => 'process_count',
			'value'     => $count,
			'threshold' => $min,
			'rule_name' => $rule['name'],
		];

		hmib_alarm_apply($host, 'process_missing', (string) $rule['id'], $count < $min ? $rule['severity'] : null, $detail, 2);
	}

	hmib_watch_restart_evaluate($host, $rules);
}

/**
 * Whether a process of a rule restarted, or started, less than the rule's
 * restart_uptime ago. Processes that already ran when hmib first collected the
 * Device have an unknown start, and count as up long enough.
 *
 * A reboot starts everything again, so a start within restart_uptime after one
 * is not judged. Of several processes the newest start counts. Pure.
 *
 * @param array $states   Rows of plugin_hmib_hrSWRun_state: name, up, since and is_new.
 * @param array $rule     The rule: name, match_type and restart_uptime.
 * @param int   $rebooted When the Device last rebooted; 0 when it is not known to have.
 * @param int   $now      The time of this collection.
 *
 * @return array{low: bool, name: string, uptime: int}|null
 *         Null when nothing can be said: no match runs, or only the reboot explains it.
 */
function hmib_watch_restart_judge(array $states, array $rule, int $rebooted, int $now): ?array {
	$limit  = (int) $rule['restart_uptime'];
	$held   = false;
	$low    = null;
	$result = null;

	foreach ($states as $state) {
		if (!hmib_watch_matches((string) $state['name'], $rule)) {
			continue;
		}

		// 0 is a process first seen by a version that did not note when.
		$since   = (int) $state['since'] ?: $now;
		$uptime  = max(0, $now - $since);
		$verdict = ['low' => $state['is_new'] && $uptime < $limit, 'name' => (string) $state['name'], 'uptime' => $uptime];

		if ($verdict['low'] && $since >= $rebooted + $limit) {
			$low = $low === null || $uptime < $low['uptime'] ? $verdict : $low;
		}

		$held   = $held || $verdict['low'];
		$result = $verdict;
	}

	return $low ?? ($held ? null : $result);
}

/**
 * Raises or recovers the restart alarm of each rule that has one, from the
 * process state that hmib_track_process_events() has just stored.
 *
 * An open alarm stays until restart_uptime after the newest start it saw, also
 * when that process is gone: another match that is up says nothing about it. Not
 * longer, as a wildcard can match processes that never come back.
 *
 * Must not be called inside a transaction.
 *
 * @param array    $host  The host row.
 * @param array    $rules The rules that apply to the Device.
 * @param int|null $now   The time of the collection; now when omitted.
 *
 * @return void
 */
function hmib_watch_restart_evaluate(array $host, array $rules, ?int $now = null): void {
	$rules = array_filter($rules, fn (array $rule): bool => (int) ($rule['restart_uptime'] ?? 0) > 0);

	if (!cacti_sizeof($rules)) {
		return;
	}

	$now     = $now ?? time();
	$host_id = (int) $host['id'];

	// As in hmib_watch_evaluate(), every read comes before the first write.
	$states = db_fetch_assoc_prepared('SELECT name, up, since, is_new FROM plugin_hmib_hrSWRun_state WHERE host_id = ?', [$host_id]);
	$reboot = db_fetch_row_prepared("SELECT UNIX_TIMESTAMP(MAX(time)) AS time FROM plugin_hmib_hrSWRun_events WHERE host_id = ? AND event = 'reboot'", [$host_id]);
	$live   = db_fetch_assoc_prepared("SELECT subject, last_start FROM plugin_hmib_alarms WHERE host_id = ? AND kind = 'process_restart' AND status = 'raised'", [$host_id]);

	if (!is_array($states) || !is_array($reboot) || !is_array($live)) {
		cacti_log('WARNING: Restart alarms of Device[' . $host_id . '] not evaluated: a database read failed', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	$live = array_column($live, 'last_start', 'subject');

	foreach ($rules as $rule) {
		$verdict = hmib_watch_restart_judge($states, $rule, (int) ($reboot['time'] ?? 0), $now);

		// Up long enough and no open alarm, or one that has to wait: no transaction needed.
		if ($verdict === null || (!$verdict['low'] && (!isset($live[$rule['id']]) || $live[$rule['id']] + $rule['restart_uptime'] > $now))) {
			continue;
		}

		$limit = hmib_process_event_duration((int) $rule['restart_uptime']);

		if ($verdict['low']) {
			// Compared as binary too, as the table's collation ignores case.
			$ended = db_fetch_row_prepared("SELECT up_seconds
				FROM plugin_hmib_hrSWRun_events
				WHERE host_id = ? AND name = ? AND BINARY name = ? AND event IN ('stop', 'restart')
				ORDER BY time DESC, id DESC
				LIMIT 1",
				[$host_id, $verdict['name'], $verdict['name']]);

			$summary = isset($ended['up_seconds'])
				? __('%s: "%s" restarted after running for %s', $host['description'], $verdict['name'], hmib_process_event_duration((int) $ended['up_seconds']), 'hmib')
				: __('%s: "%s" started less than %s ago', $host['description'], $verdict['name'], $limit, 'hmib');
		} else {
			$summary = __('%s: "%s" has been running for at least %s', $host['description'], $rule['name'], $limit, 'hmib');
		}

		hmib_alarm_apply($host, 'process_restart', (string) $rule['id'], $verdict['low'] ? $rule['restart_severity'] : null, [
			'summary'   => $summary,
			'details'   => $rule['description'],
			'metric'    => 'process_uptime',
			'value'     => $verdict['uptime'],
			'threshold' => (int) $rule['restart_uptime'],
			'rule_name' => $rule['name'],
		] + ($verdict['low'] ? ['last_start' => $now - $verdict['uptime']] : []));
	}
}

/**
 * Where the alarms of a watch rule are sent now, for its form.
 *
 * @param string $email The addresses used without Alarm Manager; empty for none.
 *
 * @return string HTML.
 */
function hmib_watch_notify_text(string $email): string {
	global $config;

	if (api_plugin_is_enabled('alarmmanager')) {
		$text = __esc('Alerts are sent to Alarm Manager. Its alarm rules choose who is notified.', 'hmib');

		if (api_user_realm_auth('alarmmanager_admin.php')) {
			$text .= ' <a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/alarmmanager/alarmmanager_admin.php?section=rules') . '">' . __esc('Open Alarm Rules', 'hmib') . '</a>';
		}

		return $text;
	}

	if ($email !== '') {
		return html_escape(__('Alerts are emailed to %s, as Alarm Manager is not enabled.', str_replace(',', ', ', $email), 'hmib'));
	}

	return '<span class="deviceDown">' . __esc('Alerts are not sent anywhere. Enable the Alarm Manager plugin, or enter email addresses below or in the Host MIB settings.', 'hmib') . '</span>';
}

/**
 * The seconds in a duration such as 30m, 24h or 14d. Pure.
 *
 * @param string $text A whole number followed by m, h or d; empty for none.
 *
 * @return int|null Null when it is no duration.
 */
function hmib_duration_seconds(string $text): ?int {
	$text = trim($text);

	if ($text === '') {
		return 0;
	}

	if (!preg_match('/\A(\d{1,6})\s*([mhd])\z/i', $text, $matches)) {
		return null;
	}

	return (int) $matches[1] * ['m' => 60, 'h' => 3600, 'd' => 86400][strtolower($matches[2])];
}

/**
 * A duration as hmib_duration_seconds() reads it, in its largest whole unit. Pure.
 *
 * @param int $seconds The duration, a whole number of minutes.
 *
 * @return string Empty for 0.
 */
function hmib_duration_text(int $seconds): string {
	foreach (['d' => 86400, 'h' => 3600] as $unit => $size) {
		if ($seconds > 0 && $seconds % $size === 0) {
			return intdiv($seconds, $size) . $unit;
		}
	}

	return $seconds > 0 ? intdiv($seconds, 60) . 'm' : '';
}

/**
 * The memory conditions a rule sets. Pure.
 *
 * @param array $rule The rule.
 *
 * @return string[] Keys of HMIB_WATCH_MEMORY_KINDS.
 */
function hmib_watch_memory_kinds(array $rule): array {
	return array_keys(array_filter(HMIB_WATCH_MEMORY_KINDS, function (array $columns) use ($rule): bool {
		foreach ($columns as $column) {
			if ((int) ($rule[$column] ?? 0) <= 0) {
				return false;
			}
		}

		return true;
	}));
}

/**
 * The matching processes and their memory: that of the largest one, or of all of
 * them together. Pure.
 *
 * @param array $processes Rows with index, name and perfMemory (KB).
 * @param array $rule      The rule: name, match_type and memory_measure.
 *
 * @return array{pids: int[], kb: int, name: string} The name is that of the largest process.
 */
function hmib_watch_memory_reading(array $processes, array $rule): array {
	$pids    = [];
	$total   = 0;
	$largest = -1;
	$name    = '';

	foreach ($processes as $process) {
		if (!hmib_watch_matches((string) $process['name'], $rule)) {
			continue;
		}

		$kb     = (int) $process['perfMemory'];
		$pids[] = (int) $process['index'];
		$total += $kb;

		if ($kb > $largest) {
			$largest = $kb;
			$name    = (string) $process['name'];
		}
	}

	return ['pids' => $pids, 'kb' => $rule['memory_measure'] === 'total' ? $total : max(0, $largest), 'name' => $name];
}

/**
 * Follows the processes of a rule from one collection to the next. They count as
 * restarted when none of them survived; replacing some workers of a pool is no
 * restart. Pure.
 *
 * @param array|null $state The pids, since and restarted stored before; null when never seen.
 * @param int[]      $pids  The process ids running now, at least one.
 * @param int        $now   The time of this collection.
 *
 * @return array{pids: int[], since: int, restarted: int}
 */
function hmib_watch_memory_track(?array $state, array $pids, int $now): array {
	if ($state !== null && cacti_sizeof(array_intersect($state['pids'], $pids))) {
		return ['pids' => $pids, 'since' => $state['since'], 'restarted' => $state['restarted']];
	}

	return ['pids' => $pids, 'since' => $now, 'restarted' => $state === null ? 0 : 1];
}

/**
 * The growth between the averages at the start and at the end of a period. Pure.
 *
 * @param array $window  first (start of the oldest slice), and the total (KB) and
 *                       number of the readings at each end: from_total,
 *                       from_readings, to_total, to_readings.
 * @param int   $period  The period in seconds.
 * @param int   $average The seconds averaged at each end.
 * @param int   $now     The end of the period.
 *
 * @return array{from: float, to: float, percent: float, per_day: float}|null
 *         KB; null when the readings do not cover the period.
 */
function hmib_watch_memory_growth(array $window, int $period, int $average, int $now): ?array {
	if ($window['first'] === null || (int) $window['first'] > $now - $period
		|| (int) $window['from_total'] <= 0 || (int) $window['to_readings'] <= 0) {
		return null;
	}

	$from = (float) ($window['from_total'] / $window['from_readings']);
	$to   = (float) ($window['to_total'] / $window['to_readings']);

	return ['from' => $from, 'to' => $to, 'percent' => ($to - $from) / $from * 100, 'per_day' => ($to - $from) / ($period - $average) * 86400];
}

/**
 * The seconds averaged at each end of a growth period: the setting, or half the
 * period when that is less.
 *
 * @param int $period The period in seconds.
 *
 * @return int
 */
function hmib_watch_memory_average(int $period): int {
	return min(hmib_duration_seconds((string) read_config_option('hmib_alert_process_average')) ?: 86400, intdiv($period, 2));
}

/**
 * The length of a history slice: an hour, or a quarter of a shorter averaging time.
 *
 * @param int $average The seconds averaged at each end of the period.
 *
 * @return int
 */
function hmib_watch_memory_bucket(int $average): int {
	return max(60, min(3600, intdiv($average, 4)));
}

/**
 * The share of a limit an open memory alarm must fall to before it recovers.
 *
 * @return float
 */
function hmib_watch_memory_clear_share(): float {
	$percent = read_config_option('hmib_alert_process_clear');

	return (is_numeric($percent) && $percent > 0 && $percent <= 100 ? $percent : 90) / 100;
}

/**
 * The seconds between two readings beyond which use in between is unknown.
 *
 * @param int $frequency The performance collection frequency of the Device.
 *
 * @return int
 */
function hmib_watch_memory_max_gap(int $frequency): int {
	$missed = read_config_option('hmib_alert_process_missed');
	$missed = is_numeric($missed) && $missed >= 0 ? (int) $missed : 2;

	// The half allows for a late collection.
	return (int) (($missed + 1.5) * max($frequency, (int) read_config_option('poller_interval')));
}

/**
 * Measures the watched processes of a Device after a performance collection and
 * raises or recovers the alarm of each memory condition. Readings during a rule's
 * warm-up are left out, and a condition that cannot be judged keeps its alarm as
 * it is.
 *
 * The performance walk stores a new process without its name. While a name walk
 * is still to see it, a rule that found none of its processes is not judged until
 * its last reading is too old, and a total of the processes it still finds
 * recovers only on a restart. A name walk that is disabled or overdue is not
 * waited for.
 *
 * Must not be called inside a transaction.
 *
 * @param array                 $host     The host row.
 * @param array<string, string> $outcomes collector => 'ok'|'empty'|'failed', of the collectors run this cycle.
 * @param int|null              $now      The time of the collection; now when omitted.
 *
 * @return void
 */
function hmib_watch_memory_evaluate(array $host, array $outcomes, ?int $now = null): void {
	// The name and performance walks can run at different intervals. A failed
	// name walk can leave newly seen workers out of a rule's total.
	if (($outcomes['hrSWRunPerf'] ?? '') !== 'ok') {
		return;
	}

	$now     = $now ?? time();
	$host_id = (int) $host['id'];
	$names   = $outcomes['hrSWRun'] ?? db_fetch_cell_prepared("SELECT status FROM plugin_hmib_collector_status
		WHERE host_id = ? AND collector = 'hrSWRun'", [$host_id]);

	if ($names !== 'ok') {
		return;
	}

	$states  = $open = $processes = $baselines = $unnamed = false;

	// As in hmib_watch_evaluate(), every read comes before the first write.
	$type_row = db_fetch_row_prepared('SELECT hrst.*, hrs.host_type
		FROM plugin_hmib_hrSystem AS hrs
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrs.host_type = hrst.id
		WHERE hrs.host_id = ?',
		[$host_id]);

	$rules = is_array($type_row) ? hmib_watch_rules_for_host($host_id, (int) ($type_row['host_type'] ?? 0)) : false;

	if (is_array($rules)) {
		$rules  = array_filter(array_column($rules, null, 'id'), 'hmib_watch_memory_kinds');
		$states = db_fetch_assoc_prepared('SELECT * FROM plugin_hmib_watch_memory WHERE host_id = ?', [$host_id]);
		$open   = db_fetch_assoc_prepared("SELECT kind, subject
			FROM plugin_hmib_alarms
			WHERE host_id = ?
			AND kind IN ('memory_growth', 'memory_sustained', 'memory_repeated', 'memory_rapid', 'memory_baseline')
			AND status = 'raised'",
			[$host_id]);
		$processes = cacti_sizeof($rules) ? db_fetch_assoc_prepared('SELECT `index`, name, perfMemory FROM plugin_hmib_hrSWRun WHERE host_id = ?', [$host_id]) : [];
		$baselines = cacti_sizeof($rules) ? db_fetch_assoc_prepared('SELECT * FROM plugin_hmib_watch_baseline WHERE host_id = ?', [$host_id]) : [];

		// Processes a coming name walk has yet to see. One that it saw and left
		// unnamed has a status or, where the agent reports none, is older than
		// its success.
		$name_frequency = hmib_collector_frequency('hrSWRun', $type_row);
		$unnamed        = isset($outcomes['hrSWRun']) || $name_frequency <= 0 || !cacti_sizeof($rules) ? ['processes' => 0] : db_fetch_row_prepared("SELECT COUNT(*) AS processes
			FROM plugin_hmib_hrSWRun AS p
			INNER JOIN plugin_hmib_collector_status AS c ON c.host_id = p.host_id AND c.collector = 'hrSWRun'
			WHERE p.host_id = ? AND p.name = '' AND p.status = 0 AND p.first_seen >= c.last_success
			AND c.last_success >= NOW() - INTERVAL ? SECOND",
			[$host_id, hmib_watch_memory_max_gap($name_frequency)]);
	}

	if (!is_array($states) || !is_array($open) || !is_array($processes) || !is_array($baselines) || !is_array($unnamed)) {
		cacti_log('WARNING: Memory of the watched processes of Device[' . $host_id . '] not evaluated: a database read failed', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	$raised = [];

	foreach ($open as $alarm) {
		if (in_array($alarm['kind'], hmib_watch_memory_kinds($rules[$alarm['subject']] ?? []), true)) {
			$raised[$alarm['subject']][$alarm['kind']] = true;
		} else {
			hmib_alarms_close([$alarm['kind']], __('rule no longer applies', 'hmib'), $host_id, $alarm['subject']);
		}
	}

	$states    = array_column($states, null, 'rule_id');
	$baselines = array_column($baselines, null, 'rule_id');

	foreach (array_diff_key($states, $rules) as $rule_id => $state) {
		hmib_watch_memory_forget((int) $rule_id, $host_id, true);
	}

	$frequency = hmib_collector_frequency('hrSWRunPerf', $type_row);
	$timing    = ['max_gap' => hmib_watch_memory_max_gap($frequency), 'interval' => max($frequency, (int) read_config_option('poller_interval'))];

	foreach ($rules as $id => $rule) {
		$raised[$id] ??= [];

		$seen = hmib_watch_memory_seen($rule, $processes, $states[$id] ?? null, $now) + $timing;

		// Its processes may run under new ids that have no name yet. Walks that are
		// never in the same collection could hold that for ever, so not for longer
		// than a reading of either may be late.
		if ($unnamed['processes'] > 0 && !cacti_sizeof($seen['pids']) && isset($states[$id])
			&& $now - $states[$id]['last_seen'] <= max($seen['max_gap'], hmib_watch_memory_max_gap($name_frequency))) {
			continue;
		}

		// A new process may be one more of the total, which is then too low to recover.
		// A restart, which a rule left with no process also is, ends the alarms whatever the total.
		$partial  = $unnamed['processes'] > 0 && $rule['memory_measure'] === 'total' && !$seen['restart'];
		$verdicts = hmib_watch_memory_judge($rule, $host_id, $seen, $states[$id] ?? null, $raised[$id], $now);

		if (array_intersect(HMIB_BASELINE_KINDS, hmib_watch_memory_kinds($rule))) {
			$verdicts += hmib_baseline_judge($rule, $host_id, $seen, $baselines[$id] ?? null, $raised[$id], $now);
		}

		foreach ($verdicts as $kind => $verdict) {
			// Fine and nothing to recover: no transaction needed.
			if (!$verdict['met'] && ($partial || !isset($raised[$id][$kind]))) {
				continue;
			}

			$column = substr($kind, strlen('memory_')) . '_severity';

			hmib_alarm_apply($host, $kind, (string) $id, $verdict['met'] ? $rule[$column] : null, [
				'summary'   => $host['description'] . ': ' . $verdict['summary'],
				'details'   => trim(($verdict['details'] ?? '') . ' ' . $rule['description']),
				'metric'    => $verdict['metric'],
				'value'     => $verdict['value'],
				'threshold' => $verdict['threshold'],
				'rule_name' => $rule['name'],
			]);
		}
	}
}

/**
 * What a collection says about the processes of a rule. Pure.
 *
 * @param array      $rule      The rule.
 * @param array      $processes Rows with index, name and perfMemory (KB) of the Device.
 * @param array|null $stored    The row of plugin_hmib_watch_memory; null when there is none.
 * @param int        $now       The time of the collection.
 *
 * @return array{pids: int[], kb: int, name: string, since: int, restarted: int, restart: bool, warm: bool, subject: string}
 *         restart is whether they restarted since the last collection, restarted
 *         whether they ever did, and warm whether the warm-up is over.
 */
function hmib_watch_memory_seen(array $rule, array $processes, ?array $stored, int $now): array {
	$reading = hmib_watch_memory_reading($processes, $rule);
	$count   = cacti_sizeof($reading['pids']);

	$state = hmib_watch_memory_track($stored === null ? null : [
		'pids'      => hmib_process_events_pids($stored['pids']),
		'since'     => (int) $stored['since'],
		'restarted' => (int) $stored['restarted'],
	], $reading['pids'], $now);

	return $reading + $state + [
		'restart' => $stored !== null && $state['since'] !== (int) $stored['since'],
		'warm'    => $now >= $state['since'] + (int) $rule['memory_warmup'],
		'subject' => $rule['memory_measure'] === 'total' ? __('all %d %s processes', $count, $rule['name'], 'hmib') : __('%s (largest of %d)', $reading['name'], $count, 'hmib'),
	];
}

/**
 * The verdicts that end the alarms of some kinds.
 *
 * @param string[] $kinds   Keys of HMIB_WATCH_MEMORY_KINDS.
 * @param string   $summary Why.
 *
 * @return array<string, array> As hmib_watch_memory_judge().
 */
function hmib_watch_memory_ended(array $kinds, string $summary): array {
	return array_fill_keys($kinds, ['met' => false, 'summary' => $summary, 'metric' => 'process_memory', 'value' => null, 'threshold' => null]);
}

/**
 * A number of MB or a percentage as text.
 *
 * @param float $value The number.
 *
 * @return string
 */
function hmib_watch_memory_number(float $value): string {
	return number_format_i18n($value, $value < 100 ? 1 : 0);
}

/**
 * Stores one reading of a rule on a Device and judges the conditions of the rule that
 * are not in HMIB_BASELINE_KINDS.
 *
 * @param array      $rule    The rule.
 * @param int        $host_id The Cacti host id.
 * @param array      $seen    As hmib_watch_memory_seen(), with max_gap: the seconds
 *                            between readings beyond which use is unknown.
 * @param array|null $stored  The row of plugin_hmib_watch_memory; null when there is none.
 * @param array      $raised  The kinds whose alarm is open, as keys.
 * @param int        $now     The time of the collection.
 *
 * @return array<string, array> By kind: met, summary, details, metric, value and
 *                              threshold. A kind that cannot be judged is left out.
 */
function hmib_watch_memory_judge(array $rule, int $host_id, array $seen, ?array $stored, array $raised, int $now): array {
	$rule_id = (int) $rule['id'];
	$kinds   = array_diff(hmib_watch_memory_kinds($rule), HMIB_BASELINE_KINDS);

	if (!cacti_sizeof($seen['pids'])) {
		// The row stays without its processes, so the next one to match counts as a restart.
		db_execute_prepared("UPDATE plugin_hmib_watch_memory SET pids = '', over_since = 0 WHERE rule_id = ? AND host_id = ?", [$rule_id, $host_id]);

		return hmib_watch_memory_ended($kinds, __('%s is not running', $rule['name'], 'hmib'));
	}

	// An agent reports 0 for what it cannot measure.
	if ($seen['kb'] <= 0) {
		return [];
	}

	if ($seen['restart']) {
		hmib_watch_memory_forget($rule_id, $host_id);
		$raised = [];
	}

	$mb   = $seen['kb'] / 1024;
	$over = 0;

	if ($seen['warm'] && $mb > (int) $rule['sustained_mb']) {
		$over = $stored !== null && $stored['over_since'] > 0 && !$seen['restart'] && $now - $stored['last_seen'] <= $seen['max_gap'] ? (int) $stored['over_since'] : $now;
	}

	db_execute_prepared('INSERT INTO plugin_hmib_watch_memory
		(rule_id, host_id, pids, since, restarted, last_seen, over_since)
		VALUES (?, ?, ?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE pids = VALUES(pids), since = VALUES(since), restarted = VALUES(restarted), last_seen = VALUES(last_seen), over_since = VALUES(over_since)',
		[$rule_id, $host_id, implode(',', $seen['pids']), $seen['since'], $seen['restarted'], $now, $over]);

	if (!$seen['warm']) {
		// Without a known restart an open alarm is not over: its history is just not here.
		return $seen['restarted'] ? hmib_watch_memory_ended($kinds, __('%s was restarted', $rule['name'], 'hmib')) : [];
	}

	$verdicts = [];
	$clear    = hmib_watch_memory_clear_share();
	$subject  = $seen['subject'];

	if (in_array('memory_growth', $kinds, true)) {
		$growth = hmib_watch_memory_record($rule, $host_id, $seen['kb'], $now);

		if ($growth !== null) {
			$share   = isset($raised['memory_growth']) ? $clear : 1;
			$details = __('Compares the average at the start of the period with the average at its end. The rate is %s MB a day.', hmib_watch_memory_number($growth['per_day'] / 1024), 'hmib');
			$limit   = (int) $rule['sustained_mb'];

			if (in_array('memory_sustained', $kinds, true) && $growth['per_day'] > 0 && $limit > $mb) {
				$details .= ' ' . __('At this rate it reaches the limit of %d MB in about %d days.', $limit, ceil(($limit - $mb) * 1024 / $growth['per_day']), 'hmib');
			}

			$verdicts['memory_growth'] = [
				'met'       => $growth['percent'] > $rule['growth_percent'] * $share && $growth['to'] - $growth['from'] >= $rule['growth_min_mb'] * 1024 * $share,
				'summary'   => __('memory of %s changed by %s in %s, from %s MB to %s MB', $subject, hmib_watch_memory_number($growth['percent']) . '%', hmib_duration_text((int) $rule['growth_period']), hmib_watch_memory_number($growth['from'] / 1024), hmib_watch_memory_number($growth['to'] / 1024), 'hmib'),
				'details'   => $details,
				'metric'    => 'process_memory_growth_percent',
				'value'     => round($growth['percent'], 1),
				'threshold' => (int) $rule['growth_percent'],
			];
		}
	}

	if (in_array('memory_sustained', $kinds, true)) {
		$verdicts['memory_sustained'] = [
			'met'       => isset($raised['memory_sustained']) ? $mb > $rule['sustained_mb'] * $clear : $over > 0 && $now - $over >= (int) $rule['sustained_time'],
			'summary'   => __('memory of %s is %s MB, limit %d MB for %s', $subject, hmib_watch_memory_number($mb), $rule['sustained_mb'], hmib_duration_text((int) $rule['sustained_time']), 'hmib'),
			'metric'    => 'process_memory_mb',
			'value'     => round($mb, 1),
			'threshold' => (int) $rule['sustained_mb'],
		];
	}

	if (in_array('memory_repeated', $kinds, true)) {
		$window = $now - (int) $rule['repeated_window'];

		if ($mb > (int) $rule['repeated_mb']) {
			db_execute_prepared('INSERT IGNORE INTO plugin_hmib_watch_breaches (rule_id, host_id, time) VALUES (?, ?, ?)', [$rule_id, $host_id, $now]);
		}

		db_execute_prepared('DELETE FROM plugin_hmib_watch_breaches WHERE rule_id = ? AND host_id = ? AND time <= ?', [$rule_id, $host_id, $window]);

		// A row, not a cell, so that a failure differs from none.
		$row = db_fetch_row_prepared('SELECT COUNT(*) AS breaches FROM plugin_hmib_watch_breaches WHERE rule_id = ? AND host_id = ?', [$rule_id, $host_id]);

		if (isset($row['breaches'])) {
			$verdicts['memory_repeated'] = [
				'met'       => $row['breaches'] >= $rule['repeated_count'],
				'summary'   => __('memory of %s was over %d MB %d times in %s, now %s MB', $subject, $rule['repeated_mb'], $row['breaches'], hmib_duration_text((int) $rule['repeated_window']), hmib_watch_memory_number($mb), 'hmib'),
				'metric'    => 'process_memory_breaches',
				'value'     => (int) $row['breaches'],
				'threshold' => (int) $rule['repeated_count'],
			];
		}
	}

	// The open alarms were about the process before, unless the new one meets the condition already.
	return $seen['restart'] ? array_filter($verdicts, fn (array $verdict): bool => $verdict['met']) + hmib_watch_memory_ended($kinds, __('%s was restarted', $rule['name'], 'hmib')) : $verdicts;
}

/**
 * Adds a reading to the history of a rule on a Device, drops what is too old, and
 * works out the growth over the rule's period.
 *
 * @param array $rule    The rule.
 * @param int   $host_id The Cacti host id.
 * @param int   $kb      The memory measured.
 * @param int   $now     The time of the collection.
 *
 * @return array|null As hmib_watch_memory_growth().
 */
function hmib_watch_memory_record(array $rule, int $host_id, int $kb, int $now): ?array {
	$period  = (int) $rule['growth_period'];
	$average = hmib_watch_memory_average($period);
	$bucket  = hmib_watch_memory_bucket($average);
	$key     = [(int) $rule['id'], $host_id];

	// Key each slice by its first actual reading. Rounding that reading down
	// can make a short growth period look complete almost a minute early.
	db_execute_prepared('INSERT INTO plugin_hmib_watch_history (rule_id, host_id, start, total, readings)
		SELECT ?, ?, COALESCE(MIN(start), ?), ?, 1
		FROM plugin_hmib_watch_history
		WHERE rule_id = ? AND host_id = ? AND start BETWEEN ? AND ?
		ON DUPLICATE KEY UPDATE total = total + VALUES(total), readings = readings + 1',
		[...$key, $now, $kb, ...$key, $now - $now % $bucket, $now]);

	db_execute_prepared('DELETE FROM plugin_hmib_watch_history WHERE rule_id = ? AND host_id = ? AND start < ?', [...$key, $now - $period - $average]);

	$window = db_fetch_row_prepared('SELECT MIN(start) AS first,
		SUM(IF(start >= ? AND start < ?, total, 0)) AS from_total, SUM(IF(start >= ? AND start < ?, readings, 0)) AS from_readings,
		SUM(IF(start > ?, total, 0)) AS to_total, SUM(IF(start > ?, readings, 0)) AS to_readings
		FROM plugin_hmib_watch_history
		WHERE rule_id = ? AND host_id = ?',
		[$now - $period, $now - $period + $average, $now - $period, $now - $period + $average, $now - $average, $now - $average, ...$key]);

	return cacti_sizeof($window) ? hmib_watch_memory_growth($window, $period, $average, $now) : null;
}

/**
 * Drops the readings kept for a rule.
 *
 * @param int  $rule_id The rule id.
 * @param int  $host_id Only this Device; 0 for all.
 * @param bool $all     Also which processes it follows, so that the warm-up starts anew.
 *
 * @return void
 */
function hmib_watch_memory_forget(int $rule_id, int $host_id = 0, bool $all = false): void {
	$where  = ' WHERE rule_id = ?' . ($host_id > 0 ? ' AND host_id = ?' : '');
	$params = $host_id > 0 ? [$rule_id, $host_id] : [$rule_id];

	db_execute_prepared('DELETE FROM plugin_hmib_watch_history' . $where, $params);
	db_execute_prepared('DELETE FROM plugin_hmib_watch_breaches' . $where, $params);
	db_execute_prepared('DELETE FROM plugin_hmib_watch_recent' . $where, $params);

	if ($all) {
		db_execute_prepared('DELETE FROM plugin_hmib_watch_memory' . $where, $params);
	}
}

/**
 * Drops what a rule measured as far as a change of the rule makes it meaningless:
 * all of it when other processes are measured or in another way, or else only what
 * was counted against a limit that changed.
 *
 * Must not be called inside a transaction.
 *
 * @param array $old The rule before the change.
 * @param array $new The rule after it.
 *
 * @return void
 */
function hmib_watch_memory_rule_changed(array $old, array $new): void {
	$changed = function (string ...$columns) use ($old, $new): bool {
		foreach ($columns as $column) {
			if ((string) $old[$column] !== (string) $new[$column]) {
				return true;
			}
		}

		return false;
	};

	$rule_id = (int) $old['id'];

	if ($changed('name', 'match_type', 'memory_measure')) {
		hmib_alarms_close(array_keys(HMIB_WATCH_MEMORY_KINDS), __('rule changed', 'hmib'), null, (string) $rule_id);
		hmib_watch_memory_forget($rule_id, 0, true);
		// the baselines stay, out of date until an administrator has them learned again
		hmib_baseline_change($old, null, __('rule changed', 'hmib'), ['cleared_kb = 0'], []);

		return;
	}

	if ($changed('sustained_mb')) {
		db_execute_prepared('UPDATE plugin_hmib_watch_memory SET over_since = 0 WHERE rule_id = ?', [$rule_id]);
	}

	// The revision keeps a collection under way from storing the old timer.
	if ($changed('baseline_percent', 'baseline_min_mb')) {
		db_execute_prepared('UPDATE plugin_hmib_watch_baseline SET over_since = 0, revision = revision + 1 WHERE rule_id = ?', [$rule_id]);
	}

	if ($changed('repeated_mb')) {
		db_execute_prepared('DELETE FROM plugin_hmib_watch_breaches WHERE rule_id = ?', [$rule_id]);
	}
}

/**
 * Deletes a rule, keeping unsent raises and updates muted after the rule is gone.
 * Recoveries still follow any delivery made before the rule was muted.
 *
 * @param array $rule The watch rule to delete.
 *
 * @return bool Whether the rule was deleted.
 */
function hmib_watch_delete(array $rule): bool {
	$id = (int) $rule['id'];

	if ($rule['notify'] === '') {
		$kinds = array_merge(['process_missing', 'process_restart'], array_keys(HMIB_WATCH_MEMORY_KINDS));
		$sql   = "UPDATE plugin_hmib_alarm_outbox AS o
			INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id
			SET o.state = 'skipped', o.updated = NOW()
			WHERE o.state = 'pending' AND o.transition IN ('raised', 'updated')
			AND a.subject = ? AND a.kind IN (" . implode(', ', array_fill(0, cacti_count($kinds), '?')) . ')';

		if (!db_execute_prepared($sql, [(string) $id, ...$kinds])) {
			return false;
		}
	}

	if (!db_execute_prepared('DELETE FROM plugin_hmib_watch WHERE id = ?', [$id])) {
		return false;
	}

	db_execute_prepared('DELETE FROM plugin_hmib_watch_baseline WHERE rule_id = ?', [$id]);
	hmib_watch_rule_removed($id);

	return true;
}

/**
 * Recovers the open alarms of a rule that was deleted or disabled, and drops what
 * it measured, but for its baselines: a rule that is enabled again still has them.
 *
 * Must not be called inside a transaction.
 *
 * @param int $rule_id The rule id.
 *
 * @return void
 */
function hmib_watch_rule_removed(int $rule_id): void {
	hmib_alarms_close(array_merge(['process_missing', 'process_restart'], array_keys(HMIB_WATCH_MEMORY_KINDS)), __('rule removed', 'hmib'), null, (string) $rule_id);
	hmib_watch_memory_forget($rule_id, 0, true);
}
