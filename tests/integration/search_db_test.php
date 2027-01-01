<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The search of the Host MIB lists (includes/search.php) against a real Cacti
 * schema: every field with every operator, the choices and the suggestions, and
 * what the parameters of an old link become.
 *
 * Skipped when no Cacti schema is reachable; see tests/support/db.php.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_SEARCH_TEST_TABLES = array('host', 'sites', 'settings', 'plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_hrSWRun', 'plugin_hmib_hrSWInstalled', 'plugin_hmib_hrStorage', 'plugin_hmib_searches');

/** The tables of each list, as its page joins them. */
const HMIB_SEARCH_TEST_FROM = array(
	'devices'         => 'plugin_hmib_hrSystem AS hrs INNER JOIN host ON host.id = hrs.host_id',
	'storage'         => 'plugin_hmib_hrStorage AS hrsto INNER JOIN host ON host.id = hrsto.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id LEFT JOIN plugin_hmib_hrFS AS hrfs ON hrfs.host_id = hrsto.host_id AND hrfs.storageIndex = hrsto.`index` LEFT JOIN plugin_hmib_types AS fst ON fst.id = hrfs.type',
	'hardware'        => 'plugin_hmib_hrDevices AS hrd INNER JOIN host ON host.id = hrd.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'running'         => 'plugin_hmib_hrSWRun AS hrswr INNER JOIN host ON host.id = hrswr.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'history'         => 'plugin_hmib_hrSWRun_last_seen AS hrswls INNER JOIN host ON host.id = hrswls.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'events'          => 'plugin_hmib_hrSWRun_events AS ev INNER JOIN host ON host.id = ev.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'stability'       => 'plugin_hmib_hrSWRun_events AS ev INNER JOIN host ON host.id = ev.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'software_events' => 'plugin_hmib_hrSWInstalled_events AS ev INNER JOIN host ON host.id = ev.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'alarms'          => 'plugin_hmib_alarms AS al INNER JOIN host ON host.id = al.host_id LEFT JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
	'software'        => 'plugin_hmib_hrSWInstalled AS hrswi INNER JOIN host ON host.id = hrswi.host_id INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = host.id',
);

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	foreach (array('events', 'summary', 'search', 'permissions') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}

	foreach (array('hmib_running_cpu_sql', 'hmib_running_cpu_param', 'hmib_summary_site_options', 'hmib_summary_site_list') as $function) {
		if (!function_exists($function)) {
			hmib_test_define_function('hmib.php', $function);
		}
	}
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_SEARCH_TEST_TABLES);

	$GLOBALS['__test_pdo']          = hmib_test_connect();
	$GLOBALS['__test_request']      = array();
	$GLOBALS['hmib_hrSWTypes']      = array(1 => 'Unknown', 4 => 'Application');
	$GLOBALS['hmib_hrSWRunStatus']  = array(1 => 'Running', 2 => 'Runnable');
	$GLOBALS['hmib_hrDeviceStatus'] = array(2 => 'Running', 5 => 'Down');

	hmib_set_permission_user(null);
	hmib_allowed_hosts(true);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, '100%_beta');
	hmib_fx_system(9001, 1, 'Linux box', '.1.3.6');
	hmib_fx_system(9002, 0, 'Other box', '.1.3.7');
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['__test_request'], $GLOBALS['__test_user_settings']);
	hmib_set_permission_user(null);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_SEARCH_TEST_TABLES);
	}
});

/** The ids of the Devices a search of the Devices list finds. */
function hmib_search_test_devices(array $rows, array $extra = array()): array {
	$document = json_decode(hmib_search_document($rows), true);

	foreach ($extra as $index => $row) {
		$document['conditions'][$index] = $row + $document['conditions'][$index];
	}

	$search = hmib_search_where('devices', (string) json_encode($document));

	expect($search['error'])->toBe('');

	return array_map('intval', hmib_test_sql('SELECT host.id FROM ' . HMIB_SEARCH_TEST_FROM['devices'] . ' LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrst.id = hrs.host_type WHERE host.id >= 9000' . $search['sql'] . ' ORDER BY host.id', $search['params'])->fetchAll(PDO::FETCH_COLUMN));
}

it('runs every field with every operator, plain and negated', function (string $view, string $from) {
	$values = array('string' => "o'%_\\", 'integer' => '7', 'number' => '1.5', 'choice' => '1', 'date' => '2026-01-31 10:00');
	$tried  = 0;

	foreach (hmib_search_fields($view) as $name => $field) {
		foreach ($field['operators'] as $operator) {
			foreach (array(false, true) as $negative) {
				$value  = $operator == 'last' ? '604800' : ($operator == 'during' ? 'this_month' : $values[$field['type']]);
				$search = hmib_search_where($view, (string) json_encode(array('version' => 1, 'conditions' => array(array('negative' => $negative, 'field' => $name, 'operator' => $operator, 'value' => $value)))));

				expect($search['error'])->toBe('', "$view.$name $operator");

				hmib_test_sql("SELECT COUNT(*) FROM $from LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrst.id = hrs.host_type WHERE 1 = 1" . $search['sql'], $search['params']);
				$tried++;
			}
		}
	}

	expect($tried)->toBeGreaterThan(30);
})->with(array_map(fn ($view, $from) => array($view, $from), array_keys(HMIB_SEARCH_TEST_FROM), HMIB_SEARCH_TEST_FROM));

it('gives every choice field its values', function (string $view) {
	foreach (hmib_search_fields($view) as $name => $field) {
		if ($field['type'] == 'choice') {
			expect(hmib_search_choices($view, $name))->toBeArray();
		}
	}

	expect(hmib_search_choices($view, 'ostype'))->toBe(array(0 => 'Unknown', 1 => 'Linux [5]'));
})->with(array_keys(HMIB_SEARCH_TEST_FROM));

it('matches wildcards as they are', function () {
	expect(hmib_search_test_devices(array(array('device', 'contains', '%_'))))->toBe(array(9002));
	expect(hmib_search_test_devices(array(array('device', 'begins', 'al'))))->toBe(array(9001));
});

it('finds a Device once however many of the processes it runs', function () {
	hmib_fx_process(9001, 1, 'httpd');
	hmib_fx_process(9001, 2, 'httpd');
	hmib_fx_process(9001, 3, 'cron');

	expect(hmib_search_test_devices(array(array('process', '=', 'httpd'))))->toBe(array(9001));
	// "Is not" is a Device that runs none, not one that runs another too.
	expect(hmib_search_test_devices(array(array('process', '!=', 'httpd'))))->toBe(array(9002));
});

it('finds the Devices of an unknown OS type, a site and those disabled', function () {
	hmib_fx_site(9801, 'North', array(9002));
	hmib_test_sql("UPDATE host SET disabled = 'on', site_id = 0 WHERE id = 9001");

	expect(hmib_search_test_devices(array(array('ostype', '=', '0'))))->toBe(array(9002));
	expect(hmib_search_test_devices(array(array('site', '=', '9801'))))->toBe(array(9002));
	expect(hmib_search_test_devices(array(array('site', '=', '0'))))->toBe(array(9001));
	expect(hmib_search_test_devices(array(array('disabled', '=', '1'))))->toBe(array(9001));
});

it('keeps the rows without a value when a condition excludes one', function () {
	hmib_fx_storage(9001, 1, '/', 100, 50);

	$search = hmib_search_where('storage', hmib_search_document(array(array('fs_type', '!=', 'ext4'), array('access', '!=', '1'))));

	expect((int) hmib_test_sql('SELECT COUNT(*) FROM ' . HMIB_SEARCH_TEST_FROM['storage'] . ' WHERE hrsto.host_id = 9001' . $search['sql'], $search['params'])->fetchColumn())->toBe(1);
});

it('finds a volume by its used and total MB of the allocation units', function () {
	// 55,256 MB used of 97,656 MB in 4 KB units; 256 MB of 1,024 MB in 1 KB units
	hmib_fx_storage(9001, 1, '/', 25000000, 14145536, 4096);
	hmib_fx_storage(9001, 2, '/boot', 1048576, 262144, 1024);

	$volumes = function (string $field, string $operator, string $value): array {
		$search = hmib_search_where('storage', hmib_search_document(array(array($field, $operator, $value))));

		return hmib_test_sql('SELECT hrsto.description FROM ' . HMIB_SEARCH_TEST_FROM['storage'] . ' WHERE hrsto.host_id = 9001' . $search['sql'] . ' ORDER BY hrsto.description', $search['params'])->fetchAll(PDO::FETCH_COLUMN);
	};

	expect($volumes('used', '>', '50000'))->toBe(array('/'));
	expect($volumes('used', '=', '256'))->toBe(array('/boot'));
	expect($volumes('size', '>=', '1024'))->toBe(array('/', '/boot'));
	expect($volumes('size', '>', '97656'))->toBe(array('/'));
});

it('suggests at most 30 values, of the Devices the user may see', function () {
	hmib_fx_bulk_processes(9001, 40);
	hmib_fx_process(9002, 1, 'procsecret');

	expect(hmib_search_suggestions('running', 'process', 'proc'))->toHaveCount(30);
	expect(hmib_search_suggestions('devices', 'process', 'secret'))->toBe(array(array('value' => 'procsecret', 'label' => 'procsecret')));
	expect(hmib_search_suggestions('running', 'device', '%_'))->toBe(array(array('value' => '100%_beta', 'label' => '100%_beta')));
	expect(hmib_search_suggestions('running', 'device_id', 'alph'))->toBe(array(array('value' => '9001', 'label' => 'alpha (9001)')));
	expect(hmib_search_suggestions('running', 'hostname', 'nosuch'))->toBe(array());
	expect(hmib_search_suggestions('storage', 'process', 'proc'))->toBe(array());
	expect(hmib_search_suggestions('running', 'path', 'proc'))->toBe(array());
});

it('turns the parameters of a link into conditions', function (string $view, array $request, ?array $rows) {
	$GLOBALS['__test_request'] = $request;

	expect(hmib_search_from_link($view))->toBe($rows === null ? null : hmib_search_document($rows));
})->with(array(
	'none'                => array('running', array('page' => '2', 'rows' => '30'), null),
	'every All'           => array('running', array('device' => '-1', 'filter' => '', 'process' => 'undefined'), array()),
	'device and status'   => array('hardware', array('device' => '49', 'status' => '3'), array(array('status', '=', '3'), array('device_id', '=', '49'))),
	'unknown OS type'     => array('devices', array('ostype' => '0', 'status' => '1'), array(array('status', '=', '1'), array('ostype', '=', '0'))),
	'disabled'            => array('devices', array('status' => '-2'), array(array('disabled', '=', '1'))),
	'one site'            => array('devices', array('site' => '7'), array(array('site', '=', '7'))),
	'sites'               => array('devices', array('site' => '7,9'), array(array(array('site', '=', '7'), array('site', '=', '9')))),
	'all sites'           => array('devices', array('site' => '-1,7'), array()),
	'text'                => array('devices', array('filter' => ' web%<b> '), array(array(array('device', 'contains', 'web%<b>'), array('hostname', 'contains', 'web%<b>')))),
	'not of this list'    => array('history', array('status' => '3'), null),
	'no access chosen'    => array('storage', array('access' => '0'), array()),
	'access'              => array('storage', array('access' => '2'), array(array('access', '=', '2'))),
	'changed'             => array('software', array('change_days' => '7'), array(array('changed', 'last', '604800'))),
	'events keep a week'  => array('events', array('device' => '49'), array(array('device_id', '=', '49'), array('time', 'last', '604800'))),
	'events of any time'  => array('events', array('range' => '0', 'event' => 'stop'), array(array('event', '=', 'stop'))),
	'events of 90 days'   => array('events', array('range' => '90'), array(array('time', 'last', '3months'))),
	'unknown range'       => array('events', array('range' => array('x')), array(array('time', 'last', '604800'))),
	'event of other view' => array('software_events', array('event' => 'stop', 'range' => '1'), array(array('time', 'last', '86400'))),
));

it('refuses a link whose value fits no field, instead of dropping the filter', function (array $request) {
	$GLOBALS['__test_request'] = $request;

	expect(hmib_search_where('devices', (string) hmib_search_from_link('devices')))->toMatchArray(array('sql' => ' AND 1 = 0', 'params' => array(), 'rows' => array()));
})->with(array(array(array('device' => array('1'))), array(array('device' => '1 OR 1=1'))));

it('creates the table of the saved searches once', function () {
	hmib_test_sql('DROP TABLE plugin_hmib_searches');

	hmib_searches_setup();
	hmib_test_sql("INSERT INTO plugin_hmib_searches (name, query) VALUES ('kept', '')");
	hmib_searches_setup();

	expect(hmib_test_sql('SELECT name FROM plugin_hmib_searches')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('kept'));
});

it('keeps a search for its owner, replaces it by name, and lets only the owner delete it', function () {
	$web = hmib_search_document(array(array('device', 'contains', 'web')));
	$db  = hmib_search_document(array(array('device', 'contains', 'db')));

	// Users of no realm: not administrators.
	hmib_set_permission_user(90001);
	expect(hmib_search_store('devices', "Bob's <b>", $web, false, true))->toBe('');
	expect(hmib_search_store('devices', "Bob's <b>", $db, false, true))->toBe('');

	$own = hmib_searches('devices');

	expect($own)->toHaveCount(1);
	expect(array($own[0]['name'], $own[0]['query'], $own[0]['is_global']))->toBe(array("Bob's <b>", $db, ''));
	expect(hmib_searches('running'))->toBe(array());
	expect(hmib_search_default('devices'))->toBe($db);

	hmib_set_permission_user(90002);
	expect(hmib_searches('devices'))->toBe(array());
	// Another user's search is no default, should its id be in the setting.
	expect(hmib_search_default('devices'))->toBe('');
	expect(hmib_search_delete((int) $own[0]['id']))->not->toBe('');
	expect(hmib_search_store('devices', "Bob's <b>", $web, false, false))->toBe('');

	hmib_set_permission_user(90001);
	expect(hmib_searches('devices')[0]['query'])->toBe($db);
	// Saved again without the default, it is none.
	expect(hmib_search_store('devices', "Bob's <b>", $db, false, false))->toBe('');
	expect(hmib_search_default('devices'))->toBe('');
	expect(hmib_search_delete((int) $own[0]['id']))->toBe('');
	expect(hmib_searches('devices'))->toBe(array());
	expect(hmib_search_delete((int) $own[0]['id']))->not->toBe('');
});

it('lets only an administrator save or delete a global search, which everyone may use', function () {
	$web = hmib_search_document(array(array('device', 'contains', 'web')));

	$GLOBALS['__test_config']['auth_method'] = 1;
	hmib_set_permission_user(90001);
	expect(hmib_search_store('devices', 'All', $web, true, false))->toContain('administrator');

	// Without authentication, everyone is one.
	$GLOBALS['__test_config']['auth_method'] = 0;
	expect(hmib_search_store('devices', 'All', $web, true, false))->toBe('');
	hmib_set_permission_user(90003);
	expect(hmib_search_store('devices', 'All', '', true, false))->toBe('');
	$GLOBALS['__test_config']['auth_method'] = 1;

	$global = hmib_searches('devices');

	expect($global)->toHaveCount(1);
	expect(array($global[0]['query'], $global[0]['is_global']))->toBe(array('', 'on'));
	expect(hmib_search_delete((int) $global[0]['id']))->not->toBe('');

	$GLOBALS['__test_config']['auth_method'] = 0;
	expect(hmib_search_delete((int) $global[0]['id']))->toBe('');
	unset($GLOBALS['__test_config']['auth_method']);
});

it('refuses to save what is no search, or has no name', function (string $view, string $name, string $query) {
	expect(hmib_search_store($view, $name, $query, false, false))->not->toBe('');
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_searches')->fetchColumn())->toBe(0);
})->with(array(
	'no name'      => array('devices', '', ''),
	'long name'    => array('devices', str_repeat('é', 129), ''),
	'unknown list' => array('passwords', 'x', ''),
	'no search'    => array('devices', 'x', '{"version":1}'),
));

it('says so when a search could not be saved', function () {
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_searches', false);

	expect(hmib_search_store('devices', 'x', '', false, true))->toContain('could not be saved');
	expect(hmib_search_default('devices'))->toBe('');
});

it('leaves the one search there is when saving over it fails', function () {
	$web = hmib_search_document(array(array('device', 'contains', 'web')));

	expect(hmib_search_store('devices', 'x', '', false, false))->toBe('');
	// Nothing is looked up before, so a failed read cannot add a second one.
	hmib_test_mock_db('db_fetch_cell_prepared', 'plugin_hmib_searches', false);
	expect(hmib_search_store('devices', 'x', $web, false, false))->toBe('');
	expect(hmib_test_sql('SELECT query FROM plugin_hmib_searches')->fetchAll(PDO::FETCH_COLUMN))->toBe(array($web));

	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_searches', false);
	expect(hmib_search_store('devices', 'x', '', false, true))->toContain('could not be saved');
	expect(hmib_test_sql('SELECT query FROM plugin_hmib_searches')->fetchAll(PDO::FETCH_COLUMN))->toBe(array($web));
});

it('renames all but the newest search of a name in a table of before the unique key', function () {
	$long = str_repeat('é', 128);

	hmib_test_sql('ALTER TABLE plugin_hmib_searches DROP INDEX name, ADD INDEX user_view (user_id, view)');
	hmib_test_sql("INSERT INTO plugin_hmib_searches (id, user_id, view, name, query, is_global) VALUES
		(80, 5, 'devices', 'x', '', ''), (81, 5, 'devices', 'x', '', ''), (82, 5, 'devices', 'x', '', ''), (83, 6, 'devices', 'x', '', ''), (84, 5, 'running', 'x', '', ''),
		(85, 5, 'devices', 'x', '', 'on'), (86, 6, 'devices', 'x', '', 'on'), (87, 5, 'devices', ?, '', ''), (88, 5, 'devices', ?, '', '')", array($long, $long));

	hmib_searches_setup();
	hmib_searches_setup();

	// Every search keeps its id, so it stays the default of who has it so.
	expect(hmib_test_sql('SELECT id, name FROM plugin_hmib_searches ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR))->toBe(array(
		80 => 'x_upgrade_80', 81 => 'x_upgrade_81', 82 => 'x', 83 => 'x', 84 => 'x', 85 => 'x_upgrade_85', 86 => 'x', 87 => str_repeat('é', 117) . '_upgrade_87', 88 => $long
	));
	expect(fn () => hmib_test_sql("INSERT INTO plugin_hmib_searches (user_id, view, name, query, is_global) VALUES (0, 'devices', 'x', '', 'on')"))->toThrow(PDOException::class);
});

it('renames to a name that no other search has, and saves nothing until the unique key is there', function () {
	$long  = str_repeat('é', 117);
	$names = 'SELECT id, name FROM plugin_hmib_searches ORDER BY id';

	hmib_test_sql('ALTER TABLE plugin_hmib_searches DROP INDEX name, ADD INDEX user_view (user_id, view)');
	hmib_test_sql("INSERT INTO plugin_hmib_searches (id, user_id, view, name, query) VALUES
		(79, 5, 'devices', 'x_UPGRADE_80', ''), (80, 5, 'devices', 'x', ''), (81, 5, 'devices', 'x', ''), (82, 5, 'devices', 'x_upgrade_80_2', ''),
		(83, 5, 'devices', ?, ''), (84, 5, 'devices', ?, ''), (85, 5, 'devices', ?, '')", array($long . 'Servers', $long . 'Servers', $long . '_upgrade_83'));

	$before = hmib_test_sql($names)->fetchAll(PDO::FETCH_KEY_PAIR);

	hmib_set_permission_user(5);
	expect(hmib_search_store('devices', 'x', '', false, true))->toContain('could not be saved');
	expect(hmib_test_sql($names)->fetchAll(PDO::FETCH_KEY_PAIR))->toBe($before);

	hmib_searches_setup();

	$after = array_replace($before, array(80 => 'x_upgrade_80_3', 83 => str_repeat('é', 115) . '_upgrade_83_2'));

	expect(hmib_test_sql($names)->fetchAll(PDO::FETCH_KEY_PAIR))->toBe($after);
	expect(hmib_search_store('devices', 'x', '', false, false))->toBe('');
	expect(hmib_test_sql($names)->fetchAll(PDO::FETCH_KEY_PAIR))->toBe($after);
});

it('passes over a default that is no longer valid', function () {
	hmib_test_sql("INSERT INTO plugin_hmib_searches (id, view, name, query) VALUES (77, 'events', 'old', '{\"version\":0}')");
	$GLOBALS['__test_user_settings']['hmib_default_search_events'] = '77';

	expect(hmib_search_default('events'))->toBe(hmib_search_document(array(array('time', 'last', '604800'))));
});
