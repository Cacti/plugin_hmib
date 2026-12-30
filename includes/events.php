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
 * Process events: when a long-running process starts, stops or restarts on a
 * Device, worked out by comparing each running-process collection with the
 * one before it.
 *
 * A Device runs many short-lived processes (cron jobs, shells, pollers) that
 * come and go between two collections; reporting those would bury the
 * services that matter. So a process name is only tracked once it is "up":
 * one of its process ids was seen in two collections in a row. Then:
 *
 *   stop     an up process has no instance any more
 *   restart  an up process still runs, but none of its process ids survived
 *   start    a process becomes up after not being up, unless it was already
 *            running when hmib first looked at the Device
 *   reboot   most up processes stopped or restarted at once; recorded as one
 *            event instead of one per process
 *
 * Stop and restart events carry how long the process had been up, which is
 * what shows an unstable service.
 */

require_once(__DIR__ . '/remote_sync.php');

// A reboot is assumed when at least this many up processes...
const HMIB_EVENTS_REBOOT_MIN = 5;

// ...and at least this share of them stopped or restarted in one collection.
const HMIB_EVENTS_REBOOT_SHARE = 0.8;

/**
 * Creates the event and state tables when they do not exist yet, and makes the
 * names of an older state table bytes: as text, names that differ in case, accents
 * or trailing spaces are one key to the database, which then refused the state.
 * Called on install, on upgrade, at the start of every main poller run and for the
 * local tables of a remote, so a source update that keeps the version number still
 * gets them.
 *
 * @return void
 */
function hmib_process_events_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWRun_events` (
		`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		`host_id` int(10) unsigned NOT NULL,
		`name` varchar(64) NOT NULL default '',
		`event` varchar(10) NOT NULL default '',
		`instances_before` int(10) unsigned NOT NULL default '0',
		`instances_after` int(10) unsigned NOT NULL default '0',
		`up_seconds` int(10) unsigned default NULL,
		`time` timestamp NOT NULL default CURRENT_TIMESTAMP,
		PRIMARY KEY (`id`),
		INDEX `host_time` (`host_id`, `time`),
		INDEX `name_time` (`name`, `time`),
		INDEX `time` (`time`))
		ENGINE=InnoDB
		COMMENT='Start, stop, restart and reboot events of long-running processes';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWRun_state` (
		`host_id` int(10) unsigned NOT NULL,
		`name` varbinary(64) NOT NULL,
		`pids` text NOT NULL,
		`up` tinyint(3) unsigned NOT NULL default '0',
		`since` int(10) unsigned NOT NULL default '0',
		`is_new` tinyint(3) unsigned NOT NULL default '0',
		PRIMARY KEY (`host_id`, `name`))
		ENGINE=InnoDB
		COMMENT='Process ids of each process name at the last collection, for process events';");

	// Asked directly, as core caches what it knows of a table's columns.
	$name = db_fetch_row("SHOW COLUMNS FROM `plugin_hmib_hrSWRun_state` WHERE Field = 'name'");

	if (str_starts_with($name['Type'] ?? '', 'varchar')) {
		db_execute('ALTER TABLE `plugin_hmib_hrSWRun_state` MODIFY `name` varbinary(64) NOT NULL');
	}
}

/**
 * Works out the process events between the stored state of a Device and the
 * processes it runs now. Pure: no database access, so the rules can be tested.
 *
 * @param array<string, array{pids: int[], up: bool, since: int, new: bool}> $state
 *        The state after the previous collection, keyed by process name.
 *        Empty on the first collection of the Device.
 * @param array<string, int[]> $current The process ids running now, by name.
 * @param int                  $now     The time of this collection.
 *
 * @return array{events: array<int, array{name: string, event: string, before: int, after: int, up_seconds: ?int}>, state: array}
 */
function hmib_process_events_diff(array $state, array $current, int $now): array {
	$baseline  = !cacti_sizeof($state);
	$events    = [];
	$new_state = [];
	$up_before = 0;
	$went_down = 0;

	foreach (array_unique(array_merge(array_keys($state), array_keys($current))) as $name) {
		$name  = (string) $name;
		$entry = $state[$name] ?? ['pids' => [], 'up' => false, 'since' => 0, 'new' => !$baseline];
		$prev  = $entry['pids'];
		$cur   = $current[$name] ?? [];

		$survived = cacti_sizeof(array_intersect($prev, $cur)) > 0;
		$up_for   = $entry['since'] > 0 ? max(0, $now - $entry['since']) : null;

		if ($entry['up']) {
			$up_before++;

			if (!cacti_sizeof($cur)) {
				$events[] = ['name' => $name, 'event' => 'stop', 'before' => count($prev), 'after' => 0, 'up_seconds' => $up_for];
				$went_down++;

				// Coming back later is a start.
				continue;
			}

			if (!$survived) {
				$events[] = ['name' => $name, 'event' => 'restart', 'before' => count($prev), 'after' => count($cur), 'up_seconds' => $up_for];
				$went_down++;

				$new_state[$name] = ['pids' => $cur, 'up' => true, 'since' => $now, 'new' => true];

				continue;
			}

			$new_state[$name] = ['pids' => $cur, 'up' => true, 'since' => $entry['since'], 'new' => $entry['new']];

			continue;
		}

		if (!cacti_sizeof($cur)) {
			// A short-lived process that ended; nothing to remember.
			continue;
		}

		if ($survived) {
			// Up from now on. Processes already running when hmib first looked
			// at the Device become up quietly.
			if ($entry['new']) {
				$events[] = ['name' => $name, 'event' => 'start', 'before' => count($prev), 'after' => count($cur), 'up_seconds' => null];
			}

			$new_state[$name] = ['pids' => $cur, 'up' => true, 'since' => $entry['since'] ?: $now, 'new' => $entry['new']];

			continue;
		}

		$new_state[$name] = ['pids' => $cur, 'up' => false, 'since' => $now, 'new' => $entry['new']];
	}

	if ($up_before >= HMIB_EVENTS_REBOOT_MIN && $went_down >= HMIB_EVENTS_REBOOT_SHARE * $up_before) {
		$events = [['name' => '', 'event' => 'reboot', 'before' => $up_before, 'after' => $up_before - $went_down, 'up_seconds' => null]];
	}

	return ['events' => $events, 'state' => $new_state];
}

/**
 * Compares the running processes just collected for a Device with the stored
 * state, records the events and stores the new state. Called by the poller
 * after a running-process collection that returned rows.
 *
 * On a cut-off run all of it is stored, with its notes for the main server, or
 * none: then the next collection finds the changes again. Such a run opens and
 * commits its own transaction, so do not call this inside one.
 *
 * @param int      $host_id The Cacti host id.
 * @param int|null $now     The time of the collection; now when omitted.
 *
 * @return array<int, array{name: string, event: string, before: int, after: int, up_seconds: ?int}> The events recorded.
 */
function hmib_track_process_events(int $host_id, ?int $now = null): array {
	$now = $now ?? time();

	$state_rows = db_fetch_assoc_prepared('SELECT name, pids, up, since, is_new
		FROM plugin_hmib_hrSWRun_state
		WHERE host_id = ?',
		[$host_id]);

	$process_rows = db_fetch_assoc_prepared("SELECT name, `index`
		FROM plugin_hmib_hrSWRun
		WHERE host_id = ?
		AND name != ''
		AND name != 'System Idle Process'",
		[$host_id]);

	// False is a failed query: read as rows it would fake stops or a reboot.
	if (!is_array($state_rows) || !is_array($process_rows)) {
		cacti_log('WARNING: Process events of Device[' . $host_id . '] not recorded: a database read failed', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

		return [];
	}

	$state = [];

	foreach ($state_rows as $row) {
		$state[(string) $row['name']] = [
			'pids'  => hmib_process_events_pids((string) $row['pids']),
			'up'    => (bool) $row['up'],
			'since' => (int) $row['since'],
			'new'   => (bool) $row['is_new'],
		];
	}

	$current = [];

	// By the name as it is stored, so that names equal in their first 64 bytes are one process.
	foreach ($process_rows as $row) {
		$current[substr((string) $row['name'], 0, 64)][] = (int) $row['index'];
	}

	// An empty answer is an agent problem (see collection health), not every
	// process stopping.
	if (!cacti_sizeof($current)) {
		return [];
	}

	$result = hmib_process_events_diff($state, $current, $now);

	// Connected, core logs a failed statement and the others still run; $ok says
	// whether all of them worked. Cut off, nothing runs after a failure, and core
	// does not log it: it would also retry it, outside the transaction the server
	// has rolled back.
	$connected = !hmib_is_cut_off();
	$ok        = $connected || db_execute('START TRANSACTION');

	foreach ($result['events'] as $event) {
		$ok = ($connected || $ok) && db_execute_prepared('INSERT INTO plugin_hmib_hrSWRun_events
			(host_id, name, event, instances_before, instances_after, up_seconds, time)
			VALUES (?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?))',
			[$host_id, $event['name'], $event['event'], $event['before'], $event['after'], $event['up_seconds'], $now], $connected)
			&& hmib_sync_note('event', (int) db_fetch_insert_id()) && $ok;
	}

	$ok = ($connected || $ok) && db_execute_prepared('DELETE FROM plugin_hmib_hrSWRun_state WHERE host_id = ?', [$host_id], $connected) && $ok;

	$rows = [];

	foreach ($result['state'] as $name => $entry) {
		$rows[] = ['host_id' => $host_id, 'name' => (string) $name, 'pids' => implode(',', $entry['pids']), 'up' => $entry['up'] ? 1 : 0, 'since' => $entry['since'], 'is_new' => $entry['new'] ? 1 : 0];
	}

	// Keep each statement a reasonable size on Devices with many processes.
	foreach (array_chunk($rows, 200) as $chunk) {
		$ok = ($connected || $ok) && db_execute_prepared('INSERT INTO plugin_hmib_hrSWRun_state
			(host_id, name, pids, up, since, is_new)
			VALUES ' . implode(', ', array_fill(0, cacti_sizeof($chunk), '(?, ?, ?, ?, ?, ?)')), array_merge(...array_map('array_values', $chunk)), $connected) && $ok;
	}

	if (!$connected && !($ok && hmib_sync_note('baseline', $host_id) && db_execute('COMMIT', false))) {
		$error = db_error();

		db_execute('ROLLBACK', false);
		cacti_log('WARNING: Process events of Device[' . $host_id . '] not recorded, the next collection finds them again: ' . $error, false, 'HMIB');

		return [];
	}

	// A cut-off run has to find a reboot again: its alert would wait on main for the link.
	if ($connected && $ok && !in_array('reboot', array_column($result['events'], 'event'), true)) {
		hmib_sync_process_state($host_id, $rows);
	}

	return $result['events'];
}

/**
 * Parses a stored comma-separated list of process ids.
 *
 * @param string $pids The stored list.
 *
 * @return int[]
 */
function hmib_process_events_pids(string $pids): array {
	if ($pids === '') {
		return [];
	}

	return array_map('intval', explode(',', $pids));
}

/**
 * The event types with their label and shared pill class, in display order.
 *
 * @return array<string, array{label: string, class: string}>
 */
function hmib_process_event_types(): array {
	return [
		'restart' => ['label' => __('Restart', 'hmib'), 'class' => 'ccPill--warn'],
		'stop'    => ['label' => __('Stop', 'hmib'),    'class' => 'ccPill--down'],
		'start'   => ['label' => __('Start', 'hmib'),   'class' => 'ccPill--up'],
		'reboot'  => ['label' => __('Reboot', 'hmib'),  'class' => 'ccPill--none'],
	];
}

/**
 * The pill HTML of an event type.
 *
 * @param string     $event An event type.
 * @param array|null $types The event types, as hmib_process_event_types() gives them; null for those.
 *
 * @return string
 */
function hmib_process_event_pill(string $event, ?array $types = null): string {
	$types ??= hmib_process_event_types();
	$type    = $types[$event] ?? ['label' => $event, 'class' => 'ccPill--none'];

	return '<span class="ccPill ' . $type['class'] . '">' . html_escape($type['label']) . '</span>';
}

/**
 * A duration in seconds as '3d 4h', '5h 12m' or '7m', for how long a process
 * had been up.
 *
 * @param int|null $seconds The duration, or null when unknown.
 *
 * @return string
 */
function hmib_process_event_duration(?int $seconds): string {
	if ($seconds === null) {
		return '-';
	}

	$days    = intdiv($seconds, 86400);
	$hours   = intdiv($seconds % 86400, 3600);
	$minutes = intdiv($seconds % 3600, 60);

	if ($days > 0) {
		return $days . 'd ' . $hours . 'h';
	}

	if ($hours > 0) {
		return $hours . 'h ' . $minutes . 'm';
	}

	return max(1, $minutes) . 'm';
}

/**
 * Creates the table of the software installed, upgraded or removed on each
 * Device, as found by comparing one installed-software collection with the one
 * before it. Called on install, upgrade and every poller run.
 *
 * @return void
 */
function hmib_software_events_setup(): void {
	// Asked first, as api_plugin_db_table_create() compares the columns of an existing table on every call.
	if (hmib_sync_table_exists('plugin_hmib_hrSWInstalled_events', false)) {
		return;
	}

	api_plugin_db_table_create('hmib', 'plugin_hmib_hrSWInstalled_events', [
		'columns' => [
			['name' => 'id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true],
			['name' => 'host_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false],
			['name' => 'name', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''],
			['name' => 'previous', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''],
			['name' => 'event', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''],
			['name' => 'time', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'],
		],
		'primary' => 'id',
		'keys'    => [
			['name' => 'host_time', 'columns' => ['host_id', 'time']],
			['name' => 'time', 'columns' => ['time']],
		],
		'type'    => 'InnoDB',
		'comment' => 'Software installed, upgraded or removed on each Device',
	]);
}

/**
 * The software changes between two lists of installed names. A Debian package
 * name carries its version and architecture (name_version_arch), so a removed
 * and an installed name of one package and architecture are one upgrade. The
 * installs and upgrades come in the order of the new list, then the removals.
 *
 * @param string[] $before The names installed before.
 * @param string[] $after  The names installed now.
 *
 * @return array<int, array{event: string, name: string, previous: string}>
 */
function hmib_software_events_diff(array $before, array $after): array {
	// shortcut: a downgrade also shows as an upgrade; compare the versions if users report it.
	$package = fn (string $name): string => preg_match('/^([^_]+)_[^_]+_([^_]+)$/', $name, $match) ? $match[1] . '_' . $match[2] : "\0" . $name;
	$removed = [];
	$events  = [];

	foreach (array_diff(array_unique($before), $after) as $name) {
		$removed[$package($name)][] = $name;
	}

	foreach (array_diff(array_unique($after), $before) as $name) {
		$key      = $package($name);
		$previous = empty($removed[$key]) ? '' : array_shift($removed[$key]);
		$events[] = ['event' => $previous !== '' ? 'upgraded' : 'installed', 'name' => $name, 'previous' => $previous];
	}

	foreach (array_merge([], ...array_values($removed)) as $name) {
		$events[] = ['event' => 'removed', 'name' => $name, 'previous' => ''];
	}

	return $events;
}

/**
 * Stores the software changes of a Device since the names it had installed
 * before its latest installed-software collection.
 *
 * @param int      $host_id The Device.
 * @param string[] $before  The names installed before that collection.
 *
 * @return void
 */
function hmib_record_software_events(int $host_id, array $before): void {
	$after = db_fetch_assoc_prepared('SELECT name FROM plugin_hmib_hrSWInstalled WHERE host_id = ?', [$host_id]);

	if (!is_array($after)) {
		return;
	}

	$params = [];

	foreach (hmib_software_events_diff($before, array_column($after, 'name')) as $event) {
		array_push($params, $host_id, $event['name'], $event['previous'], $event['event']);
	}

	if (cacti_sizeof($params)) {
		db_execute_prepared('INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, previous, event) VALUES '
			. implode(', ', array_fill(0, cacti_sizeof($params) / 4, '(?, ?, ?, ?)')), $params);
	}
}

/**
 * The software change types with their label and shared pill class, in
 * display order, in the form of hmib_process_event_types().
 *
 * @return array<string, array{label: string, class: string}>
 */
function hmib_software_event_types(): array {
	return [
		'installed' => ['label' => __('Installed', 'hmib'), 'class' => 'ccPill--up'],
		'upgraded'  => ['label' => __('Upgraded', 'hmib'),  'class' => 'ccPill--warn'],
		'removed'   => ['label' => __('Removed', 'hmib'),   'class' => 'ccPill--down'],
	];
}

/**
 * The table of a Software Changes card, newest first. An upgraded package has
 * the name it had before as its title.
 *
 * @param array $events  The changes: name, previous, event, time and, with $devices, description.
 * @param bool  $devices Whether to show the Device of each change.
 *
 * @return string
 */
function hmib_software_changes_table(array $events, bool $devices): string {
	$html = '<table class="hmibDashTable"><thead><tr><th class="hmibDashSortable">' . __esc('Time', 'hmib') . '</th>'
		. ($devices ? '<th class="hmibDashSortable">' . __esc('Device', 'hmib') . '</th>' : '')
		. '<th class="hmibDashSortable">' . __esc('Package', 'hmib') . '</th><th class="hmibDashSortable">' . __esc('Change', 'hmib') . '</th></tr></thead><tbody>';

	foreach ($events as $event) {
		$html .= '<tr><td>' . html_escape((string) $event['time']) . '</td>'
			. ($devices ? '<td>' . html_escape((string) $event['description']) . '</td>' : '')
			. '<td' . ($event['previous'] !== '' ? ' title="' . html_escape($event['previous']) . '"' : '') . '>' . html_escape($event['name']) . '</td>'
			. '<td>' . hmib_process_event_pill($event['event'], hmib_software_event_types()) . '</td></tr>';
	}

	if (!cacti_sizeof($events)) {
		$html .= '<tr class="hmibDashEmptyRow"><td colspan="' . ($devices ? 4 : 3) . '" class="ccEmpty">' . __esc('No software was installed, upgraded or removed.', 'hmib') . '</td></tr>';
	}

	return $html . '</tbody></table>';
}
