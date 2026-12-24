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

chdir('../../');
include('./include/auth.php');
require_once(__DIR__ . '/setup.php');
require_once(__DIR__ . '/includes/permissions.php');

$hmib_watch_actions = [
	1 => __('Delete', 'hmib'),
	2 => __('Enable', 'hmib'),
	3 => __('Disable', 'hmib')
];

// set default action
set_default_action('');

switch (get_nfilter_request_var('action')) {
	case 'save':
		// Cacti checks the CSRF token of a POST only
		if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset_request_var('save_component_watch')) {
			hmib_watch_form_save();
		}

		header('Location: hmib_watch.php?header=false');
		exit;
	case 'actions':
		hmib_watch_form_actions();

		break;
	case 'edit':
		top_header();
		hmib_watch_edit();
		bottom_footer();

		break;
	default:
		top_header();
		hmib_watch_list();
		bottom_footer();

		break;
}

/**
 * The match types with their labels.
 *
 * @return array<string, string>
 */
function hmib_watch_match_labels(): array {
	return array_combine(HMIB_WATCH_MATCH_TYPES, [__('Exact', 'hmib'), __('Wildcard', 'hmib')]);
}

/**
 * The severities with their labels.
 *
 * @return array<string, string>
 */
function hmib_watch_severity_labels(): array {
	return array_combine(HMIB_WATCH_SEVERITIES, [__('Critical', 'hmib'), __('Major', 'hmib'), __('Minor', 'hmib'), __('Warning', 'hmib')]);
}

/**
 * One rule, when the user may manage it: a rule of one Device needs access to
 * that Device.
 *
 * @param int $rule_id The rule id.
 *
 * @return array Empty when there is no such rule for this user.
 */
function hmib_watch_get_rule(int $rule_id): array {
	$rule = db_fetch_row_prepared('SELECT * FROM plugin_hmib_watch WHERE id = ?', [$rule_id]);

	if (!cacti_sizeof($rule) || ($rule['host_id'] > 0 && !hmib_host_allowed((int) $rule['host_id']))) {
		return [];
	}

	return $rule;
}

/**
 * Validates the posted edit form, stores the rule and redirects.
 *
 * @return void
 */
function hmib_watch_form_save(): void {
	$id = (int) get_filter_request_var('id');

	if ($id > 0 && !cacti_sizeof(hmib_watch_get_rule($id))) {
		return;
	}

	$save = [
		'id'           => $id,
		'name'         => trim((string) get_nfilter_request_var('name')),
		'match_type'   => (string) get_nfilter_request_var('match_type'),
		'host_type_id' => (int) get_filter_request_var('host_type_id'),
		'host_id'      => (int) get_filter_request_var('host_id'),
		'min_count'    => (int) get_filter_request_var('min_count'),
		'severity'     => (string) get_nfilter_request_var('severity'),
		'enabled'      => isset_request_var('enabled') && get_nfilter_request_var('enabled') === 'on' ? 'on' : '',
		'description'  => trim((string) get_nfilter_request_var('description'))
	];

	$valid = [
		'name'         => $save['name'] !== '' && mb_strlen($save['name']) <= 64 && !str_contains($save['name'], '/'),
		'match_type'   => in_array($save['match_type'], HMIB_WATCH_MATCH_TYPES, true),
		'host_type_id' => $save['host_type_id'] === 0 || ($save['host_type_id'] > 0
			&& db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = ?', [$save['host_type_id']]) > 0),
		'host_id'      => $save['host_id'] === 0 || ($save['host_id'] > 0 && hmib_host_allowed($save['host_id'])
			&& db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE id = ?', [$save['host_id']]) > 0),
		'min_count'    => $save['min_count'] >= 1 && $save['min_count'] <= 1000,
		'severity'     => in_array($save['severity'], HMIB_WATCH_SEVERITIES, true),
		'description'  => mb_strlen($save['description']) <= 255
	];

	// keeps what was typed for the form to show again
	foreach ($save as $field => $value) {
		$_SESSION['sess_field_values'][$field] = $value;
	}

	foreach (array_keys($valid, false, true) as $field) {
		$_SESSION['sess_error_fields'][$field] = $field;
	}

	if (in_array(false, $valid, true)) {
		if (str_contains($save['name'], '/')) {
			raise_message('hmib_watch_slash', __('A process name cannot contain "/": only the part before the first "/" of a reported name is kept.', 'hmib'), MESSAGE_LEVEL_ERROR);
		} else {
			raise_message(3);
		}

		header('Location: hmib_watch.php?header=false&action=edit&id=' . $id);
		exit;
	}

	$saved = sql_save($save, 'plugin_hmib_watch');

	if (!$saved) {
		raise_message(2);
		header('Location: hmib_watch.php?header=false&action=edit&id=' . $id);
		exit;
	}

	kill_session_var('sess_field_values');
	raise_message(1);

	if ($save['enabled'] !== 'on') {
		hmib_watch_rule_removed((int) $saved);
	}

	header('Location: hmib_watch.php?header=false&action=edit&id=' . (int) $saved);
	exit;
}

/**
 * The bulk actions: shows the confirmation for the checked rules, or on the
 * confirmed POST deletes, enables or disables them.
 *
 * @return void
 */
function hmib_watch_form_actions(): void {
	global $hmib_watch_actions;

	$action = (int) get_filter_request_var('drp_action');

	// Cacti checks the CSRF token of a POST only
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($hmib_watch_actions[$action])) {
		header('Location: hmib_watch.php?header=false');
		exit;
	}

	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		foreach ($selected_items ?: [] as $item) {
			$id = (int) $item;

			if (!cacti_sizeof(hmib_watch_get_rule($id))) {
				continue;
			}

			if ($action === 1) {
				db_execute_prepared('DELETE FROM plugin_hmib_watch WHERE id = ?', [$id]);
			} else {
				db_execute_prepared('UPDATE plugin_hmib_watch SET enabled = ? WHERE id = ?', [$action === 2 ? 'on' : '', $id]);
			}

			if ($action !== 2) {
				hmib_watch_rule_removed($id);
			}
		}

		header('Location: hmib_watch.php?header=false');
		exit;
	}

	$list = '';
	$ids  = [];

	foreach (array_keys($_POST) as $var) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			$rule = hmib_watch_get_rule((int) $matches[1]);

			if (cacti_sizeof($rule)) {
				$list .= '<li>' . html_escape($rule['name']) . '</li>';
				$ids[] = $matches[1];
			}
		}
	}

	if (!cacti_sizeof($ids)) {
		raise_message(40);
		header('Location: hmib_watch.php?header=false');
		exit;
	}

	$prompts = [
		1 => __('Click \'Continue\' to Delete the following Watch Rule(s)', 'hmib'),
		2 => __('Click \'Continue\' to Enable the following Watch Rule(s)', 'hmib'),
		3 => __('Click \'Continue\' to Disable the following Watch Rule(s)', 'hmib')
	];

	top_header();

	form_start('hmib_watch.php');

	html_start_box($hmib_watch_actions[$action], '60%', false, 3, 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompts[$action] . "</p>
			<ul class='itemList'>$list</ul>
		</td>
	</tr>
	<tr class='even'>
		<td colspan='2' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($ids) . "'>
			<input type='hidden' name='drp_action' value='" . $action . "'>
			<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo'>" . __esc('Cancel', 'hmib') . "</button>
			<button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Continue', 'hmib') . '</button>
		</td>
	</tr>';

	html_end_box();

	form_end();

	// Cacti core only auto-binds '.cactiReturnTo' as of 1.2.31.
	print "<script type='text/javascript' " . plugin_hmib_csp_nonce() . ">
		$(function() {
			$(document).off('click.cactiReturnTo', '.cactiReturnTo').on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
				event.preventDefault();
				cactiReturnTo($(this).attr('data-url'));
			});
		});
		</script>";

	bottom_footer();
}

/**
 * The add and edit form of one rule.
 *
 * @return void
 */
function hmib_watch_edit(): void {
	$id   = isset_request_var('id') ? (int) get_filter_request_var('id') : 0;
	$rule = $id > 0 ? hmib_watch_get_rule($id) : [];

	if ($id > 0 && !cacti_sizeof($rule)) {
		print __esc('Watch Rule not found', 'hmib');

		return;
	}

	// + keeps the numeric keys
	$types = [0 => __('Any', 'hmib')] + array_column(db_fetch_assoc("SELECT id, CONCAT(name, ' ', version) AS label
		FROM plugin_hmib_hrSystemTypes
		ORDER BY name, version"), 'label', 'id');

	$devices = [0 => __('Any', 'hmib')] + array_column(db_fetch_assoc("SELECT h.id, CONCAT(h.description, ' (', h.hostname, ')') AS label
		FROM host AS h" . hmib_host_filter_sql('h.id', ' WHERE ') . '
		ORDER BY h.description'), 'label', 'id');

	// A deleted OS type or Device must not silently turn into Any on the next
	// save: validation refuses it until another value is chosen.
	if (!empty($rule['host_type_id']) && !isset($types[$rule['host_type_id']])) {
		$types[$rule['host_type_id']] = __('Deleted OS Type (%d)', $rule['host_type_id'], 'hmib');
	}

	if (!empty($rule['host_id']) && !isset($devices[$rule['host_id']])) {
		$devices[$rule['host_id']] = __('Deleted Device (%d)', $rule['host_id'], 'hmib');
	}

	$fields = [
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => __('Process Name', 'hmib'),
			'description'   => __('The process that must be running, as the Device reports it (case-sensitive). A wildcard rule may use * and ?. Only the part before any / of a reported name is kept, so / is not allowed.', 'hmib'),
			'value'         => '|arg1:name|',
			'max_length'    => '64'
		],
		'match_type' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Match', 'hmib'),
			'description'   => __('How the process name is compared.', 'hmib'),
			'value'         => '|arg1:match_type|',
			'default'       => 'exact',
			'array'         => hmib_watch_match_labels()
		],
		'host_type_id' => [
			'method'        => 'drop_array',
			'friendly_name' => __('OS Type', 'hmib'),
			'description'   => __('Only watch Devices of this OS type.', 'hmib'),
			'value'         => '|arg1:host_type_id|',
			'default'       => '0',
			'array'         => $types
		],
		'host_id' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Device', 'hmib'),
			'description'   => __('Only watch this Device.', 'hmib'),
			'value'         => '|arg1:host_id|',
			'default'       => '0',
			'array'         => $devices
		],
		'min_count' => [
			'method'        => 'textbox',
			'friendly_name' => __('Minimum Running', 'hmib'),
			'description'   => __('Raise an alarm when fewer matching processes than this run, 1 to 1000.', 'hmib'),
			'value'         => '|arg1:min_count|',
			'default'       => '1',
			'max_length'    => '4',
			'size'          => '5'
		],
		'severity' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Severity', 'hmib'),
			'description'   => __('The severity of the alarm.', 'hmib'),
			'value'         => '|arg1:severity|',
			'default'       => 'major',
			'array'         => hmib_watch_severity_labels()
		],
		'enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled', 'hmib'),
			'description'   => __('Disabling a rule recovers its open alarms.', 'hmib'),
			'value'         => '|arg1:enabled|',
			// an unchecked stored value is empty, which would take the default
			'default'       => cacti_sizeof($rule) ? '' : 'on'
		],
		'description' => [
			'method'        => 'textbox',
			'friendly_name' => __('Description', 'hmib'),
			'description'   => __('Sent with the alarm.', 'hmib'),
			'value'         => '|arg1:description|',
			'max_length'    => '255'
		],
		'id' => [
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		],
		'save_component_watch' => [
			'method' => 'hidden',
			'value'  => '1'
		]
	];

	form_start('hmib_watch.php');

	html_start_box(cacti_sizeof($rule) ? __esc('Host MIB Watch Rule [edit: %s]', $rule['name'], 'hmib') : __('Host MIB Watch Rule [new]', 'hmib'), '100%', false, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['form_name' => 'chk'],
			'fields' => inject_form_variables($fields, $rule)
		]
	);

	html_end_box();

	form_save_button('hmib_watch.php', cacti_sizeof($rule) ? 'save' : 'create', 'id');
}

/**
 * The rule list with its filter and bulk actions.
 *
 * @return void
 */
function hmib_watch_list(): void {
	global $hmib_watch_actions;

	validate_store_request_vars([
		'rows'           => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-1', 'sentinels' => [-2]],
		'page'           => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
		'filter'         => ['filter' => FILTER_DEFAULT, 'pageset' => true, 'default' => ''],
		'sort_column'    => ['filter' => FILTER_CALLBACK, 'default' => 'name', 'options' => ['options' => 'sanitize_search_string']],
		'sort_direction' => ['filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => ['options' => 'sanitize_search_string']]
	], 'sess_hmib_watch');

	if (get_request_var('rows') == -1) {
		$row_limit = (int) read_config_option('num_rows_table');
	} elseif (get_request_var('rows') == -2) {
		$row_limit = 999999;
	} else {
		$row_limit = max(1, (int) get_request_var('rows'));
	}

	html_start_box(__('Host MIB Watch List Filters', 'hmib'), '100%', false, 3, 'center', 'hmib_watch.php?action=edit');
	hmib_watch_filter();
	html_end_box();

	$sql_where  = 'WHERE (w.host_id = 0 OR (1 = 1' . hmib_host_filter_sql('w.host_id') . '))';
	$sql_params = [];

	if (get_request_var('filter') != '') {
		$sql_where .= ' AND (w.name LIKE ? OR w.description LIKE ?)';
		$sql_params = array_fill(0, 2, '%' . get_request_var('filter') . '%');
	}

	$display_text = [
		'name'       => [__('Name', 'hmib'), 'ASC'],
		'match_type' => [__('Match', 'hmib'), 'ASC'],
		'type_name'  => [__('OS Type', 'hmib'), 'ASC'],
		'device'     => [__('Device', 'hmib'), 'ASC'],
		'min_count'  => [__('Minimum', 'hmib'), 'DESC'],
		'severity'   => [__('Severity', 'hmib'), 'ASC'],
		'enabled'    => [__('Enabled', 'hmib'), 'ASC']
	];

	// the column reaches the ORDER BY, so only a column this table shows is used
	set_request_var('sort_column', isset($display_text[get_request_var('sort_column')]) ? get_request_var('sort_column') : 'name');

	$sql_order = 'ORDER BY `' . get_request_var('sort_column') . '` ' . (get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC');
	$sql_limit = 'LIMIT ' . ($row_limit * (max(1, (int) get_request_var('page')) - 1)) . ', ' . $row_limit;

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_hmib_watch AS w $sql_where", $sql_params);

	$rules = db_fetch_assoc_prepared("SELECT w.*, t.name AS type_name, h.description AS device
		FROM plugin_hmib_watch AS w
		LEFT JOIN plugin_hmib_hrSystemTypes AS t ON t.id = w.host_type_id
		LEFT JOIN host AS h ON h.id = w.host_id
		$sql_where
		$sql_order
		$sql_limit", $sql_params);

	$nav = html_nav_bar('hmib_watch.php', MAX_DISPLAY_PAGES, get_request_var('page'), $row_limit, $total_rows, 8, __('Watch Rules', 'hmib'), 'page', 'main');

	form_start('hmib_watch.php');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));

	$matches    = hmib_watch_match_labels();
	$severities = hmib_watch_severity_labels();

	if (cacti_sizeof($rules)) {
		foreach ($rules as $rule) {
			$id     = $rule['id'];
			$type   = $rule['host_type_id'] > 0 ? ($rule['type_name'] ?? __('Deleted OS Type', 'hmib')) : __('Any', 'hmib');
			$device = $rule['host_id'] > 0 ? ($rule['device'] ?? __('Deleted Device (%d)', $rule['host_id'], 'hmib')) : __('Any', 'hmib');

			form_alternate_row('line' . $id, true);
			form_selectable_cell('<a class="linkEditMain" href="' . html_escape('hmib_watch.php?action=edit&id=' . $id) . '">' . html_escape($rule['name']) . '</a>', $id);
			form_selectable_ecell($matches[$rule['match_type']] ?? $rule['match_type'], $id);
			form_selectable_ecell($type, $id);
			form_selectable_ecell($device, $id);
			form_selectable_cell($rule['min_count'], $id);
			form_selectable_ecell($severities[$rule['severity']] ?? $rule['severity'], $id);
			form_selectable_cell($rule['enabled'] === 'on' ? __('Yes', 'hmib') : __('No', 'hmib'), $id);
			form_checkbox_cell($rule['name'], $id);
			form_end_row();
		}
	} else {
		print "<tr><td colspan='8'><em>" . __('No Watch Rules Found', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rules)) {
		print $nav;
	}

	draw_actions_dropdown($hmib_watch_actions);

	form_end();
}

/**
 * The list's filter box: search text and rows per page.
 *
 * @return void
 */
function hmib_watch_filter(): void {
	global $item_rows;

	?>
	<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
	$(function() {
		$('#watch').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});

		$('#rows').change(function() {
			applyFilter();
		});

		$('#clear').click(function() {
			loadPageNoHeader('hmib_watch.php?clear=true&header=false');
		});
	});

	function applyFilter() {
		loadPageNoHeader('hmib_watch.php?header=false&rows=' + $('#rows').val() + '&filter=' + encodeURIComponent($('#filter').val()));
	}
	</script>
	<tr class='even'>
		<td>
			<form id='watch'>
			<table class='filterTable' role='presentation'>
				<tr>
					<td>
						<label for='filter'><?php print __('Search', 'hmib'); ?></label>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print html_escape_request_var('filter'); ?>'>
					</td>
					<td>
						<label for='rows'><?php print __('Rules', 'hmib'); ?></label>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {?> selected<?php }?>><?php print __('Default', 'hmib'); ?></option>
							<option value='-2'<?php if (get_request_var('rows') == '-2') {?> selected<?php }?>><?php print __('All', 'hmib'); ?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . html_escape($key) . "'" . (get_request_var('rows') == $key ? ' selected' : '') . '>' . html_escape($value) . '</option>';
								}
							}
	?>
						</select>
					</td>
					<td>
						<span>
							<button id='refresh' type='submit' class='ui-button ui-corner-all ui-widget'><?php print __('Go', 'hmib'); ?></button>
							<button id='clear' type='button' class='ui-button ui-corner-all ui-widget'><?php print __('Clear', 'hmib'); ?></button>
						</span>
					</td>
				</tr>
			</table>
			</form>
		</td>
	</tr>
	<?php
}
