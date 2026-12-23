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
 * thold mode: the threshold templates hmib ships for its graphs, and the
 * thresholds created from them. Levels are read when a template is imported;
 * after that they are tuned in thold.
 */

const HMIB_THOLD_CPU_HASH       = '6be91db401f9f60096c79005b09f55c9';
const HMIB_THOLD_STORAGE_HASH   = '6dad73bdb73d57e492f47c062aaa3040';
const HMIB_THOLD_PROCESSES_HASH = 'b3e35f9fa5dd07beaeb546ae5ebe0dde';

// data_source is the one thold watches; processes keep the levels in the XML
const HMIB_THOLD_TEMPLATES = [
	'cpu'       => ['hash' => HMIB_THOLD_CPU_HASH, 'data_source' => 'cpu'],
	'storage'   => ['hash' => HMIB_THOLD_STORAGE_HASH, 'data_source' => 'hdd_used'],
	'processes' => ['hash' => HMIB_THOLD_PROCESSES_HASH, 'data_source' => 'proc'],
];

/**
 * The templates in use: a metric with both levels off has none.
 *
 * @return array<string, string> metric => template hash.
 */
function hmib_thold_wanted(): array {
	$wanted = [];

	foreach (HMIB_THOLD_TEMPLATES as $metric => $template) {
		if ($metric === 'processes' || max(hmib_threshold_levels($metric)) > 0) {
			$wanted[$metric] = $template['hash'];
		}
	}

	return $wanted;
}

/**
 * The imported templates among these hashes.
 *
 * @param string[] $hashes Template hashes, at least one.
 *
 * @return array thold_template rows: id, hash, data_template_id, data_source_name.
 */
function hmib_thold_template_rows(array $hashes): array {
	$rows = db_fetch_assoc_prepared('SELECT id, hash, data_template_id, data_source_name
		FROM thold_template
		WHERE hash IN (' . implode(', ', array_fill(0, cacti_count($hashes), '?')) . ')',
		array_values($hashes));

	return is_array($rows) ? $rows : [];
}

/**
 * Loads thold's functions. Cacti only includes them on thold's own pages.
 *
 * @return bool Whether templates can be imported and thresholds created.
 */
function hmib_thold_load(): bool {
	global $config;

	if (function_exists('thold_template_import') && function_exists('thold_create_from_template')) {
		return true;
	}

	$file = $config['base_path'] . '/plugins/thold/includes/functions.php';

	if (!db_table_exists('thold_template') || !is_file($file)) {
		return false;
	}

	// thold_template_import() needs xml2array()
	include_once($config['base_path'] . '/lib/xml.php');
	include_once($file);

	return function_exists('thold_template_import') && function_exists('thold_create_from_template');
}

/**
 * Imports the templates thold does not have yet. Cheap when none is missing, as
 * it runs on every poller cycle. A failure is logged once, until an import
 * works again.
 *
 * @return int The number of templates imported.
 */
function hmib_thold_templates_import(): int {
	if (hmib_threshold_mode() !== 'thold') {
		return 0;
	}

	$wanted = hmib_thold_wanted();

	if (!cacti_sizeof($wanted)) {
		return 0;
	}

	$missing  = array_diff($wanted, array_column(hmib_thold_template_rows($wanted), 'hash'));
	$imported = 0;
	$errors   = [];

	foreach ($missing as $metric => $hash) {
		if (!hmib_thold_load()) {
			$errors[] = 'thold cannot import templates';

			break;
		}

		$xml = (string) file_get_contents(__DIR__ . '/../templates/thold/hmib_' . $metric . '.xml');

		if ($metric !== 'processes') {
			$levels = hmib_threshold_levels($metric);

			foreach (['thold_hi' => 'critical', 'thold_warning_hi' => 'warning'] as $tag => $level) {
				$value = $levels[$level] > 0 ? (string) $levels[$level] : '';
				$xml   = preg_replace("#<$tag>[^<]*</$tag>#", "<$tag>$value</$tag>", $xml);
			}
		}

		try {
			$result = thold_template_import($xml);
		} catch (Throwable $e) {
			$result = ['failure' => [$e->getMessage()]];
		}

		if (!empty($result['success'])) {
			$imported++;
		} else {
			$errors[] = $metric . ': ' . implode(' ', array_merge($result['errors'] ?? [], $result['failure'] ?? []));
		}
	}

	$logged = read_config_option('hmib_thold_import_logged') === 'on';

	if (cacti_sizeof($errors) && !$logged) {
		cacti_log('WARNING: Unable to import the Host MIB threshold templates: ' . implode('; ', $errors), false, 'HMIB');
		set_config_option('hmib_thold_import_logged', 'on');
	} elseif (!cacti_sizeof($errors) && $logged) {
		set_config_option('hmib_thold_import_logged', '');
	}

	return $imported;
}

/**
 * The data sources of one Device that get a threshold: graphed CPU and process
 * counts, and graphed storage volumes that can be alerted on.
 *
 * @param int $host_id The Device.
 *
 * @return array A list of ['local_data_id', 'local_graph_id', 'data_template_rrd_id', 'thold_template_id'].
 */
function hmib_thold_eligible(int $host_id): array {
	$wanted = hmib_threshold_mode() === 'thold' ? hmib_thold_wanted() : [];

	if (!cacti_sizeof($wanted)) {
		return [];
	}

	$eligible = [];

	foreach (hmib_thold_template_rows($wanted) as $template) {
		// the hrStorage columns are only set for the Get Mounted Partitions query
		$rows = db_fetch_assoc_prepared("SELECT dl.id AS local_data_id, MIN(gti.local_graph_id) AS local_graph_id,
			dtr.id AS data_template_rrd_id, s.type, s.description, s.size
			FROM data_local AS dl
			INNER JOIN data_template_rrd AS dtr
			ON dtr.local_data_id = dl.id AND dtr.data_source_name = ?
			INNER JOIN graph_templates_item AS gti
			ON gti.task_item_id = dtr.id AND gti.local_graph_id > 0
			LEFT JOIN snmp_query AS sq
			ON sq.id = dl.snmp_query_id AND sq.hash = '9343eab1f4d88b0e61ffc9d020f35414'
			LEFT JOIN plugin_hmib_hrStorage AS s
			ON sq.id IS NOT NULL AND s.host_id = dl.host_id AND s.`index` = dl.snmp_index
			WHERE dl.host_id = ? AND dl.data_template_id = ?
			GROUP BY dl.id, dtr.id, s.type, s.description, s.size",
			[$template['data_source_name'], $host_id, $template['data_template_id']]);

		if (!is_array($rows)) {
			continue;
		}

		if ($template['hash'] === HMIB_THOLD_STORAGE_HASH) {
			$rows = hmib_storage_candidates(array_filter($rows, fn (array $row): bool => $row['type'] !== null), hmib_storage_ignore_pattern());
		}

		foreach ($rows as $row) {
			$eligible[] = [
				'local_data_id'        => (int) $row['local_data_id'],
				'local_graph_id'       => (int) $row['local_graph_id'],
				'data_template_rrd_id' => (int) $row['data_template_rrd_id'],
				'thold_template_id'    => (int) $template['id'],
			];
		}
	}

	return $eligible;
}

/**
 * Creates the missing thresholds of one Device from the hmib templates.
 *
 * @param int $host_id The Device.
 *
 * @return int The number of thresholds created.
 */
function hmib_thold_create_for_host(int $host_id): int {
	$created = 0;

	foreach (hmib_thold_eligible($host_id) as $source) {
		$exists = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM thold_data
			WHERE local_data_id = ? AND thold_template_id = ?',
			[$source['local_data_id'], $source['thold_template_id']]);

		if ($exists > 0) {
			continue;
		}

		if (!hmib_thold_load()) {
			break;
		}

		$message = '';

		try {
			if (thold_create_from_template($source['local_data_id'], $source['local_graph_id'], $source['data_template_rrd_id'], $source['thold_template_id'], $message)) {
				$created++;
			}
		} catch (Throwable $e) {
			cacti_log('WARNING: Unable to create a threshold for Device[' . $host_id . ']: ' . $e->getMessage(), false, 'HMIB');

			break;
		}
	}

	return $created;
}
