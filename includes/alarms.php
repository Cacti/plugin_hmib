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
 * Alarm state and its outbox. plugin_hmib_alarms holds one row per alarm key
 * with its current state; every transition is written with an outbox row in the
 * same transaction, carrying the Alarm Manager contract-v1 event to deliver.
 * Alarm rows are never deleted, so sequence numbers never restart.
 */

const HMIB_ALARM_KINDS = ['process_missing', 'device_reboot', 'collection_failed', 'cpu', 'memory', 'storage'];

const HMIB_THRESHOLD_KINDS = ['cpu', 'memory', 'storage'];

// Alarm Manager's severities, without 'clear': a clear condition is a null severity.
const HMIB_ALARM_SEVERITIES = ['critical', 'major', 'minor', 'warning', 'info'];

/**
 * Creates the alarm and outbox tables when missing, and the instance UUID that
 * identifies this install to Alarm Manager.
 *
 * @return void
 */
function hmib_alarms_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_alarms` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`alarm_key` varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`kind` varchar(20) NOT NULL default '',
		`subject` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL default '',
		`status` varchar(10) NOT NULL default 'cleared',
		`severity` varchar(10) NOT NULL default '',
		`episode` int(10) unsigned NOT NULL default '0',
		`sequence` int(10) unsigned NOT NULL default '0',
		`streak` int(10) unsigned NOT NULL default '0',
		`value` double default NULL,
		`threshold` double default NULL,
		`summary` varchar(255) NOT NULL default '',
		`suppressed` tinyint(3) unsigned NOT NULL default '0',
		`raise_delivered` tinyint(3) unsigned NOT NULL default '0',
		`first_raised` timestamp NULL default NULL,
		`last_changed` timestamp NOT NULL default CURRENT_TIMESTAMP,
		PRIMARY KEY (`id`),
		UNIQUE KEY `alarm_key` (`alarm_key`),
		INDEX `host_id` (`host_id`),
		INDEX `status_kind` (`status`, `kind`))
		ENGINE=InnoDB
		COMMENT='Current state of each Host MIB alarm';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_alarm_outbox` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`alarm_id` bigint(20) unsigned NOT NULL,
		`host_id` int(10) unsigned NOT NULL,
		`poller_id` int(10) unsigned NOT NULL default '1',
		`transition` varchar(12) NOT NULL default '',
		`payload` mediumtext NOT NULL,
		`state` varchar(10) NOT NULL default 'pending',
		`attempts` int(10) unsigned NOT NULL default '0',
		`last_error` varchar(255) NOT NULL default '',
		`created` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`updated` timestamp NOT NULL default CURRENT_TIMESTAMP,
		PRIMARY KEY (`id`),
		INDEX `state_poller` (`state`, `poller_id`, `id`))
		ENGINE=InnoDB
		COMMENT='Alarm transitions waiting for or done with delivery';");

	$bytes    = random_bytes(16);
	$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
	$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

	// Never overwritten: a new UUID would orphan every open alarm.
	db_execute_prepared("INSERT IGNORE INTO settings (name, value) VALUES ('hmib_instance_uuid', ?)",
		[vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4))]);

	// Refresh Cacti's cached value with the one that is stored.
	read_config_option('hmib_instance_uuid', true);
}

/**
 * A subject as it is stored and used in alarm keys: Alarm Manager's key
 * characters only, at most 64 of them. A subject that has to be changed gets a
 * hash of the original, so two never collide. Applying it twice changes nothing.
 *
 * @param string $subject A watch rule id, storage index or description, or collector.
 *
 * @return string
 */
function hmib_alarm_subject(string $subject): string {
	if (strlen($subject) <= 64 && preg_match('#\A[A-Za-z0-9_.:@/-]*\z#', $subject)) {
		return $subject;
	}

	return substr(preg_replace('#[^A-Za-z0-9_.:@/-]+#', '_', $subject), 0, 55) . '.' . substr(sha1($subject), 0, 8);
}

/**
 * The key identifying one alarm.
 *
 * @param int    $host_id The Cacti host id.
 * @param string $kind    One of HMIB_ALARM_KINDS.
 * @param string $subject The watch rule id, storage index or collector; may be empty.
 *
 * @return string
 */
function hmib_alarm_key(int $host_id, string $kind, string $subject = ''): string {
	$subject = hmib_alarm_subject($subject);

	return 'hmib:' . $host_id . ':' . $kind . ($subject !== '' ? ':' . $subject : '');
}

/**
 * Decides what one sample does to an alarm. Pure.
 *
 * @param array|null  $row         The stored status, severity and streak; null when never seen.
 * @param string|null $want        The wanted severity, or null when the condition is clear.
 * @param int         $raise_after Consecutive bad samples needed to raise.
 *
 * @return array{transition: ?string, streak: int}
 */
function hmib_alarm_decide(?array $row, ?string $want, int $raise_after): array {
	$raised = ($row['status'] ?? '') === 'raised';

	if ($want === null) {
		return ['transition' => $raised ? 'recovered' : null, 'streak' => 0];
	}

	$streak = (int) ($row['streak'] ?? 0) + 1;

	if ($raised) {
		return ['transition' => $row['severity'] !== $want ? 'updated' : null, 'streak' => $streak];
	}

	return ['transition' => $streak >= $raise_after ? 'raised' : null, 'streak' => $streak];
}

/**
 * Applies one sample to an alarm, writing any transition to the outbox. While
 * $hmib_on_behalf is set (the main server collecting for a remote) the sample
 * does not count towards a streak and the main server sends the event.
 *
 * Opens and commits its own transaction; must not be called inside one.
 *
 * @param array       $host        The host row: id, hostname, description, poller_id.
 * @param string      $kind        One of HMIB_ALARM_KINDS.
 * @param string      $subject     The alarm subject; may be empty.
 * @param string|null $want        The wanted severity, or null when the condition is clear.
 * @param array       $detail      summary, details, metric, value, threshold, rule_name.
 * @param int         $raise_after Consecutive bad samples needed to raise.
 *
 * @return string|null The transition written, or null.
 */
function hmib_alarm_apply(array $host, string $kind, string $subject, ?string $want, array $detail, int $raise_after = 1): ?string {
	global $hmib_on_behalf;

	if ($want !== null && !in_array($want, HMIB_ALARM_SEVERITIES, true)) {
		cacti_log('ERROR: Unknown alarm severity ' . $want . ' for ' . hmib_alarm_key((int) $host['id'], $kind, $subject), false, 'HMIB');

		return null;
	}

	return hmib_alarm_write($host, $kind, $subject, $want !== null, $detail, function (array $row) use ($want, $raise_after, $hmib_on_behalf): array {
		$result = hmib_alarm_decide($row, $want, $raise_after);

		if (!empty($hmib_on_behalf)) {
			$result['streak'] = min($result['streak'], (int) $row['streak']);

			if ($result['transition'] === 'raised' && $raise_after > 1) {
				$result['transition'] = null;
			}
		}

		$status = $result['transition'] === 'raised' ? 'raised' : ($result['transition'] === 'recovered' ? 'cleared' : $row['status']);

		return $result + ['status' => $status, 'severity' => $want ?? $row['severity']];
	});
}

/**
 * Records a moment rather than a state, such as a reboot: one 'occurrence'
 * event, with no recovery and no episode. Only for device_reboot: on a key that
 * also has states, Alarm Manager could lose a recovery.
 *
 * Opens and commits its own transaction; must not be called inside one.
 *
 * @param array  $host     The host row.
 * @param string $kind     One of HMIB_ALARM_KINDS.
 * @param string $severity The event severity.
 * @param array  $detail   summary, details, metric, value, threshold, rule_name.
 *
 * @return void
 */
function hmib_alarm_occurrence(array $host, string $kind, string $severity, array $detail): void {
	if ($kind !== 'device_reboot' || !in_array($severity, HMIB_ALARM_SEVERITIES, true)) {
		cacti_log('ERROR: Refused ' . $severity . ' occurrence of alarm kind ' . $kind, false, 'HMIB');

		return;
	}

	hmib_alarm_write($host, $kind, '', true, $detail, function () use ($severity): array {
		return ['transition' => 'occurrence', 'streak' => 0, 'status' => 'cleared', 'severity' => $severity];
	});
}

/**
 * Whether Cacti's default connection has a transaction open. PDO knows this on
 * both MySQL and MariaDB; @@in_transaction exists on MariaDB only.
 *
 * @return bool
 */
function hmib_alarm_in_transaction(): bool {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	// db_current_connection() follows a reconnect; older releases lack it.
	$db_conn = function_exists('db_current_connection')
		? db_current_connection(false)
		: ($database_sessions["$database_hostname:$database_port:$database_default"] ?? false);

	if (is_object($db_conn)) {
		return $db_conn->inTransaction();
	}

	return stripos((string) db_fetch_cell('SELECT VERSION()'), 'MariaDB') !== false
		&& (int) db_fetch_cell('SELECT @@in_transaction') === 1;
}

/**
 * Locks one alarm row, lets $change decide, and stores the alarm and its outbox
 * row in one transaction.
 *
 * @param array    $host    The host row.
 * @param string   $kind    The alarm kind.
 * @param string   $subject The alarm subject.
 * @param bool     $create  Whether to create the row when it does not exist.
 * @param array    $detail  summary, details, metric, value, threshold, rule_name.
 * @param callable $change  Given the row, returns transition, streak, status and severity.
 *
 * @return string|null The transition written, or null.
 */
function hmib_alarm_write(array $host, string $kind, string $subject, bool $create, array $detail, callable $change): ?string {
	global $hmib_on_behalf;

	$host_id = (int) $host['id'];
	$subject = hmib_alarm_subject($subject);
	$key     = hmib_alarm_key($host_id, $kind, $subject);
	$now     = time();

	// START TRANSACTION would silently commit the caller's transaction.
	if (hmib_alarm_in_transaction()) {
		cacti_log('ERROR: Alarm ' . $key . ' not stored: called inside a transaction', false, 'HMIB');

		return null;
	}

	$ok = db_execute('START TRANSACTION');

	// Creating the row first means the locking read must find it, so a failed
	// read can never restart the sequence.
	if ($ok && $create) {
		// Unlike INSERT IGNORE this locks an existing row exclusively at once, so
		// two pollers creating one key cannot deadlock upgrading a shared lock.
		$ok = db_execute_prepared('INSERT INTO plugin_hmib_alarms
			(alarm_key, host_id, kind, subject)
			VALUES (?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE id = id',
			[$key, $host_id, $kind, $subject]);
	}

	$row        = $ok ? db_fetch_row_prepared('SELECT * FROM plugin_hmib_alarms WHERE alarm_key = ? FOR UPDATE', [$key]) : false;
	$transition = null;

	if ($row === false || empty($row)) {
		// false is a database error; no row is only fine when none was created.
		$ok = $ok && $row !== false && !$create;
	} else {
		$next       = $change($row);
		$transition = $next['transition'];
		$sequence   = (int) $row['sequence'] + ($transition !== null ? 1 : 0);
		$episode    = (int) $row['episode'] + ($transition === 'raised' ? 1 : 0);
		$value      = is_numeric($detail['value'] ?? null) ? (float) $detail['value'] : null;
		$threshold  = is_numeric($detail['threshold'] ?? null) ? (float) $detail['threshold'] : null;
		$summary    = isset($detail['summary']) ? mb_substr(mb_scrub($detail['summary']), 0, 255) : $row['summary'];

		$sql    = 'UPDATE plugin_hmib_alarms SET status = ?, severity = ?, episode = ?, sequence = ?, streak = ?, value = ?, threshold = ?, summary = ?';
		$params = [$next['status'], $next['severity'], $episode, $sequence, $next['streak'], $value, $threshold, $summary];

		if ($transition !== null) {
			$sql .= ', last_changed = FROM_UNIXTIME(?)';
			$params[] = $now;
		}

		if ($transition === 'raised') {
			$sql .= ', first_raised = FROM_UNIXTIME(?), suppressed = 0, raise_delivered = 0';
			$params[] = $now;
		}

		$params[] = $row['id'];
		$ok       = db_execute_prepared($sql . ' WHERE id = ?', $params);

		if ($ok && $transition !== null) {
			$collector = empty($hmib_on_behalf) ? max(1, (int) ($host['poller_id'] ?? 1)) : 1;
			$alarm     = ['episode' => $episode, 'sequence' => $sequence, 'severity' => $next['severity']] + $row;
			$event     = hmib_alarm_event($alarm, $transition, $host, ['summary' => $summary] + $detail, $collector, $now);

			$ok = db_execute_prepared('INSERT INTO plugin_hmib_alarm_outbox
				(alarm_id, host_id, poller_id, transition, payload, created, updated)
				VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))',
				[$row['id'], $host_id, $collector, $transition, json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE), $now, $now]);
		}
	}

	if ($ok && db_execute('COMMIT')) {
		return $transition;
	}

	db_execute('ROLLBACK');
	cacti_log('ERROR: Unable to store alarm ' . $key, false, 'HMIB');

	return null;
}

/**
 * Builds the Alarm Manager contract-v1 event of one transition. Every text
 * field is a string within Alarm Manager's byte limits.
 *
 * @param array  $alarm        The alarm row: alarm_key, host_id, kind, episode, sequence, severity.
 * @param string $transition   raised, updated, recovered or occurrence.
 * @param array  $host         The host row.
 * @param array  $detail       summary, details, metric, value, threshold, rule_name.
 * @param int    $collector_id The poller that sends the event.
 * @param int    $occurred     Unix time of the transition.
 *
 * @return array
 */
function hmib_alarm_event(array $alarm, string $transition, array $host, array $detail, int $collector_id, int $occurred): array {
	$uuid = (string) read_config_option('hmib_instance_uuid');
	$text = function ($value, int $limit): string {
		return mb_strcut(mb_scrub((string) $value), 0, $limit);
	};

	return [
		'event_id'        => hash('sha256', $uuid . '|' . $alarm['alarm_key'] . '|' . (int) $alarm['sequence']),
		'source'          => 'hmib',
		'source_instance' => $uuid,
		'resource_id'     => 'device:' . (int) $alarm['host_id'],
		'alarm_key'       => $alarm['alarm_key'],
		'episode_id'      => (string) $alarm['episode'],
		'sequence'        => (int) $alarm['sequence'],
		'transition'      => $transition,
		'severity'        => $transition === 'recovered' ? 'clear' : $alarm['severity'],
		'occurred_at'     => gmdate('Y-m-d\TH:i:s\Z', $occurred),
		'collector_id'    => $collector_id,
		'device'          => [
			'id'          => (int) $alarm['host_id'],
			'hostname'    => $text($host['hostname'] ?? '', 255),
			'description' => $text($host['description'] ?? '', 512),
		],
		'summary'         => $text($detail['summary'] ?? '', 512),
		'details'         => $text($detail['details'] ?? '', 16384),
		'context'         => [
			'rule_name'    => $text($detail['rule_name'] ?? '', 512),
			'rule_type'    => 'hmib-' . $alarm['kind'],
			'metric'       => $text($detail['metric'] ?? '', 512),
			'metric_value' => $text($detail['value'] ?? '', 512),
			'threshold'    => $text($detail['threshold'] ?? '', 512),
		],
	];
}

/**
 * Recovers every open alarm matching the filter, for example when its rule is
 * removed or threshold alerting moves to thold.
 *
 * Each recovery opens and commits its own transaction; must not be called inside
 * one.
 *
 * @param string[]    $kinds   Alarm kinds to close.
 * @param string      $reason  Translated reason, sent with the recovery.
 * @param int|null    $host_id Only this host, when given.
 * @param string|null $subject Only this subject, when given.
 *
 * @return int The number of alarms recovered.
 */
function hmib_alarms_close(array $kinds, string $reason, ?int $host_id = null, ?string $subject = null): int {
	if (!cacti_sizeof($kinds)) {
		return 0;
	}

	if (hmib_alarm_in_transaction()) {
		cacti_log('ERROR: Alarms not closed: called inside a transaction', false, 'HMIB');

		return 0;
	}

	$sql_where  = "WHERE a.status = 'raised' AND a.kind IN (" . implode(', ', array_fill(0, cacti_count($kinds), '?')) . ')';
	$sql_params = array_values($kinds);

	if ($host_id !== null) {
		$sql_where .= ' AND a.host_id = ?';
		$sql_params[] = $host_id;
	}

	if ($subject !== null) {
		$sql_where .= ' AND a.subject = ?';
		$sql_params[] = hmib_alarm_subject($subject);
	}

	$closed = 0;

	$rows = db_fetch_assoc_prepared("SELECT a.host_id, a.kind, a.subject, a.summary, h.hostname, h.description, h.poller_id
		FROM plugin_hmib_alarms AS a
		LEFT JOIN host AS h ON h.id = a.host_id
		$sql_where", $sql_params);

	// False is a failed query, not a row.
	if (!is_array($rows)) {
		return 0;
	}

	foreach ($rows as $row) {
		$host   = ['id' => $row['host_id']] + $row;
		$detail = ['summary' => $row['summary'], 'details' => $reason];

		if (hmib_alarm_apply($host, $row['kind'], $row['subject'], null, $detail) !== null) {
			$closed++;
		}
	}

	return $closed;
}
