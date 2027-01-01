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

require_once(__DIR__ . '/remote.php');
require_once(__DIR__ . '/remote_sync.php');

const HMIB_ALARM_KINDS = ['process_missing', 'process_restart', 'memory_growth', 'memory_sustained', 'memory_repeated', 'memory_rapid', 'memory_baseline', 'device_reboot', 'collection_failed', 'cpu', 'memory', 'storage', 'filesystem_read_only'];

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
		`last_start` int(10) unsigned NOT NULL default '0',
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
		`event_id` char(64) default NULL,
		`email` varchar(255) NOT NULL default '',
		PRIMARY KEY (`id`),
		UNIQUE KEY `event_id` (`event_id`),
		INDEX `state_poller` (`state`, `poller_id`, `id`),
		INDEX `alarm_id` (`alarm_id`, `id`))
		ENGINE=InnoDB
		COMMENT='Alarm transitions waiting for or done with delivery';");

	// For tables created before the index existed.
	if (!db_index_exists('plugin_hmib_alarm_outbox', 'alarm_id')) {
		db_execute('ALTER TABLE `plugin_hmib_alarm_outbox` ADD INDEX `alarm_id` (`alarm_id`, `id`)');
	}

	// The event's id, so that a delivery sent up twice is stored once.
	api_plugin_db_add_column('hmib', 'plugin_hmib_alarm_outbox', ['name' => 'event_id', 'type' => 'char(64)', 'NULL' => true]);

	// The addresses a row was emailed to, so the rest of its episode goes there too.
	api_plugin_db_add_column('hmib', 'plugin_hmib_alarm_outbox', ['name' => 'email', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '']);

	// When the newest process of a restart alarm started, as it can be gone at the next collection.
	api_plugin_db_add_column('hmib', 'plugin_hmib_alarms', ['name' => 'last_start', 'type' => 'int(10) unsigned', 'NULL' => false, 'default' => '0', 'after' => 'first_raised']);

	// The index goes last: while it is missing, an interrupted fill is done again.
	if (!db_index_exists('plugin_hmib_alarm_outbox', 'event_id')) {
		// Every payload starts with {"event_id":" and then the id.
		db_execute('UPDATE IGNORE plugin_hmib_alarm_outbox SET event_id = SUBSTRING(payload, 14, 64) WHERE event_id IS NULL');
		db_execute('ALTER TABLE `plugin_hmib_alarm_outbox` ADD UNIQUE KEY `event_id` (`event_id`)');
	}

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
 * Applies one sample to an alarm, writing any transition to the outbox. The
 * Device's collector (hmib_host_collector()) sends a raise; the rest of an
 * episode goes to the collector that sent its raise.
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
	if ($want !== null && !in_array($want, HMIB_ALARM_SEVERITIES, true)) {
		cacti_log('ERROR: Unknown alarm severity ' . $want . ' for ' . hmib_alarm_key((int) $host['id'], $kind, $subject), false, 'HMIB');

		return null;
	}

	return hmib_alarm_write($host, $kind, $subject, $want !== null, $detail, function (array $row) use ($want, $raise_after): array {
		$result = hmib_alarm_decide($row, $want, $raise_after);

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
 * @param array    $detail  summary, details, metric, value, threshold, rule_name, and last_start to store.
 * @param callable $change  Given the row, returns transition, streak, status and severity.
 *
 * @return string|null The transition written, or null.
 */
function hmib_alarm_write(array $host, string $kind, string $subject, bool $create, array $detail, callable $change): ?string {
	$host_id = (int) $host['id'];
	$subject = hmib_alarm_subject($subject);
	$key     = hmib_alarm_key($host_id, $kind, $subject);
	$now     = time();

	// START TRANSACTION would silently commit the caller's transaction.
	if (hmib_alarm_in_transaction()) {
		cacti_log('ERROR: Alarm ' . $key . ' not stored: called inside a transaction', false, 'HMIB');

		return null;
	}

	// Read before the transaction, as it can ask the database.
	$collector = hmib_host_collector((int) ($host['poller_id'] ?? 1));

	// Logged, so that core reconnects an idle connection. Nothing after it is:
	// core would also retry a statement outside the transaction once that is lost.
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
			[$key, $host_id, $kind, $subject], false);
	}

	$row        = $ok ? db_fetch_row_prepared('SELECT * FROM plugin_hmib_alarms WHERE alarm_key = ? FOR UPDATE', [$key], false) : false;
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

		if (isset($detail['last_start'])) {
			$sql .= ', last_start = ?';
			$params[] = $detail['last_start'];
		}

		if ($transition !== null) {
			$sql .= ', last_changed = FROM_UNIXTIME(?)';
			$params[] = $now;
		}

		if ($transition === 'raised') {
			$sql .= ', first_raised = FROM_UNIXTIME(?), suppressed = 0, raise_delivered = 0';
			$params[] = $now;
		} elseif ($transition === 'occurrence') {
			// Each occurrence is delivered alone: the badge is that of the latest.
			$sql .= ', suppressed = 0';
		}

		$params[] = $row['id'];
		$ok       = db_execute_prepared($sql . ' WHERE id = ?', $params, false) && hmib_sync_note('alarm', (int) $row['id']);

		if ($ok && $transition !== null) {
			// Alarm Manager keeps an alarm's state on the collector that sent its
			// raise, so the rest of the episode is sent there too, in order.
			if ($transition === 'updated' || $transition === 'recovered') {
				$owner     = db_fetch_cell_prepared("SELECT poller_id FROM plugin_hmib_alarm_outbox
					WHERE alarm_id = ? AND transition = 'raised'
					ORDER BY id DESC
					LIMIT 1", [$row['id']], '', false);
				$collector = (int) $owner > 0 ? (int) $owner : $collector;
			}
			$alarm     = ['episode' => $episode, 'sequence' => $sequence, 'severity' => $next['severity']] + $row;
			$event     = hmib_alarm_event($alarm, $transition, $host, ['summary' => $summary] + $detail, $collector, $now);

			$ok = db_execute_prepared('INSERT INTO plugin_hmib_alarm_outbox
				(alarm_id, host_id, poller_id, transition, payload, created, updated, event_id)
				VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), ?)',
				[$row['id'], $host_id, $collector, $transition, json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE), $now, $now, $event['event_id']], false)
				&& hmib_sync_note('delivery', (int) db_fetch_insert_id());
		}
	}

	if ($ok && db_execute('COMMIT', false)) {
		return $transition;
	}

	$error = db_error();

	db_execute('ROLLBACK', false);
	cacti_log('ERROR: Unable to store alarm ' . $key . ': ' . $error, false, 'HMIB');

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
 * removed or threshold alerting moves to thold. Only alarms of the Devices this
 * poller collects are closed.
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

	$sql_where .= ' AND ' . hmib_alarm_writer_sql($sql_params);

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

/**
 * Recovers the open alarms of devices that have been removed from Cacti,
 * including the devices of remotes that core only marks deleted until its
 * maintenance purges them. A remote leaves alarms without a host row to the
 * main poller: cut off, it may not have received the row yet.
 *
 * Opens and commits its own transactions; must not be called inside one.
 *
 * @return int The number of alarms recovered.
 */
function hmib_alarms_close_removed(): int {
	$removed = hmib_is_main() ? "(h.id IS NULL OR h.deleted = 'on')" : "h.deleted = 'on'";

	$gone = db_fetch_assoc("SELECT DISTINCT a.host_id
		FROM plugin_hmib_alarms AS a
		LEFT JOIN host AS h ON h.id = a.host_id
		WHERE a.status = 'raised' AND $removed");

	$closed = 0;

	foreach ($gone ?: [] as $row) {
		$closed += hmib_alarms_close(HMIB_ALARM_KINDS, __('device removed', 'hmib'), (int) $row['host_id']);
	}

	return $closed;
}

/**
 * Emails one alarm event with the mail settings of Cacti. Each address gets its own
 * mail and one that is accepted is enough: a retry because of one refused address
 * would send the others the same mail again and again.
 *
 * @param array  $event The event, as hmib_alarm_event() builds it.
 * @param string $to    The addresses, separated by commas.
 *
 * @return array{status: string, error: string} As Alarm Manager answers.
 */
function hmib_alarm_email(array $event, string $to): array {
	$recovered = $event['transition'] === 'recovered';
	$subject   = $recovered ? __('Host MIB recovered: %s', $event['summary'], 'hmib') : __('Host MIB %s: %s', $event['severity'], $event['summary'], 'hmib');
	$body      = implode("\n", array_filter([
		$event['summary'],
		$event['details'],
		__('Device: %s (%s)', $event['device']['description'], $event['device']['hostname'], 'hmib'),
		$recovered ? __('Status: recovered', 'hmib') : __('Severity: %s', $event['severity'], 'hmib'),
		__('Time: %s', date('Y-m-d H:i:s', strtotime($event['occurred_at'])), 'hmib'),
	], fn (string $line): bool => $line !== '')) . "\n";
	$sent  = false;
	$error = '';

	foreach (array_filter(array_map('trim', explode(',', $to))) as $address) {
		$result = (string) send_mail($address, '', $subject, $body);
		$sent   = $sent || $result === '';
		$error  = $result !== '' ? $result : $error;
	}

	return ['status' => $sent ? 'accepted' : 'failed', 'error' => $error];
}

/**
 * Sends this poller's pending outbox rows to Alarm Manager, in order. Rows that
 * maint suppresses are not sent; a suppressed alarm still open when its
 * maintenance ends is re-armed so the next evaluation raises it again. A run
 * that handled any row logs its counts. Alarms of a watch rule with notifications
 * off are not sent, except the recovery of one that was sent before. While Alarm
 * Manager is not enabled they are emailed instead, to the addresses of the watch rule
 * or else those of the settings, when there are any; the rest
 * of an emailed episode is emailed too, to the addresses it was first emailed to.
 *
 * Alarm Manager refuses submissions made inside a transaction, so this must not
 * be called inside one.
 *
 * @param int           $poller_id This poller; only its rows are sent.
 * @param callable|null $submit    Given the event, returns Alarm Manager's envelope.
 * @param callable|null $in_maint  Given a host id, whether it is in maintenance;
 *                                 by default maint's is_device_in_maintenance hook.
 *
 * @return array{delivered: int, suppressed: int, skipped: int, failed: int, retry: int}
 */
function hmib_alarms_dispatch(int $poller_id, ?callable $submit = null, ?callable $in_maint = null): array {
	$counts = ['delivered' => 0, 'suppressed' => 0, 'skipped' => 0, 'failed' => 0, 'retry' => 0];

	if (hmib_alarm_in_transaction()) {
		cacti_log('ERROR: Alarms not delivered: called inside a transaction', false, 'HMIB');

		return $counts;
	}

	$submit = $submit ?? fn (array $event) => api_plugin_hook_function('alarmmanager_submit', ['contract_version' => 1, 'status' => 'unhandled', 'event' => $event]);

	// On a remote, maint was checked in the main database; Alarm Manager keeps its tables in the local one.
	if (!hmib_is_main()) {
		$send   = $submit;
		$submit = function (array $event) use ($send) {
			hmib_remote_use_local_db();

			try {
				return $send($event);
			} finally {
				hmib_remote_restore_main_db();
			}
		};
	}

	if ($in_maint === null) {
		// maint 1.3 and 2.x answer this hook; core includes the file they register for it.
		$in_maint = function (int $host_id): bool {
			global $hmib_maint_warned;

			if (!api_plugin_is_enabled('maint')) {
				return false;
			}

			$answer = api_plugin_hook_function('is_device_in_maintenance', $host_id);

			// Unanswered, the hook hands the host id back.
			if (!is_bool($answer) && empty($hmib_maint_warned)) {
				cacti_log('WARNING: maint is enabled but answers no is_device_in_maintenance check: alarms are not suppressed', false, 'HMIB');
				$hmib_maint_warned = true;
			}

			return $answer === true;
		};
	}

	// Read pending events and their notification settings together. A muted
	// rule can be deleted as soon as its pending raises have been skipped.
	$rows = db_fetch_assoc_prepared("SELECT o.*, w.notify, w.email
		FROM (
			SELECT id, alarm_id, host_id, transition, payload, attempts, UNIX_TIMESTAMP(created) AS created_ts
			FROM plugin_hmib_alarm_outbox
			WHERE state = 'pending' AND poller_id = ?
			ORDER BY id
			LIMIT 500
		) AS o
		LEFT JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id
		LEFT JOIN plugin_hmib_watch AS w ON a.subject = w.id
			AND a.kind IN ('process_missing', 'process_restart', 'memory_growth', 'memory_sustained', 'memory_repeated', 'memory_rapid', 'memory_baseline')
		ORDER BY o.id", [$poller_id]);

	if ($rows === false) {
		return $counts;
	}

	$enabled = api_plugin_is_enabled('alarmmanager');
	$default = trim((string) read_config_option('hmib_alert_email'));
	$no_mail = [];
	$waiting = [];
	$note    = function (string $entity, $id): void {
		if (!hmib_sync_note($entity, (int) $id)) {
			cacti_log('WARNING: Change of ' . $entity . ' ' . $id . ' not noted for the main server: ' . db_error(), false, 'HMIB');
		}
	};

	foreach ($rows as $row) {
		// Alarm Manager drops a sequence at or below the last one it saw for a
		// key, so nothing may overtake a row that is waiting for a retry.
		if (isset($waiting[$row['alarm_id']])) {
			continue;
		}

		$event    = json_decode($row['payload'], true);
		$label    = ($event['alarm_key'] ?? 'row ' . $row['id']) . ' ' . $row['transition'];
		$attempts = (int) $row['attempts'];
		$error    = '';

		// An update or recovery follows its raise: suppressed only if that was.
		if ($row['transition'] === 'recovered' || $row['transition'] === 'updated') {
			$raised = db_fetch_row_prepared("SELECT id, state, email FROM plugin_hmib_alarm_outbox
				WHERE alarm_id = ? AND transition = 'raised' AND id < ?
				ORDER BY id DESC
				LIMIT 1", [$row['alarm_id'], $row['id']]);
		} else {
			$raised = [];
		}

		$raise = $raised['state'] ?? '';

		// The row that first sent the alarm: its raise or an update after it. Empty when none did.
		$first = in_array($raise, ['delivered', 'emailed'], true) ? $raised : [];

		if ($raise !== '' && $raise !== 'suppressed' && !$first) {
			$first = db_fetch_row_prepared("SELECT state, email FROM plugin_hmib_alarm_outbox
				WHERE alarm_id = ? AND transition = 'updated' AND state IN ('delivered', 'emailed') AND id > ? AND id < ?
				ORDER BY id
				LIMIT 1", [$row['alarm_id'], $raised['id'], $row['id']]);
		}

		// An empty result means no delivery. A failed read leaves the destination unknown.
		if ($raised === false || $first === false) {
			$waiting[$row['alarm_id']] = true;
			$counts['retry']++;

			continue;
		}

		// How the alarm was first sent, 'delivered' or 'emailed'; empty when it was not.
		$channel = (string) ($first['state'] ?? '');
		$quiet   = ($row['notify'] ?? 'on') === '';

		// An emailed episode stays with its addresses, also once its rule is deleted or has others.
		$email = $channel === 'emailed' && ($first['email'] ?? '') !== '' ? $first['email'] : (($row['email'] ?? '') ?: $default);

		// A recovery is sent only when the alarm was. Without its raise on record that is unknown, so it is sent.
		if ($row['transition'] === 'recovered' && ($quiet || $raise !== '')) {
			$quiet = $channel === '';
		}

		// What Alarm Manager has open stays with it, also while it is disabled for an upgrade.
		$by_email = $email !== '' && ($channel === 'emailed' || (!$enabled && $channel !== 'delivered'));

		if ($raise === 'suppressed' || ($row['transition'] !== 'recovered' && $in_maint((int) $row['host_id']))) {
			$state = 'suppressed';
		} elseif ($quiet) {
			$state = 'skipped';
		} elseif (!$enabled && $channel === 'delivered' && $row['transition'] === 'recovered' && time() - (int) $row['created_ts'] < 86400) {
			// Alarm Manager has this alarm open: wait for it to come back.
			$state = 'pending';
		} elseif ($by_email && isset($no_mail[$email])) {
			// one failure a run for the same addresses: each can take the whole timeout of the mail server
			if (time() - (int) $row['created_ts'] < 86400) {
				$waiting[$row['alarm_id']] = true;

				continue;
			}

			$state = 'failed';
			$error = $no_mail[$email];
		} elseif (!$enabled && !$by_email) {
			$state = 'skipped';
			cacti_log('HMIB: Alarm Manager is not enabled, not sending ' . $label, false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
		} else {
			$attempts++;

			try {
				$result = is_array($event) ? ($by_email ? hmib_alarm_email($event, $email) : $submit($event)) : ['error' => 'invalid_payload'];
			} catch (Throwable $e) {
				$result = ['error' => $e->getMessage()];
			}

			$status = is_array($result) ? (string) ($result['status'] ?? 'failed') : 'failed';

			if ($status === 'accepted' || $status === 'already_accepted') {
				$state = $by_email ? 'emailed' : 'delivered';
			} else {
				$error = mb_strcut((string) ($result['error'] ?? $status), 0, 255);

				if ($by_email) {
					$no_mail[$email] = $error;
				}

				// Alarm Manager will never accept these, however often they are sent.
				$permanent = in_array($error, ['invalid_event', 'event_identity_conflict', 'invalid_payload'], true);
				$state     = $permanent || time() - (int) $row['created_ts'] >= 86400 ? 'failed' : 'pending';
			}
		}

		if ($state === 'failed') {
			cacti_log('HMIB: alarm delivery failed for ' . $label . ' after ' . $attempts . ' attempts: ' . $error, false, 'HMIB');
		} elseif ($state === 'pending') {
			$waiting[$row['alarm_id']] = true;
		}

		$counts[['pending' => 'retry', 'emailed' => 'delivered'][$state] ?? $state]++;

		db_execute_prepared('UPDATE plugin_hmib_alarm_outbox SET state = ?, attempts = ?, last_error = ?, email = ?, updated = NOW() WHERE id = ?',
			[$state, $attempts, $error, $state === 'emailed' ? $email : '', $row['id']]);

		if ($state !== 'pending') {
			$note('delivery', $row['id']);
		}

		// The episode keeps a late row from marking a newer raise of the alarm.
		$flag = $state === 'suppressed' ? 'suppressed' : (in_array($state, ['delivered', 'emailed'], true) && $row['transition'] !== 'recovered' ? 'raise_delivered' : '');

		if ($flag !== '') {
			db_execute_prepared("UPDATE plugin_hmib_alarms SET $flag = 1 WHERE id = ? AND episode = ?",
				[$row['alarm_id'], (int) ($event['episode_id'] ?? 0)]);
			$note('alarm', $row['alarm_id']);
		}
	}

	// Still failing after maintenance: clear it, unsent, so it raises again.
	// Owned by whoever sends its rows, which is not always host.poller_id.
	$held = db_fetch_assoc_prepared("SELECT a.id, a.host_id
		FROM plugin_hmib_alarms AS a
		WHERE a.status = 'raised' AND a.suppressed = 1 AND a.raise_delivered = 0
		AND EXISTS (SELECT 1 FROM plugin_hmib_alarm_outbox AS o WHERE o.alarm_id = a.id AND o.poller_id = ?)", [$poller_id]);

	foreach ($held ?: [] as $alarm) {
		if (!$in_maint((int) $alarm['host_id'])) {
			db_execute_prepared("UPDATE plugin_hmib_alarms SET status = 'cleared'
				WHERE id = ? AND status = 'raised' AND suppressed = 1 AND raise_delivered = 0", [$alarm['id']]);
			$note('alarm', $alarm['id']);
		}
	}

	if (array_sum($counts) > 0) {
		cacti_log(vsprintf('HMIB: Alarm delivery for Data Collector %d: %d delivered, %d suppressed, %d skipped, %d failed, %d to retry',
			[$poller_id, ...array_values($counts)]), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
	}

	return $counts;
}

/**
 * Fails the pending rows only a remote poller can send, once they are a day
 * old and that poller no longer runs Host MIB: Alarm Manager refuses an event
 * from any other collector, so nothing else can deliver them. Logged once per
 * poller.
 *
 * @return int The number of rows failed.
 */
function hmib_alarms_fail_orphans(): int {
	$pollers = db_fetch_assoc("SELECT DISTINCT poller_id
		FROM plugin_hmib_alarm_outbox
		WHERE state = 'pending' AND poller_id > 1 AND created < NOW() - INTERVAL 1 DAY");

	$failed = 0;

	foreach ($pollers ?: [] as $row) {
		$poller_id = (int) $row['poller_id'];

		if (hmib_remote_active($poller_id)) {
			continue;
		}

		db_execute_prepared("UPDATE plugin_hmib_alarm_outbox
			SET state = 'failed', last_error = 'collector_inactive', updated = NOW()
			WHERE state = 'pending' AND poller_id = ? AND created < NOW() - INTERVAL 1 DAY", [$poller_id]);

		$rows    = db_affected_rows();
		$failed += $rows;

		cacti_log(sprintf('HMIB: %d alarm events for Data Collector %d failed: it has not run Host MIB for a day', $rows, $poller_id), false, 'HMIB');
	}

	return $failed;
}

/**
 * Deletes finished outbox rows older than the retention. Alarm rows are never
 * deleted. Raises and updates are kept while their alarm is open or has rows still
 * to send: the dispatcher reads from them where the alarm was sent.
 *
 * @param int $days Days to keep; 0 keeps them all.
 *
 * @return void
 */
function hmib_alarms_prune(int $days): void {
	if ($days > 0) {
		db_execute_prepared("DELETE o FROM plugin_hmib_alarm_outbox AS o
			LEFT JOIN plugin_hmib_alarms AS a
			ON a.id = o.alarm_id AND a.status = 'raised' AND o.transition IN ('raised', 'updated')
			LEFT JOIN plugin_hmib_alarm_outbox AS p
			ON p.alarm_id = o.alarm_id AND p.state = 'pending' AND o.transition IN ('raised', 'updated')
			WHERE o.state IN ('delivered', 'emailed', 'suppressed', 'skipped', 'failed')
			AND o.updated < NOW() - INTERVAL ? DAY
			AND a.id IS NULL AND p.id IS NULL", [$days]);
	}
}

/**
 * Everything alarm related that follows one Device's collection, called once at
 * its end. Not called for a Poll Now.
 *
 * Must not be called inside a transaction.
 *
 * @param array                 $host     The host row.
 * @param array<string, string> $outcomes collector => 'ok'|'empty'|'failed', of the collectors run this cycle.
 *
 * @return void
 */
function hmib_alarms_after_collection(array $host, array $outcomes): void {
	hmib_alarms_evaluate_collection($host, $outcomes);
	hmib_alarms_evaluate_thresholds($host, $outcomes);
	hmib_alarms_evaluate_filesystems($host, $outcomes);
	hmib_watch_memory_evaluate($host, $outcomes);
}

/**
 * Raises 'filesystem_read_only' (major) for a mount that turned read-only after
 * it was seen writable, as a disk error or a full journal makes the kernel do.
 * It recovers when the mount is writable again and closes when the mount is
 * gone. A mount read-only from the start never raises. Runs after a storage
 * collection, which walks the filesystems, of a Device that is up.
 *
 * Must not be called inside a transaction.
 *
 * @param array                 $host     The host row: id, status, hostname, description, poller_id,
 *                                        and the hmib_fs_outcome collect_hrStorage() set.
 * @param array<string, string> $outcomes collector => 'ok'|'empty'|'failed', of the collectors run this cycle.
 *
 * @return void
 */
function hmib_alarms_evaluate_filesystems(array $host, array $outcomes): void {
	if ((int) ($host['status'] ?? 0) !== 3 || !isset($outcomes['hrStorage'])) {
		return;
	}

	$host_id = (int) $host['id'];

	// The stored mounts of a read that failed could recover or close an alarm falsely.
	if (!in_array($host['hmib_fs_outcome'] ?? 'failed', ['ok', 'empty'], true)) {
		cacti_log('WARNING: Device[' . $host_id . '] filesystems not evaluated: their collection failed', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	$mounts = db_fetch_assoc_prepared('SELECT mountPoint, access, ro_since FROM plugin_hmib_hrFS WHERE host_id = ?', [$host_id]);
	$open   = db_fetch_assoc_prepared("SELECT subject FROM plugin_hmib_alarms WHERE host_id = ? AND kind = 'filesystem_read_only' AND status = 'raised'", [$host_id]);

	// Without both, a mount could be recovered or closed falsely.
	if (!is_array($mounts) || !is_array($open)) {
		cacti_log('WARNING: Device[' . $host_id . '] filesystems not evaluated: unable to read them or their open alarms', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	$open = array_flip(array_map('strval', array_column($open, 'subject')));
	$seen = [];

	foreach ($mounts as $mount) {
		// A mount without a path has no alarm of its own to raise.
		if ($mount['mountPoint'] === '') {
			continue;
		}

		$subject = hmib_alarm_subject($mount['mountPoint']);

		// An open alarm stays while the mount is read-only, though another mount
		// that took its index cleared the date.
		$read_only = $mount['ro_since'] !== null || ((int) $mount['access'] === 2 && isset($open[$subject]));

		// One alarm per path: a path mounted twice is read-only while either mount is.
		if (!isset($seen[$subject]) || ($read_only && !$seen[$subject]['read_only'])) {
			$seen[$subject] = ['read_only' => $read_only] + $mount;
		}
	}

	foreach ($seen as $subject => $mount) {
		if (!$mount['read_only'] && !isset($open[$subject])) {
			continue;
		}

		hmib_alarm_apply($host, 'filesystem_read_only', $mount['mountPoint'], $mount['read_only'] ? 'major' : null, [
			'summary' => $mount['read_only'] ? __('%s: %s turned read-only', $host['description'], $mount['mountPoint'], 'hmib') : __('%s: %s is writable again', $host['description'], $mount['mountPoint'], 'hmib'),
			'metric'  => 'filesystem_access',
			'value'   => (int) $mount['access'],
		]);
	}

	foreach (array_keys(array_diff_key($open, $seen)) as $subject) {
		hmib_alarms_close(['filesystem_read_only'], __('no longer reported', 'hmib'), $host_id, (string) $subject);
	}
}

/**
 * Native CPU, memory and storage alarms from the rows just collected, while
 * thold mode is off. A metric whose levels are both 0 raises nothing; CPU
 * raises on the second collection in a row at or over a level.
 *
 * Must not be called inside a transaction.
 *
 * @param array                 $host     The host row: id, status, hostname, description, poller_id.
 * @param array<string, string> $outcomes collector => 'ok'|'empty'|'failed', of the collectors run this cycle.
 *
 * @return void
 */
function hmib_alarms_evaluate_thresholds(array $host, array $outcomes): void {
	// The same guards as for collection failures.
	if ((int) ($host['status'] ?? 0) !== 3 || hmib_threshold_mode() !== 'native') {
		return;
	}

	$host_id = (int) $host['id'];
	$failed  = [];
	$samples = []; // metric => subject => [percent, label]

	$rows = db_fetch_assoc_prepared("SELECT kind, subject, status
		FROM plugin_hmib_alarms
		WHERE host_id = ?
		AND (status = 'raised' OR streak > 0)
		AND kind IN ('cpu', 'memory', 'storage')",
		[$host_id]);

	// Without the open alarms nothing can be recovered.
	if (!is_array($rows)) {
		cacti_log('WARNING: Device[' . $host_id . '] thresholds not evaluated: unable to read its open alarms', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return;
	}

	$open = []; // raised
	$live = []; // raised, or counting towards a raise

	foreach ($rows as $row) {
		$live[$row['kind']][(string) $row['subject']] = true;

		if ($row['status'] === 'raised') {
			$open[$row['kind']][] = (string) $row['subject'];
		}
	}

	if (($outcomes['hrProcessor'] ?? '') === 'ok') {
		$cpus = db_fetch_assoc_prepared('SELECT `load` FROM plugin_hmib_hrProcessor WHERE host_id = ?', [$host_id]);

		if (is_array($cpus)) {
			$samples['cpu'] = cacti_sizeof($cpus) ? ['' => [array_sum(array_column($cpus, 'load')) / cacti_sizeof($cpus), __('CPU', 'hmib')]] : [];
		} else {
			$failed[] = 'CPU';
		}
	}

	if (($outcomes['hrStorage'] ?? '') === 'ok') {
		$volumes = db_fetch_assoc_prepared('SELECT `index`, type, description, size, used, allocationUnits
			FROM plugin_hmib_hrStorage
			WHERE host_id = ?',
			[$host_id]);

		if (is_array($volumes)) {
			// A row, not a cell: a failed read is false, a missing row []. Read as 0, a
			// failure would size the RAM from the largest row (a kernel zone on bsnmpd).
			$ram = db_fetch_row_prepared('SELECT hrMemorySize FROM plugin_hmib_hrSystem WHERE host_id = ?', [$host_id]);

			if (is_array($ram)) {
				$memory            = hmib_memory_used_percent($volumes, (float) ($ram['hrMemorySize'] ?? 0) * 1024);
				$samples['memory'] = $memory === null ? [] : ['' => [$memory, __('Memory', 'hmib')]];
			} else {
				$failed[] = 'memory';
			}

			$samples['storage'] = [];

			foreach (hmib_storage_candidates($volumes, hmib_storage_ignore_pattern()) as $volume) {
				$percent = hmib_storage_percent($volume);

				if ($percent !== null) {
					$samples['storage'][$volume['index']] = [$percent, __('Storage %s', $volume['description'], 'hmib')];
				}
			}
		} else {
			$failed[] = 'storage';
		}
	}

	if (cacti_sizeof($failed)) {
		cacti_log('WARNING: Device[' . $host_id . '] ' . implode(' and ', $failed) . ' thresholds not evaluated: unable to read the collected rows', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
	}

	foreach (['cpu' => 'hrProcessor', 'memory' => 'hrStorage', 'storage' => 'hrStorage'] as $metric => $collector) {
		$levels = hmib_threshold_levels($metric);
		$raised = $open[$metric] ?? [];

		if ($levels['warning'] <= 0 && $levels['critical'] <= 0) {
			if ($raised) {
				hmib_alarms_close([$metric], __('no threshold is set', 'hmib'), $host_id);
			}

			continue;
		}

		if (!isset($samples[$metric])) {
			// A collector that is disabled would leave its alarms open for good.
			if ($raised && !isset($outcomes[$collector]) && hmib_alarms_collector_applies($host_id, $collector) === false) {
				hmib_alarms_close([$metric], __('collector no longer checked', 'hmib'), $host_id);
			}

			continue;
		}

		// A level that is off is not mentioned.
		$on = array_filter($levels, function (float $level): bool {
			return $level > 0;
		});
		$text = [];

		if (isset($on['warning'])) {
			$text[] = __('warning %s', sprintf('%.1f%%', $on['warning']), 'hmib');
		}

		if (isset($on['critical'])) {
			$text[] = __('critical %s', sprintf('%.1f%%', $on['critical']), 'hmib');
		}

		$seen = [];

		foreach ($samples[$metric] as $subject => $sample) {
			[$percent, $label] = $sample;

			$subject = (string) $subject;
			$seen[]  = $subject;
			$want    = hmib_threshold_severity($percent, $metric);

			// Healthy and no row to change: no transaction needed.
			if ($want === null && !isset($live[$metric][$subject])) {
				continue;
			}

			// One CPU mean per collection flaps: CPU raises on the second in a row.
			hmib_alarm_apply($host, $metric, $subject, $want, [
				'summary'   => __('%s at %s on %s (%s)', $label, sprintf('%.1f%%', $percent), $host['description'], implode(', ', $text), 'hmib'),
				'metric'    => $metric . '_percent',
				'value'     => round($percent, 2),
				// the level crossed, or for a recovery the lowest one that is on
				'threshold' => $want === null ? min($on) : $levels[$want],
			], $metric === 'cpu' ? 2 : 1);
		}

		foreach (array_diff($raised, $seen) as $subject) {
			hmib_alarms_close([$metric], __('no longer reported or monitored', 'hmib'), $host_id, $subject);
		}
	}
}

/**
 * Closes the native threshold alarms while thold is enabled. Called on every
 * master run of every poller, not only when the mode changes: a worker that
 * read the mode just before thold was enabled can still raise afterwards. The
 * thold templates, thresholds and lists are the main poller's.
 *
 * Must not be called inside a transaction.
 *
 * @return void
 */
function hmib_threshold_mode_sync(): void {
	if (hmib_threshold_mode() === 'thold') {
		hmib_alarms_close(HMIB_THRESHOLD_KINDS, __('threshold alerting moved to thold', 'hmib'));

		if (hmib_is_main()) {
			hmib_thold_templates_import();
			hmib_thold_create_missing();
			hmib_thold_lists_sync();
		}
	}
}

/**
 * Raises 'collection_failed' when a collector an alarm depends on keeps failing
 * while Cacti shows the Device as up, and recovers it on the next 'ok'. An open
 * alarm of a collector that is no longer checked is closed.
 *
 * Must not be called inside a transaction.
 *
 * @param array                 $host     The host row: id, status, hostname, description, poller_id.
 * @param array<string, string> $outcomes collector => 'ok'|'empty'|'failed', of the collectors run this cycle.
 *
 * @return void
 */
function hmib_alarms_evaluate_collection(array $host, array $outcomes): void {
	// Down Devices are left to thold and monitor.
	if ((int) ($host['status'] ?? 0) !== 3) {
		return;
	}

	$raise_after = read_config_option('hmib_alert_collection_failures');
	$raise_after = is_numeric($raise_after) && $raise_after >= 1 ? (int) $raise_after : 3;
	$collectors  = hmib_collectors();
	$host_id     = (int) $host['id'];

	// The rows raised or counting towards a raise. False is a failed query.
	$rows = db_fetch_assoc_prepared("SELECT subject, status
		FROM plugin_hmib_alarms
		WHERE host_id = ?
		AND kind = 'collection_failed'
		AND (status = 'raised' OR streak > 0)",
		[$host_id]);
	$live = is_array($rows) ? array_column($rows, 'status', 'subject') : null;

	// Such a collector may never run again, so this goes by the open alarms.
	// hrSystem is always checked.
	foreach ($live ?? [] as $subject => $status) {
		$subject = (string) $subject;

		if ($status === 'raised' && $subject !== 'hrSystem' && hmib_alarms_collector_applies($host_id, $subject) === false) {
			hmib_alarms_close(['collection_failed'], __('collector no longer checked', 'hmib'), $host_id, $subject);
		}
	}

	foreach (array_intersect_key($outcomes, array_flip(['hrSystem', 'hrSWRun', 'hrSWRunPerf', 'hrStorage', 'hrProcessor'])) as $collector => $outcome) {
		// An empty system group is an SNMP answer without Host Resources: neither
		// a failure nor a recovery. An empty table is a failure.
		if ($collector === 'hrSystem' && $outcome === 'empty') {
			continue;
		}

		$failed = $outcome !== 'ok';

		// Healthy and no row to change: no transaction needed.
		if (!$failed && $live !== null && !isset($live[$collector])) {
			continue;
		}

		if ($failed) {
			if ($collector !== 'hrSystem' && !hmib_alarms_collector_applies($host_id, $collector)) {
				continue;
			}

			$summary = __('%s: SNMP collection of %s keeps failing', $host['description'], $collectors[$collector]['label'], 'hmib');
		} else {
			$summary = __('%s: SNMP collection of %s succeeded', $host['description'], $collectors[$collector]['label'], 'hmib');
		}

		hmib_alarm_apply($host, 'collection_failed', $collector, $failed ? 'major' : null, [
			'summary'   => $summary,
			'metric'    => 'collection_status',
			'value'     => $outcome,
			'threshold' => $raise_after,
		], $raise_after);
	}
}

/**
 * Whether a table collector still matters for a Device: it is enabled for its OS
 * type, and hrSWRun has a watch rule, hrSWRunPerf one with a memory condition, or
 * the others have native thresholds.
 *
 * @param int    $host_id   The Cacti host id.
 * @param string $collector hrSWRun, hrSWRunPerf, hrStorage or hrProcessor.
 *
 * @return bool|null Null when that cannot be read, so nothing is written.
 */
function hmib_alarms_collector_applies(int $host_id, string $collector): ?bool {
	// A row, not a cell, so that a failure differs from no row.
	$type_row = db_fetch_row_prepared('SELECT hrst.*, hrs.host_type
		FROM plugin_hmib_hrSystem AS hrs
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrs.host_type = hrst.id
		WHERE hrs.host_id = ?',
		[$host_id]);

	if (!is_array($type_row)) {
		return null;
	}

	if (hmib_collector_frequency($collector, $type_row) <= 0) {
		return false;
	}

	if ($collector !== 'hrSWRun' && $collector !== 'hrSWRunPerf') {
		return hmib_threshold_mode() === 'native';
	}

	$rules = hmib_watch_rules_for_host($host_id, (int) ($type_row['host_type'] ?? 0));

	if (!is_array($rules)) {
		return null;
	}

	return cacti_sizeof($collector === 'hrSWRun' ? $rules : array_filter($rules, 'hmib_watch_memory_kinds')) > 0;
}
