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
 * Host MIB Summary Device - Host Type Stats: Device counts and usage per OS
 * type, from the tables the Host MIB plugin collects. Installed by the package
 * as <path_cacti>/scripts/ss_hmib_htypes.php.
 */

// The command line entry; the plugin tests load the functions as the script server does.
// @codeCoverageIgnoreStart
if (!isset($called_by_script_server)) {
	require(__DIR__ . '/../include/cli_check.php');

	array_shift($_SERVER['argv']);

	print call_user_func_array('ss_hmib_htypes', $_SERVER['argv']);
}
// @codeCoverageIgnoreEnd

/**
 * Answer the data query for every OS type that has Devices.
 *
 * @param string $cmd  index, num_indexes, query or get.
 * @param string $arg1 The field to query, or the column to get.
 * @param string $arg2 The index (OS type id) to get.
 *
 * @return int|string|null The value for get and num_indexes.
 */
function ss_hmib_htypes($cmd = 'index', $arg1 = '', $arg2 = '') {
	if ($cmd == 'index') {
		foreach (ss_hmib_htypes_getnames() as $id) {
			print $id . "\n";
		}
	} elseif ($cmd == 'num_indexes') {
		return cacti_sizeof(ss_hmib_htypes_getnames());
	} elseif ($cmd == 'query') {
		$arr = ss_hmib_htypes_getinfo($arg1);

		foreach (ss_hmib_htypes_getnames() as $id) {
			if (isset($arr[$id])) {
				print $id . '!' . $arr[$id] . "\n";
			}
		}
	} elseif ($cmd == 'get') {
		return ss_hmib_htypes_getvalue(trim($arg2), $arg1);
	}

	return null;
}

/**
 * The value of one column for one OS type.
 *
 * @param string $index  The OS type id.
 * @param string $column A Device status, or a sum, average or maximum.
 *
 * @return string The value, 0 when no Device has the type, or U for an
 *                unknown column, a non-numeric index, or a memory use that
 *                no Device of the type reports (NULL).
 */
function ss_hmib_htypes_getvalue($index, $column) {
	$statuses = array(
		'up'         => 'host.status = 3',
		'down'       => 'host.status = 1',
		'recovering' => 'host.status = 2',
		'disabled'   => "(host.disabled = 'on' OR host.status = 0)",
	);

	$aggregates = array(
		'users'    => 'SUM(users)',
		'num_cpus' => 'SUM(numCpus)',
		'avgCpu'   => 'AVG(cpuPercent)',
		'maxCpu'   => 'MAX(cpuPercent)',
		'avgMem'   => 'AVG(memUsed)',
		'maxMem'   => 'MAX(memUsed)',
		'avgSwap'  => 'AVG(swapUsed)',
		'maxSwap'  => 'MAX(swapUsed)',
		'avgProc'  => 'AVG(processes)',
		'maxProc'  => 'MAX(processes)',
	);

	if (!is_numeric($index)) {
		return 'U';
	}

	if (isset($statuses[$column])) {
		$value = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM plugin_hmib_hrSystem AS hrs
			INNER JOIN host
			ON host.id = hrs.host_id
			WHERE ' . $statuses[$column] . '
			AND hrs.host_type = ?',
			array((int) $index));
	} elseif (isset($aggregates[$column])) {
		$value = db_fetch_cell_prepared('SELECT ' . $aggregates[$column] . '
			FROM plugin_hmib_hrSystem AS hrs
			WHERE hrs.host_type = ?',
			array((int) $index));
	} else {
		return 'U';
	}

	// A memory use no agent of the type reports is unknown, not 0%.
	if ($value === null && in_array($column, array('avgMem', 'maxMem'), true)) {
		return 'U';
	}

	return is_numeric($value) ? (string) $value : '0';
}

/**
 * The ids of the OS types that have Devices.
 *
 * @return array<int, int>
 */
function ss_hmib_htypes_getnames() {
	return array_map('intval', array_column(db_fetch_assoc('SELECT DISTINCT hrst.id
		FROM plugin_hmib_hrSystemTypes AS hrst
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_type = hrst.id
		ORDER BY hrst.id'), 'id'));
}

/**
 * One input field of the OS types that have Devices, keyed by id.
 *
 * @param string $info_requested index, name or version.
 *
 * @return array<int, string>
 */
function ss_hmib_htypes_getinfo($info_requested) {
	$fields = array(
		'index'   => 'hrst.id',
		'name'    => 'hrst.name',
		'version' => 'hrst.version',
	);

	if (!isset($fields[$info_requested])) {
		return array();
	}

	$rows = db_fetch_assoc('SELECT DISTINCT hrst.id, ' . $fields[$info_requested] . ' AS value
		FROM plugin_hmib_hrSystemTypes AS hrst
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_type = hrst.id
		ORDER BY hrst.id');

	return array_column($rows, 'value', 'id');
}
