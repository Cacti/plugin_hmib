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

$settings = ['hmib_alert_cpu_warning', 'hmib_alert_cpu_critical', 'hmib_alert_storage_warning',
	'hmib_thold_applied', 'hmib_thold_import_logged'];
$marks    = implode(', ', array_fill(0, cacti_count($settings), '?'));
$saved    = db_fetch_assoc_prepared("SELECT name, value FROM settings WHERE name IN ($marks)", $settings);
$host     = 0;
$list     = 0;
$out      = [];

try {
	$list = sql_save(['id' => 0, 'name' => 'hmib thold test', 'enabled' => 'on', 'description' => '',
		'emails' => 'ops@example.invalid', 'bcc_emails' => ''], 'plugin_notification_lists');

	// a level saved blank is off in the imported template
	set_config_option('hmib_alert_storage_warning', '');

	$out['mode']     = hmib_threshold_mode();
	$out['imported'] = hmib_thold_templates_import();
	$out['again']    = hmib_thold_templates_import();

	$out['templates'] = db_fetch_assoc_prepared("SELECT name, thold_hi, thold_warning_hi, data_type, percent_ds
		FROM thold_template WHERE hash IN ($in) ORDER BY name", $hashes);

	$host = sql_save(['id' => 0, 'description' => 'hmib thold test', 'hostname' => '127.0.0.1'], 'host');

	// the Device page's Threshold Up/Down Email Notification set to 'List Below'
	db_execute_prepared('UPDATE host SET thold_send_email = 2, thold_host_email = ? WHERE id = ?', [$list, $host]);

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

	$thresholds = fn () => db_fetch_assoc_prepared('SELECT td.*, dl.snmp_index
		FROM thold_data AS td
		INNER JOIN data_local AS dl ON dl.id = td.local_data_id
		WHERE td.host_id = ?
		ORDER BY td.data_source_name, dl.snmp_index', [$host]);
	$pick = fn (array $columns) => array_map(fn ($row) => array_intersect_key($row, array_flip($columns)), $thresholds());

	// the graphs exist: the main poller run creates their thresholds, no automation
	hmib_threshold_mode_sync();

	$out['thresholds'] = $pick(['snmp_index', 'data_source_name', 'thold_hi', 'thold_warning_hi', 'percent_ds']);
	$out['second']     = hmib_thold_create_for_host($host);
	$out['list']       = $list;
	$out['notify']     = $pick(['notify_alert', 'notify_warning']);
	$out['emails']     = array_map(fn ($row) => [get_thold_emails($row, 'alert'), get_thold_emails($row, 'warning')], $thresholds());

	// a threshold unlinked from its template keeps its own list; the others follow the Device to 'Global List'
	db_execute_prepared("UPDATE thold_data SET template_enabled = '' WHERE host_id = ? AND data_source_name = 'proc'", [$host]);
	db_execute_prepared('UPDATE host SET thold_send_email = 1 WHERE id = ?', [$host]);
	set_config_option('hmib_alert_cpu_warning', '');
	set_config_option('hmib_alert_cpu_critical', '');
	set_config_option('hmib_alert_storage_warning', '60');
	hmib_threshold_mode_sync();
	$out['off'] = $pick(['data_source_name', 'thold_enabled', 'thold_hi', 'thold_warning_hi', 'notify_alert']);

	set_config_option('hmib_alert_cpu_critical', '95');
	hmib_threshold_mode_sync();
	$out['on'] = $pick(['data_source_name', 'thold_enabled', 'thold_hi', 'thold_warning_hi']);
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
	db_execute_prepared('DELETE FROM plugin_notification_lists WHERE id = ?', [$list]);
	db_execute_prepared("DELETE FROM settings WHERE name IN ($marks)", $settings);

	foreach ($saved as $row) {
		db_execute_prepared('INSERT INTO settings (name, value) VALUES (?, ?)', [$row['name'], $row['value']]);
	}
}

print json_encode($out);
