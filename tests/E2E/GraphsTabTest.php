<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end regression test for the Graphs tab filter lists. The tab caches
 * the Host MIB device and graph template ids in the session. With no Host MIB
 * device those lists are empty, which used to produce an invalid "IN ()" and
 * was cached for the rest of the session, so a device added later never
 * showed up. See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_GRAPHS_TABLES = array(
	'host',
	'graph_local',
	'host_template',
	'snmp_query',
	'graph_templates',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

// Log in again so each test starts with a session that has no cached lists.
beforeEach(fn () => hmib_e2e_test_start($this, HMIB_E2E_GRAPHS_TABLES, true));

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_GRAPHS_TABLES));

/** Load the Graphs tab with the admin user's session. */
function hmib_e2e_graphs_tab() {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=graphs&header=false');

	hmib_e2e_assert_clean($page);

	return $page;
}

/** What this test has written to cacti.log so far. */
function hmib_e2e_graphs_log() {
	clearstatcache();

	$log = hmib_e2e_root() . '/log/cacti.log';

	if (!file_exists($log)) {
		return '';
	}

	return (string) file_get_contents($log, false, null, $GLOBALS['__hmib_e2e_log_length'] ?? 0);
}

it('picks up the first Host MIB device in the same session', function () {
	$ids = hmib_fx_templates();

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');

	// A device with a users graph, but no Host MIB data yet: both lists are empty.
	hmib_fx_host(9301, 'graphs-host');
	hmib_test_sql('INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (701, 9301, 0, ?, ?)', array('', $ids['users_gt']));

	$option = "'" . $ids['users_gt'] . "'>users_gt</option>";
	$empty  = hmib_e2e_graphs_tab();

	expect($empty['body'])->not->toContain($option);
	expect(hmib_e2e_graphs_log())->not->toContain('SQL syntax');

	// The poller collects the device: the same session now offers its template.
	hmib_fx_system(9301, 1, 'Linux box', '.1.3.6');

	$found = hmib_e2e_graphs_tab();

	expect($found['body'])->toContain($option);
	expect(hmib_e2e_graphs_log())->not->toContain('SQL syntax');
});
