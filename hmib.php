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

// Ensure helper functions defined in setup.php (e.g. plugin_hmib_csp_nonce())
// are available even when this page is loaded directly and no hmib hook that
// would otherwise include setup.php has fired (for example when the plugin has
// been disabled by a prior error). require_once is safe against redefinition.
require_once(__DIR__ . '/setup.php');
require_once(__DIR__ . '/includes/permissions.php');
require_once(__DIR__ . '/includes/summary.php');

set_default_action('summary_dashboard');

if (get_request_var('action') == 'ajax_hosts') {
	// Serves the dashboard's device drop_callback; no 'Any'/'None' entries since a
	// dashboard always targets one real Host MIB device.
	get_allowed_ajax_hosts(false, false, 'h.id IN (SELECT host_id FROM plugin_hmib_hrSystem)');
	exit;
}

$hmib_hrSWTypes = [
	0 => __('Error', 'hmib'),
	1 => __('Unknown', 'hmib'),
	2 => __('Operating System', 'hmib'),
	3 => __('Device Driver', 'hmib'),
	4 => __('Application', 'hmib')
];

$hmib_hrSWRunStatus = [
	1 => __('Running', 'hmib'),
	2 => __('Runnable', 'hmib'),
	3 => __('Not Runnable', 'hmib'),
	4 => __('Invalid', 'hmib')
];

$hmib_hrDeviceStatus = [
	0 => __('Present', 'hmib'),
	1 => __('Unknown', 'hmib'),
	2 => __('Running', 'hmib'),
	3 => __('Warning', 'hmib'),
	4 => __('Testing', 'hmib'),
	5 => __('Down', 'hmib')
];

$hmib_types = array_rekey(db_fetch_assoc('SELECT *
	FROM plugin_hmib_types
	ORDER BY description'), 'id', 'description');

// Dashboard AJAX endpoints are dispatched here, after the status maps above are
// initialized (the hardware card reads $hmib_hrDeviceStatus) but before any page
// output, and exit without rendering the full page.
if (get_request_var('action') == 'dashboard_card') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_dashboard_card_ajax();
	exit;
}

if (get_request_var('action') == 'dashboard_layout') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_dashboard_layout_save();
	exit;
}

if (get_request_var('action') == 'dashboard_refresh') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_dashboard_refresh_save();
	exit;
}

if (get_request_var('action') == 'dashboard_poll') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_dashboard_poll_start();
	exit;
}

if (get_request_var('action') == 'dashboard_poll_status') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_dashboard_poll_status();
	exit;
}

if (get_request_var('action') == 'summary_card') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_summary_card_ajax();
	exit;
}

if (get_request_var('action') == 'summary_layout') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_summary_layout_save();
	exit;
}

if (get_request_var('action') == 'summary_refresh') {
	header('Content-Type: application/json; charset=UTF-8');
	print hmib_summary_refresh_save();
	exit;
}

general_header();

// Shared card chrome + chart-widget primitives. On Cacti 1.2.32+ these ship in
// core and are loaded by the common page header; bundle the plugin's own copy
// only when core does not provide them.
// @codeCoverageIgnoreStart -- fallback runs only on cores lacking the bundle;
// the end-to-end run installs a core that ships it, so CI cannot reach here.
if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
	print get_md5_include_css('plugins/hmib/css/cards.css');
}

if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
	print get_md5_include_css('plugins/hmib/css/card-widgets.css');
}
// @codeCoverageIgnoreEnd

// Load this plugin's per-theme glyph styling: base rules plus the active
// theme's override file when one is shipped (see plugins/hmib/css/).
print get_md5_include_css('plugins/hmib/css/hmib.css');

// Validate the theme against the shipped override list before using it in a
// path: get_selected_theme() can return an unvalidated session value on older
// Cacti releases, which must not reach the filesystem/URL unchecked.
$hmib_theme = get_selected_theme();

if (in_array($hmib_theme, ['dark', 'deepness', 'emerald', 'midwinter', 'paper-plane', 'sunrise'], true)) {
	$hmib_theme_css = 'plugins/hmib/css/' . $hmib_theme . '.css';

	if (file_exists($config['base_path'] . '/' . $hmib_theme_css)) {
		print get_md5_include_css($hmib_theme_css);
	}
}

hmib_tabs();

switch(get_nfilter_request_var('action')) {
	case 'summary':
		hmib_summary();

		break;
	case 'running':
		hmib_running();

		break;
	case 'hardware':
		hmib_hardware();

		break;
	case 'storage':
		hmib_storage();

		break;
	case 'devices':
		hmib_devices();

		break;
	case 'dashboard':
		hmib_dashboard();

		break;
	case 'summary_dashboard':
		hmib_summary_dashboard();

		break;
	case 'history':
		hmib_history();

		break;
	case 'events':
		hmib_events();

		break;
	case 'software':
		hmib_software();

		break;
	case 'graphs':
		hmib_view_graphs();

		break;
}

bottom_footer();

/**
 * Prints the Go and Clear button cell the Host MIB filters share.
 *
 * @return void
 */
function hmib_filter_buttons(): void {
	?>
	<td>
		<span>
			<button id='refresh' type='button' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __('Go', 'hmib'); ?></button>
			<button id='clear' type='button' class='ui-button ui-corner-all ui-widget'><?php print __('Clear', 'hmib'); ?></button>
		</span>
	</td>
	<?php
}

/**
 * Prints the Search filter cells the Host MIB filters share.
 *
 * @return void
 */
function hmib_filter_search(): void {
	?>
	<td>
		<label for='filter'><?php print __('Search', 'hmib'); ?></label>
	</td>
	<td>
		<input type='text' size='30' id='filter' value='<?php print html_escape_request_var('filter'); ?>'>
	</td>
	<?php
}

/**
 * Prints the label and drop down cells of one filter, with the value of the
 * request variable of the same name selected.
 *
 * @param string      $id      The id of the drop down and its request variable.
 * @param string      $label   The translated label.
 * @param array       $options The translated names by value.
 * @param string|null $first   The name of the first option, -1; All when null.
 *
 * @return void
 */
function hmib_filter_select(string $id, string $label, array $options, ?string $first = null): void {
	?>
	<td>
		<label for='<?php print $id; ?>'><?php print $label; ?></label>
	</td>
	<td>
		<select id='<?php print $id; ?>'>
			<?php
	foreach (['-1' => $first ?? __('All', 'hmib')] + $options as $value => $name) {
		print "<option value='" . html_escape((string) $value) . "'" . ((string) get_request_var($id) === (string) $value ? ' selected' : '') . '>' . html_escape((string) $name) . '</option>';
	}
	?>
		</select>
	</td>
	<?php
}

/**
 * Prints the OS Type, Device and Template filter cells the Host MIB tabs
 * share. Each list offers only what has Host MIB data, and the Device list
 * follows the chosen OS type.
 *
 * @param bool $device Whether to include the Device filter.
 *
 * @return void
 */
function hmib_filter_type_device_template(bool $device = true): void {
	?>
	<td>
		<label for='ostype'><?php print __('OS Type', 'hmib'); ?></label>
	</td>
	<td>
		<select id='ostype'>
			<option value='-1'<?php if (get_request_var('ostype') == '-1') {?> selected<?php }?>><?php print __('All', 'hmib'); ?></option>
			<option value='0'<?php if (get_request_var('ostype') == '0') {?> selected<?php }?>><?php print __('Unknown', 'hmib'); ?></option>
			<?php
			$ostypes = db_fetch_assoc("SELECT DISTINCT id, CONCAT_WS('', name, ' [', version, ']') AS name
				FROM plugin_hmib_hrSystemTypes AS hrst
				INNER JOIN plugin_hmib_hrSystem AS hrs
				ON hrst.id=hrs.host_type
				WHERE name!=''" . hmib_host_filter_sql('hrs.host_id') . ' ORDER BY name');

	if (cacti_sizeof($ostypes)) {
		foreach ($ostypes as $t) {
			print "<option value='" . (int) $t['id'] . "' " . (get_request_var('ostype') == $t['id'] ? 'selected' : '') . '>' . html_escape($t['name']) . '</option>';
		}
	}
	?>
		</select>
	</td>
	<?php

	if ($device) {
		?>
		<td>
			<label for='device'><?php print __('Device', 'hmib'); ?></label>
		</td>
		<td>
			<select id='device'>
				<option value='-1'<?php if (get_request_var('device') == '-1') {?> selected<?php }?>><?php print __('All', 'hmib'); ?></option>
				<?php
		if (get_request_var('ostype') > 0) {
			$hosts = db_fetch_assoc_prepared('SELECT DISTINCT host.id, host.description
				FROM plugin_hmib_hrSystem AS hrs
				INNER JOIN host
				ON hrs.host_id=host.id
				WHERE hrs.host_type = ?' . hmib_host_filter_sql('hrs.host_id') . '
				ORDER BY description',
				[get_request_var('ostype')]);
		} else {
			$hosts = db_fetch_assoc('SELECT DISTINCT host.id, host.description
				FROM plugin_hmib_hrSystem AS hrs
				INNER JOIN host
				ON hrs.host_id=host.id' . hmib_host_filter_sql('hrs.host_id', ' WHERE ') . '
				ORDER BY description');
		}

		if (cacti_sizeof($hosts)) {
			foreach ($hosts as $h) {
				print "<option value='" . (int) $h['id'] . "' " . (get_request_var('device') == $h['id'] ? 'selected' : '') . '>' . html_escape($h['description']) . '</option>';
			}
		}
		?>
			</select>
		</td>
		<?php
	}

	?>
	<td>
		<label for='template'><?php print __('Template', 'hmib'); ?></label>
	</td>
	<td>
		<select id='template'>
			<option value='-1'<?php if (get_request_var('template') == '-1') {?> selected<?php }?>><?php print __('All', 'hmib'); ?></option>
			<?php
	$templates = db_fetch_assoc('SELECT DISTINCT ht.id, ht.name
		FROM host_template AS ht
		INNER JOIN host
		ON ht.id=host.host_template_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON host.id=hrs.host_id' . hmib_host_filter_sql('hrs.host_id', ' WHERE ') . '
		ORDER BY name');

	if (cacti_sizeof($templates)) {
		foreach ($templates as $t) {
			print "<option value='" . (int) $t['id'] . "' " . (get_request_var('template') == $t['id'] ? 'selected' : '') . '>' . html_escape($t['name']) . '</option>';
		}
	}
	?>
		</select>
	</td>
	<?php
}

/**
 * Keeps a requested process name as the agent reported it: names such as
 * (sd-pam) or c++ hold characters that sanitize_search_string() drops or
 * replaces. The name is only bound, compared or escaped, so only control
 * characters go, and it is cut to the 64 characters of hrSWRunName.
 *
 * @param string $name The requested name.
 *
 * @return string The name to filter on.
 */
function hmib_sanitize_process_name(string $name): string {
	return mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $name), 0, 64);
}

/**
 * Returns the request filters the Host MIB list views share: the rows and page,
 * and the Template, Device, OS type and Process filters.
 *
 * @param bool $device Whether the view filters on one Device.
 *
 * @return array The filters, as validate_store_request_vars() takes them.
 */
function hmib_view_filters(bool $device = true): array {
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
		'template' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'device' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'ostype' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'process' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => ['options' => 'hmib_sanitize_process_name']
		]
	];

	if (!$device) {
		unset($filters['device']);
	}

	return $filters;
}

/**
 * Renders the Process Events tab: the start, stop, restart and reboot events
 * of long-running processes (see includes/events.php), either one row per
 * event or, in the Stability view, one row per Device and process with its
 * counts, so the services that restart or stop most come first. Called from
 * this script's main request-dispatch switch when action=events.
 *
 * @return void
 *
 * @global array $config    Cacti global configuration array; used to build
 *                          the Device edit links.
 * @global array $item_rows Cacti's standard row-count option list.
 */
function hmib_events(): void {
	global $config, $item_rows;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters() + [
		'event' => [
			'filter'  => FILTER_VALIDATE_REGEXP,
			'options' => ['options' => ['regexp' => '/^(-1|start|stop|restart|reboot|installed|upgraded|removed)$/']],
			'pageset' => true,
			'default' => '-1'
		],
		'range' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '7'
		],
		'view' => [
			'filter'  => FILTER_VALIDATE_REGEXP,
			'options' => ['options' => ['regexp' => '/^(events|stability|alarms|software)$/']],
			'pageset' => true,
			'default' => 'events'
		],
		'filter' => [
			'filter'  => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'time',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	validate_store_request_vars($filters, 'sess_hmib_evt');
	// ================= input validation =================

	$view   = in_array(get_request_var('view'), ['stability', 'alarms', 'software'], true) ? get_request_var('view') : 'events';
	$ranges = [
		1   => __('Last 24 Hours', 'hmib'),
		7   => __('Last %d Days', 7, 'hmib'),
		30  => __('Last %d Days', 30, 'hmib'),
		90  => __('Last %d Days', 90, 'hmib'),
		0   => __('All', 'hmib'),
	];
	$range  = array_key_exists((int) get_request_var('range'), $ranges) ? (int) get_request_var('range') : 7;
	$types  = $view == 'software' ? hmib_software_event_types() : hmib_process_event_types();

	html_start_box(['alarms' => __('Alarms', 'hmib'), 'software' => __('Software Changes', 'hmib')][$view] ?? __('Process Events', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='events' method='get' action='hmib.php?action=events'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<td>
							<label for='view'><?php print __('View', 'hmib'); ?></label>
						</td>
						<td>
							<select id='view'>
								<option value='events'<?php print $view == 'events' ? ' selected' : ''; ?>><?php print __('Events', 'hmib'); ?></option>
								<option value='stability'<?php print $view == 'stability' ? ' selected' : ''; ?>><?php print __('Stability', 'hmib'); ?></option>
								<option value='alarms'<?php print $view == 'alarms' ? ' selected' : ''; ?>><?php print __('Alarms', 'hmib'); ?></option>
								<option value='software'<?php print $view == 'software' ? ' selected' : ''; ?>><?php print __('Software Changes', 'hmib'); ?></option>
							</select>
						</td>
						<?php if ($view != 'alarms') { ?>
						<?php
	if ($view != 'software') {
		$procs = db_fetch_assoc("SELECT DISTINCT name
			FROM plugin_hmib_hrSWRun_events
			WHERE name != ''" . hmib_host_filter_sql('host_id') . '
			ORDER BY name');

		hmib_filter_select('process', __('Process', 'hmib'), array_column((array) $procs, 'name', 'name'));
	}
	?>
						<td>
							<label for='event'><?php print __('Event', 'hmib'); ?></label>
						</td>
						<td>
							<select id='event'>
								<option value='-1'<?php print get_request_var('event') == '-1' ? ' selected' : ''; ?>><?php print __('All', 'hmib'); ?></option>
								<?php
	foreach ($types as $key => $type) {
		print "<option value='" . $key . "'" . (get_request_var('event') == $key ? ' selected' : '') . '>' . html_escape($type['label']) . '</option>';
	}
	?>
							</select>
						</td>
						<td>
							<label for='range'><?php print __('Range', 'hmib'); ?></label>
						</td>
						<td>
							<select id='range'>
								<?php
	foreach ($ranges as $days => $label) {
		print "<option value='" . (int) $days . "'" . ($range == $days ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}
	?>
							</select>
						</td>
						<?php } ?>
						<?php hmib_filter_select('rows', __('Entries', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=events';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + encodeURIComponent($('#filter').val());
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				// Not every view has these filters.
				$('#process, #event, #range').each(function() {
					strURL += '&' + this.id + '=' + encodeURIComponent($(this).val());
				});
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&view='     + $('#view').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				loadPageNoHeader('hmib.php?action=events&clear=true&header=false');
			}

			$(function() {
				$('#ostype, #device, #template, #process, #event, #range, #view, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#events').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	$num_rows   = get_request_var('rows') == '-1' ? (int) read_config_option('num_rows_table') : (int) get_request_var('rows');
	$num_rows   = $num_rows > 0 ? $num_rows : 30;

	if ($view == 'alarms') {
		hmib_alarms_list($num_rows);

		return;
	}

	$sql_limit  = ' LIMIT ' . ($num_rows * (max(1, (int) get_request_var('page')) - 1)) . ',' . $num_rows;
	$sql_where  = 'WHERE 1=1' . hmib_host_filter_sql('ev.host_id');
	$sql_params = [];

	if ($range > 0) {
		$sql_where   .= ' AND ev.time >= NOW() - INTERVAL ? DAY';
		$sql_params[] = $range;
	}

	if (get_request_var('template') != '-1') {
		$sql_where   .= ' AND host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where   .= ' AND host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where   .= ' AND hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ' AND hrst.id IS NULL';
	}

	if ($view != 'software' && get_request_var('process') != '-1') {
		$sql_where   .= ' AND ev.name = ?';
		$sql_params[] = get_request_var('process');
	}

	// The event kept from the other views is not one of this view's.
	if (isset($types[get_request_var('event')])) {
		$sql_where   .= ' AND ev.event = ?';
		$sql_params[] = get_request_var('event');
	}

	if (get_request_var('filter') != '') {
		$sql_where   .= ' AND (host.description LIKE ? OR ev.name LIKE ? OR host.hostname LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql_from = 'FROM ' . ($view == 'software' ? 'plugin_hmib_hrSWInstalled_events' : 'plugin_hmib_hrSWRun_events') . " AS ev
		INNER JOIN host
		ON host.id = ev.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id = host.id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id = hrs.host_type";

	if ($view == 'stability') {
		$sql_order = hmib_summary_order_by('evt', ['restarts', 'stops', 'starts', 'events', 'last_event', 'avg_up', 'description', 'ev.name'], 'restarts');

		$rows = db_fetch_assoc_prepared("SELECT ev.host_id, ev.name, host.description,
			SUM(ev.event = 'restart') AS restarts,
			SUM(ev.event = 'stop') AS stops,
			SUM(ev.event = 'start') AS starts,
			COUNT(*) AS events,
			MAX(ev.time) AS last_event,
			AVG(CASE WHEN ev.event IN ('restart', 'stop') THEN ev.up_seconds END) AS avg_up
			$sql_from
			$sql_where
			GROUP BY ev.host_id, ev.name, host.description
			$sql_order
			$sql_limit", $sql_params);

		$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) FROM (
			SELECT ev.host_id, ev.name
			$sql_from
			$sql_where
			GROUP BY ev.host_id, ev.name) AS grouped", $sql_params);

		$display_text = [
			'description' => ['display' => __('Hostname', 'hmib'),     'sort' => 'ASC',  'align' => 'left'],
			'ev.name'     => ['display' => __('Process', 'hmib'),      'sort' => 'ASC',  'align' => 'left'],
			'restarts'    => ['display' => __('Restarts', 'hmib'),     'sort' => 'DESC', 'align' => 'right'],
			'stops'       => ['display' => __('Stops', 'hmib'),        'sort' => 'DESC', 'align' => 'right'],
			'starts'      => ['display' => __('Starts', 'hmib'),       'sort' => 'DESC', 'align' => 'right'],
			'avg_up'      => ['display' => __('Average Up Time', 'hmib'), 'sort' => 'ASC', 'align' => 'right', 'tip' => __('How long the process ran, on average, before it stopped or restarted.', 'hmib')],
			'last_event'  => ['display' => __('Last Event', 'hmib'),   'sort' => 'DESC', 'align' => 'right'],
		];
	} else {
		$sql_order = hmib_summary_order_by('evt', ['time', 'description', 'ev.name', 'event', $view == 'software' ? 'previous' : 'up_seconds'], 'time');

		$rows = db_fetch_assoc_prepared("SELECT ev.*, host.description
			$sql_from
			$sql_where
			$sql_order
			$sql_limit", $sql_params);

		$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
			$sql_from
			$sql_where", $sql_params);

		$display_text = [
			'time'        => ['display' => __('Time', 'hmib'),     'sort' => 'DESC', 'align' => 'left'],
			'description' => ['display' => __('Hostname', 'hmib'), 'sort' => 'ASC',  'align' => 'left'],
			'ev.name'     => ['display' => $view == 'software' ? __('Package', 'hmib') : __('Process', 'hmib'), 'sort' => 'ASC', 'align' => 'left'],
			'event'       => ['display' => __('Event', 'hmib'),    'sort' => 'ASC',  'align' => 'center'],
		];

		if ($view == 'software') {
			$display_text['previous'] = ['display' => __('Before', 'hmib'), 'sort' => 'ASC', 'align' => 'left', 'tip' => __('The package an upgrade replaced.', 'hmib')];
		} else {
			$display_text['up_seconds']  = ['display' => __('Was Up For', 'hmib'), 'sort' => 'ASC', 'align' => 'right', 'tip' => __('How long the process had been running when it stopped or restarted.', 'hmib')];
			$display_text['nosort_inst'] = ['display' => __('Instances', 'hmib'), 'align' => 'right', 'tip' => __('The number of processes of this name before and after the event.', 'hmib')];
		}
	}

	$nav = html_nav_bar('hmib.php?action=events', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, (int) $total_rows, cacti_sizeof($display_text), __('Events', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=events');

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			$name = $row['name'] !== '' ? $row['name'] : __('(Device reboot)', 'hmib');

			if ($view != 'stability') {
				form_selectable_cell(html_escape((string) $row['time']), $id);
			}

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['description'], get_request_var('filter')), $id);
			}

			form_selectable_cell(filter_value($name, get_request_var('filter')), $id);

			if ($view == 'stability') {
				form_selectable_cell(number_format_i18n((int) $row['restarts'], 0), $id, '', 'right');
				form_selectable_cell(number_format_i18n((int) $row['stops'], 0), $id, '', 'right');
				form_selectable_cell(number_format_i18n((int) $row['starts'], 0), $id, '', 'right');
				form_selectable_cell(hmib_process_event_duration($row['avg_up'] !== null ? (int) round((float) $row['avg_up']) : null), $id, '', 'right');
				form_selectable_cell(html_escape((string) $row['last_event']), $id, '', 'right');
			} elseif ($view == 'software') {
				form_selectable_cell(hmib_process_event_pill((string) $row['event'], $types), $id, '', 'center');
				form_selectable_cell(filter_value($row['previous'], get_request_var('filter')), $id);
			} else {
				form_selectable_cell(hmib_process_event_pill((string) $row['event']), $id, '', 'center');
				form_selectable_cell(hmib_process_event_duration($row['up_seconds'] !== null ? (int) $row['up_seconds'] : null), $id, '', 'right');
				form_selectable_cell((int) $row['instances_before'] . ' &rarr; ' . (int) $row['instances_after'], $id, '', 'right');
			}

			$id++;

			form_end_row();
		}
	} else {
		[$none, $why] = $view == 'software'
			? [__esc('No Software Changes Found', 'hmib'), __esc('Changes are recorded from the second installed-software collection of a Device.', 'hmib')]
			: [__esc('No Process Events Found', 'hmib'), __esc('Events are recorded for processes that run across at least two collections, from the second running-process collection after a Device is added.', 'hmib')];

		print '<tr><td colspan="' . cacti_sizeof($display_text) . '"><em>' . $none . '</em><br><span class="hmibCollectionReason">' . $why . '</span></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Renders the Alarms view of the Process Events tab: the open alarms first,
 * then those that closed in the last 7 days, each with the delivery state of
 * its latest outbox row. The request variables were validated by hmib_events().
 *
 * @param int $num_rows Rows per page.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array.
 */
function hmib_alarms_list(int $num_rows): void {
	global $config;

	// A row with no sequence only counts a streak: nothing was ever raised.
	$sql_where  = "WHERE (al.status = 'raised' OR (al.sequence > 0 AND al.last_changed >= NOW() - INTERVAL 7 DAY))" . hmib_host_filter_sql('al.host_id');
	$sql_params = [];

	if (get_request_var('template') != '-1') {
		$sql_where   .= ' AND host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where   .= ' AND host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where   .= ' AND hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ' AND hrst.id IS NULL';
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ' AND (host.description LIKE ? OR host.hostname LIKE ? OR al.summary LIKE ? OR CONVERT(al.subject USING utf8mb4) LIKE ?)';
		array_push($sql_params, ...array_fill(0, 4, '%' . get_request_var('filter') . '%'));
	}

	// LEFT JOIN: a Device whose SNMP never answered has alarms but no hrSystem row.
	$sql_from = 'FROM plugin_hmib_alarms AS al
		INNER JOIN host
		ON host.id = al.host_id
		LEFT JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id = host.id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id = hrs.host_type';

	$rows = db_fetch_assoc_prepared("SELECT al.*, host.description
		$sql_from
		$sql_where
		ORDER BY al.status = 'raised' DESC, al.last_changed DESC, al.id DESC
		LIMIT " . ($num_rows * (max(1, (int) get_request_var('page')) - 1)) . ',' . $num_rows, $sql_params);

	$total_rows = (int) db_fetch_cell_prepared("SELECT COUNT(*) $sql_from $sql_where", $sql_params);

	$delivery = [];

	if (cacti_sizeof($rows)) {
		$ids = array_column($rows, 'id');

		$delivery = array_column((array) db_fetch_assoc_prepared('SELECT alarm_id, state
			FROM plugin_hmib_alarm_outbox
			WHERE id IN (
				SELECT MAX(id)
				FROM plugin_hmib_alarm_outbox
				WHERE alarm_id IN (' . implode(', ', array_fill(0, cacti_count($ids), '?')) . ')
				GROUP BY alarm_id)', $ids), 'state', 'alarm_id');
	}

	$states = [
		'pending'    => __('Pending', 'hmib'),
		'delivered'  => __('Delivered', 'hmib'),
		'emailed'    => __('Emailed', 'hmib'),
		'suppressed' => __('Suppressed', 'hmib'),
		'skipped'    => __('Skipped', 'hmib'),
		'failed'     => __('Failed', 'hmib'),
	];

	$number = function ($value): string {
		return $value === null ? '-' : number_format_i18n((float) $value, floor((float) $value) == $value ? 0 : 1);
	};

	$display_text = [
		'nosort_device'     => ['display' => __('Device', 'hmib'),            'align' => 'left'],
		'nosort_kind'       => ['display' => __('Kind', 'hmib'),              'align' => 'left'],
		'nosort_subject'    => ['display' => __('Subject', 'hmib'),           'align' => 'left'],
		'nosort_severity'   => ['display' => __('Severity', 'hmib'),          'align' => 'center'],
		'nosort_status'     => ['display' => __('Status', 'hmib'),            'align' => 'center'],
		'nosort_since'      => ['display' => __('Since', 'hmib'),             'align' => 'left'],
		'nosort_value'      => ['display' => __('Value / Threshold', 'hmib'), 'align' => 'right'],
		'nosort_suppressed' => ['display' => __('Suppressed', 'hmib'),        'align' => 'center'],
		'nosort_delivery'   => ['display' => __('Delivery', 'hmib'),          'align' => 'left'],
	];

	$nav = html_nav_bar('hmib.php?action=events', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Alarms', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=events');

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			$open = $row['status'] === 'raised';

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['description'], get_request_var('filter')), $id);
			}

			if ($open) {
				$status = '<span class="ccPill ccPill--warn">' . __esc('Open', 'hmib') . '</span>';
			} elseif ((int) $row['episode'] === 0) {
				// An occurrence, such as a reboot, is never open.
				$status = '<span class="ccPill ccPill--none">' . __esc('Event', 'hmib') . '</span>';
			} else {
				$status = '<span class="ccPill ccPill--up">' . __esc('Recovered', 'hmib') . '</span>';
			}

			$state = $delivery[$row['id']] ?? '';

			form_selectable_cell(html_escape(hmib_alarm_kind_label($row['kind'])) . hmib_watch_graph_link($row), $id);
			form_selectable_cell(hmib_alarm_subject_html($row), $id);
			form_selectable_cell(hmib_alarm_severity_pill($row['severity']), $id, '', 'center');
			form_selectable_cell($status . ($open ? hmib_watch_alarm_links($row) : ''), $id, '', 'center');
			form_selectable_cell(html_escape((string) ($open ? $row['first_raised'] : $row['last_changed'])), $id);
			form_selectable_cell($row['value'] === null && $row['threshold'] === null ? '-' : $number($row['value']) . ' / ' . $number($row['threshold']), $id, '', 'right');
			form_selectable_cell($row['suppressed'] ? '<span class="ccPill ccPill--none">' . __esc('Suppressed', 'hmib') . '</span>' : '-', $id, '', 'center');
			form_selectable_cell($state === '' ? '-' : html_escape($states[$state] ?? $state), $id);

			$id++;

			form_end_row();
		}
	} else {
		print '<tr><td colspan="' . cacti_sizeof($display_text) . '"><em>' . __esc('No Alarms Found', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Renders the Running Process History view: validates/stores this
 * view's filter request variables (rows, page, template, device,
 * ostype, process, text filter, sort), renders the filter box (OS
 * type/device/template/process selectors and search field), then
 * queries and displays a sortable/paginated table of historical
 * running-process records matching the selected filters. Called from
 * this script's main request-dispatch switch when action=history.
 *
 * @return void
 *
 * @global array $config              Reserved/declared for parity with
 *                                    other functions in this file; not
 *                                    used directly here.
 * @global array $item_rows           Cacti's standard row-count option
 *                                    list, used to populate the rows
 *                                    dropdown.
 * @global array $hmib_hrSWTypes      Reserved/declared for parity with
 *                                    other functions in this file; not
 *                                    used directly here.
 * @global array $hmib_hrSWRunStatus  Reserved/declared for parity with
 *                                    other functions in this file; not
 *                                    used directly here.
 */
function hmib_history(): void {
	global $config, $item_rows, $hmib_hrSWTypes, $hmib_hrSWRunStatus;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters() + [
		'filter' => [
			'filter'  => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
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

	validate_store_request_vars($filters, 'sess_hmib_hist');
	// ================= input validation =================

	html_start_box(__('Running Process History', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='history' method='get' action='hmib.php?action=history'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$procs = db_fetch_assoc("SELECT DISTINCT name
		FROM plugin_hmib_hrSWRun_last_seen AS hrswr
		WHERE name!='System Idle Time' AND name NOT LIKE '128%' AND (name IS NOT NULL AND name!='')" . hmib_host_filter_sql('hrswr.host_id') . '
		ORDER BY name');

	hmib_filter_select('process', __('Process', 'hmib'), array_column((array) $procs, 'name', 'name'));
	?>
						<?php hmib_filter_select('rows', __('Entries', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=history';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				strURL += '&process='  + encodeURIComponent($('#process').val());
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=history&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #type, #status, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#history').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_where  = "WHERE hrswls.name!='' AND hrswls.name!='System Idle Process'" . hmib_host_filter_sql('hrswls.host_id');
	$sql_params = [];
	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_order  = hmib_summary_order_by('hist', ['name', 'description', 'hrswls.name', 'last_seen', 'total_time'], 'name');

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	if (get_request_var('process') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrswls.name = ?';
		$sql_params[] = get_request_var('process');
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			'(host.description LIKE ? OR hrswls.name LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql = "SELECT hrswls.*, host.hostname, host.description, host.disabled
		FROM plugin_hmib_hrSWRun_last_seen AS hrswls
		INNER JOIN host
		ON host.id=hrswls.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id=host.id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id=hrs.host_type
		$sql_where
		$sql_order
		$sql_limit";

	// print $sql;

	$rows = db_fetch_assoc_prepared($sql, $sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_hmib_hrSWRun_last_seen AS hrswls
		INNER JOIN host
		ON host.id=hrswls.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id=host.id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id=hrs.host_type
		$sql_where", $sql_params);

	$display_text = [
		'description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'hrswls.name' => [
			'display' => __('Process', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'left'
		],
		'last_seen' => [
			'display' => __('Last Seen', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'right'
		],
		'total_time' => [
			'display' => __('Use Time (d:h:m)', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=history', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('History', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=history');

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['description'], get_request_var('filter')), $id);
			}

			form_selectable_cell(filter_value($row['name'], get_request_var('filter')), $id);
			form_selectable_cell(filter_value($row['last_seen'], get_request_var('filter')), $id, '', 'right');
			form_selectable_cell(hmib_get_runtime($row['total_time']), $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print '<tr><td colspan="4"><em>' . __('No Process History Found', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Formats a duration in seconds as an unpadded 'days:hours:minutes'
 * string (omitting seconds). Called from hmib_history() and hmib_running() to display
 * accumulated and current process run times.
 *
 * @param int $time The duration in seconds to format.
 *
 * @return string The formatted 'D:H:M' runtime string.
 */
function hmib_get_runtime(int $time): string {
	if ($time > 86400) {
		$days  = floor($time / 86400);
		$time %= 86400;
	} else {
		$days  = 0;
	}

	if ($time > 3600) {
		$hours = floor($time / 3600);
		$time %= 3600;
	} else {
		$hours = 0;
	}

	$minutes = floor($time / 60);

	return $days . ':' . $hours . ':' . $minutes;
}

/**
 * The SQL of a process's CPU % of its Device: NULL when it was never
 * measured, when its last measure is older than three performance
 * collections (the collector fails, or the Device is down) or when the
 * collector is disabled. Reads hrswr (plugin_hmib_hrSWRun), hrs
 * (plugin_hmib_hrSystem) and hrst (plugin_hmib_hrSystemTypes), and binds one
 * value, the global frequency: hmib_running_cpu_param().
 *
 * @return string An SQL expression.
 */
function hmib_running_cpu_sql(): string {
	// A frequency of 0 or less, disabled, leaves no time at all.
	return 'IF(hrswr.perf_time + 3 * COALESCE(hrst.hrSWRunPerf_freq, ?) > UNIX_TIMESTAMP(), '
		. 'hrswr.cpu_percent / GREATEST(COALESCE(hrs.numCpus, 0), 1), NULL)';
}

/**
 * The value hmib_running_cpu_sql() binds: the global frequency of the
 * performance collector, which an OS type without its own uses.
 *
 * @return int Seconds; 0 or less means disabled.
 */
function hmib_running_cpu_param(): int {
	return (int) read_config_option('hmib_hrSWRunPerf_freq');
}

/**
 * Renders the Running Processes view: validates/stores this view's
 * filter request variables (rows, page, template, device, ostype,
 * process, status, kernel threads, text filter, sort), renders the filter
 * box, then queries and displays a sortable/paginated table of currently
 * running processes, busiest first, across devices matching the selected
 * filters, with the health line under it. Called from this script's main
 * request-dispatch switch when action=running.
 *
 * @return void
 *
 * @global array $config              Cacti global configuration array;
 *                                    used to build device and process
 *                                    event links.
 * @global array $item_rows           Cacti's standard row-count option
 *                                    list, used to populate the rows
 *                                    dropdown.
 * @global array $hmib_hrSWTypes      Map of process type => label, for
 *                                    the Type column.
 * @global array $hmib_hrSWRunStatus  Map of process status => label, for
 *                                    the Status column and filter.
 */
function hmib_running(): void {
	global $config, $item_rows, $hmib_hrSWTypes, $hmib_hrSWRunStatus;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters() + [
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'status' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'kernel' => [
			'filter'  => FILTER_VALIDATE_REGEXP,
			'options' => ['options' => ['regexp' => '/^(-1|1)$/']],
			'pageset' => true,
			'default' => '-1'
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'cpu_pct',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	validate_store_request_vars($filters, 'sess_hmib_run');
	// ================= input validation =================

	html_start_box(__('Running Processes', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='running' method='get' action='hmib.php?action=running'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$procs = db_fetch_assoc("SELECT DISTINCT name
		FROM plugin_hmib_hrSWRun_last_seen AS hrswr
		WHERE name!='System Idle Time' AND name NOT LIKE '128%' AND (name IS NOT NULL AND name!='')" . hmib_host_filter_sql('hrswr.host_id') . '
		ORDER BY name');

	hmib_filter_select('process', __('Process', 'hmib'), array_column((array) $procs, 'name', 'name'));
	hmib_filter_select('status', __('Status', 'hmib'), $hmib_hrSWRunStatus);
	hmib_filter_select('kernel', __('Kernel Threads', 'hmib'), ['1' => __('Show', 'hmib')], __('Hide', 'hmib'));
	?>
						<?php hmib_filter_select('rows', __('Entries', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=running';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				strURL += '&process='  + encodeURIComponent($('#process').val());
				strURL += '&status='   + $('#status').val();
				strURL += '&kernel='   + $('#kernel').val();
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=running&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #status, #kernel, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#running').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_where  = "WHERE hrswr.name != '' AND hrswr.name != 'System Idle Process'" . hmib_host_filter_sql('hrswr.host_id');
	$sql_params = [];
	// Ties, such as processes not measured yet, in one order, so pages neither repeat nor skip a row.
	$sql_order  = hmib_summary_order_by('run', ['name', 'description', 'hrswr.name', 'path', 'parameters', 'cpu_pct', 'perfCpu', 'perfMemory', 'mem_pct', 'run_time', 'restarts', 'type', 'status'], 'cpu_pct') . ', hrswr.host_id, hrswr.`index`';

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	foreach (['process' => 'hrswr.name', 'status' => 'hrswr.status'] as $var => $column) {
		if (get_request_var($var) != '-1') {
			$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . " $column = ?";
			$sql_params[] = get_request_var($var);
		}
	}

	// The agents report kernel threads as the operating system or a driver, and
	// Net-SNMP a zombie too, its command line being empty: a chosen status or
	// process shows them.
	if (get_request_var('kernel') != '1' && get_request_var('status') == '-1' && get_request_var('process') == '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrswr.type NOT IN (2, 3)';
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			' (host.description LIKE ? OR hrswr.name LIKE ? OR hrswr.parameters LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql_from = "FROM plugin_hmib_hrSWRun AS hrswr
		INNER JOIN host
		ON host.id=hrswr.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs
		ON hrs.host_id=host.id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id=hrs.host_type";

	// The restarts are counted once per Device and name, so the join adds no rows,
	// and of the chosen Device only, as its index then skips the rest of the fleet.
	$ev_where  = get_request_var('device') != '-1' ? 'AND host_id = ?' : '';
	$ev_params = $ev_where !== '' ? [get_request_var('device')] : [];

	$rows = db_fetch_assoc_prepared("SELECT hrswr.*, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(hrswr.first_seen) AS run_time,
		" . hmib_running_cpu_sql() . " AS cpu_pct,
		IF(hrs.memSize > 0, hrswr.perfMemory * 1024 * 100 / hrs.memSize, NULL) AS mem_pct,
		IFNULL(ev.restarts, 0) AS restarts,
		host.hostname, host.description, host.disabled
		$sql_from
		LEFT JOIN (
			SELECT host_id, name, COUNT(*) AS restarts
			FROM plugin_hmib_hrSWRun_events
			WHERE event IN ('restart', 'stop')
			AND time > NOW() - INTERVAL 7 DAY
			$ev_where
			GROUP BY host_id, name
		) AS ev
		ON ev.host_id = hrswr.host_id
		AND ev.name = hrswr.name
		$sql_where
		$sql_order
		$sql_limit", array_merge([hmib_running_cpu_param()], $ev_params, $sql_params));

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) $sql_from $sql_where", $sql_params);

	$totals = db_fetch_row_prepared("SELECT
		SUM(hrswr.perfMemory) AS memory,
		SUM(hrswr.status = 3) AS not_runnable,
		SUM(hrswr.status = 4) AS invalid,
		SUM(" . hmib_running_cpu_sql() . ") AS cpu_pct,
		SUM(IF(hrs.memSize > 0, hrswr.perfMemory * 1024 * 100 / hrs.memSize, NULL)) AS mem_pct
		$sql_from
		$sql_where", array_merge([hmib_running_cpu_param()], $sql_params));

	// The figures sort largest first and align right.
	$figure = fn (string $display, ?string $tip = null): array => ['display' => $display, 'sort' => 'DESC', 'align' => 'right'] + ($tip === null ? [] : ['tip' => $tip]);

	$display_text = [
		'description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'hrswr.name' => [
			'display' => __('Process', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'left'
		],
		'path' => [
			'display' => __('Path', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'parameters' => [
			'display' => __('Parameters', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'cpu_pct'    => $figure(__('CPU %', 'hmib'), __('Average CPU between the last two performance collections, as a share of all of the Device\'s processors.', 'hmib')),
		'perfCpu'    => $figure(__('CPU (Hrs)', 'hmib')),
		'perfMemory' => $figure(__('Memory (MB)', 'hmib')),
		'mem_pct'    => $figure(__('Mem %', 'hmib')),
		'run_time'   => $figure(__('Running Time (d:h:m)', 'hmib'), __('How long this process id has been running, counted from the collection that first found it. A process already running when Host MIB first collected the Device shows the time since then.', 'hmib')),
		'restarts'   => $figure(__('Restarts (7d)', 'hmib'), __('Restarts and stops of this process in the last 7 days.', 'hmib')),
		'type' => [
			'display' => __('Type', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'right'
		],
		'status' => [
			'display' => __('Status', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right',
			'tip'     => __('On Linux: Runnable is sleeping, Not Runnable is waiting on disk (D) or stopped (T), Invalid is a zombie (Z) or an idle kernel thread (I). Zombies count as kernel threads, which a chosen Status shows.', 'hmib')
		]
	];

	$nav = html_nav_bar('hmib.php?action=running', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Processes', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=running');

	$app_dq = hmib_app_data_query();

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['description'], get_request_var('filter')), $id);
			}

			form_selectable_cell(filter_value($row['name'], get_request_var('filter')) . ' ' . hmib_get_graph_url($app_dq, 0, (int) $row['host_id'], $row['name']), $id);
			// Cut to fit; the whole text is in the tooltip, which core escapes.
			form_selectable_cell(filter_value($row['path'], get_request_var('filter')), $id, '', 'hmibEllipsis', $row['path']);
			form_selectable_cell(filter_value($row['parameters'], get_request_var('filter')), $id, '', 'hmibEllipsis', $row['parameters']);
			form_selectable_cell($row['cpu_pct'] === null ? '—' : number_format_i18n((float) $row['cpu_pct'], 1), $id, '', 'right');
			// hrSWRunPerfCPU counts centiseconds: 360000 to the hour.
			form_selectable_cell(number_format_i18n($row['perfCPU'] / 360000, 2), $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['perfMemory'] / 1024,2), $id, '', 'right');
			form_selectable_cell($row['mem_pct'] === null ? '—' : number_format_i18n((float) $row['mem_pct'], 1), $id, '', 'right');
			form_selectable_cell(hmib_get_runtime((int) $row['run_time']), $id, '', 'right');

			if ($row['restarts'] > 0) {
				$events_url = $config['url_path'] . 'plugins/hmib/hmib.php?action=events&reset=1&device=' . $row['host_id'] . '&process=' . urlencode($row['name']) . '&range=7&view=events';

				form_selectable_cell("<a class='linkEditMain' href='" . html_escape($events_url) . "'>" . number_format_i18n((int) $row['restarts'], 0) . '</a>', $id, '', 'right');
			} else {
				form_selectable_cell('0', $id, '', 'right');
			}

			form_selectable_cell((isset($hmib_hrSWTypes[$row['type']]) ? $hmib_hrSWTypes[$row['type']] : __('Unknown', 'hmib')), $id, '', 'right');
			form_selectable_cell((isset($hmib_hrSWRunStatus[$row['status']]) ? $hmib_hrSWRunStatus[$row['status']] : __('Unknown', 'hmib')), $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print hmib_empty_list_row(__('No Running Software Found', 'hmib'), cacti_sizeof($display_text), ['hrSWRun']);
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}

	running_legend(is_array($totals) ? $totals : [], (int) $total_rows, get_request_var('device') > 0);
}

/**
 * Renders the health line under the Running Processes table: how many
 * processes match the filters, how many of them are not runnable or invalid,
 * and their memory, plus their share of the CPU and memory when one Device is
 * shown. Called from hmib_running() after the process table has been built.
 *
 * @param array $totals     Sums over the matching rows: 'memory' (KB),
 *                          'not_runnable', 'invalid', 'cpu_pct' and 'mem_pct'
 *                          (null when none of the rows was measured).
 * @param int   $total_rows The number of matching rows.
 * @param bool  $one_device Whether the rows are of one Device, for which the
 *                          CPU and memory shares add up.
 *
 * @return void
 */
function running_legend(array $totals, int $total_rows, bool $one_device): void {
	html_start_box('', '100%', false, 3, 'center', '');
	print '<tr>';
	print '<td><b>' . __('Processes:', 'hmib') . '</b> ' . number_format_i18n($total_rows, 0) . '</td>';
	print '<td><b>' . __('Not Runnable:', 'hmib') . '</b> ' . number_format_i18n((int) ($totals['not_runnable'] ?? 0), 0) . '</td>';
	print '<td><b>' . __('Invalid:', 'hmib') . '</b> ' . number_format_i18n((int) ($totals['invalid'] ?? 0), 0) . '</td>';
	print '<td><b>' . __('Memory [MB]:', 'hmib') . '</b> ' . number_format_i18n((float) ($totals['memory'] ?? 0) / 1024, 2) . '</td>';

	if ($one_device) {
		// A sum of nothing measured is NULL, shown as a dash, not as 0.
		foreach (['cpu_pct' => __('CPU %:', 'hmib'), 'mem_pct' => __('Mem %:', 'hmib')] as $key => $label) {
			print '<td><b>' . $label . '</b> ' . (isset($totals[$key]) ? number_format_i18n((float) $totals[$key], 1) : '—') . '</td>';
		}
	}

	print '</tr>';
	html_end_box(false);
}

/**
 * Renders the Hardware view: validates/stores this view's filter
 * request variables (rows, page, template, device, type, ostype,
 * process, sort), renders the filter box, then queries and displays a
 * sortable/paginated table of detected hardware devices (per
 * hrDevices) across devices matching the selected filters. Called from
 * this script's main request-dispatch switch when action=hardware.
 *
 * @return void
 *
 * @global array $config             Cacti global configuration array;
 *                                   used to build device edit links.
 * @global array $item_rows          Cacti's standard row-count option
 *                                   list, used to populate the rows
 *                                   dropdown.
 * @global array $hmib_hrSWTypes     Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 * @global array $hmib_hrDeviceStatus Map of device status code =>
 *                                   display label, used to render each
 *                                   device's status.
 * @global array $hmib_types         Reserved/declared for parity with
 *                                   other functions in this file; not
 *                                   used directly here.
 */
function hmib_hardware(): void {
	global $config, $item_rows, $hmib_hrSWTypes, $hmib_hrDeviceStatus, $hmib_types;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters() + [
		'type' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'status' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'hrd.description',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	validate_store_request_vars($filters, 'sess_hmib_hw');
	// ================= input validation =================

	html_start_box(__('Hardware Inventory', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='hardware' method='get'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$types = db_fetch_assoc('SELECT DISTINCT hrd.type as type, ht.id as id, ht.description as description
		FROM plugin_hmib_hrDevices as hrd
		LEFT JOIN plugin_hmib_types as ht ON (hrd.type = ht.id)' . hmib_host_filter_sql('hrd.host_id', ' WHERE ') . '
		ORDER BY description');

	hmib_filter_select('type', __('Type', 'hmib'), array_column((array) $types, 'description', 'id'));
	?>
						<?php hmib_filter_select('status', __('Status', 'hmib'), $hmib_hrDeviceStatus); ?>
						<?php hmib_filter_select('rows', __('Entries', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=hardware';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&type='     + $('#type').val();
				strURL += '&status='   + $('#status').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function hmibSetStatus(status) {
				$('#status').val(status);
				applyFilter();
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=hardware&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #type, #status, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$(document).off('click.hmibStatus', '.hmibStatusFilter').on('click.hmibStatus', '.hmibStatusFilter', function(event) {
					event.preventDefault();
					hmibSetStatus($(this).data('status'));
				});

				$('#hardware').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_where  = "WHERE (hrd.description IS NOT NULL AND hrd.description!='')" . hmib_host_filter_sql('hrd.host_id');
	$sql_params = [];
	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_order  = hmib_summary_order_by('hw', ['hrd.description', 'host.description', 'type', 'status', 'errors'], 'hrd.description');

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	if (get_request_var('type') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrd.type = ?';
		$sql_params[] = get_request_var('type');
	}

	if (get_request_var('status') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrd.status = ?';
		$sql_params[] = get_request_var('status');
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			' (host.description LIKE ? OR hrd.description LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql = "SELECT hrd.*, host.hostname, host.description AS hd, host.disabled
		FROM plugin_hmib_hrDevices AS hrd
		INNER JOIN host ON host.id=hrd.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id
		$sql_where
		$sql_order
		$sql_limit";

	$rows = db_fetch_assoc_prepared($sql, $sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_hmib_hrDevices AS hrd
		INNER JOIN host ON host.id=hrd.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id
		$sql_where", $sql_params);

	$display_text = [
		'host.description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'hrd.description'  => [
			'display' => __('Hardware Description', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'left'
		],
		'type' => [
			'display' => __('Hardware Type', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'status' => [
			'display' => __('Status', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'center'
		],
		'errors' => [
			'display' => __('Errors', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=hardware', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Devices', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=hardware');

	// Cacti's interface data query, whose graphs a network device links to.
	$interfaces = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE hash = 'd75e406fdeca4fcef45b8be3a9a63cbc'");

	// hrDiskStorageMedia, and hrDiskStorageRemoveble as a TruthValue.
	$media     = [3 => __('Hard Disk', 'hmib'), 4 => __('Floppy Disk', 'hmib'), 5 => __('Optical Disk', 'hmib'), 6 => __('Optical Disk', 'hmib'), 7 => __('Optical Disk', 'hmib'), 8 => __('RAM Disk', 'hmib')];
	$removable = [1 => __('Removable', 'hmib'), 2 => __('Fixed', 'hmib')];

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['hd'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['hd'], get_request_var('filter')), $id);
			}

			$text = filter_value($row['description'], get_request_var('filter'));
			$kind = $hmib_types[$row['type']] ?? __('Unknown', 'hmib');

			if ($row['ifIndex'] > 0) {
				$text = hmib_get_graph_url($interfaces, 0, (int) $row['host_id'], (string) $row['ifIndex'], $text, false);
			}

			if ($row['diskMedia'] > 0) {
				$kind = implode(', ', array_filter([$media[$row['diskMedia']] ?? $kind, $row['diskCapacity'] > 0 ? hmib_memory($row['diskCapacity'] * 1024.0) : '', $removable[$row['diskRemovable']] ?? '']));
			}

			form_selectable_cell($text, $id);
			form_selectable_cell($kind, $id);
			form_selectable_cell(hmib_device_status_pill((int) $row['status']), $id, '', 'center');
			form_selectable_cell($row['errors'], $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print hmib_empty_list_row(__('No Hardware Found', 'hmib'), 1, ['hrDevices']);
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}

	print '<div class="center hmibLegendFooter">';

	hmib_device_status_legend();

	print '</div>';
}

/**
 * Maps an hrDeviceStatus code to the CSS pill class used to colour it.
 * Codes follow the Host Resources MIB (RFC 2790) hrDeviceStatus
 * enumeration (unknown/running/warning/testing/down = 1-5) plus this
 * plugin's 0 => Present default.
 *
 * @param int $status The hrDeviceStatus code.
 *
 * @return string The hmibStatus* CSS class name for that status.
 */
function hmib_device_status_class(int $status): string {
	switch ($status) {
		case 0:
			return 'hmibStatusPresent';
		case 2:
			return 'hmibStatusRunning';
		case 3:
			return 'hmibStatusWarning';
		case 4:
			return 'hmibStatusTesting';
		case 5:
			return 'hmibStatusDown';
		case 1:
		default:
			return 'hmibStatusUnknown';
	}
}

/**
 * Renders a single hrDeviceStatus value as a coloured, clickable status
 * pill. Clicking the pill sets the Hardware tab's Status filter to that
 * value (via hmibSetStatus()) and reapplies the filter.
 *
 * @param int $status The hrDeviceStatus code for the row.
 *
 * @return string The pill's HTML.
 *
 * @global array $hmib_hrDeviceStatus Map of status code => display label.
 */
function hmib_device_status_pill(int $status): string {
	global $hmib_hrDeviceStatus;

	$label = isset($hmib_hrDeviceStatus[$status]) ? $hmib_hrDeviceStatus[$status] : __('Unknown', 'hmib');
	$class = hmib_device_status_class($status);

	return "<a class='hmibStatus $class hmibStatusFilter' href='#' data-status='" . $status . "' title='" . __esc('Click to filter by this status', 'hmib') . "'>" . html_escape($label) . '</a>';
}

/**
 * Renders the Hardware tab status legend as a row of equal-width colour
 * chips, one per hrDeviceStatus value (Host Resources MIB, RFC 2790, plus
 * this plugin's Present default), matching the footer legend pattern used
 * by the thold/mactrack/servcheck views. The clickable filter drill-down
 * lives on the Status column pills, not the legend.
 *
 * @return void
 *
 * @global array $hmib_hrDeviceStatus Map of status code => display label.
 */
function hmib_device_status_legend(): void {
	global $hmib_hrDeviceStatus;

	html_start_box('', '100%', false, 3, 'center', '');

	$chip_min = 0;

	foreach ($hmib_hrDeviceStatus as $label) {
		$chip_min = max($chip_min, mb_strlen($label));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="hmibLegend" style="--hmib-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($hmib_hrDeviceStatus as $skey => $sval) {
		$class = hmib_device_status_class((int) $skey);

		print '<div class="hmibLegendItem ' . $class . '">' . html_escape($sval) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * Renders the Storage view: validates/stores this view's filter
 * request variables, renders the filter box, then queries and displays
 * a sortable/paginated table of detected storage (per hrStorage)
 * across devices matching the selected filters. Called from this
 * script's main request-dispatch switch when action=storage.
 *
 * @return void
 *
 * @global array $config          Cacti global configuration array;
 *                                used to build device edit links.
 * @global array $item_rows       Cacti's standard row-count option
 *                                list, used to populate the rows
 *                                dropdown.
 * @global array $hmib_hrSWTypes  Reserved/declared for parity with
 *                                other functions in this file; not
 *                                used directly here.
 * @global array $hmib_types      Reserved/declared for parity with
 *                                other functions in this file; not
 *                                used directly here.
 */
function hmib_storage(): void {
	global $config, $item_rows, $hmib_hrSWTypes, $hmib_types;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters() + [
		'type' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'hrsto.description',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	// Of the filesystem on the volume: 1 read-write, 2 read-only.
	$filters['access'] = [
		'filter'  => FILTER_VALIDATE_INT,
		'pageset' => true,
		'default' => '-1',
	];

	validate_store_request_vars($filters, 'sess_hmib_st');
	// ================= input validation =================

	?>
	<?php

	html_start_box(__('Storage Inventory', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='storage' method='get'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$types = db_fetch_assoc('SELECT DISTINCT hrsto.type as type, ht.id as id, ht.description as description
		FROM plugin_hmib_hrStorage AS hrsto
		LEFT JOIN plugin_hmib_types as ht ON (hrsto.type = ht.id)' . hmib_host_filter_sql('hrsto.host_id', ' WHERE ') . '
		ORDER BY description');

	hmib_filter_select('type', __('Type', 'hmib'), array_column((array) $types, 'description', 'id'));
	hmib_filter_select('access', __('Access', 'hmib'), ['1' => __('Read-write', 'hmib'), '2' => __('Read-only', 'hmib')]);
	?>
						<?php hmib_filter_select('rows', __('Volumes', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=storage';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&type='     + $('#type').val();
				strURL += '&access='   + $('#access').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=storage&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #type, #access, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#storage').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_where  = "WHERE (hrsto.description IS NOT NULL AND hrsto.description!='')" . hmib_host_filter_sql('hrsto.host_id');
	$sql_params = [];
	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_order  = hmib_summary_order_by('st', ['hrsto.description', 'host.description', 'type', 'fs_type', 'failures', 'percent', 'used', 'size', 'allocationUnits'], 'hrsto.description');

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	if (get_request_var('type') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrsto.type = ?';
		$sql_params[] = get_request_var('type');
	}

	$access = (int) get_request_var('access');

	if ($access > 0) {
		$sql_where   .= ' AND hrfs.access = ?';
		$sql_params[] = $access;
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			' (host.description LIKE ? OR hrsto.description LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	// The filesystem on each volume, one should the agent list two.
	$sql_from = "FROM plugin_hmib_hrStorage AS hrsto
		INNER JOIN host ON host.id=hrsto.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id
		LEFT JOIN plugin_hmib_hrFS AS hrfs
		ON hrfs.host_id = hrsto.host_id
		AND hrfs.`index` = (SELECT MIN(f.`index`) FROM plugin_hmib_hrFS AS f WHERE f.host_id = hrsto.host_id AND f.storageIndex = hrsto.`index`)
		LEFT JOIN plugin_hmib_types AS fst
		ON fst.id = hrfs.type";

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) $sql_from $sql_where", $sql_params);

	$rows = db_fetch_assoc_prepared("SELECT hrsto.*, hrsto.used/hrsto.size AS percent, host.hostname, host.description AS hd, host.disabled,
		hrfs.remoteMountPoint, hrfs.access, hrfs.ro_since, fst.description AS fs_type
		$sql_from
		$sql_where
		$sql_order
		$sql_limit", $sql_params);

	$display_text = [
		'host.description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'hrsto.description' => [
			'display' => __('Storage Description', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'left'
		],
		'type' => [
			'display' => __('Storage Type', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'fs_type' => [
			'display' => __('Filesystem', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'failures' => [
			'display' => __('Errors', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'percent' => [
			'display' => __('Percent Used', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'used' => [
			'display' => __('Used (MB)', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'size' => [
			'display' => __('Total (MB)', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'allocationUnits' => [
			'display' => __('Alloc (KB)', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=storage', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Volumes', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=storage');

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['hd'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['hd'], get_request_var('filter')), $id);
			}

			// The source of a mounted share, and a mark on a read-only filesystem.
			$volume = filter_value($row['description'], get_request_var('filter'));

			if ((string) $row['remoteMountPoint'] !== '') {
				$volume .= ' (' . html_escape($row['remoteMountPoint']) . ')';
			}

			if ((int) $row['access'] === 2) {
				$since   = $row['ro_since'] !== null ? " title='" . __esc('Read-only since %s', $row['ro_since'], 'hmib') . "'" : '';
				$volume .= " <span class='hmibStatus hmibStatusWarning'$since>" . __('Read-only', 'hmib') . '</span>';
			}

			form_selectable_cell($volume, $id);
			form_selectable_cell($hmib_types[$row['type']] ?? __('Unknown', 'hmib'), $id);
			form_selectable_cell(html_escape($row['fs_type'] ?? ''), $id);

			form_selectable_cell($row['failures'], $id, '', 'right');
			form_selectable_cell(round($row['percent'] * 100, 2) . '%', $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['used'] / 1024, 0), $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['size'] / 1024, 0), $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['allocationUnits']), $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print hmib_empty_list_row(__('No Storage Devices Found', 'hmib'), cacti_sizeof($display_text), ['hrStorage']);
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Renders the Details view: validates/stores this view's filter
 * request variables, renders the filter box, then queries and displays
 * a sortable/paginated table of Host MIB-monitored devices matching the
 * selected filters. Called from this script's main request-dispatch
 * switch when action=devices.
 *
 * @return void
 *
 * @global array $config    Cacti global configuration array; used to
 *                          build device edit links.
 * @global array $item_rows Cacti's standard row-count option list, used
 *                          to populate the rows dropdown.
 */
function hmib_devices(): void {
	global $config, $item_rows;

	// ================= input validation and session storage =================
	$filters = hmib_view_filters(false) + [
		'status' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'site' => [
			'filter'  => FILTER_VALIDATE_IS_NUMERIC_LIST,
			'pageset' => true,
			'default' => '-1',
		],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'description',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	validate_store_request_vars($filters, 'sess_hmib_devices');
	// ================= input validation =================

	$sites = hmib_summary_site_list(get_request_var('site'));

	html_start_box(__('Device Filter', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='devices' action='hmib.php?action=devices'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(false); ?>
						<?php
	$procs = db_fetch_assoc("SELECT DISTINCT name
		FROM plugin_hmib_hrSWRun
		WHERE name != ''" . hmib_host_filter_sql('host_id') . '
		ORDER BY name');

	hmib_filter_select('process', __('Process', 'hmib'), array_column((array) $procs, 'name', 'name'));
	?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$statuses = db_fetch_assoc('SELECT DISTINCT status
		FROM host
		INNER JOIN plugin_hmib_hrSystem
		ON host.id=plugin_hmib_hrSystem.host_id' . hmib_host_filter_sql('plugin_hmib_hrSystem.host_id', ' WHERE '));

	$names = [
		'0'  => __('Unknown', 'hmib'),
		'1'  => __('Down', 'hmib'),
		'2'  => __('Recovering', 'hmib'),
		'3'  => __('Up', 'hmib'),
		'-2' => __('Disabled', 'hmib')
	];

	hmib_filter_select('status', __('Status', 'hmib'), array_intersect_key($names, array_column((array) $statuses, 'status', 'status') + ['-2' => '-2']));
	?>
						<?php print hmib_devices_site_filter($sites); ?>
						<?php hmib_filter_select('rows', __('Devices', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL  = 'hmib.php?action=devices';
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&status='   + $('#status').val();
				strURL += '&site='     + $('#device_site').val();
				strURL += '&process='  + encodeURIComponent($('#process').val());
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=devices&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #type, #status, #device_site, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#devices').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_where  = ltrim(hmib_host_filter_sql('hrs.host_id', ' WHERE '));
	$sql_params = [];
	$sql_order  = hmib_summary_order_by('devices', ['description', 'host_status', 'uptime', 'users', 'cpuPercent', 'numCpus', 'processes', 'memSize', 'memUsed', 'swapSize', 'swapUsed'], 'description');

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('status') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_status = ?';
		$sql_params[] = get_request_var('status');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	$sql_where .= hmib_summary_site_sql($sites, 'hrs.host_id', $sql_params, $sql_where != '' ? ' AND ' : 'WHERE ');

	if (get_request_var('process') != '' && get_request_var('process') != '-1') {
		$sql_join = 'INNER JOIN plugin_hmib_hrSWRun AS hrswr ON host.id=hrswr.host_id';
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrswr.name = ?';
		$sql_params[] = get_request_var('process');
	} else {
		$sql_join = '';
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			'(host.description LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql = "SELECT hrs.*, host.hostname, host.description, host.disabled
		FROM plugin_hmib_hrSystem AS hrs
		INNER JOIN host ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id
		$sql_join
		$sql_where
		$sql_order
		$sql_limit";

	$rows = db_fetch_assoc_prepared($sql, $sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_hmib_hrSystem AS hrs
		INNER JOIN host ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id
		$sql_join
		$sql_where", $sql_params);

	$display_text = [
		'nosort' => [
			'display' => __('Actions', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'host_status' => [
			'display' => __('Status', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'center'
		],
		'nosort_collection' => [
			'display' => __('Collection', 'hmib'),
			'tip'     => __('Whether the Host MIB collectors got data from this Device on their last run. Open the Device Dashboard for the details.', 'hmib'),
			'align'   => 'center'
		],
		'uptime' => [
			'display' => __('Uptime(d:h:m)', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'users' => [
			'display' => __('Users', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'cpuPercent' => [
			// xgettext:no-php-format
			'display' => __('CPU %%', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'numCpus' => [
			'display' => __('CPUs', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'processes' => [
			'display' => __('Processes', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'memSize' => [
			'display' => __('Total Mem', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'memUsed' => [
			'display' => __('Used Mem', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'swapSize' => [
			'display' => __('Total Swap', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'swapUsed' => [
			'display' => __('Used Swap', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=devices', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Devices', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=devices');

	// set some defaults
	$url       = $config['url_path'] . 'plugins/hmib/hmib.php';
	$proc      = $config['url_path'] . 'plugins/hmib/images/cog.png';
	$host      = $config['url_path'] . 'plugins/hmib/images/server.png';
	$hardw     = $config['url_path'] . 'plugins/hmib/images/view_hardware.gif';
	$inven     = $config['url_path'] . 'plugins/hmib/images/view_inventory.gif';
	$storage   = $config['url_path'] . 'plugins/hmib/images/drive.png';
	$dashboard = $config['url_path'] . 'plugins/hmib/images/view_dashboard.gif';
	$graphs    = $config['url_path'] . 'plugins/hmib/images/view_graphs.gif';
	$nographs  = $config['url_path'] . 'plugins/hmib/images/view_graphs_disabled.gif';

	$htdq = db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='137aeab842986a76cf5bdef41b96c9a3'");

	$hcpudq = db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='0d1ab53fe37487a5d0b9e1d3ee8c1d0d'");

	$hugt    = db_fetch_cell("SELECT id
		FROM graph_templates
		WHERE hash='e8462bbe094e4e9e814d4e681671ea82'");

	$hpgt    = db_fetch_cell("SELECT id
		FROM graph_templates
		WHERE hash='62205afbd4066e5c4700338841e3901e'");

	$collection = hmib_get_collection_summaries(array_column((array) $rows, 'host_id'));

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			$days      = intval($row['uptime'] / (60 * 60 * 24 * 100));
			$remainder = $row['uptime'] % (60 * 60 * 24 * 100);
			$hours     = intval($remainder / (60 * 60 * 100));
			$remainder = $remainder % (60 * 60 * 100);
			$minutes   = intval($remainder / (60 * 100));

			$found = db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', [$row['host_id']]);

			form_alternate_row();

			// print "<a style='padding:1px;' href='" . html_escape("$url?action=dashboard&reset=1&device=" . $row["host_id"]) . "'><i src='$dashboard' title='View Dashboard'></i></a>";

			$aurl  = "<a class='pic'
				href='" . html_escape("$url?action=dashboard&reset=1&device=" . $row['host_id']) . "'>
				<i class='fas fa-tachometer-alt hmibDashboard' title='" . __('View Dashboard', 'hmib') . "'></i>
			</a>";

			$aurl .= "<a class='pic'
				href='" . html_escape("$url?action=storage&reset=1&device=" . $row['host_id']) . "'>
				<i class='fas fa-database' title='" . __('View Storage', 'hmib') . "'></i>
			</a>";

			$aurl .= "<a class='pic'
				href='" . html_escape("$url?action=hardware&reset=1&device=" . $row['host_id']) . "'>
				<i class='fas fa-microchip hmibHardware' title='" . __('View Hardware', 'hmib') . "'></i>
			</a>";

			$aurl .= "<a class='pic'
				href='" . html_escape("$url?action=running&reset=1&device=" . $row['host_id']) . "'>
				<i class='fas fa-cog hmibProcess' title='" . __('View Processes', 'hmib') . "'></i>
			</a>";

			$aurl .= "<a class='pic'
				href='" . html_escape("$url?action=software&reset=1&device=" . $row['host_id']) . "'>
				<i class='fas fa-archive' title='" . __('View Software Inventory', 'hmib') . "'></i>
			</a>";

			if ($found) {
				$aurl .= "<a class='pic'
					href='" . html_escape("$url?action=graphs&action=graphs&reset=1&host_id=" . $row['host_id'] . '&style=selective&graph_add=&graph_list=&graph_template_id=0&filter=') . "'>
					<i class='fas fa-chart-line hmibGraph' title='" . __('View Graphs', 'hmib') . "'></i>
				</a>";
			} else {
				$aurl .= "<i class='fas fa-chart-line' title='" . __('No Graphs Defined', 'hmib') . "'></i>";
			}

			form_selectable_cell($aurl, $id, '1%');

			$graph_cpu   = hmib_get_graph_url($hcpudq, 0, $row['host_id'], '', $row['numCpus'], false);
			$graph_cpup  = hmib_get_graph_url($hcpudq, 0, $row['host_id'], '', round($row['cpuPercent'],2) . ' %', false);
			$graph_users = hmib_get_graph_template_url($hugt, 0, $row['host_id'], ($row['host_status'] < 2 ? __('N/A', 'hmib') : $row['users']), false);
			$graph_aproc = hmib_get_graph_template_url($hpgt, 0, $row['host_id'], ($row['host_status'] < 2 ? __('N/A', 'hmib') : $row['processes']), false);

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(html_escape($row['description']), $id);
			}

			form_selectable_cell(get_colored_device_status(($row['disabled'] == 'on' ? true : false), $row['host_status']), $id, '', 'center');
			form_selectable_cell(hmib_collection_pill((int) $row['host_id'], $collection[(int) $row['host_id']] ?? 'pending'), $id, '', 'center');
			form_selectable_cell(hmib_format_uptime($days, $hours, $minutes), $id, '', 'right');
			form_selectable_cell($graph_users, $id, '', 'right');
			form_selectable_cell(($row['host_status'] < 2 ? 'N/A' : $graph_cpup), $id, '', 'right');
			form_selectable_cell(($row['host_status'] < 2 ? 'N/A' : $graph_cpu), $id, '', 'right');
			form_selectable_cell($graph_aproc, $id, '', 'right');
			form_selectable_cell(hmib_memory($row['memSize']), $id, '', 'right');
			form_selectable_cell(($row['host_status'] < 2 ? 'N/A' : round($row['memUsed'],0)) . '%', $id, '', 'right');
			form_selectable_cell(hmib_memory($row['swapSize']), $id, '', 'right');
			form_selectable_cell(($row['host_status'] < 2 ? 'N/A' : round($row['swapUsed'],0)) . ' %', $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print '<tr><td colspan="13"><em>' . __('No Devices Found', 'hmib') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * The row a Host MIB list prints when it has no rows. When the list is filtered
 * to one Device whose collector for it got no data, the reason follows, so an
 * agent that hides the table is not mistaken for a Device with nothing in it.
 *
 * @param string   $message    The list's own empty message.
 * @param int      $colspan    The number of columns of the list.
 * @param string[] $collectors The collectors that feed the list.
 *
 * @return string The row HTML.
 */
function hmib_empty_list_row(string $message, int $colspan, array $collectors): string {
	$device = (int) get_request_var('device');
	$reason = $device > 0 ? hmib_collection_empty_reason($device, $collectors) : '';

	return '<tr><td' . ($colspan > 1 ? ' colspan="' . $colspan . '"' : '') . '><em>' . html_escape($message) . '</em>'
		. ($reason !== '' ? '<br><span class="hmibCollectionReason"><i class="fas fa-info-circle" aria-hidden="true"></i> ' . html_escape($reason) . '</span>' : '')
		. '</td></tr>';
}

/**
 * The collection summary of a Device as a pill linking to its Dashboard, with
 * the collectors that have a problem in the tooltip.
 *
 * @param int    $host_id The Cacti host id.
 * @param string $summary See hmib_collection_summary().
 *
 * @return string The pill HTML.
 */
function hmib_collection_pill(int $host_id, string $summary): string {
	global $config;

	$display = hmib_collection_summary_display($summary);
	$title   = $display['label'];

	if ($summary === 'partial' || $summary === 'failing') {
		$problems   = [];
		$collectors = hmib_collectors();

		foreach (hmib_get_collector_status($host_id) as $collector => $row) {
			if ($row['status'] !== 'ok' && isset($collectors[$collector])) {
				$problems[] = $collectors[$collector]['label'];
			}
		}

		if (cacti_sizeof($problems)) {
			$title = __('No data from: %s', implode(', ', $problems), 'hmib');
		}
	} elseif ($summary === 'pending') {
		$title = __('Nothing has been collected from this Device yet.', 'hmib');
	}

	$url = $config['url_path'] . 'plugins/hmib/hmib.php?action=dashboard&reset=1&device=' . $host_id;

	return '<a class="hmibCollection" href="' . html_escape($url) . '" title="' . html_escape($title) . '">'
		. '<span class="ccPill ' . $display['class'] . '">' . html_escape($display['label']) . '</span></a>';
}

/**
 * Renders the Software Inventory view: validates/stores this view's
 * filter request variables, renders the filter box, then queries and
 * displays a sortable/paginated table of installed software (per
 * hrSWInstalled) across devices matching the selected filters. Called
 * from this script's main request-dispatch switch when
 * action=software.
 *
 * @return void
 *
 * @global array $config         Cacti global configuration array; used
 *                               to build device edit links.
 * @global array $item_rows      Cacti's standard row-count option list,
 *                               used to populate the rows dropdown.
 * @global array $hmib_hrSWTypes Reserved/declared for parity with other
 *                               functions in this file; not used
 *                               directly here.
 */
function hmib_software(): void {
	global $config, $item_rows, $hmib_hrSWTypes;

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
		'template' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'device' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'type' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'ostype' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1',
		],
		'filter' => [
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

	// The days within which a package was installed or upgraded.
	$filters['change_days'] = ['filter' => FILTER_VALIDATE_REGEXP, 'options' => ['options' => ['regexp' => '/^(-1|1|7|30)$/']], 'pageset' => true, 'default' => '-1'];

	validate_store_request_vars($filters, 'sess_hmib_sw');
	// ================= input validation =================

	?>
	<?php

	html_start_box(__('Software Inventory', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='software' method='get'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_type_device_template(); ?>
						<?php hmib_filter_buttons(); ?>
					</tr>
				</table>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<?php
	$types = db_fetch_assoc('SELECT DISTINCT type
		FROM plugin_hmib_hrSWInstalled' . hmib_host_filter_sql('host_id', ' WHERE ') . '
		ORDER BY type');

	hmib_filter_select('change_days', __('Changed', 'hmib'), [1 => __('Last 24 Hours', 'hmib'), 7 => __('Last %d Days', 7, 'hmib'), 30 => __('Last %d Days', 30, 'hmib')], __('Any Time', 'hmib'));
	hmib_filter_select('type', __('Type', 'hmib'), array_intersect_key($hmib_hrSWTypes, array_column((array) $types, 'type', 'type')));
	?>
						<?php hmib_filter_select('rows', __('Applications', 'hmib'), $item_rows, __('Default', 'hmib')); ?>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyFilter() {
				var strURL = 'hmib.php?action=software';
				strURL += '&template=' + $('#template').val();
				strURL += '&filter='   + $('#filter').val();
				strURL += '&rows='     + $('#rows').val();
				strURL += '&device='   + $('#device').val();
				strURL += '&ostype='   + $('#ostype').val();
				strURL += '&type='     + $('#type').val();
				strURL += '&change_days=' + $('#change_days').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				var strURL = 'hmib.php?action=software&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ostype, #device, #template, #process, #type, #change_days, #rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#software').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('rows') == '-1') {
		$num_rows = read_config_option('num_rows_table');
	} else {
		$num_rows = get_request_var('rows');
	}

	$sql_limit  = ' LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_where  = ltrim(hmib_host_filter_sql('hrswi.host_id', ' WHERE '));
	$sql_params = [];
	$sql_order  = hmib_summary_order_by('sw', ['name', 'description', 'type', 'date'], 'name');

	if (get_request_var('template') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.host_template_id = ?';
		$sql_params[] = get_request_var('template');
	}

	if (get_request_var('device') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' host.id = ?';
		$sql_params[] = get_request_var('device');
	}

	if (get_request_var('ostype') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrs.host_type = ?';
		$sql_params[] = get_request_var('ostype');
	} elseif (get_request_var('ostype') == 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrst.id IS NULL';
	}

	if (get_request_var('type') != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') . ' hrswi.type = ?';
		$sql_params[] = get_request_var('type');
	}

	// Installed or upgraded within the days chosen.
	$changed = (int) get_request_var('change_days');

	if ($changed > 0) {
		$sql_params[] = $changed;
		$sql_where   .= ($sql_where != '' ? ' AND' : 'WHERE') . " EXISTS (SELECT 1 FROM plugin_hmib_hrSWInstalled_events AS sev
			WHERE sev.host_id = hrswi.host_id AND sev.name = hrswi.name AND sev.event != 'removed' AND sev.time >= NOW() - INTERVAL ? DAY)";
	}

	if (get_request_var('filter') != '') {
		$sql_where .= ($sql_where != '' ? ' AND' : 'WHERE') .
			' (host.description LIKE ? OR hrswi.name LIKE ? OR hrswi.date LIKE ? OR host.hostname LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql = "SELECT hrswi.*, host.hostname, host.description, host.disabled
		FROM plugin_hmib_hrSWInstalled AS hrswi
		INNER JOIN host ON host.id=hrswi.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id=hrs.host_type
		$sql_where
		$sql_order
		$sql_limit";

	$rows = db_fetch_assoc_prepared($sql, $sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM plugin_hmib_hrSWInstalled AS hrswi
		INNER JOIN host ON host.id=hrswi.host_id
		INNER JOIN plugin_hmib_hrSystem AS hrs ON host.id=hrs.host_id
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrst.id=hrs.host_type
		$sql_where", $sql_params);

	$display_text = [
		'description' => [
			'display' => __('Hostname', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'name' => [
			'display' => __('Package', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'left'
		],
		'type' => [
			'display' => __('Type', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'date' => [
			'display' => __('Installed', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=software', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Applications', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), 1, 'hmib.php?action=software');

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			if (api_plugin_user_realm_auth('host.php')) {
				$host_url = $config['url_path'] . 'host.php?action=edit&id=' . $row['host_id'];

				form_selectable_cell(filter_value($row['description'], get_request_var('filter'), $host_url), $id, '', '', __esc('Edit Device', 'hmib'));
			} else {
				form_selectable_cell(filter_value($row['description'], get_request_var('filter')), $id);
			}

			form_selectable_cell(filter_value($row['name'], get_request_var('filter')), $id);
			form_selectable_cell((isset($hmib_hrSWTypes[$row['type']]) ? $hmib_hrSWTypes[$row['type']] : __('Unknown', 'hmib')), $id);
			form_selectable_cell(filter_value($row['date'] ?? '', get_request_var('filter')), $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print hmib_empty_list_row(__('No Software Packages Found', 'hmib'), 4, ['hrSWInstalled']);
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Renders the top tabbed navigation bar for this page's views
 * (summary_dashboard/summary/devices/storage/hardware/running/history/software/graphs,
 * plus the conditional per-device dashboard tab),
 * highlighting whichever tab corresponds to the current action. Called
 * from this script's main flow at the top of every rendered view.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       build each tab's URL.
 */
function hmib_tabs(): void {
	global $config;

	// present a tabbed interface
	$tabs = [
		'summary_dashboard' => __esc('Fleet Dashboard', 'hmib'),
		'summary'  => __esc('Summary', 'hmib'),
		'devices'  => __esc('Devices', 'hmib'),
		'storage'  => __esc('Storage', 'hmib'),
		'hardware' => __esc('Hardware', 'hmib'),
		'running'  => __esc('Processes', 'hmib'),
		'history'  => __esc('Use History', 'hmib'),
		'events'   => __esc('Process Events', 'hmib'),
		'software' => __esc('Inventory', 'hmib'),
		'graphs'   => __esc('Graphs', 'hmib')
	];

	// set the default tab
	$current_tab = get_request_var('action');

	// The Fleet Dashboard is the landing tab and is always present. The per-device
	// Dashboard tab only appears once opened from its glyph on the Devices tab.
	$show_device = ($current_tab == 'dashboard' || (int) read_user_setting('hmib_dashboard_host', 0) > 0);

	$ordered = [];

	foreach ($tabs as $tab_key => $tab_label) {
		$ordered[$tab_key] = $tab_label;

		if ($tab_key == 'devices' && $show_device) {
			$ordered['dashboard'] = __esc('Dashboard', 'hmib');
		}
	}

	$tabs = $ordered;

	// draw the tabs
	print "<div class='tabs'><nav><ul>";

	if (cacti_sizeof($tabs)) {
		foreach (array_keys($tabs) as $tab_short_name) {
			print "<li><a class='pic" . (($tab_short_name == $current_tab) ? " selected'" : "'") . " href='" . $config['url_path'] .
				'plugins/hmib/hmib.php?' .
				'action=' . $tab_short_name .
				"'> " . $tabs[$tab_short_name] . '</a></li>';
		}
	}
	print '</ul></nav></div>';
}

/**
 * Builds the ORDER BY clause for a Host MIB table from the sort stored in the
 * session. The column is accepted only when the table can sort on it, so a
 * stored or posted value never reaches the SQL text unchecked.
 *
 * @param string $table   The table's session prefix after sess_hmib_, such as host, proc or hist.
 * @param array  $allowed The columns the table can sort on.
 * @param string $default The column used when the stored one is missing or not allowed.
 *
 * @return string The ORDER BY clause.
 */
function hmib_summary_order_by(string $table, array $allowed, string $default): string {
	$column    = (string) ($_SESSION['sess_hmib_' . $table . '_sort_column'] ?? $default);
	$direction = (string) ($_SESSION['sess_hmib_' . $table . '_sort_direction'] ?? 'DESC');
	$parts     = [];

	// a shift-click sort is kept by core per page as column => direction; each part is checked
	if (function_exists('get_order_string_page') && is_array($_SESSION['sort_data'][get_order_string_page(false)] ?? null)) {
		foreach ($_SESSION['sort_data'][get_order_string_page(false)] as $sort_column => $sort_direction) {
			if (in_array($sort_column, $allowed, true)) {
				$parts[] = $sort_column . ' ' . (strtoupper((string) $sort_direction) === 'ASC' ? 'ASC' : 'DESC');
			}
		}
	}

	if (cacti_sizeof($parts)) {
		return 'ORDER BY ' . implode(', ', $parts);
	}

	if (!in_array($column, $allowed, true)) {
		$column = $default;
	}

	return 'ORDER BY ' . $column . ' ' . (strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC');
}

/**
 * Renders the Host MIB dashboard/summary view: an overview of monitored
 * device counts by status/OS type, top running processes, and other
 * aggregate statistics, driven by this view's filter request
 * variables. Called from this script's main request-dispatch switch
 * when action=summary.
 *
 * @return void
 *
 * @global array $device_actions Reserved/declared for parity with
 *                               other functions in this file; not used
 *                               directly here.
 * @global array $item_rows      Cacti's standard row-count/top-N option
 *                               list, used to populate display-count
 *                               dropdowns.
 * @global array $config         Cacti global configuration array; used
 *                               to build device/graph links.
 */
function hmib_summary(): void {
	global $device_actions, $item_rows, $config;

	// ================= input validation and session storage =================
	$clear_area = '';

	if (isset_request_var('clear')) {
		$clear_area = get_nfilter_request_var('area');
		unset_request_var('clear');
	}

	if ($clear_area == 'processes') {
		set_request_var('clear', true);
	} else {
		unset_request_var('clear');
	}

	$filters = [
		'ptop' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => read_config_option('hmib_top_processes')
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
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'maxCpu',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	$sort_column    = '';
	$sort_direction = '';

	// if we are operating on the hosts area, don't reset the sort data
	if (isset_request_var('area') && get_nfilter_request_var('area') != 'processes') {
		unset($filters['sort_column']);
		unset($filters['sort_direction']);

		$sort_column    = get_nfilter_request_var('sort_column');
		$sort_direction = get_nfilter_request_var('sort_direction');

		unset_request_var('sort_column');
		unset_request_var('sort_direction');
	}

	validate_store_request_vars($filters, 'sess_hmib_proc');
	// ================= input validation =================

	if (isset_request_var('area') && get_nfilter_request_var('area') != 'processes') {
		if ($sort_column != '') {
			set_request_var('sort_column', $sort_column);
			set_request_var('sort_direction', $sort_direction);
		}
	}

	if ($clear_area == 'hosts') {
		set_request_var('clear', true);
	} else {
		unset_request_var('clear');
	}

	if (!isset_request_var('area') || get_nfilter_request_var('area') !== 'hosts') {
		unset_request_var('sort_column');
		unset_request_var('sort_direction');
	}

	$filters = [
		'htop' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => read_config_option('hmib_top_types')
		],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'upHosts',
			'options' => ['options' => 'sanitize_search_string']
		],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
		]
	];

	// if we are operating on the processes area, don't reset the sort data
	if (isset_request_var('area') && get_nfilter_request_var('area') != 'hosts') {
		unset($filters['sort_column']);
		unset($filters['sort_direction']);
	}

	validate_store_request_vars($filters, 'sess_hmib_host');
	// ================= input validation =================

	// set some defaults
	$url     = $config['url_path'] . 'plugins/hmib/hmib.php';
	$proc    = $config['url_path'] . 'plugins/hmib/images/cog.png';
	$host    = $config['url_path'] . 'plugins/hmib/images/server.png';
	$hardw   = $config['url_path'] . 'plugins/hmib/images/view_hardware.gif';
	$inven   = $config['url_path'] . 'plugins/hmib/images/view_inventory.gif';
	$storage = $config['url_path'] . 'plugins/hmib/images/drive.png';

	$htdq = db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='137aeab842986a76cf5bdef41b96c9a3'");

	$hcpudq = db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='0d1ab53fe37487a5d0b9e1d3ee8c1d0d'");

	$hugt = db_fetch_cell("SELECT id
		FROM graph_templates
		WHERE hash='e8462bbe094e4e9e814d4e681671ea82'");

	$hpgt = db_fetch_cell("SELECT id
		FROM graph_templates
		WHERE hash='62205afbd4066e5c4700338841e3901e'");

	$htsd = db_fetch_cell("SELECT id
		FROM host_template
		WHERE hash='7c13344910097cc599f0d0485305361d'");

	if ($htdq == 0 || $hcpudq == 0 || $hugt == 0 || $hpgt == 0 || $htsd == 0) {
		$templates_missing = true;
	} else {
		$templates_missing = false;
	}

	html_start_box(__('Summary Filter', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form name='host_summary'>
				<table class='filterTable' role='presentation'>
					<tr>
						<td>
							<label for='htop'><?php print __('Types', 'hmib'); ?></label>
						</td>
						<td>
							<select id='htop'>
								<option value='-1'<?php if (get_request_var('htop') == '-1') {?> selected<?php }?>><?php print __('All Records', 'hmib'); ?></option>
								<option value='5'<?php if (get_request_var('htop') == '5') {?> selected<?php }?>><?php print __('%d Records', 5, 'hmib'); ?></option>
								<option value='10'<?php if (get_request_var('htop') == '10') {?> selected<?php }?>><?php print __('%d Record', 10, 'hmib'); ?>s</option>
								<option value='15'<?php if (get_request_var('htop') == '15') {?> selected<?php }?>><?php print __('%d Record', 15, 'hmib'); ?>s</option>
								<option value='20'<?php if (get_request_var('htop') == '20') {?> selected<?php }?>><?php print __('%d Record', 20, 'hmib'); ?>s</option>
							</select>
						</td>
						<?php hmib_filter_buttons(); ?>
						<td>
							<?php print $templates_missing ? '<strong>' . __('NOTE: Import the Host MIB Device Package to view Graphs.', 'hmib') . '</strong>' : ''; ?>
						</td>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyHostFilter() {
				var strURL = 'hmib.php?action=summary&area=hosts&header=false';
				strURL += '&htop=' + $('#htop').val();
				loadPageNoHeader(strURL);
			}

			function clearHostFilter() {
				var strURL = 'hmib.php?action=summary&area=hosts&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#htop').change(function() {
					applyHostFilter();
				});

				$('#refresh').click(function() {
					applyHostFilter();
				});

				$('#clear').click(function() {
					clearHostFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box(false);

	html_start_box(__('Device Type Summary Statistics', 'hmib'), '100%', false, 3, 'center', '');

	$sql_limit = '';

	if (get_request_var('htop') > 0) {
		$sql_limit = 'LIMIT ' . get_request_var('htop');
	} elseif (get_request_var('htop') == '-1') {
		$sql_limit = 'LIMIT 20';
	}

	$sql_order = hmib_summary_order_by('host', ['name', 'version/1', '(version/1)', 'upHosts', 'recHosts', 'downHosts', 'disabledHosts', 'users', 'cpus', 'avgCpuPercent', 'maxCpuPercent', 'avgMem', 'maxMem', 'avgSwap', 'maxSwap', 'avgProcesses', 'maxProcesses'], 'upHosts');

	$sql_host = hmib_host_filter_sql('hrs.host_id', ' WHERE ');

	$sql = "SELECT
		hrst.id AS id,
		hrst.name AS name,
		hrst.version AS version,
		hrs.host_type AS host_type,
		SUM(CASE WHEN host_status=3 THEN 1 ELSE 0 END) AS upHosts,
		SUM(CASE WHEN host_status=2 THEN 1 ELSE 0 END) AS recHosts,
		SUM(CASE WHEN host_status=1 THEN 1 ELSE 0 END) AS downHosts,
		SUM(CASE WHEN host_status=0 THEN 1 ELSE 0 END) AS disabledHosts,
		SUM(users) AS users,
		SUM(numCpus) AS cpus,
		AVG(memUsed) AS avgMem,
		MAX(memUsed) AS maxMem,
		AVG(swapUsed) AS avgSwap,
		MAX(swapUsed) AS maxSwap,
		AVG(cpuPercent) AS avgCpuPercent,
		MAX(cpuPercent) AS maxCpuPercent,
		AVG(processes) AS avgProcesses,
		MAX(processes) AS maxProcesses
		FROM plugin_hmib_hrSystem AS hrs
		LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
		ON hrs.host_type=hrst.id$sql_host
		GROUP BY hrs.host_type
		$sql_order
		$sql_limit";

	$rows = db_fetch_assoc($sql);

	$display_text = [
		'nosort' => [
			'display' => __('Actions', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'name' => [
			'display' => __('Type', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'(version/1)' => [
			'display' => __('Version', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'right'
		],
		'upHosts' => [
			'display' => __('Up', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'recHosts' => [
			'display' => __('Recovering', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'downHosts' => [
			'display' => __('Down', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'disabledHosts' => [
			'display' => __('Disabled', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'users' => [
			'display' => __('Logins', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'cpus' => [
			'display' => __('CPUS', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgCpuPercent' => [
			'display' => __('Avg CPU', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxCpuPercent' => [
			'display' => __('Max CPU', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgMem' => [
			'display' => __('Avg Mem', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxMem' => [
			'display' => __('Max Mem', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgSwap' => [
			'display' => __('Avg Swap', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxSwap' => [
			'display' => __('Max Swap', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgProcesses' => [
			'display' => __('Avg Proc', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxProcesses' => [
			'display' => __('Max Proc', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	html_header_sort($display_text, $_SESSION['sess_hmib_host_sort_column'] ?? 'upHosts', $_SESSION['sess_hmib_host_sort_direction'] ?? 'DESC', 1, 'hmib.php?action=summary&area=hosts');

	if (!$templates_missing) {
		$host_id = db_fetch_cell_prepared('SELECT id FROM host WHERE host_template_id = ?', [$htsd]);
	} else {
		$host_id = '-1';
	}

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			form_alternate_row();

			$graph_url   = hmib_get_graph_url($htdq, 0, $host_id, $row['id']);

			$graph_ncpu  = hmib_get_graph_url($hcpudq, $row['host_type'], 0, '', $row['cpus'], false);
			$graph_acpu  = hmib_get_graph_url($hcpudq, $row['host_type'], 0, '', (string) round($row['avgCpuPercent'], 2), false);
			$graph_mcpu  = hmib_get_graph_url($hcpudq, $row['host_type'], 0, '', (string) round($row['maxCpuPercent'], 2), false);

			$graph_users = hmib_get_graph_template_url($hugt, $row['host_type'], 0, number_format_i18n($row['users'], 0), false);
			$graph_aproc = hmib_get_graph_template_url($hpgt, $row['host_type'], 0, number_format_i18n($row['avgProcesses'], 0), false);
			$graph_mproc = hmib_get_graph_template_url($hpgt, $row['host_type'], 0, number_format_i18n($row['maxProcesses'], 0), false);

			$aurl  = "<a class='pic' href='" . html_escape("$url?action=summary_dashboard&reset=1&ostype=" . $row['host_type']) . "'><i class='fas fa-tachometer-alt hmibDashboard' title='" . __('View Fleet Dashboard', 'hmib') . "'></i></a>";

			$aurl .= "<a class='pic' href='" . html_escape("$url?reset=1&action=devices&ostype=" . $row['host_type']) . "'><i class='fas fa-server deviceUp' title='" . __('View Devices', 'hmib') . "'></i></a>";

			$aurl .= "<a class='pic' href='" . html_escape("$url?reset=1&action=storage&ostype=" . $row['host_type']) . "'><i class='fas fa-database' title='" . __('View Storage', 'hmib') . "'></i></a>";

			$aurl .= "<a class='pic' href='" . html_escape("$url?reset=1&action=hardware&ostype=" . $row['host_type']) . "'><i class='fas fa-microchip hmibHardware' title='" . __('View Hardware', 'hmib') . "'></i></a>";

			$aurl .= "<a class='pic' href='" . html_escape("$url?reset=1&action=running&ostype=" . $row['host_type']) . "'><i class='fas fa-cog hmibProcess' title='" . __('View Processes', 'hmib') . "'></i></a>";

			$aurl .= "<a class='pic' href='" . html_escape("$url?reset=1&action=software&ostype=" . $row['host_type']) . "'><i class='fas fa-archive' title='" . __('View Software Inventory', 'hmib') . "'></i></a>";

			$aurl .= $graph_url;

			form_selectable_cell($aurl, $id, '1%');

			$upHosts   = hmib_get_device_status_url($row['upHosts'], $row['host_type'], 3);
			$recHosts  = hmib_get_device_status_url($row['recHosts'], $row['host_type'], 2);
			$downHosts = hmib_get_device_status_url($row['downHosts'], $row['host_type'], 1);
			$disaHosts = hmib_get_device_status_url($row['disabledHosts'], $row['host_type'], 0);

			form_selectable_cell(($row['name'] != '' ? html_escape($row['name']) : __('Unknown', 'hmib')), $id);

			form_selectable_cell(html_escape($row['version']), $id, '', 'right');
			form_selectable_cell($upHosts, $id, '', 'right');
			form_selectable_cell($recHosts, $id, '', 'right');
			form_selectable_cell($downHosts, $id, '', 'right');
			form_selectable_cell($disaHosts, $id, '', 'right');
			form_selectable_cell($graph_users, $id, '', 'right');
			form_selectable_cell($graph_ncpu, $id, '', 'right');
			form_selectable_cell($graph_acpu . '%', $id, '', 'right');
			form_selectable_cell($graph_mcpu . '%', $id, '', 'right');
			form_selectable_cell(round($row['avgMem'],2) . '%', $id, '', 'right');
			form_selectable_cell(round($row['maxMem'],2) . '%', $id, '', 'right');
			form_selectable_cell(round($row['avgSwap'],2) . '%', $id, '', 'right');
			form_selectable_cell(round($row['maxSwap'],2) . '%', $id, '', 'right');
			form_selectable_cell($graph_aproc, $id, '', 'right');
			form_selectable_cell($graph_mproc, $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print '<tr><td colspan="8"><em>' . __('No Device Types', 'hmib') . '</em></td></tr>';
	}

	html_end_box();

	html_start_box(__('Process Summary Filter', 'hmib'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='proc_summary'>
				<table class='filterTable' role='presentation'>
					<tr>
						<?php hmib_filter_search(); ?>
						<td>
							<label for='ptop'><?php print __('Processes', 'hmib'); ?></label>
						</td>
						<td>
							<select id='ptop'>
								<?php
								$processes = [5, 10, 15, 20, 25, 30, 35, 40, 45, 50];

	foreach ($processes as $p) {
		print "<option value='$p'" . (get_request_var('ptop') == $p ? ' selected' : '') . '>' . __('%d Records', $p, 'hmib') . '</option>';
	}
	?>
							</select>
						</td>
						<td>
							<span>
								<button id='ps_refresh' type='button' class='ui-button ui-corner-all ui-widget ui-state-active'><?php print __('Go', 'hmib'); ?></button>
								<button id='ps_clear' type='button' class='ui-button ui-corner-all ui-widget'><?php print __('Clear', 'hmib'); ?></button>
							</span>
						</td>
						<td>
							&nbsp;&nbsp;<?php print $templates_missing ? '<strong>' . __('NOTE: Import the Host MIB Device Package to view Graphs.', 'hmib') . '</strong>' : ''; ?>
						</td>
					</tr>
				</table>
			</form>
			<script type='text/javascript' <?php print plugin_hmib_csp_nonce(); ?>>
			function applyProcFilter() {
				var strURL = 'hmib.php?action=summary&area=processes';
				strURL += '&filter='  + $('#filter').val();
				strURL += '&ptop='    + $('#ptop').val();
				strURL += '&header=false';
				loadPageNoHeader(strURL);
			}

			function clearProcFilter() {
				var strURL = 'hmib.php?action=summary&area=processes&clear=true&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#ptop').change(function() {
					applyProcFilter();
				});

				$('#ps_refresh').click(function() {
					applyProcFilter();
				});

				$('#ps_clear').click(function() {
					clearProcFilter();
				});

				$('#proc_summary').submit(function(event) {
					event.preventDefault();
					applyProcFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	html_end_box(false);

	if (get_request_var('ptop') > 0) {
		$num_rows = get_request_var('ptop');
	} else {
		$num_rows = 20;
	}

	$sql_where  = '';
	$sql_params = [];
	$sql_limit  = 'LIMIT ' . ($num_rows * (get_request_var('page') - 1)) . ',' . $num_rows;
	$sql_order  = hmib_summary_order_by('proc', ['name', 'paths', 'numHosts', 'numProcesses', 'avgCpu', 'maxCpu', 'avgMemory', 'maxMemory'], 'maxCpu');

	if (strlen(get_request_var('filter'))) {
		$sql_where = 'AND (
			hrswr.name LIKE ? OR hrswr.path LIKE ? OR hrswr.parameters LIKE ?)';

		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$sql_host = hmib_host_filter_sql('hrswr.host_id');

	$sql = "SELECT
		hrswr.name AS name,
		COUNT(DISTINCT hrswr.path) AS paths,
		COUNT(DISTINCT hrswr.host_id) AS numHosts,
		COUNT(hrswr.host_id) AS numProcesses,
		AVG(hrswr.perfCPU) AS avgCpu,
		MAX(hrswr.perfCPU) AS maxCpu,
		AVG(hrswr.perfMemory) AS avgMemory,
		MAX(hrswr.perfMemory) AS maxMemory
		FROM plugin_hmib_hrSWRun AS hrswr
		WHERE hrswr.name!='System Idle Process' AND hrswr.name!=''$sql_host
		$sql_where
		GROUP BY hrswr.name
		$sql_order
		$sql_limit";

	$rows = db_fetch_assoc_prepared($sql, $sql_params);

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(DISTINCT hrswr.name)
		FROM plugin_hmib_hrSWRun AS hrswr
		WHERE hrswr.name!='System Idle Process' AND hrswr.name!=''$sql_host
		$sql_where", $sql_params);

	$display_text = [
		'nosort' => [
			'display' => __('Actions', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'name' => [
			'display' => __('Process Name', 'hmib'),
			'sort'    => 'ASC',
			'align'   => 'left'
		],
		'paths' => [
			'display' => __('Num Paths', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'numHosts' => [
			'display' => __('Hosts', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'numProcesses' => [
			'display' => __('Processes', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgCpu' => [
			'display' => __('Avg CPU', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxCpu' => [
			'display' => __('Max CPU', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'avgMemory' => [
			'display' => __('Avg Memory', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		],
		'maxMemory' => [
			'display' => __('Max Memory', 'hmib'),
			'sort'    => 'DESC',
			'align'   => 'right'
		]
	];

	$nav = html_nav_bar('hmib.php?action=summary', MAX_DISPLAY_PAGES, get_request_var('page'), $num_rows, $total_rows, cacti_sizeof($display_text), __('Summary Stats', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('Process Summary Statistics', '100%', false, 3, 'center', '');

	html_header_sort($display_text, $_SESSION['sess_hmib_proc_sort_column'] ?? 'maxCpu', $_SESSION['sess_hmib_proc_sort_direction'] ?? 'DESC', 1, 'hmib.php?action=summary&area=processes');

	// set some defaults
	$url  = $config['url_path'] . 'plugins/hmib/hmib.php';
	$proc = $config['url_path'] . 'plugins/hmib/images/cog.png';
	$host = $config['url_path'] . 'plugins/hmib/images/server.png';

	// get the data query for the application use
	$adq = db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='6b0ef0fe7f1d85bbb6812801ca15a7c5'");

	if (cacti_sizeof($rows)) {
		$id = 0;

		foreach ($rows as $row) {
			$graph_url = hmib_get_graph_url($adq, 0, 0, $row['name']);

			form_alternate_row();

			$furl = "<a class='pic' href='" . html_escape("$url?reset=1&action=devices&process=" . rawurlencode($row['name'])) . "'>
				<i class='fas fa-server deviceUp' title='" . __('View Devices', 'hmib') . "'></i>
			</a>" .
			"<a class='pic' href='" . html_escape("$url?reset=1&action=running&process=" . rawurlencode($row['name'])) . "'>
				<i class='fas fa-cog hmibProcess' title='" . __('View Processes', 'hmib') . "'></i>
			</a>" . $graph_url;

			form_selectable_cell($furl, $id, '1%');
			form_selectable_cell(html_escape($row['name']), $id);

			form_selectable_cell(number_format_i18n($row['paths']), $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['numHosts']), $id, '', 'right');
			form_selectable_cell(number_format_i18n($row['numProcesses']), $id, '', 'right');

			form_selectable_cell(__('%s Hrs', number_format_i18n($row['avgCpu'] / 360000, 2), 'hmib'), $id, '', 'right');
			form_selectable_cell(__('%s Hrs', number_format_i18n($row['maxCpu'] / 360000, 2), 'hmib'), $id, '', 'right');
			form_selectable_cell(__('%s MB', number_format_i18n($row['avgMemory'] / 1000,2), 'hmib'), $id, '', 'right');
			form_selectable_cell(__('%s MB', number_format_i18n($row['maxMemory'] / 1000,2), 'hmib'), $id, '', 'right');

			$id++;

			form_end_row();
		}
	} else {
		print '<tr><td colspan="9"><em>' . __('No Processes', 'hmib') . '</em></td></tr>';
	}

	html_end_box();

	if (cacti_sizeof($rows)) {
		print $nav;
	}
}

/**
 * Builds a link to the Devices view filtered by OS type and device
 * status, displaying a count as its label (or the plain count if zero,
 * with no link). Called from hmib_summary() when rendering per-status
 * device counts.
 *
 * @param int $count     The device count to display as the link label.
 * @param int $host_type The OS type id to filter the Devices view by.
 * @param int $status    The device status to filter the Devices view
 *                       by.
 *
 * @return string|int An HTML anchor linking to the filtered Devices
 *                    view when $count is greater than zero, otherwise
 *                    the plain int $count.
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the link URL.
 */
function hmib_get_device_status_url(int $count, int $host_type, int $status): string|int {
	global $config;

	if ($count > 0) {
		return "<a class='pic linkEditMain' href='" . html_escape($config['url_path'] . "plugins/hmib/hmib.php?action=devices&reset=1&ostype=$host_type&status=$status") . "' title='" . __('View Devices', 'hmib') . "'>$count</a>";
	} else {
		return $count;
	}
}

/**
 * Builds a link (icon or titled text) to the selective Graphs view for
 * all graphs using a given graph template, optionally restricted to a
 * specific OS type and/or device. Called from summary/list views when
 * rendering a 'view graphs' action for a graph template.
 *
 * @param int    $graph_template The graph_templates id to find graphs
 *                               for.
 * @param int    $host_type      Optional OS type id to restrict the
 *                               search to devices of that type.
 * @param int    $host_id        Optional host id to restrict the search
 *                               to a single device.
 * @param string $title          The link text to use when $image is
 *                               false.
 * @param bool   $image          Whether to render an icon link (true) or
 *                               a titled text link (false).
 *
 * @return string An HTML anchor linking to the matching graphs, or
 *                $title unchanged if no matching graphs are found.
 *
 * @global array $config Cacti global configuration array; used to build
 *                       the link URL and image paths.
 */
function hmib_get_graph_template_url(int $graph_template, int $host_type = 0, int $host_id = 0, string $title = '', bool $image = true): string {
	global $config;

	$url     = $config['url_path'] . 'plugins/hmib/hmib.php';
	$nograph = $config['url_path'] . 'plugins/hmib/images/view_graphs_disabled.gif';
	$graph   = $config['url_path'] . 'plugins/hmib/images/view_graphs.gif';

	$sql_where    = 'WHERE gl.graph_template_id = ?';
	$sql_params[] = $graph_template;

	if (!empty($graph_template)) {
		if ($host_type > 0) {
			$sql_join     = 'INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = gl.host_id';
			$sql_where .= ' AND hrs.host_type = ?';
			$sql_params[] = $host_type;

			if ($host_id > 0) {
				$sql_where .= ' AND gl.host_id = ?';
				$sql_params[] = $host_id;
			}
		} elseif ($host_id > 0) {
			$sql_join     = '';
			$sql_where .= ' AND gl.host_id = ?';
			$sql_params[] = $host_id;
		} else {
			$sql_join     = '';
		}

		$graphs = db_fetch_assoc_prepared("SELECT gl.*
			FROM graph_local AS gl
			$sql_join
			$sql_where", $sql_params);

		$graph_add = '';

		if (cacti_sizeof($graphs)) {
			foreach ($graphs as $graph) {
				$graph_add .= (strlen($graph_add) ? ',' : '') . $graph['id'];
			}
		}

		if (cacti_sizeof($graphs)) {
			if ($image) {
				return "<a class='pic' href='" . html_escape($url . "?action=graphs&reset=1&style=selective&graph_add=$graph_add&graph_list=&graph_template_id=0&filter=") . "' title='" . __('View Graphs', 'hmib') . "'><i class='fas fa-chart-line hmibGraph'></i></a>";
			} else {
				return "<a class='pic linkEditMain' href='" . html_escape($url . "?action=graphs&reset=1&style=selective&graph_add=$graph_add&graph_list=&graph_template_id=0&filter=") . "' title='" . __('View Graphs', 'hmib') . "'>$title</a>";
			}
		}
	}

	return $title;
}

/**
 * Builds a link (icon or titled text) to the selective Graphs view for
 * graphs from a given data query, optionally restricted to a specific
 * SNMP index, device, and/or OS type. Called from summary/list views
 * when rendering a 'view graphs' action for a data-query-driven metric
 * (e.g. a specific storage or processor entry).
 *
 * @param int    $data_query The snmp_query id to find graphs for.
 * @param int    $host_type  Optional OS type id to restrict the search
 *                           to devices of that type.
 * @param int    $host_id    Optional host id to restrict the search to
 *                           a single device.
 * @param string $index      Optional SNMP index to restrict the search
 *                           to a specific data query row. A NULL value
 *                           (e.g. an unmatched LEFT JOIN row) is treated
 *                           as no index restriction.
 * @param string $title      The link text to use when $image is false.
 * @param bool   $image      Whether to render an icon link (true) or a
 *                           titled text link (false).
 *
 * @return string An HTML anchor linking to the matching graphs, or
 *                $title unchanged if no matching graphs are found.
 *
 * @global array $config Cacti global configuration array; used to build
 *                       the link URL and image paths.
 */
function hmib_get_graph_url(int $data_query, int $host_type, int $host_id, ?string $index, string $title = '', bool $image = true): string {
	global $config;

	// Device types with no matching plugin_hmib_hrSystemTypes row (LEFT JOIN) can
	// yield a NULL index; normalize to an empty string so the signature and the
	// '' comparisons below behave as "no index filter".
	$index = (string) $index;

	$url     = $config['url_path'] . 'plugins/hmib/hmib.php';
	$nograph = $config['url_path'] . 'plugins/hmib/images/view_graphs_disabled.gif';
	$graph   = $config['url_path'] . 'plugins/hmib/images/view_graphs.gif';

	if (!empty($data_query)) {
		$sql_join   = '';
		$sql_params = [];

		// joined rather than looked up first, so each link costs one query
		if ($host_type > 0) {
			$sql_join     = 'INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = gl.host_id AND hrs.host_type = ?';
			$sql_params[] = $host_type;
		}

		$sql_params[] = $data_query;

		if ($index != '') {
			$sql_index    = ' AND gl.snmp_index = ?';
			$sql_params[] = $index;
		} else {
			$sql_index = '';
		}

		if ($host_id != 0) {
			$sql_index   .= ' AND gl.host_id = ?';
			$sql_params[] = $host_id;
		}

		$sql    = "SELECT DISTINCT gl.id
			FROM graph_local AS gl
			$sql_join
			WHERE gl.snmp_query_id = ?" .
			$sql_index;

		$graphs = db_fetch_assoc_prepared($sql, $sql_params);

		$graph_add = '';

		if (cacti_sizeof($graphs)) {
			foreach ($graphs as $g) {
				$graph_add .= (strlen($graph_add) ? ',' : '') . $g['id'];
			}
		}

		if (cacti_sizeof($graphs)) {
			if ($image) {
				return "<a class='pic linkEditMain' href='" . html_escape($url . "?action=graphs&reset=1&style=selective&graph_add=$graph_add&graph_list=&graph_template_id=0&filter=") . "' title='" . __('View Graphs', 'hmib') . "'><i class='fas fa-chart-line hmibGraph' src='" . $graph . "'></i></a>";
			} else {
				return "<a class='pic linkEditMain' href='" . html_escape($url . "?action=graphs&reset=1&style=selective&graph_add=$graph_add&graph_list=&graph_template_id=0&filter=") . "' title='" . __('View Graphs', 'hmib') . "'>$title</a>";
			}
		}
	}

	return $title;
}

/**
 * The data query of the per Device process graphs.
 *
 * @return int Its id; 0 when it is not installed.
 */
function hmib_app_data_query(): int {
	return (int) db_fetch_cell("SELECT id
		FROM snmp_query
		WHERE hash='fbe8833aa1f246bdc868e0a6d524e209'");
}

/**
 * The links that clear an open alarm about rapid growth or use above a baseline, or
 * have the baseline learned again.
 *
 * @param array $alarm The alarm row.
 *
 * @return string HTML; empty for other alarms and for a user who may not manage watch lists.
 */
function hmib_watch_alarm_links(array $alarm): string {
	if (!in_array($alarm['kind'], HMIB_BASELINE_KINDS, true) || !api_user_realm_auth('hmib_watch.php')) {
		return '';
	}

	$rule = db_fetch_row_prepared('SELECT * FROM plugin_hmib_watch WHERE id = ?', [$alarm['subject']]);

	if (!cacti_sizeof($rule)) {
		return '';
	}

	$links = [6 => __esc('Clear', 'hmib')];

	if (in_array('memory_baseline', hmib_watch_memory_kinds($rule), true)) {
		$links[4] = __esc('Rebaseline', 'hmib');
	}

	$html = '';

	foreach ($links as $action => $label) {
		$html .= ' <a class="linkEditMain" href="' . html_escape('hmib_watch.php?action=baseline&from=alarms&drp_action=' . $action . '&rule_id=' . $rule['id'] . '&host_id=' . $alarm['host_id']) . '">' . $label . '</a>';
	}

	return $html;
}

/**
 * The link from an alarm of a watch rule to the graphs of its process.
 *
 * @param array $alarm The alarm row: kind, subject (the rule id) and host_id.
 *
 * @return string Empty for another alarm, or when there are no graphs.
 */
function hmib_watch_graph_link(array $alarm): string {
	if (!in_array($alarm['kind'], ['process_missing', 'process_restart'], true) && !isset(HMIB_WATCH_MEMORY_KINDS[$alarm['kind']])) {
		return '';
	}

	$rule = db_fetch_row_prepared('SELECT name, match_type FROM plugin_hmib_watch WHERE id = ?', [$alarm['subject']]);

	if (!cacti_sizeof($rule)) {
		return '';
	}

	// A wildcard rule links to all process graphs of the Device.
	return ' ' . hmib_get_graph_url(hmib_app_data_query(), 0, (int) $alarm['host_id'], $rule['match_type'] === 'exact' ? $rule['name'] : '');
}

/**
 * Renders the Graphs view: reuses Cacti's standard graph-view rendering
 * (graph list/selective/tree modes, thumbnails, filters) to display
 * graphs, typically invoked already scoped to a selective set of graph
 * ids via one of the hmib_get_graph_*_url() helpers. Called from this
 * script's main request-dispatch switch when action=graphs.
 *
 * @return void
 *
 * @global object $current_user           Reserved/declared for parity
 *                                        with Cacti's graph-view
 *                                        rendering; not used directly
 *                                        here.
 * @global array  $colors                 Reserved/declared for parity
 *                                        with Cacti's graph-view
 *                                        rendering; not used directly
 *                                        here.
 * @global array  $config                 Cacti global configuration
 *                                        array; used throughout graph
 *                                        rendering.
 * @global array  $host_template_hashes   Reserved/declared for parity
 *                                        with Cacti's graph-view
 *                                        rendering; not used directly
 *                                        here.
 * @global array  $graph_template_hashes  Reserved/declared for parity
 *                                        with Cacti's graph-view
 *                                        rendering; not used directly
 *                                        here.
 */
function hmib_view_graphs(): void {
	global $current_user, $colors, $config, $host_template_hashes, $graph_template_hashes;

	include('./lib/timespan_settings.php');
	include('./lib/html_graph.php');
	require_once(__DIR__ . '/includes/compat.php');

	html_graph_validate_preview_request_vars();

	// Only cache non-empty lists, so a Device added later is picked up
	if (empty($_SESSION['sess_hmib_gt'])) {
		$_SESSION['sess_hmib_gt'] = implode(',', array_rekey(db_fetch_assoc('SELECT DISTINCT gl.graph_template_id
			FROM graph_local AS gl
			WHERE gl.host_id IN(
				SELECT host_id
				FROM plugin_hmib_hrSystem
			)'), 'graph_template_id', 'graph_template_id'));
	}

	// An empty IN () is invalid SQL, so match nothing when there are no ids
	$gt = $_SESSION['sess_hmib_gt'] != '' ? $_SESSION['sess_hmib_gt'] : '0';

	if (empty($_SESSION['sess_hmib_hosts'])) {
		$_SESSION['sess_hmib_hosts'] = implode(',', array_rekey(db_fetch_assoc('SELECT h.id
			FROM host AS h
			WHERE h.id IN (
				SELECT host_id
				FROM plugin_hmib_hrSystem
			)' . hmib_host_filter_sql('h.id') . '
			UNION
			SELECT h.id
			FROM host AS h
			INNER JOIN host_template AS ht
			ON h.host_template_id=ht.id
			WHERE hash="7c13344910097cc599f0d0485305361d"' . hmib_host_filter_sql('h.id') . ' ORDER BY id DESC'), 'id', 'id'));
	}

	$hosts = $_SESSION['sess_hmib_hosts'] != '' ? $_SESSION['sess_hmib_hosts'] : '0';

	// include graph view filter selector
	html_start_box(__('Graph Preview Filters', 'hmib') . (isset_request_var('style') && strlen(get_request_var('style')) ? ' [ ' . __('Custom Graph List Applied - Filtering from List', 'hmib') . ' ]' : ''), '100%', false, 3, 'center', '');

	html_graph_preview_filter('hmib.php', 'graphs', "h.id IN ($hosts)", "gt.id IN ($gt)");

	html_end_box();

	// the user select a bunch of graphs of the 'list' view and wants them displayed here
	$sql_or = '';

	if (isset_request_var('style')) {
		if (get_request_var('style') == 'selective') {
			// process selected graphs
			if (!isempty_request_var('graph_list')) {
				foreach (explode(',',get_request_var('graph_list')) as $item) {
					$graph_list[$item] = 1;
				}
			} else {
				$graph_list = [];
			}

			if (!isempty_request_var('graph_add')) {
				foreach (explode(',',get_request_var('graph_add')) as $item) {
					$graph_list[$item] = 1;
				}
			}

			// remove items
			if (!isempty_request_var('graph_remove')) {
				foreach (explode(',',get_request_var('graph_remove')) as $item) {
					unset($graph_list[$item]);
				}
			}

			$graph_array = array_keys($graph_list);

			if (cacti_sizeof($graph_array)) {
				$sql_or = array_to_sql_or($graph_array, 'gl.id');
			}
		}
	}

	$total_graphs = 0;
	$sql_where    = '';

	// Filter sql_where
	if (get_request_var('rfilter') != '') {
		$sql_where = 'gtg.title_cache RLIKE ' . db_qstr(get_request_var('rfilter'));
	}

	if ($sql_or != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . $sql_or;
	}

	// Host Id sql_where
	if (get_request_var('host_id') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : '') . ' gl.host_id = ' . get_request_var('host_id');
	}

	// Graph Template Id sql_where
	if (get_request_var('graph_template_id') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND' : '') . ' gl.graph_template_id IN (' . get_request_var('graph_template_id') . ')';
	}

	$sql_limit  = (get_request_var('graphs') * (get_request_var('page') - 1)) . ',' . get_request_var('graphs');
	$sql_order  = 'gtg.title_cache';

	$graphs = get_allowed_graphs($sql_where, $sql_order, $sql_limit, $total_graphs);

	// do some fancy navigation url construction so we don't have to try and rebuild the url string
	if (preg_match('/page=[0-9]+/',basename($_SERVER['QUERY_STRING']))) {
		$nav_url = str_replace('&page=' . get_request_var('page'), '', get_browser_query_string());
	} else {
		$nav_url = get_browser_query_string() . '&host_id=' . get_request_var('host_id');
	}

	$nav_url = preg_replace('/((\?|&)host_id=[0-9]+|(\?|&)filter=[a-zA-Z0-9]*)/', '', $nav_url) ?? '';

	$nav = html_nav_bar($nav_url, MAX_DISPLAY_PAGES, get_request_var('page'), get_request_var('graphs'), $total_graphs, get_request_var('columns'), __('Graphs', 'hmib'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	if (get_request_var('thumbnails') == 'true') {
		html_graph_thumbnail_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
	} else {
		html_graph_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
	}

	html_end_box();

	if ($total_graphs > 0) {
		print $nav;
	}

	bottom_footer();
}

/**
 * Whether a host is currently Host MIB monitored (present in hrSystem) and
 * the current user may see it.
 *
 * @param int $host_id The Cacti host id to test.
 *
 * @return bool True when the host has a Host MIB system row the user may see.
 */
function hmib_dashboard_host_exists(int $host_id): bool {
	if ($host_id <= 0 || !hmib_host_allowed($host_id)) {
		return false;
	}

	return db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_hmib_hrSystem
		WHERE host_id = ?',
		[$host_id]) > 0;
}

/**
 * Resolve the device the Dashboard should display. A validated 'device' request
 * variable wins and is remembered as the user's last-viewed host; otherwise the
 * previously remembered host is used. Returns 0 when neither yields a Host
 * MIB-monitored device.
 *
 * @return int The resolved host id, or 0 when none is available.
 */
function hmib_dashboard_resolve_host(): int {
	$host_id = 0;

	if (isset_request_var('device')) {
		$candidate = get_nfilter_request_var('device');

		if (preg_match('/^[0-9]+$/', (string) $candidate)) {
			$candidate = (int) $candidate;

			if (hmib_dashboard_host_exists($candidate)) {
				$host_id = $candidate;

				if ((int) read_user_setting('hmib_dashboard_host', 0) !== $host_id) {
					set_user_setting('hmib_dashboard_host', $host_id);
				}
			}
		}
	}

	if ($host_id === 0) {
		$stored = (int) read_user_setting('hmib_dashboard_host', 0);

		if (hmib_dashboard_host_exists($stored)) {
			$host_id = $stored;
		}
	}

	return $host_id;
}

/**
 * Memoized Host MIB system row (joined to the core host) for a device, used by
 * the gauge and key/value Dashboard cards.
 *
 * @param int $host_id The device to load.
 *
 * @return array The hrSystem row joined with host columns, or [] when unknown.
 */
function hmib_dashboard_system(int $host_id): array {
	static $cache = [];

	if (!array_key_exists($host_id, $cache)) {
		$row = db_fetch_row_prepared('SELECT hrs.*, host.hostname, host.description AS host_description, host.disabled,
			hrst.name AS os_name, hrst.version AS os_version
			FROM plugin_hmib_hrSystem AS hrs
			INNER JOIN host ON host.id = hrs.host_id
			LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrs.host_type = hrst.id
			WHERE hrs.host_id = ?',
			[$host_id]);

		$cache[$host_id] = is_array($row) ? $row : [];
	}

	return $cache[$host_id];
}

/**
 * The Dashboard card registry: each card's title, column span (out of 8) and
 * whether it clips to a fixed height with a "show more" control.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function hmib_dashboard_card_meta(): array {
	return [
		'system'     => ['title' => __('System Information', 'hmib'),  'span' => 4, 'expandable' => false],
		'collection' => ['title' => __('Collection Health', 'hmib'),   'span' => 4, 'expandable' => false],
		'cpu'        => ['title' => __('CPU Utilization', 'hmib'),     'span' => 2, 'expandable' => false],
		'memory'     => ['title' => __('Memory Utilization', 'hmib'),  'span' => 2, 'expandable' => false],
		'swap'       => ['title' => __('Swap Utilization', 'hmib'),    'span' => 2, 'expandable' => false],
		'logins'     => ['title' => __('Users and Logins', 'hmib'),    'span' => 2, 'expandable' => false],
		'processors' => ['title' => __('Per-Processor Load', 'hmib'),  'span' => 2, 'expandable' => true],
		'storage'    => ['title' => __('Storage Volumes', 'hmib'),     'span' => 4, 'expandable' => true],
		'processes'  => ['title' => __('Top Processes', 'hmib'),       'span' => 4, 'expandable' => true],
		'use_history' => ['title' => __('Process Use History', 'hmib'), 'span' => 4, 'expandable' => true],
		'alarms'         => ['title' => __('Open Alarms', 'hmib'), 'span' => 4, 'expandable' => true],
		'process_events' => ['title' => __('Process Events', 'hmib'), 'span' => 4, 'expandable' => true],
		'restarts'       => ['title' => __('Recently Restarted Processes', 'hmib'), 'span' => 4, 'expandable' => true],
		'hardware'   => ['title' => __('Hardware Devices', 'hmib'),    'span' => 2, 'expandable' => true],
		'software'   => ['title' => __('Installed Software', 'hmib'),  'span' => 2, 'expandable' => true],
		'software_changes' => ['title' => __('Software Changes', 'hmib'), 'span' => 4, 'expandable' => true],
	];
}

/**
 * The Dashboard card keys available for a device, in default order. Every
 * registered card is offered; cards with no data render a friendly empty state.
 *
 * @param int $host_id The device the cards describe (reserved for future
 *                     per-device availability rules).
 *
 * @return string[]
 */
function hmib_dashboard_available_cards(int $host_id): array {
	return array_keys(hmib_dashboard_card_meta());
}

/**
 * The severity accent for a card header, or '' for a neutral header. Only the
 * utilization gauge cards carry a severity, derived from their live value; a
 * device that is not up renders neutral.
 *
 * @param string $key     The card identifier.
 * @param int    $host_id The device the card describes.
 *
 * @return string One of 'up', 'recovering', 'down' or '' (neutral).
 */
function hmib_dashboard_card_state(string $key, int $host_id): string {
	if ($key === 'alarms') {
		$alarms = hmib_open_alarms(' AND al.host_id = ?', [$host_id], 1);

		return hmib_alarm_state($alarms['rows'][0]['severity'] ?? '');
	}

	if ($key === 'process_events') {
		return db_fetch_cell_prepared("SELECT COUNT(*)
			FROM plugin_hmib_hrSWRun_events
			WHERE host_id = ?
			AND event IN ('stop', 'restart')
			AND time >= NOW() - INTERVAL 1 DAY",
			[$host_id]) > 0 ? 'recovering' : '';
	}

	if ($key === 'collection') {
		switch (hmib_collection_summary(hmib_get_collector_status($host_id))) {
			case 'failing':
				return 'down';
			case 'partial':
				return 'recovering';
		}

		return '';
	}

	$system = hmib_dashboard_system($host_id);

	if (!cacti_sizeof($system) || (int) $system['host_status'] < 2) {
		return '';
	}

	switch ($key) {
		case 'cpu':
			return hmib_dashboard_severity((float) $system['cpuPercent'], 'cpu');
		case 'memory':
			return hmib_dashboard_severity((float) $system['memUsed'], 'memory');
		case 'swap':
			return (float) $system['swapSize'] > 0 ? hmib_dashboard_severity((float) $system['swapUsed'], 'memory') : '';
	}

	return '';
}

/**
 * Render a semicircular SVG gauge. The value arc is coloured by severity and
 * the centre shows a short value label with an optional sub-label.
 *
 * @param float  $percent      The fill percentage (0-100).
 * @param string $center_label The large centre label (already human readable).
 * @param string $sub_label    Optional smaller label beneath the centre value.
 * @param string $metric       Whose levels colour it: 'cpu', 'memory' or 'storage'.
 *
 * @return string The gauge HTML.
 */
function hmib_dashboard_gauge(float $percent, string $center_label, string $sub_label = '', string $metric = 'storage'): string {
	$percent = max(0.0, min(100.0, $percent));
	$severity = hmib_dashboard_severity($percent, $metric);
	$color    = $severity === 'down' ? '#cc0000' : ($severity === 'recovering' ? '#d9830f' : '#3c9a5f');
	$dash     = number_format($percent, 2, '.', '');

	return '<div class="ccGauge">'
		. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape($center_label) . '">'
		. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />'
		. '<path class="ccGaugeValue" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke="' . $color . '" stroke-dasharray="' . $dash . ' 100" />'
		. '</svg>'
		. '<div class="ccGaugeText">'
		. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div></div>';
}

/**
 * Render a horizontal usage bar coloured by severity.
 *
 * @param float  $percent The fill percentage (0-100).
 * @param string $metric  Whose levels colour it: 'cpu', 'memory' or 'storage'.
 *
 * @return string The bar HTML.
 */
function hmib_dashboard_bar(float $percent, string $metric = 'storage'): string {
	$percent  = max(0.0, min(100.0, $percent));
	$severity = hmib_dashboard_severity($percent, $metric);

	return '<div class="ccBar"><div class="ccBarFill ccBarFill--' . hmib_dashboard_severity_class($severity) . '" style="width:' . number_format($percent, 1, '.', '') . '%"></div></div>';
}

/**
 * Render the inner body HTML of a single Dashboard card for a device.
 *
 * @param string $key     The card identifier.
 * @param int    $host_id The device to render for.
 *
 * @return string The card body HTML (empty for an unknown key).
 */
function hmib_dashboard_card_body(string $key, int $host_id): string {
	global $hmib_hrDeviceStatus;

	$system = hmib_dashboard_system($host_id);
	$up     = cacti_sizeof($system) && (int) $system['host_status'] >= 2;

	$kv = function(string $label, string $value): void {
		print '<tr><th>' . html_escape($label) . '</th><td>' . html_escape($value) . '</td></tr>';
	};

	ob_start();

	switch ($key) {
		case 'collection':
			hmib_dashboard_collection_body($host_id);

			break;
		case 'alarms':
			$alarms = hmib_open_alarms(' AND al.host_id = ?', [$host_id], 10)['rows'];

			if (!cacti_sizeof($alarms)) {
				print '<p class="ccEmpty">' . __esc('No open alarms', 'hmib') . '</p>';

				break;
			}

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Kind', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Subject', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Severity', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Since', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			foreach ($alarms as $alarm) {
				print '<tr>'
					. '<td>' . html_escape(hmib_alarm_kind_label($alarm['kind'])) . '</td>'
					. '<td>' . hmib_alarm_subject_html($alarm) . '</td>'
					. '<td>' . hmib_alarm_severity_pill($alarm['severity']) . '</td>'
					. '<td>' . html_escape((string) $alarm['first_raised']) . '</td>'
					. '</tr>';
			}

			print '</tbody></table>';

			break;
		case 'process_events':
			$counts = db_fetch_row_prepared("SELECT
				SUM(event = 'restart') AS restarts,
				SUM(event = 'stop') AS stops
				FROM plugin_hmib_hrSWRun_events
				WHERE host_id = ?
				AND time >= NOW() - INTERVAL 7 DAY",
				[$host_id]);

			$events = db_fetch_assoc_prepared('SELECT name, event, up_seconds, time
				FROM plugin_hmib_hrSWRun_events
				WHERE host_id = ?
				ORDER BY time DESC, id DESC
				LIMIT 20',
				[$host_id]);

			print '<div class="hmibEventStats">'
				. '<div class="ccStat"><span class="ccStatValue">' . number_format_i18n((int) ($counts['restarts'] ?? 0), 0) . '</span><span class="ccStatLabel">' . __esc('Restarts (7 days)', 'hmib') . '</span></div>'
				. '<div class="ccStat"><span class="ccStatValue">' . number_format_i18n((int) ($counts['stops'] ?? 0), 0) . '</span><span class="ccStatLabel">' . __esc('Stops (7 days)', 'hmib') . '</span></div>'
				. '</div>';

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Time', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Event', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Was Up For', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($events)) {
				foreach ($events as $event) {
					$up = $event['up_seconds'] !== null ? (int) $event['up_seconds'] : null;

					print '<tr>'
						. '<td>' . html_escape((string) $event['time']) . '</td>'
						. '<td>' . html_escape($event['name'] !== '' ? $event['name'] : __('(Device reboot)', 'hmib')) . '</td>'
						. '<td>' . hmib_process_event_pill((string) $event['event']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . ($up ?? -1) . '">' . html_escape(hmib_process_event_duration($up)) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="4" class="ccEmpty">' . __esc('No long-running process has started, stopped or restarted.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'restarts':
			// Grouped by the bytes: the collation would merge names that differ only in case.
			$restarts = db_fetch_assoc_prepared("SELECT MIN(name) AS name, COUNT(*) AS restarts, MAX(time) AS last_restart
				FROM plugin_hmib_hrSWRun_events
				WHERE host_id = ?
				AND event = 'restart'
				AND time >= NOW() - INTERVAL 1 DAY
				GROUP BY BINARY name
				ORDER BY last_restart DESC, name",
				[$host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Restarts', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Last Restart', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($restarts)) {
				foreach ($restarts as $process) {
					print '<tr>'
						. '<td>' . html_escape((string) $process['name']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . (int) $process['restarts'] . '">' . number_format_i18n((int) $process['restarts'], 0) . '</td>'
						. '<td>' . html_escape((string) $process['last_restart']) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="3" class="ccEmpty">' . __esc('No process restarted in the last 24 hours.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'system':
			if (!cacti_sizeof($system)) {
				print '<p class="ccEmpty">' . __esc('No system information has been collected for this device yet.', 'hmib') . '</p>';

				break;
			}

			$os = trim((string) $system['os_name'] . ' ' . (string) $system['os_version']);

			print '<table class="hmibDashTable hmibDashKv"><tbody>';
			$kv(__('Hostname', 'hmib'), (string) $system['host_description']);
			$kv(__('Management Address', 'hmib'), (string) $system['hostname']);
			print '<tr><th>' . __esc('Status', 'hmib') . '</th><td>' . get_colored_device_status($system['disabled'] == 'on', (int) $system['host_status']) . '</td></tr>';
			$kv(__('Operating System', 'hmib'), $os !== '' ? $os : __('Unknown', 'hmib'));
			$kv(__('System Name', 'hmib'), (string) $system['sysName']);
			$kv(__('Description', 'hmib'), (string) $system['sysDescr']);
			$kv(__('Contact', 'hmib'), (string) $system['sysContact']);
			$kv(__('Location', 'hmib'), (string) $system['sysLocation']);
			// hrSystemUptime (uptime) is often unreported by agents that still serve sysUpTime.
			$kv(__('Uptime', 'hmib'), hmib_dashboard_format_uptime((int) $system['uptime'] > 0 ? (int) $system['uptime'] : (int) $system['sysUptime']));
			$kv(__('System Time', 'hmib'), $system['date'] ?? __('Unknown', 'hmib'));

			if ($system['initLoadParams'] !== '') {
				$kv(__('Boot Parameters', 'hmib'), (string) $system['initLoadParams']);
			}

			print '</tbody></table>';

			break;
		case 'cpu':
			if (!cacti_sizeof($system)) {
				print '<p class="ccEmpty">' . __esc('No processor data available.', 'hmib') . '</p>';

				break;
			}

			$cpu = (float) $system['cpuPercent'];
			$sub = __('%d CPU(s)', (int) $system['numCpus'], 'hmib');

			print hmib_dashboard_gauge($up ? $cpu : 0.0, $up ? round($cpu) . '%' : __('N/A', 'hmib'), $sub, 'cpu');

			break;
		case 'memory':
			if (!cacti_sizeof($system)) {
				print '<p class="ccEmpty">' . __esc('No memory data available.', 'hmib') . '</p>';

				break;
			}

			$mem = (float) $system['memUsed'];
			$sub = __('%s total', hmib_memory((float) $system['memSize']), 'hmib');

			print hmib_dashboard_gauge($up ? $mem : 0.0, $up ? number_format_i18n($mem, 1) . '%' : __('N/A', 'hmib'), $sub, 'memory');

			break;
		case 'swap':
			if (!cacti_sizeof($system) || (float) $system['swapSize'] <= 0) {
				print '<p class="ccEmpty">' . __esc('No swap configured on this device.', 'hmib') . '</p>';

				break;
			}

			$swap = (float) $system['swapUsed'];
			$sub  = __('%s total', hmib_memory((float) $system['swapSize']), 'hmib');

			print hmib_dashboard_gauge($up ? $swap : 0.0, $up ? number_format_i18n($swap, 1) . '%' : __('N/A', 'hmib'), $sub, 'memory');

			break;
		case 'logins':
			if (!cacti_sizeof($system)) {
				print '<p class="ccEmpty">' . __esc('No session data available.', 'hmib') . '</p>';

				break;
			}

			print '<div class="ccStat"><span class="ccStatValue">' . ($up ? number_format_i18n((int) $system['users'], 0) : __('N/A', 'hmib')) . '</span><span class="ccStatLabel">' . __esc('Logged-in Users', 'hmib') . '</span></div>';
			print '<table class="hmibDashTable hmibDashKv"><tbody>';
			$kv(__('Running Processes', 'hmib'), $up ? number_format_i18n((int) $system['processes'], 0) : __('N/A', 'hmib'));
			$max = (int) $system['maxProcesses'];

			// How full the process table is: a Device that cannot start a process is slow, or worse.
			if ($up && $max > 0) {
				$kv(__('Process Table', 'hmib'), __('%s of %s (%s%%)', number_format_i18n((int) $system['processes'], 0), number_format_i18n($max, 0), number_format_i18n(100 * (int) $system['processes'] / $max, 1), 'hmib'));
			} else {
				$kv(__('Maximum Processes', 'hmib'), $max > 0 ? number_format_i18n($max, 0) : __('Unlimited', 'hmib'));
			}
			print '</tbody></table>';

			break;
		case 'processors':
			$processors = db_fetch_assoc_prepared('SELECT `index`, `load`
				FROM plugin_hmib_hrProcessor
				WHERE host_id = ?
				ORDER BY `index`',
				[$host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable" data-sort="num">' . __esc('CPU', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Load', 'hmib') . '</th>'
				. '<th>' . __esc('Utilization', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($processors)) {
				foreach ($processors as $index => $cpu) {
					$load = (float) $cpu['load'];
					print '<tr>'
						. '<td data-sort-value="' . (int) $cpu['index'] . '">' . __('CPU %d', $index + 1, 'hmib') . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $load . '">' . number_format_i18n($load, 0) . '%</td>'
						. '<td>' . hmib_dashboard_bar($load, 'cpu') . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="3" class="ccEmpty">' . __esc('No per-processor load reported.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'storage':
			$volumes = db_fetch_assoc_prepared("SELECT description, type, allocationUnits, size, used, failures,
				IF(size > 0, (used / size) * 100, 0) AS percent
				FROM plugin_hmib_hrStorage
				WHERE host_id = ? AND description != ''
				ORDER BY description",
				[$host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Volume', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Used', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Total', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Used %', 'hmib') . '</th>'
				. '<th>' . __esc('Utilization', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($volumes)) {
				foreach ($volumes as $volume) {
					$percent = (float) $volume['percent'];
					// hrStorageSize/hrStorageUsed are counts of allocation units; the real
					// byte size is the count multiplied by hrStorageAllocationUnits.
					$unit        = (float) $volume['allocationUnits'];
					$used_bytes  = (float) $volume['used'] * $unit;
					$total_bytes = (float) $volume['size'] * $unit;

					print '<tr>'
						. '<td>' . html_escape($volume['description']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $used_bytes . '">' . hmib_memory($used_bytes) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $total_bytes . '">' . hmib_memory($total_bytes) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $percent . '">' . number_format_i18n($percent, 1) . '%</td>'
						. '<td>' . hmib_dashboard_bar($percent) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="5" class="ccEmpty">' . __esc('No storage volumes detected.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'processes':
			// Busiest now first, as the Running Processes view; kernel threads left out.
			$processes = db_fetch_assoc_prepared("SELECT hrswr.name, hrswr.perfMemory, hrswr.status,
				" . hmib_running_cpu_sql() . " AS cpu_pct
				FROM plugin_hmib_hrSWRun AS hrswr
				LEFT JOIN plugin_hmib_hrSystem AS hrs
				ON hrs.host_id = hrswr.host_id
				LEFT JOIN plugin_hmib_hrSystemTypes AS hrst
				ON hrst.id = hrs.host_type
				WHERE hrswr.host_id = ? AND hrswr.name != '' AND hrswr.name != 'System Idle Process'
				AND hrswr.type NOT IN (2, 3)
				ORDER BY cpu_pct DESC, hrswr.perfMemory DESC
				LIMIT 30",
				[hmib_running_cpu_param(), $host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('CPU %', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Memory', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($processes)) {
				foreach ($processes as $process) {
					$cpu_pct = $process['cpu_pct'] === null ? null : (float) $process['cpu_pct'];
					// hrSWRunPerfMem is reported in KBytes.
					$mem_bytes = (float) $process['perfMemory'] * 1024;

					print '<tr>'
						. '<td>' . html_escape($process['name']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . ($cpu_pct ?? -1) . '">' . ($cpu_pct === null ? '—' : number_format_i18n($cpu_pct, 1)) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $mem_bytes . '">' . hmib_memory($mem_bytes) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="3" class="ccEmpty">' . __esc('No running processes recorded.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'software_changes':
			print hmib_software_changes_table((array) db_fetch_assoc_prepared('SELECT name, previous, event, time
				FROM plugin_hmib_hrSWInstalled_events
				WHERE host_id = ?
				ORDER BY time DESC, id DESC
				LIMIT 20', [$host_id]), false);

			break;
		case 'hardware':
			$devices = db_fetch_assoc_prepared('SELECT description, status, errors
				FROM plugin_hmib_hrDevices
				WHERE host_id = ?
				ORDER BY description',
				[$host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Device', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Status', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Errors', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($devices)) {
				foreach ($devices as $device) {
					$status = (int) $device['status'];
					$label  = isset($hmib_hrDeviceStatus[$status]) ? $hmib_hrDeviceStatus[$status] : __('Unknown', 'hmib');

					print '<tr>'
						. '<td>' . html_escape($device['description']) . '</td>'
						. '<td><span class="ccPill ' . hmib_device_status_class($status) . '">' . html_escape($label) . '</span></td>'
						. '<td class="hmibDashNum" data-sort-value="' . (int) $device['errors'] . '">' . number_format_i18n((int) $device['errors'], 0) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="3" class="ccEmpty">' . __esc('No hardware devices detected.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'software':
			$software = db_fetch_assoc_prepared("SELECT name, type, date
				FROM plugin_hmib_hrSWInstalled
				WHERE host_id = ? AND name != ''
				ORDER BY name",
				[$host_id]);

			$count = cacti_sizeof($software);

			print '<div class="ccStat"><span class="ccStatValue">' . number_format_i18n($count, 0) . '</span><span class="ccStatLabel">' . __esc('Installed Packages', 'hmib') . '</span></div>';
			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Name', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Installed', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if ($count) {
				foreach ($software as $package) {
					print '<tr>'
						. '<td>' . html_escape($package['name']) . '</td>'
						. '<td>' . html_escape((string) $package['date']) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="2" class="ccEmpty">' . __esc('No installed software inventory collected.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
		case 'use_history':
			$history = db_fetch_assoc_prepared("SELECT name, total_time, last_seen
				FROM plugin_hmib_hrSWRun_last_seen
				WHERE host_id = ? AND name != '' AND name != 'System Idle Process'
				ORDER BY total_time DESC",
				[$host_id]);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Last Seen', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Use Time (d:h:m)', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			if (cacti_sizeof($history)) {
				foreach ($history as $event) {
					print '<tr>'
						. '<td>' . html_escape($event['name']) . '</td>'
						. '<td>' . html_escape((string) $event['last_seen']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . (int) $event['total_time'] . '">' . hmib_get_runtime((int) $event['total_time']) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="3" class="ccEmpty">' . __esc('No process use history recorded.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';

			break;
	}

	return (string) ob_get_clean();
}

/**
 * A notice above the Dashboard cards when collection from the device has a
 * problem, so empty cards are not taken for a device with nothing to report.
 * Shown whatever the card layout, as the Collection Health card can be removed.
 *
 * @param int $host_id The device the Dashboard shows.
 *
 * @return string The notice HTML, or '' when collection is fine or pending.
 */
function hmib_dashboard_collection_banner(int $host_id): string {
	$statuses = hmib_get_collector_status($host_id);
	$summary  = hmib_collection_summary($statuses);

	if ($summary !== 'partial' && $summary !== 'failing') {
		return '';
	}

	if ($summary === 'failing') {
		$text = hmib_collector_status_explanation('hrSystem', $statuses['hrSystem']);
	} else {
		$problems = [];

		foreach (hmib_collectors() as $collector => $info) {
			if (isset($statuses[$collector]) && $statuses[$collector]['status'] !== 'ok') {
				$problems[] = $info['label'];
			}
		}

		$text = __('No data was collected for: %s. Those cards show what was last collected, or nothing. See the Collection Health card for why.', implode(', ', $problems), 'hmib');
	}

	return '<div class="hmibCollectionBanner hmibCollectionBanner--' . ($summary === 'failing' ? 'down' : 'warn') . '" role="status">'
		. '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> '
		. html_escape($text)
		. '</div>';
}

/**
 * Print the body of the Collection Health card: one row per collector with its
 * last outcome, row count and last success, and the explanation under every
 * collector that got no data.
 *
 * @param int $host_id The device to render for.
 *
 * @return void
 */
function hmib_dashboard_collection_body(int $host_id): void {
	$statuses = hmib_get_collector_status($host_id);
	$labels   = [
		'ok'     => [__('OK', 'hmib'), 'ccPill--up'],
		'empty'  => [__('No Data', 'hmib'), 'ccPill--warn'],
		'failed' => [__('Failed', 'hmib'), 'ccPill--down'],
	];

	if (!hmib_collector_status_available()) {
		print '<p class="ccEmpty">' . __esc('Collection health is recorded from the next Host MIB poller run.', 'hmib') . '</p>';

		return;
	}

	print '<table class="hmibDashTable"><thead><tr>'
		. '<th>' . __esc('Collector', 'hmib') . '</th>'
		. '<th>' . __esc('Last Run', 'hmib') . '</th>'
		. '<th class="hmibDashNum">' . __esc('Rows', 'hmib') . '</th>'
		. '<th>' . __esc('Last Success', 'hmib') . '</th>'
		. '</tr></thead><tbody>';

	foreach (hmib_collectors() as $collector => $info) {
		$row = $statuses[$collector] ?? null;

		if ($row === null) {
			$pill = '<span class="ccPill ccPill--none">' . __esc('Pending', 'hmib') . '</span>';
		} else {
			[$label, $class] = $labels[$row['status']] ?? [__('Unknown', 'hmib'), 'ccPill--none'];
			$pill = '<span class="ccPill ' . $class . '" title="' . html_escape((string) $row['last_attempt']) . '">' . html_escape($label) . '</span>';
		}

		print '<tr>'
			. '<td>' . html_escape($info['label']) . '</td>'
			. '<td>' . $pill . '</td>'
			. '<td class="hmibDashNum">' . ($row !== null ? number_format_i18n((int) $row['row_count'], 0) : '-') . '</td>'
			. '<td>' . ($row !== null && !empty($row['last_success']) ? html_escape((string) $row['last_success']) : __esc('Never', 'hmib')) . '</td>'
			. '</tr>';

		$explanation = $row !== null ? hmib_collector_status_explanation($collector, $row) : '';

		if ($explanation !== '') {
			print '<tr class="hmibCollectionNote"><td colspan="4">' . html_escape($explanation) . '</td></tr>';
		}
	}

	print '</tbody></table>';
}

/**
 * Render a complete Dashboard card (section, header toolbar and body) for a
 * device.
 *
 * @param string $key      The card identifier.
 * @param int    $host_id  The device to render for.
 * @param bool   $expanded Whether the card opens in its expanded state.
 *
 * @return string The card HTML, or '' for an unknown key.
 */
function hmib_dashboard_render_card(string $key, int $host_id, bool $expanded = false): string {
	$meta = hmib_dashboard_card_meta();

	if (!isset($meta[$key])) {
		return '';
	}

	$def = $meta[$key];

	$tools = '';

	if ($def['expandable']) {
		$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'hmib') . '" title="' . __esc('Show more', 'hmib') . '"><i class="fas fa-chevron-down" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'hmib') . '" title="' . __esc('Show less', 'hmib') . '"><i class="fas fa-chevron-up" aria-hidden="true"></i></button>';
	}

	$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'hmib') . '" title="' . __esc('Open in a dialog', 'hmib') . '"><i class="fas fa-window-maximize" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'hmib') . '" title="' . __esc('Refresh', 'hmib') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'hmib') . '" title="' . __esc('Remove from page', 'hmib') . '"><i class="fas fa-times" aria-hidden="true"></i></button>';

	$classes = 'ccCard ccW' . (int) $def['span'];

	if ($def['expandable']) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	$state = hmib_dashboard_card_state($key, $host_id);
	$severity = ($state === 'recovering') ? 'warn' : (($state === 'up' || $state === 'down') ? $state : 'none');

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . $severity . '"'
		. ($def['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'hmib') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($def['title']) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . hmib_dashboard_card_body($key, $host_id) . '</div>'
		. '</section>';
}

/**
 * The current user's Dashboard layout: the present cards in order plus their
 * expanded state. With no saved layout every card is present in the default
 * order; cards absent from a saved order live in the "Add" catalogue instead.
 *
 * @param int $host_id The device the layout is rendered for.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function hmib_dashboard_layout(int $host_id): array {
	$available = hmib_dashboard_available_cards($host_id);
	$saved     = json_decode((string) read_user_setting('hmib_dashboard_layout', '', true), true);

	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	// A card missing from the saved order was either removed by the user or
	// added in a later release. Layouts saved before 'seen' was stored knew the
	// original cards only, so a newer card is appended once; removing it then
	// records it as seen and keeps it removed.
	$seen = isset($saved['seen']) && is_array($saved['seen']) ? $saved['seen'] : hmib_dashboard_legacy_cards();

	foreach ($available as $key) {
		if (!in_array($key, $seen, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array($key, $available, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * The Dashboard cards that existed before saved layouts recorded which cards
 * the user had seen.
 *
 * @return string[]
 */
function hmib_dashboard_legacy_cards(): array {
	return ['system', 'cpu', 'memory', 'swap', 'logins', 'processors', 'storage', 'processes', 'use_history', 'hardware', 'software'];
}

/**
 * Persist the posted Dashboard layout (card order and expanded state) for the
 * current user in a single settings_user row, validated to known cards.
 *
 * @return string A JSON status document.
 */
function hmib_dashboard_layout_save(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$available = hmib_dashboard_available_cards(0);
	$posted    = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	$order    = [];
	$expanded = [];

	if (is_array($posted)) {
		if (isset($posted['order']) && is_array($posted['order'])) {
			foreach ($posted['order'] as $key) {
				if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
					$order[] = $key;
				}
			}
		}

		if (isset($posted['expanded']) && is_array($posted['expanded'])) {
			foreach ($posted['expanded'] as $key => $on) {
				if ($on && is_string($key) && in_array($key, $available, true)) {
					$expanded[$key] = true;
				}
			}
		}
	}

	set_user_setting('hmib_dashboard_layout', json_encode(['order' => $order, 'expanded' => $expanded, 'seen' => $available]));

	return (string) json_encode(['ok' => true]);
}

/**
 * Persist the posted auto-refresh interval for the current user. Accepts only a
 * CSRF-validated POST carrying a value the refresh picker offers (0 = off, or a
 * key of $page_refresh_interval), so a drive-by GET cannot force a reload loop.
 *
 * @return string A JSON status document.
 *
 * @global array $page_refresh_interval Cacti's allowed refresh intervals.
 */
function hmib_dashboard_refresh_save(): string {
	global $page_refresh_interval;

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$posted  = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
	$intervals = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [30 => '', 60 => '', 300 => ''];
	$allowed   = array_map('intval', array_keys($intervals));
	$allowed[] = 0;

	if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
		return (string) json_encode(['error' => __('Invalid refresh interval.', 'hmib')]);
	}

	set_user_setting('hmib_dashboard_refresh', (int) $posted);

	return (string) json_encode(['ok' => true]);
}

/**
 * AJAX: render a single Dashboard card, used when adding one from the catalogue
 * or refreshing one in place.
 *
 * @return string A JSON document with the card key and rendered HTML.
 */
function hmib_dashboard_card_ajax(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$host_id = hmib_dashboard_resolve_host();

	if ($host_id === 0) {
		return (string) json_encode(['error' => __('No device selected.', 'hmib')]);
	}

	$key = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!in_array($key, hmib_dashboard_available_cards($host_id), true)) {
		return (string) json_encode(['error' => __('Unknown card.', 'hmib')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return (string) json_encode(['card' => $key, 'html' => hmib_dashboard_render_card($key, $host_id, $expanded)]);
}

/**
 * Whether the current user may start a Poll Now: it walks a Device's whole
 * Host Resources MIB, so it needs the Host MIB Admin realm.
 *
 * @return bool
 */
function hmib_can_poll_now(): bool {
	return api_plugin_user_realm_auth('hmib_types.php');
}

/**
 * Whether a collector process currently holds the collection lock of a Device
 * (see hmib_host_lock() in poller_hmib.php).
 *
 * @param int $host_id The Cacti host id.
 *
 * @return bool
 */
function hmib_host_poll_running(int $host_id): bool {
	return hmib_task_held('host', $host_id) ?? db_fetch_cell_prepared("SELECT IS_USED_LOCK(CONCAT('hmib_host_', DATABASE(), '_', ?))", [$host_id]) > 0;
}

/**
 * Starts a Poll Now for the Dashboard's Device: poller_hmib.php in the
 * background with --force, so every collector runs whatever its frequency, and
 * --manual, so the Device's CPU, memory and OS type figures follow. The
 * collection schedule is left alone. Accepts only a CSRF-checked POST from a
 * user with the Host MIB Admin realm, for a Device hmib knows.
 *
 * @return string A JSON document: 'token' (the run, see
 *                hmib_poll_run_start()) to pass to the status check, or 'error'.
 */
function hmib_dashboard_poll_start(): string {
	global $config;

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	if (!hmib_can_poll_now()) {
		return (string) json_encode(['error' => __('You are not allowed to poll Devices. This needs the Host MIB Admin permission.', 'hmib')]);
	}

	$host_id = (int) get_nfilter_request_var('device');

	if (!hmib_dashboard_host_exists($host_id)) {
		return (string) json_encode(['error' => __('No device selected.', 'hmib')]);
	}

	if (read_config_option('hmib_enabled') == '') {
		return (string) json_encode(['error' => __('Host MIB polling is disabled in Settings > Host MIB.', 'hmib')]);
	}

	if (hmib_host_poll_running($host_id)) {
		return (string) json_encode(['error' => __('This Device is already being polled. Try again when it finishes.', 'hmib')]);
	}

	$token = hmib_poll_run_start($host_id);

	include_once($config['library_path'] . '/poller.php');

	exec_background(read_config_option('path_php_binary'), ' -q' . hmib_remote_php_options() . ' ' .
		$config['base_path'] . '/plugins/hmib/poller_hmib.php' .
		' --host-id=' . $host_id .
		' --force --manual --poll-token=' . $token);

	cacti_log(sprintf('Poll Now of Device[%d] started by user %s', $host_id, get_username($_SESSION['sess_user_id'] ?? 0)), false, 'HMIB', POLLER_VERBOSITY_MEDIUM);

	return (string) json_encode(['ok' => true, 'token' => $token]);
}

/**
 * Reports on the Poll Now run named by 'token' (see hmib_poll_run_start()). It
 * is done only once that worker has marked it so after collecting and updating
 * the summaries; a scheduled collection, or a worker that died part way, does
 * not count. A reported outcome forgets the run.
 *
 * @return string A JSON document with 'running' and 'done', or 'error'.
 */
function hmib_dashboard_poll_status(): string {
	$host_id = (int) get_nfilter_request_var('device');
	$token   = (string) get_nfilter_request_var('token');

	if (!hmib_dashboard_host_exists($host_id) || !hmib_poll_token_valid($token)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$run     = hmib_poll_run_state($host_id, $token);
	$stopped = false;

	// A worker marks its run before it gives up the Device's lock, so a run
	// still marked running once the lock is free is read again: either it
	// has just finished, or its worker died.
	if ($run !== null && $run['state'] === 'running' && !hmib_host_poll_running($host_id)) {
		$run     = hmib_poll_run_state($host_id, $token);
		$stopped = true;
	}

	$error = '';

	if ($run === null) {
		$error = __('This poll is no longer known. Reload the page to see the latest data.', 'hmib');
	} elseif ($run['state'] === 'done') {
		hmib_poll_run_clear($host_id, $token);

		return (string) json_encode(['running' => false, 'done' => true]);
	} elseif ($run['state'] === 'busy') {
		$error = __('This Device is already being polled. Try again when it finishes.', 'hmib');
	} elseif ($run['state'] === 'running' && $stopped) {
		$error = __('The collection stopped before it finished. See the Cacti log for why.', 'hmib');
	} elseif ($run['state'] === 'queued' && time() - $run['time'] > HMIB_POLL_START_TIMEOUT) {
		$error = __('The collection did not start. Check the PHP binary path in Settings > Paths and the Cacti log.', 'hmib');
	}

	if ($error !== '') {
		hmib_poll_run_clear($host_id, $token);

		return (string) json_encode(['error' => $error]);
	}

	return (string) json_encode(['running' => true, 'done' => false]);
}

/**
 * Renders the per-device Dashboard view: a draggable grid of gauge and panel
 * cards (CPU/memory/swap utilization, storage, processes, hardware, software,
 * logins and system information) for the device last opened from the Devices
 * tab's dashboard glyph. Card order, expanded state, the selected device and
 * the auto-refresh interval persist per user. Called from this script's main
 * request-dispatch switch when action=dashboard.
 *
 * @return void
 *
 * @global array $config                Cacti global configuration array; used
 *                                      to build asset URLs.
 * @global array $page_refresh_interval Cacti's standard refresh-interval option
 *                                      list, used to populate the refresh picker.
 */
function hmib_dashboard(): void {
	global $config, $page_refresh_interval;

	$host_id = hmib_dashboard_resolve_host();

	if ($host_id === 0) {
		html_start_box(__('Host MIB Dashboard', 'hmib'), '100%', false, 3, 'center', '');
		print '<tr class="even"><td class="textArea"><p>' . __esc('Open a device Dashboard from the Devices tab by clicking the dashboard glyph in its Actions column. The Dashboard remembers the last device you opened.', 'hmib') . '</p></td></tr>';
		html_end_box();

		return;
	}

	// Auto-refresh: the chosen interval persists per user (set only through the
	// CSRF-protected dashboard_refresh endpoint, never a drive-by GET) and drives
	// Cacti's standard page refresh on the dashboard's own URL.
	// Cacti's footer turns it into the page timer globals, which outlive ajax
	// navigation; hmibDashGuardPageTimer() resets them once the dashboard has
	// left the screen.
	$current_refresh = (int) read_user_setting('hmib_dashboard_refresh', 0);

	if ($current_refresh > 0 && function_exists('set_page_refresh')) {
		set_page_refresh([
			'seconds' => $current_refresh,
			'page'    => $config['url_path'] . 'plugins/hmib/hmib.php?action=dashboard&header=false',
			'logout'  => 'false'
		]);
	}

	// @codeCoverageIgnoreStart -- bundled copy loads only on cores lacking it.
	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/hmib/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/hmib/js/cards.js') . '"></script>';
	}
	// @codeCoverageIgnoreEnd
	print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/hmib/js/hmib_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/hmib/js/hmib_dashboard.js') . '"></script>';

	$system = hmib_dashboard_system($host_id);
	$name   = cacti_sizeof($system) ? (string) $system['host_description'] : __('Device %d', $host_id, 'hmib');

	$layout = hmib_dashboard_layout($host_id);
	$meta   = hmib_dashboard_card_meta();
	$absent = array_values(array_diff(hmib_dashboard_available_cards($host_id), $layout['order']));

	if (empty($page_refresh_interval) || !is_array($page_refresh_interval)) {
		$page_refresh_interval = [0 => __('No Refresh', 'hmib'), 30 => __('30 Seconds', 'hmib'), 60 => __('1 Minute', 'hmib'), 300 => __('5 Minutes', 'hmib')];
	}

	// Device picker: a Cacti drop_callback (select2 AJAX) that searches Host MIB
	// devices server-side via ?action=ajax_hosts, so installs with tens of
	// thousands of hosts never materialize the full option list in the DOM.
	// select2 ignores the 'sql' and invokes 'on_change' (data-callback) by name
	// on selection; the 'sql' only feeds the plain select fallback used when
	// the admin has set autocomplete > 0, so it must list every Host MIB device
	// there (that mode already renders full option lists site-wide, so this does
	// not regress the AJAX scaling path).
	form_start('hmib.php', 'hmib_dashboard_device_form');

	html_start_box('', '100%', '', '3', 'center', '');

	draw_edit_form([
		'config' => ['no_form_tag' => true],
		'fields' => [
			'hmib_dashboard_host' => [
				'method'        => 'drop_callback',
				'action'        => 'ajax_hosts',
				'id'            => $host_id,
				'sql'           => 'SELECT h.id, h.description AS name FROM host AS h WHERE h.id IN (SELECT host_id FROM plugin_hmib_hrSystem)' . hmib_host_filter_sql('h.id') . ' ORDER BY h.description',
				'on_change'     => 'hmibDashboardNavigate()',
				'friendly_name' => __('Device', 'hmib'),
				'description'   => __('Search Host MIB devices as you type to open that device\'s dashboard.', 'hmib'),
				// drop_callback shows 'value' as the selected option's text; 'id' is its value.
				'value'         => $name,
				'size'          => 40,
				'max_length'    => 64
			]
		]
	]);

	html_end_box(false);

	form_end();

	print '<div id="hmib_dashboard_toolbar" class="ccToolbar">';

	print '<label class="ccToolbarLabel" for="hmib_dashboard_add">' . __esc('Add card', 'hmib') . '</label>';
	print '<select id="hmib_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'hmib') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';

	if (hmib_can_poll_now()) {
		print '<div class="hmibPollNow">';
		print '<button type="button" id="hmib_dashboard_poll" class="ui-button ui-corner-all ui-widget" data-host="' . $host_id . '"'
			. ' title="' . __esc('Collect every Host MIB table from this Device now, whatever its collection frequency.', 'hmib') . '">'
			. '<i class="fas fa-satellite-dish" aria-hidden="true"></i> ' . __esc('Poll Now', 'hmib') . '</button>';
		print '<span id="hmib_dashboard_poll_status" class="hmibPollStatus" role="status" aria-live="polite"></span>';
		print '</div>';
	}

	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="hmib_dashboard_refresh">' . __esc('Refresh', 'hmib') . '</label>';
	print '<select id="hmib_dashboard_refresh" class="ccRefreshInterval">';
	print '<option value="0"' . ($current_refresh == 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'hmib') . '</option>';

	foreach ($page_refresh_interval as $seconds => $display_text) {
		if ((int) $seconds === 0) {
			continue;
		}

		print '<option value="' . (int) $seconds . '"' . ($current_refresh == $seconds ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="hmib_dashboard_refresh_now" class="ccTool hmibDashRefreshNow" aria-label="' . __esc('Refresh', 'hmib') . '" title="' . __esc('Refresh', 'hmib') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '</div>';

	print hmib_dashboard_collection_banner($host_id);

	print '<div id="hmib_dashboard" class="ccGrid" data-host="' . $host_id . '" data-core-timer="' . html_escape((string) json_encode(hmib_dashboard_core_timer())) . '">';

	foreach ($layout['order'] as $key) {
		print hmib_dashboard_render_card($key, $host_id, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	print '<div id="hmib_dashboard_dialog" class="hmibDashDialog" style="display:none"></div>';

	$catalog = [];

	foreach (hmib_dashboard_available_cards($host_id) as $key) {
		$catalog[$key] = $meta[$key]['title'];
	}

	// JSON_HEX_* prevents a card title from breaking out of the inline <script>.
	$poll_text = [
		'starting' => __('Starting poll…', 'hmib'),
		'running'  => __('Polling… {seconds}s', 'hmib'),
		'done'     => __('Poll complete. Reloading the Dashboard…', 'hmib'),
		'timeout'  => __('The poll is taking longer than 10 minutes. Check the Cacti log.', 'hmib'),
		'failed'   => __('The poll could not be started. Check the Cacti log.', 'hmib'),
	];

	print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . '>var hmibDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; var hmibPollText = ' . json_encode($poll_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initHmibDashboard();</script>';
}

/**
 * Resolve the OS type the Fleet (Summary) Dashboard should scope to. A validated
 * 'ostype' request variable wins and, when $persist is set, is remembered. -1 =
 * all types, 0 = Unknown (untyped devices), a positive id = a specific OS type.
 * Falls back to the remembered scope, or -1 (all). Only the main navigation
 * persists; AJAX card requests pass $persist = false so an older tab's refresh
 * cannot overwrite another tab's remembered scope.
 *
 * @param bool $persist Whether a resolved request scope updates the saved preference.
 *
 * @return int The host_type scope: -1 (all), 0 (Unknown), or a positive type id.
 */
function hmib_summary_resolve_type(bool $persist = false): int {
	$ostype   = -1;
	$resolved = false;

	if (isset_request_var('ostype')) {
		$candidate = get_nfilter_request_var('ostype');

		if (preg_match('/^-?[0-9]+$/', (string) $candidate) && (int) $candidate >= -1) {
			$ostype   = (int) $candidate;
			$resolved = true;

			if ($persist && (string) read_user_setting('hmib_summary_type', '') !== (string) $ostype) {
				set_user_setting('hmib_summary_type', $ostype);
			}
		}
	}

	if (!$resolved) {
		$stored = read_user_setting('hmib_summary_type', '');
		$ostype = ($stored !== '' && preg_match('/^-?[0-9]+$/', (string) $stored) && (int) $stored >= -1) ? (int) $stored : -1;
	}

	// A remembered positive type can become unselectable (its last device left, or
	// an admin deleted the type); the picker only lists populated types, so fall
	// back to all-types instead of silently showing an empty, mislabelled scope.
	if ($ostype > 0 && db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_hrSystem WHERE host_type = ?' . hmib_host_filter_sql('host_id'), [$ostype]) == 0) {
		$ostype = -1;
	}

	return $ostype;
}

/**
 * Resolve the Cacti sites the Fleet Dashboard should scope to. A 'site' request
 * variable (a comma separated list, see hmib_summary_site_list()) wins and, when
 * $persist is set, is remembered; otherwise the remembered sites apply. Like the
 * OS type, only the main navigation persists.
 *
 * @param bool $persist Whether a requested list updates the saved preference.
 *
 * @return int[] The selected site ids, or an empty list for All Sites.
 */
function hmib_summary_resolve_sites(bool $persist = false): array {
	if (!isset_request_var('site')) {
		return hmib_summary_site_list(read_user_setting('hmib_summary_site', '-1'));
	}

	$sites  = hmib_summary_site_list(get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST));
	$stored = cacti_sizeof($sites) ? implode(',', $sites) : '-1';

	if ($persist && (string) read_user_setting('hmib_summary_site', '-1') !== $stored) {
		set_user_setting('hmib_summary_site', $stored);
	}

	return $sites;
}

/**
 * The Cacti sites the Fleet Dashboard Site filter offers: every site with a
 * Host MIB Device the user may see, and the sites already selected.
 *
 * @param int[] $sites The selected site ids.
 *
 * @return array The site rows (id, name) ordered by name.
 */
function hmib_summary_site_options(array $sites): array {
	$params   = [];
	$selected = '';
	$ids      = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	if (cacti_sizeof($ids)) {
		$selected = ' OR s.id IN (' . implode(', ', array_fill(0, cacti_sizeof($ids), '?')) . ')';
		$params   = $ids;
	}

	return db_fetch_assoc_prepared('SELECT s.id, s.name
		FROM sites AS s
		WHERE EXISTS (
			SELECT 1
			FROM host AS h
			INNER JOIN plugin_hmib_hrSystem AS hrs
			ON hrs.host_id = h.id
			WHERE h.site_id = s.id' . hmib_host_filter_sql('h.id') . "
		)$selected
		ORDER BY s.name",
		$params);
}

/**
 * The Fleet Dashboard Sites filter: a multiple select whose first option is
 * All Sites (-1), selected when no site is, followed by No Site (0) and the
 * sites from hmib_summary_site_options(). Where Cacti core ships select2 the
 * select gets core's "N Selected" select2 (class select2-multi-count, which
 * core initializes); older Cacti releases get jquery.multiselect.
 *
 * @param int[] $sites The selected site ids; empty for All Sites.
 *
 * @return string The label and select HTML.
 *
 * @global array $config Cacti global configuration array.
 */
function hmib_summary_site_filter(array $sites): string {
	global $config;

	$widget = file_exists($config['base_path'] . '/include/js/select2.js') ? 'select2-multi-count' : 'multiselect';
	$html   = '<label class="ccToolbarLabel" for="site">' . __esc('Sites', 'hmib') . '</label>'
		. '<select id="site" class="hmibSiteFilter ' . $widget . '" multiple="multiple"'
		. ' data-select-all-value="-1"'
		. ' data-select-all-text="' . __esc('All Sites', 'hmib') . '"'
		. ' data-select-count-text="' . __esc('Selected', 'hmib') . '"'
		. ' data-select-zero-value="0"'
		. ' data-select-zero-text="' . __esc('No Site', 'hmib') . '"'
		. ' data-none-text="' . __esc('All Sites', 'hmib') . '"'
		. ' data-selected-text="' . __esc('# Selected', 'hmib') . '">'
		. '<option value="-1"' . (cacti_sizeof($sites) ? '' : ' selected') . '>' . __esc('All Sites', 'hmib') . '</option>'
		. '<option value="0"' . (in_array(0, $sites, true) ? ' selected' : '') . '>' . __esc('No Site', 'hmib') . '</option>';

	$listed = [];

	foreach (hmib_summary_site_options($sites) as $site) {
		$listed[] = (int) $site['id'];
		$html    .= '<option value="' . (int) $site['id'] . '"' . (in_array((int) $site['id'], $sites, true) ? ' selected' : '') . '>' . html_escape($site['name']) . '</option>';
	}

	// A selected site whose row is gone still filters the cards, so it stays visible and can be cleared.
	foreach ($sites as $site_id) {
		if ($site_id > 0 && !in_array($site_id, $listed, true)) {
			$html .= '<option value="' . $site_id . '" selected>' . html_escape(sprintf(__('Site %s (deleted)', 'hmib'), $site_id)) . '</option>';
		}
	}

	return $html . '</select>';
}

/**
 * The Site filter of the Devices tab: All, No Site and the sites from
 * hmib_summary_site_options(). A list of several sites, which a Fleet
 * Dashboard tile passes on, is offered as one "N Selected" choice.
 *
 * @param int[] $sites The selected site ids; empty for All Sites.
 *
 * @return string The label and select cells.
 */
function hmib_devices_site_filter(array $sites): string {
	$html = '<td><label for="device_site">' . __esc('Site', 'hmib') . '</label></td><td><select id="device_site">'
		. '<option value="-1"' . (cacti_sizeof($sites) ? '' : ' selected') . '>' . __esc('All', 'hmib') . '</option>'
		. '<option value="0"' . ($sites === [0] ? ' selected' : '') . '>' . __esc('No Site', 'hmib') . '</option>';

	foreach (hmib_summary_site_options($sites) as $site) {
		$html .= '<option value="' . (int) $site['id'] . '"' . ($sites === [(int) $site['id']] ? ' selected' : '') . '>' . html_escape($site['name']) . '</option>';
	}

	if (cacti_sizeof($sites) > 1) {
		$html .= '<option value="' . implode(',', $sites) . '" selected>' . __esc('%d Selected', cacti_sizeof($sites), 'hmib') . '</option>';
	}

	return $html . '</select></td>';
}

/**
 * The Fleet Dashboard card keys available in this scope, in default order.
 *
 * @param int $ostype The host_type scope (reserved for future per-scope rules).
 *
 * @return string[]
 */
function hmib_summary_available_cards(int $ostype): array {
	return array_keys(hmib_summary_card_meta());
}

/**
 * Render a complete Fleet Dashboard card (section, header toolbar and body).
 *
 * @param string $key      The card identifier.
 * @param int    $ostype   The host_type scope.
 * @param bool   $expanded Whether the card opens expanded.
 * @param int[]  $sites    The Cacti sites to scope to; empty for all.
 *
 * @return string The card HTML, or '' for an unknown key.
 */
function hmib_summary_render_card(string $key, int $ostype, bool $expanded = false, array $sites = []): string {
	$meta = hmib_summary_card_meta();

	if (!isset($meta[$key])) {
		return '';
	}

	$def = $meta[$key];

	$tools = '';

	if ($def['expandable']) {
		$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'hmib') . '" title="' . __esc('Show more', 'hmib') . '"><i class="fas fa-chevron-down" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'hmib') . '" title="' . __esc('Show less', 'hmib') . '"><i class="fas fa-chevron-up" aria-hidden="true"></i></button>';
	}

	$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'hmib') . '" title="' . __esc('Open in a dialog', 'hmib') . '"><i class="fas fa-window-maximize" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'hmib') . '" title="' . __esc('Refresh', 'hmib') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'hmib') . '" title="' . __esc('Remove from page', 'hmib') . '"><i class="fas fa-times" aria-hidden="true"></i></button>';

	$classes = 'ccCard ccW' . (int) $def['span'];

	if ($def['expandable']) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	$state = hmib_summary_card_state($key, $ostype, $sites);
	$severity = ($state === 'recovering') ? 'warn' : (($state === 'up' || $state === 'down') ? $state : 'none');

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . $severity . '"'
		. ($def['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'hmib') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($def['title']) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . hmib_summary_card_body($key, $ostype, $sites) . '</div>'
		. '</section>';
}

/**
 * The current user's Fleet Dashboard layout (present cards in order + expanded
 * state); defaults to every card in registry order. A card added in a later
 * release joins a saved layout once, at the end, as on the Device Dashboard.
 *
 * @param int $ostype The host_type scope.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function hmib_summary_layout(int $ostype): array {
	$available = hmib_summary_available_cards($ostype);
	$saved     = json_decode((string) read_user_setting('hmib_summary_layout', '', true), true);

	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	// Layouts saved before 'seen' was stored knew these cards only.
	$seen = isset($saved['seen']) && is_array($saved['seen']) ? $saved['seen'] : ['overview', 'utilization', 'status', 'storage', 'uptime', 'ostypes', 'top_cpu', 'top_memory'];

	foreach ($available as $key) {
		if (!in_array($key, $seen, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array($key, $available, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * Persist the posted Fleet Dashboard layout for the current user.
 *
 * @return string A JSON status document.
 */
function hmib_summary_layout_save(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$available = hmib_summary_available_cards(0);
	$posted    = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	$order    = [];
	$expanded = [];

	if (is_array($posted)) {
		if (isset($posted['order']) && is_array($posted['order'])) {
			foreach ($posted['order'] as $key) {
				if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
					$order[] = $key;
				}
			}
		}

		if (isset($posted['expanded']) && is_array($posted['expanded'])) {
			foreach ($posted['expanded'] as $key => $on) {
				if ($on && is_string($key) && in_array($key, $available, true)) {
					$expanded[$key] = true;
				}
			}
		}
	}

	set_user_setting('hmib_summary_layout', json_encode(['order' => $order, 'expanded' => $expanded, 'seen' => $available]));

	return (string) json_encode(['ok' => true]);
}

/**
 * Persist the posted Fleet Dashboard auto-refresh interval for the current user
 * (CSRF POST, validated against the refresh picker's options).
 *
 * @return string A JSON status document.
 *
 * @global array $page_refresh_interval Cacti's allowed refresh intervals.
 */
function hmib_summary_refresh_save(): string {
	global $page_refresh_interval;

	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$posted    = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
	$intervals = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [30 => '', 60 => '', 300 => ''];
	$allowed   = array_map('intval', array_keys($intervals));
	$allowed[] = 0;

	if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
		return (string) json_encode(['error' => __('Invalid refresh interval.', 'hmib')]);
	}

	set_user_setting('hmib_summary_refresh', (int) $posted);

	return (string) json_encode(['ok' => true]);
}

/**
 * AJAX: render a single Fleet Dashboard card (adding from the catalogue or
 * refreshing in place).
 *
 * @return string A JSON document with the card key and rendered HTML.
 */
function hmib_summary_card_ajax(): string {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'hmib')]);
	}

	$ostype = hmib_summary_resolve_type();
	$key    = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!in_array($key, hmib_summary_available_cards($ostype), true)) {
		return (string) json_encode(['error' => __('Unknown card.', 'hmib')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return (string) json_encode(['card' => $key, 'html' => hmib_summary_render_card($key, $ostype, $expanded, hmib_summary_resolve_sites())]);
}

/**
 * Renders the Fleet (Summary) Dashboard: a draggable grid of aggregate cards
 * (fleet overview, min/avg/max utilization bullet charts, device status, storage,
 * uptime, OS type distribution and top processes by CPU/memory) scoped to all
 * devices or a single OS type and to the Devices of the selected Cacti sites.
 * Card order, expanded state, the selected OS type and sites and the
 * auto-refresh interval persist per user. Called from this script's main
 * request-dispatch switch when action=summary_dashboard, and as the default
 * landing view when no action is supplied.
 *
 * @return void
 *
 * @global array $config                Cacti global configuration array.
 * @global array $page_refresh_interval Cacti's refresh-interval option list.
 */
function hmib_summary_dashboard(): void {
	global $config, $page_refresh_interval;

	$ostype = hmib_summary_resolve_type(true);
	$sites  = hmib_summary_resolve_sites(true);

	$current_refresh = (int) read_user_setting('hmib_summary_refresh', 0);

	if ($current_refresh > 0 && function_exists('set_page_refresh')) {
		set_page_refresh([
			'seconds' => $current_refresh,
			'page'    => $config['url_path'] . 'plugins/hmib/hmib.php?action=summary_dashboard&header=false',
			'logout'  => 'false'
		]);
	}

	// @codeCoverageIgnoreStart -- bundled copy loads only on cores lacking it.
	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/hmib/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/hmib/js/cards.js') . '"></script>';
	}
	// @codeCoverageIgnoreEnd
	print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/hmib/js/hmib_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/hmib/js/hmib_dashboard.js') . '"></script>';

	$layout = hmib_summary_layout($ostype);
	$meta   = hmib_summary_card_meta();
	$absent = array_values(array_diff(hmib_summary_available_cards($ostype), $layout['order']));

	if (empty($page_refresh_interval) || !is_array($page_refresh_interval)) {
		$page_refresh_interval = [0 => __('No Refresh', 'hmib'), 30 => __('30 Seconds', 'hmib'), 60 => __('1 Minute', 'hmib'), 300 => __('5 Minutes', 'hmib')];
	}

	print '<div id="hmib_summary_toolbar" class="ccToolbar">';
	print '<label class="ccToolbarLabel" for="hmib_summary_type">' . __esc('Scope', 'hmib') . '</label>';
	print '<select id="hmib_summary_type" class="ccAdd">';
	print '<option value="-1"' . ($ostype === -1 ? ' selected' : '') . '>' . __esc('All Types', 'hmib') . '</option>';

	if (db_fetch_cell('SELECT COUNT(*) FROM plugin_hmib_hrSystem WHERE host_type = 0' . hmib_host_filter_sql('host_id')) > 0) {
		print '<option value="0"' . ($ostype === 0 ? ' selected' : '') . '>' . __esc('Unknown', 'hmib') . '</option>';
	}

	$types = db_fetch_assoc("SELECT DISTINCT hrst.id, CONCAT_WS('', hrst.name, ' [', hrst.version, ']') AS name
		FROM plugin_hmib_hrSystemTypes AS hrst
		INNER JOIN plugin_hmib_hrSystem AS hrs ON hrst.id = hrs.host_type
		WHERE hrst.name != ''" . hmib_host_filter_sql('hrs.host_id') . '
		ORDER BY name');

	if (cacti_sizeof($types)) {
		foreach ($types as $type) {
			print '<option value="' . (int) $type['id'] . '"' . ((int) $type['id'] === $ostype ? ' selected' : '') . '>' . html_escape($type['name']) . '</option>';
		}
	}

	print '</select>';

	print hmib_summary_site_filter($sites);

	print '<label class="ccToolbarLabel" for="hmib_summary_add">' . __esc('Add card', 'hmib') . '</label>';
	print '<select id="hmib_summary_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'hmib') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';

	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="hmib_summary_refresh">' . __esc('Refresh', 'hmib') . '</label>';
	print '<select id="hmib_summary_refresh" class="ccRefreshInterval">';
	print '<option value="0"' . ($current_refresh === 0 ? ' selected' : '') . '>' . __esc('No Refresh', 'hmib') . '</option>';

	foreach ($page_refresh_interval as $seconds => $display_text) {
		if ((int) $seconds === 0) {
			continue;
		}

		print '<option value="' . (int) $seconds . '"' . ($current_refresh === (int) $seconds ? ' selected' : '') . '>' . html_escape($display_text) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="hmib_summary_refresh_now" class="ccTool hmibDashRefreshNow" aria-label="' . __esc('Refresh', 'hmib') . '" title="' . __esc('Refresh', 'hmib') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '</div>';

	print '<div id="hmib_summary_dashboard" class="ccGrid" data-ostype="' . $ostype . '" data-site="' . (cacti_sizeof($sites) ? implode(',', $sites) : '-1') . '" data-core-timer="' . html_escape((string) json_encode(hmib_dashboard_core_timer())) . '">';

	foreach ($layout['order'] as $key) {
		print hmib_summary_render_card($key, $ostype, !empty($layout['expanded'][$key]), $sites);
	}

	print '</div>';

	print '<div id="hmib_summary_dialog" class="hmibDashDialog" style="display:none"></div>';

	$catalog = [];

	foreach (hmib_summary_available_cards($ostype) as $key) {
		$catalog[$key] = $meta[$key]['title'];
	}

	print '<script type="text/javascript" ' . plugin_hmib_csp_nonce() . '>var hmibSummaryCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initHmibSummaryDashboard();</script>';
}
