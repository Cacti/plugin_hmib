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
 * and has not sent there yet, and the configuration the main server sends it
 * to keep collecting with.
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
 * The rows of one query on the main server, for hmib_sync_config().
 *
 * @param string $sql    The query.
 * @param array  $params The bound values.
 *
 * @return array
 *
 * @throws RuntimeException When the read fails: an empty copy sent to a remote
 *                          would close every alarm its watch rules hold open.
 */
function hmib_sync_rows(string $sql, array $params = []): array {
	$rows = db_fetch_assoc_prepared($sql, $params);

	if ($rows === false) {
		throw new RuntimeException('failed read: ' . $sql);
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
 * Replaces a remote's copy of the configuration, all of it or none, and records
 * its digest there.
 *
 * @param array $config What hmib_sync_config() returned.
 * @param PDO   $cnn    The remote's local database.
 *
 * @return void
 *
 * @throws RuntimeException When a statement fails; the previous copy stays.
 */
function hmib_sync_config_write(array $config, PDO $cnn): void {
	// Not logged: core would retry a deadlocked statement after the server has rolled back.
	$run = function (string $sql, array $params = []) use ($cnn): void {
		if (!db_execute_prepared($sql, $params, false, $cnn)) {
			throw new RuntimeException('failed statement: ' . strtok($sql, '(') . ': ' . db_error());
		}
	};

	$insert = function (string $verb, string $table, array $rows) use ($run): void {
		foreach (array_chunk($rows, 500) as $chunk) {
			$columns = array_keys($chunk[0]);
			$values  = '(' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ')';

			$run("$verb INTO `$table` (`" . implode('`, `', $columns) . '`) VALUES ' . implode(', ', array_fill(0, cacti_sizeof($chunk), $values)),
				array_merge(...array_map('array_values', $chunk)));
		}
	};

	$run('START TRANSACTION');

	try {
		foreach ($config['tables'] as $table => $rows) {
			// Not TRUNCATE, which commits.
			$run("DELETE FROM `$table`");
			$insert('INSERT', $table, $rows);
		}

		$insert('REPLACE', 'settings', $config['settings']);
		$run("REPLACE INTO settings (name, value) VALUES ('hmib_remote_config', ?)", [$config['digest']]);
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

		hmib_sync_config_write($config, $cnn);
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
