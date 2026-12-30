<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for Cacti's per-device permissions on the Host MIB views:
 * a user whose Device policy allows only one of two Devices sees nothing of
 * the other on any tab or dashboard, a user allowed no Device sees no Device
 * data, and a user with the default policy still sees both. See
 * tests/support/e2e.php and tests/support/fixtures.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

// The pull request coverage jobs run the slow end-to-end files apart from the others.
pest()->group('slow');

const HMIB_E2E_PERM_TABLES = array(
	'host',
	'user_auth_perms',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrSWInstalled',
	'plugin_hmib_hrDevices',
	'plugin_hmib_hrStorage',
);

/** Everything of the hidden Device that a page could show. */
const HMIB_E2E_PERM_HIDDEN = array('zz-hidden-host', 'hiddenproc', 'hunter2', '/hiddenvol', 'hiddenhw', 'hiddensw');

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_PERM_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');

	foreach (array(9301 => 'shown', 9302 => 'hidden') as $id => $name) {
		hmib_fx_host($id, $id === 9301 ? 'shown-host' : 'zz-hidden-host');
		hmib_fx_system_full($id, 1);
		hmib_fx_process($id, 1, $name . 'proc', array('parameters' => $id === 9301 ? '--verbose' : '--password=hunter2', 'cpu' => 500, 'memory' => 1024));
		hmib_fx_history($id, $name . 'proc', 3600);
		hmib_fx_storage($id, 1, '/' . $name . 'vol', 1000, 500);
		hmib_fx_hw_device($id, 1, $name . 'hw');
		hmib_fx_software($id, 1, $name . 'sw');
	}

	// Cacti's permissive graph permission method, where an allowed Device
	// grants access on its own; the settings are restored by the suite.
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('graph_auth_method', '1'));

	// Default deny for graphs, Devices and templates: only 9301 is an
	// exception, so it is the one Device the restricted user may see.
	$GLOBALS['__hmib_e2e']['cookies']['restricted'] = hmib_perm_user('hmibe2erestricted', array(9301));
	$GLOBALS['__hmib_e2e']['cookies']['denied']     = hmib_perm_user('hmibe2edenied', array());

	// Default allow for Devices with 9302 as a deny exception: the policy Cacti
	// 1.2.x's get_simple_device_perms() mistakes for full access.
	$GLOBALS['__hmib_e2e']['cookies']['allowdeny'] = hmib_perm_user('hmibe2eallowdeny', array(9302), 1);
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_PERM_TABLES));

/**
 * Create a Host MIB viewer whose graph and template policies deny everything
 * and whose Device policy has the given Devices as exceptions, and log them in.
 *
 * @param string $username The user name.
 * @param int[]  $devices  The Devices that are exceptions to the Device policy.
 * @param int    $policy   The Device policy: 1 allow, 2 deny.
 *
 * @return array The session cookies.
 */
function hmib_perm_user($username, $devices, $policy = 2) {
	$password = hmib_e2e_create_user($username, array(102));
	$user_id  = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array($username))->fetchColumn();

	hmib_test_sql('UPDATE user_auth SET policy_graphs = 2, policy_hosts = ?, policy_graph_templates = 2 WHERE id = ?', array($policy, $user_id));

	foreach ($devices as $device) {
		hmib_test_sql('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, 3)', array($user_id, $device));
	}

	return hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], $username, $password);
}

/** POST to a hmib.php AJAX endpoint with a CSRF token from the same session. */
function hmib_perm_post($action, $fields, $role) {
	$context = $GLOBALS['__hmib_e2e'];
	$page    = hmib_e2e_http($context['server'], 'GET', 'plugins/hmib/hmib.php?action=devices', array(), $context['cookies'][$role]);

	$fields['__csrf_magic'] = hmib_e2e_token($page['body']);

	$response = hmib_e2e_http($context['server'], 'POST', 'plugins/hmib/hmib.php?action=' . $action, $fields, $context['cookies'][$role]);

	expect($response['status'])->toBe(200);

	return json_decode($response['body'], true);
}

it('shows a restricted user only the Devices Cacti allows on every tab', function (string $action, array $shown) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false', 'restricted');

	hmib_e2e_assert_clean($page);

	foreach ($shown as $needle) {
		expect($page['text'])->toContain($needle);
	}

	foreach (HMIB_E2E_PERM_HIDDEN as $needle) {
		expect($page['text'])->not->toContain($needle);
	}
})->with(array(
	'devices'    => array('devices', array('shown-host')),
	'processes'  => array('running', array('shownproc', '--verbose')),
	'history'    => array('history', array('shownproc')),
	'hardware'   => array('hardware', array('shownhw')),
	'storage'    => array('storage', array('/shownvol')),
	'software'   => array('software', array('shownsw')),
	'summary'    => array('summary', array('shownproc')),
	'graphs'     => array('graphs', array()),
	'fleet'      => array('summary_dashboard&ostype=-1', array()),
	'dashboard'  => array('dashboard&device=9301', array('shown-host', 'shownproc')),
));

it('hides a Device denied as an exception to a default allow policy', function (string $action, array $shown) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false', 'allowdeny');

	hmib_e2e_assert_clean($page);

	foreach ($shown as $needle) {
		expect($page['text'])->toContain($needle);
	}

	foreach (HMIB_E2E_PERM_HIDDEN as $needle) {
		expect($page['text'])->not->toContain($needle);
	}
})->with(array(
	'devices'   => array('devices', array('shown-host')),
	'processes' => array('running', array('shownproc', '--verbose')),
));

it('shows a user with the default policy every Device', function (string $action, array $shown) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false', 'viewer');

	hmib_e2e_assert_clean($page);

	foreach ($shown as $needle) {
		expect($page['text'])->toContain($needle);
	}
})->with(array(
	'devices'   => array('devices', array('shown-host', 'zz-hidden-host')),
	'processes' => array('running', array('shownproc', 'hiddenproc', 'hunter2')),
	'dashboard' => array('dashboard&device=9302', array('zz-hidden-host', 'hiddenproc')),
));

it('refuses the dashboard of a Device the user may not see', function () {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&header=false&device=9302', 'restricted');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('Open a device Dashboard from the Devices tab');

	foreach (HMIB_E2E_PERM_HIDDEN as $needle) {
		expect($page['text'])->not->toContain($needle);
	}

	$card = hmib_perm_post('dashboard_card', array('device' => 9302, 'card' => 'processes'), 'restricted');

	expect($card)->toBe(array('error' => 'No device selected.'));

	$status = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard_poll_status&device=9302&token=0123456789abcdef', 'restricted');

	expect(json_decode($status['body'], true))->toBe(array('error' => 'Invalid request. Please try again.'));
});

it('leaves the hidden Device out of the Fleet aggregates', function () {
	$overview = hmib_perm_post('summary_card', array('ostype' => -1, 'card' => 'overview'), 'restricted');
	$top      = hmib_perm_post('summary_card', array('ostype' => -1, 'card' => 'top_cpu'), 'restricted');
	$types    = hmib_perm_post('summary_card', array('ostype' => -1, 'card' => 'ostypes'), 'restricted');
	$storage  = hmib_perm_post('summary_card', array('ostype' => -1, 'card' => 'storage'), 'restricted');

	expect($overview['html'])->toMatch('/<span class="ccTileValue">1<\/span><span class="ccTileLabel">Devices<\/span>/');
	expect($top['html'])->toContain('shownproc');
	expect($top['html'])->not->toContain('hiddenproc');
	expect($types['html'])->toContain('<span class="hmibPieValue">1 (100%)</span>');
	expect($storage['html'])->toMatch('/Volumes<\/th><td>1</');
});

it('shows a user allowed no Device no Device data', function (string $action) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false', 'denied');

	hmib_e2e_assert_clean($page);

	foreach (array_merge(HMIB_E2E_PERM_HIDDEN, array('shown-host', 'shownproc')) as $needle) {
		expect($page['text'])->not->toContain($needle);
	}
})->with(array('devices', 'running', 'summary'));
