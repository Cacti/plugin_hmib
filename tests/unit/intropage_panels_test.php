<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/intropage.php: the Intropage panel definitions,
 * the hash-checked sync the poller runs, the uninstall cleanup, and the
 * shared update function that renders a Fleet card for one user and site
 * list. Intropage's API is stubbed only from the second test on, so the first
 * test sees a Cacti without Intropage.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/intropage.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config']    = array('auth_method' => '0');
	$GLOBALS['__test_intropage'] = array();
	$GLOBALS['__test_cacti_log'] = array();
	$GLOBALS['__test_db_calls']  = array();

	hmib_set_permission_user(null);
	hmib_allowed_hosts(true);
});

afterEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config']    = array();
	$GLOBALS['__test_intropage'] = array();

	hmib_set_permission_user(null);
	hmib_allowed_hosts(true);
});

/** Stand-ins for the Intropage API that record what the plugin asked for. */
function hmib_intropage_test_stubs() {
	if (!function_exists('intropage_register_panel')) {
		function intropage_register_panel(array $panel) {
			$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];

			return $GLOBALS['__test_intropage']['results'][$panel['panel_id']] ?? true;
		}

		function intropage_get_panel_registrations(string $plugin = ''): array {
			return $GLOBALS['__test_intropage']['existing'][$plugin] ?? array();
		}

		function intropage_unregister_panel(string $panel_id): bool {
			$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

			return true;
		}

		function intropage_unregister_plugin_panels(string $plugin): int {
			$GLOBALS['__test_intropage']['plugins_unregistered'][] = $plugin;

			return 0;
		}

		function save_panel_result(array $panel, int $user_id = 0): void {
			$GLOBALS['__test_intropage']['saved'][] = array($panel, $user_id);
		}

		// Like Intropage: the user's number of lines, x2 for double, x3 for triple.
		function get_panel_lines_count(string $height, int $user_id): int {
			$GLOBALS['__test_intropage']['lines_for'][] = $user_id;

			$lines = $GLOBALS['__test_intropage']['lines'] ?? 5;

			return $lines * (array('double' => 2, 'triple' => 3)[$height] ?? 1);
		}

		function intropage_registration_request_var_types(): array {
			$types = array('integer' => 1, 'numeric' => 1, 'boolean' => 1, 'alphanumeric' => 1, 'string' => 1);

			if (!empty($GLOBALS['__test_intropage']['numeric_list'])) {
				$types['numeric_list'] = 1;
			}

			return $types;
		}
	}
}

/** The registrations Intropage holds for hmib: one row per current panel. */
function hmib_intropage_test_existing(array $extra = array()) {
	$rows = array_map(function ($panel) {
		return array('panel_id' => $panel['panel_id']);
	}, hmib_intropage_panels());

	foreach ($extra as $panel_id) {
		$rows[] = array('panel_id' => $panel_id);
	}

	return array('hmib' => $rows);
}

it('does nothing when Intropage is not installed', function () {
	if (function_exists('intropage_register_panel')) {
		$this->markTestSkipped('The Intropage API is already defined in this process.');
	}

	hmib_intropage_sync(true);

	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_intropage_sync');
	expect(hmib_intropage_site_var_type())->toBe('string');
	expect(hmib_intropage_lines(array('height' => 'triple'), 1))->toBe(5);
});

it('sizes a panel like Intropage\'s own panels', function (array $panel, int $lines, int $rows) {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_intropage']['lines'] = $lines;

	expect(hmib_intropage_lines($panel, 6))->toBe($rows);
	expect($GLOBALS['__test_intropage']['lines_for'])->toBe(array(6));
})->with(array(
	'normal'          => array(array('height' => 'normal'), 5, 5),
	'double'          => array(array('height' => 'double'), 5, 10),
	'triple'          => array(array('height' => 'triple'), 4, 12),
	'no height given' => array(array(), 7, 7),
));

it('declares the site variable as numeric_list only when Intropage supports it', function () {
	hmib_intropage_test_stubs();

	expect(hmib_intropage_site_var_type())->toBe('string');
	expect(hmib_intropage_panels()[0]['request_vars'][0]['type'])->toBe('string');

	$GLOBALS['__test_intropage']['existing'] = hmib_intropage_test_existing();

	hmib_intropage_sync(true);

	$old_hash = $GLOBALS['__test_config']['hmib_intropage_sync'];

	$GLOBALS['__test_intropage']['numeric_list'] = true;
	$GLOBALS['__test_intropage']['registered']   = array();

	expect(hmib_intropage_site_var_type())->toBe('numeric_list');
	expect(array_unique(array_map(function ($panel) {
		return $panel['request_vars'][0]['type'];
	}, hmib_intropage_panels())))->toBe(array('numeric_list'));

	hmib_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(10);
	expect($GLOBALS['__test_config']['hmib_intropage_sync'])->not->toBe($old_hash);
});

it('defines one panel per Fleet card within Intropage\'s limits', function () {
	$panels = hmib_intropage_panels();
	$ids    = array_column($panels, 'panel_id');

	expect($ids)->toBe(array_merge(array_map(function ($key) {
		return 'hmib_fleet_' . $key;
	}, array_keys(hmib_summary_card_meta())), array('hmib_alarms')));
	expect(array_unique($ids))->toHaveCount(10);

	foreach ($panels as $panel) {
		expect(preg_match('/^[a-z0-9_]{1,50}$/', $panel['panel_id']))->toBe(1);
		expect(is_numeric($panel['panel_id']))->toBeFalse();
		expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
		expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
		expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
		expect(strlen($panel['class']))->toBeLessThanOrEqual(30);
		expect(strlen($panel['width']))->toBeLessThanOrEqual(20);
		expect($panel['update_func'])->toBe('hmib_intropage_update');
		expect($panel['level'])->toBe(1);
		expect($panel['request_vars'])->toBe(array(array('name' => 'site', 'type' => hmib_intropage_site_var_type(), 'required' => false, 'default' => '-1')));
		expect($panel['include_file'])->toBe('plugins/hmib/includes/intropage.php');
	}

	expect(is_readable(__DIR__ . '/../../includes/intropage.php'))->toBeTrue();

	expect(array_unique(array_column($panels, 'width')))->toBe(array('quarter-panel'));
	expect(array_unique(array_column($panels, 'height')))->toBe(array('normal'));
});

it('clips a translated text without splitting a character', function () {
	$clipped = hmib_intropage_clip(str_repeat('é', 20), 31);

	expect(strlen($clipped))->toBe(30);
	expect(mb_check_encoding($clipped, 'UTF-8'))->toBeTrue();
	expect(hmib_intropage_clip('Fleet', 30))->toBe('Fleet');
});

it('registers every panel on a forced sync and withdraws panels of removed cards', function () {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_intropage']['existing'] = hmib_intropage_test_existing(array('hmib_fleet_gone'));

	hmib_intropage_sync(true);

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(10);
	expect($GLOBALS['__test_intropage']['unregistered'])->toBe(array('hmib_fleet_gone'));
	expect($GLOBALS['__test_config']['hmib_intropage_sync'])->toMatch('/^[0-9a-f]{64}$/');
});

it('skips an unchanged sync and repeats one when Intropage lost a panel', function () {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_intropage']['existing'] = hmib_intropage_test_existing();

	hmib_intropage_sync(true);

	$GLOBALS['__test_intropage']['registered'] = array();

	hmib_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toBe(array());

	array_pop($GLOBALS['__test_intropage']['existing']['hmib']);

	hmib_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(10);

	$GLOBALS['__test_intropage']['registered']       = array();
	$GLOBALS['__test_intropage']['existing']         = hmib_intropage_test_existing();
	$GLOBALS['__test_config']['hmib_intropage_sync'] = 'stale';

	hmib_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(10);
});

it('syncs when a stale panel stands in for a lost one although the count matches', function () {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_intropage']['existing'] = hmib_intropage_test_existing();

	hmib_intropage_sync(true);

	$GLOBALS['__test_intropage']['registered'] = array();
	$GLOBALS['__test_intropage']['existing']   = hmib_intropage_test_existing(array('hmib_fleet_gone'));

	array_shift($GLOBALS['__test_intropage']['existing']['hmib']);

	hmib_intropage_sync();

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount(10);
	expect($GLOBALS['__test_intropage']['unregistered'])->toBe(array('hmib_fleet_gone'));
});

it('logs a panel Intropage refuses and syncs again on the next run', function () {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_intropage']['results'] = array(
		'hmib_fleet_status'  => array('The \'name\' must be 30 characters or fewer.'),
		'hmib_fleet_uptime'  => false,
	);

	hmib_intropage_sync(true);

	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_intropage_sync');
	expect($GLOBALS['__test_cacti_log'])->toBe(array(
		'WARNING: Unable to register the Intropage panel hmib_fleet_status: The \'name\' must be 30 characters or fewer.',
		'WARNING: Unable to register the Intropage panel hmib_fleet_uptime: unknown error',
	));
});

it('removes its panels and its sync state on uninstall', function () {
	hmib_intropage_test_stubs();

	hmib_intropage_unregister();

	expect($GLOBALS['__test_intropage']['plugins_unregistered'])->toBe(array('hmib'));
	expect($GLOBALS['__test_db_calls'])->toBe(array(array('fn' => 'db_execute_prepared', 'sql' => 'DELETE FROM settings WHERE name = ?', 'params' => array('hmib_intropage_sync'))));
});

it('starts the main run, and syncs the panels from the main poller only', function (int $poller_id, int $registered, string $options) {
	hmib_intropage_test_stubs();
	$GLOBALS['__test_intropage']['registered'] = array();
	$GLOBALS['config']['poller_id']            = $poller_id;
	$GLOBALS['__exec_background']              = array();

	$base = sys_get_temp_dir() . '/hmib-intropage-' . uniqid();
	mkdir($base . '/lib', 0777, true);
	mkdir($base . '/plugins/hmib', 0777, true);
	copy(__DIR__ . '/../../INFO', $base . '/plugins/hmib/INFO');
	file_put_contents($base . '/lib/poller.php', "<?php\nif (!function_exists('exec_background')) { function exec_background(\$file, \$args) { \$GLOBALS['__exec_background'][] = \$file . \$args; } }\n");

	$restore = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		hmib_poller_bottom();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
		unset($GLOBALS['config']['poller_id']);
		unlink($base . '/lib/poller.php');
		unlink($base . '/plugins/hmib/INFO');
		rmdir($base . '/plugins/hmib');
		rmdir($base . '/plugins');
		rmdir($base . '/lib');
		rmdir($base);
	}

	expect($GLOBALS['__test_intropage']['registered'])->toHaveCount($registered);
	expect($GLOBALS['__exec_background'])->toBe(array(read_config_option('path_php_binary') . ' -q ' . $options . $base . '/plugins/hmib/poller_hmib.php -M'));
})->with(array('main' => array(1, 10, ''), 'remote' => array(3, 0, '-d mysqlnd.net_read_timeout=120 ')));

it('maps a card severity to an Intropage alarm', function (string $state, string $alarm) {
	expect(hmib_intropage_alarm($state))->toBe($alarm);
})->with(array(
	array('down', 'red'),
	array('crit', 'red'),
	array('error', 'red'),
	array('recovering', 'yellow'),
	array('warn', 'yellow'),
	array('up', 'green'),
	array('ok', 'green'),
	array('', 'grey'),
	array('none', 'grey'),
));

it('replaces a card too large for Intropage with a link to the Fleet Dashboard', function () {
	$small = str_repeat('a', HMIB_INTROPAGE_MAX_HTML);

	expect(hmib_intropage_fit($small))->toBe($small);
	expect(hmib_intropage_fit($small, 10))->toContain('This card is too large to show here.');

	$notice = hmib_intropage_fit($small . 'a');

	expect($notice)->toContain('This card is too large to show here.');
	expect($notice)->toContain('href="/cacti/plugins/hmib/hmib.php?action=summary_dashboard"');
});

it('links the scoped hmib stylesheet with the url_path and the plugin version', function () {
	$version = plugin_hmib_version()['version'];
	$restore = $GLOBALS['config']['url_path'];

	expect($version)->not->toBe('');
	expect(hmib_intropage_css_link())->toBe("<link rel='stylesheet' href='/cacti/plugins/hmib/css/hmib.css?v=" . $version . "'>");

	$GLOBALS['config']['url_path'] = '/';

	try {
		expect(hmib_intropage_css_link())->toBe("<link rel='stylesheet' href='/plugins/hmib/css/hmib.css?v=" . $version . "'>");
	} finally {
		$GLOBALS['config']['url_path'] = $restore;
	}
});

it('renders a panel\'s card for the user and the requested sites', function () {
	hmib_intropage_test_stubs();

	$seen = array();

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', function ($sql, $params) use (&$seen) {
		$seen[] = array(hmib_permission_user(), $params);

		return array('devices' => '2', 'up' => '1', 'recovering' => '0', 'down' => '1', 'disabled' => '0', 'cpus' => '4', 'users' => '0', 'processes' => '90', 'memTotal' => '1024');
	});

	hmib_set_permission_user(2);

	hmib_intropage_update(array('id' => 11, 'panel_id' => 'hmib_fleet_status', 'vars' => array('site' => array(31, 0)), 'transient' => true), 7);

	// Saved even when filtered: Intropage keeps a transient render out of the stored row.
	[$panel, $user_id] = $GLOBALS['__test_intropage']['saved'][0];

	expect($user_id)->toBe(7);
	expect($panel['transient'])->toBeTrue();
	expect($panel['alarm'])->toBe('red');
	expect($panel['data'])->toContain('hmibPie');
	expect($panel['data'])->not->toContain('ccCardHeader');
	expect(strpos($panel['data'], hmib_intropage_css_link()))->toBe(0);
	expect(substr_count($panel['data'], '<link '))->toBe(1);
	expect($seen)->toBe(array(array(7, array(31))));
	expect(hmib_permission_user())->toBe(2);

	hmib_intropage_update(array('id' => 12, 'panel_id' => 'hmib_fleet_overview'), 7);

	expect($GLOBALS['__test_intropage']['saved'][1][0]['alarm'])->toBe('grey');
	expect($GLOBALS['__test_intropage']['saved'][1][0])->not->toHaveKey('transient');
	expect($seen[1][1])->toBe(array());
});

it('reads the site variable as an array of ints or as a comma separated string', function ($site, array $params) {
	hmib_intropage_test_stubs();

	$seen = array();

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', function ($sql, $bound) use (&$seen) {
		$seen[] = $bound;

		return array();
	});

	hmib_intropage_update(array('id' => 16, 'panel_id' => 'hmib_fleet_uptime', 'vars' => array('site' => $site)), 7);

	expect($seen)->toBe(array($params));
})->with(array(
	'numeric_list array' => array(array(41, 0, 42), array(41, 42)),
	'string list'        => array('43, 0,44', array(43, 44)),
));

it('cuts a table panel to the rows of its height and links the rest', function (string $height, int $rows, string $more) {
	hmib_intropage_test_stubs();

	$processes = array();

	for ($i = 1; $i <= 15; $i++) {
		$processes[] = array('name' => 'proc' . $i, 'hosts' => '1', 'avgCpu' => '1', 'maxCpu' => (string) (100 - $i), 'avgMem' => '1', 'maxMem' => '10');
	}

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', array('devices' => '1', 'up' => '1', 'recovering' => '0', 'down' => '0', 'disabled' => '0'));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun', $processes);

	hmib_intropage_update(array('id' => 17, 'panel_id' => 'hmib_fleet_top_cpu', 'height' => $height, 'vars' => array('site' => '61')), 7);

	$data = $GLOBALS['__test_intropage']['saved'][0][0]['data'];

	expect(substr_count($data, '<tr>'))->toBe($rows);
	expect($data)->toContain('>' . $more . '</a></div>');
})->with(array(
	'normal' => array('normal', 4, '+12 more'),
	'double' => array('double', 9, '+7 more'),
));

it('saves a notice for a user without the Host MIB Viewer realm or an unknown panel', function () {
	hmib_intropage_test_stubs();

	$GLOBALS['__test_config']['auth_method'] = '1';

	hmib_intropage_update(array('id' => 13, 'panel_id' => 'hmib_fleet_status'), 0);
	hmib_intropage_update(array('id' => 14, 'panel_id' => 'hmib_fleet_nothing'), 1);
	hmib_intropage_update(array('id' => 15), 1);

	$saved = $GLOBALS['__test_intropage']['saved'];

	expect($saved[0][0]['data'])->toContain('You do not have permission to view the Host MIB Fleet Dashboard.');
	expect($saved[1][0]['data'])->toContain('This Host MIB panel no longer exists.');
	expect($saved[2][0]['data'])->toContain('This Host MIB panel no longer exists.');
	expect(array_column(array_column($saved, 0), 'alarm'))->toBe(array('grey', 'grey', 'grey'));

	foreach ($saved as $save) {
		expect(substr_count($save[0]['data'], '<link '))->toBe(1);
	}
});

it('colours the alarms panel by highest open severity', function (array $severities, string $alarm) {
	hmib_intropage_test_stubs();

	$seen = array();
	$rows = array();

	foreach ($severities as $i => $severity) {
		$rows[] = array('severity' => $severity, 'kind' => 'cpu', 'subject' => '', 'summary' => '<i>load ' . $i . '</i>', 'description' => 'web' . $i, 'first_raised' => '2026-12-01 10:00:00', 'host_id' => 5);
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarms', function ($sql, $params) use (&$seen, $rows) {
		$seen[] = array($sql, $params);

		return $rows;
	});
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_hmib_alarms', (string) count($rows));

	hmib_intropage_update(array('id' => 21, 'panel_id' => 'hmib_alarms', 'vars' => array('site' => '31')), 7);

	$panel = $GLOBALS['__test_intropage']['saved'][0][0];

	expect($panel['alarm'])->toBe($alarm);
	expect($seen[0][1])->toBe(array(31));
	expect($seen[0][0])->toContain("al.status = 'raised'")->toContain('FIELD(al.severity');
	expect($panel['data'])->not->toContain('<i>load');

	if ($severities === array()) {
		expect($panel['data'])->toContain('No open alarms');
	} else {
		expect($panel['data'])->toContain('web0')->toContain('action=events&amp;view=alarms');
	}
})->with(array(
	'critical' => array(array('critical', 'warning'), 'red'),
	'major'    => array(array('major'), 'red'),
	'minor'    => array(array('minor', 'info'), 'yellow'),
	'warning'  => array(array('warning'), 'yellow'),
	'info'     => array(array('info'), 'green'),
	'none'     => array(array(), 'green'),
));

it('links the pill styles on the alarms panel when Cacti core has none', function (bool $core) {
	hmib_intropage_test_stubs();

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarms', array(
		array('severity' => 'major', 'kind' => 'cpu', 'subject' => '', 'summary' => '', 'description' => 'web', 'first_raised' => '2026-12-01 10:00:00', 'host_id' => 5),
	));

	$base = sys_get_temp_dir() . '/hmib-cards-' . uniqid();
	mkdir($base . '/include/css', 0777, true);
	mkdir($base . '/plugins/hmib', 0777, true);
	copy(__DIR__ . '/../../INFO', $base . '/plugins/hmib/INFO');

	if ($core) {
		touch($base . '/include/css/card-widgets.css');
	}

	$restore = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		hmib_intropage_update(array('id' => 22, 'panel_id' => 'hmib_alarms'), 7);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;

		if ($core) {
			unlink($base . '/include/css/card-widgets.css');
		}

		unlink($base . '/plugins/hmib/INFO');
		rmdir($base . '/plugins/hmib');
		rmdir($base . '/plugins');
		rmdir($base . '/include/css');
		rmdir($base . '/include');
		rmdir($base);
	}

	$data = $GLOBALS['__test_intropage']['saved'][0][0]['data'];

	expect($data)->toContain('ccPill--down');
	expect(str_contains($data, "href='/cacti/plugins/hmib/css/card-widgets.css?v="))->toBe(!$core);
})->with(array('core without card styles' => array(false), 'core with card styles' => array(true)));
