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
	3 => __('Disable', 'hmib'),
	4 => __('Rebaseline', 'hmib')
];

// What can be done with the baselines of one rule; Clear is offered on an open alarm.
$hmib_baseline_actions = [
	4 => __('Rebaseline', 'hmib'),
	5 => __('Accept Baseline', 'hmib'),
	6 => __('Clear Alarm', 'hmib')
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
	case 'ajax_processes':
		// Process names come from the Devices: never let a browser read them as HTML.
		header('Content-Type: application/json; charset=UTF-8');
		header('X-Content-Type-Options: nosniff');
		print hmib_watch_process_names();

		break;
	case 'baseline':
		hmib_watch_baseline_actions();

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
 * The names of the processes running now that contain the term, for the Process Name
 * field: those of the chosen Device and OS type, on the Devices the user may see.
 *
 * @return string A JSON array of at most 200 names.
 */
function hmib_watch_process_names(): string {
	$term    = isset_request_var('term') ? (string) get_nfilter_request_var('term') : '';
	$host_id = isset_request_var('host_id') ? (int) get_filter_request_var('host_id') : 0;
	$type_id = isset_request_var('host_type_id') ? (int) get_filter_request_var('host_type_id') : 0;

	// Binary, as names that differ in case only are different processes to a rule.
	$rows = db_fetch_assoc_prepared("SELECT DISTINCT CAST(hrswr.name AS BINARY) AS name
		FROM plugin_hmib_hrSWRun AS hrswr
		LEFT JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = hrswr.host_id
		WHERE hrswr.name != ''
		AND hrswr.name LIKE ?
		AND ? IN (0, hrswr.host_id)
		AND ? IN (0, hrs.host_type)" . hmib_host_filter_sql('hrswr.host_id') . '
		ORDER BY hrswr.name
		LIMIT 200',
		['%' . addcslashes($term, '\\%_') . '%', $host_id, $type_id]);

	return (string) json_encode(array_column($rows ?: [], 'name'), JSON_INVALID_UTF8_SUBSTITUTE);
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
 * What the memory and restart fields of a rule may hold: the values of a list, or the lowest and
 * highest number and whether it is a duration. 0, shown as blank, is always allowed.
 *
 * @return array<string, array>
 */
function hmib_watch_memory_limits(): array {
	$year = 366 * 86400;
	$mb   = 16 * 1024 * 1024;

	return [
		'memory_measure'     => [HMIB_WATCH_MEASURES],
		'memory_warmup'      => [60, $year, true],
		'growth_percent'     => [1, 10000, false],
		'growth_min_mb'      => [1, $mb, false],
		'growth_period'      => [120, $year, true],
		'growth_severity'    => [HMIB_WATCH_SEVERITIES],
		'sustained_mb'       => [1, $mb, false],
		'sustained_time'     => [60, $year, true],
		'sustained_severity' => [HMIB_WATCH_SEVERITIES],
		'repeated_mb'        => [1, $mb, false],
		'repeated_count'     => [1, 10000, false],
		'repeated_window'    => [60, $year, true],
		'repeated_severity'  => [HMIB_WATCH_SEVERITIES],
		'rapid_percent'      => [1, 10000, false],
		'rapid_min_mb'       => [1, $mb, false],
		'rapid_time'         => [1800, 86400, true],
		'rapid_severity'     => [HMIB_WATCH_SEVERITIES],
		'baseline_percent'   => [1, 10000, false],
		'baseline_min_mb'    => [1, $mb, false],
		'baseline_time'      => [60, $year, true],
		'baseline_learn'     => [3600, 90 * 86400, true],
		'baseline_severity'  => [HMIB_WATCH_SEVERITIES],
		'restart_uptime'     => [60, 86400, true],
		'restart_severity'   => [HMIB_WATCH_SEVERITIES],
	];
}

/**
 * A form field for a number or a duration of a memory condition.
 *
 * @param string $field       The rule column.
 * @param string $name        The label.
 * @param string $description The help text.
 * @param string $default     What a new rule starts with.
 * @param int    $length      The most characters it takes.
 *
 * @return array
 */
function hmib_watch_number_field(string $field, string $name, string $description, string $default, int $length): array {
	return [
		'method'        => 'textbox',
		'friendly_name' => $name,
		'description'   => $description,
		'value'         => '|arg1:' . $field . '|',
		'default'       => $default,
		'max_length'    => $length,
		'size'          => '8'
	];
}

/**
 * A form field for the severity of a memory condition.
 *
 * @param string $field       The rule column.
 * @param string $name        The label.
 * @param string $description The help text.
 * @param string $default     What a new rule starts with.
 *
 * @return array
 */
function hmib_watch_severity_field(string $field, string $name, string $description, string $default): array {
	return [
		'method'        => 'drop_array',
		'friendly_name' => $name,
		'description'   => $description,
		'value'         => '|arg1:' . $field . '|',
		'default'       => $default,
		'array'         => hmib_watch_severity_labels()
	];
}

/**
 * The memory conditions of a rule in a few words.
 *
 * @param array $rule The rule.
 *
 * @return string Empty when it has none.
 */
function hmib_watch_memory_text(array $rule): string {
	$texts = [
		'memory_growth'    => __('Growth over %s in %s', $rule['growth_percent'] . '%', hmib_duration_text((int) $rule['growth_period']), 'hmib'),
		'memory_sustained' => __('Over %d MB for %s', $rule['sustained_mb'], hmib_duration_text((int) $rule['sustained_time']), 'hmib'),
		'memory_repeated'  => __('Over %d MB %d times in %s', $rule['repeated_mb'], $rule['repeated_count'], hmib_duration_text((int) $rule['repeated_window']), 'hmib'),
	];

	$texts['memory_rapid']    = __('Up %s in %s', $rule['rapid_percent'] . '%', hmib_duration_text((int) $rule['rapid_time']), 'hmib');
	$texts['memory_baseline'] = __('%s above baseline for %s', $rule['baseline_percent'] . '%', hmib_duration_text((int) $rule['baseline_time']), 'hmib');

	return implode('; ', array_intersect_key($texts, array_flip(hmib_watch_memory_kinds($rule))));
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

	$text = function (string $field): string {
		return trim((string) get_nfilter_request_var($field));
	};

	$save = [
		'id'           => $id,
		'name'         => trim((string) get_nfilter_request_var('name')),
		'match_type'   => (string) get_nfilter_request_var('match_type'),
		'host_type_id' => (int) get_filter_request_var('host_type_id'),
		'host_id'      => (int) get_filter_request_var('host_id'),
		'min_count'    => (int) get_filter_request_var('min_count'),
		'severity'     => (string) get_nfilter_request_var('severity'),
		'enabled'      => isset_request_var('enabled') && get_nfilter_request_var('enabled') === 'on' ? 'on' : '',
		'description'  => $text('description'),
		'graph'        => isset_request_var('graph') && get_nfilter_request_var('graph') === 'on' ? 'on' : '',
		'notify'       => isset_request_var('notify') && get_nfilter_request_var('notify') === 'on' ? 'on' : '',
		'email'        => $text('email')
	];

	$emails = hmib_filter_emails($save['email']);

	$valid = [
		'name'         => $save['name'] !== '' && mb_strlen($save['name']) <= 64 && !str_contains($save['name'], '/'),
		'match_type'   => in_array($save['match_type'], HMIB_WATCH_MATCH_TYPES, true),
		'host_type_id' => $save['host_type_id'] === 0 || ($save['host_type_id'] > 0
			&& db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = ?', [$save['host_type_id']]) > 0),
		'host_id'      => $save['host_id'] === 0 || ($save['host_id'] > 0 && hmib_host_allowed($save['host_id'])
			&& db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE id = ?', [$save['host_id']]) > 0),
		'severity'     => in_array($save['severity'], HMIB_WATCH_SEVERITIES, true),
		'description'  => mb_strlen($save['description']) <= 255,
		'email'        => $emails !== false && strlen($emails) <= 255
	];

	$ticked = function (string $field): bool {
		return isset_request_var($field) && get_nfilter_request_var($field) === 'on';
	};

	$memory = $ticked('memory');
	$checks = [];

	foreach (array_keys(HMIB_WATCH_MEMORY_KINDS) as $kind) {
		$check          = substr($kind, strlen('memory_'));
		$checks[$check] = $memory && $ticked($check);
	}

	$save['rapid_manual'] = $ticked('rapid_manual') ? 'on' : '';

	// 'off', as the form takes an empty value for one that was not typed
	$typed = ['notify' => $save['notify'] ?: 'off', 'rapid_manual' => $save['rapid_manual'] ?: 'off'] + $save;

	foreach (['memory' => $memory] + $checks as $field => $on) {
		$typed[$field] = $on ? 'on' : 'off';
	}

	$save['email'] = (string) $emails;

	// Not a memory check: its fields are always read.
	$checks['restart'] = true;

	foreach (hmib_watch_memory_limits() as $field => $limit) {
		$typed[$field] = $text($field);

		if (is_array($limit[0])) {
			$save[$field]  = $typed[$field];
			$valid[$field] = in_array($save[$field], $limit[0], true);

			continue;
		}

		if (!($checks[strstr($field, '_', true)] ?? $memory)) {
			$save[$field]  = 0;
			$valid[$field] = true;

			continue;
		}

		[$min, $max, $duration] = $limit;

		$value         = $duration ? hmib_duration_seconds($typed[$field]) : (preg_match('/\A\d{0,8}\z/', $typed[$field]) ? (int) $typed[$field] : null);
		$save[$field]  = (int) $value;
		$valid[$field] = $value !== null && ($value === 0 || ($value >= $min && $value <= $max));
	}

	// A check that is turned on needs all its fields.
	foreach (HMIB_WATCH_MEMORY_KINDS as $kind => $columns) {
		foreach ($checks[substr($kind, strlen('memory_'))] ? $columns : [] as $field) {
			$valid[$field] = $valid[$field] && $save[$field] > 0;
		}
	}

	$valid['memory'] = !$memory || cacti_sizeof(hmib_watch_memory_kinds($save)) > 0;

	// Restarts are watched on chosen processes, not on every one.
	$catch_all = $save['restart_uptime'] > 0 && $save['match_type'] === 'wildcard' && trim($save['name'], '*?') === '';

	$valid['name'] = $valid['name'] && !$catch_all;

	// A rule that only watches memory or restarts, or only graphs, need not ask for any process.
	$valid['min_count'] = $save['min_count'] >= (cacti_sizeof(hmib_watch_memory_kinds($save)) || $save['restart_uptime'] > 0 || $save['graph'] === 'on' ? 0 : 1) && $save['min_count'] <= 1000;

	// keeps what was typed for the form to show again
	foreach ($typed as $field => $value) {
		$_SESSION['sess_field_values'][$field] = $value;
	}

	foreach (array_keys($valid, false, true) as $field) {
		$_SESSION['sess_error_fields'][$field] = $field;
	}

	if (in_array(false, $valid, true)) {
		if (str_contains($save['name'], '/')) {
			raise_message('hmib_watch_slash', __('A process name cannot contain "/": only the part before the first "/" of a reported name is kept.', 'hmib'), MESSAGE_LEVEL_ERROR);
		} elseif ($catch_all) {
			raise_message('hmib_watch_catch_all', __('A Minimum Uptime needs the name of a process: this wildcard matches every process.', 'hmib'), MESSAGE_LEVEL_ERROR);
		} elseif (!$valid['memory']) {
			raise_message('hmib_watch_memory', __('Turn on at least one memory check, or turn off Watch Memory.', 'hmib'), MESSAGE_LEVEL_ERROR);
		} else {
			raise_message(3);
		}

		header('Location: hmib_watch.php?header=false&action=edit&id=' . $id);
		exit;
	}

	$old   = $id > 0 ? hmib_watch_get_rule($id) : [];
	$saved = sql_save($save, 'plugin_hmib_watch');

	if (!$saved) {
		raise_message(2);
		header('Location: hmib_watch.php?header=false&action=edit&id=' . $id);
		exit;
	}

	kill_session_var('sess_field_values');
	raise_message(1);

	// the next run looks at once whether graphs are missing
	set_config_option('hmib_watch_graphs_lastrun', '0');

	if (cacti_sizeof($old)) {
		hmib_watch_memory_rule_changed($old, $save);

		if ($save['restart_uptime'] === 0 || $save['name'] !== $old['name'] || $save['match_type'] !== $old['match_type']) {
			hmib_alarms_close(['process_restart'], __('rule changed', 'hmib'), null, (string) $id);
		}
	}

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
			$id   = (int) $item;
			$rule = hmib_watch_get_rule($id);

			if (!cacti_sizeof($rule)) {
				continue;
			}

			if ($action === 4) {
				hmib_watch_baseline_run(4, $rule, array_column(hmib_watch_baseline_rows($rule), 'host_id'));

				continue;
			}

			if ($action === 1) {
				db_execute_prepared('DELETE FROM plugin_hmib_watch WHERE id = ?', [$id]);
				db_execute_prepared('DELETE FROM plugin_hmib_watch_baseline WHERE rule_id = ?', [$id]);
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

			if (cacti_sizeof($rule) && ($action !== 4 || hmib_watch_has_baseline($rule))) {
				$list .= '<li>' . html_escape($rule['name']) . '</li>';
				$ids[] = $matches[1];
			}
		}
	}

	if (!cacti_sizeof($ids)) {
		if ($action === 4) {
			raise_message('hmib_watch_baseline', __('None of the selected Watch Rules has a baseline.', 'hmib'), MESSAGE_LEVEL_ERROR);
		} else {
			raise_message(40);
		}

		header('Location: hmib_watch.php?header=false');
		exit;
	}

	$prompts = [
		1 => __('Click \'Continue\' to Delete the following Watch Rule(s)', 'hmib'),
		2 => __('Click \'Continue\' to Enable the following Watch Rule(s)', 'hmib'),
		3 => __('Click \'Continue\' to Disable the following Watch Rule(s)', 'hmib'),
		4 => __('Click \'Continue\' to learn the baselines of the following Watch Rule(s) again on all their Devices. This also closes their open alarms about rapid growth and use above the baseline. Until the new baselines are learned, only rapid growth is watched. Make sure first that no Device has a memory leak, as that would become the new normal.', 'hmib')
	];

	hmib_watch_confirm($hmib_watch_actions[$action], $prompts[$action], $list, ['action' => 'actions', 'selected_items' => serialize($ids), 'drp_action' => (string) $action]);
}

/**
 * The page that asks to confirm an action.
 *
 * @param string                $title  The action.
 * @param string                $prompt What it does.
 * @param string                $list   What it applies to: HTML of li elements.
 * @param array<string, string> $hidden The fields to post when it is confirmed.
 *
 * @return void
 */
function hmib_watch_confirm(string $title, string $prompt, string $list, array $hidden): void {
	top_header();

	form_start('hmib_watch.php');

	html_start_box($title, '60%', false, 3, 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompt . "</p>
			<ul class='itemList'>$list</ul>
		</td>
	</tr>
	<tr class='even'>
		<td colspan='2' class='saveRow'>";

	foreach ($hidden as $name => $value) {
		print "<input type='hidden' name='" . $name . "' value='" . html_escape($value) . "'>";
	}

	print "<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo'>" . __esc('Cancel', 'hmib') . "</button>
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
 * Whether a rule compares memory with a baseline.
 *
 * @param array $rule The rule.
 *
 * @return bool
 */
function hmib_watch_has_baseline(array $rule): bool {
	return in_array('memory_baseline', hmib_watch_memory_kinds($rule), true);
}

/**
 * The baselines of a rule on the Devices it applies to and the user may see, those
 * that wait for an administrator first.
 *
 * @param array $rule The rule.
 *
 * @return array
 */
function hmib_watch_baseline_rows(array $rule): array {
	return db_fetch_assoc_prepared("SELECT b.*, h.description AS device
		FROM plugin_hmib_watch_baseline AS b
		INNER JOIN host AS h ON h.id = b.host_id
		LEFT JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = b.host_id
		WHERE b.rule_id = ?
		AND ? IN (0, b.host_id)
		AND ? IN (0, hrs.host_type)" . hmib_host_filter_sql('b.host_id') . "
		ORDER BY (b.state = 'rising' OR (b.state != '' AND b.basis != ?)) DESC, h.description, b.host_id",
		[$rule['id'], $rule['host_id'], $rule['host_type_id'], hmib_baseline_basis($rule)]) ?: [];
}

/**
 * Applies an action to the baselines of a rule.
 *
 * @param int   $action   A key of $hmib_baseline_actions.
 * @param array $rule     The rule.
 * @param int[] $host_ids The Devices.
 *
 * @return void
 */
function hmib_watch_baseline_run(int $action, array $rule, array $host_ids): void {
	$apply = [4 => 'hmib_baseline_relearn', 5 => 'hmib_baseline_accept', 6 => 'hmib_baseline_clear'][$action];
	$user  = (string) get_username((int) ($_SESSION['sess_user_id'] ?? 0));

	foreach ($host_ids as $host_id) {
		$apply($rule, (int) $host_id, $user);
	}
}

/**
 * The actions on the baselines of one rule: shows the confirmation for the chosen
 * Devices, or on the confirmed POST applies the action to them.
 *
 * @return void
 */
function hmib_watch_baseline_actions(): void {
	global $hmib_baseline_actions;

	$action = (int) get_filter_request_var('drp_action');
	$rule   = hmib_watch_get_rule((int) get_filter_request_var('rule_id'));
	$alarms = isset_request_var('from') && get_nfilter_request_var('from') === 'alarms';
	$return = $alarms ? 'hmib.php?action=events&view=alarms&header=false' : 'hmib_watch.php?header=false&action=edit&id=' . (int) ($rule['id'] ?? 0);

	// An alarm can be cleared without a baseline; the rest is about baselines.
	if (!cacti_sizeof($rule) || !isset($hmib_baseline_actions[$action]) || ($action !== 6 && !hmib_watch_has_baseline($rule))) {
		header('Location: ' . ($alarms ? $return : 'hmib_watch.php?header=false'));
		exit;
	}

	// Cacti checks the CSRF token of a POST only
	$confirmed = $_SERVER['REQUEST_METHOD'] === 'POST' && isset_request_var('selected_items');

	if ($confirmed) {
		$chosen = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items')) ?: [];
	} elseif (isset_request_var('host_id')) {
		$chosen = [get_filter_request_var('host_id')];
	} else {
		$chosen = preg_replace('/^chk_([0-9]+)$/', '$1', preg_grep('/^chk_[0-9]+$/', array_keys($_POST)));
	}

	$chosen = array_map('intval', $chosen);
	$rows   = array_filter(hmib_watch_baseline_rows($rule), fn (array $row): bool => in_array((int) $row['host_id'], $chosen, true));

	if (!cacti_sizeof($rows)) {
		raise_message(40);
		header('Location: ' . $return);
		exit;
	}

	if ($confirmed) {
		hmib_watch_baseline_run($action, $rule, array_column($rows, 'host_id'));
		header('Location: ' . $return);
		exit;
	}

	$prompts = [
		4 => __('Click \'Continue\' to learn the baseline of "%s" again on the following Device(s). This also closes their open alarms about rapid growth and use above the baseline. Until the new baseline is learned, in %s, only rapid growth is watched. If memory is still climbing because of a leak, the leak becomes the new normal.', $rule['name'], hmib_duration_text((int) $rule['baseline_learn']), 'hmib'),
		5 => __('Click \'Continue\' to take the memory "%s" used while its baseline was learned as normal on the following Device(s), although it was still climbing.', $rule['name'], 'hmib'),
		6 => __('Click \'Continue\' to close the alarms about rapid growth and use above the baseline of "%s" on the following Device(s). The baseline stays as it is. A new alarm is raised only when memory climbs as much again from where it is now.', $rule['name'], 'hmib')
	];

	$list = '';

	foreach ($rows as $row) {
		$list .= '<li>' . html_escape($row['device'] . ': ' . ($row['learned'] > 0
			? __('baseline %s MB, now %s MB', hmib_watch_memory_number($row['kb'] / 1024), hmib_watch_memory_number($row['last_kb'] / 1024), 'hmib')
			: __('no baseline yet, now %s MB', hmib_watch_memory_number($row['last_kb'] / 1024), 'hmib'))) . '</li>';
	}

	hmib_watch_confirm($hmib_baseline_actions[$action], html_escape($prompts[$action]), $list, [
		'action'         => 'baseline',
		'rule_id'        => (string) $rule['id'],
		'drp_action'     => (string) $action,
		'from'           => $alarms ? 'alarms' : '',
		'selected_items' => serialize(array_map('strval', array_column($rows, 'host_id')))
	]);
}

/**
 * The baselines of a rule per Device, below its form.
 *
 * @param array $rule The rule as stored.
 *
 * @return void
 */
function hmib_watch_baseline_list(array $rule): void {
	global $hmib_baseline_actions;

	$page  = max(1, isset_request_var('page') ? (int) get_filter_request_var('page') : 1);
	$count = max(1, (int) read_config_option('num_rows_table'));
	$rows  = hmib_watch_baseline_rows($rule);
	$total = cacti_sizeof($rows);
	$rows  = array_slice($rows, ($page - 1) * $count, $count);

	$labels = [
		'waiting'  => __('Waiting for the first reading', 'hmib'),
		'ready'    => __('Learned', 'hmib'),
		'rising'   => __('Still climbing while learned: accept it or rebaseline', 'hmib'),
		'outdated' => __('Out of date, as the rule changed: rebaseline', 'hmib')
	];

	form_start('hmib_watch.php', 'baselines');

	print html_nav_bar('hmib_watch.php?action=edit&id=' . $rule['id'], MAX_DISPLAY_PAGES, $page, $count, $total, 7, __('Baselines', 'hmib'), 'page', 'main');

	html_start_box(__('Memory Baselines', 'hmib'), '100%', false, 3, 'center', '');

	html_header_checkbox([__('Device', 'hmib'), __('Status', 'hmib'), __('Baseline', 'hmib'), __('Usual Range', 'hmib'), __('Now', 'hmib'), __('Learned', 'hmib'), __('Last Change', 'hmib')], false);

	foreach ($rows as $row) {
		$id     = $row['host_id'];
		$status = hmib_baseline_status($row, $rule);
		$known  = $row['learned'] > 0;
		$change = $row['changed_by'] === '' ? '-' : __('%s by %s', date('Y-m-d H:i', (int) $row['changed']), $row['changed_by'], 'hmib');

		if ($row['previous_kb'] > 0) {
			$change .= ', ' . __('before %s MB', hmib_watch_memory_number($row['previous_kb'] / 1024), 'hmib');
		}

		form_alternate_row('line' . $id, true);
		form_selectable_ecell($row['device'], $id);
		form_selectable_ecell($labels[$status] ?? __('Learning, %s done', min(99, floor($row['seconds'] / $rule['baseline_learn'] * 100)) . '%', 'hmib'), $id);
		form_selectable_ecell($known ? __('%s MB', hmib_watch_memory_number($row['kb'] / 1024), 'hmib') : '-', $id);
		form_selectable_ecell($known ? __('%s to %s MB', hmib_watch_memory_number($row['low'] / 1024), hmib_watch_memory_number($row['high'] / 1024), 'hmib') : '-', $id);
		form_selectable_ecell($row['last_kb'] > 0 ? __('%s MB', hmib_watch_memory_number($row['last_kb'] / 1024), 'hmib') : '-', $id);
		form_selectable_cell($known ? date('Y-m-d H:i', (int) $row['learned']) : '-', $id);
		form_selectable_ecell($change, $id);
		form_checkbox_cell($row['device'], $id);
		form_end_row();
	}

	if (!cacti_sizeof($rows)) {
		print "<tr><td colspan='8'><em>" . __esc('No baselines yet. The first one of a Device is learned by itself, from its next collection on.', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	// Not the action list of core: its button has the id of the Save button above.
	if (cacti_sizeof($rows)) {
		print "<div class='actionsDropdown'><div>
			<input type='hidden' name='action' value='baseline'>
			<input type='hidden' name='rule_id' value='" . (int) $rule['id'] . "'>
			<select name='drp_action' id='baseline_action' aria-label='" . __esc('Action', 'hmib') . "'>
				<option value='4'>" . html_escape($hmib_baseline_actions[4]) . "</option>
				<option value='5'>" . html_escape($hmib_baseline_actions[5]) . "</option>
			</select>
			<button type='submit' id='baseline_go' class='ui-button ui-corner-all ui-widget'>" . __esc('Go', 'hmib') . '</button>
		</div></div>';
	}

	form_end();
}

/**
 * Whether the form must show its advanced fields: one was refused, or a check that
 * is on has another value than it would start with.
 *
 * @param array                 $rule     The rule as the form shows it; empty for a new one.
 * @param array<string, string> $advanced The fields with what they start with.
 *
 * @return bool
 */
function hmib_watch_advanced_used(array $rule, array $advanced): bool {
	foreach ($advanced as $field => $default) {
		$typed = $_SESSION['sess_field_values'][$field] ?? '';
		$check = strstr($field, '_', true);
		$first = HMIB_WATCH_MEMORY_KINDS['memory_' . $check][0] ?? '';
		$on    = $first === '' ? cacti_sizeof(hmib_watch_memory_kinds($rule)) > 0 : !empty($rule[$first]);

		if ($typed === '' && !$on) {
			continue;
		}

		$value = $typed !== '' ? $typed : (string) $rule[$field];

		if ($field === 'memory_warmup') {
			// 24h is also 1d
			$value   = (string) hmib_duration_seconds($value);
			$default = (string) hmib_duration_seconds($default);
		}

		if ($value !== $default || isset($_SESSION['sess_error_fields'][$field])) {
			return true;
		}
	}

	return false;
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

	$stored = $rule;
	$kinds  = hmib_watch_memory_kinds($rule);

	// 0 is shown as blank, and a time with its unit
	foreach (cacti_sizeof($rule) ? hmib_watch_memory_limits() : [] as $field => $limit) {
		if (!is_array($limit[0])) {
			$rule[$field] = $limit[2] ? hmib_duration_text((int) $rule[$field]) : ((int) $rule[$field] ?: '');
		}
	}

	$memory = cacti_sizeof($kinds) > 0;

	// What the fields of a check start with when it is turned on.
	// A blank value of a check that is on must not come back as that.
	$preset = function (string $kind, string $value) use ($kinds): string {
		return in_array($kind, $kinds, true) ? '' : $value;
	};

	$check = function (string $kind, string $name, string $description) use ($kinds): array {
		return [
			'method'        => 'checkbox',
			'friendly_name' => $name,
			'description'   => $description,
			'value'         => in_array($kind, $kinds, true) ? 'on' : '',
			'default'       => ''
		];
	};

	// The fields only shown on request, with what they start with.
	$advanced = [
		'memory_warmup'      => (string) read_config_option('hmib_alert_process_warmup'),
		'sustained_severity' => 'major',
		'baseline_min_mb'    => '50',
		'baseline_severity'  => 'warning',
		'rapid_min_mb'       => '50',
		'rapid_severity'     => 'warning',
		'rapid_manual'       => 'on',
		'growth_min_mb'      => (string) read_config_option('hmib_alert_process_growth_min_mb'),
		'growth_severity'    => 'warning',
		'repeated_severity'  => 'minor'
	];

	$fields = [
		'name' => [
			'method'        => 'textbox',
			'friendly_name' => __('Process Name', 'hmib'),
			'description'   => __('The process to watch, as the Device reports it (case-sensitive). Click to choose one that runs now on the Device or OS type below, or type its name. A wildcard rule may use * and ?. Only the part before any / of a reported name is kept, so / is not allowed.', 'hmib'),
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
			'description'   => __('Raise an alarm when fewer matching processes than this run, 1 to 1000. Use 0 for a rule that only watches memory or restarts, or only adds graphs.', 'hmib'),
			'value'         => '|arg1:min_count|',
			'default'       => '1',
			'max_length'    => '4',
			'size'          => '5'
		],
		'severity' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Severity', 'hmib'),
			'description'   => __('The severity of the alarm for too few processes.', 'hmib'),
			'value'         => '|arg1:severity|',
			'default'       => 'major',
			'array'         => hmib_watch_severity_labels()
		],
		'restart_uptime' => hmib_watch_number_field('restart_uptime', __('Minimum Uptime', 'hmib'), __('Raise an alarm when a matching process restarts or starts, until it has been up this long, such as 15m, up to 24h. Restarts in this time after a Device reboot raise none. Leave blank for no alarm.', 'hmib'), '', 7),
		'restart_severity' => hmib_watch_severity_field('restart_severity', __('Restart Severity', 'hmib'), __('The severity of the alarm for a restart or a low uptime.', 'hmib'), 'warning'),
		'enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled', 'hmib'),
			'description'   => __('Disabling a rule recovers its open alarms.', 'hmib'),
			'value'         => '|arg1:enabled|',
			// an unchecked stored value is empty, which would take the default
			'default'       => cacti_sizeof($rule) ? '' : 'on'
		],
		'notify' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Send Notifications', 'hmib'),
			'description'   => __('Send the alarms of this rule. When off, they still show in Host MIB. A change applies from the next alarm.', 'hmib'),
			'value'         => '|arg1:notify|',
			'default'       => cacti_sizeof($rule) ? '' : 'on'
		],
		'notify_to' => [
			'method'        => 'custom',
			'friendly_name' => __('Notifications Go To', 'hmib'),
			'description'   => __('Where the alarms of this rule are sent while Send Notifications is on.', 'hmib'),
			// asked of the database, as a session keeps an old value
			'value'         => hmib_watch_notify_text(($rule['email'] ?? '') ?: trim((string) read_config_option('hmib_alert_email', true)))
		],
		'email' => [
			'method'        => 'textbox',
			'friendly_name' => __('Email Addresses', 'hmib'),
			'description'   => __('Used only while the Alarm Manager plugin is not enabled: the alarms of this rule are emailed to these addresses, separated by commas. Leave blank to use Alert Email Addresses of the Host MIB settings.', 'hmib'),
			'value'         => '|arg1:email|',
			'max_length'    => '255',
			'size'          => '60'
		],
		'description' => [
			'method'        => 'textbox',
			'friendly_name' => __('Description', 'hmib'),
			'description'   => __('Sent with the alarm.', 'hmib'),
			'value'         => '|arg1:description|',
			'max_length'    => '255'
		],
		'graph' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Graph', 'hmib'),
			'description'   => __('Add graphs of the total memory, the CPU time and the number of the matching processes on each Device. Needs the Host_Mib_Device_Level_Application_Stats package of the templates directory of this plugin. A wildcard adds graphs for every process it matches.', 'hmib'),
			'value'         => '|arg1:graph|',
			'default'       => ''
		],
		'memory_header' => [
			'method'        => 'spacer',
			'friendly_name' => __('Process Memory', 'hmib')
		],
		'memory' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Watch Memory', 'hmib'),
			'description'   => __('Raise alarms on the memory of the matching processes. Turning this off clears the memory checks of the rule.', 'hmib'),
			'value'         => $memory ? 'on' : '',
			'default'       => ''
		],
		'memory_measure' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Measure', 'hmib'),
			'description'   => __('What the memory checks below look at when several matching processes run.', 'hmib'),
			'value'         => '|arg1:memory_measure|',
			'default'       => 'largest',
			'array'         => array_combine(HMIB_WATCH_MEASURES, [__('Largest single process', 'hmib'), __('Total of all processes', 'hmib')])
		],
		'advanced' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Show Advanced Options', 'hmib'),
			'description'   => __('Also show the warm-up, and the severity, the smallest increase and how the alarm closes of each check. They apply whether they are shown or not.', 'hmib'),
			'value'         => hmib_watch_advanced_used($rule, $advanced) ? 'on' : '',
			'default'       => ''
		],
		'memory_warmup' => hmib_watch_number_field('memory_warmup', __('Warm-up', 'hmib'), __('Leave out the memory of a process for this long after it starts, and after each restart. Use m for minutes, h for hours or d for days, such as 30m, 24h or 2d. Leave blank for no warm-up. A process that already runs when its rule is added warms up from then.', 'hmib'), $memory ? '' : $advanced['memory_warmup'], 7),
		'sustained' => $check('memory_sustained', __('Static Limit', 'hmib'), __('Raise an alarm when memory stays over a fixed limit. Needs no baseline.', 'hmib')),
		'sustained_mb' => hmib_watch_number_field('sustained_mb', __('Limit (MB)', 'hmib'), __('Raise an alarm when memory stays over this for the time below.', 'hmib'), '', 8),
		'sustained_time' => hmib_watch_number_field('sustained_time', __('For', 'hmib'), __('How long it must stay over the limit without a break, such as 30m.', 'hmib'), '', 7),
		'sustained_severity' => hmib_watch_severity_field('sustained_severity', __('Severity', 'hmib'), __('The severity of this alarm.', 'hmib'), $advanced['sustained_severity']),
		'baseline' => $check('memory_baseline', __('Baseline', 'hmib'), __('Learn what the process normally uses on each Device, and raise an alarm when it stays above that. A baseline is learned once: restarts do not change it, and only an administrator can have it learned again. Turning this off keeps what was learned but does not use it.', 'hmib')),
		'baseline_percent' => hmib_watch_number_field('baseline_percent', __('Above Baseline (%)', 'hmib'), __('Raise an alarm when memory stays more than this percentage above the baseline of the Device.', 'hmib'), $preset('memory_baseline', '20'), 5),
		'baseline_time' => hmib_watch_number_field('baseline_time', __('For', 'hmib'), __('How long it must stay above without a break, such as 30m.', 'hmib'), $preset('memory_baseline', '30m'), 7),
		'baseline_min_mb' => hmib_watch_number_field('baseline_min_mb', __('Minimum Increase (MB)', 'hmib'), __('Only when it is also at least this many MB above. Leave blank for no minimum.', 'hmib'), $preset('memory_baseline', $advanced['baseline_min_mb']), 8),
		'baseline_learn' => hmib_watch_number_field('baseline_learn', __('Learn Over', 'hmib'), __('How long a process is watched to learn its baseline, not counting its warm-up, from 1h to 90d. A week covers the difference between working days and weekends.', 'hmib'), $preset('memory_baseline', '7d'), 7),
		'baseline_severity' => hmib_watch_severity_field('baseline_severity', __('Severity', 'hmib'), __('The severity of this alarm.', 'hmib'), $advanced['baseline_severity']),
		'rapid' => $check('memory_rapid', __('Rapid Growth', 'hmib'), __('Raise an alarm when memory climbs quickly. Where a baseline is learned, only when memory is also above its usual range.', 'hmib')),
		'rapid_percent' => hmib_watch_number_field('rapid_percent', __('Climb (%)', 'hmib'), __('Raise an alarm when memory climbed by this percentage within the time below.', 'hmib'), $preset('memory_rapid', '10'), 5),
		'rapid_time' => hmib_watch_number_field('rapid_time', __('Within', 'hmib'), __('The time over which the climb is measured, from 30m to 24h. It should span at least six collections.', 'hmib'), $preset('memory_rapid', '1h'), 7),
		'rapid_min_mb' => hmib_watch_number_field('rapid_min_mb', __('Minimum Climb (MB)', 'hmib'), __('Only when it also climbed by at least this many MB. Leave blank for no minimum.', 'hmib'), $preset('memory_rapid', $advanced['rapid_min_mb']), 8),
		'rapid_severity' => hmib_watch_severity_field('rapid_severity', __('Severity', 'hmib'), __('The severity of this alarm.', 'hmib'), $advanced['rapid_severity']),
		'rapid_manual' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Keep Open Until Cleared', 'hmib'),
			'description'   => __('The alarm stays open, even when memory drops or the process restarts, until someone clears it or has the baseline learned again. When off, it recovers once memory no longer climbs.', 'hmib'),
			'value'         => '|arg1:rapid_manual|',
			'default'       => cacti_sizeof($rule) ? '' : 'on'
		],
		'growth' => $check('memory_growth', __('Long-term Growth', 'hmib'), __('Raise an alarm when memory grew over a long period, as with a slow memory leak.', 'hmib')),
		'growth_percent' => hmib_watch_number_field('growth_percent', __('Growth (%)', 'hmib'), __('Raise an alarm when memory grew by more than this percentage over the period.', 'hmib'), $preset('memory_growth', (string) read_config_option('hmib_alert_process_growth_percent')), 5),
		'growth_min_mb' => hmib_watch_number_field('growth_min_mb', __('Minimum Growth (MB)', 'hmib'), __('Only when it also grew by at least this many MB. Leave blank for no minimum.', 'hmib'), $preset('memory_growth', $advanced['growth_min_mb']), 8),
		'growth_period' => hmib_watch_number_field('growth_period', __('Period', 'hmib'), __('The time over which growth is measured, such as 14d. It can only be judged once the process has run this long after its warm-up.', 'hmib'), $preset('memory_growth', (string) read_config_option('hmib_alert_process_growth_period')), 7),
		'growth_severity' => hmib_watch_severity_field('growth_severity', __('Severity', 'hmib'), __('The severity of this alarm.', 'hmib'), $advanced['growth_severity']),
		'repeated' => $check('memory_repeated', __('Repeated Use', 'hmib'), __('Raise an alarm when memory is over a limit again and again.', 'hmib')),
		'repeated_mb' => hmib_watch_number_field('repeated_mb', __('Limit (MB)', 'hmib'), __('Raise an alarm when collections find memory over this the number of times below.', 'hmib'), '', 8),
		'repeated_count' => hmib_watch_number_field('repeated_count', __('Times', 'hmib'), __('How many collections must find it over the limit.', 'hmib'), '', 5),
		'repeated_window' => hmib_watch_number_field('repeated_window', __('Within', 'hmib'), __('The time in which they are counted, such as 4h. It must be long enough for that many collections.', 'hmib'), '', 7),
		'repeated_severity' => hmib_watch_severity_field('repeated_severity', __('Severity', 'hmib'), __('The severity of this alarm.', 'hmib'), $advanced['repeated_severity']),
		'id' => [
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		],
		'save_component_watch' => [
			'method' => 'hidden',
			'value'  => '1'
		]
	];

	// It is not used then; hidden, so that a save keeps it.
	if (api_plugin_is_enabled('alarmmanager')) {
		$fields['email']['method'] = 'hidden';
	}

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

	?>
	<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
	$(function() {
		var checks   = <?php print json_encode(array_map(fn (string $kind): string => substr($kind, strlen('memory_')), array_keys(HMIB_WATCH_MEMORY_KINDS))); ?>;
		var advanced = <?php print json_encode(array_keys($advanced)); ?>;

		checks.forEach(function(check) {
			$('[id^="row_' + check + '_"]').find('.formFieldName').css('padding-left', '2em');
		});

		$('#memory, #advanced, #' + checks.join(', #')).change(function() {
			var memory = $('#memory').prop('checked');

			$('[id^="row_memory_"], #row_advanced').not('#row_memory_header').toggle(memory);

			checks.forEach(function(check) {
				$('#row_' + check).toggle(memory);
				$('[id^="row_' + check + '_"]').toggle(memory && $('#' + check).prop('checked'));
			});

			if (!$('#advanced').prop('checked')) {
				$('#row_' + advanced.join(', #row_')).hide();
			}
		}).first().trigger('change');

		$('#name').autocomplete({
			minLength: 0,
			source: function(request, response) {
				$.getJSON('hmib_watch.php', {
					action: 'ajax_processes',
					host_id: $('#host_id').val(),
					host_type_id: $('#host_type_id').val(),
					term: request.term
				}, response).fail(function() {
					response([]);
				});
			}
		}).on('click', function() {
			$(this).autocomplete('search', '');
		}).autocomplete('widget').css({ 'max-height': '20em', 'overflow-y': 'auto' });

		// No process is too few when none is asked for.
		$('#min_count').on('input change', function() {
			$('#row_severity').toggle($(this).val().trim() !== '0');
		}).trigger('change');
	});
	</script>
	<?php

	if (hmib_watch_has_baseline($stored)) {
		hmib_watch_baseline_list($stored);
	}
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
		'restart_uptime' => [__('Minimum Uptime', 'hmib'), 'DESC'],
		'nosort'     => [__('Memory', 'hmib'), 'ASC'],
		'notify'     => [__('Notifications', 'hmib'), 'ASC'],
		'enabled'    => [__('Enabled', 'hmib'), 'ASC']
	];

	// the column reaches the ORDER BY, so only a column this table shows is used
	set_request_var('sort_column', get_request_var('sort_column') !== 'nosort' && isset($display_text[get_request_var('sort_column')]) ? get_request_var('sort_column') : 'name');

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

	$nav = html_nav_bar('hmib_watch.php', MAX_DISPLAY_PAGES, get_request_var('page'), $row_limit, $total_rows, 11, __('Watch Rules', 'hmib'), 'page', 'main');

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
			form_selectable_cell(hmib_duration_text((int) $rule['restart_uptime']) ?: '-', $id);
			form_selectable_ecell(hmib_watch_memory_text($rule) ?: '-', $id);
			form_selectable_cell($rule['notify'] === 'on' ? __('Yes', 'hmib') : __('No', 'hmib'), $id);
			form_selectable_cell($rule['enabled'] === 'on' ? __('Yes', 'hmib') : __('No', 'hmib'), $id);
			form_checkbox_cell($rule['name'], $id);
			form_end_row();
		}
	} else {
		print "<tr><td colspan='11'><em>" . __('No Watch Rules Found', 'hmib') . '</em></td></tr>';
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
