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
	'plugin_hmib_hrSWInstalled_events',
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
		hmib_test_sql("INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, previous, event) VALUES (?, ?, ?, 'upgraded')", array($id, $name . 'svc_2_amd64', $name . 'svc_1_amd64'));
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
})->with(array('events', 'stability', 'software'));

it('renders both Process Events views cleanly for an admin', function (string $view) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=' . $view . '&range=0&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('shownsvc');
	expect($page['text'])->toContain('hiddensvc');
})->with(array('events', 'stability', 'software'));

/** The page's text without the filter drop downs, which name every Device and OS type. */
function hmib_e2e_evt_results(string $query): string {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&reset=1&header=false&' . $query);

	hmib_e2e_assert_clean($page);

	return hmib_e2e_text(preg_replace('/<select.*?<\/select>/s', '', $page['body']));
}

it('filters the Process Events rows', function (string $query, array $shown) {
	hmib_test_sql('UPDATE host SET host_template_id = id - 9240 WHERE id IN (9311, 9312)');
	// 9312 is of no known OS type
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 0 WHERE host_id = 9312');
	hmib_fx_event(9311, 'oldsvc', 'stop', 10 * 86400);
	hmib_test_sql("INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, event, time) VALUES (9311, 'oldsvc_1_amd64', 'removed', NOW() - INTERVAL 10 DAY)");

	$text = hmib_e2e_evt_results($query);

	foreach (array('shownsvc', 'hiddensvc', 'oldsvc') as $name) {
		expect(str_contains($text, $name))->toBe(in_array($name, $shown, true), $name);
	}
})->with(array(
	'last 7 days'     => array('range=7', array('shownsvc', 'hiddensvc')),
	'all time'        => array('range=0', array('shownsvc', 'hiddensvc', 'oldsvc')),
	'template'        => array('range=7&template=71', array('shownsvc')),
	'Device'          => array('range=7&device=9312', array('hiddensvc')),
	'OS type'         => array('range=7&ostype=1', array('shownsvc')),
	'unknown OS type' => array('range=7&ostype=0', array('hiddensvc')),
	'process'         => array('range=0&process=oldsvc', array('oldsvc')),
	'event'           => array('range=0&event=stop', array('oldsvc')),
	'process search'  => array('range=0&filter=oldsv', array('oldsvc')),
	'Device search'   => array('range=0&filter=hidden-evt', array('hiddensvc')),
	'hostname search' => array('range=0&filter=host9312', array('hiddensvc')),
	'software, last 7 days'      => array('view=software&range=7', array('shownsvc', 'hiddensvc')),
	'software, all time'         => array('view=software&range=0', array('shownsvc', 'hiddensvc', 'oldsvc')),
	'software, Device'           => array('view=software&range=7&device=9312', array('hiddensvc')),
	'software, OS type'          => array('view=software&range=7&ostype=1', array('shownsvc')),
	'software, change'           => array('view=software&range=0&event=removed', array('oldsvc')),
	'software, a process event'  => array('view=software&range=0&event=stop&process=shownsvc', array('shownsvc', 'hiddensvc', 'oldsvc')),
	'software, package search'   => array('view=software&range=0&filter=oldsv', array('oldsvc')),
));

it('lists processes whose names differ in case only as two in the Stability view', function () {
	foreach (array('Agent', 'Agent', 'Agent', 'agent') as $i => $name) {
		hmib_fx_event(9311, $name, 'restart', 60 * ($i + 1));
	}

	$text = hmib_e2e_evt_results('range=0&view=stability&device=9311');

	expect($text)->toMatch('/\bAgent 3 0 0\b/')
		->toMatch('/\bagent 1 0 0\b/')
		->toContain('3 Events');
});

it('filters on a process name as it is, punctuation and all', function (string $name) {
	hmib_fx_event(9311, $name, 'restart');
	hmib_fx_event(9311, 'sd-pam', 'stop');

	$text = hmib_e2e_evt_results('range=0&view=events&process=' . rawurlencode($name));

	expect($text)->toContain($name);
	expect($text)->not->toContain('shownsvc');
})->with(array('(sd-pam)', 'c++', 'a,b=c'));

it('says that no Process Events were found', function (string $view) {
	expect(hmib_e2e_evt_results('view=' . $view . '&filter=nomatch'))->toContain('No Process Events Found')
		->toContain('Events are recorded for processes that run across at least two collections, from the second running-process collection after a Device is added.');
})->with(array('events', 'stability'));

it('says that no Software Changes were found', function () {
	expect(hmib_e2e_evt_results('view=software&filter=nomatch'))->toContain('No Software Changes Found')
		->toContain('Changes are recorded from the second installed-software collection of a Device.');
});

it('links a Process Events row to the Device only for a user who may edit Devices', function (string $view) {
	// Realm 3 is Cacti's Device management.
	$password = hmib_e2e_create_user('hmibe2eevtedit', array(102, 3));

	$GLOBALS['__hmib_e2e']['cookies']['edit'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2eevtedit', $password);

	$path = 'hmib.php?action=events&reset=1&header=false&device=9311&view=' . $view;
	$link = 'host.php?action=edit&amp;id=9311';

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], $path, 'edit');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain($link);

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], $path);

	hmib_e2e_assert_clean($page);
	// without the drop downs, which name every Device
	expect(hmib_e2e_text(preg_replace('/<select.*?<\/select>/s', '', $page['body'])))->toContain('shown-evt-host');
	expect($page['body'])->not->toContain($link);
})->with(array('events', 'stability', 'software'));

it('lists the events of the Device on its dashboard card', function () {
	hmib_fx_event(9311, '', 'reboot', 30);
	hmib_test_sql("UPDATE plugin_hmib_hrSWRun_events SET up_seconds = NULL WHERE event = 'reboot'");

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&reset=1&device=9311&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toMatch('/\(Device reboot\)Reboot-.*shownsvcRestart1h 0m/')->not->toContain('hiddensvc');
});

it('lists the software changes of the Device on its dashboard card', function () {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&reset=1&device=9311&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('Software Changes')->toMatch('/shownsvc_2_amd64Upgraded/')->not->toContain('hiddensvc');
});
