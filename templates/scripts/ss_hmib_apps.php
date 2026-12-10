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
 * Host MIB - Device Level Application Stats: the processes one Device runs,
 * from the tables the Host MIB plugin collects. Installed by the package as
 * <path_cacti>/scripts/ss_hmib_apps.php.
 */

// The command line entry; the plugin tests load the functions as the script server does.
// @codeCoverageIgnoreStart
if (!isset($called_by_script_server)) {
	require(__DIR__ . '/../include/cli_check.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array('ss_hmib_apps', $_SERVER['argv']);
}
// @codeCoverageIgnoreEnd

/**
 * Answer the data query for one Device.
 *
 * @param int|string $host_id The Cacti host id.
 * @param string     $cmd     index, num_indexes, query or get.
 * @param string     $arg1    The field to query, or the column to get.
 * @param string     $arg2    The index (process name) to get.
 *
 * @return int|string|null The value for get and num_indexes.
 */
function ss_hmib_apps($host_id = 0, $cmd = 'index', $arg1 = '', $arg2 = '') {
	$host_id = (int) $host_id;

	if ($cmd == 'index') {
		foreach (ss_hmib_apps_getnames($host_id) as $name) {
			print $name . "\n";
		}
	} elseif ($cmd == 'num_indexes') {
		return cacti_sizeof(ss_hmib_apps_getnames($host_id));
	} elseif ($cmd == 'query') {
		$arr = ss_hmib_apps_getinfo($host_id, $arg1);

		foreach (ss_hmib_apps_getnames($host_id) as $name) {
			if (isset($arr[$name])) {
				print $name . '!' . $arr[$name] . "\n";
			}
		}
	} elseif ($cmd == 'get') {
		return ss_hmib_apps_getvalue(rtrim($arg2, "\r\n"), $host_id, $arg1);
	}

	return null;
}

/**
 * The value of one column for one process name on one Device.
 *
 * @param string $index   The process name.
 * @param int    $host_id The Cacti host id.
 * @param string $column  perfCpu, perfMemory or running.
 *
 * @return string The value, 0 when the process is not running, or U for an
 *                unknown column.
 */
function ss_hmib_apps_getvalue($index, $host_id, $column) {
	$columns = array(
		'perfCpu'    => 'SUM(perfCpu)',
		'perfMemory' => 'SUM(perfMemory)',
		'running'    => 'COUNT(*)',
	);

	if (!isset($columns[$column])) {
		return 'U';
	}

	$value = db_fetch_cell_prepared('SELECT ' . $columns[$column] . '
		FROM plugin_hmib_hrSWRun
		WHERE name = ?
		AND host_id = ?',
		array($index, (int) $host_id));

	return is_numeric($value) ? (string) $value : '0';
}

/**
 * The names of the processes seen on one Device.
 *
 * @param int $host_id The Cacti host id.
 *
 * @return array<int, string>
 */
function ss_hmib_apps_getnames($host_id) {
	return array_column(db_fetch_assoc_prepared("SELECT DISTINCT name
		FROM plugin_hmib_hrSWRun_last_seen
		WHERE name != ''
		AND name NOT LIKE '128%'
		AND name != 'System Idle Process'
		AND host_id = ?
		ORDER BY name",
		array((int) $host_id)), 'name');
}

/**
 * One input field of the processes seen on one Device, keyed by name.
 *
 * @param int    $host_id        The Cacti host id.
 * @param string $info_requested appName or index.
 *
 * @return array<string, string>
 */
function ss_hmib_apps_getinfo($host_id, $info_requested) {
	if ($info_requested != 'appName' && $info_requested != 'index') {
		return array();
	}

	$names = ss_hmib_apps_getnames($host_id);

	return array_combine($names, $names);
}
