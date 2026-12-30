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
 * Warning/critical levels shared by the dashboard colours and the threshold
 * alarms, the memory calculation, and the storage ignore pattern.
 */

const HMIB_STORAGE_IGNORE_DEFAULT = '^/(snap|run|dev|sys|proc)(/|$)|squashfs|tmpfs|devfs';

/*
 * The plugin_hmib_types ids of the storage rows that are volumes: a fixed disk
 * (14), or a filesystem type (29-51) but iso9660 (38) and RockRidge (39), as a
 * mounted ISO is always full. RAM, virtual memory (swap), buffers, cache and
 * the other memory rows an agent lists in hrStorage are not volumes.
 */
const HMIB_STORAGE_VOLUME_TYPES = [14, 29, 30, 31, 32, 33, 34, 35, 36, 37, 40, 41, 42, 43, 44, 45, 46, 47, 48, 49, 50, 51];

/**
 * The configured warning and critical percentages of one metric.
 *
 * @param string $metric One of 'cpu', 'memory' or 'storage'.
 *
 * @return array{warning: float, critical: float} The levels: 70 and 90 when never
 *                                                saved, 0 (off) when saved blank.
 */
function hmib_threshold_levels(string $metric): array {
	$levels = ['warning' => 70.0, 'critical' => 90.0];

	foreach ($levels as $level => $default) {
		$value = read_config_option('hmib_alert_' . $metric . '_' . $level);

		// never saved gives null, false or the settings default; '' was saved blank
		if ($value === '') {
			$levels[$level] = 0.0;
		} elseif (is_numeric($value)) {
			$levels[$level] = (float) $value;
		}
	}

	return $levels;
}

/**
 * The level a utilization percentage has reached.
 *
 * @param float  $percent The utilization percentage.
 * @param string $metric  One of 'cpu', 'memory' or 'storage'.
 *
 * @return string|null 'warning', 'critical', or null below both.
 */
function hmib_threshold_severity(float $percent, string $metric): ?string {
	$levels = hmib_threshold_levels($metric);

	// A level of 0 is off: no threshold, no alarm.
	foreach (['critical', 'warning'] as $level) {
		if ($levels[$level] > 0 && $percent >= $levels[$level]) {
			return $level;
		}
	}

	return null;
}

/**
 * RAM in use on one Device, not counting buffers and cached memory. RAM is the
 * largest type 12 row in bytes: net-snmp also reports many small allocator rows
 * as RAM, with their own allocation units.
 *
 * @param array $rows The Device's plugin_hmib_hrStorage rows (type, description,
 *                    size, used, allocationUnits).
 *
 * @return float|null The percentage (0-100, 2 decimals), or null without a sized RAM row.
 */
function hmib_memory_used_percent(array $rows): ?float {
	$ram         = null;
	$total       = 0.0;
	$reclaimable = 0.0;

	foreach ($rows as $row) {
		if (in_array($row['description'], ['Memory buffers', 'Cached memory'], true)) {
			$reclaimable += (float) $row['used'] * (float) $row['allocationUnits'];
		} elseif ((int) $row['type'] === 12 && (float) $row['size'] * (float) $row['allocationUnits'] > $total) {
			$ram   = $row;
			$total = (float) $row['size'] * (float) $row['allocationUnits'];
		}
	}

	if ($ram === null) {
		return null;
	}

	$used = (float) $ram['used'] * (float) $ram['allocationUnits'] - $reclaimable;

	return round(max(0.0, min(100.0, $used / $total * 100)), 2);
}

/**
 * The storage rows that can be alerted on: fixed disks and filesystem-typed
 * volumes with a size, not matching the ignore pattern. A mounted ISO
 * (iso9660, RockRidge) is always full, so it is never one.
 *
 * @param array       $rows   plugin_hmib_hrStorage rows (type, description, size).
 * @param string|null $ignore A delimited regex, or null to ignore nothing.
 *
 * @return array The matching rows.
 */
function hmib_storage_candidates(array $rows, ?string $ignore): array {
	return array_values(array_filter($rows, function (array $row) use ($ignore): bool {
		return in_array((int) $row['type'], HMIB_STORAGE_VOLUME_TYPES, true)
			&& (float) $row['size'] != 0
			&& ($ignore === null || !preg_match($ignore, (string) $row['description']));
	}));
}

/**
 * The SQL condition that a storage row is a volume, the rule of
 * hmib_storage_candidates() without its size and ignore pattern.
 *
 * @param string $column The trusted SQL of the row's type column, such as 'hrsto.type'.
 *
 * @return string The condition, of integers only.
 */
function hmib_storage_volume_sql(string $column): string {
	return $column . ' IN (' . implode(', ', array_map('intval', HMIB_STORAGE_VOLUME_TYPES)) . ')';
}

/**
 * Used space of one volume. A negative size or used is a signed overflow,
 * handled as in hmib_get_disk().
 *
 * @param array $row A plugin_hmib_hrStorage row (size, used).
 *
 * @return float|null The percentage, or null without a size.
 */
function hmib_storage_percent(array $row): ?float {
	$values = [];

	foreach (['size', 'used'] as $column) {
		$value           = (float) $row[$column];
		$values[$column] = $value >= 0 ? $value : abs($value) + 2147483647;
	}

	return $values['size'] > 0 ? $values['used'] / $values['size'] * 100 : null;
}

/**
 * A bare pattern as a delimited regex. The delimiter is a control character, so
 * that '/' and '#' need no escaping.
 *
 * @param string $pattern The pattern without delimiters.
 *
 * @return string|null The regex, or null when empty or it does not compile.
 */
function hmib_storage_regex(string $pattern): ?string {
	$regex = "\x01" . $pattern . "\x01";

	if ($pattern === '') {
		return null;
	}

	// not '@': under PHP 8 it reaches Cacti 1.2.29-1.2.30's handler, which logs it
	set_error_handler(static fn (): bool => true);

	try {
		$valid = preg_match($regex, '') !== false;
	} finally {
		restore_error_handler();
	}

	return $valid ? $regex : null;
}

/**
 * The regex matching storage volumes that are never alerted on. A saved pattern
 * that does not compile gives the last valid one, which the main server puts
 * back: a remote may get the invalid one before that happens.
 *
 * @return string|null The regex, or null when the pattern is empty.
 */
function hmib_storage_ignore_pattern(): ?string {
	$pattern = read_config_option('hmib_alert_storage_ignore');

	// null or false: never saved, and the settings defaults are not loaded
	if ($pattern === null || $pattern === false) {
		$pattern = HMIB_STORAGE_IGNORE_DEFAULT;
	}

	$regex = hmib_storage_regex((string) $pattern);

	if ($regex !== null || $pattern === '') {
		return $regex;
	}

	$valid = read_config_option('hmib_alert_storage_ignore_valid');

	return hmib_storage_regex(is_string($valid) ? $valid : HMIB_STORAGE_IGNORE_DEFAULT);
}

/**
 * The version of an enabled thold that is too old for thold mode: before 2.0
 * thold has no template API (includes/functions.php).
 *
 * @return string|null The version; null when thold is disabled, 2.0 or later, or
 *                     its version cannot be read.
 */
function hmib_thold_outdated(): ?string {
	global $hmib_thold_version;

	if (!api_plugin_is_enabled('thold')) {
		return null;
	}

	// once per process; a test unsets it
	$hmib_thold_version ??= (string) db_fetch_cell_prepared('SELECT version FROM plugin_config WHERE directory = ?', ['thold']);

	// a failed read is not old: it must not switch modes
	return $hmib_thold_version !== '' && version_compare($hmib_thold_version, '2.0', '<') ? $hmib_thold_version : null;
}

/**
 * Who raises threshold alarms: thold 2.0 or later when it is enabled, otherwise hmib.
 *
 * @return string 'thold' or 'native'.
 */
function hmib_threshold_mode(): string {
	return api_plugin_is_enabled('thold') && hmib_thold_outdated() === null ? 'thold' : 'native';
}
