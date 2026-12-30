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

require_once(__DIR__ . '/QueryBuilder.php');
require_once(__DIR__ . '/permissions.php');
require_once(__DIR__ . '/saved_searches.php');

use Cacti\Hmib\QueryBuilder;

/*
 * The search of the Host MIB lists. A search is a filter document of the visual
 * query builder (js/filter-builder.js), which QueryBuilder compiles against the
 * fields of the list.
 */

/** The lists that can be searched, see hmib_search_fields(). */
const HMIB_SEARCH_VIEWS = ['devices', 'storage', 'hardware', 'running', 'history', 'events', 'stability', 'software_events', 'alarms', 'software'];

/**
 * The fields a list can be searched on. Their columns are the trusted SQL the
 * list's own query knows. Text that can be NULL is made empty, so that "is not"
 * and "does not contain" keep the rows without it.
 *
 * @param string $view The list, one of HMIB_SEARCH_VIEWS.
 *
 * @return array The fields by name, as QueryBuilder takes them, with their label.
 */
function hmib_search_fields(string $view): array {
	$compare = ['=', '!=', '>', '>=', '<', '<='];
	$text    = fn (string $label, string $column): array => ['label' => $label, 'type' => 'string', 'columns' => [$column], 'operators' => ['contains', 'begins', 'ends', '=', '!=']];
	$number  = fn (string $label, string $column): array => ['label' => $label, 'type' => 'number', 'columns' => [$column], 'operators' => ['>', '>=', '<', '<=', '=', '!=']];
	$choice  = fn (string $label, string $column): array => ['label' => $label, 'type' => 'choice', 'columns' => [$column], 'operators' => ['=', '!=']];
	$date    = fn (string $label, string $column): array => ['label' => $label, 'type' => 'date', 'columns' => [$column], 'operators' => ['last', 'during', '>=', '<=', '>', '<', '=', '!=']];

	$events = fn (string $name, string $label): array => [
		$name  => $text($label, 'ev.name'),
		'time' => $date(__('Time', 'hmib'), 'ev.time'),
	];

	// What each list shows of its own, its main text first.
	switch ($view) {
		case 'devices':
			$own = [
				'status'    => $choice(__('Status', 'hmib'), 'hrs.host_status'),
				'disabled'  => $choice(__('Disabled', 'hmib'), "IF(host.disabled = 'on', 1, 0)"),
				// No Site is a Device without one, or whose site no longer exists.
				'site'      => $choice(__('Site', 'hmib'), 'IFNULL((SELECT s.id FROM sites AS s WHERE s.id = host.site_id), 0)'),
				'process'   => $text(__('Process', 'hmib'), 'p.name') + ['exists' => 'EXISTS (SELECT 1 FROM plugin_hmib_hrSWRun AS p WHERE p.host_id = hrs.host_id AND (%s))'],
				'cpu'       => $number(__('CPU %', 'hmib'), 'hrs.cpuPercent'),
				'cpus'      => $number(__('CPUs', 'hmib'), 'hrs.numCpus'),
				'memory'    => $number(__('Mem %', 'hmib'), 'hrs.memUsed'),
				'users'     => $number(__('Users', 'hmib'), 'hrs.users'),
				'processes' => $number(__('Processes', 'hmib'), 'hrs.processes'),
			];

			break;
		case 'storage':
			$own = [
				'volume'   => $text(__('Storage Description', 'hmib'), 'hrsto.description'),
				'type'     => $choice(__('Storage Type', 'hmib'), 'hrsto.type'),
				'fs_type'  => $text(__('Filesystem', 'hmib'), "IFNULL(fst.description, '')"),
				'access'   => $choice(__('Access', 'hmib'), 'IFNULL(hrfs.access, 0)'),
				'used_pct' => $number(__('Percent Used', 'hmib'), 'hrsto.used * 100 / hrsto.size'),
				// hrStorageUsed and hrStorageSize count allocation units of hrStorageAllocationUnits bytes.
				'used'     => $number(__('Used (MB)', 'hmib'), 'hrsto.used * hrsto.allocationUnits / 1048576'),
				'size'     => $number(__('Total (MB)', 'hmib'), 'hrsto.size * hrsto.allocationUnits / 1048576'),
				'errors'   => $number(__('Errors', 'hmib'), 'hrsto.failures'),
			];

			break;
		case 'hardware':
			$own = [
				'hardware' => $text(__('Hardware Description', 'hmib'), 'hrd.description'),
				'type'     => $choice(__('Hardware Type', 'hmib'), 'hrd.type'),
				'status'   => $choice(__('Status', 'hmib'), 'hrd.status'),
				'errors'   => $number(__('Errors', 'hmib'), 'hrd.errors'),
			];

			break;
		case 'running':
			$own = [
				'process'    => $text(__('Process', 'hmib'), 'hrswr.name'),
				'path'       => $text(__('Path', 'hmib'), 'hrswr.path'),
				'parameters' => $text(__('Parameters', 'hmib'), 'hrswr.parameters'),
				// An expression cannot bind a value of its own; the frequency is an integer.
				'cpu'        => $number(__('CPU %', 'hmib'), str_replace('?', (string) hmib_running_cpu_param(), hmib_running_cpu_sql())),
				'cpu_hours'  => $number(__('CPU (Hrs)', 'hmib'), 'hrswr.perfCPU / 360000'),
				'memory'     => $number(__('Memory (MB)', 'hmib'), 'hrswr.perfMemory / 1024'),
				'mem_pct'    => $number(__('Mem %', 'hmib'), 'IF(hrs.memSize > 0, hrswr.perfMemory * 1024 * 100 / hrs.memSize, NULL)'),
				'first_seen' => $date(__('First Seen', 'hmib'), 'hrswr.first_seen'),
				'type'       => $choice(__('Type', 'hmib'), 'hrswr.type'),
				'status'     => $choice(__('Status', 'hmib'), 'hrswr.status'),
			];

			break;
		case 'history':
			$own = [
				'process'   => $text(__('Process', 'hmib'), 'hrswls.name'),
				'last_seen' => $date(__('Last Seen', 'hmib'), 'hrswls.last_seen'),
			];

			break;
		case 'software':
			$own = [
				'package'   => $text(__('Package', 'hmib'), 'hrswi.name'),
				'type'      => $choice(__('Type', 'hmib'), 'hrswi.type'),
				'installed' => $date(__('Installed', 'hmib'), 'hrswi.date'),
				'changed'   => $date(__('Changed', 'hmib'), 'sev.time') + ['exists' => "EXISTS (SELECT 1 FROM plugin_hmib_hrSWInstalled_events AS sev
					WHERE sev.host_id = hrswi.host_id AND sev.name = hrswi.name AND sev.event != 'removed' AND (%s))"],
			];

			break;
		case 'alarms':
			$own = [
				'subject'      => $text(__('Subject', 'hmib'), 'CONVERT(al.subject USING utf8mb4)'),
				'summary'      => $text(__('Summary', 'hmib'), 'al.summary'),
				'kind'         => $choice(__('Kind', 'hmib'), 'al.kind'),
				'severity'     => $choice(__('Severity', 'hmib'), 'al.severity'),
				'last_changed' => $date(__('Last Changed', 'hmib'), 'al.last_changed'),
			];

			break;
		case 'software_events':
			$own = $events('package', __('Package', 'hmib')) + ['change' => $choice(__('Change', 'hmib'), 'ev.event')];

			break;
		default:
			$own = $events('process', __('Process', 'hmib')) + ['event' => $choice(__('Event', 'hmib'), 'ev.event')];
	}

	$device = [
		'device'   => $text(__('Device', 'hmib'), 'host.description'),
		'hostname' => $text(__('Hostname', 'hmib'), 'host.hostname'),
	];

	// A new condition starts on the first field.
	return ($view == 'devices' ? $device : []) + $own + $device + [
		'device_id' => ['label' => __('Device ID', 'hmib'), 'type' => 'integer', 'columns' => ['host.id'], 'operators' => $compare],
		'ostype'    => $choice(__('OS Type', 'hmib'), 'IFNULL(hrst.id, 0)'),
		'template'  => $choice(__('Template', 'hmib'), 'host.host_template_id'),
	];
}

/**
 * The values of a choice field, of the Devices the user may see.
 *
 * @param string $view  The list, see hmib_search_fields().
 * @param string $field A choice field of it.
 *
 * @return array<int|string, string> The translated names by value.
 *
 * @global array $hmib_hrSWTypes      The software types.
 * @global array $hmib_hrSWRunStatus  The process statuses.
 * @global array $hmib_hrDeviceStatus The hardware statuses.
 */
function hmib_search_choices(string $view, string $field): array {
	global $hmib_hrSWTypes, $hmib_hrSWRunStatus, $hmib_hrDeviceStatus;

	switch ($view . '.' . $field) {
		case 'devices.status':
			return [
				3 => __('Up', 'hmib'),
				2 => __('Recovering', 'hmib'),
				1 => __('Down', 'hmib'),
				0 => __('Unknown', 'hmib'),
			];
		case 'devices.disabled':
			return [1 => __('Yes', 'hmib'), 0 => __('No', 'hmib')];
		case 'devices.site':
			return [0 => __('No Site', 'hmib')] + array_column(hmib_summary_site_options([]), 'name', 'id');
		case 'storage.access':
			return [1 => __('Read-write', 'hmib'), 2 => __('Read-only', 'hmib')];
		case 'hardware.status':
			return $hmib_hrDeviceStatus;
		case 'running.status':
			return $hmib_hrSWRunStatus;
		case 'running.type':
		case 'software.type':
			return $hmib_hrSWTypes;
		case 'alarms.kind':
			return hmib_alarm_kinds();
		case 'alarms.severity':
			return hmib_alarm_severities();
		case 'events.event':
		case 'stability.event':
			return array_map(fn (array $type): string => $type['label'], hmib_process_event_types());
		case 'software_events.change':
			return array_map(fn (array $type): string => $type['label'], hmib_software_event_types());
		case 'storage.type':
		case 'hardware.type':
			$table = $view == 'storage' ? 'plugin_hmib_hrStorage' : 'plugin_hmib_hrDevices';
			$rows  = db_fetch_assoc("SELECT DISTINCT ht.id, ht.description AS name
				FROM $table AS hr
				INNER JOIN plugin_hmib_types AS ht
				ON ht.id = hr.type" . hmib_host_filter_sql('hr.host_id', ' WHERE ') . '
				ORDER BY name');

			return array_column((array) $rows, 'name', 'id');
		case $view . '.ostype':
			$rows = db_fetch_assoc("SELECT DISTINCT hrst.id, CONCAT_WS('', hrst.name, ' [', hrst.version, ']') AS name
				FROM plugin_hmib_hrSystemTypes AS hrst
				INNER JOIN plugin_hmib_hrSystem AS hrs
				ON hrst.id = hrs.host_type
				WHERE hrst.name != ''" . hmib_host_filter_sql('hrs.host_id') . '
				ORDER BY name');

			return [0 => __('Unknown', 'hmib')] + array_column((array) $rows, 'name', 'id');
	}

	$rows = db_fetch_assoc('SELECT DISTINCT ht.id, ht.name
		FROM host_template AS ht
		INNER JOIN host
		ON ht.id = host.host_template_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON host.id = hrs.host_id' . hmib_host_filter_sql('hrs.host_id', ' WHERE ') . '
		ORDER BY name');

	return array_column((array) $rows, 'name', 'id');
}

/**
 * Up to 30 values that contain what was typed, of the Devices the user may see.
 *
 * @param string $view  The list, see hmib_search_fields().
 * @param string $field The field.
 * @param string $term  What was typed.
 *
 * @return array<int, array{value: string, label: string}> Nothing for a field without suggestions.
 */
function hmib_search_suggestions(string $view, string $field, string $term): array {
	$like   = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
	$tables = [
		'devices'         => 'plugin_hmib_hrSWRun',
		'running'         => 'plugin_hmib_hrSWRun',
		'history'         => 'plugin_hmib_hrSWRun_last_seen',
		'events'          => 'plugin_hmib_hrSWRun_events',
		'stability'       => 'plugin_hmib_hrSWRun_events',
		'software_events' => 'plugin_hmib_hrSWInstalled_events',
		'software'        => 'plugin_hmib_hrSWInstalled',
	];

	if (in_array($field, ['device', 'hostname', 'device_id'], true)) {
		$column = $field == 'hostname' ? 'hostname' : 'description';
		$value  = $field == 'device_id' ? 'host.id' : "host.$column";
		$label  = $field == 'device_id' ? "CONCAT(host.description, ' (', host.id, ')')" : "host.$column";
		$rows   = db_fetch_assoc_prepared("SELECT DISTINCT $value AS value, $label AS label
			FROM host
			INNER JOIN plugin_hmib_hrSystem AS hrs
			ON hrs.host_id = host.id
			WHERE $label LIKE ? ESCAPE '!'" . hmib_host_filter_sql('host.id') . '
			ORDER BY label
			LIMIT 30', [$like]);
	} elseif (($field == 'process' || $field == 'package') && isset($tables[$view])) {
		$rows = db_fetch_assoc_prepared("SELECT DISTINCT name AS value, name AS label
			FROM {$tables[$view]}
			WHERE name != '' AND name LIKE ? ESCAPE '!'" . hmib_host_filter_sql('host_id') . '
			ORDER BY name
			LIMIT 30', [$like]);
	} else {
		return [];
	}

	return array_map(fn (array $row): array => ['value' => (string) $row['value'], 'label' => (string) $row['label']], (array) $rows);
}

/**
 * The filter document of a list of conditions that must all match.
 *
 * @param array $rows The conditions, as [field, operator, value] or, for a
 *                    group of which one must match, a list of those.
 *
 * @return string The document; empty without conditions.
 */
function hmib_search_document(array $rows): string {
	$condition = fn (array $row, string $join): array => ['join' => $join, 'negative' => false, 'field' => $row[0], 'operator' => $row[1], 'value' => $row[2]];

	$conditions = array_map(fn (array $row): array => is_array($row[0])
		? ['join' => 'AND', 'negative' => false, 'rows' => array_map(fn (array $one): array => $condition($one, 'OR'), $row)]
		: $condition($row, 'AND'), $rows);

	return cacti_sizeof($conditions) ? (string) json_encode(['version' => 1, 'conditions' => $conditions], JSON_INVALID_UTF8_SUBSTITUTE) : '';
}

/**
 * The search a list starts with: the user's own default, else the last week for
 * events and everything for the others.
 *
 * @param string $view The list, see hmib_search_fields().
 *
 * @return string The filter document; empty for everything.
 */
function hmib_search_default(string $view): string {
	return hmib_search_user_default($view) ?? (in_array($view, ['events', 'stability', 'software_events'], true) ? hmib_search_document([['time', 'last', '604800']]) : '');
}

/**
 * The search that a link of before the query builder asks for with its
 * parameters, such as device=49 or ostype=1&status=3. The dashboards link so.
 *
 * @param string $view The list, see hmib_search_fields().
 *
 * @return string|null The filter document; empty when every parameter means
 *                     All, and null when the request has none of them.
 */
function hmib_search_from_link(string $view): ?string {
	$fields = hmib_search_fields($view);
	$found  = false;
	$rows   = [];
	$spans  = ['1' => '86400', '7' => '604800', '30' => '2592000', '90' => '3months'];
	$links  = [
		'filter'      => ['device', 'contains'],
		'process'     => ['process', '='],
		'type'        => ['type', '='],
		'status'      => ['status', '='],
		'access'      => ['access', '='],
		'event'       => [isset($fields['change']) ? 'change' : 'event', '='],
		'site'        => ['site', '='],
		'device'      => ['device_id', '='],
		'ostype'      => ['ostype', '='],
		'template'    => ['template', '='],
		'change_days' => ['changed', 'last'],
	];

	foreach ($links as $name => $link) {
		if (!isset_request_var($name) || !isset($fields[$link[0]])) {
			continue;
		}

		$found = true;
		$value = get_nfilter_request_var($name);
		// An array fits no field, so the search is refused, not widened.
		$value = is_scalar($value) ? trim((string) $value) : '[]';

		// A text has no value for All.
		if ($value === '' || ($name != 'filter' && ($value === '-1' || $value === 'undefined'))) {
			continue;
		}

		if ($name == 'filter') {
			// The text of an old link was looked for in any of these.
			$main   = ['devices' => [], 'running' => ['process', 'parameters'], 'alarms' => ['subject', 'summary']][$view] ?? [array_key_first($fields)];
			$rows[] = array_map(fn (string $field): array => [$field, 'contains', $value], array_merge(['device', 'hostname'], $main));
		} elseif ($name == 'site') {
			$sites = array_map(fn (int $site): array => ['site', '=', (string) $site], hmib_summary_site_list($value));

			if (cacti_sizeof($sites)) {
				$rows[] = cacti_sizeof($sites) > 1 ? $sites : $sites[0];
			}
		} elseif ($name == 'event' && !isset(hmib_search_choices($view, $link[0])[$value])) {
			// The other views of the tab have events of their own.
			continue;
		} elseif ($name == 'status' && $value === '-2') {
			// Disabled is not a status that is ever stored.
			$rows[] = ['disabled', '=', '1'];
		} elseif ($name == 'change_days') {
			$rows[] = ['changed', 'last', $spans[$value] ?? $value];
		} elseif ($name != 'access' || $value !== '0') {
			$rows[] = [$link[0], $link[1], $value];
		}
	}

	if (isset($fields['time']) && ($found || isset_request_var('range'))) {
		$found = true;
		$range = isset_request_var('range') ? get_nfilter_request_var('range') : '7';

		if ($range !== '0') {
			$rows[] = ['time', 'last', is_scalar($range) ? ($spans[$range] ?? '604800') : '604800'];
		}
	}

	return $found ? hmib_search_document($rows) : null;
}

/**
 * The search of a list: the one requested, else the one of the parameters of a
 * link, else the one the session has, else the default. It is kept in the
 * session, and a new search starts on the first page.
 *
 * @param string    $view    The list, see hmib_search_fields().
 * @param string    $session The list's session prefix after sess_hmib_; the views
 *                           of the Process Events tab share theirs.
 * @param bool|null $paged   Whether the request has a page of its own; null to look.
 *
 * @return string The filter document, not validated; empty for everything.
 */
function hmib_search_request(string $view, string $session, ?bool $paged = null): string {
	$key    = 'sess_hmib_' . $session . '_query';
	$stored = $_SESSION[$key] ?? null;
	$query  = null;

	if (!isset_request_var('clear')) {
		if (isset_request_var('query')) {
			$query = get_nfilter_request_var('query');
			$query = is_string($query) ? $query : '[]';
		} else {
			$query = hmib_search_from_link($view);
		}

		if ($query === null && !isset_request_var('reset') && is_array($stored)
			&& ($stored[0] === $view || ($stored[1] !== hmib_search_default($stored[0]) && hmib_search_where($view, $stored[1])['error'] === ''))) {
			// Another view of the tab may lack a field of the search, and has a default of its own.
			$query = $stored[1];
		}
	}

	if ($query === null) {
		$query = hmib_search_default($view);

		$_SESSION['sess_hmib_saved_' . $view] = (int) read_user_setting('hmib_default_search_' . $view, 0);
	}

	if (is_array($stored) && $stored[1] !== $query && !($paged ?? isset_request_var('page'))) {
		set_request_var('page', '1');
		$_SESSION['sess_hmib_' . $session . '_page'] = '1';
	}

	if (isset_request_var('saved')) {
		$_SESSION['sess_hmib_saved_' . $view] = (int) get_filter_request_var('saved');
	}

	$_SESSION[$key] = [$view, $query];

	return $query;
}

/**
 * Compiles a search to the condition of a list's WHERE clause. A search that is
 * not valid finds nothing, instead of everything.
 *
 * @param string $view  The list, see hmib_search_fields().
 * @param string $query The filter document; empty for everything.
 *
 * @return array{query: string, sql: string, params: array, error: string, rows: array}
 *         The SQL starts with ' AND ' unless it is empty; rows has the valid conditions.
 */
function hmib_search_where(string $view, string $query): array {
	if ($query === '') {
		return ['query' => '', 'sql' => '', 'params' => [], 'error' => '', 'rows' => []];
	}

	try {
		$filter = QueryBuilder::compile($query, hmib_search_fields($view));
	} catch (InvalidArgumentException $error) {
		return ['query' => $query, 'sql' => ' AND 1 = 0', 'params' => [], 'error' => __('This search is not valid, so nothing is listed. Correct it, or press Clear.', 'hmib'), 'rows' => []];
	}

	// In parentheses, or an OR would get around the Devices the user may see.
	return ['query' => $query, 'sql' => ' AND (' . $filter['sql'] . ')', 'params' => $filter['params'], 'error' => '', 'rows' => QueryBuilder::decode($query)];
}

/**
 * Whether a search has a condition on one of the fields, also in its groups.
 *
 * @param array    $rows   The conditions of hmib_search_where().
 * @param string[] $fields The field names.
 *
 * @return bool
 */
function hmib_search_uses(array $rows, array $fields): bool {
	foreach ($rows as $row) {
		if (isset($row['rows']) ? hmib_search_uses($row['rows'], $fields) : in_array($row['field'], $fields, true)) {
			return true;
		}
	}

	return false;
}

/**
 * The Device every row of a search is of, when the search names one.
 *
 * @param array $rows The conditions of hmib_search_where().
 *
 * @return int The host id; 0 when the rows can be of several Devices.
 */
function hmib_search_device(array $rows): int {
	$device = 0;

	foreach (array_values($rows) as $index => $row) {
		if ($index > 0 && $row['join'] == 'OR') {
			return 0;
		}

		if (($row['field'] ?? '') == 'device_id' && $row['operator'] == '=' && !($row['negative'] ?? false)) {
			$device = (int) $row['value'];
		}
	}

	return $device;
}

/**
 * The text to highlight in the rows: the first the search looks for.
 *
 * @param array $rows The conditions of hmib_search_where().
 *
 * @return string The text; empty for none.
 */
function hmib_search_highlight(array $rows): string {
	foreach ($rows as $row) {
		if ($row['negative'] ?? false) {
			continue;
		}

		$text = isset($row['rows']) ? hmib_search_highlight($row['rows']) : ($row['operator'] == 'contains' ? (string) $row['value'] : '');

		if ($text !== '') {
			return $text;
		}
	}

	return '';
}
