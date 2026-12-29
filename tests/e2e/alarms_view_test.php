<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for the alarm UI: the Alarms view of the Process Events tab,
 * the Device Dashboard card and the Alerting settings notes. See
 * tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_ALARM_TABLES = array(
	'host',
	'plugin_config',
	'user_auth_perms',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_alarms',
	'plugin_hmib_alarm_outbox',
	'plugin_hmib_watch',
	'snmp_query',
	'graph_local',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_ALARM_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');

	foreach (array(9311 => 'shown', 9312 => 'hidden', 9313 => 'quiet') as $id => $name) {
		hmib_fx_host($id, $name . '-alm-host');
		hmib_fx_system_full($id, 1);
	}
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_ALARM_TABLES));

it('lists open alarms first with delivery state', function () {
	$open = hmib_fx_alarm(9311, 'opensubj', array('summary' => "Process <b>x</b> missing", 'severity' => 'critical', 'value' => 0, 'threshold' => 1, 'suppressed' => 1, 'ago' => 7200));

	hmib_fx_outbox($open, 9311, 'pending');
	hmib_fx_outbox($open, 9311, 'delivered');
	hmib_fx_alarm(9311, 'donesubj', array('status' => 'cleared', 'sequence' => 2));
	hmib_fx_alarm(9311, 'oldsubj', array('status' => 'cleared', 'sequence' => 2, 'ago' => 8 * 86400));
	hmib_fx_alarm(9311, 'streaksubj', array('status' => 'cleared', 'severity' => '', 'sequence' => 0));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('opensubj')->toContain('donesubj');
	expect($page['text'])->not->toContain('oldsubj')->not->toContain('streaksubj');
	expect(strpos($page['text'], 'opensubj'))->toBeLessThan(strpos($page['text'], 'donesubj'));
	expect($page['text'])->toContain('Delivered')->toContain('Critical')->toContain('Recovered')->toContain('0 / 1');
	expect($page['body'])->not->toContain('<b>x</b>');
	// 'Suppressed' is also a column header, so look for the badge; the older outbox row must not win.
	expect($page['body'])->toContain('<span class="ccPill ccPill--none">Suppressed</span>');
	expect($page['text'])->not->toContain('Pending');

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&filter=nomatch&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('No Alarms Found');
});

it('links the alarm of a watch rule to the graphs of its process', function () {
	$query = hmib_fx_template_row('snmp_query', 'fbe8833aa1f246bdc868e0a6d524e209', 'device_apps_dq');
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, match_type) VALUES (900001, 'nginx', 'exact'), (900002, 'php*', 'wildcard')");
	hmib_test_sql("INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (801, 9311, $query, 'nginx', 0), (802, 9311, $query, 'php-fpm', 0), (803, 9312, $query, 'nginx', 0)");
	hmib_fx_alarm(9311, '900001', array('kind' => 'memory_growth', 'summary' => 'leaks'));
	hmib_fx_alarm(9311, '900002', array('kind' => 'process_missing'));
	hmib_fx_alarm(9313, '900009', array('kind' => 'memory_sustained'));
	hmib_fx_alarm(9313, '/var', array('kind' => 'storage'));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('Process Memory Growth')->toContain('leaks');
	preg_match_all('/graph_add=([0-9,]+)/', $page['body'], $links);
	sort($links[1]);
	expect($links[1])->toBe(array('801', '801,802'));
});

it('offers to clear and rebaseline an open smart memory alarm to who may manage watch lists', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, rapid_percent, rapid_time, baseline_percent, baseline_time, baseline_learn) VALUES (900001, 'nginx', 10, 3600, 20, 1800, 604800), (900002, 'java', 10, 3600, 0, 0, 0)");
	hmib_fx_alarm(9311, '900001', array('kind' => 'memory_baseline'));
	hmib_fx_alarm(9311, '900002', array('kind' => 'memory_rapid'));
	hmib_fx_alarm(9313, '900001', array('kind' => 'memory_rapid', 'status' => 'cleared'));
	hmib_fx_alarm(9313, '900009', array('kind' => 'memory_rapid'));
	hmib_fx_alarm(9313, '900001', array('kind' => 'memory_growth'));

	$links = function (string $role): array {
		$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false', $role);
		hmib_e2e_assert_clean($page);
		preg_match_all('/drp_action=(\d)&amp;rule_id=(\d+)&amp;host_id=(\d+)/', $page['body'], $found);
		sort($found[0]);

		return $found[0];
	};

	expect($links('admin'))->toBe(array('drp_action=4&amp;rule_id=900001&amp;host_id=9311', 'drp_action=6&amp;rule_id=900001&amp;host_id=9311', 'drp_action=6&amp;rule_id=900002&amp;host_id=9311'));
	expect($links('viewer'))->toBe(array());
});

it('hides alarms of devices the user cannot see', function () {
	hmib_fx_alarm(9311, 'shownsubj');
	hmib_fx_alarm(9312, 'hiddensubj');

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('graph_auth_method', '1'));

	$password = hmib_e2e_create_user('hmibe2ealm', array(102));
	$user_id  = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2ealm'))->fetchColumn();

	hmib_test_sql('UPDATE user_auth SET policy_graphs = 2, policy_hosts = 2, policy_graph_templates = 2 WHERE id = ?', array($user_id));
	hmib_test_sql('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, 9311, 3)', array($user_id));

	$GLOBALS['__hmib_e2e']['cookies']['alm'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2ealm', $password);

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false', 'alm');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('shownsubj');
	expect($page['text'])->not->toContain('hiddensubj')->not->toContain('hidden-alm-host');
});

it('filters the Alarms rows', function (string $query, string $shown, string $hidden) {
	hmib_test_sql('UPDATE host SET host_template_id = id - 9240 WHERE id IN (9311, 9312)');
	// 9312 is of no known OS type
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 0 WHERE host_id = 9312');
	hmib_fx_alarm(9311, 'firstsubj');
	hmib_fx_alarm(9312, 'secondsubj');

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false&' . $query);

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain($shown)->not->toContain($hidden);
})->with(array(
	'template'        => array('template=71', 'firstsubj', 'secondsubj'),
	'Device'          => array('device=9312', 'secondsubj', 'firstsubj'),
	'OS type'         => array('ostype=1', 'firstsubj', 'secondsubj'),
	'unknown OS type' => array('ostype=0', 'secondsubj', 'firstsubj'),
));

it('marks an occurrence, which was never open, as an event', function () {
	hmib_fx_alarm(9311, 'bootsubj', array('kind' => 'reboot', 'status' => 'cleared', 'episode' => 0));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=events&view=alarms&reset=1&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain('<span class="ccPill ccPill--none">Event</span>')->not->toContain('>Recovered<');
});

it('links an Alarms row to the Device only for a user who may edit Devices', function () {
	hmib_fx_alarm(9311, 'linksubj');

	// Realm 3 is Cacti's Device management.
	$password = hmib_e2e_create_user('hmibe2ealmedit', array(102, 3));

	$GLOBALS['__hmib_e2e']['cookies']['edit'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2ealmedit', $password);

	$path = 'hmib.php?action=events&view=alarms&reset=1&header=false';
	$link = 'host.php?action=edit&amp;id=9311';

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], $path, 'edit');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain($link);

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], $path);

	hmib_e2e_assert_clean($page);
	// without the drop downs, which name every Device
	expect(hmib_e2e_text(preg_replace('/<select.*?<\/select>/s', '', $page['body'])))->toContain('shown-alm-host');
	expect($page['body'])->not->toContain($link);
});

it('shows the dashboard card and its empty state', function () {
	for ($i = 1; $i <= 11; $i++) {
		hmib_fx_alarm(9311, 'cardsubj' . sprintf('%02d', $i), array('severity' => 'warning', 'ago' => $i * 60));
	}

	hmib_fx_alarm(9311, 'worstsubj', array('severity' => 'critical', 'ago' => 86400));
	hmib_fx_alarm(9311, 'closedsubj', array('status' => 'cleared'));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&reset=1&device=9311&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('Open Alarms')->toContain('worstsubj')->toContain('cardsubj09');
	expect($page['text'])->not->toContain('cardsubj10')->not->toContain('closedsubj')->not->toContain('No open alarms');

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&reset=1&device=9313&header=false');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('No open alarms');
});

it('draws the Host MIB settings tab without status text, whichever of thold, Alarm Manager and maint are enabled', function () {
	$user_id = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2eadmin'))->fetchColumn();

	// Realm 15 is Cacti's Settings page.
	hmib_test_sql('REPLACE INTO user_auth_realm (realm_id, user_id) VALUES (15, ?)', array($user_id));
	hmib_test_sql('DELETE FROM plugin_config WHERE directory IN (?, ?, ?)', array('thold', 'alarmmanager', 'maint'));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], '../../settings.php?tab=hmib&header=false');

	hmib_e2e_assert_clean($page);
	hmib_e2e_expect_no_alert_status($page);

	foreach (array('thold', 'alarmmanager', 'maint') as $plugin) {
		hmib_test_sql('INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES (?, ?, 1, ?, ?, ?)', array($plugin, $plugin, '', '', '1.0'));
	}

	// thold mode needs thold's 2.0 template API
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], '../../settings.php?tab=hmib&header=false');

	hmib_e2e_assert_clean($page);
	hmib_e2e_expect_no_alert_status($page);

	hmib_test_sql('UPDATE plugin_config SET version = ? WHERE directory = ?', array('2.1', 'thold'));
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], '../../settings.php?tab=hmib&header=false');

	hmib_e2e_assert_clean($page);
	hmib_e2e_expect_no_alert_status($page);
});

/**
 * Asserts the Alerting section has its fields and none of the status text it once had.
 *
 * @param array $page A page from hmib_e2e_get().
 *
 * @return void
 */
function hmib_e2e_expect_no_alert_status(array $page): void {
	expect($page['text'])->toContain('CPU Warning Level (%)')
		->not->toContain('handling threshold alerts')
		->not->toContain('Alarm Manager:')
		->not->toContain('maint:')
		->not->toContain('notify no one');
}
