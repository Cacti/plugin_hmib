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
 * The searches users keep of the Host MIB lists. A search is of its owner alone,
 * or global: everyone may use it, and the Host MIB administrators change it.
 */

/**
 * Creates the table of the saved searches, in which a global search is of no
 * user, or gives an existing one its unique key. Called on install, upgrade and
 * every poller run.
 *
 * @return void
 */
function hmib_searches_setup(): void {
	// Asked first, as api_plugin_db_table_create() compares the columns of an existing table on every call.
	if (hmib_sync_table_exists('plugin_hmib_searches', false)) {
		if (!db_index_exists('plugin_hmib_searches', 'name')) {
			db_execute("UPDATE plugin_hmib_searches SET user_id = 0 WHERE is_global = 'on'");

			// Of a name that is there more than once, the newest search keeps it.
			$older = db_fetch_assoc('SELECT DISTINCT older.id, older.user_id, older.is_global, older.view, older.name
				FROM plugin_hmib_searches AS older
				INNER JOIN plugin_hmib_searches AS newer
				ON newer.user_id = older.user_id
				AND newer.is_global = older.is_global
				AND newer.view = older.view
				AND newer.name = older.name
				AND newer.id > older.id');

			foreach ($older ?: [] as $search) {
				$try = 1;

				// A name that a user already gave to another search would keep the key from being added.
				do {
					$ending = '_upgrade_' . $search['id'] . ($try > 1 ? '_' . $try : '');
					$name   = mb_substr($search['name'], 0, 128 - strlen($ending)) . $ending;
					$try++;
				} while (db_fetch_cell_prepared('SELECT COUNT(*)
					FROM plugin_hmib_searches
					WHERE user_id = ?
					AND is_global = ?
					AND view = ?
					AND name = ?',
					[$search['user_id'], $search['is_global'], $search['view'], $name]) > 0);

				db_execute_prepared('UPDATE plugin_hmib_searches SET name = ? WHERE id = ?', [$name, $search['id']]);
			}

			db_execute('ALTER TABLE plugin_hmib_searches ADD UNIQUE INDEX name (user_id, is_global, view, name), DROP INDEX user_view');
		}

		return;
	}

	api_plugin_db_table_create('hmib', 'plugin_hmib_searches', [
		'columns'     => [
			['name' => 'id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true],
			['name' => 'user_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0'],
			['name' => 'view', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''],
			['name' => 'name', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''],
			['name' => 'query', 'type' => 'text', 'NULL' => false],
			['name' => 'is_global', 'type' => 'char(2)', 'NULL' => false, 'default' => ''],
		],
		'primary'     => 'id',
		'unique_keys' => [
			['name' => 'name', 'columns' => ['user_id', 'is_global', 'view', 'name']],
		],
		'type'        => 'InnoDB',
		'comment'     => 'Saved searches of the Host MIB lists',
	]);
}

/**
 * Whether the user may save, change and delete global searches.
 *
 * @return bool
 */
function hmib_searches_admin(): bool {
	return hmib_user_realm_allowed(hmib_permission_user(), 'hmib_types.php');
}

/**
 * The saved searches of a list that the user may use: their own and the global.
 *
 * @param string $view The list, see hmib_search_fields().
 *
 * @return array The rows id, name, query and is_global, sorted by name.
 */
function hmib_searches(string $view): array {
	return (array) db_fetch_assoc_prepared("SELECT id, name, query, is_global
		FROM plugin_hmib_searches
		WHERE view = ?
		AND (user_id = ? OR is_global = 'on')
		ORDER BY name, id",
		[$view, hmib_permission_user()]);
}

/**
 * Saves a search under a name. A search of the same list and name is replaced:
 * the user's own, or the global one when this is global.
 *
 * @param string $view    The list, see hmib_search_fields().
 * @param string $name    The name, 1 to 128 characters.
 * @param string $query   The filter document; empty for everything.
 * @param bool   $global  Whether everyone may use it.
 * @param bool   $default Whether the list starts with it for this user.
 *
 * @return string The error; empty when it is saved.
 */
function hmib_search_store(string $view, string $name, string $query, bool $global, bool $default): string {
	if ($name === '' || mb_strlen($name) > 128) {
		return __('Enter a name of 1 to 128 characters.', 'hmib');
	}

	if (!in_array($view, HMIB_SEARCH_VIEWS, true) || hmib_search_where($view, $query)['error'] !== '') {
		return __('This search is not valid, so it is not saved.', 'hmib');
	}

	if ($global && !hmib_searches_admin()) {
		return __('Only a Host MIB administrator may save a search for everyone.', 'hmib');
	}

	// One statement, so that two saves of a name at once cannot add it twice. Without the
	// unique key, before the first poller run after a source update, it would always add one.
	$saved = db_index_exists('plugin_hmib_searches', 'name') && db_execute_prepared('INSERT INTO plugin_hmib_searches (user_id, view, name, query, is_global)
		VALUES (?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), query = VALUES(query)',
		[$global ? 0 : hmib_permission_user(), $view, $name, $query, $global ? 'on' : '']);

	if (!$saved) {
		return __('The search could not be saved. Please try again.', 'hmib');
	}

	$id = (int) db_fetch_insert_id();

	$_SESSION['sess_hmib_saved_' . $view] = $id;

	if ($default) {
		set_user_setting('hmib_default_search_' . $view, (string) $id);
	} elseif ((int) read_user_setting('hmib_default_search_' . $view, 0) === $id) {
		set_user_setting('hmib_default_search_' . $view, '0');
	}

	return '';
}

/**
 * Deletes a saved search: the user's own, or a global one by an administrator.
 *
 * @param int $id The id of the search.
 *
 * @return string The error; empty when it is deleted.
 */
function hmib_search_delete(int $id): string {
	$search = db_fetch_row_prepared('SELECT user_id, is_global FROM plugin_hmib_searches WHERE id = ?', [$id]);

	if (!cacti_sizeof($search) || !($search['is_global'] === 'on' ? hmib_searches_admin() : (int) $search['user_id'] === hmib_permission_user())) {
		return __('You may not delete this search, or it is already deleted.', 'hmib');
	}

	db_execute_prepared('DELETE FROM plugin_hmib_searches WHERE id = ?', [$id]);

	return '';
}

/**
 * The search the user has made the start of a list.
 *
 * @param string $view The list, see hmib_search_fields().
 *
 * @return string|null The filter document; null without one, or when it is
 *                     deleted, no longer global or no longer valid.
 */
function hmib_search_user_default(string $view): ?string {
	$id = (int) read_user_setting('hmib_default_search_' . $view, 0);

	if ($id > 0) {
		foreach (hmib_searches($view) as $search) {
			if ((int) $search['id'] === $id && hmib_search_where($view, $search['query'])['error'] === '') {
				return $search['query'];
			}
		}
	}

	return null;
}

/**
 * Answers the Save and Delete buttons of the saved searches.
 *
 * @param string $action search_save or search_delete.
 *
 * @return string A JSON status document.
 */
function hmib_searches_ajax(string $action): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$text = function (string $name): string {
		$value = get_nfilter_request_var($name);

		return is_string($value) ? trim($value) : '';
	};

	$error = $action == 'search_delete'
		? hmib_search_delete((int) $text('id'))
		: hmib_search_store($text('view'), $text('name'), $text('query'), $text('global') === 'on', $text('default') === 'on');

	return (string) json_encode($error === '' ? ['ok' => true] : ['error' => $error]);
}
