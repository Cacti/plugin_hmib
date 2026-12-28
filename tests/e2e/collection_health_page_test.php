<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for collection health and Poll Now on the pages: the
 * notice above the Device Dashboard, the reason an empty list gives, the
 * pages before the poller has created the status table, a card added since a
 * layout was saved, and the Poll Now endpoints. See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_HEALTH_TABLES = array(
	'host',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_collector_status',
	'snmp_query',
	'graph_local',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_HEALTH_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');
	hmib_fx_host(9201, 'health-host');
	hmib_fx_system(9201, 1, 'Linux box', '.1.3.6');

	// The system group answered; the process table came back empty.
	hmib_test_sql("INSERT INTO plugin_hmib_collector_status (host_id, collector, status, row_count, message, last_attempt, last_success)
		VALUES (9201, 'hrSystem', 'ok', 9, '', NOW(), NOW()), (9201, 'hrSWRun', 'empty', 0, '', NOW(), NULL)");
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_HEALTH_TABLES));

/** The Dashboard of the fixture device. */
function hmib_e2e_health_dashboard() {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&header=false&device=9201');

	hmib_e2e_assert_clean($page);

	return $page;
}

it('names the collectors that got no data above the Dashboard cards', function () {
	$page = hmib_e2e_health_dashboard();

	expect($page['text'])->toContain('No data was collected for: Running Processes.');
	expect($page['body'])->toContain('data-card="collection" data-severity="warn"');
});

it('explains an empty process list filtered to a device whose process collector got nothing', function () {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=9201&filter=');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('No Running Software Found');
	expect($page['text'])->toContain('SNMP view');
});

it('links a running process to its graphs on that Device', function () {
	$query = hmib_fx_template_row('snmp_query', 'fbe8833aa1f246bdc868e0a6d524e209', 'device_apps_dq');
	hmib_fx_process(9201, 1, 'nginx');
	hmib_fx_process(9201, 2, 'sshd');
	hmib_test_sql("INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (811, 9201, $query, 'nginx', 0), (812, 9202, $query, 'sshd', 0)");

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=9201&filter=');

	hmib_e2e_assert_clean($page);
	preg_match_all('/graph_add=([0-9,]+)/', $page['body'], $links);
	expect($links[1])->toBe(array('811'));
});

it('renders the Devices tab and the Dashboard before the poller has created the status table', function () {
	hmib_test_sql('RENAME TABLE plugin_hmib_collector_status TO hmib_e2e_hidden_collector_status');

	try {
		$devices   = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false&filter=');
		$dashboard = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&header=false&device=9201');
	} finally {
		hmib_test_sql('RENAME TABLE hmib_e2e_hidden_collector_status TO plugin_hmib_collector_status');
	}

	hmib_e2e_assert_clean($devices);
	hmib_e2e_assert_clean($dashboard);
	expect($devices['text'])->toContain('health-host');
	expect($dashboard['text'])->toContain('Collection health is recorded from the next Host MIB poller run.');
});

it('adds a card released since the layout was saved once, and keeps it removed after that', function () {
	$user = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2eadmin'))->fetchColumn();

	// A layout saved before layouts recorded the cards the user had seen.
	hmib_test_sql('REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)', array($user, 'hmib_dashboard_layout', json_encode(array('order' => array('system', 'cpu'), 'expanded' => array()))));

	try {
		expect(hmib_e2e_health_dashboard()['body'])->toContain('data-card="collection"');

		$saved = hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard_layout', array('layout' => json_encode(array('order' => array('system', 'cpu'), 'expanded' => array()))));

		expect(json_decode($saved['body'], true))->toBe(array('ok' => true));
		expect(hmib_e2e_health_dashboard()['body'])->not->toContain('data-card="collection"');
	} finally {
		hmib_test_sql('DELETE FROM settings_user WHERE user_id = ? AND name = ?', array($user, 'hmib_dashboard_layout'));
	}
});

it('answers the Poll Now requests with JSON', function () {
	$start  = hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard_poll', array('device' => '9999'));
	$status = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard_poll_status&device=9201&token=not-a-token');

	expect($start['status'])->toBe(200);
	expect(json_decode($start['body'], true))->toHaveKey('error');
	expect($status['status'])->toBe(200);
	expect(json_decode($status['body'], true))->toBe(array('error' => 'Invalid request. Please try again.'));
});
