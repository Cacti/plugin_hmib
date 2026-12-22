<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for the Process Events tab: both views render cleanly and
 * honour Cacti's per-device permissions. See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_EVT_TABLES = array(
	'host',
	'user_auth_perms',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun_events',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_EVT_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');

	foreach (array(9311 => 'shown', 9312 => 'hidden') as $id => $name) {
		hmib_fx_host($id, $name . '-evt-host');
		hmib_fx_system_full($id, 1);
		hmib_fx_event($id, $name . 'svc', 'restart');
	}

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('graph_auth_method', '1'));

	$password = hmib_e2e_create_user('hmibe2eevt', array(102));
	$user_id  = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2eevt'))->fetchColumn();

	hmib_test_sql('UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = ?', array($user_id));
	hmib_test_sql('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, 9311, 3)', array($user_id));

	$GLOBALS['__hmib_e2e']['cookies']['evt'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2eevt', $password);
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_EVT_TABLES));

it('shows only permitted devices on the Process Events tab', function (string $view) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=' . $view . '&range=0&header=false', 'evt');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('shownsvc');
	expect($page['text'])->not->toContain('hiddensvc');
	expect($page['text'])->not->toContain('hidden-evt-host');
})->with(array('events', 'stability'));

it('renders both Process Events views cleanly for an admin', function (string $view) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=' . $view . '&range=0&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('shownsvc');
	expect($page['text'])->toContain('hiddensvc');
})->with(array('events', 'stability'));
