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
 * Which poller this is, in a distributed Cacti, and remote data collectors:
 * with remote collection on, each one collects its own Devices into the main
 * database; with it off, the main poller collects every Device.
 */

/**
 * This poller's id.
 *
 * @return int
 */
function hmib_poller_id(): int {
	global $config;

	return (int) ($config['poller_id'] ?? 1);
}

/**
 * Whether this is the main poller.
 *
 * @return bool
 */
function hmib_is_main(): bool {
	return hmib_poller_id() === 1;
}

/**
 * Points Cacti's default database at the main server, as include/global.php
 * does for web pages on a remote, so that every db_* call and setting read
 * goes there. Run before anything reads a setting: the settings primed from
 * the local copy are dropped, except this poller's own paths, which core
 * keeps per poller and never replicates.
 *
 * @return bool False on a remote that cannot reach the main server.
 */
function hmib_remote_use_main_db(): bool {
	global $config, $hmib_local_paths;

	if (hmib_is_main()) {
		return true;
	}

	if (($config['connection'] ?? '') !== 'online') {
		return false;
	}

	// The patterns lib/poller.php replicate_out() leaves out of the copy.
	$paths            = db_fetch_assoc("SELECT name, value FROM settings WHERE name LIKE 'path_%' OR name LIKE '%_path'");
	$hmib_local_paths = array_column($paths ?: [], 'value', 'name');

	hmib_remote_switch_db(true);

	$config['config_options_array'] = [];
	hmib_remote_keep_paths();

	return true;
}

/**
 * Puts this remote's own paths, kept by hmib_remote_use_main_db(), back into
 * the settings cache. Core's set_config_option() empties that cache, and a
 * path read again would come from the main server. Call after every setting
 * written on a remote. A no-op on the main poller.
 *
 * @return void
 */
function hmib_remote_keep_paths(): void {
	global $config, $hmib_local_paths;

	if (isset($hmib_local_paths)) {
		// Cacti 1.2.31 and older leave the value just written there, not an empty cache.
		$cache = $config['config_options_array'] ?? [];

		$config['config_options_array'] = $hmib_local_paths + (is_array($cache) ? $cache : []);
	}
}

/**
 * Takes the SQL modes core removes from its sessions off this remote's session on
 * the main server, or one value out of range there would refuse all rows of a
 * collection. Cacti 1.2.31 and older set the mode of the default connection only,
 * the local one, and leave this session on the main server's default.
 *
 * @return void
 */
function hmib_remote_sql_mode(): void {
	// The list of core's db_connect_real().
	$bad_modes = ['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY', 'NO_AUTO_VALUE_ON_ZERO'];
	$modes     = explode(',', (string) db_fetch_cell('SELECT @@sql_mode'));

	db_execute_prepared('SET SESSION sql_mode = ?', [implode(',', array_diff($modes, $bad_modes))]);
}

/**
 * Points Cacti's default database back at this remote's own server, where
 * Alarm Manager keeps its tables. A no-op on the main poller.
 *
 * @return void
 */
function hmib_remote_use_local_db(): void {
	if (!hmib_is_main()) {
		hmib_remote_switch_db(false);
	}
}

/**
 * Undoes hmib_remote_use_local_db(). A no-op on the main poller, and on a
 * remote that is cut off, which stays on its local database.
 *
 * @return void
 */
function hmib_remote_restore_main_db(): void {
	if (!hmib_is_main() && !hmib_is_cut_off()) {
		hmib_remote_switch_db(true);
		hmib_remote_keep_paths();
	}
}

/**
 * Whether this remote collects into its own local database, because the main
 * one is out of reach or does not hold all of its results yet.
 *
 * @return bool
 */
function hmib_is_cut_off(): bool {
	global $hmib_cut_off;

	return (bool) $hmib_cut_off;
}

/**
 * Makes this run a cut-off one: everything after it, settings and paths
 * included, is read from and written to this remote's local database.
 *
 * @return void
 */
function hmib_remote_go_local(): void {
	global $config, $hmib_cut_off;

	hmib_remote_switch_db(false);

	$config['config_options_array'] = [];
	unset($GLOBALS['hmib_local_paths']);

	$hmib_cut_off = true;
}

/**
 * The PHP options for a poller_hmib.php that a remote starts: by default PHP
 * waits a day for a database's answer, so a query whose packets are dropped
 * would hold the remote's run lock until TCP gives up. The limit is above the
 * 60 seconds hmib waits for its setup lock and InnoDB's 50 for a row lock.
 *
 * @return string With a leading space, or '' on the main poller.
 */
function hmib_remote_php_options(): string {
	return hmib_is_main() ? '' : ' -d mysqlnd.net_read_timeout=120';
}

/**
 * Asks whether a connected remote has lost the main server, which costs a round
 * trip until it has. Not logged, as core answers a logged statement on a lost
 * connection by reconnecting, which takes many seconds. Once lost it stays lost
 * for this process, as a new connection would not hold its named locks, and a
 * mark in the local database has hmib_remote_begin() clean up on main what this
 * process, a main run or a worker, cannot.
 *
 * @return bool Always false on the main poller, and on a remote that is cut off.
 */
function hmib_main_lost(): bool {
	global $local_db_cnn_id, $hmib_main_lost;

	if (hmib_is_main() || hmib_is_cut_off()) {
		return false;
	}

	if (!hmib_main_known_lost() && db_fetch_cell('SELECT 1', '', false) === false) {
		$hmib_main_lost = true;

		db_execute_prepared("REPLACE INTO settings (name, value) VALUES ('hmib_remote_lost', ?)", [time()], true, $local_db_cnn_id);
	}

	return hmib_main_known_lost();
}

/**
 * Whether hmib_main_lost() has found the main server lost, without asking
 * again: for the steps that end a run, which must leave its database alone.
 *
 * @return bool
 */
function hmib_main_known_lost(): bool {
	global $hmib_main_lost;

	return (bool) $hmib_main_lost;
}

/**
 * Whether this remote's main run has to stop because it lost the main server,
 * which it logs.
 *
 * @return bool
 */
function hmib_remote_run_lost(): bool {
	if (!hmib_main_lost()) {
		return false;
	}

	cacti_log('WARNING: The main Cacti database went out of reach of Data Collector ' . hmib_poller_id() . ', stopping its Host MIB run', false, 'HMIB');

	return true;
}

/**
 * Sets the fields of Cacti's default database to the main server's
 * ($rdatabase_*) or to config.php's own, the fields include/global.php
 * switches. db_* look their connection up by host, port and database, and
 * global.php has connected both servers, so the switch needs no reconnect.
 *
 * @param bool $main Whether to point at the main server.
 *
 * @return bool Whether it pointed at the main server before.
 */
function hmib_remote_switch_db(bool $main): bool {
	global $hmib_local_db;

	$fields = ['default', 'hostname', 'username', 'password', 'port', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca'];

	$before = [];

	foreach ($fields as $field) {
		$before[$field] = $GLOBALS['database_' . $field] ?? null;
	}

	// config.php's values, saved before the first switch replaces them.
	$hmib_local_db ??= $before;

	foreach ($fields as $field) {
		$GLOBALS['database_' . $field] = $main ? ($GLOBALS['rdatabase_' . $field] ?? null) : $hmib_local_db[$field];
	}

	return $before !== $hmib_local_db;
}

/**
 * Records that this poller runs Host MIB, for hmib_remote_active().
 *
 * @return void
 */
function hmib_poller_heartbeat(): void {
	set_config_option('hmib_poller_heartbeat_' . hmib_poller_id(), time());
	hmib_remote_keep_paths();
}

/**
 * Whether a remote poller is running Host MIB: its main run wrote its
 * heartbeat within the last three poller intervals.
 *
 * @param int $poller_id The remote poller.
 *
 * @return bool
 */
function hmib_remote_active(int $poller_id): bool {
	$interval = (int) read_config_option('poller_interval') ?: 300;

	return (int) read_config_option('hmib_poller_heartbeat_' . $poller_id, true) > time() - 3 * $interval;
}

/**
 * Whether each remote Data Collector collects its own Devices.
 *
 * @return bool
 */
function hmib_remote_collection(): bool {
	return read_config_option('hmib_remote_collection') === 'on';
}

/**
 * The remote pollers that collect their own Devices.
 *
 * @return int[] Poller ids; none while remote collection is off, or on a remote.
 */
function hmib_active_remotes(): array {
	if (!hmib_is_main() || !hmib_remote_collection()) {
		return [];
	}

	$rows = db_fetch_assoc("SELECT id FROM poller WHERE id > 1 AND disabled = ''");

	if ($rows === false) {
		cacti_log('ERROR: Unable to read the Data Collectors, the main server takes the Devices of remotes', false, 'HMIB');

		return [];
	}

	return array_map('intval', array_column($rows, 'id'));
}

/**
 * The poller that collects a Device and sends its alarms' raises.
 *
 * @param int $poller_id The Device's poller.
 *
 * @return int
 */
function hmib_host_collector(int $poller_id): int {
	if (!hmib_is_main()) {
		return hmib_poller_id();
	}

	return in_array($poller_id, hmib_active_remotes(), true) ? $poller_id : 1;
}

/**
 * The WHERE fragment, on the host table, of the Devices this poller collects:
 * a remote its own, the main poller every Device but those of remotes that
 * collect their own. Deleted Devices, which core keeps on a remote until its
 * maintenance purges them, are never collected.
 *
 * @param array $params Reference, the bound values are appended to it.
 *
 * @return string
 */
function hmib_poller_hosts_sql(array &$params): string {
	if (!hmib_is_main()) {
		$params[] = hmib_poller_id();

		return "host.deleted = '' AND host.poller_id = ?";
	}

	$active = hmib_active_remotes();

	if (!cacti_sizeof($active)) {
		return "host.deleted = ''";
	}

	array_push($params, ...$active);

	return "host.deleted = '' AND host.poller_id NOT IN (" . implode(', ', array_fill(0, cacti_sizeof($active), '?')) . ')';
}

/**
 * The WHERE fragment, on the LEFT JOINed host table aliased h, of the alarms
 * this poller may close: those of the Devices it collects, or two servers could
 * reuse an alarm's sequence number. Alarms of missing Devices are the main
 * poller's.
 *
 * @param array $params Reference, the bound values are appended to it.
 *
 * @return string
 */
function hmib_alarm_writer_sql(array &$params): string {
	if (!hmib_is_main()) {
		$params[] = hmib_poller_id();

		return 'h.poller_id = ?';
	}

	$active = hmib_active_remotes();

	if (!cacti_sizeof($active)) {
		return '1 = 1';
	}

	array_push($params, ...$active);

	return '(h.id IS NULL OR h.poller_id NOT IN (' . implode(', ', array_fill(0, cacti_sizeof($active), '?')) . '))';
}

/**
 * The name of a setting each poller keeps for itself in the shared settings
 * table; the main poller keeps the plain name.
 *
 * @param string $name The setting's name on the main poller.
 *
 * @return string
 */
function hmib_poller_setting(string $name): string {
	return hmib_is_main() ? $name : $name . '_' . hmib_poller_id();
}
