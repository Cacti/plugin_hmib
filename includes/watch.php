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
 * Watch lists: processes that must be running. A rule applies to any Device,
 * to one OS type or to one Device; after each good running-process collection
 * the matching processes are counted and the 'process_missing' alarm of each
 * rule is raised or recovered.
 */

const HMIB_WATCH_MATCH_TYPES = ['exact', 'wildcard'];

const HMIB_WATCH_SEVERITIES = ['critical', 'major', 'minor', 'warning'];

/**
 * Creates the watch rule table when it does not exist yet.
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
	$orphans = is_array($system) ? db_fetch_assoc_prepared("SELECT a.subject
		FROM plugin_hmib_alarms AS a
		LEFT JOIN plugin_hmib_watch AS w
		ON w.id = a.subject AND w.enabled = 'on' AND w.host_id IN (0, ?) AND w.host_type_id IN (0, ?)
		WHERE a.host_id = ?
		AND a.kind = 'process_missing'
		AND a.status = 'raised'
		AND w.id IS NULL",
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
		hmib_alarms_close(['process_missing'], __('rule no longer applies', 'hmib'), $host_id, $orphan['subject']);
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
}

/**
 * Recovers the open alarms of a rule that was deleted or disabled.
 *
 * Must not be called inside a transaction.
 *
 * @param int $rule_id The rule id.
 *
 * @return void
 */
function hmib_watch_rule_removed(int $rule_id): void {
	hmib_alarms_close(['process_missing'], __('rule removed', 'hmib'), null, (string) $rule_id);
}
