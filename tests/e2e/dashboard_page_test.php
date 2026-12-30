<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for the per-device Dashboard and the Fleet (Summary)
 * Dashboard: every card is rendered against a device (or fleet scope) that both
 * has data and lacks it, so the data-present charts and the friendly empty
 * states are both exercised. The single-card AJAX endpoints are used to drive
 * the expanded state and the per-scope empty branches the full page cannot
 * reach on its own. See tests/support/e2e.php and tests/support/fixtures.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_DASH_TABLES = array(
	'host',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrStorage',
	'plugin_hmib_hrProcessor',
	'plugin_hmib_hrDevices',
	'plugin_hmib_hrSWInstalled',
	'sites',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_DASH_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');
	hmib_fx_type(2, '.1.3.5', 'Windows', 'Windows', '11');
	hmib_fx_type(3, '.1.3.9', 'BSD', 'BSD', '14');

	// Rich, up device: every device card has data to chart.
	hmib_fx_host(9101, 'rich-host', 3);
	hmib_fx_system_full(9101, 1);
	hmib_fx_processor(9101, 1, 20);
	hmib_fx_processor(9101, 2, 80);
	hmib_fx_storage(9101, 1, '/', 1000000, 400000);
	hmib_fx_storage(9101, 2, '/var', 500000, 450000);
	hmib_fx_process(9101, 1, 'sshd', array('cpu' => 1200, 'memory' => 2048));
	hmib_fx_process(9101, 2, 'httpd', array('cpu' => 9000, 'memory' => 16384));
	hmib_fx_process(9101, 3, 'cron', array('cpu' => 50, 'memory' => 512));
	hmib_fx_history(9101, 'sshd', 86400);
	hmib_fx_history(9101, 'httpd', 43200);
	hmib_fx_hw_device(9101, 1, 'eth0', 2, 0);
	hmib_fx_hw_device(9101, 2, 'sda', 2, 3);
	hmib_fx_software(9101, 1, 'openssl');
	hmib_fx_software(9101, 2, 'nginx');

	// Minimal, up device (OS type 2): a system row exists so the dashboard
	// opens, but every table-backed card renders its empty state and swap is
	// not configured.
	hmib_fx_host(9102, 'min-host', 3);
	hmib_fx_system(9102, 2, 'Minimal', '.1.3.5', array('cpu' => 0));

	// Down device (OS type 3) whose only storage belongs to a device that is
	// not up: the Fleet storage card has volumes to count but no live average.
	hmib_fx_host(9104, 'down-host', 1);
	hmib_fx_system(9104, 3, 'Down', '.1.3.9', array('status' => 1));
	hmib_fx_storage(9104, 1, '/', 1000, 500);

	// A system row whose host row is gone: the device dashboard still opens
	// (the host is still "known" to Host MIB) but the join yields no system, so
	// the defensive empty states in every card render.
	hmib_fx_system_full(9199, 1);
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_DASH_TABLES));

/** POST to a single-card AJAX endpoint and return the decoded JSON. */
function hmib_dash_card($path, $fields) {
	$response = hmib_e2e_post($GLOBALS['__hmib_e2e'], $path, $fields);

	expect($response['status'])->toBe(200);

	$json = json_decode($response['body'], true);

	expect($json)->toBeArray();
	expect(isset($json['error']))->toBeFalse();

	return $json;
}

it('renders a dashboard page with its expected markup', function (string $url, array $needles) {
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], $url);

	hmib_e2e_assert_clean($page);

	foreach ($needles as $needle) {
		expect($page['body'] . ' ' . $page['text'])->toContain($needle);
	}
})->with(array(
	'device cards with data' => array(
		'hmib.php?action=dashboard&header=false&device=9101',
		array('ccGrid', 'ccGauge', 'ccBar', 'openssl', 'sshd'),
	),
	'device empty states' => array(
		'hmib.php?action=dashboard&header=false&device=9102',
		array('ccEmpty', 'No swap configured on this device.', 'Unlimited'),
	),
	'device with a missing host row' => array(
		'hmib.php?action=dashboard&header=false&device=9199',
		array('ccGrid', 'No system information has been collected for this device yet.'),
	),
	'fleet cards with data' => array(
		'hmib.php?action=summary_dashboard&header=false&ostype=-1',
		array('ccGrid', 'ccTile', 'ccBullet', 'ccStack', 'hmibPie', 'ccMiniBar'),
	),
));

it('shows the time, boot parameters and process table use a Device reports, and Unknown for a time it does not', function () {
	hmib_test_sql("UPDATE plugin_hmib_hrSystem SET date = '2026-03-30 01:57:28', initLoadParams = 'BOOT_IMAGE=/vmlinuz quiet <b>' WHERE host_id = 9101");

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&header=false&device=9101');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain('<tr><th>System Time</th><td>2026-03-30 01:57:28</td></tr>');
	expect($page['body'])->toContain('<tr><th>Boot Parameters</th><td>BOOT_IMAGE=/vmlinuz quiet &lt;b&gt;</td></tr>');
	expect($page['body'])->toContain('<tr><th>Process Table</th><td>120 of 512 (23.4%)</td></tr>');

	// No time, no boot parameters and no process limit.
	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=dashboard&header=false&device=9102');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain('<tr><th>System Time</th><td>Unknown</td></tr>');
	expect($page['body'])->not->toContain('Boot Parameters');
	expect($page['body'])->not->toContain('Process Table');
});

it('renders a single card expanded over AJAX', function (string $path, array $fields, string $card) {
	$json = hmib_dash_card($path, $fields);

	expect($json['card'])->toBe($card);
	expect($json['html'])->toContain('ccCardExpanded');
	expect($json['html'])->toContain('data-expanded="1"');
})->with(array(
	'device card' => array('hmib.php?action=dashboard_card', array('device' => 9101, 'card' => 'processors', 'expanded' => '1'), 'processors'),
	'fleet card'  => array('hmib.php?action=summary_card', array('ostype' => -1, 'card' => 'top_memory', 'expanded' => '1'), 'top_memory'),
));

it('adds a Fleet card released since the layout was saved once, and keeps it removed after that', function () {
	$user   = (int) hmib_test_sql('SELECT id FROM user_auth WHERE username = ?', array('hmibe2eadmin'))->fetchColumn();
	$layout = json_encode(array('order' => array('overview', 'ostypes'), 'expanded' => array()));
	$page   = fn () => hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=summary_dashboard&header=false&ostype=-1')['body'];

	// A layout saved before Fleet layouts recorded the cards the user had seen.
	hmib_test_sql('REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)', array($user, 'hmib_summary_layout', $layout));

	try {
		expect($page())->toContain('data-card="restarts"');

		$saved = hmib_e2e_post($GLOBALS['__hmib_e2e'], 'hmib.php?action=summary_layout', array('layout' => $layout));

		expect(json_decode($saved['body'], true))->toBe(array('ok' => true));
		expect($page())->not->toContain('data-card="restarts"');
	} finally {
		hmib_test_sql('DELETE FROM settings_user WHERE user_id = ? AND name = ?', array($user, 'hmib_summary_layout'));
	}
});

it('ranks the Top Processes card by current CPU and leaves out kernel threads', function () {
	// rich-host has 2 processors: 151% of one core is 75.5% of the host.
	hmib_test_sql("UPDATE plugin_hmib_hrSWRun SET cpu_percent = 151, perf_time = UNIX_TIMESTAMP() WHERE host_id = 9101 AND name = 'cron'");
	hmib_test_sql("UPDATE plugin_hmib_hrSWRun SET cpu_percent = 20, perf_time = UNIX_TIMESTAMP() WHERE host_id = 9101 AND name = 'httpd'");
	hmib_fx_process(9101, 9, 'kthreadd', array('type' => 2, 'cpu' => 999999, 'cpu_percent' => 400));

	$html = hmib_dash_card('hmib.php?action=dashboard_card', array('device' => 9101, 'card' => 'processes', 'expanded' => '1'))['html'];

	expect($html)->toContain('CPU %');
	expect($html)->toContain('75.5');
	expect(strpos($html, 'cron'))->toBeLessThan(strpos($html, 'httpd'));
	expect($html)->not->toContain('kthreadd');
	expect($html)->toMatch('/sshd<\/td><td[^>]*>—<\/td>/');
});

it('shows the Fleet empty state for a scope with no devices', function () {
	$json = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => 0, 'card' => 'overview'));

	expect($json['html'])->toContain('No Host MIB devices in this scope yet.');
});

it('shows empty Fleet storage and process cards for a scope that has neither', function () {
	$storage = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => 2, 'card' => 'storage'));
	$top     = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => 2, 'card' => 'top_cpu'));

	expect($storage['html'])->toContain('No storage volumes detected in this scope.');
	expect($top['html'])->toContain('No process statistics recorded.');
});

it('renders a Fleet storage bullet when the only volumes are on a down device', function () {
	$json = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => 3, 'card' => 'storage'));

	expect($json['card'])->toBe('storage');
	expect($json['html'])->toContain('ccBullet');
});

it('scopes the Fleet cards to the selected Cacti sites', function (string $site, string $card, array $present, array $absent) {
	hmib_fx_site(9801, 'North', array(9101));
	hmib_fx_site(9802, 'South', array(9102));
	hmib_test_sql('UPDATE host SET site_id = 0 WHERE id = 9104');

	$json = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => -1, 'site' => $site, 'card' => $card));

	foreach ($present as $needle) {
		expect($json['html'])->toContain($needle);
	}

	foreach ($absent as $needle) {
		expect($json['html'])->not->toContain($needle);
	}
})->with(array(
	'one site'        => array('9801', 'ostypes', array('Linux 5'), array('Windows', 'BSD')),
	'no site'         => array('0', 'ostypes', array('BSD 14'), array('Linux', 'Windows')),
	'combined sites'  => array('9802,0', 'ostypes', array('Windows 11', 'BSD 14'), array('Linux')),
	'all sites'       => array('-1', 'ostypes', array('Linux 5', 'Windows 11', 'BSD 14'), array()),
	'an unknown site' => array('9899', 'overview', array('No Host MIB devices in this scope yet.'), array()),
));

it('offers the Cacti sites in a multi-select Site filter and remembers the selection', function () {
	hmib_fx_site(9801, 'North <b>', array(9101));
	hmib_fx_site(9802, 'South', array(9102));
	hmib_fx_site(9803, 'Empty');

	try {
		$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=summary_dashboard&header=false&ostype=-1&site=9802,0');

		hmib_e2e_assert_clean($page);
		expect($page['body'])->toContain('<select id="site" class="hmibSiteFilter ');
		expect($page['body'])->toContain('data-select-all-value="-1"');
		expect($page['body'])->toContain('<option value="-1">All Sites</option><option value="0" selected>No Site</option>');
		expect($page['body'])->toContain('<option value="0" selected>No Site</option>');
		expect($page['body'])->toContain('<option value="9801">North &lt;b&gt;</option>');
		expect($page['body'])->toContain('<option value="9802" selected>South</option>');
		expect($page['body'])->not->toContain('Empty</option>');
		expect($page['body'])->toContain('data-site="0,9802"');

		$again = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=summary_dashboard&header=false');

		expect($again['body'])->toContain('data-site="0,9802"');
	} finally {
		$reset = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=summary_dashboard&header=false&site=-1');
	}

	expect($reset['body'])->toContain('data-site="-1"');
	expect($reset['body'])->toContain('<option value="-1" selected>All Sites</option><option value="0">No Site</option>');
});

it('opens the Devices behind each Fleet Overview status tile on the Devices tab', function (string $site, array $expected) {
	hmib_fx_host(9105, 'rec-host', 2);
	hmib_fx_system(9105, 1, 'Recovering', '.1.3.6', array('status' => 2));
	hmib_fx_host(9106, 'off-host', 0);
	hmib_fx_system(9106, 2, 'Off', '.1.3.5', array('status' => 0));
	hmib_fx_site(9801, 'North', array(9101, 9105));
	hmib_fx_site(9802, 'South', array(9102));
	hmib_test_sql('UPDATE host SET site_id = 0 WHERE id IN (9104, 9106)');

	// A filter left on the Devices tab must not hide Devices a tile counts.
	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=devices&header=false&filter=rich&template=-1&status=3');

	$json = hmib_dash_card('hmib.php?action=summary_card', array('ostype' => -1, 'site' => $site, 'card' => 'overview'));

	preg_match_all('#<a class="ccTile[^"]*hmibDashTileLink" href="([^"]+)" title="List these Devices"><span class="ccTileValue">(\d+)</span><span class="ccTileLabel">([^<]+)</span></a>#', $json['html'], $tiles, PREG_SET_ORDER);

	expect(array_column($tiles, 3))->toBe(array_keys($expected));
	expect($json['html'])->toContain('<div class="ccTile"><span class="ccTileValue">');

	foreach ($tiles as $tile) {
		$href = html_entity_decode($tile[1]);

		expect($href)->toStartWith('/cacti/plugins/hmib/hmib.php?action=devices&');

		$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], substr($href, strlen('/cacti/plugins/hmib/')) . '&header=false');

		hmib_e2e_assert_clean($page);
		preg_match_all("/href='[^']*action=dashboard&amp;reset=1&amp;device=(\\d+)'/", $page['body'], $rows);

		$listed = array_map('intval', $rows[1]);
		sort($listed);

		expect($listed)->toBe($expected[$tile[3]]);
		expect((int) $tile[2])->toBe(count($listed));
	}
})->with(array(
	'all sites' => array('-1', array('Devices' => array(9101, 9102, 9104, 9105, 9106), 'Up' => array(9101, 9102), 'Recovering' => array(9105), 'Down' => array(9104), 'Disabled' => array(9106))),
	'one site'  => array('9801', array('Devices' => array(9101, 9105), 'Up' => array(9101), 'Recovering' => array(9105), 'Down' => array(), 'Disabled' => array())),
	'sites'     => array('9802,0', array('Devices' => array(9102, 9104, 9106), 'Up' => array(9102), 'Recovering' => array(), 'Down' => array(9104), 'Disabled' => array(9106))),
));

it('offers the Fleet Dashboard sites in the Devices tab search', function () {
	hmib_fx_site(9801, 'North <b>', array(9101));
	hmib_fx_site(9802, 'South', array(9102));
	hmib_test_sql('UPDATE host SET site_id = 0 WHERE id = 9104');

	$base    = 'hmib.php?action=devices&header=false&status=-1&ostype=-1&template=-1&process=-1&filter=&site=';
	$several = hmib_e2e_get($GLOBALS['__hmib_e2e'], $base . '9802,0');

	hmib_e2e_assert_clean($several);
	expect(hmib_e2e_search($several)['fields']['site']['choices'])->toContain(array('9801', 'North <b>'), array('0', 'No Site'));
	expect(hmib_e2e_conditions($several))->toBe(array(array(array('site', '=', '0'), array('site', '=', '9802'))));
	expect($several['text'])->toContain('down-host');
	expect($several['text'])->not->toContain('rich-host');

	expect(hmib_e2e_conditions(hmib_e2e_get($GLOBALS['__hmib_e2e'], $base . '9801')))->toBe(array(array('site', '=', '9801')));

	$none = hmib_e2e_get($GLOBALS['__hmib_e2e'], $base . '0');

	expect($none['text'])->toContain('down-host');
	expect($none['text'])->not->toContain('rich-host');

	$all = hmib_e2e_get($GLOBALS['__hmib_e2e'], $base . '-1');

	expect(hmib_e2e_conditions($all))->toBe(array());
	expect($all['text'])->toContain('rich-host');
});
