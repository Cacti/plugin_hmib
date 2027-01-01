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

// The largest OS type id an import takes: the id column goes to 4294967295, and at its end no new type gets an id.
const HMIB_HOST_TYPE_MAX_ID = 2147483647;

/**
 * Assigns a host type to the devices that have none, the one the poller would
 * give them: the last type in id order whose sysObjectID pattern starts the
 * device's sysObjectID and whose sysDescr pattern it contains (LIKE). The
 * stored host types are tried from the highest id down, one UPDATE each, and
 * only devices whose host_type is 0 are touched, so a device that has a type
 * keeps it and the first match from the top, the last in id order, sticks.
 *
 * Called from rescan_types() when at least one device with a reported
 * sysObjectID and sysDescr has no host type.
 *
 * @return void
 */
function hmib_assign_host_types(): void {
	$known_types = db_fetch_assoc('SELECT id, sysDescrMatch, sysObjectID
		FROM plugin_hmib_hrSystemTypes
		ORDER BY id DESC');

	if (!cacti_sizeof($known_types)) {
		return;
	}

	foreach ($known_types as $known) {
		db_execute_prepared('UPDATE plugin_hmib_hrSystem
			SET host_type = ?
			WHERE host_type = 0
			AND sysObjectID LIKE ?
			AND sysDescr LIKE ?',
			[
				$known['id'],
				$known['sysObjectID'] . '%',
				'%' . $known['sysDescrMatch'] . '%'
			]);
	}
}

/**
 * Sets the Devices whose OS type no longer exists back to no type (0), so that
 * a rescan or the next poll can match them again. Devices keep a deleted type
 * otherwise: the poller only ever sets the type of a Device that matches one.
 *
 * Called from rescan_types() before matching the unclassified Devices.
 *
 * @return void
 */
function hmib_clear_missing_host_types(): void {
	db_execute('UPDATE plugin_hmib_hrSystem AS hrs
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id = hrs.host_type
		SET hrs.host_type = 0
		WHERE hrs.host_type != 0
		AND hrst.id IS NULL');
}

/**
 * The OS type, other than the one given, that has these match patterns. The
 * pair of patterns is the key of plugin_hmib_hrSystemTypes, so a save with the
 * patterns of another type would overwrite that type.
 *
 * @param string $sysObjectID   The sysObjectID pattern.
 * @param string $sysDescrMatch The sysDescr pattern.
 * @param int    $host_type_id  The type being saved, 0 for a new one.
 *
 * @return array The id, name and version of the other type; empty when there is none.
 */
function hmib_host_type_conflict(string $sysObjectID, string $sysDescrMatch, int $host_type_id = 0): array {
	$row = db_fetch_row_prepared('SELECT id, name, version
		FROM plugin_hmib_hrSystemTypes
		WHERE sysObjectID = ?
		AND sysDescrMatch = ?
		AND id != ?',
		[$sysObjectID, $sysDescrMatch, $host_type_id]);

	return is_array($row) ? $row : [];
}

/**
 * Adds an OS type. A plain INSERT, as core's sql_save() would update a type
 * that took the same patterns meanwhile. The id column has no unique index
 * (older versions could store one id twice), so an id given is checked in the
 * statement itself.
 *
 * @param array $type The trusted column names => values; with an 'id' only to
 *                    ask for that one.
 *
 * @return bool False when nothing was added: the database refused the row, such
 *              as for the patterns of another type, or another type has the id.
 */
function hmib_host_type_insert(array $type): bool {
	$marks  = implode(', ', array_fill(0, cacti_sizeof($type), '?'));
	$params = array_values($type);
	$source = 'VALUES (' . $marks . ')';

	if (isset($type['id'])) {
		$source   = 'SELECT ' . $marks . ' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM plugin_hmib_hrSystemTypes WHERE id = ?)';
		$params[] = $type['id'];
	}

	return db_execute_prepared('INSERT INTO plugin_hmib_hrSystemTypes
		(`' . implode('`, `', array_keys($type)) . '`) ' . $source,
		$params) && db_affected_rows() > 0;
}

/**
 * The watch rules that apply to one of the given OS types only. Once the type
 * is deleted such a rule matches no Device and raises no alarm.
 *
 * @param array $host_type_ids The plugin_hmib_hrSystemTypes ids.
 *
 * @return array Rows with id, name, enabled and host_type_id, by name.
 */
function hmib_host_type_watch_rules(array $host_type_ids): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $host_type_ids))));

	if (!cacti_sizeof($ids)) {
		return [];
	}

	$rules = db_fetch_assoc_prepared('SELECT id, name, enabled, host_type_id
		FROM plugin_hmib_watch
		WHERE host_type_id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')
		ORDER BY name, id',
		$ids);

	return is_array($rules) ? $rules : [];
}

/**
 * The warning the delete confirmation of OS types shows for the watch rules
 * that apply to them only.
 *
 * @param array $rules Rows of hmib_host_type_watch_rules().
 *
 * @return string HTML; empty when there are no rules.
 */
function hmib_host_type_delete_warning(array $rules): string {
	if (!cacti_sizeof($rules)) {
		return '';
	}

	$items = '';

	foreach ($rules as $rule) {
		$items .= '<li>' . html_escape((string) $rule['name']) . ($rule['enabled'] === 'on' ? '' : ' ' . __esc('(disabled)', 'hmib')) . '</li>';
	}

	return '<p><strong>' . __esc('These watch rules apply to the OS Types above only. Once the types are deleted, the rules match no Device and raise no alarm until you give them another OS Type under Watch Lists:', 'hmib') . "</strong></p>
					<ul class='itemList'>" . $items . '</ul>';
}

/**
 * A value a user typed, such as an OS type name, for the text of a
 * raise_message(). Cacti 1.2.32 and later escape that text and offer
 * raise_message_html() for markup; older versions print it as HTML, so
 * there the value is escaped here.
 *
 * @param string    $value        The value.
 * @param bool|null $core_escapes Whether core escapes the message text; null
 *                                to tell from core.
 *
 * @return string The value to put in the message.
 */
function hmib_message_value(string $value, ?bool $core_escapes = null): string {
	$core_escapes ??= function_exists('raise_message_html');

	return $core_escapes ? $value : html_escape($value);
}
