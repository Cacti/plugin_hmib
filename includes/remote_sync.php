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
 * A remote Data Collector's local copy of the plugin: its tables, and the sync
 * outbox that lists what it changed while it was cut off from the main server
 * and has not sent there yet.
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
 * default one, and once per process: core keeps "missing" as its answer, so a
 * second call would log a failed CREATE TABLE.
 *
 * @return void
 */
function hmib_sync_setup(): void {
	global $local_db_cnn_id;

	// Asked first, as api_plugin_db_table_create() compares the columns of an
	// existing table on every call. Asked of the local connection itself, as
	// core keeps its answer for the default one across a switch.
	if (db_table_exists('plugin_hmib_sync_outbox', false, $local_db_cnn_id)) {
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
