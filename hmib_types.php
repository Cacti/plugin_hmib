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
include_once('./lib/snmp.php');
require_once(__DIR__ . '/includes/types.php');

// A cut-off remote does not run the hook that lists the frequencies.
if (!isset($hmib_frequencies)) {
	require_once(__DIR__ . '/setup.php');
	hmib_config_arrays();
}

$host_types_actions = [
	1 => __('Delete', 'hmib'),
	2 => __('Duplicate', 'hmib')
];

// set default action
set_default_action('');

switch (get_nfilter_request_var('action')) {
	case 'save':
		// Cacti checks the CSRF token of a POST only
		if ($_SERVER['REQUEST_METHOD'] === 'POST') {
			form_save();
		}

		header('Location: hmib_types.php?header=false');
		exit;
	case 'actions':
		form_actions();

		break;
	case 'edit':
		top_header();
		hmib_host_type_edit();
		bottom_footer();

		break;
	case 'import':
		top_header();
		hmib_host_type_import();
		bottom_footer();

		break;
	default:
		if (isset_request_var('scan') && $_SERVER['REQUEST_METHOD'] === 'POST') {
			rescan_types();
			// No redirect: the ajax post would follow it and use up the messages
			// that the page load after it shows.
			exit;
		}

		if (isset_request_var('import')) {
			header('Location: hmib_types.php?action=import');
			exit;
		}

		if (isset_request_var('export')) {
			hmib_host_type_export();
			exit;
		} else {
			top_header();
			hmib_host_type();
			bottom_footer();
		}

		break;
}

/* --------------------------
	The Save Function
   -------------------------- */

/**
 * Top-level POST handler for this page: saves a host type's fields (or
 * creates a new one) when the edit form is submitted, or processes an
 * uploaded CSV host-type import file when the import form is
 * submitted, redirecting back to the appropriate view afterward. Called
 * from this script's main request-dispatch switch when action=save.
 *
 * @return void
 */
function form_save(): void {
	if ((isset_request_var('save_component_host_type')) && (isempty_request_var('add_dq_y'))) {
		$host_type_id = hmib_host_type_save(get_filter_request_var('id'), get_nfilter_request_var('name'),
			get_nfilter_request_var('version'), get_nfilter_request_var('sysDescrMatch'), get_nfilter_request_var('sysObjectID'));

		if (!empty($host_type_id)) {
			hmib_host_type_save_frequencies($host_type_id);
		}

		header('Location: hmib_types.php?header=false&action=edit&id=' . (empty($host_type_id) ? get_request_var('id') : $host_type_id));
		exit;
	}

	if (isset_request_var('save_component_import')) {
		if (($_FILES['import_file']['tmp_name'] != 'none') && ($_FILES['import_file']['tmp_name'] != '')) {
			// file upload
			$csv_file = fopen($_FILES['import_file']['tmp_name'], 'r');

			// obtain debug information if it's set
			$debug_data = $csv_file !== false ? hmib_host_type_import_processor($csv_file) : [];

			if (cacti_sizeof($debug_data) > 0) {
				$_SESSION['import_debug_info'] = $debug_data;
			}
		} else {
			header('Location: hmib_types.php?action=import');
			exit;
		}

		header('Location: hmib_types.php?action=import');
		exit;
	}
}

/**
 * Deletes a host type and clears its assignment from any devices
 * currently classified under it. Called from form_actions() for each
 * selected item when the bulk 'delete' action is submitted.
 *
 * @param int $host_type_id The plugin_hmib_hrSystemTypes id to remove.
 *
 * @return void
 */
function api_hmib_host_type_remove(int $host_type_id): void {
	db_execute_prepared('DELETE FROM plugin_hmib_hrSystemTypes
		WHERE id = ?',
		[$host_type_id]);

	db_execute_prepared('UPDATE plugin_hmib_hrSystem
		SET host_type=0
		WHERE host_type = ?',
		[$host_type_id]);
}

/**
 * Creates a new host type or updates an existing one's fields, and
 * raises the message that says whether it was saved. Called from
 * form_save() when the host type edit form is submitted.
 *
 * @param int    $host_type_id  The plugin_hmib_hrSystemTypes id to
 *                              update, or empty to create a new entry.
 * @param string $name          The host type's descriptive name.
 * @param string $version       The host type's version identifier.
 * @param string $sysDescrMatch The sysDescr substring pattern used to
 *                              match devices to this type.
 * @param string $sysObjectID   The sysObjectID prefix used to match
 *                              devices to this type.
 *
 * @return int The new or existing host type id; 0 when nothing was
 *             saved: the name is blank, another type has the same pair
 *             of patterns, or the database refused the row.
 */
function hmib_host_type_save(int $host_type_id, string $name, string $version, string $sysDescrMatch, string $sysObjectID): int {
	$name          = form_input_validate(trim($name), 'name', '', false, 3);
	$sysDescrMatch = form_input_validate($sysDescrMatch, 'sysDescrMatch', '', true, 3);
	$sysObjectID   = form_input_validate($sysObjectID, 'sysObjectID', '', true, 3);

	if ($name === '' || is_error_message()) {
		return 0;
	}

	// The patterns are the table's key: a save with those of another type would overwrite it
	$other = hmib_host_type_conflict($sysObjectID, $sysDescrMatch, $host_type_id);

	if (cacti_sizeof($other)) {
		$_SESSION['sess_error_fields']['sysDescrMatch'] = 'sysDescrMatch';
		$_SESSION['sess_error_fields']['sysObjectID']   = 'sysObjectID';

		raise_message('hmib_type_duplicate', __('The OS Type \'%s\' (%s) already has this System Description Match and Vendor snmp Object ID. Change one of them.', hmib_message_value((string) $other['name']), hmib_message_value((string) $other['version']), 'hmib'), MESSAGE_LEVEL_ERROR);

		return 0;
	}

	if (empty($host_type_id)) {
		$save = [
			'name'          => $name,
			'version'       => $version,
			'sysDescrMatch' => $sysDescrMatch,
			'sysObjectID'   => $sysObjectID
		];

		$saved        = hmib_host_type_insert($save);
		$host_type_id = $saved ? (int) db_fetch_insert_id() : 0;
	} else {
		$saved = db_execute_prepared('UPDATE plugin_hmib_hrSystemTypes
			SET name = ?, version = ?, sysDescrMatch = ?, sysObjectID = ?
			WHERE id = ?',
			[$name, $version, $sysDescrMatch, $sysObjectID, $host_type_id]);
	}

	if (!$saved) {
		raise_message(2);

		return 0;
	}

	raise_message(1);

	return $host_type_id;
}

/**
 * Saves the collection frequencies posted with the host type edit form. An
 * empty value goes back to the global setting; a field that is absent or not
 * one of the offered values leaves the stored one.
 *
 * @param int $host_type_id The plugin_hmib_hrSystemTypes id.
 *
 * @return void
 *
 * @global array $hmib_frequencies The offered frequencies (seconds => label).
 */
function hmib_host_type_save_frequencies(int $host_type_id): void {
	global $hmib_frequencies;

	foreach (array_keys(hmib_type_frequency_fields()) as $field) {
		if (!isset_request_var($field)) {
			continue;
		}

		$value = get_nfilter_request_var($field);

		if (is_string($value) && ($value === '' || isset($hmib_frequencies[$value]))) {
			db_execute_prepared("UPDATE plugin_hmib_hrSystemTypes SET `$field` = ? WHERE id = ?",
				[$value === '' ? null : (int) $value, $host_type_id]);
		}
	}
}

/**
 * The frequency columns of a host type, with the labels of the matching global
 * settings.
 *
 * @return array<string, string> column => label.
 */
function hmib_type_frequency_fields(): array {
	return [
		'hrSWRun_freq'       => __('Running Programs Frequency', 'hmib'),
		'hrSWRunPerf_freq'   => __('Running Programs CPU/Memory Frequency', 'hmib'),
		'hrSWInstalled_freq' => __('Installed Software Frequency', 'hmib'),
		'hrStorage_freq'     => __('Storage Frequency', 'hmib'),
		'hrDevices_freq'     => __('Device Frequency', 'hmib'),
		'hrProcessor_freq'   => __('Processor Frequency', 'hmib'),
	];
}

/**
 * Duplicates an existing host type as a new entry, substituting a
 * '<description>' placeholder in the given title format with the
 * original's name (or appending a numeric suffix), and prefixing the
 * match patterns with '--dup--' ('--dup2--' and so on when that copy
 * exists already) so the copy doesn't immediately match live devices
 * nor overwrite an earlier copy. A copy whose patterns would exceed 100
 * characters, or whose name would be empty or exceed the 40 characters
 * of the name column, is not made, and a message names the type. Called from form_actions() for each selected item when
 * the bulk 'duplicate' action is submitted.
 *
 * @param int    $host_type_id    The plugin_hmib_hrSystemTypes id to
 *                                duplicate.
 * @param int    $dup_id          A sequence number used to make the
 *                                new name unique when no
 *                                '<description>' placeholder is
 *                                present.
 * @param string $host_type_title The title format for the new entry's
 *                                name, optionally containing a
 *                                '<description>' placeholder.
 *
 * @return void
 */
function hmib_duplicate_host_type(int $host_type_id, int $dup_id, string $host_type_title): void {
	if (!empty($host_type_id)) {
		$host_type = db_fetch_row_prepared('SELECT *
			FROM plugin_hmib_hrSystemTypes
			WHERE id = ?',
			[$host_type_id]);

		if (!is_array($host_type)) {
			return;
		}

		if (substr_count($host_type_title, '<description>')) {
			// substitute the title variable
			$name = str_replace('<description>', $host_type['name'], $host_type_title);
		} else {
			$name = $host_type_title . '(' . $dup_id . ')';
		}

		$save = [
			'name'    => trim($name),
			'version' => $host_type['version']
		];

		// Each copy needs patterns of its own: they are the table's key, so a second copy would overwrite the first
		for ($copy = 1; $copy <= 100; $copy++) {
			$prefix = ($copy == 1 ? '--dup--' : '--dup' . $copy . '--');

			$save['sysDescrMatch'] = $prefix . $host_type['sysDescrMatch'];
			$save['sysObjectID']   = $prefix . $host_type['sysObjectID'];

			if (!cacti_sizeof(hmib_host_type_conflict($save['sysObjectID'], $save['sysDescrMatch']))) {
				break;
			}
		}

		if ($copy > 100 || mb_strlen($save['sysDescrMatch']) > 100 || mb_strlen($save['sysObjectID']) > 100) {
			raise_message('hmib_type_duplicate', __('The OS Type \'%s\' was not duplicated: its copy would need match patterns longer than 100 characters, or too many copies of it exist. Rename the existing copies first.', hmib_message_value((string) $host_type['name']), 'hmib'), MESSAGE_LEVEL_ERROR);

			return;
		}

		// the name column is VARCHAR(40)
		if ($save['name'] === '' || mb_strlen($save['name']) > 40) {
			raise_message('hmib_type_duplicate', __('The OS Type \'%s\' was not duplicated: the name of its copy must be 1 to 40 characters long. Choose a shorter Host Type Prefix.', hmib_message_value((string) $host_type['name']), 'hmib'), MESSAGE_LEVEL_ERROR);

			return;
		}

		foreach (array_keys(hmib_type_frequency_fields()) as $field) {
			if (($host_type[$field] ?? null) !== null) {
				$save[$field] = $host_type[$field];
			}
		}

		if (!hmib_host_type_insert($save)) {
			raise_message(2);
		}
	}
}

/* ------------------------
	The 'actions' function
   ------------------------ */

/**
 * Handles the bulk-action confirmation page/submission for the host
 * type list (delete or duplicate): on first display, renders a
 * confirmation box listing the selected host types (with the watch
 * rules that apply to them only for delete, and a title-format input
 * for duplicate); on confirmed submission, performs the delete or
 * duplicate for each selected item and redirects back to the list.
 * Called from this script's main request-dispatch switch when
 * action=actions.
 *
 * @return void
 *
 * @global array $config                       Cacti global
 *                                             configuration array
 *                                             (declared but not
 *                                             directly used here).
 * @global array $host_types_actions           Map of drp_action value
 *                                             => action label, used as
 *                                             the confirmation box
 *                                             title.
 * @global array $fields_hmib_host_types_edit  Reserved/declared for
 *                                             parity with other
 *                                             functions in this file;
 *                                             not used directly here.
 */
function form_actions(): void {
	global $config, $host_types_actions, $fields_hmib_host_types_edit;

	// ================= input validation =================
	get_filter_request_var('drp_action');
	// ====================================================

	// if we are to save this form, instead of display it; Cacti checks the CSRF token of a POST only
	if (isset_request_var('selected_items')) {
		$selected_items = $_SERVER['REQUEST_METHOD'] === 'POST' ? sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items')) : false;

		if ($selected_items != false) {
			if (get_request_var('drp_action') == '1') { // delete
				foreach ($selected_items as $item) {
					api_hmib_host_type_remove($item);
				}
			} elseif (get_request_var('drp_action') == '2') { // duplicate
				$i = 0;

				foreach ($selected_items as $item) {
					hmib_duplicate_host_type($item, $i, get_request_var('title_format'));
					$i++;
				}
			}
		}

		header('Location: hmib_types.php?header=false');
		exit;
	}

	// setup some variables
	$host_types_list  = '';
	$host_types_array = [];
	$save_html        = '';
	$i                = 0;

	// loop through each of the device types selected on the previous page and get more info about them
	if (cacti_sizeof($_POST)) {
		foreach ($_POST as $var => $val) {
			if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
				// ================= input validation =================
				input_validate_input_number($matches[1]);
				// ====================================================

				$host_types_info = db_fetch_row_prepared('SELECT name
					FROM plugin_hmib_hrSystemTypes
					WHERE id = ?',
					[$matches[1]]);

				$host_types_list .= '<li>' . html_escape(is_array($host_types_info) ? $host_types_info['name'] : '') . '</li>';
				$host_types_array[$i] = $matches[1];
			}

			$i++;
		}
	}

	top_header();

	form_start('hmib_types.php');

	html_start_box($host_types_actions[get_request_var('drp_action')], '60%', false, 3, 'center', '');

	if (cacti_sizeof($host_types_array)) {
		if (get_filter_request_var('drp_action') == '1') { // delete
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to Delete the following Host Type(s)', 'hmib') . "</p>
					<ul class='itemList'>$host_types_list</ul>
					" . hmib_host_type_delete_warning(hmib_host_type_watch_rules($host_types_array)) . "
				</td>
			</tr>";

			$save_html = "<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo'>" . __('Cancel', 'hmib') . "</button>
				<button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active' title='" . __('Delete Host Type(s)', 'hmib') . "'>" . __esc('Continue', 'hmib') . '</button>';
		} elseif (get_filter_request_var('drp_action') == '2') { // duplicate
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to Duplicate the following Host Type(s). You may optionally change the description for the new Host Type(s).  Otherwise, do not change value below and the original name will be replicated with a new suffix.', 'hmib') . "</p>
					<ul class='itemList'>$host_types_list</ul>
					<p><strong>" . __('Host Type Prefix:', 'hmib') . '</strong><br>';
			form_text_box('title_format', '<description> (1)', '', '255', '30', 'text');
			print '</p>
				</td>
			</tr>';

			$save_html = "<button type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo'>" . __('Cancel', 'hmib') . "</button>
				<button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active' title='" . __('Duplicate Host Type(s)', 'hmib') . "'>" . __esc('Continue', 'hmib') . '</button>';
		}
	} else {
		raise_message(40);
		header('Location: hmib_types.php?header=false');
		exit;
	}

	print "<tr class='even'>
		<td colspan='2' class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($host_types_array) . "'>
			<input type='hidden' name='drp_action' value='" . get_request_var('drp_action') . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	// CSP-safe Cancel binding: Cacti core only auto-binds '.cactiReturnTo' as of
	// 1.2.31, so provide the delegated handler here for the plugin's supported 1.2.29+ range.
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

/* ---------------------
	HMIB Device Type Functions
   --------------------- */

/**
 * Validates and stores this page's list/filter request variables
 * (rows, page, filter text, version, vendor, sort column/direction)
 * into the user's session under 'sess_hmib_ht'. Called from
 * hmib_host_type(), hmib_host_type_export(), and other list views
 * before rendering or exporting.
 *
 * @return void
 */
function hmib_validate_request_vars(): void {
	// ================= input validation and session storage =================
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		],
		'filter' => [
			'filter'  => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		],
		'version' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => 'All',
			'options' => ['options' => 'sanitize_search_string']
		],
		'vendor' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'name',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	validate_store_request_vars($filters, 'sess_hmib_ht', hmib_host_type_sort_columns());
	// ================= input validation =================
}

/**
 * The columns the OS type list can be sorted on. Passed to
 * validate_store_request_vars() so that Cacti 1.2.30 and later keep a
 * shift-click secondary sort on them (earlier versions ignore it).
 *
 * @return string[]
 */
function hmib_host_type_sort_columns(): array {
	return ['name', 'version', 'totals', 'sysObjectID', 'sysDescrMatch'];
}

/**
 * Quotes one value for the host type CSV export. Embedded quotes are doubled,
 * and a value that a spreadsheet would read as a formula gets a leading quote
 * so it opens as text. A value that starts with a quote gets one more, so
 * that hmib_csv_value() gives back every value unchanged: those are the
 * characters =, +, -, @, tab, carriage return and the quote.
 *
 * @param mixed $value The value to export.
 *
 * @return string The quoted CSV field.
 */
function hmib_csv_field(mixed $value): string {
	$value = (string) $value;

	// the same characters as in hmib_csv_value()
	if ($value !== '' && strpos("=+-@\t\r'", $value[0]) !== false) {
		$value = "'" . $value;
	}

	return '"' . str_replace('"', '""', $value) . '"';
}

/**
 * One value of a host type CSV import: takes off the leading quote that
 * hmib_csv_field() added in the export, and nothing else.
 *
 * @param string $value The field as fgetcsv() parsed it.
 *
 * @return string The value to store.
 */
function hmib_csv_value(string $value): string {
	// the same characters as in hmib_csv_field()
	if (strlen($value) > 1 && $value[0] === "'" && strpos("=+-@\t\r'", $value[1]) !== false) {
		return substr($value, 1);
	}

	return $value;
}

/**
 * Exports all host types matching the current filter as a downloadable
 * CSV file. Called from this script's main request-dispatch switch
 * when action=export.
 *
 * @return void
 *
 * @global array $device_actions   Reserved/declared for parity with
 *                                other functions in this file; not
 *                                used directly here.
 * @global array $hmib_host_types Reserved/declared for parity with
 *                                other functions in this file; not
 *                                used directly here.
 * @global array $config          Reserved/declared for parity with
 *                                other functions in this file; not
 *                                used directly here.
 */
function hmib_host_type_export(): void {
	global $device_actions, $hmib_host_types, $config;

	hmib_validate_request_vars();

	$sql_where = '';

	$host_types = hmib_get_host_types($sql_where, 0, false);

	$xport_array = [];
	array_push($xport_array, '"id","name","version",' .
		'"sysDescrMatch","sysObjectID"');

	if (cacti_sizeof($host_types)) {
		foreach ($host_types as $host_type) {
			array_push($xport_array,
				hmib_csv_field($host_type['id']) . ',' .
				hmib_csv_field($host_type['name']) . ',' .
				hmib_csv_field($host_type['version']) . ',' .
				hmib_csv_field($host_type['sysDescrMatch']) . ',' .
				hmib_csv_field($host_type['sysObjectID']));
		}
	}

	header('Content-type: application/csv');
	header('Content-Disposition: attachment; filename=cacti_host_type_xport.csv');

	foreach ($xport_array as $xport_line) {
		print $xport_line . "\n";
	}
}

/**
 * Attempts to classify devices with an unrecognized host type
 * (host_type=0) against the known host type table by matching
 * sysObjectID/sysDescr (via LIKE), then registers any
 * still-unmatched devices as new placeholder 'New Type'/'Unknown' host
 * types, storing a summary result message in the session. The old
 * placeholder types are deleted first, and the Devices of those and of
 * any other type that no longer exists are set back to no type, so that
 * they are matched again. Called from this script's main
 * request-dispatch switch when action=rescan.
 *
 * @return void
 *
 * @global mixed $cnn_id Reserved/declared for parity with other
 *                       functions in this file; not used directly
 *                       here.
 */
function rescan_types(): void {
	global $cnn_id;

	$new_name    = __('New Type', 'hmib');
	$new_version = __('Unknown', 'hmib');

	// Watch rules refer to the placeholders by id: one made again below gets its id back.
	$placeholders = db_fetch_assoc_prepared('SELECT id, sysDescrMatch, sysObjectID
		FROM plugin_hmib_hrSystemTypes
		WHERE name = ?
		AND version = ?',
		[$new_name, $new_version]);

	// delete all unknown entries
	db_execute_prepared('DELETE FROM plugin_hmib_hrSystemTypes
		WHERE name = ?
		AND version = ?',
		[$new_name, $new_version]);

	// their Devices, and those of any type deleted before, are matched again
	hmib_clear_missing_host_types();

	// get all the various device types from the database
	$unknown_host_types = db_fetch_assoc("SELECT DISTINCT sysObjectID, sysDescr, host_type
		FROM plugin_hmib_hrSystem
		WHERE sysObjectID!='' AND sysDescr!='' AND host_type=0");

	// look for a matching type for the devices that have none
	if (cacti_sizeof($unknown_host_types)) {
		hmib_assign_host_types();
	}

	// update the host types from unknown_host_types that have a value of 0
	db_execute_prepared("INSERT IGNORE INTO plugin_hmib_hrSystemTypes
		(name, version, sysDescrMatch, sysObjectID)
		SELECT DISTINCT ?, ?, LEFT(sysDescr, 100), LEFT(sysObjectID, 100)
		FROM plugin_hmib_hrSystem
		WHERE host_type = 0
		AND sysDescr != ''
		AND sysObjectID != ''",
		[$new_name, $new_version]);

	$new_types = db_affected_rows();
	$retired   = [];

	foreach (is_array($placeholders) ? $placeholders : [] as $old) {
		db_execute_prepared('UPDATE plugin_hmib_hrSystemTypes
			SET id = ?
			WHERE name = ?
			AND version = ?
			AND sysDescrMatch = ?
			AND sysObjectID = ?',
			[$old['id'], $new_name, $new_version, $old['sysDescrMatch'], $old['sysObjectID']]);

		if (db_affected_rows() > 0) {
			$new_types--;
		} else {
			$retired[] = $old['id'];
		}
	}

	$rules = hmib_host_type_watch_rules($retired);

	if (cacti_sizeof($rules)) {
		raise_message('hmib_rescan_rules', __('The Rescan removed the New Type placeholders of these watch rules, as their Devices now have another OS Type. The rules match no Device until you give them another OS Type under Watch Lists: %s', implode(', ', array_map('hmib_message_value', array_column($rules, 'name'))), 'hmib'), MESSAGE_LEVEL_WARN);
	}

	// With its text: hmib_config_arrays() ran before the rescan, when the message was not known yet.
	if ($new_types > 0) {
		raise_message('hmib_message', __('There were %d Device Types Added!', $new_types, 'hmib'), MESSAGE_LEVEL_INFO);
	} else {
		raise_message('hmib_message', __('No New Host Types Found!', 'hmib'), MESSAGE_LEVEL_INFO);
	}
}

/**
 * Renders the Host Type CSV import form, including any import-result
 * messages left over from a prior submission and a summary of the
 * required file format. Called from this script's main
 * request-dispatch switch when action=import.
 *
 * @return void
 *
 * @global array $config Reserved/declared for parity with other
 *                       functions in this file; not used directly
 *                       here.
 */
function hmib_host_type_import(): void {
	global $config;

	// A form of core's with an id, posted without ajax: an ajax post would not send the file
	form_start('hmib_types.php', 'hmib_import', true);

	if ((isset($_SESSION['import_debug_info'])) && (is_array($_SESSION['import_debug_info']))) {
		html_start_box(__('Import Results', 'hmib'), '100%', false, 3, 'center', '');

		print "<tr class='odd'><td><p class='textArea'>" . __('Cacti has imported the following items:', 'hmib') . '</p>';

		foreach ($_SESSION['import_debug_info'] as $import_result) {
			form_alternate_row();
			print '<td>' . $import_result . '</td>';
			print '</tr>';
		}

		html_end_box();

		kill_session_var('import_debug_info');
	}

	html_start_box(__('Import Host MIB OS Types', 'hmib'), '100%', false, 3, 'center', '');

	form_alternate_row(); ?>
		<td width='50%'><font class='textEditTitle'><?php print __('Import Device Types from Local File', 'hmib'); ?></font><br>
			<?php print __('Please specify the location of the CSV file containing your device type information.', 'hmib'); ?>
		</td>
		<td align='left'>
			<input type='file' name='import_file'>
		</td>
	</tr><?php
	form_alternate_row(); ?>
		<td width='50%'><font class='textEditTitle'><?php print __('Overwrite Existing Data?', 'hmib'); ?></font><br>
			<?php print __('Should the import process be allowed to overwrite existing data?  Please note, this does not mean delete old row, only replace duplicate rows.', 'hmib'); ?>
		</td>
		<td align='left'>
			<input type='checkbox' name='allow_update' id='allow_update'><?php print __('Allow Existing Rows to be Updated?', 'hmib'); ?>
		</td><?php

	html_end_box(false);

	html_start_box(__('Required File Format Notes', 'hmib'), '100%', false, 3, 'center', '');

	form_alternate_row(); ?>
		<td><strong><?php print __('The file must contain a header row with the following column headings, in any order. The name, sysDescrMatch and sysObjectID columns are required. An Export writes a file in this format.', 'hmib'); ?></strong>
			<br><br>
			<strong>id</strong> - <?php print __('Optional. The id of a new Host Type. Leave it empty, or leave the column out, to have one assigned. A row whose id another Host Type already has is not imported. The id of an existing Host Type is never changed.', 'hmib'); ?><br>
			<strong>name</strong> - <?php print __('A common name for the Host Type.  For example, Windows 7', 'hmib'); ?><br>
			<strong>version</strong> - <?php print __('Optional. The OS version for the Host Type', 'hmib'); ?><br>
			<strong>sysDescrMatch</strong> - <?php print __('A unique set of characters from the snmp sysDescr that uniquely identify this device', 'hmib'); ?><br>
			<strong>sysObjectID</strong> - <?php print __('The vendor specific snmp sysObjectID that distinguishes this device from the next', 'hmib'); ?><br>
			<br>
			<?php print __('A \' at the start of a value is taken off when =, +, -, @ or another \' follows it, as an Export adds one there. To import a value that starts that way itself, add one more \'.', 'hmib'); ?><br>
			<br>
			<strong><?php print __('The primary key for this table is a combination of the following two fields:', 'hmib'); ?></strong>
			<br><br>
			sysDescrMatch, sysObjectID
			<br><br>
			<strong><?php print __('Therefore, a row with the sysDescrMatch and sysObjectID of an existing Host Type is skipped, or updates its name and version when existing rows may be updated.', 'hmib'); ?></strong>
			<br><br>
			<strong><?php print __('The Host Type is determined by scanning its snmp agent for the sysObjectID and sysDescription and comparing it against values in the Host Types database.  When several Host Types match, the last one in the database is used.  Therefore, it is very important that you select valid sysObjectID, sysDescrMatch for your Hosts.', 'hmib'); ?></strong>
			<br>
		</td>
	</tr><?php

	form_hidden_box('save_component_import','1','');

	html_end_box();

	form_save_button('', 'import', 'import', false);
}

/**
 * Parses an uploaded Host Type CSV import file (header row plus data
 * rows; a quoted value may hold line breaks), recognizing only the id,
 * name, version, sysDescrMatch and sysObjectID column headings, in any
 * order (any other heading is ignored). name, sysDescrMatch and
 * sysObjectID are required.
 * A byte order mark before the header is ignored, and the leading quote
 * the export adds to a value that starts like a formula is taken off.
 *
 * A row whose pair of patterns an existing type has is skipped or, when
 * the 'allow_update' request variable is set, updates that type's name
 * and version; the id of an existing type is never changed, as Devices
 * and watch rules refer to it. A new row keeps its id unless another
 * type has that id: then it is refused, as two types must not share an
 * id. A new row without an id is given one. A row too short to have all
 * the required columns, or with two empty patterns, is refused: its type
 * would match every Device. Called from form_save() when a Host Type CSV
 * file is uploaded via the import form.
 *
 * @param resource $csv_file The CSV file, open for reading at its start.
 *
 * @return array A list of human-readable per-row result/debug messages
 *               (HTML, every value escaped) describing what was
 *               imported, for display on the next page load.
 */
function hmib_host_type_import_processor($csv_file): array {
	$columns      = ['id', 'name', 'version', 'sysDescrMatch', 'sysObjectID'];
	$required     = ['name', 'sysDescrMatch', 'sysObjectID'];
	$return_array = [];
	$positions    = [];

	// skip a byte order mark
	if (fread($csv_file, 3) !== "\xEF\xBB\xBF") {
		rewind($csv_file);
	}

	// the first row is the header: map each recognized column name to its position
	$header = fgetcsv($csv_file, null, ',', '"', '');

	if ($header === false) {
		return $return_array;
	}

	foreach ($header as $position => $column) {
		$column = trim((string) $column);

		if (in_array($column, $columns, true) && !isset($positions[$column])) {
			$positions[$column] = $position;
		}
	}

	$found   = html_escape(implode(', ', array_keys($positions)));
	$missing = array_diff($required, array_keys($positions));

	if (cacti_sizeof($missing)) {
		$return_array[] = '<strong>' . __esc('HEADER LINE PROCESSING ERROR', 'hmib') . '</strong>: ' . __esc('Missing required field(s): %s', implode(', ', $missing), 'hmib') . '<br>' . __esc('Columns found:', 'hmib') . ' ' . $found . '<br>';

		return $return_array;
	}

	$return_array[] = '<strong>' . __esc('HEADER LINE PROCESSED OK', 'hmib') . '</strong>:  <br>' . __esc('Columns found:', 'hmib') . ' ' . $found . '<br>';

	$min_fields = 1 + max($positions['name'], $positions['sysDescrMatch'], $positions['sysObjectID']);

	while (($fields = fgetcsv($csv_file, null, ',', '"', '')) !== false) {
		// a blank line
		if (cacti_sizeof($fields) === 1 && trim((string) $fields[0]) === '') {
			continue;
		}

		$row = array_fill_keys($columns, '');

		foreach ($positions as $column => $position) {
			$row[$column] = hmib_csv_value((string) ($fields[$position] ?? ''));
		}

		// as the edit form saves it
		$row['name'] = trim($row['name']);

		$id    = trim($row['id']);
		$label = __esc('Name: %s, Version: %s, sysDescr: %s, sysObjectID: %s', $row['name'], $row['version'], $row['sysDescrMatch'], $row['sysObjectID'], 'hmib');

		$error = '';

		if (cacti_sizeof($fields) < $min_fields) {
			$error = __esc('the row has too few fields', 'hmib');
		} elseif (($id !== '' && !ctype_digit($id)) || (int) $id > HMIB_HOST_TYPE_MAX_ID || $row['name'] === '') {
			$error = __esc('the name must not be empty and the id must be empty or a whole number up to %d', HMIB_HOST_TYPE_MAX_ID, 'hmib');
		} elseif (trim($row['sysDescrMatch']) === '' && trim($row['sysObjectID']) === '') {
			$error = __esc('sysDescrMatch and sysObjectID must not both be empty: the type would match every Device', 'hmib');
		}

		if ($error !== '') {
			$return_array[] = '<strong>' . __esc('INSERT FAILED:', 'hmib') . '</strong> ' . $label . ' - ' . $error;

			continue;
		}

		$existing = db_fetch_row_prepared('SELECT id, name, version
			FROM plugin_hmib_hrSystemTypes
			WHERE sysObjectID = ?
			AND sysDescrMatch = ?',
			[$row['sysObjectID'], $row['sysDescrMatch']]);

		if (is_array($existing) && cacti_sizeof($existing)) {
			if (!isset_request_var('allow_update')) {
				$return_array[] = '<strong>' . __esc('INSERT SKIPPED, EXISTING:', 'hmib') . '</strong> ' . $label;

				continue;
			}

			// only the columns the file and the row have
			$set    = ['name = ?'];
			$params = [$row['name']];

			if (isset($positions['version'], $fields[$positions['version']])) {
				$set[]    = 'version = ?';
				$params[] = $row['version'];
			} else {
				// the result names the version that stays
				$label = __esc('Name: %s, Version: %s, sysDescr: %s, sysObjectID: %s', $row['name'], $existing['version'], $row['sysDescrMatch'], $row['sysObjectID'], 'hmib');
			}

			$params[] = $row['sysObjectID'];
			$params[] = $row['sysDescrMatch'];

			$kept = ($id !== '' && (int) $id !== (int) $existing['id']) ? ' ' . __esc('(the id stays %d: Devices and watch rules use it)', (int) $existing['id'], 'hmib') : '';

			if (db_execute_prepared('UPDATE plugin_hmib_hrSystemTypes
				SET ' . implode(', ', $set) . '
				WHERE sysObjectID = ?
				AND sysDescrMatch = ?',
				$params)) {
				$return_array[] = __esc('UPDATE SUCCEEDED:', 'hmib') . ' ' . $label . $kept;
			} else {
				$return_array[] = '<strong>' . __esc('UPDATE FAILED:', 'hmib') . '</strong> ' . $label;
			}

			continue;
		}

		$new = array_diff_key($row, ['id' => '']);

		if (hmib_host_type_insert((int) $id > 0 ? ['id' => (int) $id] + $new : $new)) {
			// The watch rules of a deleted type with this id apply to the new one.
			$rules = (int) $id > 0 ? hmib_host_type_watch_rules([(int) $id]) : [];
			$again = cacti_sizeof($rules) ? ' - ' . __esc('these watch rules apply to it again: %s', implode(', ', array_column($rules, 'name')), 'hmib') : '';

			$return_array[] = __esc('INSERT SUCCEEDED:', 'hmib') . ' ' . $label . $again;

			continue;
		}

		$owner = db_fetch_row_prepared('SELECT name, version
			FROM plugin_hmib_hrSystemTypes
			WHERE id = ?',
			[(int) $id]);

		if (is_array($owner) && cacti_sizeof($owner)) {
			$return_array[] = '<strong>' . __esc('INSERT REFUSED:', 'hmib') . '</strong> ' . $label . ' - ' . __esc('the id %d is that of the OS Type \'%s\' (%s), which has other patterns. Leave the id empty to have a new one assigned.', (int) $id, $owner['name'], $owner['version'], 'hmib');
		} else {
			$return_array[] = '<strong>' . __esc('INSERT FAILED:', 'hmib') . '</strong> ' . $label;
		}
	}

	return $return_array;
}

/**
 * Renders the add/edit form for a single host type (name, version,
 * sysDescr/sysObjectID match patterns), pre-populated from the database
 * when editing an existing entry. Called from this script's main
 * request-dispatch switch when action=edit.
 *
 * @return void
 *
 * @global array $config Reserved/declared for parity with other
 *                       functions in this file; not used directly
 *                       here.
 */
function hmib_host_type_edit(): void {
	global $config, $hmib_frequencies;

	// ================= input validation =================
	input_validate_input_number(get_request_var('id'));
	// ====================================================

	// file: mactrack_device_types.php, action: edit
	$fields_host_type_edit = [
	'spacer0' => [
		'method'        => 'spacer',
		'friendly_name' => __('Device Scanning Function Options', 'hmib')
		],
	'name' => [
		'method'        => 'textbox',
		'friendly_name' => __('Name', 'hmib'),
		'description'   => __('Give this Host Type a meaningful name.', 'hmib'),
		'value'         => '|arg1:name|',
		'max_length'    => '250'
		],
	'version' => [
		'method'        => 'textbox',
		'friendly_name' => __('Version', 'hmib'),
		'description'   => __('Fill in the name for the version of this Host Type.', 'hmib'),
		'value'         => '|arg1:version|',
		'max_length'    => '10',
		'size'          => '10'
		],
	'sysDescrMatch' => [
		'method'        => 'textbox',
		'friendly_name' => __('System Description Match', 'hmib'),
		/* xgettext:no-php-format */
		'description'   => __('Provide key information to help HMIB detect the type of Host.  SQL Where expressions are supported.  SQL Where wildcard character is the \'%\' sign. Regular Expressions have been removed due to compatibility issues.', 'hmib'),
		'value'         => '|arg1:sysDescrMatch|',
		'max_length'    => '250'
		],
	'sysObjectID' => [
		'method'        => 'textbox',
		'friendly_name' => __('Vendor snmp Object ID', 'hmib'),
		/* xgettext:no-php-format */
		'description'   => __('Provide key information to help HMIB detect the type of Host.  SQL Where expressions are supported.  SQL Where wildcard character is the \'%\' sign. Regular Expressions have been removed due to compatibility issues.', 'hmib'),
		'value'         => '|arg1:sysObjectID|',
		'max_length'    => '250'
		],
	'id' => [
		'method' => 'hidden_zero',
		'value'  => '|arg1:id|'
		],
	'_id' => [
		'method' => 'hidden_zero',
		'value'  => '|arg1:id|'
		],
	'save_component_host_type' => [
		'method' => 'hidden',
		'value'  => '1'
		]
	];

	$fields_host_type_edit['spacer1'] = [
		'method'        => 'spacer',
		'friendly_name' => __('Collection Frequencies', 'hmib')
	];

	foreach (hmib_type_frequency_fields() as $field => $label) {
		$fields_host_type_edit[$field] = [
			'method'        => 'drop_array',
			'friendly_name' => $label,
			'description'   => __('How often to collect this table from Devices of this type.', 'hmib'),
			'value'         => '|arg1:' . $field . '|',
			'default'       => '',
			// + keeps the numeric keys
			'array'         => ['' => __('Use global setting', 'hmib')] + $hmib_frequencies
		];
	}

	if (!isempty_request_var('id')) {
		$host_type    = db_fetch_row_prepared('SELECT * FROM plugin_hmib_hrSystemTypes WHERE id = ?', [get_filter_request_var('id')]);
		$header_label = __esc('Host MIB OS Types [edit: %s]', is_array($host_type) ? $host_type['name'] : '', 'hmib');
	} else {
		$header_label = __('Host MIB OS Types [new]', 'hmib');
	}

	form_start('hmib_types.php');

	html_start_box($header_label, '100%', false, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['form_name' => 'chk'],
			'fields' => inject_form_variables($fields_host_type_edit, ($host_type ?? []))
		]
	);

	html_end_box();

	if (isset($host_type)) {
		form_save_button('hmib_types.php', 'save', 'id');
	} else {
		form_save_button('cancel', 'save', 'id');
	}
}

/**
 * Fetches host types matching the current text filter, each annotated
 * with a count of devices currently assigned to it, sorted and
 * optionally paginated per the current sort/page request variables.
 * Called from hmib_host_type() to populate the list view, and from
 * hmib_host_type_export() to gather all matching rows for CSV export.
 *
 * @param string $sql_where    Reference, receives the generated SQL
 *                             WHERE clause for the current filter (for
 *                             reuse in a matching COUNT(*) query).
 * @param int    $rows         The number of rows per page to return
 *                             when $apply_limits is true.
 * @param bool   $apply_limits Whether to apply pagination (LIMIT); pass
 *                             false to fetch all matching rows (e.g.
 *                             for export).
 *
 * @return array The matching plugin_hmib_hrSystemTypes rows, each with
 *               an added 'totals' column (assigned device count).
 */
function hmib_get_host_types(string &$sql_where, int $rows, bool $apply_limits = true): array {
	if (get_request_var('filter') != '') {
		$sql_where = ' WHERE (
			plugin_hmib_hrSystemTypes.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . '
			OR plugin_hmib_hrSystemTypes.version LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . '
			OR plugin_hmib_hrSystemTypes.sysObjectID LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . '
			OR plugin_hmib_hrSystemTypes.sysDescrMatch LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
	}

	$columns     = hmib_host_type_sort_columns();
	$sort_column = get_request_var('sort_column');

	// the column reaches the ORDER BY, so only a column this table shows is used
	if (!in_array($sort_column, $columns, true)) {
		$sort_column = 'name';
		set_request_var('sort_column', $sort_column);
	}

	$sql_order = [];

	// a shift-click sort is kept by core per page as column => direction, in click order
	if (function_exists('get_order_string_page') && is_array($_SESSION['sort_data'][get_order_string_page(false)] ?? null)) {
		foreach ($_SESSION['sort_data'][get_order_string_page(false)] as $column => $sort_direction) {
			if (in_array($column, $columns, true)) {
				$sql_order[] = '`' . $column . '` ' . (strtoupper((string) $sort_direction) === 'DESC' ? 'DESC' : 'ASC');
			}
		}
	}

	if (!cacti_sizeof($sql_order)) {
		$sql_order[] = '`' . $sort_column . '` ' . (get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC');
	}

	$sql_order = 'ORDER BY ' . implode(', ', $sql_order);

	if ($apply_limits) {
		$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;
	} else {
		$sql_limit = '';
	}

	$query_string = "SELECT plugin_hmib_hrSystemTypes.*, count(host_type) AS totals
		FROM plugin_hmib_hrSystemTypes
		LEFT JOIN plugin_hmib_hrSystem
		ON plugin_hmib_hrSystemTypes.id=plugin_hmib_hrSystem.host_type
		$sql_where
		GROUP BY plugin_hmib_hrSystemTypes.id
		$sql_order
		$sql_limit";

	// print $query_string;

	return db_fetch_assoc($query_string);
}

/**
 * Renders the main Host Type list page: the filter box, a sortable/
 * paginated table of host types with their assigned device counts, and
 * the bulk-actions dropdown. Called from this script's main
 * request-dispatch switch as the default view (no action, or
 * action=ajax_hosttypes not matched elsewhere).
 *
 * @return void
 *
 * @global array $host_types_actions Map of drp_action value => action
 *                                   label, used for the bulk-actions
 *                                   dropdown.
 * @global array $hmib_host_types   Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global array $config            Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global array $item_rows         Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 */
function hmib_host_type(): void {
	global $host_types_actions, $hmib_host_types, $config, $item_rows;

	hmib_validate_request_vars();

	if (get_request_var('rows') == -1) {
		$row_limit = read_config_option('num_rows_table');
	} elseif (get_request_var('rows') == -2) {
		$row_limit = 999999;
	} else {
		$row_limit = get_request_var('rows');
	}

	html_start_box(__('Host MIB OS Type Filters', 'hmib'), '100%', false, 3, 'center', 'hmib_types.php?action=edit');
	hmib_host_type_filter();
	html_end_box();

	$sql_where = '';

	$host_types = hmib_get_host_types($sql_where, $row_limit);

	$total_rows = db_fetch_cell('SELECT
		COUNT(*)
		FROM plugin_hmib_hrSystemTypes' . $sql_where);

	$nav = html_nav_bar('hmib_types.php', MAX_DISPLAY_PAGES, get_request_var('page'), $row_limit, $total_rows, 9, __('OS Types', 'hmib'), 'page', 'main');

	form_start('hmib_types.php');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	$display_text = [
		'name'          => [__('Host Type Name', 'hmib'), 'ASC'],
		'version'       => [__('OS Version', 'hmib'), 'DESC'],
		'totals'        => [__('Hosts', 'hmib'), 'DESC'],
		'sysObjectID'   => [__('SNMP ObjectID', 'hmib'), 'DESC'],
		'sysDescrMatch' => [__('SNMP Sys Description Match', 'hmib'), 'ASC']
	];

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));

	if (cacti_sizeof($host_types)) {
		foreach ($host_types as $host_type) {
			form_alternate_row('line' . $host_type['id'], true);
			form_selectable_cell('<a class="linkEditMain" href="' . htmlspecialchars('hmib_types.php?action=edit&id=' . $host_type['id']) . '">' . html_escape($host_type['name']) . '</a>', $host_type['id']);
			form_selectable_ecell($host_type['version'], $host_type['id']);
			form_selectable_cell($host_type['totals'], $host_type['id']);
			form_selectable_ecell($host_type['sysObjectID'], $host_type['id']);
			form_selectable_ecell($host_type['sysDescrMatch'], $host_type['id']);
			form_checkbox_cell($host_type['name'], $host_type['id']);
			form_end_row();
		}
	} else {
		print "<tr><td colspan='10'><em>" . __('No Host Types Found', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($host_types)) {
		print $nav;
	}

	// draw the dropdown containing a list of available actions for this form
	draw_actions_dropdown($host_types_actions);

	form_end();
}

/**
 * Renders the Host Type list's filter box (row-count selector and text
 * filter input) along with its supporting client-side JS handlers for
 * applying/clearing the filter, rescanning types, and
 * importing/exporting. Called from hmib_host_type() before rendering
 * the list table.
 *
 * @return void
 *
 * @global array $item_rows Cacti's standard row-count option list,
 *                         used to populate the rows-per-page dropdown.
 */
function hmib_host_type_filter(): void {
	global $item_rows;

	?>
	<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
	$(function() {
		$('#types').submit(function(event) {
			event.preventDefault();
			applyFilter();
		});

		$('#rows').change(function() {
			applyFilter();
		});

		$('#clear').click(function() {
			clearFilter();
		});

		$('#rescan').click(function() {
			rescanTypes();
		});

		$('#import').click(function() {
			importTypes();
		});

		$('#export').click(function() {
			exportTypes();
		});
	});

	function applyFilter() {
		strURL = '?rows=' + $('#rows').val();
		strURL += '&filter=' + encodeURIComponent($('#filter').val());
		strURL += '&header=false';
		loadPageNoHeader(strURL);
	}

	function clearFilter() {
		strURL = '?clear=true&header=false';
		loadPageNoHeader(strURL);
	}

	function rescanTypes() {
		$.post('hmib_types.php', {scan: 'true', __csrf_magic: csrfMagicToken}).always(function() {
			loadPageNoHeader('hmib_types.php?header=false');
		});
	}

	function importTypes() {
		strURL = '?action=import&header=false';
		loadPageNoHeader(strURL);
	}

	function exportTypes() {
		strURL = '?export=true&header=false';
		document.location = strURL;
	}

	</script>
	<tr class='even'>
		<td>
			<form id='types'>
			<table class='filterTable' role='presentation'>
				<tr>
					</td>
					<td>
						<?php print __('Search', 'hmib'); ?>
					</td>
					<td>
						<input type='text' id='filter' size='25' value='<?php print html_escape_request_var('filter'); ?>'>
					</td>
					<td>
						<?php print __('OS Type', 'hmib'); ?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php if (get_request_var('rows') == '-1') {?> selected<?php }?>><?php print __('Default', 'hmib'); ?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'";

									if (get_request_var('rows') == $key) {
										print ' selected';
									} print '>' . $value . '</option>';
								}
							}
	?>
						</select>
					</td>
					<td>
						<span>
							<button id='refresh' type='submit' class='ui-button ui-corner-all ui-widget'><?php print __('Go', 'hmib'); ?></button>
							<button id='clear' type='button' class='ui-button ui-corner-all ui-widget'><?php print __('Clear', 'hmib'); ?></button>
							<button id='rescan' type='button' class='ui-button ui-corner-all ui-widget' title='<?php print __('Scan for New or Unknown Device Types', 'hmib'); ?>'><?php print __('Rescan', 'hmib'); ?></button>
							<button id='import' type='button' class='ui-button ui-corner-all ui-widget' title='<?php print __('Import Host Types from a CSV File', 'hmib'); ?>'><?php print __('Import', 'hmib'); ?></button>
							<button id='export' type='button' class='ui-button ui-corner-all ui-widget' title='<?php print __('Export Host Types to Share with Others', 'hmib'); ?>'><?php print __('Export', 'hmib'); ?></button>
						</span>
					</td>
				</tr>
			</table>
			<input type='hidden' name='page' value='<?php print get_request_var('page'); ?>'>
			</form>
		</td>
	</tr>
	<?php
}
