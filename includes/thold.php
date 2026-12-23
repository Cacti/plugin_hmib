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
 * thresholds created from them. hmib's levels and notification list are written
 * to the templates when they change, and thold pushes them to the thresholds.
 */

const HMIB_THOLD_CPU_HASH       = '6be91db401f9f60096c79005b09f55c9';
const HMIB_THOLD_STORAGE_HASH   = '6dad73bdb73d57e492f47c062aaa3040';
const HMIB_THOLD_PROCESSES_HASH = 'b3e35f9fa5dd07beaeb546ae5ebe0dde';

// thresholds created per poller run, so a first run cannot stall the poller
const HMIB_THOLD_BATCH = 200;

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
 * Whether there is a thold to work with: enabled, with its tables.
 *
 * @return bool
 */
function hmib_thold_ready(): bool {
	return hmib_threshold_mode() === 'thold' && db_table_exists('thold_template');
}

/**
 * The imported templates among these hashes.
 *
 * @param string[] $hashes Template hashes, at least one.
 *
 * @return array thold_template rows: id, hash.
 */
function hmib_thold_template_rows(array $hashes): array {
	$rows = db_fetch_assoc_prepared('SELECT id, hash
		FROM thold_template
		WHERE hash IN (' . implode(', ', array_fill(0, cacti_count($hashes), '?')) . ')',
		array_values($hashes));

	return is_array($rows) ? $rows : [];
}

/**
 * Loads thold's functions. Cacti only includes them on thold's own pages.
 *
 * @return bool Whether templates can be imported and pushed, and thresholds created.
 */
function hmib_thold_load(): bool {
	global $config, $hmib_thold_functions;

	// a test replaces the list, to reach the include and the failure
	$needed  = $hmib_thold_functions ?? ['thold_template_import', 'thold_create_from_template', 'thold_template_update_thresholds'];
	$missing = fn (): array => array_filter($needed, fn (string $name): bool => !function_exists($name));

	if (!cacti_sizeof($missing())) {
		return true;
	}

	$file = $config['base_path'] . '/plugins/thold/includes/functions.php';

	if (!is_file($file)) {
		return false;
	}

	// thold_template_import() needs xml2array()
	include_once($config['base_path'] . '/lib/xml.php');
	include_once($file);

	return !cacti_sizeof($missing());
}

/**
 * What was last written to each template, so that only a changed setting
 * overwrites what was tuned in thold.
 *
 * @return array<string, array> template hash => ['list' => int, 'levels' => array|null].
 */
function hmib_thold_applied(): array {
	$applied = json_decode((string) read_config_option('hmib_thold_applied'), true);

	return is_array($applied) ? $applied : [];
}

/**
 * Imports the templates thold does not have yet, then writes changed settings to
 * the templates. Cheap when there is nothing to do, as it runs on every poller
 * cycle. A failure is logged once, until a run works again.
 *
 * @return int The number of templates imported.
 */
function hmib_thold_templates_import(): int {
	if (!hmib_thold_ready()) {
		return 0;
	}

	$wanted   = hmib_thold_wanted();
	$missing  = array_diff($wanted, array_column(hmib_thold_template_rows($wanted), 'hash'));
	$imported = 0;
	$errors   = [];

	// a template that is gone has none of the settings written to it any more
	if (cacti_sizeof($gone = array_intersect_key(hmib_thold_applied(), array_flip($missing)))) {
		set_config_option('hmib_thold_applied', json_encode(array_diff_key(hmib_thold_applied(), $gone)));
	}

	foreach ($missing as $metric => $hash) {
		if (!hmib_thold_load()) {
			$errors[] = 'thold cannot be loaded';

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

	$errors = array_merge($errors, hmib_thold_templates_apply());
	$logged = read_config_option('hmib_thold_import_logged') === 'on';

	if (cacti_sizeof($errors) && !$logged) {
		cacti_log('WARNING: Unable to set up the Host MIB threshold templates: ' . implode('; ', array_unique($errors)), false, 'HMIB');
		set_config_option('hmib_thold_import_logged', 'on');
	} elseif (!cacti_sizeof($errors) && $logged) {
		set_config_option('hmib_thold_import_logged', '');
	}

	return $imported;
}

/**
 * Writes the levels that changed to hmib's templates, and has thold push each
 * changed template to its thresholds. A metric with both levels off has its
 * thresholds disabled, not deleted. The notification lists come from the
 * Devices: see hmib_thold_lists_sync().
 *
 * @return string[] What failed; it is tried again on the next run.
 */
function hmib_thold_templates_apply(): array {
	$metrics = array_flip(array_map(fn (array $template): string => $template['hash'], HMIB_THOLD_TEMPLATES));
	$applied = hmib_thold_applied();
	$errors  = [];
	$changed = false;

	foreach (hmib_thold_template_rows(array_keys($metrics)) as $row) {
		$metric   = $metrics[$row['hash']];
		$previous = $applied[$row['hash']] ?? ['levels' => null];
		$levels   = $metric === 'processes' ? null : array_values(hmib_threshold_levels($metric));
		$set      = [];

		// loose: JSON turns 70.0 into 70
		if ($levels !== null && $levels != $previous['levels']) {
			[$warning, $critical] = $levels;

			$set['thold_hi']         = $critical > 0 ? (string) $critical : '';
			$set['thold_warning_hi'] = $warning > 0 ? (string) $warning : '';
			$set['thold_enabled']    = max($levels) > 0 ? 'on' : 'off';
		}

		if (!cacti_sizeof($set)) {
			continue;
		}

		if (!hmib_thold_load()) {
			return ['thold cannot be loaded'];
		}

		try {
			// not recorded as applied, so the next run tries again
			if (!db_execute_prepared('UPDATE thold_template SET ' . implode(' = ?, ', array_keys($set)) . ' = ? WHERE id = ?',
				[...array_values($set), $row['id']])) {
				$errors[] = $metric . ': the template could not be updated';

				continue;
			}

			thold_template_update_thresholds($row['id']);
		} catch (Throwable $e) {
			$errors[] = $metric . ': ' . $e->getMessage();

			continue;
		}

		$applied[$row['hash']] = ['levels' => $levels];
		$changed               = true;
	}

	if ($changed) {
		set_config_option('hmib_thold_applied', json_encode($applied));
	}

	return $errors;
}

/**
 * The graphed data sources that get a threshold from a template in use: CPU and
 * process counts, and storage volumes that can be alerted on.
 *
 * @param int|null $host_id      Only this Device, or null for all.
 * @param bool     $missing_only Only those without a threshold of the template.
 *
 * @return array A list of ['local_data_id', 'local_graph_id', 'data_template_rrd_id', 'thold_template_id'].
 */
function hmib_thold_sources(?int $host_id, bool $missing_only): array {
	if (!hmib_thold_ready()) {
		return [];
	}

	$hashes     = array_values(hmib_thold_wanted());
	$sql_join   = '';
	$sql_where  = 'WHERE tt.hash IN (' . implode(', ', array_fill(0, cacti_count($hashes), '?')) . ')';
	$sql_params = $hashes;

	if ($host_id !== null) {
		$sql_where .= ' AND dl.host_id = ?';
		$sql_params[] = $host_id;
	}

	if ($missing_only) {
		$sql_join = 'LEFT JOIN thold_data AS td ON td.local_data_id = dl.id AND td.thold_template_id = tt.id';
		$sql_where .= ' AND td.id IS NULL';
	}

	// the hrStorage columns are only set for the Get Mounted Partitions query
	$rows = db_fetch_assoc_prepared("SELECT tt.id AS thold_template_id, tt.hash, dl.id AS local_data_id,
		MIN(gti.local_graph_id) AS local_graph_id, dtr.id AS data_template_rrd_id, s.type, s.description, s.size
		FROM data_local AS dl
		INNER JOIN thold_template AS tt
		ON tt.data_template_id = dl.data_template_id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id = dl.id AND dtr.data_source_name = tt.data_source_name
		INNER JOIN graph_templates_item AS gti
		ON gti.task_item_id = dtr.id AND gti.local_graph_id > 0
		LEFT JOIN snmp_query AS sq
		ON sq.id = dl.snmp_query_id AND sq.hash = '9343eab1f4d88b0e61ffc9d020f35414'
		LEFT JOIN plugin_hmib_hrStorage AS s
		ON sq.id IS NOT NULL AND s.host_id = dl.host_id AND s.`index` = dl.snmp_index
		$sql_join
		$sql_where
		GROUP BY tt.id, tt.hash, dl.id, dtr.id, s.type, s.description, s.size
		ORDER BY dl.id", $sql_params);

	if (!is_array($rows)) {
		return [];
	}

	$storage = fn (array $row): bool => $row['hash'] === HMIB_THOLD_STORAGE_HASH;
	$rows    = array_merge(
		array_filter($rows, fn (array $row): bool => !$storage($row)),
		hmib_storage_candidates(array_filter($rows, fn (array $row): bool => $storage($row) && $row['type'] !== null), hmib_storage_ignore_pattern())
	);

	return array_map(fn (array $row): array => [
		'local_data_id'        => (int) $row['local_data_id'],
		'local_graph_id'       => (int) $row['local_graph_id'],
		'data_template_rrd_id' => (int) $row['data_template_rrd_id'],
		'thold_template_id'    => (int) $row['thold_template_id'],
	], array_values($rows));
}

/**
 * The data sources of one Device that get a threshold.
 *
 * @param int $host_id The Device.
 *
 * @return array A list of ['local_data_id', 'local_graph_id', 'data_template_rrd_id', 'thold_template_id'].
 */
function hmib_thold_eligible(int $host_id): array {
	return hmib_thold_sources($host_id, false);
}

/**
 * Creates thresholds through thold.
 *
 * @param array $sources Rows of hmib_thold_sources().
 *
 * @return int The number of thresholds created.
 */
function hmib_thold_create(array $sources): int {
	global $hmib_thold_load_logged;

	$created = 0;

	foreach ($sources as $source) {
		if (!hmib_thold_load()) {
			// once per process: graph automation comes here for every Device
			if (empty($hmib_thold_load_logged)) {
				cacti_log('WARNING: No thresholds created: thold cannot be loaded', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
				$hmib_thold_load_logged = true;
			}

			break;
		}

		$message = '';

		try {
			if (thold_create_from_template($source['local_data_id'], $source['local_graph_id'], $source['data_template_rrd_id'], $source['thold_template_id'], $message)) {
				$created++;
			} else {
				cacti_log('NOTE: thold created no threshold for DS[' . $source['local_data_id'] . ']', false, 'HMIB', POLLER_VERBOSITY_MEDIUM);
			}
		} catch (Throwable $e) {
			cacti_log('WARNING: Unable to create a threshold for DS[' . $source['local_data_id'] . ']: ' . $e->getMessage(), false, 'HMIB');

			continue;
		}
	}

	return $created;
}

/**
 * Creates the missing thresholds of one Device from the hmib templates.
 *
 * @param int $host_id The Device.
 *
 * @return int The number of thresholds created.
 */
function hmib_thold_create_for_host(int $host_id): int {
	return hmib_thold_create(hmib_thold_sources($host_id, true));
}

/**
 * Creates missing thresholds across all Devices, a batch per run, so that graphs
 * made by any route get one.
 *
 * @return int The number of thresholds created.
 */
function hmib_thold_create_missing(): int {
	// shortcut: a source thold always refuses or throws on keeps its place in the
	// batch and is tried every run; remember failures if 200 of them ever pile up
	return hmib_thold_create(array_slice(hmib_thold_sources(null, true), 0, HMIB_THOLD_BATCH));
}

/**
 * Gives each threshold made from an hmib template the notification list of its
 * Device: the one thold mails about the Device going up or down, while the
 * Device is set to use it, or none. A threshold unlinked from its template keeps
 * the list it has.
 *
 * Runs after the templates are pushed and the thresholds created, as thold copies
 * the template's list, which is empty, to the thresholds both times.
 *
 * @return void
 */
function hmib_thold_lists_sync(): void {
	if (!hmib_thold_ready()) {
		return;
	}

	// shortcut: saving an hmib template in thold's UI empties the lists until the
	// next main poller run; stop thold copying them if that minute ever matters
	// thold_send_email above 1 is thold's own test for a Device that uses its list
	$list = 'IF(h.thold_send_email > 1, IFNULL(h.thold_host_email, 0), 0)';

	db_execute_prepared("UPDATE thold_data AS td
		INNER JOIN thold_template AS tt
		ON tt.id = td.thold_template_id
		INNER JOIN host AS h
		ON h.id = td.host_id
		SET td.notify_alert = $list, td.notify_warning = $list
		WHERE tt.hash IN (?, ?, ?)
		AND td.template_enabled = 'on'
		AND (IFNULL(td.notify_alert, 0) != $list OR IFNULL(td.notify_warning, 0) != $list)",
		array_column(HMIB_THOLD_TEMPLATES, 'hash'));
}

/**
 * The settings field of thold mode: a note while some Devices have enabled hmib
 * thresholds whose notification list reaches no one. Only the settings page
 * reads thold's tables for it.
 *
 * @return array<string, array> Cacti settings fields; empty when there is nothing to say.
 */
function hmib_thold_settings(): array {
	// Every Cacti process registers the settings, each collector worker too; only this page shows them.
	if (hmib_threshold_mode() !== 'thold' || get_current_page() !== 'settings.php' || !db_table_exists('plugin_notification_lists')) {
		return [];
	}

	// thold sends nothing for a disabled list, or one without To addresses
	$devices = (int) db_fetch_cell_prepared("SELECT COUNT(DISTINCT td.host_id)
		FROM thold_data AS td
		INNER JOIN thold_template AS tt
		ON tt.id = td.thold_template_id
		LEFT JOIN plugin_notification_lists AS nl
		ON nl.id = td.notify_alert AND nl.enabled = 'on' AND TRIM(nl.emails) != ''
		WHERE tt.hash IN (?, ?, ?)
		AND td.thold_enabled = 'on'
		AND nl.id IS NULL
		AND IFNULL(td.notify_extra, '') = ''",
		array_column(HMIB_THOLD_TEMPLATES, 'hash'));

	if ($devices < 1) {
		return [];
	}

	return [
		// a row of text, like hmib_alert_status
		'hmib_alert_note_thold_lists' => [
			'friendly_name' => __('%d Device(s) have Host MIB thresholds that notify no one: choose a thold Notification List with email addresses on the Device page, under Threshold Up/Down Email Notification', $devices, 'hmib'),
			'method'        => 'custom',
		],
	];
}
