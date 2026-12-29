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
 * every run that reaches the main server. From these, each run decides where it
 * collects.
 */

require_once(__DIR__ . '/remote.php');

/**
 * Decides what a main run does, and readies this remote for it: it collects into
 * the main database, or into its own while main is out of reach or lacks what an
 * earlier cut-off run noted.
 *
 * A run that goes on holds a lock on the local connection until its process
 * ends. It keeps all runs of this remote apart: a slow cut-off one would note
 * changes behind the upload of a connected one.
 *
 * @param bool $connected Whether the default connection is the main server's.
 *
 * @return string 'collect', 'deliver' to only send this remote's alarms, or
 *                'stop'. After 'collect', hmib_is_cut_off() says where to.
 */
function hmib_remote_begin(bool $connected): string {
	global $local_db_cnn_id;

	if (hmib_is_main()) {
		return 'collect';
	}

	$skipped = "NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB collection skipped\n";
	$on      = hmib_remote_collection();

	if ($connected && !$on) {
		// A failed read of the setting looks the same.
		if (hmib_main_lost()) {
			print $skipped;

			return 'stop';
		}

		// Main collects these Devices now, so the copy of their state is outdated.
		if (db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'hmib_remote_state'", '', true, $local_db_cnn_id) > 0) {
			db_execute("DELETE FROM settings WHERE name = 'hmib_remote_state'", true, $local_db_cnn_id);
		}

		if (!hmib_remote_unfinished()) {
			return 'stop';
		}
	}

	// Without both it has no Devices or no rules to work from.
	$copied = $on && db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name IN ('hmib_remote_config', 'hmib_remote_state') AND value != ''", '', true, $local_db_cnn_id) == 2;

	if (!$connected && !$copied) {
		print $skipped;

		return 'stop';
	}

	$locked = db_fetch_cell("SELECT GET_LOCK(CONCAT('hmib_remote_run_', DATABASE()), 0)", '', true, $local_db_cnn_id) == 1;

	if ($locked) {
		// The connection sits idle while the workers run, and the lock goes with it.
		db_execute('SET SESSION wait_timeout = ' . HMIB_TASK_TIMEOUT, true, $local_db_cnn_id);

		if ($on) {
			hmib_remote_tables();
		}
	}

	// Whatever follows, Host MIB runs here: main fails the alarms of a remote that is gone.
	if ($connected) {
		hmib_poller_heartbeat();
	}

	if (!$locked || hmib_remote_collectors_left()) {
		print "WARNING: Another Host Mib Collector is still running!  Exiting\n";

		return 'stop';
	}

	if ($connected) {
		hmib_remote_clear_lost();

		if (hmib_sync_table_exists('plugin_hmib_sync_outbox', $local_db_cnn_id) && !hmib_sync_send()) {
			if (!$on) {
				return 'stop';
			}

			if (!$copied) {
				print $skipped;

				return 'stop';
			}

			$connected = false;
		}
	}

	if (!$connected) {
		hmib_remote_go_local();
		print "NOTE: The main Cacti database is not reachable from this Data Collector, Host MIB is collecting into the local database\n";
	}

	return $on ? 'collect' : 'deliver';
}

/**
 * Whether this remote still has work with remote collection off: changes noted
 * while it was cut off, or an alarm on the main server that it has to send or
 * to close, as Alarm Manager keeps an alarm on the collector that sent its raise.
 *
 * @return bool
 */
function hmib_remote_unfinished(): bool {
	global $local_db_cnn_id;

	if (hmib_sync_table_exists('plugin_hmib_sync_outbox', $local_db_cnn_id)
		&& db_fetch_cell('SELECT COUNT(*) FROM plugin_hmib_sync_outbox', '', true, $local_db_cnn_id) > 0) {
		return true;
	}

	// Main makes its table on its first run after an update.
	return hmib_sync_table_exists('plugin_hmib_alarm_outbox', false) && db_fetch_cell_prepared("SELECT EXISTS (
			SELECT 1 FROM plugin_hmib_alarm_outbox
			WHERE state = 'pending' AND poller_id = ?
		) OR EXISTS (
			SELECT 1 FROM plugin_hmib_alarms AS a
			WHERE a.status = 'raised' AND ? = (
				SELECT o.poller_id FROM plugin_hmib_alarm_outbox AS o
				WHERE o.alarm_id = a.id AND o.transition = 'raised'
				ORDER BY o.id DESC
				LIMIT 1
			)
		)", [hmib_poller_id(), hmib_poller_id()]) == 1;
}

/**
 * Whether a collector of a cut-off run is still at work. One older than
 * HMIB_MAX_RUNTIME has died.
 *
 * @return bool
 */
function hmib_remote_collectors_left(): bool {
	global $local_db_cnn_id;

	return hmib_sync_table_exists('plugin_hmib_processes', $local_db_cnn_id)
		&& db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_processes WHERE UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) <= ?', [HMIB_MAX_RUNTIME], '', true, $local_db_cnn_id) > 0;
}

/**
 * Removes what a run or a Poll Now that lost the main server left there: its
 * process rows, which this run would take for running collectors, and the Device
 * locks in the process registry, which would hold those Devices up. Only after
 * such a loss: a Poll Now can own one. It then ends at its next renewal.
 *
 * @return void
 */
function hmib_remote_clear_lost(): void {
	global $local_db_cnn_id;

	if (db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'hmib_remote_lost'", '', true, $local_db_cnn_id) > 0
		&& db_execute_prepared('DELETE FROM plugin_hmib_processes WHERE poller_id = ?', [hmib_poller_id()])
		&& (!hmib_task_registry_ready() || db_execute_prepared("DELETE p FROM processes AS p
			INNER JOIN host AS h ON h.id = p.taskid
			WHERE p.tasktype = 'hmib' AND p.taskname = 'host' AND h.poller_id = ?", [hmib_poller_id()]))) {
		db_execute("DELETE FROM settings WHERE name = 'hmib_remote_lost'", true, $local_db_cnn_id);
	}
}

/**
 * Creates the plugin's tables, and the sync outbox, in this remote's local
 * database, adds the running-process columns an existing table lacks, then
 * points Cacti's default database back at the server it was on.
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
		// Its columns, which an existing table only gets from here.
		hmib_hrswrun_index_setup();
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
		throw new RuntimeException('failed read: ' . db_error() . ': ' . substr($sql, 0, 200));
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
 * Runs one statement of a transaction. Not logged: core would retry a deadlocked
 * one after the server has rolled back.
 *
 * @param string $sql    The statement.
 * @param array  $params The bound values.
 * @param PDO    $cnn    The connection.
 *
 * @return void
 *
 * @throws RuntimeException When it fails.
 */
function hmib_sync_run(string $sql, array $params, PDO $cnn): void {
	if (!db_execute_prepared($sql, $params, false, $cnn)) {
		throw new RuntimeException('failed statement: ' . strtok($sql, '(') . ': ' . db_error());
	}
}

/**
 * Inserts rows in their order, 200 per statement.
 *
 * @param string $verb   INSERT or REPLACE.
 * @param string $table  The table.
 * @param array  $rows   The rows, all with the same columns.
 * @param PDO    $cnn    The connection.
 * @param string $update What to do with a row that exists, as an ON DUPLICATE KEY UPDATE clause.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_insert(string $verb, string $table, array $rows, PDO $cnn, string $update = ''): void {
	foreach (array_chunk($rows, 200) as $chunk) {
		$columns = array_keys($chunk[0]);
		$values  = '(' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ')';

		hmib_sync_run("$verb INTO `$table` (`" . implode('`, `', $columns) . '`) VALUES ' . implode(', ', array_fill(0, cacti_sizeof($chunk), $values)) . $update,
			array_merge(...array_map('array_values', $chunk)), $cnn);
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
	hmib_sync_run('START TRANSACTION', [], $cnn);

	try {
		// Locked, so that a collector left over from a cut-off run cannot add a change meanwhile.
		if ($keep_unsent && cacti_sizeof(hmib_sync_rows('SELECT id FROM plugin_hmib_sync_outbox LIMIT 1 FOR UPDATE', [], false, $cnn))) {
			throw new RuntimeException('changes made while cut off are not sent yet');
		}

		foreach ($tables as $table => $rows) {
			// Not TRUNCATE, which commits.
			hmib_sync_run("DELETE FROM `$table`", [], $cnn);
			hmib_sync_insert('INSERT', $table, $rows, $cnn);
		}

		hmib_sync_insert('REPLACE', 'settings', $settings, $cnn);
		hmib_sync_run('COMMIT', [], $cnn);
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
		// The filesystems hold whether each mount was seen writable, which a read-only alarm needs.
		foreach (['plugin_hmib_hrSystem', 'plugin_hmib_hrSWRun_state', 'plugin_hmib_hrFS', 'plugin_hmib_collector_status', 'plugin_hmib_alarms'] as $table) {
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

/**
 * Copies the process state of one Device, which the main server has just taken,
 * into this remote's local database: when the link drops before the run gets to
 * hmib_sync_state_copy(), the next run would record the same events again. Does
 * nothing on the main poller, with remote collection off or without local tables.
 *
 * @param int   $host_id The Cacti host id.
 * @param array $rows    All process state rows of the Device.
 *
 * @return void A failure is logged; the copy at the end of a run repairs it.
 */
function hmib_sync_process_state(int $host_id, array $rows): void {
	global $local_db_cnn_id;

	if (hmib_is_main() || !hmib_remote_collection() || !hmib_sync_table_exists('plugin_hmib_hrSWRun_state', $local_db_cnn_id)) {
		return;
	}

	try {
		hmib_sync_run('START TRANSACTION', [], $local_db_cnn_id);
		hmib_sync_run('DELETE FROM plugin_hmib_hrSWRun_state WHERE host_id = ?', [$host_id], $local_db_cnn_id);
		hmib_sync_insert('INSERT', 'plugin_hmib_hrSWRun_state', $rows, $local_db_cnn_id);
		hmib_sync_run('COMMIT', [], $local_db_cnn_id);
	} catch (Throwable $e) {
		db_execute('ROLLBACK', false, $local_db_cnn_id);
		cacti_log('WARNING: Unable to copy the process state of Device[' . $host_id . '] to the local database of Data Collector ' . hmib_poller_id() . ', the previous copy stays: ' . $e->getMessage(), false, 'HMIB');
	}
}

/**
 * Notes a change made while cut off, for hmib_sync_send(). Call after the change
 * itself, on the same connection: one noted first could be sent without it.
 *
 * @param string $entity    What changed: alarm, delivery (a row of the alarm
 *                          outbox), event (a process event), baseline (the
 *                          process state of a Device) or mounts (its filesystems).
 * @param int    $entity_id Its local id; the host id for a baseline or mounts.
 *
 * @return bool False when it could not be noted; the caller logs that. True
 *              while connected, when there is nothing to note.
 */
function hmib_sync_note(string $entity, int $entity_id): bool {
	// Not logged by core, which would retry it: the caller may have a transaction open.
	return !hmib_is_cut_off() || db_execute_prepared('INSERT IGNORE INTO plugin_hmib_sync_outbox (entity, entity_id) VALUES (?, ?)', [$entity, $entity_id], false);
}

/**
 * Sends everything this remote noted while it was cut off to the main server,
 * oldest first. Call on a connected run before it collects.
 *
 * @return bool True when nothing is left. False, with a WARNING, when it
 *              failed; what was not sent stays noted for the next run.
 */
function hmib_sync_send(): bool {
	global $local_db_cnn_id, $remote_db_cnn_id;

	try {
		hmib_sync_in_utc([$remote_db_cnn_id, $local_db_cnn_id], function () use ($local_db_cnn_id, $remote_db_cnn_id): void {
			do {
				$sent = hmib_sync_send_batch($local_db_cnn_id, $remote_db_cnn_id);
			} while ($sent);
		});
	} catch (Throwable $e) {
		cacti_log('WARNING: Unable to send all changes made while Data Collector ' . hmib_poller_id() . ' was cut off to the main server, the next run goes on: ' . $e->getMessage(), false, 'HMIB');

		return false;
	}

	return true;
}

/**
 * Sends the 200 oldest changes. They stay noted until the main server has
 * committed them, so a batch can arrive twice, which changes nothing there.
 *
 * @param PDO $local This remote's local database.
 * @param PDO $main  The main server.
 *
 * @return bool False when there was nothing to send.
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_send_batch(PDO $local, PDO $main): bool {
	$batch = hmib_sync_rows('SELECT entity, entity_id FROM plugin_hmib_sync_outbox ORDER BY id LIMIT 200', [], false, $local);

	if (!cacti_sizeof($batch)) {
		return false;
	}

	$marks = fn (array $ids): string => implode(', ', array_fill(0, cacti_sizeof($ids), '?'));
	$read  = fn (string $sql, array $ids): array => cacti_sizeof($ids) ? hmib_sync_rows(sprintf($sql, $marks($ids)), $ids, false, $local) : [];

	try {
		hmib_sync_run('START TRANSACTION', [], $local);

		// A change noted from here on waits until its old note is deleted, or it
		// would be ignored and then lost. That takes a lock in the unique key,
		// where a new note looks for an old one; reading by id locks only the rows.
		$notes = hmib_sync_rows('SELECT id, entity, entity_id
			FROM plugin_hmib_sync_outbox FORCE INDEX (entity)
			WHERE ' . implode(' OR ', array_fill(0, cacti_sizeof($batch), '(entity = ? AND entity_id = ?)')) . '
			FOR UPDATE', array_merge(...array_map('array_values', $batch)), false, $local);

		$ids = ['alarm' => [], 'delivery' => [], 'event' => [], 'baseline' => [], 'mounts' => []];

		foreach ($notes as $note) {
			$ids[$note['entity']][] = $note['entity_id'];
		}

		// Read after the lock, so that they include every change noted before it.
		$deliveries = $read('SELECT o.*
			FROM plugin_hmib_alarm_outbox AS o
			INNER JOIN plugin_hmib_alarms AS a ON a.id = o.alarm_id
			WHERE o.id IN (%s)
			ORDER BY o.id', $ids['delivery']);
		$alarms     = $read('SELECT * FROM plugin_hmib_alarms WHERE id IN (%s)',
			array_values(array_unique([...$ids['alarm'], ...array_column($deliveries, 'alarm_id')])));
		$events     = $read('SELECT host_id, name, event, instances_before, instances_after, up_seconds, time
			FROM plugin_hmib_hrSWRun_events
			WHERE id IN (%s)
			ORDER BY id', $ids['event']);
		$baseline   = hmib_remote_collection() ? $read('SELECT * FROM plugin_hmib_hrSWRun_state WHERE host_id IN (%s)', $ids['baseline']) : [];
		$mounts     = hmib_remote_collection() ? $read('SELECT * FROM plugin_hmib_hrFS WHERE host_id IN (%s)', $ids['mounts']) : [];

		hmib_sync_run('START TRANSACTION', [], $main);
		hmib_sync_send_alarms($alarms, $deliveries, $main);
		hmib_sync_send_events($events, $main);
		hmib_sync_send_baseline($baseline, $main);
		hmib_sync_send_baseline($mounts, $main, 'plugin_hmib_hrFS');
		hmib_sync_run('COMMIT', [], $main);

		foreach (['plugin_hmib_sync_outbox' => array_column($notes, 'id'), 'plugin_hmib_hrSWRun_events' => $ids['event']] as $table => $done) {
			if (cacti_sizeof($done)) {
				hmib_sync_run("DELETE FROM $table WHERE id IN (" . $marks($done) . ')', $done, $local);
			}
		}

		hmib_sync_run('COMMIT', [], $local);
	} catch (Throwable $e) {
		db_execute('ROLLBACK', false, $main);
		db_execute('ROLLBACK', false, $local);

		throw $e;
	}

	return true;
}

/**
 * Stores alarms and rows of the alarm outbox on the main server. Its ids differ:
 * an alarm is found by its key, an outbox row by its event id.
 *
 * @param array $alarms     Alarm rows, those of $deliveries included.
 * @param array $deliveries Alarm outbox rows, in the order they were written.
 * @param PDO   $main       The main server, in a transaction.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_send_alarms(array $alarms, array $deliveries, PDO $main): void {
	if (!cacti_sizeof($alarms)) {
		return;
	}

	// By that index, as a scan of a small table would lock every alarm of main.
	$known = array_column(hmib_sync_rows('SELECT id, alarm_key, episode, sequence, suppressed, raise_delivered
		FROM plugin_hmib_alarms FORCE INDEX (alarm_key)
		WHERE alarm_key IN (' . implode(', ', array_fill(0, cacti_sizeof($alarms), '?')) . ')
		FOR UPDATE', array_column($alarms, 'alarm_key'), false, $main), null, 'alarm_key');
	$main_ids = [];

	foreach ($alarms as $alarm) {
		$row    = $known[$alarm['alarm_key']] ?? null;
		$values = array_diff_key($alarm, ['id' => 0]);

		if ($row === null) {
			hmib_sync_insert('INSERT', 'plugin_hmib_alarms', [$values], $main);
		} elseif ((int) $alarm['sequence'] >= (int) $row['sequence']) {
			// Main can have sent or suppressed the raise of this episode meanwhile.
			if ($alarm['status'] === 'raised' && (int) $alarm['episode'] === (int) $row['episode']) {
				$values['suppressed']      = max((int) $alarm['suppressed'], (int) $row['suppressed']);
				$values['raise_delivered'] = max((int) $alarm['raise_delivered'], (int) $row['raise_delivered']);
			}

			hmib_sync_run('UPDATE plugin_hmib_alarms SET `' . implode('` = ?, `', array_keys($values)) . '` = ? WHERE id = ?', [...array_values($values), $row['id']], $main);
		}

		$main_ids[$alarm['id']] = $row['id'] ?? db_fetch_insert_id($main);
	}

	foreach ($deliveries as $i => $row) {
		$deliveries[$i] = ['alarm_id' => $main_ids[$row['alarm_id']]] + array_diff_key($row, ['id' => 0]);
	}

	// What main has as delivered or emailed was sent. The state is replaced last,
	// as the other columns depend on the old one.
	$replace = fn (string $column): string => "$column = IF(state IN ('delivered', 'emailed'), $column, VALUES($column))";

	hmib_sync_insert('INSERT', 'plugin_hmib_alarm_outbox', $deliveries, $main,
		' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map($replace, ['poller_id', 'transition', 'payload', 'attempts', 'last_error', 'email', 'created', 'updated', 'state'])));
}

/**
 * Stores the process events the main server does not have yet.
 *
 * @param array $events Process event rows, without their ids.
 * @param PDO   $main   The main server, in a transaction.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_send_events(array $events, PDO $main): void {
	if (!cacti_sizeof($events)) {
		return;
	}

	$keys  = fn (array $rows): array => array_map(fn (array $row): string => implode('|', [$row['host_id'], $row['time'], $row['event'], $row['name']]), $rows);
	$where = [];

	foreach ($events as $event) {
		array_push($where, $event['host_id'], $event['time']);
	}

	// Names are compared here: the table's collation ignores case.
	$known = hmib_sync_rows('SELECT host_id, time, event, name
		FROM plugin_hmib_hrSWRun_events FORCE INDEX (host_time)
		WHERE ' . implode(' OR ', array_fill(0, cacti_sizeof($events), '(host_id = ? AND time = ?)')), $where, false, $main);

	hmib_sync_insert('INSERT', 'plugin_hmib_hrSWRun_events', array_diff_key(array_combine($keys($events), $events), array_flip($keys($known))), $main);
}

/**
 * Replaces the process state, or the filesystems, of the Devices this remote
 * still collects, so that the next collection does not find the changes of the
 * outage again.
 *
 * @param array  $rows  The rows, of all their Devices.
 * @param PDO    $main  The main server, in a transaction.
 * @param string $table Their table.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails.
 */
function hmib_sync_send_baseline(array $rows, PDO $main, string $table = 'plugin_hmib_hrSWRun_state'): void {
	if (!cacti_sizeof($rows)) {
		return;
	}

	$marks = fn (array $ids): string => implode(', ', array_fill(0, cacti_sizeof($ids), '?'));
	$hosts = array_values(array_unique(array_column($rows, 'host_id')));
	$own   = array_column(hmib_sync_rows("SELECT id FROM host WHERE poller_id = ? AND deleted = '' AND id IN (" . $marks($hosts) . ')',
		[hmib_poller_id(), ...$hosts], false, $main), 'id', 'id');

	if (cacti_sizeof($own)) {
		hmib_sync_run("DELETE FROM $table WHERE host_id IN (" . $marks($own) . ')', array_values($own), $main);
		hmib_sync_insert('INSERT', $table, array_filter($rows, fn (array $row): bool => isset($own[$row['host_id']])), $main);
	}
}
