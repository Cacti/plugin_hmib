<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/summary.php: the Site filter helpers and the
 * Fleet Dashboard card bodies and severities that hmib.php and the Intropage
 * panels share. The aggregates are memoized per scope, so each test uses an
 * OS type of its own.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/permissions.php';
	require_once __DIR__ . '/../../includes/summary.php';

	hmib_test_define_function('hmib.php', 'hmib_summary_resolve_sites');
	hmib_test_define_function('hmib.php', 'hmib_summary_site_options');
	hmib_test_define_function('hmib.php', 'hmib_summary_render_card');
	hmib_test_define_function('hmib.php', 'hmib_summary_site_filter');
	hmib_test_define_function('hmib.php', 'hmib_summary_available_cards');
	hmib_test_define_function('hmib.php', 'hmib_summary_layout');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config']        = array('auth_method' => '0');
	$GLOBALS['__test_user_settings'] = array();
	$GLOBALS['__test_request']       = array();

	hmib_allowed_hosts(true);
});

afterEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_user_settings'] = array();
	$GLOBALS['__test_request']       = array();

	hmib_allowed_hosts(true);
});

/** A fleet aggregate row with every column the cards read. */
function hmib_summary_test_stats(array $values = array()) {
	return array_merge(array(
		'devices' => '5', 'up' => '3', 'recovering' => '1', 'down' => '0', 'disabled' => '1',
		'cpus' => '8', 'users' => '2', 'processes' => '300', 'memTotal' => '8589934592',
		'minCpu' => '5', 'avgCpu' => '40', 'maxCpu' => '95',
		'minMem' => '10', 'avgMem' => '75', 'maxMem' => '90',
		'minSwap' => null, 'avgSwap' => null, 'maxSwap' => null,
		'minProc' => '50', 'avgProc' => '100', 'maxProc' => '150',
		'minUptime' => '100', 'avgUptime' => '864000000', 'maxUptime' => '999999999',
	), $values);
}

/** Answer the fleet aggregate queries of one scope. */
function hmib_summary_test_mock(array $stats, ?array $storage = null, array $types = array(), array $processes = array()) {
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', $stats);
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrStorage', $storage ?? array());
	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_hrSystemTypes', $types);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun', $processes);
}

it('normalizes a Site filter value to a sorted list of unique site ids', function ($value, array $expected) {
	expect(hmib_summary_site_list($value))->toBe($expected);
})->with(array(
	'all sites'               => array('-1', array()),
	'empty'                   => array('', array()),
	'null'                    => array(null, array()),
	'one site'                => array('7', array(7)),
	'no site'                 => array('0', array(0)),
	'combined and repeated'   => array('7, 3,0,3', array(0, 3, 7)),
	'all sites wins'          => array('3,-1', array()),
	'junk and negatives'      => array('x,,-4,2', array(2)),
	'array of ints'           => array(array(5, 1, '0'), array(0, 1, 5)),
	'array with non scalars'  => array(array(array(1), 4), array(4)),
));

it('binds the selected sites and matches devices without a site for No Site', function () {
	$params = array(9);

	expect(hmib_summary_site_sql(array(), 'hrs.host_id', $params))->toBe('');
	expect($params)->toBe(array(9));

	$sql = hmib_summary_site_sql(array(0, 3, 7), 'hrs.host_id', $params, ' WHERE ');

	expect($sql)->toBe(' WHERE hrs.host_id IN (SELECT hsite.id FROM host AS hsite LEFT JOIN sites AS ssite ON ssite.id = hsite.site_id WHERE hsite.site_id IN (?, ?) OR ssite.id IS NULL)');
	expect($params)->toBe(array(9, 3, 7));

	$params = array();

	expect(hmib_summary_site_sql(array(0), 'h.id', $params))->toBe(' AND h.id IN (SELECT hsite.id FROM host AS hsite LEFT JOIN sites AS ssite ON ssite.id = hsite.site_id WHERE ssite.id IS NULL)');
	expect($params)->toBe(array());
});

it('keys the memoized aggregates by scope, sites and the Devices the user may see', function () {
	expect(hmib_summary_cache_key(-1, array()))->toBe('-1||');
	expect(hmib_summary_cache_key(2, array(0, 4)))->toBe('2|0,4|');

	$GLOBALS['__test_config'] = array('auth_method' => '1');

	expect(hmib_summary_cache_key(2, array()))->toBe('2|| AND 1 = 0');
});

it('scopes the aggregates to the selected sites', function () {
	$seen = array();

	hmib_test_mock_db('db_fetch_row_prepared', 'plugin_hmib_hr', function ($sql, $params) use (&$seen) {
		$seen[] = array($sql, $params);

		return hmib_summary_test_stats();
	});

	hmib_summary_stats(201, array(0, 5));
	hmib_summary_stats(201, array(0, 5));
	hmib_summary_stats(-1, array(6));
	hmib_summary_storage_stats(-1, array(5));

	expect($seen)->toHaveCount(3);
	expect($seen[0][0])->toContain('WHERE hrs.host_type = ? AND hrs.host_id IN (SELECT hsite.id');
	expect($seen[0][1])->toBe(array(201, 5));
	expect($seen[1][0])->toContain('ON h.id = hrs.host_id' . "\n\t\t\t" . ' WHERE hrs.host_id IN (SELECT hsite.id');
	expect($seen[1][1])->toBe(array(6));
	expect($seen[2][0])->toContain('AND hrsto.host_id IN (SELECT hsite.id');
	expect($seen[2][1])->toBe(array(5));
});

it('takes the uptime distribution from hrSystemUptime, and the agent\'s uptime only where the host reports none', function () {
	$sql = '';

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', function ($query) use (&$sql) {
		$sql = $query;

		return hmib_summary_test_stats();
	});

	hmib_summary_stats(213);

	$uptime = 'CASE WHEN hrs.uptime > 0 THEN hrs.uptime WHEN hrs.sysUptime > 0 THEN hrs.sysUptime ELSE h.snmp_sysUpTimeInstance END';

	foreach (array('MIN' => 'minUptime', 'AVG' => 'avgUptime', 'MAX' => 'maxUptime') as $function => $alias) {
		expect($sql)->toContain("$function(CASE WHEN host_status >= 2 THEN $uptime END) AS $alias");
	}
});

it('renders every Fleet card body from the aggregates', function () {
	hmib_summary_test_mock(
		hmib_summary_test_stats(array('minSwap' => '1', 'avgSwap' => '95', 'maxSwap' => '99', 'down' => '1')),
		array('minPct' => '10', 'avgPct' => '75', 'maxPct' => '99', 'totalBytes' => '1099511627776', 'usedBytes' => '1125899906842624', 'volumes' => '4'),
		array(array('name' => 'Linux 5', 'devices' => '4'), array('name' => '<b>BSD</b>', 'devices' => '1')),
		array(array('name' => 'sshd', 'hosts' => '3', 'avgCpu' => '10', 'maxCpu' => '500', 'avgMem' => '100', 'maxMem' => '2048'))
	);

	expect(hmib_summary_card_body('overview', 202, array(3)))->toContain('ccTile ccTile--up')->toContain('8.00G');
	expect(hmib_summary_card_body('utilization', 202, array(3)))->toContain('Swap %')->toContain('ccBulletRange--down');
	expect(hmib_summary_card_body('status', 202, array(3)))->toContain('ccDonutSeg ccDonutSeg--down')->toContain('ccDonutSeg--none')->toContain('Recovering</span><span class="hmibPieValue">1 (17%)</span>');
	expect(hmib_summary_card_body('storage', 202, array(3)))->toContain('1.00T')->toContain('1.00P');
	expect(hmib_summary_card_body('uptime', 202, array(3)))->toContain('100:00:00');
	expect(hmib_summary_card_body('ostypes', 202, array(3)))->toContain('&lt;b&gt;BSD&lt;/b&gt;')->toContain('stroke-dasharray="79.50 20.50"')->toContain('<span class="hmibPieValue">1 (20%)</span>');
	expect(hmib_summary_card_body('top_cpu', 202, array(3)))->toContain('sshd')->toContain('data-sort-value="500"');
	expect(hmib_summary_card_body('top_memory', 202, array(3)))->toContain('2.00M');
	expect(hmib_summary_card_body('unknown', 202, array(3)))->toBe('');
});

it('lists the latest software changes of the Devices in scope on the Fleet card', function () {
	$bound = null;

	hmib_summary_test_mock(hmib_summary_test_stats(array()));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWInstalled_events', function ($sql, $params) use (&$bound) {
		$bound = $params;

		return array(array('host_id' => '7', 'description' => '<b>web</b>', 'name' => 'bash_5.2-2_amd64', 'previous' => 'bash_5.2-1_amd64', 'event' => 'upgraded', 'time' => '2026-12-29 01:00:00'));
	});

	expect(hmib_summary_card_body('software_changes', 202, array(3)))->toContain('&lt;b&gt;web&lt;/b&gt;')->toContain('title="bash_5.2-1_amd64"')->toContain('ccPill ccPill--warn');
	expect($bound)->toBe(array(202, 3));
});

it('renders the empty states of the Fleet cards', function () {
	hmib_summary_test_mock(hmib_summary_test_stats(array('avgCpu' => null, 'avgMem' => null)), array('volumes' => '0'));

	expect(hmib_summary_card_body('storage', 203))->toContain('No storage volumes detected in this scope.');
	expect(hmib_summary_card_body('top_cpu', 203))->toContain('No process statistics recorded.');
	expect(hmib_summary_card_body('software_changes', 203))->toContain('No software was installed, upgraded or removed.');
	expect(hmib_summary_card_body('utilization', 203))->toContain('N/A')->not->toContain('Swap %');

	hmib_test_reset_db_mocks();
	hmib_summary_test_mock(hmib_summary_test_stats(array('devices' => '0')));

	expect(hmib_summary_card_body('overview', 204))->toContain('No Host MIB devices in this scope yet.');
});

it('renders stat tiles as links to their list when they have one', function () {
	$html = hmib_dashboard_tiles(array(
		array('value' => '3', 'label' => 'Up', 'severity' => 'up', 'title' => 'List <these>', 'href' => '/cacti/plugins/hmib/hmib.php?action=devices&status=3'),
		array('value' => '<1>', 'label' => 'CPUs'),
	));

	expect($html)->toBe('<div class="ccTiles">'
		. '<a class="ccTile ccTile--up hmibDashTileLink" href="/cacti/plugins/hmib/hmib.php?action=devices&amp;status=3" title="List &lt;these&gt;"><span class="ccTileValue">3</span><span class="ccTileLabel">Up</span></a>'
		. '<div class="ccTile"><span class="ccTileValue">&lt;1&gt;</span><span class="ccTileLabel">CPUs</span></div>'
		. '</div>');
});

it('links the Fleet Overview status tiles to the Devices tab of the same scope', function () {
	hmib_summary_test_mock(hmib_summary_test_stats());

	$html = hmib_summary_card_body('overview', 210, array(0, 3));

	foreach (array(-1 => 'Devices', 3 => 'Up', 2 => 'Recovering', 1 => 'Down', 0 => 'Disabled') as $status => $label) {
		expect($html)->toContain('href="/cacti/plugins/hmib/hmib.php?action=devices&amp;ostype=210&amp;site=0%2C3&amp;status=' . $status . '&amp;template=-1&amp;process=-1&amp;filter=&amp;page=1" title="List these Devices"><span class="ccTileValue">');
		expect($html)->toContain('<span class="ccTileLabel">' . $label . '</span></a>');
	}

	expect(substr_count($html, 'hmibDashTileLink'))->toBe(5);
	expect($html)->toContain('<div class="ccTile"><span class="ccTileValue">8</span><span class="ccTileLabel">CPUs</span></div>');
	expect(hmib_summary_devices_url(-1, array(), 3))->toBe('/cacti/plugins/hmib/hmib.php?action=devices&ostype=-1&site=-1&status=3&template=-1&process=-1&filter=&page=1');
});

it('leaves the Fleet Overview tiles unlinked for a user without the Host MIB Viewer realm', function () {
	$GLOBALS['__test_config'] = array('auth_method' => '1');

	hmib_summary_test_mock(hmib_summary_test_stats());

	$html = hmib_summary_card_body('overview', 211);

	expect($html)->not->toContain('hmibDashTileLink');
	expect($html)->not->toContain('title=');
	expect($html)->toContain('<div class="ccTile ccTile--up"><span class="ccTileValue">3</span><span class="ccTileLabel">Up</span></div>');
});

it('derives the card severity the Intropage alarm follows', function () {
	hmib_summary_test_mock(hmib_summary_test_stats(array('down' => '2')), array('avgPct' => '95'));

	expect(hmib_summary_card_state('utilization', 205))->toBe('up');
	expect(hmib_summary_card_state('storage', 205))->toBe('down');
	expect(hmib_summary_card_state('status', 205))->toBe('down');
	expect(hmib_summary_card_state('overview', 205))->toBe('');

	hmib_test_reset_db_mocks();
	hmib_summary_test_mock(hmib_summary_test_stats(array('avgCpu' => null)), array('avgPct' => null));

	expect(hmib_summary_card_state('utilization', 206))->toBe('');
	expect(hmib_summary_card_state('storage', 206))->toBe('');
	expect(hmib_summary_card_state('status', 206))->toBe('recovering');

	hmib_test_reset_db_mocks();
	hmib_summary_test_mock(hmib_summary_test_stats(array('recovering' => '0')));

	expect(hmib_summary_card_state('status', 207))->toBe('up');

	hmib_test_reset_db_mocks();
	hmib_summary_test_mock(hmib_summary_test_stats(array('recovering' => '0', 'up' => '0')));

	expect(hmib_summary_card_state('status', 208))->toBe('');

	hmib_test_reset_db_mocks();

	expect(hmib_summary_card_state('status', 209))->toBe('');
});

it('cuts every Fleet card to a row budget and leaves the dashboard card whole', function () {
	$processes = array();

	for ($i = 1; $i <= 15; $i++) {
		$processes[] = array('name' => 'proc' . $i, 'hosts' => '1', 'avgCpu' => '1', 'maxCpu' => (string) (100 - $i), 'avgMem' => '1', 'maxMem' => '10');
	}

	hmib_summary_test_mock(
		hmib_summary_test_stats(array('minSwap' => '1', 'avgSwap' => '20', 'maxSwap' => '30')),
		array('minPct' => '10', 'avgPct' => '50', 'maxPct' => '80', 'totalBytes' => '1024', 'usedBytes' => '512', 'volumes' => '2'),
		array(array('name' => 'Linux 5', 'devices' => '4'), array('name' => 'BSD 14', 'devices' => '1')),
		$processes
	);

	$dashboard = hmib_summary_card_body('top_cpu', 211);

	expect(substr_count($dashboard, '<tr>'))->toBe(16);
	expect($dashboard)->not->toContain('more</a>');

	$panel = hmib_summary_card_body('top_cpu', 211, array(), 5);

	expect(substr_count($panel, '<tr>'))->toBe(4);
	expect($panel)->toContain('proc3</td>')->not->toContain('proc4</td>');
	expect($panel)->toContain('href="/cacti/plugins/hmib/hmib.php?action=summary_dashboard">+12 more</a>');

	expect(substr_count(hmib_summary_card_body('top_cpu', 211, array(), 20), '<tr>'))->toBe(16);

	$overview = hmib_summary_card_body('overview', 211, array(), 3);

	expect(substr_count($overview, 'ccTileValue'))->toBe(4);
	expect($overview)->toContain('+5 more');
	expect(hmib_summary_card_body('overview', 211, array(), 5))->not->toContain('more</a>');
	expect(substr_count(hmib_summary_card_body('overview', 211), 'ccTileValue'))->toBe(9);

	$utilization = hmib_summary_card_body('utilization', 211, array(), 2);

	expect(substr_count($utilization, 'class="ccBullet"'))->toBe(1);
	expect($utilization)->toContain('+3 more');
	expect(substr_count(hmib_summary_card_body('utilization', 211, array(), 4), 'class="ccBullet"'))->toBe(4);

	// The pie needs its legend, so the four statuses stay however small the panel.
	expect(substr_count(hmib_summary_card_body('status', 211, array(), 1), 'hmibPieRow'))->toBe(4);
	expect(substr_count(hmib_summary_card_body('status', 211), 'hmibPieRow'))->toBe(4);

	$storage = hmib_summary_card_body('storage', 211, array(), 3);

	expect(substr_count($storage, '<tr>'))->toBe(1);
	expect($storage)->toContain('+2 more');
	expect(substr_count(hmib_summary_card_body('storage', 211), '<tr>'))->toBe(3);

	// A pie keeps two slices however small the panel.
	expect(substr_count(hmib_summary_card_body('ostypes', 211, array(), 1), 'hmibPieRow'))->toBe(2);
	expect(substr_count(hmib_summary_card_body('ostypes', 211), 'hmibPieRow'))->toBe(2);
});

it('folds the smallest OS types into one Other slice: six slices at most, fewer in a panel', function () {
	// OS 1 runs on 9 Devices, OS 2 on 8 and so on to OS 8 on 2: 44 in all.
	$types = array_map(fn ($n) => array('name' => "OS $n", 'devices' => (string) (10 - $n)), range(1, 8));

	hmib_summary_test_mock(hmib_summary_test_stats(), null, $types);

	$GLOBALS['__test_format_i18n'] = true;

	try {
		$card = hmib_summary_card_body('ostypes', 212);

		expect(substr_count($card, 'hmibPieRow'))->toBe(6);
		expect($card)->toContain('OS 5')->not->toContain('OS 6')
			->toContain('ccStackChip--s6')->not->toContain('ccStackChip--s7')
			->toContain('Other (3 OS Types)</span><span class="hmibPieValue">9 (20%)</span>');

		$panel = hmib_summary_card_body('ostypes', 212, array(), 3);

		expect(substr_count($panel, 'hmibPieRow'))->toBe(3);
		expect($panel)->toContain('Other (6 OS Types)</span><span class="hmibPieValue">27 (61%)</span>');
	} finally {
		unset($GLOBALS['__test_format_i18n']);
	}

	// One OS type fills the circle, with no gap.
	expect(hmib_summary_pie(array(array('name' => 'Linux', 'devices' => 3))))->toContain('stroke-dasharray="100.00 0.00"')->toContain('3 (100%)');

	// One Device Down in a thousand still shows, at 1% of the circle taken from
	// the largest slice, with half of it for the gap. The legend keeps its share.
	$down = hmib_summary_pie(array(array('name' => 'Up', 'devices' => 999, 'tone' => 'up'), array('name' => 'Down', 'devices' => 1, 'tone' => 'down')));

	expect($down)->toContain('stroke-dasharray="98.50 1.50" stroke-dashoffset="0.00"')
		->toContain('stroke-dasharray="0.50 99.50" stroke-dashoffset="-99.00"')
		->toContain('Down</span><span class="hmibPieValue">1 (0.1%)</span>');

	// So do all the Devices in one status: the empty ones are only in the legend.
	$status = hmib_summary_pie(array(array('name' => 'Up', 'devices' => 3, 'tone' => 'up'), array('name' => 'Down', 'devices' => 0, 'tone' => 'down')));

	expect($status)->toContain('class="ccDonutSeg ccDonutSeg--up"')->toContain('stroke-dasharray="100.00 0.00"')
		->not->toContain('ccDonutSeg--down')
		->toContain('ccStackChip ccStackChip--down')->toContain('Down</span><span class="hmibPieValue">0 (0%)</span>');

	// Cacti's top-tab load keeps only the page up to the second '</title>', so a
	// slice tooltip cut the Fleet Dashboard off at its first pie.
	expect($down)->not->toContain('</title>');
});

it('adds a card newer than a saved Fleet layout once, and keeps it removed after that', function () {
	$GLOBALS['__test_user_settings']['hmib_summary_layout'] = json_encode(array('order' => array('ostypes', 'overview'), 'expanded' => array()));

	expect(hmib_summary_layout(-1)['order'])->toBe(array('ostypes', 'overview', 'restarts', 'software_changes'));

	$GLOBALS['__test_user_settings']['hmib_summary_layout'] = json_encode(array('order' => array('ostypes', 'overview'), 'expanded' => array(), 'seen' => array_keys(hmib_summary_card_meta())));

	expect(hmib_summary_layout(-1)['order'])->toBe(array('ostypes', 'overview'));
});

it('fits items to a row budget, keeping a row for the more line', function (int $count, ?int $rows, int $per_row, int $shown) {
	expect(hmib_summary_fit($count, $rows, $per_row))->toBe($shown);
})->with(array(
	'no budget'       => array(15, null, 1, 15),
	'fits'            => array(5, 5, 1, 5),
	'cut'             => array(15, 5, 1, 4),
	'one row'         => array(15, 1, 1, 1),
	'no rows'         => array(3, 0, 1, 1),
	'tiles fit'       => array(9, 5, 2, 9),
	'tiles cut'       => array(9, 3, 2, 4),
));

it('formats sizes, uptimes and bullets', function () {
	expect(hmib_memory(512))->toBe('512B');
	expect(hmib_memory(2048))->toBe('2.00K');
	expect(hmib_dashboard_severity(10))->toBe('up');
	expect(hmib_dashboard_severity(70))->toBe('recovering');
	expect(hmib_dashboard_severity_class('rec'))->toBe('warn');
	expect(hmib_dashboard_severity_class('dis'))->toBe('none');
	expect(hmib_dashboard_format_uptime(9000000))->toBe('001:01:00');
	expect(hmib_summary_bullet('X', null, 5.0, null, 0.0, 'none', 'number'))->toBe('<div class="ccBullet"><div class="ccBulletHead"><span class="ccBulletLabel">X</span><span class="ccBulletAvg">5</span></div><div class="ccBulletTrack"></div></div>');
});

it('remembers a requested Site filter and falls back to the saved one', function () {
	$GLOBALS['__test_user_settings']['hmib_summary_site'] = '4,0';

	expect(hmib_summary_resolve_sites(true))->toBe(array(0, 4));

	// The unit stub of get_filter_request_var() answers '', which is All Sites.
	$GLOBALS['__test_request']['site'] = '';

	expect(hmib_summary_resolve_sites())->toBe(array());
	expect($GLOBALS['__test_user_settings']['hmib_summary_site'])->toBe('4,0');
	expect(hmib_summary_resolve_sites(true))->toBe(array());
	expect($GLOBALS['__test_user_settings']['hmib_summary_site'])->toBe('-1');
});

it('offers the sites with visible Devices plus the selected ones', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM sites AS s', function ($sql, $params) {
		return array(array('sql' => $sql, 'params' => $params));
	});

	$all      = hmib_summary_site_options(array(0))[0];
	$selected = hmib_summary_site_options(array(0, 3, 8))[0];

	expect($all['params'])->toBe(array());
	expect($all['sql'])->not->toContain('OR s.id IN');
	expect($selected['params'])->toBe(array(3, 8));
	expect($selected['sql'])->toContain('OR s.id IN (?, ?)');
});

it('passes the selected sites to the card body and severity', function () {
	hmib_summary_test_mock(hmib_summary_test_stats());

	$card = hmib_summary_render_card('status', 210, false, array(2));

	expect($card)->toContain('data-severity="warn"')->toContain('hmibPie');
	expect(hmib_summary_render_card('nope', 210))->toBe('');
});

it('renders the Sites filter with All Sites first and core\'s select2 where Cacti ships it', function (bool $select2, string $widget) {
	$base = sys_get_temp_dir() . '/hmib-sites-' . uniqid();
	mkdir($base . '/include/js', 0777, true);

	if ($select2) {
		touch($base . '/include/js/select2.js');
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM sites AS s', array(array('id' => '7', 'name' => 'North <b>'), array('id' => '9', 'name' => 'South')));

	$restore = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = $base;

	try {
		$all      = hmib_summary_site_filter(array());
		$selected = hmib_summary_site_filter(array(0, 9, 12));
	} finally {
		$GLOBALS['config']['base_path'] = $restore;

		if ($select2) {
			unlink($base . '/include/js/select2.js');
		}

		rmdir($base . '/include/js');
		rmdir($base . '/include');
		rmdir($base);
	}

	expect($all)->toContain('<select id="site" class="hmibSiteFilter ' . $widget . '" multiple="multiple"');
	expect($all)->toContain('data-select-all-value="-1"');
	expect($all)->toContain('<option value="-1" selected>All Sites</option><option value="0">No Site</option><option value="7">North &lt;b&gt;</option><option value="9">South</option></select>');
	expect($selected)->toContain('<option value="-1">All Sites</option><option value="0" selected>No Site</option><option value="7">North &lt;b&gt;</option><option value="9" selected>South</option><option value="12" selected>Site 12 (deleted)</option></select>');
})->with(array(
	'Cacti with select2'    => array(true, 'select2-multi-count'),
	'Cacti without select2' => array(false, 'multiselect'),
));

it('keeps All Sites exclusive in the Sites filter script', function () {
	$node = trim((string) shell_exec('command -v node 2>/dev/null'));

	if ($node === '') {
		$this->markTestSkipped('Node.js is not installed');
	}

	exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/site_filter.cjs') . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output));
});