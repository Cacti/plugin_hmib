<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests of the search of the Host MIB lists: what each finds, how
 * long a search is kept, and that none shows a Device the user may not see.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_SEARCH_TABLES = array(
	'host',
	'user_auth_perms',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrSWRun_events',
	'plugin_hmib_hrSWInstalled',
	'plugin_hmib_hrSWInstalled_events',
	'plugin_hmib_hrDevices',
	'plugin_hmib_hrStorage',
	'plugin_hmib_alarms',
	'plugin_hmib_searches',
	'settings_user',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_SEARCH_TABLES, true);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');

	foreach (array(9001 => 'alpha', 9002 => 'beta') as $id => $name) {
		hmib_fx_host($id, $name . '-host');
		hmib_fx_system($id, 1, 'Linux box', '.1.3.6');
		hmib_fx_process($id, 1, $name . 'proc');
		hmib_fx_history($id, $name . 'proc', 3600);
		hmib_fx_storage($id, 1, '/' . $name . 'vol', 1000, $id == 9001 ? 900 : 100);
		hmib_fx_hw_device($id, 1, $name . 'hw');
		hmib_fx_software($id, 1, $name . 'pkg');
		hmib_fx_event($id, $name . 'proc', 'stop', $id == 9001 ? 60 : 864000);
		hmib_fx_alarm($id, $name . 'proc');
		hmib_test_sql("INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, event) VALUES (?, ?, 'installed')", array($id, $name . 'pkg'));
	}
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_SEARCH_TABLES));

/** A filter document; a row is [field, operator, value, join]. */
function hmib_e2e_query(array $rows): string {
	return (string) json_encode(array('version' => 1, 'conditions' => array_map(fn ($row) => array('join' => $row[3] ?? 'AND', 'negative' => false, 'field' => $row[0], 'operator' => $row[1], 'value' => $row[2]), $rows)));
}

/** A list page, searched as the builder does; null for the search it has. */
function hmib_e2e_find(string $action, ?array $rows, string $extra = '', string $role = 'admin'): array {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false' . ($rows === null ? '' : '&query=' . rawurlencode(hmib_e2e_query($rows))) . $extra, $role);

	hmib_e2e_assert_clean($page);

	return $page;
}

/** The rows of a page: its text after the search. */
function hmib_e2e_rows(array $page): string {
	return hmib_e2e_text(substr($page['body'], (int) strpos($page['body'], "id='search_clear'")));
}

it('lists only what the search finds', function (string $action, array $row, string $extra = '') {
	$rows = hmib_e2e_rows(hmib_e2e_find($action, array($row), $extra));

	expect($rows)->toContain('alpha-host');
	expect($rows)->not->toContain('beta-host');
})->with(array(
	'devices'          => array('devices', array('process', '=', 'alphaproc')),
	'storage'          => array('storage', array('used_pct', '>', '80')),
	'hardware'         => array('hardware', array('hardware', 'begins', 'alpha')),
	'running'          => array('running', array('process', 'ends', 'phaproc')),
	'history'          => array('history', array('process', 'contains', 'alpha')),
	'events'           => array('events', array('time', 'last', '86400'), '&view=events'),
	'stability'        => array('events', array('device', '=', 'alpha-host'), '&view=stability'),
	'software changes' => array('events', array('package', '=', 'alphapkg'), '&view=software'),
	'alarms'           => array('events', array('subject', '=', 'alphaproc'), '&view=alarms'),
	'software'         => array('software', array('package', '!=', 'betapkg')),
));

it('keeps the search while paging and sorting, until Clear', function () {
	hmib_fx_bulk_processes(9001, 25);

	$first = hmib_e2e_find('running', array(array('process', 'begins', 'proc')), '&rows=10');
	$next  = hmib_e2e_find('running', null, '&page=3');
	$sort  = hmib_e2e_find('running', null, '&sort_column=hrswr.name&sort_direction=ASC');
	$other = hmib_e2e_find('running', array(array('process', '=', 'proc7')));
	$clear = hmib_e2e_find('running', null, '&clear=true');

	expect(substr_count($first['body'], 'alpha-host'))->toBe(10);
	expect(substr_count($next['body'], 'alpha-host'))->toBe(5);
	expect(hmib_e2e_conditions($sort))->toBe(array(array('process', 'begins', 'proc')));
	// A new search starts on the first page, or its one row would not show.
	expect(substr_count($other['body'], 'alpha-host'))->toBe(1);
	expect(hmib_e2e_conditions($clear))->toBe(array());
	expect(hmib_e2e_rows($clear))->toContain('beta-host');
});

it('takes the search of a link over the one it had', function () {
	hmib_e2e_find('running', array(array('process', '=', 'betaproc')));

	$page = hmib_e2e_find('running', null, '&device=9001');

	expect(hmib_e2e_conditions($page))->toBe(array(array('device_id', '=', '9001')));
	expect(hmib_e2e_rows($page))->toContain('alpha-host');
});

it('starts the Process Events with the last week, and keeps the search in a view that has its fields', function () {
	expect(hmib_e2e_conditions(hmib_e2e_find('events', null, '&view=events')))->toBe(array(array('time', 'last', '604800')));

	hmib_e2e_find('events', array(array('process', '=', 'betaproc')), '&view=events');

	expect(hmib_e2e_rows(hmib_e2e_find('events', null, '&view=stability')))->toContain('beta-host')->not->toContain('alpha-host');
	// The alarms have no process: they start with their own search.
	expect(hmib_e2e_conditions(hmib_e2e_find('events', null, '&view=alarms')))->toBe(array());
	expect(hmib_e2e_conditions(hmib_e2e_find('events', null, '&view=software')))->toBe(array(array('time', 'last', '604800')));
});

it('lists nothing and says so when the search is not valid', function (string $query) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false&' . $query);

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('This search is not valid, so nothing is listed.');
	expect($page['text'])->toContain('No Devices Found');
	expect($page['text'])->not->toContain('alpha-host');
	expect(hmib_e2e_rows(hmib_e2e_find('devices', null, '&clear=true')))->toContain('alpha-host');
})->with(array('no JSON' => 'query=x', 'array' => 'query[]=x', 'unknown field' => 'query=' . '%7B%22version%22%3A1%2C%22conditions%22%3A%5B%7B%22field%22%3A%22password%22%2C%22operator%22%3A%22%3D%22%2C%22value%22%3A%22x%22%7D%5D%7D'));

it('shows kernel threads for a search on the process', function () {
	hmib_fx_process(9001, 5, 'kworker');
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET type = 2 WHERE name = ?', array('kworker'));

	expect(hmib_e2e_rows(hmib_e2e_find('running', array(array('device', 'contains', 'alpha')))))->not->toContain('kworker');
	expect(hmib_e2e_rows(hmib_e2e_find('running', array(array('process', 'contains', 'kwork')))))->toContain('kworker');
	expect(hmib_e2e_rows(hmib_e2e_find('running', array(array('device', 'contains', 'alpha')), '&kernel=1')))->toContain('kworker');
});

it('prints a search as data, never as HTML', function () {
	$page = hmib_e2e_find('running', array(array('process', 'contains', '\'"><script>alert(1)</script>')));

	expect($page['body'])->not->toContain('<script>alert(1)');
	expect(hmib_e2e_conditions($page))->toBe(array(array('process', 'contains', '\'"><script>alert(1)</script>')));
});

it('shows a restricted user no other Device, whatever the search or suggestion', function (string $action, string $extra = '') {
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('graph_auth_method', '1'));

	$password = hmib_e2e_create_user('hmibe2esearch', array(102));
	$user_id  = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2esearch'))->fetchColumn();

	hmib_test_sql('UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = ?', array($user_id));
	hmib_test_sql('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, 9001, 3)', array($user_id));

	$GLOBALS['__hmib_e2e']['cookies']['search'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2esearch', $password);

	$rows = hmib_e2e_rows(hmib_e2e_find($action, array(array('device_id', '=', '9001'), array('device_id', '=', '9002', 'OR'), array('device', 'contains', 'beta', 'OR')), $extra, 'search'));

	expect($rows)->toContain('alpha-host');
	expect($rows)->not->toContain('beta');

	$suggest = fn (string $field): array => json_decode(hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=search_values&view=running&term=&field=' . $field, 'search')['body'], true);

	expect($suggest('device'))->toBe(array(array('value' => 'alpha-host', 'label' => 'alpha-host')));
	expect($suggest('process'))->toBe(array(array('value' => 'alphaproc', 'label' => 'alphaproc')));
})->with(array(
	array('devices'), array('storage'), array('hardware'), array('running'), array('history'), array('software'),
	array('events', '&view=events'), array('events', '&view=stability'), array('events', '&view=software'), array('events', '&view=alarms'),
));

it('saves, starts with and deletes a search', function () {
	$post  = fn (array $fields, string $role = 'admin', bool $token = true) => json_decode(hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false', $fields, $role, array(), $token)['body'], true);
	$query = hmib_e2e_query(array(array('device', '=', 'beta-host')));
	$save  = array('action' => 'search_save', 'view' => 'devices', 'name' => ' Mine <b> ', 'query' => $query, 'global' => 'on', 'default' => 'on');

	expect($post($save))->toBe(array('ok' => true));

	// Clear goes to the default; a link still beats it.
	$page = hmib_e2e_find('devices', null, '&clear=true');

	expect(hmib_e2e_rows($page))->toContain('beta-host')->not->toContain('alpha-host');
	expect($page['body'])->toMatch("/<optgroup label='Global Searches'><option value='\\d+' selected>Mine &lt;b&gt;<\\/option>/");
	expect(hmib_e2e_rows(hmib_e2e_find('devices', null, '&reset=1&device=9001')))->toContain('alpha-host')->not->toContain('beta-host');
	expect(hmib_e2e_rows(hmib_e2e_find('devices', null, '&query=')))->toContain('alpha-host')->toContain('beta-host');

	// Another user sees it, but may not change it, and has their own default.
	$other = hmib_e2e_find('devices', null, '', 'viewer');
	$id    = array_key_first(hmib_e2e_search($other)['saved']);

	expect(hmib_e2e_search($other)['admin'])->toBeFalse();
	expect(hmib_e2e_conditions($other))->toBe(array());
	expect($post(array('action' => 'search_delete', 'id' => $id), 'viewer'))->toHaveKey('error');
	expect($post($save, 'viewer'))->toHaveKey('error');

	expect($post(array('action' => 'search_delete', 'id' => $id)))->toBe(array('ok' => true));
	expect(hmib_e2e_search(hmib_e2e_find('devices', null, '&clear=true')))->toMatchArray(array('saved' => array(), 'query' => ''));
});

it('changes the saved searches by POST only', function () {
	$answer = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=search_save&view=devices&name=x&query=');

	expect(json_decode($answer['body'], true))->toHaveKey('error');
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_searches')->fetchColumn())->toBe(0);
});

it('starts each list on its main field', function (string $action, string $field) {
	expect(array_key_first(hmib_e2e_search(hmib_e2e_find($action, null))['fields']))->toBe($field);
})->with(array(
	array('devices', 'device'),
	array('storage', 'volume'),
	array('hardware', 'hardware'),
	array('running', 'process'),
	array('history', 'process'),
	array('events', 'process'),
	array('events&view=alarms', 'subject'),
	array('events&view=software', 'package'),
	array('software', 'package'),
));

it('finds a process of a Device with two conditions', function () {
	$both = hmib_e2e_rows(hmib_e2e_find('running', array(array('process', 'contains', 'proc'), array('device', 'contains', 'alpha'))));

	expect($both)->toContain('alphaproc')->not->toContain('betaproc');
});

it('looks for the text of an old link in the Device and the main field', function (string $filter) {
	$rows = hmib_e2e_rows(hmib_e2e_find('running', null, '&filter=' . $filter));

	expect($rows)->toContain('alphaproc')->not->toContain('betaproc');
})->with(array('alpha-host', 'alphaproc'));

it('looks for what means All elsewhere as the text of an old link', function (string $filter) {
	expect(hmib_e2e_rows(hmib_e2e_find('running', null, '&filter=' . $filter)))->not->toContain('alphaproc')->not->toContain('betaproc');
})->with(array('-1', 'undefined'));

it('starts another search of the Process Events on the first page', function () {
	for ($i = 0; $i < 12; $i++) {
		hmib_fx_event(9001, 'other' . $i, 'stop', 60);
	}

	expect(hmib_e2e_rows(hmib_e2e_find('events', null, '&view=events&rows=10&page=2')))->toContain('alpha-host');
	expect(hmib_e2e_rows(hmib_e2e_find('events', null, '&view=events&process=alphaproc')))->toContain('alphaproc');

	// It stays there, also once the list is sorted.
	hmib_e2e_find('events', null, '&view=events&reset=1&page=2');
	hmib_e2e_find('events', null, '&view=events&process=alphaproc');
	expect(hmib_e2e_rows(hmib_e2e_find('events', null, '&sort_column=time&sort_direction=ASC')))->toContain('alphaproc');
	expect(hmib_e2e_rows(hmib_e2e_find('events', array(array('device', '=', 'alpha-host')), '&rows=10&page=2')))->toContain('alpha-host');
});

it('keeps the saved search that was chosen among those that are alike', function () {
	$query = hmib_e2e_query(array(array('device', '=', 'beta-host')));

	hmib_test_sql("INSERT INTO plugin_hmib_searches (id, user_id, view, name, query, is_global) VALUES (71, 0, 'devices', 'A', ?, 'on'), (72, 0, 'devices', 'B', ?, 'on')", array($query, $query));

	$chosen = fn (string $extra) => preg_match("/<option value='(\\d+)' selected>[AB]</", hmib_e2e_find('devices', array(array('device', '=', 'beta-host')), $extra)['body'], $match) ? $match[1] : '';

	expect($chosen(''))->toBe('71');
	expect($chosen('&saved=72'))->toBe('72');
	expect($chosen(''))->toBe('72');

	// The search that is just saved is the chosen one.
	hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false', array('action' => 'search_save', 'view' => 'devices', 'name' => 'A', 'query' => $query, 'global' => 'on', 'default' => ''), 'admin');
	expect($chosen(''))->toBe('71');

	// Clear goes to the default search, and so chooses it.
	hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false', array('action' => 'search_save', 'view' => 'devices', 'name' => 'B', 'query' => $query, 'global' => 'on', 'default' => 'on'), 'admin');
	expect($chosen('&saved=71'))->toBe('71');
	hmib_e2e_find('devices', null, '&clear=true');
	expect($chosen(''))->toBe('72');
});
