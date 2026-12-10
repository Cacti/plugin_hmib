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
 * Cacti per-device permissions for the Host MIB views. hmib.php appends the
 * fragment from hmib_host_filter_sql() to every query that returns data of a
 * Device, so a user only sees the Devices Cacti allows them elsewhere.
 */

/**
 * The Devices the current user may see, worked out once per request.
 *
 * @param bool $reset Forget the cached answer (for tests).
 *
 * @return int[]|null Null when the user may see every Device, otherwise the
 *                    allowed host ids (possibly none).
 */
function hmib_allowed_hosts(bool $reset = false): ?array {
	static $allowed = false;

	if ($reset) {
		$allowed = false;
	}

	if ($allowed !== false) {
		return $allowed;
	}

	$allowed = null;

	if ((int) read_config_option('auth_method') !== 0) {
		$user_id = (int) ($_SESSION['sess_user_id'] ?? 0);

		if ($user_id <= 0) {
			$allowed = [];
		} elseif (!get_simple_device_perms($user_id)) {
			// -1 rows: fetch the list without the count query.
			$rows    = -1;
			$allowed = array_map('intval', array_column(get_allowed_devices('', '', '', $rows), 'id'));
		}
	}

	return $allowed;
}

/**
 * SQL condition restricting a host id column to the Devices the current user
 * may see. The ids are integers, so they are written into the SQL directly.
 *
 * @param string $column The host id column, for example 'hrs.host_id'.
 * @param string $glue   What joins the condition to the query, ' AND ' or ' WHERE '.
 *
 * @return string An empty string when the user may see every Device.
 */
function hmib_host_filter_sql(string $column, string $glue = ' AND '): string {
	$allowed = hmib_allowed_hosts();

	if ($allowed === null) {
		return '';
	}

	if (!cacti_sizeof($allowed)) {
		return $glue . '1 = 0';
	}

	return $glue . $column . ' IN (' . implode(',', $allowed) . ')';
}

/**
 * Whether the current user may see one Device.
 *
 * @param int $host_id The host id.
 *
 * @return bool True when the Device is allowed.
 */
function hmib_host_allowed(int $host_id): bool {
	$allowed = hmib_allowed_hosts();

	return $allowed === null || in_array($host_id, $allowed, true);
}
