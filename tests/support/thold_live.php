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
 * Runs hmib's thold code against the real Cacti and thold of this tree, with a
 * made-up Device, and prints what happened as JSON. Used by
 * tests/integration/thold_db_test.php. Everything it adds is removed again.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

chdir(__DIR__ . '/../../../..');

require './include/cli_check.php';
require_once './lib/api_data_source.php';
require_once './lib/api_graph.php';
require_once './lib/data_query.php';
require_once './lib/template.php';
require_once './lib/utility.php';
require_once './plugins/hmib/setup.php';

$hashes   = array_column(HMIB_THOLD_TEMPLATES, 'hash');
$in       = implode(', ', array_fill(0, 3, '?'));
$existing = db_fetch_cell_prepared("SELECT COUNT(*) FROM thold_template WHERE hash IN ($in)", $hashes);

// templates somebody already has here are not ours to delete
if ($existing > 0) {
	print json_encode(['skip' => 'the hmib threshold templates already exist in this database']);
	exit;
}

$ignore = db_fetch_row("SELECT value FROM settings WHERE name = 'hmib_alert_storage_warning'");
$host   = 0;
$out    = [];

try {
	// a level saved blank is off in the imported template
	set_config_option('hmib_alert_storage_warning', '');

	$out['mode']     = hmib_threshold_mode();
	$out['imported'] = hmib_thold_templates_import();
	$out['again']    = hmib_thold_templates_import();

	$out['templates'] = db_fetch_assoc_prepared("SELECT name, thold_hi, thold_warning_hi, data_type, percent_ds
		FROM thold_template WHERE hash IN ($in) ORDER BY name", $hashes);

	$host = sql_save(['id' => 0, 'description' => 'hmib thold test', 'hostname' => '127.0.0.1'], 'host');

	$graph_template = fn (string $name) => db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE name = ?', [$name]);
	$suggested      = [];

	create_complete_graph_from_template($graph_template('Host MIB - Processes'), $host, [], $suggested);

	$queries = [
		'0d1ab53fe37487a5d0b9e1d3ee8c1d0d' => ['hrProcessorFrwID', ['1']],
		'9343eab1f4d88b0e61ffc9d020f35414' => ['hrStorageIndex', ['1', '31', '32']],
	];

	foreach ($queries as $hash => [$field, $indexes]) {
		$query = db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash = ?', [$hash]);
		$graph = db_fetch_row_prepared('SELECT id, graph_template_id FROM snmp_query_graph WHERE snmp_query_id = ?', [$query]);

		foreach ($indexes as $index) {
			db_execute_prepared('INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid, last_updated)
				VALUES (?, ?, ?, ?, ?, ?, NOW())', [$host, $query, $field, $index, $index, '']);

			create_complete_graph_from_template($graph['graph_template_id'], $host, [
				'snmp_query_id' => $query, 'snmp_index_on' => $field, 'snmp_query_graph_id' => $graph['id'], 'snmp_index' => $index,
			], $suggested);
		}
	}

	// 1: physical memory, 31: a fixed disk, 32: an ignored mount
	foreach ([[1, 12, 'Physical memory'], [31, 14, '/var'], [32, 14, '/run/lock']] as $row) {
		db_execute_prepared('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, size, used, allocationUnits)
			VALUES (?, ?, ?, ?, 100, 10, 1024)', [$host, ...$row]);
	}

	$out['created'] = hmib_thold_create_for_host($host);
	$out['second']  = hmib_thold_create_for_host($host);

	$out['thresholds'] = db_fetch_assoc_prepared('SELECT dl.snmp_index, td.data_source_name, td.thold_hi, td.thold_warning_hi, td.percent_ds
		FROM thold_data AS td
		INNER JOIN data_local AS dl ON dl.id = td.local_data_id
		WHERE td.host_id = ?
		ORDER BY td.data_source_name, dl.snmp_index', [$host]);
} finally {
	if ($host) {
		$ids = fn (string $sql) => array_column(db_fetch_assoc_prepared($sql, [$host]), 'id');

		foreach ($ids('SELECT id FROM thold_data WHERE host_id = ?') as $id) {
			db_execute_prepared('DELETE FROM plugin_thold_threshold_contact WHERE thold_id = ?', [$id]);
		}

		db_execute_prepared('DELETE FROM thold_data WHERE host_id = ?', [$host]);
		api_graph_remove_multi($ids('SELECT id FROM graph_local WHERE host_id = ?'));
		api_data_source_remove_multi($ids('SELECT id FROM data_local WHERE host_id = ?'));
		db_execute_prepared('DELETE FROM host_snmp_cache WHERE host_id = ?', [$host]);
		db_execute_prepared('DELETE FROM plugin_hmib_hrStorage WHERE host_id = ?', [$host]);
		db_execute_prepared('DELETE FROM host WHERE id = ?', [$host]);
	}

	db_execute_prepared("DELETE FROM thold_template WHERE hash IN ($in)", $hashes);
	db_execute("DELETE FROM settings WHERE name = 'hmib_alert_storage_warning'");

	if (isset($ignore['value'])) {
		db_execute_prepared("INSERT INTO settings (name, value) VALUES ('hmib_alert_storage_warning', ?)", [$ignore['value']]);
	}
}

print json_encode($out);
