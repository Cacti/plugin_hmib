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
		} elseif (!hmib_all_devices_allowed($user_id)) {
			// get_allowed_devices() is not used: it skips the policies whenever
			// get_simple_device_perms() answers true, wrongly for exceptions.
			$where   = get_policy_where(read_config_option('graph_auth_method'), get_policies($user_id), 'WHERE h.id > 0');
			$allowed = array_map('intval', array_column(db_fetch_assoc("SELECT DISTINCT h.id
				FROM host AS h
				LEFT JOIN graph_local AS gl
				ON h.id = gl.host_id
				LEFT JOIN graph_templates AS gt
				ON gt.id = gl.graph_template_id
				LEFT JOIN host_template AS ht
				ON h.host_template_id = ht.id
				$where"), 'id'));
		}
	}

	return $allowed;
}

/**
 * Whether a Device policy of the user, or of an enabled group of the user,
 * allows every Device without exceptions. Cacti grants what any one of these
 * policies grants, so the Device list is not needed then. Core's
 * get_simple_device_perms() is not used: on Cacti 1.2.x it counts tree
 * exceptions instead of Device exceptions.
 *
 * @param int $user_id The Cacti user id.
 *
 * @return bool
 */
function hmib_all_devices_allowed(int $user_id): bool {
	return db_fetch_cell_prepared("SELECT COUNT(*)
		FROM (
			SELECT ua.id
			FROM user_auth AS ua
			WHERE ua.id = ?
			AND ua.policy_hosts = 1
			AND NOT EXISTS (
				SELECT 1
				FROM user_auth_perms AS uap
				WHERE uap.user_id = ua.id
				AND uap.type = 3
			)
			UNION ALL
			SELECT uag.id
			FROM user_auth_group AS uag
			INNER JOIN user_auth_group_members AS uagm
			ON uagm.group_id = uag.id
			WHERE uagm.user_id = ?
			AND uag.enabled = 'on'
			AND uag.policy_hosts = 1
			AND NOT EXISTS (
				SELECT 1
				FROM user_auth_group_perms AS uagp
				WHERE uagp.group_id = uag.id
				AND uagp.type = 3
			)
		) AS allow_all",
		[$user_id, $user_id]) > 0;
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
