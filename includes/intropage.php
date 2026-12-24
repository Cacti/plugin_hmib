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
 * Intropage integration: every Fleet Dashboard card, and the open alarms, are
 * registered as Intropage panels. Intropage includes this file before it calls
 * hmib_intropage_update(), and setup.php includes it to register the panels
 * on install, keep them in sync from the poller and remove them on
 * uninstall. Every call into Intropage is guarded, so nothing changes when
 * Intropage is not installed.
 */

require_once(__DIR__ . '/permissions.php');
require_once(__DIR__ . '/summary.php');

/** The largest panel HTML stored; Intropage keeps it in a MySQL TEXT column. */
const HMIB_INTROPAGE_MAX_HTML = 60000;

/**
 * Shorten a (translated) text to the bytes an Intropage column holds without
 * splitting a multibyte character.
 *
 * @param string $text The text.
 * @param int    $max  The most bytes allowed.
 *
 * @return string
 */
function hmib_intropage_clip(string $text, int $max): string {
	return strlen($text) <= $max ? $text : mb_strcut($text, 0, $max, 'UTF-8');
}

/**
 * The type the panels declare for the site request variable: numeric_list
 * when the installed Intropage knows it, otherwise string, because older
 * Intropage releases reject a registration with an unknown type.
 *
 * @return string numeric_list or string.
 */
function hmib_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * The Intropage panel definitions: one per Fleet Dashboard card, and the alarms.
 *
 * @return array[] The registrations for intropage_register_panel().
 */
function hmib_intropage_panels(): array {
	$panels   = [];
	$var_type = hmib_intropage_site_var_type();

	$texts = [];

	foreach (hmib_summary_card_meta() as $key => $card) {
		$texts['hmib_fleet_' . $key] = [$card['title'], __('The %s card of the Host MIB Fleet Dashboard for the Devices you may see.', $card['title'], 'hmib')];
	}

	$texts['hmib_alarms'] = [__('Host MIB alarms', 'hmib'), __('The open Host MIB alarms of the Devices you may see.', 'hmib')];

	foreach ($texts as $panel_id => [$name, $description]) {
		$panels[] = [
			'panel_id'     => $panel_id,
			'plugin'       => 'hmib',
			'name'         => hmib_intropage_clip($name, 30),
			'description'  => hmib_intropage_clip($description, 200),
			'class'        => 'hmib',
			'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
			'width'        => 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'hmib_intropage_update',
			'include_file' => 'plugins/hmib/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => [
				['name' => 'site', 'type' => $var_type, 'required' => false, 'default' => '-1'],
			],
		];
	}

	return $panels;
}

/**
 * Register the panels with Intropage when they changed since the last sync,
 * or Intropage lost some of them, and withdraw the panels of cards that no
 * longer exist. Cheap when nothing changed, so the poller calls it every run.
 *
 * @param bool $force Register even when nothing changed.
 *
 * @return void
 */
function hmib_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = hmib_intropage_panels();
	$info       = function_exists('plugin_hmib_version') ? plugin_hmib_version() : [];
	$hash       = hash('sha256', json_encode($panels) . '|' . ($info['version'] ?? ''));
	$registered = function_exists('intropage_get_panel_registrations') ? intropage_get_panel_registrations('hmib') : [];
	$ids        = array_column($panels, 'panel_id');
	$current    = array_column($registered, 'panel_id');

	sort($ids);
	sort($current);

	// The same ids, not just the same count: a stale panel can stand in for a lost one.
	if (!$force && read_config_option('hmib_intropage_sync') === $hash && $current === $ids) {
		return;
	}

	$synced = true;

	foreach ($panels as $panel) {
		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$synced = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel['panel_id'] . ': ' . (is_array($result) ? implode(' ', $result) : 'unknown error'), false, 'HMIB');
		}
	}

	foreach ($registered as $row) {
		if (isset($row['panel_id']) && !in_array($row['panel_id'], $ids, true) && function_exists('intropage_unregister_panel')) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('hmib_intropage_sync', $hash);
	}
}

/**
 * Remove every panel of this plugin from Intropage and forget the last sync.
 *
 * @return void
 */
function hmib_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('hmib');
	}

	db_execute_prepared('DELETE FROM settings WHERE name = ?', ['hmib_intropage_sync']);
}

/**
 * The Intropage alarm colour for a Fleet Dashboard card severity.
 *
 * @param string $state The card severity (see hmib_summary_card_state()).
 *
 * @return string red, yellow, green or grey.
 */
function hmib_intropage_alarm(string $state): string {
	switch ($state) {
		case 'down':
		case 'crit':
		case 'error':
			return 'red';
		case 'recovering':
		case 'warn':
			return 'yellow';
		case 'up':
		case 'ok':
			return 'green';
	}

	return 'grey';
}

/**
 * The stylesheet link every panel starts with. The card bodies use the Card
 * API classes, which Intropage loads, plus hmib's own table classes
 * (hmibDashTable, hmibDashKv, hmibDashNum, hmibDashSortable) from
 * css/hmib.css, whose selectors are all scoped to hmib classes and ids.
 *
 * @return string The <link> tag, with the plugin version as a cache buster.
 */
function hmib_intropage_css_link(): string {
	global $config;

	$info = function_exists('plugin_hmib_version') ? plugin_hmib_version() : [];
	$href = ($config['url_path'] ?? '/') . 'plugins/hmib/css/hmib.css?v=' . rawurlencode((string) ($info['version'] ?? ''));

	return "<link rel='stylesheet' href='" . html_escape($href) . "'>";
}

/**
 * Keep a panel's HTML within what Intropage can store; a body that is too
 * large is replaced by a notice that links to the Fleet Dashboard.
 *
 * @param string $html    The card body.
 * @param int    $reserve Bytes kept free for what precedes the body.
 *
 * @return string The HTML to store.
 */
function hmib_intropage_fit(string $html, int $reserve = 0): string {
	global $config;

	if (strlen($html) <= HMIB_INTROPAGE_MAX_HTML - $reserve) {
		return $html;
	}

	return '<p class="ccEmpty">' . __esc('This card is too large to show here.', 'hmib')
		. ' <a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/hmib/hmib.php?action=summary_dashboard') . '">'
		. __esc('Open the Fleet Dashboard', 'hmib') . '</a></p>';
}

/**
 * The rows a panel may use, the way Intropage sizes its own panels: the
 * user's "Number of lines" for a normal panel, twice that for double and
 * three times for triple height.
 *
 * @param array $panel   The Intropage panel (its height).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return int The row budget.
 */
function hmib_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), $user_id) : 5;
}

/**
 * The body and colour of the alarms panel, for the permission user in effect:
 * red for any open critical or major alarm, yellow for any minor or warning
 * one, otherwise green.
 *
 * @param int[] $sites The Cacti sites to scope to; empty for all.
 * @param int   $lines The panel's row budget.
 *
 * @return array{data: string, alarm: string}
 */
function hmib_intropage_alarms_body(array $sites, int $lines): array {
	global $config;

	$params = [];
	$where  = hmib_summary_site_sql($sites, 'al.host_id', $params);
	// The header and the "+N more" line take a row each.
	$alarms = hmib_open_alarms($where, $params, max(1, $lines - 2));

	if (!cacti_sizeof($alarms['rows'])) {
		return ['data' => '<p class="ccEmpty">' . __esc('No open alarms', 'hmib') . '</p>', 'alarm' => 'green'];
	}

	$data = '';

	// The pills' styles: Cacti releases without the card widgets load none (see hmib.php).
	if (!file_exists(($config['base_path'] ?? '') . '/include/css/card-widgets.css')) {
		$info = function_exists('plugin_hmib_version') ? plugin_hmib_version() : [];
		$data = "<link rel='stylesheet' href='" . html_escape(($config['url_path'] ?? '/') . 'plugins/hmib/css/card-widgets.css?v=' . rawurlencode((string) ($info['version'] ?? ''))) . "'>";
	}

	$data .= '<table class="hmibDashTable"><thead><tr><th>' . __esc('Device', 'hmib') . '</th><th>' . __esc('Kind', 'hmib') . '</th><th>' . __esc('Severity', 'hmib') . '</th></tr></thead><tbody>';

	foreach ($alarms['rows'] as $row) {
		$data .= '<tr><td>' . html_escape($row['description']) . '</td>'
			. '<td title="' . html_escape($row['summary']) . '">' . html_escape(hmib_alarm_kind_label($row['kind'])) . '</td>'
			. '<td>' . hmib_alarm_severity_pill($row['severity']) . '</td></tr>';
	}

	$hidden = $alarms['total'] - cacti_sizeof($alarms['rows']);
	$link   = $hidden > 0 ? sprintf(__('+%s more', 'hmib'), number_format_i18n($hidden, 0)) : __('View alarms', 'hmib');

	$data .= '</tbody></table><div class="ccEmpty"><a class="linkEditMain" href="'
		. html_escape(($config['url_path'] ?? '/') . 'plugins/hmib/hmib.php?action=events&view=alarms&reset=1') . '">' . html_escape($link) . '</a></div>';

	// The rows are ordered by severity, so the first one decides.
	return ['data' => $data, 'alarm' => hmib_intropage_alarm(hmib_alarm_state($alarms['rows'][0]['severity']) ?: 'ok')];
}

/**
 * Intropage update function shared by every panel: renders the alarms panel or
 * the body of the panel's Fleet Dashboard card for the Devices $user_id may see in the
 * requested sites and saves it with the card's severity as the alarm. A
 * site-filtered render is saved too: Intropage marks it transient and keeps
 * it out of the shared stored row (Cacti/plugin_intropage#512).
 *
 * @param array $panel   The Intropage panel (panel_id, id and the request vars).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return void
 */
function hmib_intropage_update(array $panel, int $user_id): void {
	$panel_id = (string) ($panel['panel_id'] ?? '');
	$key      = strncmp($panel_id, 'hmib_fleet_', 11) === 0 ? substr($panel_id, 11) : '';
	$cards    = hmib_summary_card_meta();
	$sites    = hmib_summary_site_list($panel['vars']['site'] ?? '-1');

	$link = hmib_intropage_css_link();

	$panel['alarm'] = 'grey';

	$alarms = $panel_id === 'hmib_alarms';

	if (!$alarms && !isset($cards[$key])) {
		$panel['data'] = '<p class="ccEmpty">' . __esc('This Host MIB panel no longer exists.', 'hmib') . '</p>';
	} elseif (!hmib_user_realm_allowed($user_id)) {
		$panel['data'] = '<p class="ccEmpty">' . __esc('You do not have permission to view the Host MIB Fleet Dashboard.', 'hmib') . '</p>';
	} else {
		$previous = $GLOBALS['hmib_permission_user'] ?? null;

		hmib_set_permission_user($user_id);

		try {
			if ($alarms) {
				$body           = hmib_intropage_alarms_body($sites, hmib_intropage_lines($panel, $user_id));
				$panel['data']  = hmib_intropage_fit($body['data'], strlen($link));
				$panel['alarm'] = $body['alarm'];
			} else {
				$panel['data']  = hmib_intropage_fit(hmib_summary_card_body($key, -1, $sites, hmib_intropage_lines($panel, $user_id)), strlen($link));
				$panel['alarm'] = hmib_intropage_alarm(hmib_summary_card_state($key, -1, $sites));
			}
		} finally {
			hmib_set_permission_user($previous);
		}
	}

	$panel['data'] = $link . $panel['data'];

	save_panel_result($panel, $user_id);
}
