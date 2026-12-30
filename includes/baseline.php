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
 * Smart checks on the memory of watched processes. Rapid growth compares the last
 * minutes with the same minutes one period earlier. A baseline is what a process
 * normally uses on one Device: it is learned once, kept through restarts, and only
 * learned again when an administrator asks for it.
 *
 * The web server changes a baseline while a poller may be evaluating it. Each change
 * raises the revision, and the poller stores what it worked out only while the
 * revision is still the one it read.
 *
 * shortcut: a remote that is cut off from the main server has no baselines, so there it
 * learns its own and rapid growth alarms on the climb alone; sync the table if remotes
 * stay cut off for long.
 */

const HMIB_BASELINE_KINDS = ['memory_rapid', 'memory_baseline'];

// What a baseline that was never learned starts from.
const HMIB_BASELINE_EMPTY = [
	'kb'             => 0,
	'low'            => 0,
	'high'           => 0,
	'learned'        => 0,
	'seconds'        => 0,
	'readings'       => 0,
	'total'          => 0,
	'squares'        => 0,
	'lowest'         => 0,
	'highest'        => 0,
	'early_total'    => 0,
	'early_readings' => 0,
	'late_total'     => 0,
	'late_readings'  => 0,
	'over_since'     => 0,
	'cleared_kb'     => 0,
];

/**
 * Creates the tables of the smart memory checks when they do not exist yet.
 *
 * @return void
 */
function hmib_baseline_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch_recent` (
		`rule_id` int(10) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`time` int(10) unsigned NOT NULL,
		`kb` bigint(20) unsigned NOT NULL default '0',
		PRIMARY KEY (`rule_id`, `host_id`, `time`),
		INDEX `host_id` (`host_id`))
		ENGINE=InnoDB
		COMMENT='The latest memory readings (KB) of watched processes, for rapid growth';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_watch_baseline` (
		`rule_id` int(10) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`state` varchar(10) NOT NULL default '',
		`basis` varchar(100) NOT NULL default '',
		`revision` int(10) unsigned NOT NULL default '0',
		`kb` bigint(20) unsigned NOT NULL default '0',
		`low` bigint(20) unsigned NOT NULL default '0',
		`high` bigint(20) unsigned NOT NULL default '0',
		`learned` int(10) unsigned NOT NULL default '0',
		`previous_kb` bigint(20) unsigned NOT NULL default '0',
		`changed_by` varchar(64) NOT NULL default '',
		`changed` int(10) unsigned NOT NULL default '0',
		`seconds` int(10) unsigned NOT NULL default '0',
		`readings` int(10) unsigned NOT NULL default '0',
		`total` double NOT NULL default '0',
		`squares` double NOT NULL default '0',
		`lowest` bigint(20) unsigned NOT NULL default '0',
		`highest` bigint(20) unsigned NOT NULL default '0',
		`early_total` double NOT NULL default '0',
		`early_readings` int(10) unsigned NOT NULL default '0',
		`late_total` double NOT NULL default '0',
		`late_readings` int(10) unsigned NOT NULL default '0',
		`last_kb` bigint(20) unsigned NOT NULL default '0',
		`last_seen` int(10) unsigned NOT NULL default '0',
		`over_since` int(10) unsigned NOT NULL default '0',
		`cleared_kb` bigint(20) unsigned NOT NULL default '0',
		`released` varchar(255) NOT NULL default '',
		PRIMARY KEY (`rule_id`, `host_id`),
		INDEX `host_id` (`host_id`))
		ENGINE=InnoDB
		COMMENT='What the processes of a watch rule normally use on each Device';");
}

/**
 * What a baseline of a rule is about. One learned for another basis is out of date. Pure.
 *
 * @param array $rule The rule: name, match_type and memory_measure.
 *
 * @return string
 */
function hmib_baseline_basis(array $rule): string {
	return $rule['match_type'] . '|' . $rule['memory_measure'] . '|' . $rule['name'];
}

/**
 * Where a baseline stands, for its rule as it is now. Pure.
 *
 * @param array $row  The row of plugin_hmib_watch_baseline.
 * @param array $rule The rule.
 *
 * @return string waiting, learning, ready, rising (still climbing while it was
 *                learned) or outdated (learned for other processes).
 */
function hmib_baseline_status(array $row, array $rule): string {
	if ($row['state'] === '') {
		return 'waiting';
	}

	return $row['basis'] === hmib_baseline_basis($rule) ? $row['state'] : 'outdated';
}

/**
 * Adds a reading to a baseline that is being learned, and completes it once the
 * process was seen for long enough. Pure.
 *
 * @param array $row     The baseline row.
 * @param array $rule    The rule.
 * @param int   $kb      The memory measured.
 * @param int   $elapsed The seconds this reading stands for.
 * @param int   $now     The time of the collection.
 *
 * @return array The row after it.
 */
function hmib_baseline_learn(array $row, array $rule, int $kb, int $elapsed, int $now): array {
	$period = (int) $rule['baseline_learn'];
	$mb     = $kb / 1024;

	$row['lowest']   = $row['readings'] > 0 ? min($row['lowest'], $kb) : $kb;
	$row['highest']  = max($row['highest'], $kb);
	$row['seconds'] += $elapsed;
	$row['readings']++;
	$row['total']   += $mb;
	$row['squares'] += $mb * $mb;

	foreach (['early' => $row['seconds'] <= $period / 4, 'late' => $row['seconds'] >= $period * 3 / 4] as $part => $within) {
		if ($within) {
			$row[$part . '_total'] += $mb;
			$row[$part . '_readings']++;
		}
	}

	if ($row['seconds'] < $period) {
		return $row;
	}

	$average = $row['total'] / $row['readings'];
	$spread  = 2 * sqrt(max(0, $row['squares'] / $row['readings'] - $average * $average));
	$early   = $row['early_total'] / max(1, $row['early_readings']);
	$climb   = $row['late_total'] / max(1, $row['late_readings']) - $early;

	$row['kb']      = (int) round($average * 1024);
	$row['low']     = (int) max($row['lowest'], round(($average - $spread) * 1024));
	$row['high']    = (int) min($row['highest'], round(($average + $spread) * 1024));
	$row['learned'] = $now;

	// Half of what would raise an alarm, gained while learning, is no steady state.
	$row['state'] = $climb > $early * $rule['baseline_percent'] / 200 && $climb > $rule['baseline_min_mb'] / 2 ? 'rising' : 'ready';

	return $row;
}

/**
 * The memory over which a process is above its baseline, and the memory at or below
 * which it is back to normal. Pure.
 *
 * @param array $row   The baseline row.
 * @param array $rule  The rule.
 * @param float $share The share of a limit an alarm must fall to before it recovers.
 *
 * @return array{limit: float, clear: float} KB.
 */
function hmib_baseline_limits(array $row, array $rule, float $share): array {
	// After Clear the process may stay where it was, but not climb as much again.
	$from  = max($row['kb'], $row['cleared_kb']);
	$limit = $from + max($from * $rule['baseline_percent'] / 100, $rule['baseline_min_mb'] * 1024);

	return ['limit' => $limit, 'clear' => min($limit, max($limit * $share, $row['high']))];
}

/**
 * Stores a reading for rapid growth, drops what is too old, and compares the latest
 * readings with those one period earlier.
 *
 * @param array $rule     The rule.
 * @param int   $host_id  The Cacti host id.
 * @param int   $kb       The memory measured.
 * @param int   $interval The seconds between two collections.
 * @param int   $now      The time of the collection.
 *
 * @return array{from: float, to: float, percent: float}|null KB; null when there
 *         are no readings of one period ago.
 */
function hmib_baseline_climb(array $rule, int $host_id, int $kb, int $interval, int $now): ?array {
	$period = (int) $rule['rapid_time'];
	$key    = [(int) $rule['id'], $host_id];

	// The half allows for a late collection.
	$window = max(intdiv($period, 6), (int) ($interval * 1.5));

	db_execute_prepared('INSERT INTO plugin_hmib_watch_recent (rule_id, host_id, time, kb)
		VALUES (?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE kb = VALUES(kb)',
		[...$key, $now, $kb]);

	db_execute_prepared('DELETE FROM plugin_hmib_watch_recent WHERE rule_id = ? AND host_id = ? AND time <= ?', [...$key, $now - $period - $window]);

	$row = db_fetch_row_prepared('SELECT AVG(IF(time <= ?, kb, NULL)) AS before_kb, AVG(IF(time > ?, kb, NULL)) AS now_kb
		FROM plugin_hmib_watch_recent
		WHERE rule_id = ? AND host_id = ?',
		[$now - $period, $now - $window, ...$key]);

	if (!isset($row['before_kb'], $row['now_kb']) || $row['before_kb'] <= 0) {
		return null;
	}

	$from = (float) $row['before_kb'];
	$to   = (float) $row['now_kb'];

	return ['from' => $from, 'to' => $to, 'percent' => ($to - $from) / $from * 100];
}

/**
 * When the Device runs out of memory if a process keeps climbing.
 *
 * @param int   $host_id The Cacti host id.
 * @param float $rate    The climb in KB per second.
 *
 * @return string A sentence; empty when that is unknown or over a month away.
 */
function hmib_baseline_forecast(int $host_id, float $rate): string {
	$system = db_fetch_row_prepared('SELECT memSize, memUsed FROM plugin_hmib_hrSystem WHERE host_id = ?', [$host_id]);

	// An unknown (NULL) memory use is not taken as none in use.
	if ($rate <= 0 || !isset($system['memSize'], $system['memUsed']) || $system['memSize'] <= 0) {
		return '';
	}

	$hours = $system['memSize'] / 1024 * max(0, 100 - $system['memUsed']) / 100 / $rate / 3600;

	if ($hours > 30 * 24) {
		return '';
	}

	return $hours < 48 ? __('At this rate the Device runs out of memory in about %d hours.', max(1, round($hours)), 'hmib') : __('At this rate the Device runs out of memory in about %d days.', round($hours / 24), 'hmib');
}

/**
 * Judges the rapid growth of a process.
 *
 * @param array      $rule   The rule.
 * @param int        $host_id The Cacti host id.
 * @param array      $seen   As hmib_watch_memory_seen().
 * @param array|null $climb  As hmib_baseline_climb().
 * @param array|null $normal  The baseline row; null when there is none to compare with.
 * @param bool       $raised  Whether its alarm is open.
 * @param int        $cleared The memory (KB) an administrator cleared it at; 0 when none.
 *
 * @return array|null The verdict; null when it cannot be judged.
 */
function hmib_baseline_rapid_verdict(array $rule, int $host_id, array $seen, ?array $climb, ?array $normal, bool $raised, int $cleared): ?array {
	$kb      = $seen['kb'];
	$latched = $raised && $rule['rapid_manual'] === 'on';
	$share   = $raised ? hmib_watch_memory_clear_share() : 1;

	// After Clear the climb counts from where memory was cleared, when that is higher.
	$from = $climb === null ? 0 : max($climb['from'], $cleared);
	$met  = $climb !== null && ($climb['to'] - $from) / $from * 100 >= $rule['rapid_percent'] * $share && $climb['to'] - $from >= $rule['rapid_min_mb'] * 1024 * $share
		&& ($normal === null || $kb > $normal['high']);

	if ($climb === null && !$latched) {
		return null;
	}

	$verdict = ['met' => $met || $latched, 'details' => '', 'metric' => 'process_memory_climb_percent', 'value' => $climb === null ? null : round($climb['percent'], 1), 'threshold' => (int) $rule['rapid_percent']];

	if ($latched && !$met) {
		$verdict['summary'] = __('memory of %s climbed quickly and is now %s MB. Open until someone clears it', $seen['subject'], hmib_watch_memory_number($kb / 1024), 'hmib');

		return $verdict;
	}

	$verdict['summary'] = __('memory of %s changed by %s in %s, from %s MB to %s MB', $seen['subject'], hmib_watch_memory_number($climb['percent']) . '%', hmib_duration_text((int) $rule['rapid_time']), hmib_watch_memory_number($climb['from'] / 1024), hmib_watch_memory_number($climb['to'] / 1024), 'hmib');

	if ($normal !== null) {
		$verdict['summary'] .= '. ' . hmib_baseline_text($normal, $kb);
	}

	if ($met) {
		$verdict['details'] = hmib_baseline_forecast($host_id, ($climb['to'] - $climb['from']) / $rule['rapid_time']);
	}

	return $verdict;
}

/**
 * How memory compares with a baseline, as a sentence without a full stop.
 *
 * @param array $row The baseline row.
 * @param int   $kb  The memory now.
 *
 * @return string
 */
function hmib_baseline_text(array $row, int $kb): string {
	$percent = ($kb - $row['kb']) / max(1, $row['kb']) * 100;
	$change  = hmib_watch_memory_number(abs($percent)) . '%';
	$normal  = hmib_watch_memory_number($row['kb'] / 1024);
	$low     = hmib_watch_memory_number($row['low'] / 1024);
	$high    = hmib_watch_memory_number($row['high'] / 1024);

	return $percent < 0
		? __('Now %s below its baseline of %s MB (usually %s to %s MB)', $change, $normal, $low, $high, 'hmib')
		: __('Now %s above its baseline of %s MB (usually %s to %s MB)', $change, $normal, $low, $high, 'hmib');
}

/**
 * Follows a process against its baseline: learns the first one, or notes since when
 * memory is over the limit, and judges that. Pure.
 *
 * @param array $row    The baseline row; changed to what is to be stored.
 * @param array $rule   The rule.
 * @param array $seen   As hmib_watch_memory_seen().
 * @param float $share  The share of a limit an alarm must fall to before it recovers.
 * @param bool  $raised Whether its alarm is open.
 * @param int   $now    The time of the collection.
 *
 * @return array|null The verdict; null when there is no baseline to compare with.
 */
function hmib_baseline_follow(array &$row, array $rule, array $seen, float $share, bool $raised, int $now): ?array {
	$gap = $now - $row['last_seen'];

	// The only baseline that is learned without being asked for is the first.
	if ($row['state'] === '') {
		$row = ['state' => 'learning', 'basis' => hmib_baseline_basis($rule)] + $row;
		$gap = 0;
	}

	$status = hmib_baseline_status($row, $rule);

	if ($status === 'learning') {
		$row = hmib_baseline_learn($row, $rule, $seen['kb'], $row['readings'] > 0 ? min($gap, $seen['max_gap']) : 0, $now);
	}

	if ($status !== 'ready') {
		$row['over_since'] = 0;

		return null;
	}

	$limits = hmib_baseline_limits($row, $rule, $share);

	if ($seen['kb'] <= $limits['limit']) {
		$row['over_since'] = 0;
	} elseif ($row['over_since'] === 0 || $gap > $seen['max_gap']) {
		$row['over_since'] = $now;
	}

	// Back in its normal range: what was cleared is over.
	if ($seen['kb'] <= $row['high']) {
		$row['cleared_kb'] = 0;
	}

	return [
		'met'       => $raised ? $seen['kb'] > $limits['clear'] : $row['over_since'] > 0 && $now - $row['over_since'] >= $rule['baseline_time'],
		'summary'   => __('memory of %s is %s MB', $seen['subject'], hmib_watch_memory_number($seen['kb'] / 1024), 'hmib') . '. ' . hmib_baseline_text($row, $seen['kb']),
		'metric'    => 'process_memory_mb',
		'value'     => round($seen['kb'] / 1024, 1),
		'threshold' => round($limits['limit'] / 1024, 1),
	];
}

/**
 * Stores a collection for the smart checks of a rule on a Device and judges them.
 *
 * Must not be called inside a transaction.
 *
 * @param array      $rule    The rule.
 * @param int        $host_id The Cacti host id.
 * @param array      $seen    As hmib_watch_memory_seen().
 * @param array|null $row     The row of plugin_hmib_watch_baseline; null when there is none.
 * @param array      $raised  The kinds whose alarm is open, as keys; those an
 *                            administrator closed are taken out.
 * @param int        $now     The time of the collection.
 *
 * @return array<string, array> The verdicts by kind, as hmib_watch_memory_judge().
 */
function hmib_baseline_judge(array $rule, int $host_id, array $seen, ?array $row, array &$raised, int $now): array {
	$key      = [(int) $rule['id'], $host_id];
	$kinds    = array_flip(array_intersect(HMIB_BASELINE_KINDS, hmib_watch_memory_kinds($rule)));
	$row      = hmib_baseline_load($key, $row);
	$verdicts = [];

	// The web server cannot close the alarm of another collector's Device, and one it
	// closed may have been raised again by a collection that was under way.
	if ($row['released'] !== '') {
		hmib_alarms_close(HMIB_BASELINE_KINDS, $row['released'], $host_id, (string) $rule['id']);
		$raised = array_diff_key($raised, array_flip(HMIB_BASELINE_KINDS));
	}

	// Neither a stop nor a restart tells why memory climbed, so that alarm stays.
	$ends = isset($raised['memory_rapid']) && $rule['rapid_manual'] === 'on' ? array_diff_key($kinds, ['memory_rapid' => true]) : $kinds;

	if (!cacti_sizeof($seen['pids'])) {
		$row['over_since'] = 0;
		$verdicts          = hmib_watch_memory_ended(array_keys($ends), __('%s is not running', $rule['name'], 'hmib'));
	} elseif ($seen['kb'] > 0) {
		// A new process starts over, also from a Clear.
		if ($seen['restart']) {
			$row['over_since'] = 0;
			$row['cleared_kb'] = 0;
		}

		$row['last_kb'] = $seen['kb'];

		if ($seen['warm']) {
			$share  = hmib_watch_memory_clear_share();
			$normal = isset($kinds['memory_baseline']) ? hmib_baseline_follow($row, $rule, $seen, $share, isset($raised['memory_baseline']), $now) : null;
			$climb  = isset($kinds['memory_rapid']) ? hmib_baseline_climb($rule, $host_id, $seen['kb'], $seen['interval'], $now) : null;

			$verdicts = array_filter([
				'memory_baseline' => $normal,
				'memory_rapid'    => isset($kinds['memory_rapid']) ? hmib_baseline_rapid_verdict($rule, $host_id, $seen, $climb, $normal === null ? null : $row, isset($raised['memory_rapid']), $row['cleared_kb']) : null,
			]);

			$row['last_seen'] = $now;
		}

		// The open alarms were about the process before.
		if ($seen['restart'] || (!$seen['warm'] && $seen['restarted'])) {
			$verdicts = array_diff_key($verdicts, $ends) + hmib_watch_memory_ended(array_keys($ends), __('%s was restarted', $rule['name'], 'hmib'));
		}
	}

	hmib_baseline_store($key, $row);

	return $verdicts;
}

/**
 * The baseline row of a rule on a Device with its numbers as such, created when
 * there is none.
 *
 * @param int[]      $key The rule id and the host id.
 * @param array|null $row The row as read; null when there is none.
 *
 * @return array
 */
function hmib_baseline_load(array $key, ?array $row): array {
	if ($row === null) {
		// the columns take their defaults
		db_execute_prepared('INSERT IGNORE INTO plugin_hmib_watch_baseline (rule_id, host_id) VALUES (?, ?)', $key);

		return ['state' => '', 'basis' => '', 'revision' => 0, 'last_kb' => 0, 'last_seen' => 0, 'released' => ''] + HMIB_BASELINE_EMPTY;
	}

	foreach (['revision', 'last_kb', 'last_seen', ...array_keys(HMIB_BASELINE_EMPTY)] as $column) {
		$row[$column] += 0;
	}

	return $row;
}

/**
 * Stores what a collection made of a baseline, unless an administrator changed the
 * baseline in the meantime.
 *
 * @param int[] $key The rule id and the host id.
 * @param array $row The row.
 *
 * @return void
 */
function hmib_baseline_store(array $key, array $row): void {
	$columns = ['state', 'basis', 'last_kb', 'last_seen', ...array_keys(HMIB_BASELINE_EMPTY)];

	db_execute_prepared('UPDATE plugin_hmib_watch_baseline
		SET ' . implode(' = ?, ', $columns) . " = ?, released = ''
		WHERE rule_id = ? AND host_id = ? AND revision = ?",
		[...array_map(fn (string $column) => $row[$column], $columns), ...$key, $row['revision']]);
}

/**
 * Closes the smart memory alarms of a rule on a Device at the request of an
 * administrator. The baseline stays, and a new alarm needs as much of a climb again
 * from where memory is now.
 *
 * Must not be called inside a transaction.
 *
 * @param array  $rule    The rule.
 * @param int    $host_id The Cacti host id.
 * @param string $user    Who asked for it.
 *
 * @return void
 */
function hmib_baseline_clear(array $rule, int $host_id, string $user): void {
	hmib_baseline_change($rule, $host_id, __('cleared by %s', $user, 'hmib'), ['cleared_kb = last_kb'], []);
}

/**
 * Learns the baseline of a rule on a Device again at the request of an administrator,
 * and closes the alarms about the old one.
 *
 * Must not be called inside a transaction.
 *
 * @param array  $rule    The rule.
 * @param int    $host_id The Cacti host id.
 * @param string $user    Who asked for it.
 *
 * @return void
 */
function hmib_baseline_relearn(array $rule, int $host_id, string $user): void {
	// MariaDB assigns from left to right, so the old value is kept before it is reset.
	$set = ["previous_kb = IF(state = 'ready', kb, previous_kb)", "state = 'learning'", 'basis = ?', 'changed_by = ?', 'changed = ?'];

	foreach (array_keys(HMIB_BASELINE_EMPTY) as $column) {
		$set[] = $column . ' = 0';
	}

	hmib_baseline_change($rule, $host_id, __('baseline learned again, asked for by %s', $user, 'hmib'), $set, [hmib_baseline_basis($rule), mb_substr($user, 0, 64), time()]);
}

/**
 * Takes a baseline that was still climbing while it was learned as normal.
 *
 * @param array  $rule    The rule.
 * @param int    $host_id The Cacti host id.
 * @param string $user    Who asked for it.
 *
 * @return void
 */
function hmib_baseline_accept(array $rule, int $host_id, string $user): void {
	db_execute_prepared("UPDATE plugin_hmib_watch_baseline
		SET state = 'ready', changed_by = ?, changed = ?, revision = revision + 1
		WHERE rule_id = ? AND host_id = ? AND state = 'rising'",
		[mb_substr($user, 0, 64), time(), $rule['id'], $host_id]);
}

/**
 * Changes a baseline from outside a collection and closes the alarms about it: at
 * once where this server collects the Device, and at its next collection elsewhere.
 *
 * Must not be called inside a transaction.
 *
 * @param array    $rule    The rule.
 * @param int|null $host_id The Cacti host id; null for every Device.
 * @param string   $reason  Why its alarms close.
 * @param string[] $set     More assignments.
 * @param array    $params  The parameters of those.
 *
 * @return void
 */
function hmib_baseline_change(array $rule, ?int $host_id, string $reason, array $set, array $params): void {
	$where = ' WHERE rule_id = ?' . ($host_id === null ? '' : ' AND host_id = ?');
	$key   = $host_id === null ? [(int) $rule['id']] : [(int) $rule['id'], $host_id];

	db_execute_prepared('UPDATE plugin_hmib_watch_baseline SET ' . implode(', ', [...$set, 'over_since = 0', 'released = ?', 'revision = revision + 1']) . $where, [...$params, mb_substr($reason, 0, 255), ...$key]);
	db_execute_prepared('DELETE FROM plugin_hmib_watch_recent' . $where, $key);

	hmib_alarms_close(HMIB_BASELINE_KINDS, $reason, $host_id, (string) $rule['id']);
}
