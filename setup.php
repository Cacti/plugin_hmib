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

require_once(__DIR__ . '/includes/database.php');
require_once(__DIR__ . '/includes/health.php');
require_once(__DIR__ . '/includes/locks.php');
require_once(__DIR__ . '/includes/events.php');
require_once(__DIR__ . '/includes/saved_searches.php');
require_once(__DIR__ . '/includes/thresholds.php');
require_once(__DIR__ . '/includes/remote.php');
require_once(__DIR__ . '/includes/alarms.php');
require_once(__DIR__ . '/includes/watch.php');
require_once(__DIR__ . '/includes/remote_sync.php');
require_once(__DIR__ . '/includes/thold.php');

// The files the signed packages in templates/ install that have since been fixed
// here, with the SHA-256 of what is in the package. Its scripts paste a process name
// into their SQL, and only The Cacti Group can sign new packages.
const HMIB_PACKAGE_OUTDATED = [
	'resource/script_server/hmib_apps.xml' => 'c0b9c87ce04b2885e38ef85bd0d25227f4f451622039e814f0f16d1c1560c6cb',
	'resource/script_server/hmib_host_types.xml' => '12613726cd8a9c624c877aa2056b0dbb499800ee5db22f8842f4fc6b3fa75c08',
	'resource/script_server/hmib_sum_apps.xml' => 'b5d0c54571ff3234f9d59f21d751539671d3d6adc843b490f8473d5838bfa5ab',
	'scripts/ss_hmib_apps.php' => 'ee8d00498cb32e68570db6f273626183b591dea1ded82ef14e7735e4fce7b43b',
	'scripts/ss_hmib_htypes.php' => '88720f865c1651b202d19b98a0859af090ab2edc7d829043ca4b12d4a950f74f',
	'scripts/ss_hmib_sum_apps.php' => '17a8cf18329056d8f99cc5486249606f025c0929ca1a305ebb4850c52c971064',
];

// Fixed files that this plugin put in place before and that have changed since,
// with the SHA-256 of each earlier version: they are replaced too.
const HMIB_PACKAGE_SUPERSEDED = [
	// 4.0 to 4.1 develop: answered 0 for a memory use no Device reports
	'scripts/ss_hmib_htypes.php' => ['c1932c539059552264c4faee48922ed36e5d9fb511b543e17f5dd8ea0ab1617f'],
];

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_hmib_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Plugin install hook: registers all of this plugin's Cacti hooks
 * (config arrays/settings, navigation text, poller_bottom, header tabs,
 * and its CPU/disk/CPU-index data-provider hooks used by other
 * plugins), registers its two admin realms, and creates its database
 * tables. Called by Cacti's plugin architecture when the plugin is
 * installed.
 *
 * @return void
 */
function plugin_hmib_install(): void {
	// graph setup all arrays needed for automation
	api_plugin_register_hook('hmib', 'config_arrays',         'hmib_config_arrays',         'setup.php');
	api_plugin_register_hook('hmib', 'config_settings',       'hmib_config_settings',       'setup.php');
	api_plugin_register_hook('hmib', 'draw_navigation_text',  'hmib_draw_navigation_text',  'setup.php');
	api_plugin_register_hook('hmib', 'poller_bottom',         'hmib_poller_bottom',         'setup.php');
	api_plugin_register_hook('hmib', 'top_header_tabs',       'hmib_show_tab',              'setup.php');
	api_plugin_register_hook('hmib', 'top_graph_header_tabs', 'hmib_show_tab',              'setup.php');
	api_plugin_register_hook('hmib', 'hmib_get_cpu',          'hmib_get_cpu',               'setup.php');
	api_plugin_register_hook('hmib', 'hmib_get_cpu_indexes',  'hmib_get_cpu_indexes',       'setup.php');
	api_plugin_register_hook('hmib', 'hmib_get_disk',         'hmib_get_disk',              'setup.php');
	api_plugin_register_hook('hmib', 'global_settings_update', 'hmib_global_settings_update', 'setup.php');
	api_plugin_register_hook('hmib', 'replicate_out',         'hmib_replicate_out',         'setup.php');

	api_plugin_register_realm('hmib', 'hmib.php', __('Host MIB Viewer', 'hmib'), 1);
	api_plugin_register_realm('hmib', 'hmib_types.php,hmib_watch.php', __('Host MIB Admin', 'hmib'), 1);

	hmib_setup_table();
	hmib_thold_templates_import();

	include_once(__DIR__ . '/includes/intropage.php');
	hmib_intropage_sync(true);
}

/**
 * Plugin uninstall hook: removes this plugin's Intropage panels and drops
 * all of its database tables. Called by Cacti's plugin architecture when
 * the plugin is uninstalled.
 *
 * @return void
 */
function plugin_hmib_uninstall(): void {
	include_once(__DIR__ . '/includes/intropage.php');
	hmib_intropage_unregister();

	// Do any extra Uninstall stuff here
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrDevices`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWInstalled`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrProcessor`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrStorage`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrFS`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWRun`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWRun_ignore`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_collector_status`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_alarms`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_alarm_outbox`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch_memory`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch_history`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch_breaches`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch_recent`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_watch_baseline`');
	// Sequences restart with new tables, so the next install needs a new identity.
	db_execute("DELETE FROM settings WHERE name = 'hmib_instance_uuid'");
	db_execute("DELETE FROM settings WHERE name LIKE 'hmib\_remote\_sent\_%' OR name LIKE 'hmib\_remote\_asked\_%'");
	// The run times and heartbeats the pollers write (hmib_autodiscovery_lastrun and its
	// _<poller> copies, hmib_automation_lastrun, hmib_watch_graphs_lastrun, the retired
	// hmib_<collector>_lastrun, hmib_poller_heartbeat_<poller>). A kept one would hold
	// back discovery after a reinstall. No setting a user saves ends like these.
	db_execute("DELETE FROM settings WHERE name LIKE 'hmib\_%\_lastrun' OR name LIKE 'hmib\_%\_lastrun\_%' OR name LIKE 'hmib\_poller\_heartbeat\_%'");
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWRun_events`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWInstalled_events`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_searches`');
	db_execute("DELETE FROM settings_user WHERE name LIKE 'hmib\_default\_search\_%'");
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWRun_state`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSWRun_last_seen`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSystem`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_hrSystemTypes`');
	// The tables are gone, so core must not drop the columns added to them; it still drops the tables it created.
	db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'hmib' AND method = 'addcolumn' AND `table` LIKE 'plugin\\_hmib\\_%'");
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_processes`');
	db_execute('DROP TABLE IF EXISTS `plugin_hmib_types`');
}

/**
 * Plugin config-check hook: ensures the plugin's schema/hooks are up to
 * date by delegating to hmib_check_upgrade(). Called by Cacti's plugin
 * architecture on relevant page loads.
 *
 * @return bool Always true.
 */
function plugin_hmib_check_config(): bool {
	// Here we will check to ensure everything is configured
	hmib_check_upgrade();

	return true;
}

/**
 * Plugin upgrade hook: brings the plugin's schema/hooks up to date by
 * delegating to hmib_check_upgrade(). Called by Cacti's plugin
 * architecture when the plugin is upgraded to a new version.
 *
 * @return bool Always true.
 */
function plugin_hmib_upgrade(): bool {
	// Here we will upgrade to the newest version
	hmib_check_upgrade();

	return true;
}

/**
 * Reads and returns this plugin's version/author/metadata info from its
 * INFO file. Called throughout this plugin (e.g. display_version() in
 * the poller scripts, hmib_check_upgrade()) wherever plugin metadata is
 * needed.
 *
 * @return array The plugin's info array, as parsed from the INFO file's
 *               '[info]' section.
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the plugin's INFO file.
 */
function plugin_hmib_version(): array {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/hmib/INFO', true);

	if (!is_array($info) || !isset($info['info']) || !is_array($info['info'])) {
		return [];
	}

	return $info['info'];
}

/**
 * Checks whether the plugin's recorded database version differs from
 * its actual (INFO file) version and, if so, re-enables its hooks,
 * updates the plugin_config record, applies any needed incremental
 * schema changes (e.g. adding the hrSWRun_last_seen.total_time column),
 * and clears a stale config_form hook registration. Only runs on
 * plugins.php/hmib.php page loads. Called from
 * plugin_hmib_check_config() and plugin_hmib_upgrade().
 *
 * @return void
 *
 * @global array  $config           Cacti global configuration array;
 *                                  used to include required libraries.
 * @global mixed  $database_default Reserved/declared for parity with
 *                                  other setup functions; not used
 *                                  directly here.
 */
function hmib_check_upgrade(): void {
	global $config, $database_default;
	include_once($config['library_path'] . '/database.php');
	include_once($config['library_path'] . '/functions.php');

	// Let's only run this check if we are on a page that actually needs the data
	$files = ['plugins.php', 'hmib.php'];

	if (!in_array(get_current_page(), $files, true)) {
		return;
	}

	$info    = plugin_hmib_version();
	$current = $info['version'];
	$old     = db_fetch_cell("SELECT version FROM plugin_config WHERE directory='hmib'");

	if ($current != $old) {
		// adds hmib_watch.php to the existing admin realm, keeping its grants
		api_plugin_register_realm('hmib', 'hmib_types.php,hmib_watch.php', __('Host MIB Admin', 'hmib'), 1);

		// hooks added since the installed version; registered before they are enabled below
		api_plugin_register_hook('hmib', 'global_settings_update', 'hmib_global_settings_update', 'setup.php');
		api_plugin_register_hook('hmib', 'replicate_out', 'hmib_replicate_out', 'setup.php');

		if (api_plugin_is_enabled('hmib')) {
			// may sound ridiculous, but enables new hooks
			api_plugin_enable_hooks('hmib');
		}

		// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
		hmib_prune_files();
		hmib_refresh_package_files();

		db_execute_prepared("UPDATE plugin_config SET version = ? WHERE directory='hmib'", [$current]);
		db_execute_prepared('UPDATE plugin_config SET
			version = ?,
			name = ?,
			author = ?,
			webpage = ?
			WHERE directory = ?',
			[$info['version'], $info['longname'], $info['author'], $info['homepage'], $info['name']]);

		if (!db_column_exists('plugin_hmib_hrSWRun_last_seen', 'total_time')) {
			db_execute("ALTER TABLE plugin_hmib_hrSWRun_last_seen
				ADD COLUMN `total_time` BIGINT unsigned not null default '0' AFTER `name`");
		}

		db_execute('DELETE FROM plugin_hooks WHERE name="hmib" AND hook="config_form"');

		hmib_collector_status_setup();
		hmib_filesystems_setup();
		hmib_process_events_setup();
		hmib_software_events_setup();
		hmib_searches_setup();
		hmib_alarms_setup();
		hmib_date_columns_setup();
		hmib_watch_setup();
		hmib_convert_innodb();
		hmib_hrswrun_index_setup();
		hmib_type_frequency_setup();
		hmib_hrsystem_setup();
		hmib_processes_setup();
		// No thold template import here: core's arrays may still be loading, and thold's
		// import then logs a VALID_HOST_FIELDS warning. The next main poller run imports
		// them (hmib_threshold_mode_sync()).

		// Once only, so a default OS type an administrator deleted stays deleted.
		if (version_compare((string) $old, '4.1.0', '<')) {
			hmib_os_types_setup();
		}

		// Due checks use each Device's last attempt, so these are unused.
		foreach (['hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor'] as $collector) {
			db_execute_prepared('DELETE FROM settings WHERE name = ?', ['hmib_' . $collector . '_lastrun']);
		}
	}
}

/**
 * Reports whether this plugin's dependencies are satisfied. Called by
 * Cacti's plugin architecture when checking whether the plugin can be
 * enabled.
 *
 * @return bool Always true (this plugin declares no extra
 *              dependencies).
 */
function hmib_check_dependencies(): bool {
	return true;
}


/**
 * Poller_bottom hook: launches the main Host MIB poller process
 * (poller_hmib.php -M) as a background process at the end of each
 * Cacti polling cycle, then keeps the Intropage panels in sync. Called
 * by Cacti's poller via the 'poller_bottom' hook.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the PHP binary and this plugin's poller
 *                       script.
 */
function hmib_poller_bottom(): void {
	global $config;
	include_once($config['base_path'] . '/lib/poller.php');

	exec_background(read_config_option('path_php_binary'), ' -q' . hmib_remote_php_options() . ' ' . $config['base_path'] . '/plugins/hmib/poller_hmib.php -M');

	// The panels live in the main database, which a remote's poller does not use.
	if (hmib_is_main()) {
		include_once(__DIR__ . '/includes/intropage.php');
		hmib_intropage_sync();
	}
}

/**
 * Global_settings_update hook: warns when a warning level just saved is at or
 * above its critical level, and keeps the previous storage ignore pattern when the
 * one just saved does not compile. Core has already stored the new value here, so
 * the last good one is kept in a second setting.
 *
 * @return void
 */
function hmib_global_settings_update(): void {
	hmib_warn_level_order();

	if (!isset_request_var('hmib_alert_storage_ignore')) {
		return;
	}

	$pattern = (string) get_nfilter_request_var('hmib_alert_storage_ignore');

	if ($pattern === '' || hmib_storage_regex($pattern) !== null) {
		set_config_option('hmib_alert_storage_ignore_valid', $pattern);

		return;
	}

	// read as a row: a saved empty pattern differs from one never saved
	$previous = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', ['hmib_alert_storage_ignore_valid']);

	set_config_option('hmib_alert_storage_ignore', $previous['value'] ?? HMIB_STORAGE_IGNORE_DEFAULT);

	raise_message('hmib_alert_storage_ignore', __('The Ignored Storage Volumes pattern is not a valid regular expression. The previous value was kept.', 'hmib'), MESSAGE_LEVEL_ERROR);
}

/**
 * Warns, without changing them, about the warning levels just saved that are at
 * or above their critical level: the critical level is reached first, so such a
 * warning never fires. A blank or 0 level is off and is not compared. Called from
 * hmib_global_settings_update(), so only when the Host MIB settings are saved.
 *
 * @return void
 */
function hmib_warn_level_order(): void {
	$metrics = [
		'cpu'     => __('CPU', 'hmib'),
		'memory'  => __('Memory', 'hmib'),
		'storage' => __('Storage', 'hmib')
	];

	foreach ($metrics as $metric => $label) {
		$warning  = 'hmib_alert_' . $metric . '_warning';
		$critical = 'hmib_alert_' . $metric . '_critical';

		if (!isset_request_var($warning) || !isset_request_var($critical)) {
			continue;
		}

		$levels = [get_nfilter_request_var($warning), get_nfilter_request_var($critical)];

		// What hmib_filter_level() refused was not saved.
		foreach ($levels as $level) {
			if (!is_string($level) || hmib_filter_level($level) === false || !is_numeric($level) || (float) $level <= 0) {
				continue 2;
			}
		}

		if ((float) $levels[0] >= (float) $levels[1]) {
			raise_message('hmib_alert_' . $metric . '_levels', __('The %s Warning Level (%s) is not below its Critical Level (%s), so it never raises a warning. Set it lower than the Critical Level, or leave it blank to turn it off.', $label, $levels[0], $levels[1], 'hmib'), MESSAGE_LEVEL_WARN);
		}
	}
}

/**
 * Validates a warning or critical level on the settings page. FILTER_VALIDATE_FLOAT
 * would refuse a blank, which turns the level off.
 *
 * @param string $value The submitted value.
 *
 * @return string|false The value when blank or 0 to 100, otherwise false.
 */
function hmib_filter_level(string $value): string|false {
	$valid = $value === '' || filter_var($value, FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0, 'max_range' => 100]]) !== false;

	return $valid ? $value : false;
}

/**
 * Accepts a duration such as 30m, 24h or 14d, or blank, as a setting.
 *
 * @param string $value The submitted value.
 *
 * @return string|false The value, or false to refuse it.
 */
function hmib_filter_duration(string $value): string|false {
	return hmib_duration_seconds($value) !== null ? trim($value) : false;
}

/**
 * Accepts a whole number, or blank, as a setting.
 *
 * @param string $value The submitted value.
 *
 * @return string|false The value, or false to refuse it.
 */
function hmib_filter_whole_number(string $value): string|false {
	return preg_match('/\A\d*\z/', $value) ? $value : false;
}

/**
 * Accepts email addresses separated by commas, or blank, as a setting.
 *
 * @param string $value The submitted value.
 *
 * @return string|false The value, or false to refuse it.
 */
function hmib_filter_emails(string $value): string|false {
	$emails = trim($value) === '' ? [] : array_map('trim', explode(',', $value));

	return $emails === array_filter($emails, fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false) ? implode(',', $emails) : false;
}

/**
 * A text setting for the memory conditions of watch rules.
 *
 * @param string       $name        The label.
 * @param string       $description The help text.
 * @param string       $default     The value when it was never saved.
 * @param string       $length      The most characters it takes.
 * @param int          $filter      The FILTER_ constant that checks a submitted value.
 * @param array|string $options     The options of that filter.
 *
 * @return array
 */
function hmib_process_setting(string $name, string $description, string $default, string $length, int $filter, array|string $options): array {
	return [
		'friendly_name' => $name,
		'description'   => $description,
		'method'        => 'textbox',
		'default'       => $default,
		'max_length'    => $length,
		'size'          => '5',
		'filter'        => $filter,
		'options'       => ['options' => $options]
	];
}

/**
 * Config_settings hook: registers this plugin's 'Host MIB' settings tab
 * and all of its configuration fields (poller enable/autodiscovery/
 * autopurge toggles, row-count/top-N display defaults, concurrency
 * limit, and per-table collection frequencies). Called by Cacti's
 * settings framework via the 'config_settings' hook.
 *
 * @return void
 *
 * @global array $tabs             Cacti's settings tabs registry;
 *                                 appended with this plugin's tab.
 * @global array $settings         Cacti's settings fields registry;
 *                                 appended with this plugin's fields.
 * @global array $hmib_frequencies Map of frequency (seconds) => display
 *                                 label, used as the option list for
 *                                 the frequency drop-downs.
 * @global array $item_rows        Cacti's standard row-count option
 *                                 list, used for the default row-count
 *                                 setting.
 */
function hmib_config_settings(): void {
	global $tabs, $settings, $hmib_frequencies, $item_rows;

	$tabs['hmib']     = __('Host MIB', 'hmib');
	$settings['hmib'] = [
		'hmib_header' => [
			'friendly_name' => __('Host MIB General Settings', 'hmib'),
			'method'        => 'spacer',
			],
		'hmib_enabled' => [
			'friendly_name' => __('Host MIB Poller Enabled', 'hmib'),
			'description'   => __('Check this box, if you want Host MIB polling to be enabled.  Otherwise, the poller will not function.', 'hmib'),
			'method'        => 'checkbox',
			'default'       => ''
			],
		'hmib_remote_collection' => [
			'friendly_name' => __('Remote Data Collectors Collect Their Own Devices', 'hmib'),
			'description'   => __('Each Remote Data Collector collects its own Devices, and keeps collecting and alerting through its own Alarm Manager when it cannot reach the main server. When unchecked, the main server collects every Device.', 'hmib'),
			'method'        => 'checkbox',
			'default'       => ''
			],
		'hmib_autodiscovery' => [
			'friendly_name' => __('Automatically Discover Cacti Devices', 'hmib'),
			'description'   => __('Do you wish to automatically scan for and add devices which support the Host Resource MIB from the Cacti host table?', 'hmib'),
			'method'        => 'checkbox',
			'default'       => 'on'
			],
		'hmib_autopurge' => [
			'friendly_name' => __('Automatically Purge Devices', 'hmib'),
			'description'   => __('Do you wish to automatically purge devices that are removed from the Cacti system?', 'hmib'),
			'method'        => 'checkbox',
			'default'       => 'on'
			],
		'hmib_history_retention_days' => [
			'friendly_name' => __('Process History Retention', 'hmib'),
			'description'   => __('How long should the Use History tab keep a process after it was last seen running?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '0',
			'array'         => [
				0   => __('Never Purge', 'hmib'),
				30  => __('%d Days', 30, 'hmib'),
				90  => __('%d Days', 90, 'hmib'),
				180 => __('%d Days', 180, 'hmib'),
				365 => __('%d Year', 1, 'hmib'),
				730 => __('%d Years', 2, 'hmib')]
			],
		'hmib_events_retention_days' => [
			'friendly_name' => __('Process Event Retention', 'hmib'),
			'description'   => __('How long should the Process Events tab keep the start, stop, restart and reboot events of a process?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '30',
			'array'         => [
				0   => __('Never Purge', 'hmib'),
				7   => __('%d Days', 7, 'hmib'),
				30  => __('%d Days', 30, 'hmib'),
				90  => __('%d Days', 90, 'hmib'),
				180 => __('%d Days', 180, 'hmib'),
				365 => __('%d Year', 1, 'hmib')]
			],
		'hmib_os_type_rows' => [
			'friendly_name' => __('Default Row Count', 'hmib'),
			'description'   => __('How many rows do you wish to see on the HMIB OS Type by default?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => $item_rows
			],
		'hmib_top_types' => [
			'friendly_name' => __('Default Top Host Types', 'hmib'),
			'description'   => __('How many processes do you wish to see on the HMIB Dashboard by default?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => [
				5  => __('%d Types', 5, 'hmib'),
				8  => __('%d Types', 8, 'hmib'),
				10 => __('%d Types', 10, 'hmib'),
				15 => __('%d Types', 15, 'hmib')]
			],
		'hmib_top_processes' => [
			'friendly_name' => __('Default Top Processes', 'hmib'),
			'description'   => __('How many processes do you wish to see on the HMIB Dashboard by default?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => [
				5  => __('%d Processes', 5, 'hmib'),
				10 => __('%d Processes', 10, 'hmib'),
				20 => __('%d Processes', 20, 'hmib'),
				30 => __('%d Processes', 30, 'hmib')]
			],
		'hmib_concurrent_processes' => [
			'friendly_name' => __('Maximum Concurrent Collectors', 'hmib'),
			'description'   => __('What is the maximum number of concurrent collector process that you want to run at one time?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => [
				1  => __('%d Process', 1, 'hmib'),
				2  => __('%d Processes', 2, 'hmib'),
				3  => __('%d Processes', 3, 'hmib'),
				4  => __('%d Processes', 4, 'hmib'),
				5  => __('%d Processes', 5, 'hmib'),
				10 => __('%d Processes', 10, 'hmib'),
				20 => __('%d Processes', 20, 'hmib'),
				30 => __('%d Processes', 30, 'hmib'),
				40 => __('%d Processes', 40, 'hmib'),
				50 => __('%d Processes', 50, 'hmib')]
			],
		'hmib_alert_header' => [
			'friendly_name' => __('Alerting', 'hmib'),
			'method'        => 'spacer',
			],
		'hmib_alert_email' => [
			'friendly_name' => __('Alert Email Addresses', 'hmib'),
			'description'   => __('Used only while the Alarm Manager plugin is not enabled: alarms are emailed to these addresses, separated by commas, with the mail settings of Cacti. Leave blank to send no email.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '',
			'max_length'    => '255',
			'size'          => '60',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_emails']
			],
		'hmib_alert_cpu_warning' => [
			'friendly_name' => __('CPU Warning Level (%)', 'hmib'),
			'description'   => __('CPU use at or above this percentage is a warning.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '70',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_cpu_critical' => [
			'friendly_name' => __('CPU Critical Level (%)', 'hmib'),
			'description'   => __('CPU use at or above this percentage is critical.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '90',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_memory_warning' => [
			'friendly_name' => __('Memory Warning Level (%)', 'hmib'),
			'description'   => __('Memory use at or above this percentage is a warning.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '70',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_memory_critical' => [
			'friendly_name' => __('Memory Critical Level (%)', 'hmib'),
			'description'   => __('Memory use at or above this percentage is critical.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '90',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_storage_warning' => [
			'friendly_name' => __('Storage Warning Level (%)', 'hmib'),
			'description'   => __('Storage use at or above this percentage is a warning.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '70',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_storage_critical' => [
			'friendly_name' => __('Storage Critical Level (%)', 'hmib'),
			'description'   => __('Storage use at or above this percentage is critical.', 'hmib') . ' ' . __('Leave blank or set to 0 to turn this level off.', 'hmib'),
			'method'        => 'textbox',
			'default'       => '90',
			'max_length'    => '5',
			'size'          => '5',
			'filter'        => FILTER_CALLBACK,
			'options'       => ['options' => 'hmib_filter_level']
			],
		'hmib_alert_storage_ignore' => [
			'friendly_name' => __('Ignored Storage Volumes', 'hmib'),
			'description'   => __('Regular expression, without delimiters, of storage volumes that are never alerted on. Leave empty to ignore none.', 'hmib'),
			'method'        => 'textbox',
			'default'       => HMIB_STORAGE_IGNORE_DEFAULT,
			'max_length'    => '255',
			'size'          => '60'
			],
		'hmib_alert_collection_failures' => [
			'friendly_name' => __('Collection Failures Before Alerting', 'hmib'),
			'description'   => __('How many collections in a row must fail before an alert is raised?', 'hmib'),
			'method'        => 'textbox',
			'default'       => '3',
			'max_length'    => '3',
			'size'          => '5',
			'filter'        => FILTER_VALIDATE_INT,
			'options'       => ['options' => ['min_range' => 1]]
			],
		'hmib_alert_process_growth_percent' => hmib_process_setting(__('Process Memory Growth (%)', 'hmib'), __('New watch rules start with this. The long-term growth of a process over the growth period that raises an alarm.', 'hmib'), '20', '5', FILTER_CALLBACK, 'hmib_filter_whole_number'),
		'hmib_alert_process_growth_min_mb' => hmib_process_setting(__('Process Memory Minimum Growth (MB)', 'hmib'), __('New watch rules start with this. Growth of fewer MB raises no alarm, whatever the percentage.', 'hmib'), '50', '8', FILTER_CALLBACK, 'hmib_filter_whole_number'),
		'hmib_alert_process_growth_period' => hmib_process_setting(__('Process Memory Growth Period', 'hmib'), __('New watch rules start with this. The time over which growth is measured, such as 14d. Use m for minutes, h for hours or d for days.', 'hmib'), '14d', '7', FILTER_CALLBACK, 'hmib_filter_duration'),
		'hmib_alert_process_warmup' => hmib_process_setting(__('Process Warm-up', 'hmib'), __('New watch rules start with this. The memory of a process is left out for this long after it starts, such as 24h.', 'hmib'), '24h', '7', FILTER_CALLBACK, 'hmib_filter_duration'),
		'hmib_alert_process_average' => hmib_process_setting(__('Process Memory Averaging Time', 'hmib'), __('Growth compares the average over this time at the start of the period with that at its end, such as 1d, which evens out a daily cycle. At most half the period is used.', 'hmib'), '1d', '7', FILTER_CALLBACK, 'hmib_filter_duration'),
		'hmib_alert_process_missed' => hmib_process_setting(__('Missed Process Collections Allowed', 'hmib'), __('After more missed collections in a row than this, the time a process has been over its limit starts again.', 'hmib'), '2', '3', FILTER_VALIDATE_INT, ['min_range' => 0, 'max_range' => 999]),
		'hmib_alert_process_clear' => hmib_process_setting(__('Process Memory Recovery Level (%)', 'hmib'), __('An open growth or sustained memory alarm recovers when the value is at or below this percentage of its limit, so that a value near the limit does not raise it again and again.', 'hmib'), '90', '3', FILTER_VALIDATE_INT, ['min_range' => 1, 'max_range' => 100]),
		'hmib_autodiscovery_header' => [
			'friendly_name' => __('Host Auto Discovery Frequency', 'hmib'),
			'method'        => 'spacer',
			],
		'hmib_autodiscovery_freq' => [
			'friendly_name' => __('Auto Discovery Frequency', 'hmib'),
			'description'   => __('How often do you want to look for new Cacti Devices?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '300',
			'array'         => $hmib_frequencies
			],
		'hmib_automation_header' => [
			'friendly_name' => __('Host Graph Automation', 'hmib'),
			'method'        => 'spacer',
			],
		'hmib_automation_frequency' => [
			'friendly_name' => __('Automatically Add New Graphs', 'hmib'),
			'description'   => __('How often do you want to check for new objects to graph?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '0',
			'array'         => [
				0  => __('Never', 'hmib'),
				1  => __('%d Hour', 1, 'hmib'),
				12 => __('%d Hours', 12, 'hmib'),
				24 => __('%d Day', 1, 'hmib'),
				48 => __('%d Days', 2, 'hmib')]
			],
		'hmib_frequencies' => [
			'friendly_name' => __('Host MIB Table Collection Frequencies', 'hmib'),
			'method'        => 'spacer',
			],
		'hmib_hrSWRun_freq' => [
			'friendly_name' => __('Running Programs Frequency', 'hmib'),
			'description'   => __('How often do you want to scan running software?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '300',
			'array'         => $hmib_frequencies
			],
		'hmib_hrSWRunPerf_freq' => [
			'friendly_name' => __('Running Programs CPU/Memory Frequency', 'hmib'),
			'description'   => __('How often do you want to scan running software for performance data?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '300',
			'array'         => $hmib_frequencies
			],
		'hmib_hrSWInstalled_freq' => [
			'friendly_name' => __('Installed Software Frequency', 'hmib'),
			'description'   => __('How often do you want to scan for installed software?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '86400',
			'array'         => $hmib_frequencies
			],
		'hmib_hrStorage_freq' => [
			'friendly_name' => __('Storage Frequency', 'hmib'),
			'description'   => __('How often do you want to scan for Storage performance data?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '3600',
			'array'         => $hmib_frequencies
			],
		'hmib_hrDevices_freq' => [
			'friendly_name' => __('Device Frequency', 'hmib'),
			'description'   => __('How often do you want to scan for Device performance data?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '3600',
			'array'         => $hmib_frequencies
			],
		'hmib_hrProcessor_freq' => [
			'friendly_name' => __('Processor Frequency', 'hmib'),
			'description'   => __('How often do you want to scan for Processor performance data?', 'hmib'),
			'method'        => 'drop_array',
			'default'       => '300',
			'array'         => $hmib_frequencies
			]
		];
}

/**
 * Config_arrays hook: initializes the plugin's collection-frequency
 * option list and the SNMP OID tree maps (hrSystem, hrSWRun,
 * hrSWRunPerf, hrSWInstalled, hrStorage, hrDevices, hrProcessor) used
 * by the poller collectors, surfaces any pending session message,
 * registers the HMIB console menu section and user-realm role
 * augmentations, and triggers a schema/hooks upgrade check. Called by
 * Cacti's plugin framework via the 'config_arrays' hook on every page
 * load.
 *
 * @return void
 *
 * @global array $menu             Cacti's admin menu registry;
 *                                given this plugin's HMIB section.
 * @global array $menu_glyphs      Cacti's admin menu icons; given the
 *                                icon of the HMIB section.
 * @global array $messages         Cacti's session-message display
 *                                registry.
 * @global array $hmib_frequencies Populated here with the map of
 *                                frequency (seconds) => display label.
 * @global array $hrSystem        Populated here with the hrSystem SNMP
 *                                OID tree map.
 * @global array $hrSWRun         Populated here with the hrSWRun SNMP
 *                                OID tree map.
 * @global array $hrSWRunPerf     Populated here with the hrSWRunPerf
 *                                SNMP OID tree map.
 * @global array $hrSWInstalled   Populated here with the hrSWInstalled
 *                                SNMP OID tree map.
 * @global array $hrStorage       Populated here with the hrStorage SNMP
 *                                OID tree map.
 * @global array $hrFS            Populated here with the hrFSTable SNMP
 *                                OID tree map.
 * @global array $hrDevices       Populated here with the hrDevices SNMP
 *                                OID tree map.
 * @global array $hrProcessor     Populated here with the hrProcessor
 *                                SNMP OID tree map.
 */
function hmib_config_arrays(): void {
	global $menu, $menu_glyphs, $messages, $hmib_frequencies;
	global $hrSystem, $hrSWRun, $hrSWRunPerf, $hrSWInstalled, $hrStorage, $hrFS, $hrDevices, $hrProcessor;

	$hmib_frequencies = [
		-1    => __('Disabled', 'hmib'),
		60    => __('%d Minute', 1, 'hmib'),
		300   => __('%d Minutes', 5, 'hmib'),
		600   => __('%d Minutes', 10, 'hmib'),
		1200  => __('%d Minutes', 20, 'hmib'),
		3600  => __('%d Hour', 1, 'hmib'),
		7200  => __('%d Hours', 2, 'hmib'),
		14400 => __('%d Hours', 4, 'hmib'),
		43200 => __('%d Hours', 12, 'hmib'),
		86400 => __('%d Day', 1, 'hmib')
	];

	$hrSystem = [
		'baseOID'        => '.1.3.6.1.2.1.25.1.',
		'uptime'         => '.1.3.6.1.2.1.25.1.1.0',
		'date'           => '.1.3.6.1.2.1.25.1.2.0',
		'initLoadDevice' => '.1.3.6.1.2.1.25.1.3.0',
		'initLoadParams' => '.1.3.6.1.2.1.25.1.4.0',
		'users'          => '.1.3.6.1.2.1.25.1.5.0',
		'processes'      => '.1.3.6.1.2.1.25.1.6.0',
		'maxProcesses'   => '.1.3.6.1.2.1.25.1.7.0',
		'hrMemorySize'   => '.1.3.6.1.2.1.25.2.2.0',
		'sysDescr'       => '.1.3.6.1.2.1.1.1.0',
		'sysObjectID'    => '.1.3.6.1.2.1.1.2.0',
		'sysUptime'      => '.1.3.6.1.2.1.1.3.0',
		'sysContact'     => '.1.3.6.1.2.1.1.4.0',
		'sysName'        => '.1.3.6.1.2.1.1.5.0',
		'sysLocation'    => '.1.3.6.1.2.1.1.6.0'
	];

	$hrSWRun = [
		'baseOID'    => '.1.3.6.1.2.1.25.4.2.1',
		'index'      => '.1.3.6.1.2.1.25.4.2.1.1',
		'name'       => '.1.3.6.1.2.1.25.4.2.1.2',
		'path'       => '.1.3.6.1.2.1.25.4.2.1.4',
		'parameters' => '.1.3.6.1.2.1.25.4.2.1.5',
		'type'       => '.1.3.6.1.2.1.25.4.2.1.6',
		'status'     => '.1.3.6.1.2.1.25.4.2.1.7'
	];

	$hrSWRunPerf = [
		'baseOID'    => '.1.3.6.1.2.1.25.5.1.1',
		'perfCPU'    => '.1.3.6.1.2.1.25.5.1.1.1',
		'perfMemory' => '.1.3.6.1.2.1.25.5.1.1.2'
	];

	$hrSWInstalled = [
		'baseOID' => '.1.3.6.1.2.1.25.6.3.1',
		'index'   => '.1.3.6.1.2.1.25.6.3.1.1',
		'name'    => '.1.3.6.1.2.1.25.6.3.1.2',
		'type'    => '.1.3.6.1.2.1.25.6.3.1.4',
		'date'    => '.1.3.6.1.2.1.25.6.3.1.5'
	];

	$hrStorage = [
		'baseOID'         => '.1.3.6.1.2.1.25.2.3',
		'index'           => '.1.3.6.1.2.1.25.2.3.1.1',
		'type'            => '.1.3.6.1.2.1.25.2.3.1.2',
		'description'     => '.1.3.6.1.2.1.25.2.3.1.3',
		'allocationUnits' => '.1.3.6.1.2.1.25.2.3.1.4',
		'size'            => '.1.3.6.1.2.1.25.2.3.1.5',
		'used'            => '.1.3.6.1.2.1.25.2.3.1.6',
		'failures'        => '.1.3.6.1.2.1.25.2.3.1.7'
	];

	// Walked with the storage. Bootable (.6) is left out: nothing shows it.
	$hrFS = [
		'baseOID'          => '.1.3.6.1.2.1.25.3.8.1',
		'index'            => '.1.3.6.1.2.1.25.3.8.1.1',
		'mountPoint'       => '.1.3.6.1.2.1.25.3.8.1.2',
		'remoteMountPoint' => '.1.3.6.1.2.1.25.3.8.1.3',
		'type'             => '.1.3.6.1.2.1.25.3.8.1.4',
		'access'           => '.1.3.6.1.2.1.25.3.8.1.5',
		'storageIndex'     => '.1.3.6.1.2.1.25.3.8.1.7',
	];

	$hrDevices = [
		'baseOID'         => '.1.3.6.1.2.1.25.3.2.1',
		'index'           => '.1.3.6.1.2.1.25.3.2.1.1',
		'type'            => '.1.3.6.1.2.1.25.3.2.1.2',
		'description'     => '.1.3.6.1.2.1.25.3.2.1.3',
		'status'          => '.1.3.6.1.2.1.25.3.2.1.5',
		'errors'          => '.1.3.6.1.2.1.25.3.2.1.6',
		// hrNetworkTable and hrDiskStorageTable, which share the device index
		'ifIndex'         => '.1.3.6.1.2.1.25.3.4.1.1',
		'diskMedia'       => '.1.3.6.1.2.1.25.3.6.1.2',
		'diskRemovable'   => '.1.3.6.1.2.1.25.3.6.1.3',
		'diskCapacity'    => '.1.3.6.1.2.1.25.3.6.1.4',
	];

	$hrProcessor = [
		'baseOID' => '.1.3.6.1.2.1.25.3.3.1',
		'load'    => '.1.3.6.1.2.1.25.3.3.1.2'
	];

	if (isset($_SESSION['hmib_message']) && $_SESSION['hmib_message'] != '') {
		$messages['hmib_message'] = ['message' => $_SESSION['hmib_message'], 'type' => 'info'];
	}

	// A console section of its own below Import/Export, like the syslog plugin's
	$sections = [];

	foreach ($menu ?? [] as $header => $items) {
		$sections[$header] = $items;

		if ($header == __('Import/Export')) {
			$sections[__('HMIB', 'hmib')] = [
				'plugins/hmib/hmib_types.php' => __('OS Types', 'hmib'),
				'plugins/hmib/hmib_watch.php' => __('Watch Lists', 'hmib')
			];
		}
	}

	$menu                            = $sections;
	$menu_glyphs[__('HMIB', 'hmib')] = 'fa fa-server';

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('Normal User'), ['hmib.php']);
		auth_augment_roles(__('General Administration'), ['hmib_types.php', 'hmib_watch.php']);
	}

	hmib_check_upgrade();
}

/**
 * Draw_navigation_text hook: registers the breadcrumb/navigation title
 * entries for this plugin's hmib.php and hmib_types.php pages and their
 * sub-views (including the Fleet Dashboard landing view
 * summary_dashboard and the per-device dashboard). Called by Cacti's
 * navigation framework via the 'draw_navigation_text' hook.
 *
 * @param array $nav The navigation entries array being built up.
 *
 * @return array The $nav array with this plugin's entries added.
 */
function hmib_draw_navigation_text($nav): array {
	$nav['hmib.php:summary_dashboard'] = ['title' => __('Host MIB Fleet Dashboard', 'hmib'), 'mapping' => '', 'url' => 'hmib.php', 'level' => '0'];
	$nav['hmib.php:summary']   = ['title' => __('Host MIB Inventory Summary', 'hmib'), 'mapping' => '', 'url' => 'hmib.php', 'level' => '0'];
	$nav['hmib.php:devices']   = ['title' => __('Host MIB Details', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:dashboard'] = ['title' => __('Host MIB Device Dashboard', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:storage']   = ['title' => __('Host MIB Storage', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:hardware']  = ['title' => __('Host MIB Hardware', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:running']   = ['title' => __('Host MIB Running Processes', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:history']   = ['title' => __('Host MIB Process Use History', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:events']    = ['title' => __('Host MIB Process Events', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:software']  = ['title' => __('Host MIB Software Inventory', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];
	$nav['hmib.php:graphs']    = ['title' => __('Host MIB Graphs', 'hmib'), 'mapping' => '', 'url' => '', 'level' => '0'];

	$nav['hmib_types.php:']        = ['title' => __('Host MIB OS Types', 'hmib'), 'mapping' => 'index.php:', 'url' => 'hmib_types.php', 'level' => '1'];
	$nav['hmib_types.php:actions'] = ['title' => __('Actions', 'hmib'), 'mapping' => 'index.php:,hmib_types.php:', 'url' => 'hmib_types.php', 'level' => '2'];
	$nav['hmib_types.php:edit']    = ['title' => __('(Edit)', 'hmib'), 'mapping' => 'index.php:,hmib_types.php:', 'url' => 'hmib_types.php', 'level' => '2'];
	$nav['hmib_types.php:import']  = ['title' => __('Import', 'hmib'), 'mapping' => 'index.php:,hmib_types.php:', 'url' => 'hmib_types.php', 'level' => '2'];


	$nav['hmib_watch.php:']        = ['title' => __('Host MIB Watch Lists', 'hmib'), 'mapping' => 'index.php:', 'url' => 'hmib_watch.php', 'level' => '1'];
	$nav['hmib_watch.php:actions'] = ['title' => __('Actions', 'hmib'), 'mapping' => 'index.php:,hmib_watch.php:', 'url' => 'hmib_watch.php', 'level' => '2'];
	$nav['hmib_watch.php:edit']    = ['title' => __('(Edit)', 'hmib'), 'mapping' => 'index.php:,hmib_watch.php:', 'url' => 'hmib_watch.php', 'level' => '2'];

	return $nav;
}

/**
 * Top_header_tabs/top_graph_header_tabs hook: prints the Host MIB tab
 * icon/link in Cacti's page header, using the 'down' (active) icon when
 * currently viewing hmib.php. Called by Cacti's header rendering via
 * the 'top_header_tabs'/'top_graph_header_tabs' hooks.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the tab's URL and image paths.
 */
function hmib_show_tab(): void {
	global $config;

	if (api_user_realm_auth('hmib.php')) {
		if (substr_count($_SERVER['REQUEST_URI'], 'hmib.php')) {
			print '<a href="' . $config['url_path'] . 'plugins/hmib/hmib.php"><img src="' . $config['url_path'] . 'plugins/hmib/images/tab_hmib_down.gif" alt="hmib"></a>';
		} else {
			print '<a href="' . $config['url_path'] . 'plugins/hmib/hmib.php"><img src="' . $config['url_path'] . 'plugins/hmib/images/tab_hmib.gif" alt="hmib"></a>';
		}
	}
}

/**
 * Data-provider hook returning a device's processor load value(s) for
 * use by Cacti's script server, either a single processor's load (by
 * index) or the average load across all processors (index 4000).
 * Called via the 'hmib_get_cpu' hook from script-server-backed data
 * queries/graph templates.
 *
 * @param array $host_index The script-server argument array containing
 *                          'host_id' and 'index'.
 *
 * @return array|string The unmodified $host_index array on a remote Data
 *                      Collector, when not called by the script server,
 *                      when the table doesn't exist or when it has no row
 *                      for the processor, otherwise the CPU load value.
 *
 * @global bool $called_by_script_server Whether this call originated
 *                                      from Cacti's script server;
 *                                      when false, $host_index is
 *                                      returned unmodified.
 */
function hmib_get_cpu(array $host_index): array|string {
	global $called_by_script_server;

	// A remote's local rows are only current while it is cut off; SNMP is always right there.
	if (!hmib_is_main() || !db_table_exists('plugin_hmib_hrProcessor')) {
		return $host_index;
	}

	$host_id = $host_index['host_id'];
	$index   = $host_index['index'];

	if (!$called_by_script_server) {
		return $host_index;
	} else {
		if ($index != 4000) {
			// A LIMIT offset cannot be bound; anything but a plain number was an SQL error before
			if (!ctype_digit((string) $index)) {
				return '0';
			}

			$value = db_fetch_cell_prepared('SELECT `load`
				FROM plugin_hmib_hrProcessor
				WHERE host_id = ?
				ORDER BY `index`
				LIMIT ' . (int) $index . ',1',
				[$host_id]);
		} else {
			$value = db_fetch_cell_prepared('SELECT AVG(`load`)
				FROM plugin_hmib_hrProcessor
				WHERE host_id = ?
				ORDER BY `index`',
				[$host_id]);
		}

		// No row: ss_host_cpu.php then asks the device over SNMP (Cacti issue 5282).
		return $value === false || $value === null ? $host_index : ($value ?: '0');
	}
}

/**
 * Data-provider hook returning the list of available processor indexes
 * for a device, plus a synthetic 'Total' (index 4000) entry for the
 * average-load option, for use by Cacti's script server when building
 * data query index selection lists. Called via the
 * 'hmib_get_cpu_indexes' hook.
 *
 * @param array $host_index The script-server argument array containing
 *                          'host_id'.
 *
 * @return array|mixed The unmodified $host_index argument on a remote Data
 *                     Collector or when the plugin_hmib_hrProcessor table
 *                     doesn't exist, otherwise an array of available processor
 *                     indexes plus the 'Total' entry.
 *
 * @global bool $called_by_script_server Reserved/declared for parity
 *                                      with hmib_get_cpu(); not used
 *                                      directly here.
 */
function hmib_get_cpu_indexes(array $host_index) {
	global $called_by_script_server;

	if (!hmib_is_main() || !db_table_exists('plugin_hmib_hrProcessor')) {
		return $host_index;
	}

	$host_id = $host_index['host_id'];
	$rarray  = [];

	$indexes = db_fetch_assoc_prepared('SELECT `index`
		FROM plugin_hmib_hrProcessor
		WHERE host_id = ?
		ORDER BY `index`',
		[$host_id]);

	if (cacti_sizeof($indexes)) {
		$i = 0;

		foreach ($indexes as $i) {
			$rarray[] = $i;
		}
	}

	$rarray[4000] = 'Total';

	return $rarray;
}

/**
 * Data-provider hook returning a device's storage size/used value
 * (handling signed 32-bit overflow wraparound per the Host Resources
 * MIB convention) for use by Cacti's script server. Called via the
 * 'hmib_get_disk' hook from script-server-backed data queries/graph
 * templates.
 *
 * @param array $host_index The script-server argument array containing
 *                          'host_id', 'index', and 'arg' ('total' for
 *                          size, otherwise used space).
 *
 * @return array|string The unmodified $host_index array on a remote Data
 *                      Collector, when not called by the script server,
 *                      when the table doesn't exist or when it has no row
 *                      for the volume, otherwise the requested storage value.
 *
 * @global bool $called_by_script_server Whether this call originated
 *                                      from Cacti's script server;
 *                                      when false, $host_index is
 *                                      returned unmodified.
 */
function hmib_get_disk(array $host_index): array|string {
	global $called_by_script_server;

	if (!hmib_is_main() || !db_table_exists('plugin_hmib_hrStorage')) {
		return $host_index;
	}

	$host_id = $host_index['host_id'];
	$index   = $host_index['index'];
	$arg     = $host_index['arg'];

	if (!$called_by_script_server) {
		return $host_index;
	} else {
		if ($arg == 'total') {
			$value = db_fetch_cell_prepared('SELECT IF(size >= 0, allocationUnits*size, allocationUnits*(ABS(size)+2147483647)) AS size
				FROM plugin_hmib_hrStorage
				WHERE host_id = ?
				AND `index` = ?',
				[$host_id, $index]);
		} else {
			$value = db_fetch_cell_prepared('SELECT IF(used >= 0, allocationUnits*used, allocationUnits*(ABS(used)+2147483647)) AS used
				FROM plugin_hmib_hrStorage
				WHERE host_id = ?
				AND `index` = ?',
				[$host_id, $index]);
		}

		// No row: ss_host_disk.php then asks the device over SNMP (Cacti issue 5282).
		return $value === false || $value === null ? $host_index : ($value ?: '0');
	}
}

/**
 * Replaces the outdated files that a package of templates/ put into Cacti's scripts
 * and resource directories with the fixed ones shipped there, and the earlier
 * fixed ones of HMIB_PACKAGE_SUPERSEDED. A file that is not exactly one of
 * those, such as one an administrator changed, is left alone.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the Cacti directory.
 */
function hmib_refresh_package_files(): void {
	global $config;

	foreach (HMIB_PACKAGE_OUTDATED as $name => $outdated) {
		$installed = $config['base_path'] . '/' . $name;

		$hash = is_file($installed) ? hash_file('sha256', $installed) : false;

		if ($hash === false || ($hash !== $outdated && !in_array($hash, HMIB_PACKAGE_SUPERSEDED[$name] ?? [], true))) {
			continue;
		}

		if (is_writable($installed) && copy(__DIR__ . '/templates/' . $name, $installed)) {
			cacti_log('NOTE: Replaced the outdated ' . $installed . ' with the fixed one of the plugin', false, 'HMIB');
		} elseif ($hash !== $outdated) {
			cacti_log('WARNING: ' . $installed . ' is an earlier version and not writable, copy plugins/hmib/templates/' . $name . ' over it', false, 'HMIB');
		} else {
			cacti_log('WARNING: ' . $installed . ' is outdated and not writable, copy plugins/hmib/templates/' . $name . ' over it: a process name reported by a Device can run SQL through the old scripts', false, 'HMIB');
		}
	}
}

/**
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function hmib_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/hmib';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: hmib manifest.json could not be parsed; skipping file prune', false, 'HMIB');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: hmib prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'HMIB');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: hmib prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'HMIB');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = hmib_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: hmib upgrade could not remove %s (check file/directory permissions)', $rel), false, 'HMIB');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: hmib upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'HMIB');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for hmib_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function hmib_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!hmib_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}

/**
 * Return the page timer Cacti's footer arms when no page refresh is set.
 *
 * @return array{seconds: int, page: string, logout: bool}
 */
function hmib_dashboard_core_timer(): array {
	global $config;

	// Mirrors include/global_session.php: remembered sessions, the guest user
	// and Basic authentication never time out, a console user's own auto
	// logout time applies, and otherwise the session lifetime.
	// hmibDashGuardPageTimer() restores it once the dashboard has left the
	// screen, so the dashboard's refresh cannot outlive it.

	$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
	$logout = $config['url_path'] . 'logout.php?action=timeout';

	if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
		$timer = $never;
	} elseif (read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)) {
		$timer = ['seconds' => (int) read_user_setting('user_auto_logout_time'), 'page' => $logout, 'logout' => true];
	} else {
		$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
	}

	$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

	if ($guest || read_config_option('auth_method') == 2) {
		$timer = $never;
	}

	return $timer;
}
