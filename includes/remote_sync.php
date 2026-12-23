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
 * A remote Data Collector's local copy of the plugin: its tables, the sync
 * outbox that lists what it changed while it was cut off from the main server
 * and has not sent there yet, the configuration the main server sends it to
 * keep collecting with, and the state of its own Devices, which it copies on
 * every run that reaches the main server.
 */

/**
 * Creates the plugin's tables, and the sync outbox, in this remote's local
 * database, then points Cacti's default database back at the server it was on.
 *
 * @return void
 */
function hmib_remote_tables(): void {
	global $config;

	// The setup reads settings, which on the local server are not main's.
	$settings = $config['config_options_array'] ?? [];
	$was_main = hmib_remote_switch_db(false);

	try {
		hmib_tables_create();
		hmib_sync_setup();
	} finally {
		hmib_remote_switch_db($was_main);
		$config['config_options_array'] = $settings;
	}
}

/**
 * Creates the sync outbox when this remote's local database lacks it: one row
 * per alarm or process event changed while cut off, however often it changed.
 * The main server never has this table. Call with the local database as the
 * default one.
 *
 * @return void
 */
function hmib_sync_setup(): void {
	global $local_db_cnn_id;

	// Asked first, as api_plugin_db_table_create() compares the columns of an
	// existing table on every call. Asked of the local connection itself, as
	// core keeps its answer for the default one across a switch.
	if (hmib_sync_table_exists('plugin_hmib_sync_outbox', $local_db_cnn_id)) {
		return;
	}

	api_plugin_db_table_create('hmib', 'plugin_hmib_sync_outbox', [
		'columns' => [
			['name' => 'id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true],
			['name' => 'entity', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''],
			['name' => 'entity_id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0'],
			['name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'],
		],
		'primary'     => 'id',
		'unique_keys' => [
			['name' => 'entity', 'columns' => ['entity', 'entity_id']],
		],
		'type'        => 'InnoDB',
		'comment'     => 'Changes made while cut off, waiting to go to the main server',
	]);
}

/**
 * Whether a table exists, asked uncached: core keeps the answers of
 * db_table_exists(), in older versions by table name only, so it cannot tell
 * the tables of two servers apart.
 *
 * @param string $table The table's name.
 * @param mixed  $cnn   The connection to ask; a falsy value asks the default one.
 *
 * @return bool False also when the question fails.
 */
function hmib_sync_table_exists(string $table, $cnn): bool {
	return (string) db_fetch_cell_prepared('SHOW TABLES LIKE ?', [addcslashes($table, '\\_%')], '', false, $cnn) !== '';
}

/**
 * The rows of one query, for a copy.
 *
 * @param string $sql    The query.
 * @param array  $params The bound values.
 * @param bool   $log    Whether core logs, and retries, a failure; false inside a transaction.
 * @param mixed  $cnn    The connection; a falsy value reads from the default one.
 *
 * @return array
 *
 * @throws RuntimeException When the read fails: an empty copy sent to a remote
 *                          would close every alarm its watch rules hold open.
 */
function hmib_sync_rows(string $sql, array $params = [], bool $log = true, $cnn = false): array {
	$rows = db_fetch_assoc_prepared($sql, $params, $log, $cnn);

	if ($rows === false) {
		throw new RuntimeException('failed read: ' . db_error() . ': ' . $sql);
	}

	return $rows;
}

/**
 * The configuration a remote needs to collect while it is cut off.
 *
 * @param int $poller_id The remote poller.
 *
 * @return array{tables: array<string, array>, settings: array, digest: string}
 *         Every row to send, by table, the settings a cut-off run reads, and a
 *         digest of both.
 *
 * @throws RuntimeException When a read fails.
 */
function hmib_sync_config(int $poller_id): array {
	$tables = [
		'plugin_hmib_types'         => hmib_sync_rows('SELECT * FROM plugin_hmib_types ORDER BY id'),
		'plugin_hmib_hrSystemTypes' => hmib_sync_rows('SELECT * FROM plugin_hmib_hrSystemTypes ORDER BY id'),
		'plugin_hmib_watch'         => hmib_sync_rows('SELECT * FROM plugin_hmib_watch ORDER BY id'),
	];

	if (api_plugin_is_enabled('maint')) {
		// Type 1 is a Device; host 0 is every Device.
		$scope = "type = 1 AND (host = 0 OR host IN (SELECT id FROM host WHERE poller_id = ? AND deleted = ''))";

		$tables['plugin_maint_hosts']     = hmib_sync_rows("SELECT * FROM plugin_maint_hosts WHERE $scope ORDER BY schedule, host", [$poller_id]);
		$tables['plugin_maint_schedules'] = hmib_sync_rows("SELECT * FROM plugin_maint_schedules
			WHERE id IN (SELECT schedule FROM plugin_maint_hosts WHERE $scope)
			ORDER BY id", [$poller_id]);
	}

	// Sent too: core does not always copy settings before it calls the hook.
	$settings = hmib_sync_rows("SELECT name, value FROM settings
		WHERE name IN ('hmib_instance_uuid', 'hmib_remote_collection', 'hmib_enabled', 'hmib_autodiscovery', 'hmib_concurrent_processes', 'hmib_events_retention_days')
		OR name LIKE 'hmib\_alert\_%'
		OR name LIKE 'hmib\_%\_freq'
		ORDER BY name");

	return ['tables' => $tables, 'settings' => $settings, 'digest' => hash('sha256', serialize([$tables, $settings]))];
}

/**
 * Makes one of maint's tables in a remote's local database, from the main
 * server's definition, when it is missing or its columns differ. The latter
 * commits at once, so the remote's copy is first marked as not to be used.
 *
 * @param string $table     The table.
 * @param PDO    $cnn       The remote's local database.
 * @param int    $poller_id The remote poller.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_maint_table(string $table, PDO $cnn, int $poller_id): void {
	if (hmib_sync_table_exists($table, $cnn)) {
		$main   = db_fetch_assoc("SHOW COLUMNS FROM `$table`");
		$remote = db_fetch_assoc("SHOW COLUMNS FROM `$table`", true, $cnn);

		if ($main === false || $remote === false) {
			throw new RuntimeException('unable to read the columns of ' . $table);
		}

		// MySQL 8.0.19 and later report int where MariaDB reports int(11).
		$types = fn (array $columns): array => preg_replace('/int\(\d+\)/', 'int', array_column($columns, 'Type', 'Field'));

		if ($types($main) === $types($remote)) {
			return;
		}

		// A cut-off run refuses a copy without this, and main asks for a new one.
		if (!db_execute("DELETE FROM settings WHERE name = 'hmib_remote_config'", true, $cnn)) {
			throw new RuntimeException('unable to set the old copy aside for ' . $table);
		}

		set_config_option('hmib_remote_sent_' . $poller_id, '');

		if (!db_execute("DROP TABLE `$table`", true, $cnn)) {
			throw new RuntimeException('unable to drop ' . $table);
		}
	}

	$create = db_fetch_row("SHOW CREATE TABLE `$table`")['Create Table'] ?? '';

	// The remote's server may not know main's collation.
	if ($create === '' || !db_execute(preg_replace('/\s+(COLLATE[ =]\w+|AUTO_INCREMENT=\d+)/i', '', $create), true, $cnn)) {
		throw new RuntimeException('unable to create ' . $table);
	}
}

/**
 * Replaces a copy in a remote's local database, all of it or nothing.
 *
 * @param array<string, array> $tables      Every row to hold, by table.
 * @param array                $settings    The settings to store, as name and value rows.
 * @param PDO                  $cnn         The remote's local database.
 * @param bool                 $keep_unsent Whether to refuse while the sync outbox
 *                                          there lists changes not sent yet.
 *
 * @return void
 *
 * @throws RuntimeException When it refuses or a statement fails; the previous copy stays.
 */
function hmib_sync_write(array $tables, array $settings, PDO $cnn, bool $keep_unsent = false): void {
	// Not logged: core would retry a deadlocked statement after the server has rolled back.
	$run = function (string $sql, array $params = []) use ($cnn): void {
		if (!db_execute_prepared($sql, $params, false, $cnn)) {
			throw new RuntimeException('failed statement: ' . strtok($sql, '(') . ': ' . db_error());
		}
	};

	$insert = function (string $verb, string $table, array $rows) use ($run): void {
		foreach (array_chunk($rows, 200) as $chunk) {
			$columns = array_keys($chunk[0]);
			$values  = '(' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ')';

			$run("$verb INTO `$table` (`" . implode('`, `', $columns) . '`) VALUES ' . implode(', ', array_fill(0, cacti_sizeof($chunk), $values)),
				array_merge(...array_map('array_values', $chunk)));
		}
	};

	$run('START TRANSACTION');

	try {
		// Locked, so that a collector left over from a cut-off run cannot add a change meanwhile.
		if ($keep_unsent && cacti_sizeof(hmib_sync_rows('SELECT id FROM plugin_hmib_sync_outbox LIMIT 1 FOR UPDATE', [], false, $cnn))) {
			throw new RuntimeException('changes made while cut off are not sent yet');
		}

		foreach ($tables as $table => $rows) {
			// Not TRUNCATE, which commits.
			$run("DELETE FROM `$table`");
			$insert('INSERT', $table, $rows);
		}

		$insert('REPLACE', 'settings', $settings);
		$run('COMMIT');
	} catch (Throwable $e) {
		db_execute('ROLLBACK', false, $cnn);

		throw $e;
	}
}

/**
 * Replicate_out hook: core has copied a remote's Devices, and usually its
 * settings, to that remote, so the plugin adds its configuration. Never stops core's run.
 *
 * @param mixed $data Core's remote_poller_id, rcnn_id and class.
 *
 * @return mixed $data, unchanged.
 */
function hmib_replicate_out(mixed $data): mixed {
	$poller_id = (int) ($data['remote_poller_id'] ?? 0);
	$cnn       = $data['rcnn_id'] ?? null;

	if (!hmib_is_main() || !hmib_remote_collection() || ($data['class'] ?? '') !== 'all' || $poller_id <= 1 || !$cnn instanceof PDO) {
		return $data;
	}

	try {
		// The remote makes these on its first run with remote collection on.
		foreach (['plugin_hmib_types', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch'] as $table) {
			if (!hmib_sync_table_exists($table, $cnn)) {
				return $data;
			}
		}

		$config = hmib_sync_config($poller_id);

		// Before the transaction: schema statements commit.
		foreach (preg_grep('/^plugin_maint_/', array_keys($config['tables'])) as $table) {
			hmib_sync_maint_table($table, $cnn, $poller_id);
		}

		hmib_sync_write($config['tables'], [...$config['settings'], ['name' => 'hmib_remote_config', 'value' => $config['digest']]], $cnn);
		set_config_option('hmib_remote_sent_' . $poller_id, $config['digest']);
	} catch (Throwable $e) {
		cacti_log('ERROR: Unable to send the Host MIB configuration to Data Collector ' . $poller_id . ': ' . $e->getMessage(), false, 'HMIB');
	}

	return $data;
}

/**
 * The main server's check, once per run: asks core to replicate to each remote
 * whose configuration changed since it was last delivered. One that is still
 * undelivered is asked for again after 300 seconds, as each request makes core
 * copy everything.
 *
 * @return void
 */
function hmib_sync_request(): void {
	try {
		foreach (hmib_active_remotes() as $poller_id) {
			$digest = hmib_sync_config($poller_id)['digest'];

			if ($digest === read_config_option('hmib_remote_sent_' . $poller_id, true)) {
				continue;
			}

			[$asked, $time] = explode(':', (string) read_config_option('hmib_remote_asked_' . $poller_id, true)) + ['', 0];

			if ($asked === $digest && (int) $time > time() - 300) {
				continue;
			}

			if (db_execute_prepared("UPDATE poller SET requires_sync = 'on' WHERE id = ?", [$poller_id])) {
				set_config_option('hmib_remote_asked_' . $poller_id, $digest . ':' . time());
			}
		}
	} catch (Throwable $e) {
		cacti_log('ERROR: Unable to check the configuration of the remote Data Collectors: ' . $e->getMessage(), false, 'HMIB');
	}
}

/**
 * Runs $work with the session of each connection on UTC, so that a time read on
 * one server and written on the other stays the same moment.
 *
 * @param array    $connections The connections.
 * @param callable $work        What to run.
 *
 * @return mixed What $work returns.
 *
 * @throws RuntimeException When a session's time zone cannot be read or set.
 */
function hmib_sync_in_utc(array $connections, callable $work): mixed {
	$zones = [];

	try {
		foreach ($connections as $i => $cnn) {
			$zone = db_fetch_cell('SELECT @@session.time_zone', '', false, $cnn);

			if (!$zone) {
				throw new RuntimeException('unable to read a time zone: ' . db_error());
			}

			$zones[$i] = $zone;

			if (!db_execute("SET time_zone = '+00:00'", false, $cnn)) {
				throw new RuntimeException('unable to set a time zone: ' . db_error());
			}
		}

		return $work();
	} finally {
		foreach ($zones as $i => $zone) {
			db_execute_prepared('SET time_zone = ?', [$zone], false, $connections[$i]);
		}
	}
}

/**
 * What this remote needs from the main server to go on with its own Devices
 * while cut off, all read as of one moment.
 *
 * @param mixed $cnn The connection to the main server.
 *
 * @return array{tables: array<string, array>, settings: array} Every row to hold,
 *         by table, and the settings that go with them.
 *
 * @throws RuntimeException When a read fails.
 */
function hmib_sync_state($cnn): array {
	$own    = "host_id IN (SELECT id FROM host WHERE poller_id = ? AND deleted = '')";
	$params = [hmib_poller_id()];
	$tables = [];

	if (!db_execute('START TRANSACTION WITH CONSISTENT SNAPSHOT', false, $cnn)) {
		throw new RuntimeException('unable to start reading: ' . db_error());
	}

	try {
		foreach (['plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_collector_status', 'plugin_hmib_alarms'] as $table) {
			$tables[$table] = hmib_sync_rows("SELECT * FROM $table WHERE $own", $params, false, $cnn);
		}

		// Of each alarm that is open or has a row to send, the rows from the raise
		// its oldest pending row follows, or from its latest raise: the sender
		// looks up there who owns the alarm and whether the raise was suppressed.
		$tables['plugin_hmib_alarm_outbox'] = hmib_sync_rows("SELECT o.*
			FROM plugin_hmib_alarm_outbox AS o
			INNER JOIN (
				SELECT a.id, COALESCE(MAX(r.id), p.id) AS first_id
				FROM plugin_hmib_alarms AS a
				LEFT JOIN (
					SELECT alarm_id, MIN(id) AS id
					FROM plugin_hmib_alarm_outbox
					WHERE state = 'pending'
					GROUP BY alarm_id
				) AS p ON p.alarm_id = a.id
				LEFT JOIN plugin_hmib_alarm_outbox AS r
				ON r.alarm_id = a.id AND r.transition = 'raised' AND r.id <= COALESCE(p.id, r.id)
				WHERE a.$own AND (a.status = 'raised' OR p.id IS NOT NULL)
				GROUP BY a.id, p.id
			) AS s ON s.id = o.alarm_id AND o.id >= s.first_id
			ORDER BY o.id", $params, false, $cnn);

		$settings   = hmib_sync_rows("SELECT name, value FROM settings WHERE name = 'hmib_instance_uuid'", [], false, $cnn);
		$settings[] = ['name' => 'hmib_remote_state', 'value' => time()];
	} finally {
		db_execute('COMMIT', false, $cnn);
	}

	return ['tables' => $tables, 'settings' => $settings];
}

/**
 * Copies the state of this remote's own Devices from the main server into its
 * local database, for a run that finds the main server out of reach.
 *
 * Call before the run sends its alarms: if the link drops meanwhile, the next
 * run sends the same events again, not others under their sequence numbers. An
 * alarm written between the copy and the sending, for example by a collector that
 * outlives the wait, is not covered.
 *
 * Call again once alarms were sent: maintenance would suppress a delivered raise
 * that is still pending here, and its recovery with it.
 *
 * @return bool False, with a WARNING, when it failed; the previous copy stays.
 */
function hmib_sync_state_copy(): bool {
	global $local_db_cnn_id, $remote_db_cnn_id;

	try {
		hmib_sync_in_utc([$remote_db_cnn_id, $local_db_cnn_id], function () use ($local_db_cnn_id, $remote_db_cnn_id): void {
			$state = hmib_sync_state($remote_db_cnn_id);

			hmib_sync_write($state['tables'], $state['settings'], $local_db_cnn_id, true);
		});
	} catch (Throwable $e) {
		cacti_log('WARNING: Unable to copy the state of the Devices of Data Collector ' . hmib_poller_id() . ' to its local database, the previous copy stays: ' . $e->getMessage(), false, 'HMIB');

		return false;
	}

	return true;
}
