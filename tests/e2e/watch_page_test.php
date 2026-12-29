<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for hmib_watch.php: creating, editing, disabling and
 * deleting watch rules, input validation and access. See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_WATCH_TABLES = array(
	'host',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_watch',
	'plugin_hmib_watch_memory',
	'plugin_hmib_watch_history',
	'plugin_hmib_watch_breaches',
	'plugin_hmib_alarms',
	'plugin_hmib_alarm_outbox',
);

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	if (hmib_e2e_unavailable() === null) {
		// An install made before this page existed, as an upgrade would leave it.
		$restore = $GLOBALS['config'];

		// creating the plugin tables include_once()s core's lib/database.php
		$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

		if (!is_dir($stub)) {
			mkdir($stub, 0777, true);
		}

		file_put_contents($stub . '/database.php', "<?php\n");

		$GLOBALS['config']['library_path'] = $stub;
		hmib_test_create_plugin_tables();
		$GLOBALS['config'] = $restore;
		$GLOBALS['__hmib_realm'] = hmib_test_sql("SELECT id, file FROM plugin_realms WHERE plugin = 'hmib' AND FIND_IN_SET('hmib_types.php', file) > 0")->fetch(PDO::FETCH_NUM);
		hmib_test_sql("UPDATE plugin_realms SET file = 'hmib_types.php,hmib_watch.php' WHERE plugin = 'hmib' AND file = 'hmib_types.php'");
	}

	hmib_e2e_suite_open();
});

afterAll(function () {
	hmib_e2e_suite_close();

	if (!empty($GLOBALS['__hmib_realm'])) {
		hmib_test_sql('UPDATE plugin_realms SET file = ? WHERE id = ?', array($GLOBALS['__hmib_realm'][1], $GLOBALS['__hmib_realm'][0]));
		unset($GLOBALS['__hmib_realm']);
	}
});

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_WATCH_TABLES, true);
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_WATCH_TABLES));

function hmib_e2e_watch_rules(): array {
	return hmib_test_sql('SELECT * FROM plugin_hmib_watch ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function hmib_e2e_watch_save(array $fields, string $role = 'admin', bool $token = true) {
	// a test that fills in a memory field means to watch memory
	$fields += array('memory' => array_intersect(array('memory_warmup', 'growth_percent', 'sustained_mb', 'repeated_mb'), array_keys($fields)) ? 'on' : '');
	$fields += array('action' => 'save', 'save_component_watch' => '1', 'id' => '0', 'name' => 'nginx', 'match_type' => 'exact',
		'host_type_id' => '0', 'host_id' => '0', 'min_count' => '1', 'severity' => 'major', 'enabled' => 'on', 'notify' => 'on', 'email' => '', 'description' => '',
		'memory_measure' => 'largest', 'memory_warmup' => '', 'growth_percent' => '', 'growth_min_mb' => '', 'growth_period' => '', 'growth_severity' => 'warning',
		'sustained_mb' => '', 'sustained_time' => '', 'sustained_severity' => 'major', 'repeated_mb' => '', 'repeated_count' => '', 'repeated_window' => '', 'repeated_severity' => 'minor');

	return hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib_watch.php', $fields, $role, array(), $token);
}

function hmib_e2e_watch_action(int $action, int $id, string $role = 'admin') {
	return hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib_watch.php', array('action' => 'actions', 'drp_action' => (string) $action, 'selected_items' => serialize(array((string) $id))), $role);
}

function hmib_e2e_watch_page(string $path = 'hmib_watch.php?header=false&filter=') {
	return hmib_e2e_get($GLOBALS['__hmib_e2e'], $path);
}

function hmib_e2e_watch_alarm(int $rule_id) {
	hmib_test_sql("INSERT INTO plugin_hmib_alarms (alarm_key, host_id, kind, subject, status, severity, episode, sequence)
		VALUES (?, 9001, 'process_missing', ?, 'raised', 'major', 1, 1)", array('hmib:9001:process_missing:' . $rule_id, (string) $rule_id));
}

function hmib_e2e_watch_alarm_status(): string {
	return (string) hmib_test_sql('SELECT status FROM plugin_hmib_alarms')->fetchColumn();
}

it('creates, edits, disables and deletes a watch rule', function () {
	hmib_fx_host(9001, '<b>web</b>');
	hmib_fx_type(20, '.1.3.5', 'Linux', '<i>Linux</i>', '1');

	expect(hmib_e2e_watch_save(array('name' => 'ng<in>x', 'host_id' => '9001', 'host_type_id' => '20', 'min_count' => '2'))['status'])->toBe(302);

	$rules = hmib_e2e_watch_rules();
	expect($rules)->toHaveCount(1);
	expect(array($rules[0]['name'], (int) $rules[0]['host_id'], (int) $rules[0]['host_type_id'], (int) $rules[0]['min_count'], $rules[0]['enabled']))
		->toBe(array('ng<in>x', 9001, 20, 2, 'on'));

	$id   = (int) $rules[0]['id'];
	$list = hmib_e2e_watch_page();
	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=' . $id);

	hmib_e2e_assert_clean($list);
	hmib_e2e_assert_clean($edit);
	expect($list['text'])->toContain('ng<in>x');

	foreach (array('<b>web</b>', '<i>Linux</i>', 'ng<in>x') as $raw) {
		expect($list['body'])->not->toContain($raw);
		expect($edit['body'])->not->toContain($raw);
	}

	hmib_e2e_watch_save(array('id' => (string) $id, 'name' => 'java*', 'match_type' => 'wildcard', 'severity' => 'critical'));

	$rules = hmib_e2e_watch_rules();
	expect($rules)->toHaveCount(1);
	expect(array($rules[0]['name'], $rules[0]['match_type'], $rules[0]['severity']))->toBe(array('java*', 'wildcard', 'critical'));

	hmib_e2e_watch_alarm($id);
	hmib_e2e_watch_action(3, $id);
	expect(hmib_e2e_watch_rules()[0]['enabled'])->toBe('');
	expect(hmib_e2e_watch_alarm_status())->toBe('cleared');

	// A disabled rule must not come up checked in its edit form.
	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=' . $id)['body'])->not->toContain("name='enabled' checked");

	hmib_e2e_watch_action(2, $id);
	expect(hmib_e2e_watch_rules()[0]['enabled'])->toBe('on');

	// Unchecking Enabled on the edit form closes the alarms too.
	hmib_test_sql("UPDATE plugin_hmib_alarms SET status = 'raised'");
	hmib_e2e_watch_save(array('id' => (string) $id, 'enabled' => ''));
	expect(hmib_e2e_watch_alarm_status())->toBe('cleared');

	hmib_test_sql("UPDATE plugin_hmib_alarms SET status = 'raised'");
	$confirm = hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib_watch.php', array('action' => 'actions', 'drp_action' => '1', 'chk_' . $id => 'on'));
	expect($confirm['body'])->toContain('selected_items');
	hmib_e2e_watch_action(1, $id);

	expect(hmib_e2e_watch_rules())->toBe(array());
	expect(hmib_e2e_watch_alarm_status())->toBe('cleared');
	hmib_e2e_assert_clean(hmib_e2e_watch_page());
});

it('denies the page to a user without Host MIB Admin', function (string $role) {
	expect(hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib_watch.php?header=false', $role)['text'])->toContain('Permission Denied');

	hmib_e2e_watch_save(array(), $role);

	expect(hmib_e2e_watch_rules())->toBe(array());
})->with(array('viewer', 'none'));

it('changes nothing on a GET or without the CSRF token', function () {
	hmib_e2e_watch_page('hmib_watch.php?action=save&save_component_watch=1&id=0&name=nginx&match_type=exact&min_count=1&severity=major');
	hmib_e2e_watch_save(array(), 'admin', false);

	expect(hmib_e2e_watch_rules())->toBe(array());
});

it('rejects an empty name', function () {
	hmib_e2e_watch_save(array('name' => '   '));

	expect(hmib_e2e_watch_rules())->toBe(array());
	hmib_e2e_assert_clean(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false'));
});

it('rejects values outside their limits', function (array $fields) {
	hmib_e2e_watch_save($fields);

	expect(hmib_e2e_watch_rules())->toBe(array());
})->with(array(
	'long name'       => array(array('name' => str_repeat('n', 65))),
	'match type'      => array(array('match_type' => 'regex')),
	'growth %'        => array(array('growth_percent' => 'x', 'growth_period' => '14d')),
	'no period'       => array(array('growth_percent' => '20', 'growth_period' => '')),
	'short period'    => array(array('growth_percent' => '20', 'growth_period' => '1m')),
	'long period'     => array(array('growth_percent' => '20', 'growth_period' => '367d')),
	'period unit'     => array(array('growth_percent' => '20', 'growth_period' => '14')),
	'big growth'      => array(array('growth_percent' => '10001', 'growth_period' => '14d')),
	'minimum growth'  => array(array('growth_percent' => '20', 'growth_period' => '14d', 'growth_min_mb' => '-1')),
	'no time'         => array(array('sustained_mb' => '100')),
	'no count'        => array(array('repeated_mb' => '100', 'repeated_window' => '4h')),
	'no window'       => array(array('repeated_mb' => '100', 'repeated_count' => '2')),
	'warm-up'         => array(array('memory_warmup' => 'soon')),
	'measure'         => array(array('memory_measure' => 'smallest')),
	'growth severity' => array(array('growth_severity' => 'info')),
	'sustained sev.'  => array(array('sustained_severity' => '')),
	'repeated sev.'   => array(array('repeated_severity' => 'x')),
	'zero minimum'    => array(array('min_count' => '0')),
	'big minimum'     => array(array('min_count' => '1001')),
	'severity'        => array(array('severity' => 'info')),
	'email'           => array(array('email' => 'ops@example.com,nobody')),
	'long email'      => array(array('email' => implode(',', array_fill(0, 20, 'someone@example.com')))),
	'unknown device'  => array(array('host_id' => '9999')),
	'unknown OS type' => array(array('host_type_id' => '9999')),
	'long text'       => array(array('description' => str_repeat('d', 256))),
));

it('hides the rules of a Device the admin may not see and refuses changes to them', function () {
	hmib_fx_host(9001, 'secret');
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_id) VALUES (50, 'hiddenproc', 9001)");
	hmib_test_sql("UPDATE user_auth SET policy_hosts = 2, policy_graphs = 2, policy_graph_templates = 2, policy_trees = 2 WHERE username = 'hmibe2eadmin'");

	try {
		$list = hmib_e2e_watch_page();
		$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=50');
		hmib_e2e_watch_action(1, 50);
		hmib_e2e_watch_save(array('id' => '50', 'name' => 'changed'));
		hmib_e2e_watch_save(array('host_id' => '9001'));
	} finally {
		hmib_test_sql("UPDATE user_auth SET policy_hosts = 1, policy_graphs = 1, policy_graph_templates = 1, policy_trees = 1 WHERE username = 'hmibe2eadmin'");
	}

	hmib_e2e_assert_clean($list);
	expect($list['body'])->not->toContain('hiddenproc');
	expect($edit['body'])->not->toContain('hiddenproc');
	expect(array_column(hmib_e2e_watch_rules(), 'name'))->toBe(array('hiddenproc'));
});

it('keeps the deleted OS type of a rule instead of widening it to Any', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_type_id) VALUES (60, 'nginx', 9999)");

	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=60');

	hmib_e2e_assert_clean($edit);
	expect($edit['body'])->toMatch('/value=.9999.[^>]*selected/');

	// what saving the form as shown posts
	hmib_e2e_watch_save(array('id' => '60', 'host_type_id' => '9999', 'description' => 'edited'));

	expect(array((int) hmib_e2e_watch_rules()[0]['host_type_id'], hmib_e2e_watch_rules()[0]['description']))->toBe(array(9999, ''));
});

it('rejects a name with a slash, which no stored process name has', function (string $match) {
	hmib_e2e_watch_save(array('name' => '/usr/sbin/nginx', 'match_type' => $match));

	expect(hmib_e2e_watch_rules())->toBe(array());

	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false');

	hmib_e2e_assert_clean($edit);
	expect($edit['body'])->toContain('cannot contain');
})->with(array('exact', 'wildcard'));

it('says that a save the database refuses has failed', function () {
	hmib_test_sql("ALTER TABLE plugin_hmib_watch ADD CONSTRAINT hmib_test_refused CHECK (name <> 'refused')");

	try {
		$response = hmib_e2e_watch_save(array('name' => 'refused'));
		$edit     = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=0');
	} finally {
		hmib_test_sql('ALTER TABLE plugin_hmib_watch DROP CONSTRAINT hmib_test_refused');
	}

	expect($response['headers']['location'])->toBe(array('hmib_watch.php?header=false&action=edit&id=0'));
	expect(hmib_e2e_watch_rules())->toBe(array());
	expect($edit['body'])->toContain('Save Failed')->not->toContain('Save Successful');
});

it('returns to the list and changes nothing for a bulk action sent as a GET', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name) VALUES (70, 'keptproc')");

	$response = hmib_e2e_watch_page('hmib_watch.php?action=actions&drp_action=1&selected_items=' . rawurlencode(serialize(array('70'))));

	expect($response['status'])->toBe(302);
	expect($response['headers']['location'])->toBe(array('hmib_watch.php?header=false'));
	expect(array_column(hmib_e2e_watch_rules(), 'name'))->toBe(array('keptproc'));
});

it('returns to the list when no rule is checked', function () {
	$response = hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib_watch.php', array('action' => 'actions', 'drp_action' => '1'));

	expect($response['status'])->toBe(302);
	expect($response['headers']['location'])->toBe(array('hmib_watch.php?header=false'));
	expect($response['body'])->not->toContain('selected_items');
	// core's message 40, shown on the next page of the session
	expect(hmib_e2e_watch_page()['body'])->toContain('You must select at least one object from the list.');
});

it('keeps the deleted Device of a rule instead of widening it to Any', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_id) VALUES (80, 'nginx', 9999)");

	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=80');

	hmib_e2e_assert_clean($edit);
	expect($edit['body'])->toMatch('/value=.9999.[^>]*selected[^>]*>Deleted Device \(9999\)/');
});

it('lists as many rules as the row count asks for', function (string $rows, array $shown) {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (name) VALUES ('cccproc'), ('aaaproc'), ('bbbproc')");
	$old = hmib_test_sql("SELECT value FROM settings WHERE name = 'num_rows_table'")->fetchColumn();
	hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('num_rows_table', '2')");

	try {
		$list = hmib_e2e_watch_page('hmib_watch.php?header=false&filter=&rows=' . $rows);
	} finally {
		if ($old === false) {
			hmib_test_sql("DELETE FROM settings WHERE name = 'num_rows_table'");
		} else {
			hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('num_rows_table', ?)", array($old));
		}
	}

	hmib_e2e_assert_clean($list);
	preg_match_all('/(aaa|bbb|ccc)proc/', $list['text'], $names);
	expect(array_values(array_unique($names[0])))->toBe($shown);

	if ($rows != '1') {
		expect($list['body'])->toContain("<option value='" . $rows . "' selected>" . ($rows == '-2' ? 'All' : 'Default') . '</option>');
	}
})->with(array(
	'the default' => array('-1', array('aaaproc', 'bbbproc')),
	'all'         => array('-2', array('aaaproc', 'bbbproc', 'cccproc')),
	'a number'    => array('1', array('aaaproc')),
));

it('searches the names and the descriptions of the rules', function (string $search) {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (name, description) VALUES ('aaaproc', 'first'), ('bbbproc', 'second')");

	$list = hmib_e2e_watch_page('hmib_watch.php?header=false&filter=' . $search);

	hmib_e2e_assert_clean($list);
	expect($list['text'])->toContain('bbbproc')->not->toContain('aaaproc');
})->with(array('name' => 'bbbpr', 'description' => 'secon'));

it('labels the fields of the filter', function () {
	expect(hmib_e2e_watch_page()['body'])->toContain("<label for='filter'>Search</label>", "<label for='rows'>Rules</label>");
});

it('orders by name when asked for a column the list does not have', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_watch (name) VALUES ('bbbproc'), ('aaaproc')");

	$list = hmib_e2e_watch_page('hmib_watch.php?header=false&filter=&sort_column=nosuchcolumn&sort_direction=ASC');

	hmib_e2e_assert_clean($list);
	expect($list['text'])->toMatch('/aaaproc.*bbbproc/');
});

it('stores the memory conditions of a rule and shows them again', function () {
	hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('hmib_watch_graphs_lastrun', '1700000000')");
	hmib_e2e_watch_save(array('min_count' => '0', 'memory_measure' => 'total', 'memory_warmup' => '24h', 'growth_percent' => '20', 'growth_min_mb' => '50', 'growth_period' => '14d', 'growth_severity' => 'minor',
		'sustained_mb' => '2048', 'sustained_time' => '30m', 'sustained_severity' => 'critical', 'repeated_mb' => '1024', 'repeated_count' => '5', 'repeated_window' => '4h', 'repeated_severity' => 'warning', 'graph' => 'on'));

	$rules = hmib_e2e_watch_rules();
	expect($rules)->toHaveCount(1);

	$id = $rules[0]['id'];
	expect(array_map('strval', array_slice($rules[0], array_search('memory_measure', array_keys($rules[0]), true))))->toBe(array(
		'memory_measure' => 'total', 'memory_warmup' => '86400', 'growth_percent' => '20', 'growth_min_mb' => '50', 'growth_period' => '1209600', 'growth_severity' => 'minor',
		'sustained_mb' => '2048', 'sustained_time' => '1800', 'sustained_severity' => 'critical', 'repeated_mb' => '1024', 'repeated_count' => '5', 'repeated_window' => '14400', 'repeated_severity' => 'warning', 'graph' => 'on', 'notify' => 'on', 'email' => ''));
	expect((int) $rules[0]['min_count'])->toBe(0);
	// the graphs are looked at on the next run
	expect(hmib_test_sql("SELECT value FROM settings WHERE name = 'hmib_watch_graphs_lastrun'")->fetchColumn())->toBe('0');

	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=' . $id);
	hmib_e2e_assert_clean($edit);

	foreach (array('memory_warmup' => '1d', 'growth_percent' => '20', 'growth_period' => '14d', 'sustained_time' => '30m', 'repeated_window' => '4h') as $field => $value) {
		expect($edit['body'])->toMatch("/id='" . $field . "'[^>]*value='" . $value . "'/");
	}

	$list = hmib_e2e_watch_page();
	hmib_e2e_assert_clean($list);
	expect($list['text'])->toContain('Growth over 20% in 14d')->toContain('Over 2048 MB for 30m')->toContain('Over 1024 MB 5 times in 4h');
});

it('keeps a condition off when its first field is blank, whatever the others say', function () {
	hmib_e2e_watch_save(array('growth_percent' => '', 'growth_period' => '14d', 'growth_min_mb' => '50', 'sustained_mb' => '100', 'sustained_time' => '30m'));

	$rules = hmib_e2e_watch_rules();
	expect($rules)->toHaveCount(1);
	expect((int) $rules[0]['growth_percent'])->toBe(0);

	// a blank stored value must not come back as the default for new rules
	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=' . $rules[0]['id'])['body'])->toMatch("/id='growth_percent'[^>]*value=''/");
});

it('watches no memory unless asked to, and stops when it is turned off', function () {
	$checked = "/id='memory'[^>]* checked/";
	$growth  = array('growth_percent' => '20', 'growth_period' => '14d');

	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false')['body'])->toContain("id='memory'")->not->toMatch($checked);

	// what the form posts for a new rule left as it is: the hidden fields hold the defaults
	hmib_e2e_watch_save(array('memory' => '', 'memory_warmup' => '24h', 'growth_min_mb' => '50') + $growth);
	expect(array_map('intval', array_intersect_key(hmib_e2e_watch_rules()[0], array_flip(array('memory_warmup', 'growth_percent', 'growth_period')))))
		->toBe(array('memory_warmup' => 0, 'growth_percent' => 0, 'growth_period' => 0));

	$id   = hmib_e2e_watch_rules()[0]['id'];
	$edit = 'hmib_watch.php?action=edit&header=false&id=' . $id;
	expect(hmib_e2e_watch_page($edit)['body'])->not->toMatch($checked);

	hmib_e2e_watch_save(array('id' => $id) + $growth);
	expect((int) hmib_e2e_watch_rules()[0]['growth_percent'])->toBe(20);
	expect(hmib_e2e_watch_page($edit)['body'])->toMatch($checked);

	// a refused save keeps it off
	hmib_e2e_watch_save(array('id' => $id, 'memory' => '', 'min_count' => '1001') + $growth);
	expect(hmib_e2e_watch_page($edit)['body'])->not->toMatch($checked);

	hmib_e2e_watch_save(array('id' => $id, 'memory' => '', 'growth_percent' => 'x'));
	expect((int) hmib_e2e_watch_rules()[0]['growth_percent'])->toBe(0);
});

it('sends notifications unless turned off, and warns without Alarm Manager', function () {
	$checked = "/id='notify'[^>]* checked/";
	$new     = 'hmib_watch.php?action=edit&header=false';

	expect(hmib_e2e_watch_page($new)['body'])->toMatch($checked)->toContain('Alerts are not sent anywhere');

	hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('hmib_alert_email', 'ops@example.com')");
	expect(hmib_e2e_watch_page($new)['body'])->toContain('emailed to ops@example.com')->not->toContain('Alerts are not sent anywhere');
	hmib_test_sql("DELETE FROM settings WHERE name = 'hmib_alert_email'");

	// a refused save keeps it off
	hmib_e2e_watch_save(array('notify' => '', 'min_count' => '1001'));
	expect(hmib_e2e_watch_page($new)['body'])->not->toMatch($checked);

	hmib_e2e_watch_save(array('notify' => ''));
	expect(hmib_e2e_watch_rules()[0]['notify'])->toBe('');
	expect(hmib_e2e_watch_page($new . '&id=' . hmib_e2e_watch_rules()[0]['id'])['body'])->not->toMatch($checked);

	$list = hmib_e2e_watch_page('hmib_watch.php?header=false&filter=&sort_column=notify&sort_direction=ASC');
	hmib_e2e_assert_clean($list);
	expect($list['text'])->toContain('Notifications');
});

it('stores the email addresses of a rule and says that they are used', function () {
	hmib_e2e_watch_save(array('email' => ' web@example.com, dba@example.com '));
	$rule = hmib_e2e_watch_rules()[0];
	expect($rule['email'])->toBe('web@example.com,dba@example.com');

	$edit = hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false&id=' . $rule['id']);
	hmib_e2e_assert_clean($edit);
	expect($edit['body'])->toContain('emailed to web@example.com, dba@example.com')->toMatch("/id='email'[^>]*value='web@example.com,dba@example.com'/");
});

it('asks for a condition when memory is watched without one', function () {
	hmib_e2e_watch_save(array('memory' => 'on'));

	expect(hmib_e2e_watch_rules())->toBe(array());
	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false')['body'])->toContain('turn off Watch Memory');
});

it('starts a new rule with the defaults of the settings', function () {
	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false')['body'])
		->toMatch("/id='growth_percent'[^>]*value='20'/")
		->toMatch("/id='growth_min_mb'[^>]*value='50'/")
		->toMatch("/id='growth_period'[^>]*value='14d'/")
		->toMatch("/id='memory_warmup'[^>]*value='24h'/")
		->toMatch("/id='sustained_mb'[^>]*value=''/");
});

it('starts a new rule with the defaults an administrator set', function () {
	hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('hmib_alert_process_growth_percent', '35'), ('hmib_alert_process_warmup', '2h')");

	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false')['body'])
		->toMatch("/id='growth_percent'[^>]*value='35'/")
		->toMatch("/id='memory_warmup'[^>]*value='2h'/");

	hmib_test_sql("DELETE FROM settings WHERE name LIKE 'hmib\\_alert\\_process\\_%'");
});

it('shows what was typed after a refused save, and starts over what a changed rule measures', function () {
	hmib_e2e_watch_save(array('growth_percent' => '20', 'growth_period' => 'two weeks'));
	expect(hmib_e2e_watch_page('hmib_watch.php?action=edit&header=false')['body'])->toMatch("/id='growth_period'[^>]*value='two weeks'/");

	hmib_e2e_watch_save(array('sustained_mb' => '100', 'sustained_time' => '30m'));
	$id = (int) hmib_e2e_watch_rules()[0]['id'];
	hmib_test_sql('INSERT INTO plugin_hmib_watch_memory (rule_id, host_id, pids) VALUES (?, 9001, 1)', array($id));

	hmib_e2e_watch_save(array('id' => (string) $id, 'sustained_mb' => '100', 'sustained_time' => '30m', 'description' => 'same'));
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_watch_memory')->fetchColumn())->toBe(1);

	hmib_e2e_watch_save(array('id' => (string) $id, 'sustained_mb' => '100', 'sustained_time' => '30m', 'name' => 'java'));
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_watch_memory')->fetchColumn())->toBe(0);
});
