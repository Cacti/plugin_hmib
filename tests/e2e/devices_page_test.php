<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for the Devices, Processes and Graphs tabs: the action
 * links on each device row, followed through to the page they open, and the
 * graph links built for one device. See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_DEVICE_TABLES = array(
	'host',
	'graph_local',
	'host_template',
	'snmp_query',
	'graph_templates',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrSWInstalled',
	'plugin_hmib_hrSWInstalled_events',
	'plugin_hmib_hrDevices',
	'plugin_hmib_hrStorage',
	'plugin_hmib_hrFS',
	'plugin_hmib_hrSWRun_events',
);

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_DEVICE_TABLES);

	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, 'beta');
	hmib_fx_system(9001, 1, 'Linux box', '.1.3.6', array('users' => 3, 'cpu' => 10, 'processes' => 50, 'mem' => 40));
	hmib_fx_system(9002, 1, 'Linux box', '.1.3.6', array('cpu' => 20));
	hmib_fx_process(9001, 1, 'alphad', array('cpu' => 100));
	hmib_fx_process(9002, 1, 'betad', array('cpu' => 50));
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_DEVICE_TABLES));

function hmib_e2e_page($action, $query = '', $role = 'admin') {
	return hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&filter=' . $query, $role);
}

/** The links to a page that name a device, as the row glyphs do. */
function hmib_e2e_links($body, $action) {
	preg_match_all("/href='([^']*action=" . $action . "[^']*device=[^']*)'/", html_entity_decode($body), $matches);

	return array_values(array_unique($matches[1]));
}

it('lists every device with its row actions', function () {
	$page = hmib_e2e_page('devices');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('alpha');
	expect($page['text'])->toContain('beta');
	expect(hmib_e2e_links($page['body'], 'running'))->toHaveCount(2);
});

it('opens the processes of one device from the glyph on its row', function () {
	$links = hmib_e2e_links(hmib_e2e_page('devices')['body'], 'running');

	expect($links)->toContain('/cacti/plugins/hmib/hmib.php?action=running&reset=1&device=9001');

	$opened = hmib_e2e_get($GLOBALS['__hmib_e2e'], substr($links[0], strlen('/cacti/plugins/hmib/')) . '&header=false');

	hmib_e2e_assert_clean($opened);
	expect($opened['text'])->toContain('alphad');
	expect($opened['text'])->not->toContain('betad');
});

it('opens every other glyph target on the device row', function (string $action) {
	$link = hmib_e2e_links(hmib_e2e_page('devices')['body'], $action)[0];

	$opened = hmib_e2e_get($GLOBALS['__hmib_e2e'], substr($link, strlen('/cacti/plugins/hmib/')) . '&header=false');

	hmib_e2e_assert_clean($opened);
})->with(array('storage', 'hardware', 'software', 'dashboard'));

it('lists the running processes of all devices and of one device', function () {
	$all = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=-1&filter=');
	$one = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=9002&filter=');

	hmib_e2e_assert_clean($all);
	expect($all['text'])->toContain('alphad');
	expect($all['text'])->toContain('betad');
	expect($one['text'])->toContain('betad');
	expect($one['text'])->not->toContain('alphad');
});

/** The Running Processes page of one device, its stored filters cleared first. */
function hmib_e2e_running($query = '') {
	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&clear=true');

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=9001' . $query);

	hmib_e2e_assert_clean($page);

	return $page + array('html' => html_entity_decode($page['body'], ENT_QUOTES | ENT_HTML5));
}

it('shows each process\'s share of the host CPU and memory', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET numCpus = 4, memSize = 1073741824 WHERE host_id = 9001');
	// 202% of one core of 4, and 267387 KB of 1 GB.
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET cpu_percent = 202, perf_time = UNIX_TIMESTAMP(), perfMemory = 267387 WHERE host_id = 9001');

	$page = hmib_e2e_running();

	expect($page['text'])->toContain('50.5');
	expect($page['text'])->toContain('25.5');
});

it('shows a dash where CPU or memory could not be measured', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET numCpus = 0, memSize = 0 WHERE host_id = 9001');
	hmib_fx_process(9001, 2, 'gammad');

	$page = hmib_e2e_running();

	expect($page['text'])->toContain('gammad');
	expect($page['text'])->toContain('—');
});

it('shows the CPU % of one processor for a Device that reports no processors', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET numCpus = 0 WHERE host_id = 9001');
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET cpu_percent = 42.5, perf_time = UNIX_TIMESTAMP() WHERE host_id = 9001');

	expect(hmib_e2e_running()['text'])->toContain('42.5');
});

it('shows a dash for a CPU % measured more than three performance collections ago', function () {
	// The performance collection runs every 300 seconds by default.
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET cpu_percent = 73.3, perf_time = UNIX_TIMESTAMP() - 960 WHERE host_id = 9001');

	$page = hmib_e2e_running();

	expect($page['text'])->not->toContain('73.3');
	expect($page['text'])->toContain('—');
});

it('shows a dash for CPU % while the performance collector of the OS type is disabled', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSystemTypes SET hrSWRunPerf_freq = -1 WHERE id = 1');
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET cpu_percent = 73.3, perf_time = UNIX_TIMESTAMP() WHERE host_id = 9001');

	expect(hmib_e2e_running()['text'])->not->toContain('73.3');
});

it('shows a dash in the health line for what was not measured', function () {
	$page = hmib_e2e_running();

	expect($page['text'])->toContain('CPU %: —');
	expect($page['text'])->toContain('Mem %: —');
});

it('sorts the busiest process first by default', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET cpu_percent = 10, perf_time = UNIX_TIMESTAMP() WHERE host_id = 9001');
	hmib_fx_process(9001, 2, 'busyd', array('cpu_percent' => 90));

	$page = hmib_e2e_running();

	expect(strpos($page['text'], 'busyd'))->toBeLessThan(strpos($page['text'], 'alphad'));
});

it('pages through processes of the same CPU % without repeating or skipping one', function () {
	// None measured yet, as just after the upgrade.
	hmib_fx_bulk_processes(9001, 39);

	// A change of the rows starts again at page 1, so they are set first.
	hmib_e2e_running('&rows=10');

	$seen = array();

	foreach (array(1, 2, 3, 4) as $page) {
		$response = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&device=9001&rows=10&page=' . $page);

		hmib_e2e_assert_clean($response);
		preg_match_all('/\b(?:proc\d+|alphad)\b/', $response['text'], $names);
		$seen = array_merge($seen, array_unique($names[0]));
	}

	sort($seen);

	expect($seen)->toBe(array_values(array_unique($seen)));
	expect($seen)->toHaveCount(40);
});

it('filters on a process name with punctuation', function () {
	hmib_fx_process(9001, 5, '(sd-pam)');

	$page = hmib_e2e_running('&process=' . rawurlencode('(sd-pam)'));

	expect($page['text'])->toContain('(sd-pam)');
	expect($page['text'])->toContain('Processes: 1');
});

it('counts the restarts and stops of the last 7 days and links them to the process events', function () {
	hmib_fx_event(9001, 'alphad', 'restart', 60);
	hmib_fx_event(9001, 'alphad', 'stop', 120);
	hmib_fx_event(9001, 'alphad', 'start', 60);
	hmib_fx_event(9001, 'alphad', 'restart', 8 * 86400);

	$page = hmib_e2e_running();

	expect($page['html'])->toMatch("/action=events&reset=1&device=9001&process=alphad&range=7&view=events'>2<\/a>/");
});

it('counts the restarts of the chosen Device only, also when the list shows every Device', function () {
	hmib_fx_event(9001, 'alphad', 'restart', 60);
	hmib_fx_event(9002, 'alphad', 'restart', 60);
	hmib_fx_event(9002, 'alphad', 'stop', 120);

	$link = "/action=events&reset=1&device=9001&process=alphad&range=7&view=events'>1<\\/a>/";

	expect(hmib_e2e_running()['html'])->toMatch($link);
	expect(hmib_e2e_running('&device=-1')['html'])->toMatch($link);
});

it('escapes the process name in the restarts link', function () {
	hmib_fx_process(9001, 3, "a'b&c<d>");
	hmib_fx_event(9001, "a'b&c<d>", 'restart', 60);

	$page = hmib_e2e_running();

	expect($page['html'])->toContain('process=a%27b%26c%3Cd%3E&range=7');
	expect($page['body'])->not->toContain('<d>');
});

it('keeps the full path and parameters in the cell\'s tooltip', function () {
	$parameters = str_repeat('x', 100) . "'q";

	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET parameters = ? WHERE host_id = 9001', array($parameters));

	$page = hmib_e2e_running();

	expect($page['body'])->toContain('hmibEllipsis');
	expect($page['body'])->toContain("title='" . html_escape($parameters) . "'");
});

it('sorts by every new column', function (string $column) {
	$page = hmib_e2e_running('&sort_column=' . $column . '&sort_direction=DESC');

	expect($page['text'])->toContain('alphad');
})->with(array('cpu_pct', 'mem_pct', 'restarts', 'perfCpu', 'run_time'));

it('hides kernel threads unless asked', function () {
	hmib_fx_process(9001, 2, 'kworker', array('type' => 2));
	hmib_fx_process(9001, 3, 'geom', array('type' => 3));

	$hidden = hmib_e2e_running();
	$shown  = hmib_e2e_running('&kernel=1');

	expect($hidden['text'])->toContain('alphad');
	expect($hidden['text'])->not->toContain('kworker');
	expect($hidden['text'])->not->toContain('geom');
	expect($shown['text'])->toContain('alphad');
	expect($shown['text'])->toContain('kworker');
	expect($shown['text'])->toContain('geom');
});

it('shows the kernel threads of a chosen status, as Linux types its zombies as kernel threads', function () {
	// Net-SNMP gives a zombie, whose command line is empty, the operating system type.
	hmib_fx_process(9001, 2, 'defunctd', array('type' => 2, 'status' => 4));

	expect(hmib_e2e_running('&status=4')['text'])->toContain('defunctd');
});

it('shows the kernel threads of a chosen process', function () {
	hmib_fx_process(9001, 2, 'kworker', array('type' => 2));

	expect(hmib_e2e_running('&process=kworker')['text'])->toContain('kworker');
});

it('narrows the list to one status', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET status = 2 WHERE host_id = 9001');
	hmib_fx_process(9001, 2, 'zombied', array('status' => 4));

	$page = hmib_e2e_running('&status=4');

	expect($page['text'])->toContain('zombied');
	expect($page['text'])->not->toContain('alphad');
});

it('sums the processes, the not runnable and the invalid ones in the health line', function () {
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET status = 3 WHERE host_id = 9001');
	hmib_fx_process(9001, 2, 'zombie1', array('status' => 4));
	hmib_fx_process(9001, 3, 'zombie2', array('status' => 4));

	// Events must not multiply the process they are counted for.
	hmib_fx_event(9001, 'alphad', 'restart', 60);
	hmib_fx_event(9001, 'alphad', 'restart', 120);
	hmib_fx_event(9001, 'alphad', 'stop', 180);

	$one = hmib_e2e_running();
	$all = hmib_e2e_running('&device=-1');

	expect($one['text'])->toContain('Processes: 3');
	expect($one['text'])->toContain('Not Runnable: 1');
	expect($one['text'])->toContain('Invalid: 2');
	expect($one['text'])->toContain('CPU %:');
	expect($all['text'])->not->toContain('CPU %:');
});

it('lists only the rows of the Device chosen by the Device, template or OS type filter', function (string $action, string $row, string $filter) {
	$template = hmib_fx_template_row('host_template', str_repeat('f', 32), 'Beta servers');

	// beta alone has the template and an OS type Host MIB does not know.
	hmib_test_sql('UPDATE host SET host_template_id = ? WHERE id = 9002', array($template));
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 99 WHERE host_id = 9002');

	foreach (array(9001 => 'alpha', 9002 => 'beta') as $id => $name) {
		hmib_fx_hw_device($id, 1, $name . ' disk');
		hmib_fx_storage($id, 1, '/' . $name, 1000, 500);
		hmib_fx_software($id, 1, $name . '-tools');
	}

	$page = hmib_e2e_page($action, str_replace('{template}', (string) $template, $filter));

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain(sprintf($row, 'beta'))->not->toContain(sprintf($row, 'alpha'));
})->with(array(
	'hardware' => array('hardware', '%s disk'),
	'storage'  => array('storage', '/%s'),
	'software' => array('software', '%s-tools'),
))->with(array(
	'device'          => '&device=9002',
	'template'        => '&template={template}',
	'unknown OS type' => '&ostype=0',
));

it('links the device graph counts to that device only', function () {
	$ids = hmib_fx_templates();

	hmib_test_sql('INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (601, 9001, ?, ?, 0), (602, 9002, ?, ?, 0)', array($ids['cpu_dq'], '1', $ids['cpu_dq'], '1'));

	$page = hmib_e2e_page('devices');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain('graph_add=601&amp;');
	expect($page['body'])->toContain('graph_add=602&amp;');
	expect($page['body'])->not->toContain('graph_add=601,602');
});

it('shows no graph link for a device that has no graphs', function () {
	$ids = hmib_fx_templates();

	hmib_test_sql('INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (603, 9001, ?, ?, 0)', array($ids['cpu_dq'], '1'));

	$page = hmib_e2e_page('devices');

	expect($page['body'])->toContain('graph_add=603&amp;');
	expect(substr_count($page['body'], 'graph_add=603'))->toBe(substr_count($page['body'], 'graph_add=603&amp;'));
});

it('shows a user graphs of the selected devices on the Graphs tab', function () {
	$ids = hmib_fx_templates();

	hmib_test_sql('INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (604, 9001, ?, ?, ?)', array($ids['cpu_dq'], '1', $ids['users_gt']));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=graphs&header=false&reset=1&style=selective&graph_add=604&graph_list=&graph_template_id=0&filter=');

	hmib_e2e_assert_clean($page);
});

it('falls back to the default order for a sort column the tab does not show', function (string $action, string $row) {
	hmib_test_sql('UPDATE plugin_hmib_hrSWRun SET path = ? WHERE host_id = 9001', array('/opt/runpath'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, last_seen) VALUES (9001, ?, ?)', array('alphad', '2001-02-03 04:05:06'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWInstalled (host_id, `index`, name) VALUES (9001, 1, ?)', array('alpha-tools'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrDevices (host_id, `index`, description) VALUES (9001, 1, ?)', array('alpha disk'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, description, size) VALUES (9001, 1, ?, 10)', array('/alpha'));

	// the tab keeps its filters in the session, so start from its defaults
	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	$page = hmib_e2e_page($action, '&sort_column=nosuchcolumn&sort_direction=DESC');

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	hmib_e2e_assert_clean($page);
	expect(html_entity_decode($page['body']))->toContain($row);
})->with(array(
	'devices'  => array('devices', 'action=running&reset=1&device=9001'),
	'running'  => array('running', '/opt/runpath'),
	'history'  => array('history', '2001-02-03 04:05:06'),
	'hardware' => array('hardware', 'alpha disk'),
	'storage'  => array('storage', '/alpha'),
	'software' => array('software', 'alpha-tools'),
));

it('lists only the software installed or upgraded in the chosen days', function (string $changed, array $shown) {
	foreach (array('old-tools', 'new-tools', 'same-tools') as $i => $name) {
		hmib_fx_software(9001, $i + 1, $name);
	}

	hmib_test_sql("INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, event, time) VALUES
		(9001, 'old-tools', 'upgraded', NOW() - INTERVAL 10 DAY), (9001, 'new-tools', 'installed', NOW() - INTERVAL 1 HOUR),
		(9001, 'same-tools', 'removed', NOW()), (9002, 'same-tools', 'installed', NOW())");

	$page = hmib_e2e_page('software', '&reset=1&change_days=' . $changed);

	hmib_e2e_assert_clean($page);

	foreach (array('old-tools', 'new-tools', 'same-tools') as $name) {
		expect(str_contains($page['text'], $name))->toBe(in_array($name, $shown, true), $name);
	}
})->with(array(
	'any time'     => array('-1', array('old-tools', 'new-tools', 'same-tools')),
	'last 7 days'  => array('7', array('new-tools')),
	'last 30 days' => array('30', array('old-tools', 'new-tools')),
));

it('links a row to the Device only for a user who may edit Devices', function (string $action) {
	hmib_fx_history(9001, 'alphad', 3600);
	hmib_fx_software(9001, 1, 'alpha-tools');
	hmib_fx_hw_device(9001, 1, 'alpha disk');
	hmib_fx_storage(9001, 1, '/alpha', 1000, 500);

	// Realm 3 is Cacti's Device management.
	$password = hmib_e2e_create_user('hmibe2edevedit', array(102, 3));

	$GLOBALS['__hmib_e2e']['cookies']['edit'] = hmib_e2e_login($GLOBALS['__hmib_e2e']['server'], 'hmibe2edevedit', $password);

	$link = 'host.php?action=edit&amp;id=9001"';
	$page = hmib_e2e_page($action, '', 'edit');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain($link);
	expect(hmib_e2e_page($action, '', 'viewer')['body'])->not->toContain($link);
})->with(array('devices', 'running', 'history', 'hardware', 'storage', 'software'));

it('offers in the Device filter only the devices of the chosen OS type', function (string $action) {
	hmib_fx_type(2, '.1.3.7', 'Windows', 'Windows', '10');
	hmib_test_sql('UPDATE plugin_hmib_hrSystem SET host_type = 2 WHERE host_id = 9002');

	$template = hmib_fx_template_row('host_template', str_repeat('e', 32), 'Server <b>');

	hmib_test_sql('UPDATE host SET host_template_id = ? WHERE id = 9001', array($template));

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	$all  = hmib_e2e_page($action);
	$page = hmib_e2e_page($action, '&ostype=1');

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	hmib_e2e_assert_clean($page);

	foreach (array('all' => $all, 'linux' => $page) as $name => $response) {
		preg_match_all("/<option value='([^']*)'[^>]*>([^<]*)<\\/option>/", preg_replace('/^.*?<select id=.device.>(.*?)<\\/select>.*$/s', '$1', $response['body']), $options);

		$devices[$name] = array_combine($options[1], $options[2]);
	}

	expect($devices['all'])->toBe(array('-1' => 'All', '9001' => 'alpha', '9002' => 'beta'));
	expect($devices['linux'])->toBe(array('-1' => 'All', '9001' => 'alpha'));
	expect($page['body'])->toContain("<option value='1' selected>Linux [5]</option>");
	expect($page['body'])->toContain("<option value='" . $template . "' >Server &lt;b&gt;</option>");
})->with(array('running', 'history', 'hardware', 'storage', 'software'));

it('labels each filter field once and keeps the chosen values', function (string $action, array $chosen) {
	$type = hmib_test_sql("SELECT id FROM plugin_hmib_types WHERE description != '' ORDER BY id LIMIT 1")->fetchColumn();

	hmib_fx_history(9001, 'alphad', 3600);
	hmib_fx_history(9001, "<b>it's</b>", 3600);
	hmib_fx_process(9001, 2, "<b>it's</b>");
	hmib_fx_software(9001, 1, 'alpha-tools');
	hmib_fx_hw_device(9001, 1, 'alpha disk');
	hmib_fx_storage(9001, 1, '/alpha', 1000, 500);
	hmib_test_sql('UPDATE plugin_hmib_hrSWInstalled SET type = 4');
	hmib_test_sql('UPDATE plugin_hmib_hrDevices SET type = ?', array($type));
	hmib_test_sql('UPDATE plugin_hmib_hrStorage SET type = ?', array($type));

	$chosen = str_replace('{type}', (string) $type, $chosen + array('rows' => '20', 'filter' => 'nomatch'));

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&' . http_build_query($chosen));

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=' . $action . '&header=false&clear=true');

	hmib_e2e_assert_clean($page);

	$html = new DOMDocument();
	$html->loadHTML($page['body'], LIBXML_NOERROR);

	$xpath = new DOMXPath($html);

	foreach ($chosen as $id => $value) {
		$field = $xpath->query("//*[@id='" . $id . "']");

		expect($field)->toHaveCount(1);
		expect($xpath->query("//label[@for='" . $id . "']"))->toHaveCount(1);
		expect($id == 'filter' ? $field[0]->getAttribute('value') : $xpath->evaluate('string(option[@selected]/@value)', $field[0]))->toBe($value);
	}

	expect($xpath->query('//option/b'))->toHaveCount(0);

	if (isset($chosen['process'])) {
		expect($xpath->query('//*[@id="process"]/option[text()="<b>it\'s</b>" and @value="<b>it\'s</b>"]'))->toHaveCount(1);
	}

	expect($xpath->query("//button[@id='refresh' or @id='clear']"))->toHaveCount(2);
})->with(array(
	'devices'  => array('devices', array('process' => 'alphad', 'status' => '-2')),
	'running'  => array('running', array('process' => 'alphad')),
	'history'  => array('history', array('process' => 'alphad')),
	'hardware' => array('hardware', array('type' => '{type}', 'status' => '3')),
	'storage'  => array('storage', array('type' => '{type}')),
	'software' => array('software', array('type' => '4', 'change_days' => '7')),
));

it('sorts the Use History tab by every column of a shift-click multi-column sort', function () {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name) VALUES (9001, ?), (9001, ?), (9002, ?)', array('aaa-proc', 'zzz-proc', 'mmm-proc'));

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=history&header=false&clear=true');
	hmib_e2e_page('history', '&sort_column=description&sort_direction=ASC&add=reset');

	$page = hmib_e2e_page('history', '&sort_column=hrswls.name&sort_direction=DESC&add=true');

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=history&header=false&clear=true');

	hmib_e2e_assert_clean($page);

	$rows = substr($page['body'], (int) strpos($page['body'], 'Use Time'));

	expect(strpos($rows, 'zzz-proc'))->toBeLessThan(strpos($rows, 'aaa-proc'));
	expect(strpos($rows, 'aaa-proc'))->toBeLessThan(strpos($rows, 'mmm-proc'));
});

it('refuses the Devices tab without the viewer realm', function () {
	expect(hmib_e2e_page('devices', '', 'none')['text'])->toContain('Permission Denied');
});

it('shows an empty Devices tab when no device reports', function () {
	hmib_test_sql('DELETE FROM plugin_hmib_hrSystem');

	$page = hmib_e2e_page('devices');

	hmib_e2e_assert_clean($page);
	expect($page['text'])->toContain('No Devices Found');
});

it('marks a read-only filesystem on the Storage page, with its type and source escaped, and filters on access', function () {
	$ext2  = (int) hmib_test_sql("SELECT id FROM plugin_hmib_types WHERE oid = '.1.3.6.1.2.1.25.3.9.23'")->fetchColumn();
	$other = (int) hmib_test_sql("SELECT id FROM plugin_hmib_types WHERE oid = '.1.3.6.1.2.1.25.3.9.1'")->fetchColumn();

	hmib_fx_storage(9001, 31, '/data-writable', 1000, 500);
	hmib_fx_storage(9001, 32, '/data-readonly', 1000, 100);
	hmib_fx_storage(9001, 1, 'Physical memory', 1000, 100);
	hmib_test_sql("INSERT INTO plugin_hmib_hrFS (host_id, `index`, mountPoint, remoteMountPoint, type, access, storageIndex, ro_since) VALUES
		(9001, 1, '/data-writable', '', ?, 1, 31, NULL), (9001, 2, '/data-readonly', 'nas:/<b>export</b>', ?, 2, 32, '2026-12-01 10:00:00')", array($ext2, $other));

	$page = hmib_e2e_page('storage');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toMatch('/<td[^>]*>Ext2<\/td>/')->toMatch('/<td[^>]*>Other<\/td>/')->toMatch('/<th[^>]*>.*Filesystem/')->toContain('nas:/&lt;b&gt;export&lt;/b&gt;')->not->toContain('<b>export')->toContain('Physical memory');
	expect(substr_count($page['body'], 'hmibStatusWarning'))->toBe(1);

	$read_only = hmib_e2e_page('storage&access=2');

	expect($read_only['body'])->toContain('/data-readonly')->not->toContain('/data-writable')->not->toContain('Physical memory');

	$writable = hmib_e2e_page('storage&access=1');

	expect($writable['body'])->toContain('/data-writable')->not->toContain('/data-readonly');

	// Sorted on the Filesystem column, as a click on its header does, a volume without one comes first.
	$sorted = hmib_e2e_page('storage&access=-1&add=reset&sort_column=fs_type&sort_direction=ASC');

	hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=storage&header=false&clear=true');

	hmib_e2e_assert_clean($sorted);
	expect(strpos($sorted['body'], 'Physical memory'))->toBeLessThan(strpos($sorted['body'], '/data-writable'));
});

it('shows the media, size and removability of a disk, and links a network device to its interface graphs', function () {
	hmib_test_sql("INSERT IGNORE INTO snmp_query (hash, xml_path, name, description, data_input_id) VALUES ('d75e406fdeca4fcef45b8be3a9a63cbc', '<path_cacti>/resource/snmp_queries/interface.xml', 'SNMP - Interface Statistics', '', 2)");
	$query = (int) hmib_test_sql("SELECT id FROM snmp_query WHERE hash = 'd75e406fdeca4fcef45b8be3a9a63cbc'")->fetchColumn();
	hmib_test_sql('INSERT INTO graph_local (id, host_id, snmp_query_id, snmp_index, graph_template_id) VALUES (611, 9001, ?, ?, 0)', array($query, '1'));

	hmib_fx_hw_device(9001, 124, 'ada0');
	hmib_fx_hw_device(9001, 2, 'em0 <i>');
	hmib_fx_hw_device(9001, 3, 'lo0');
	hmib_test_sql('UPDATE plugin_hmib_hrDevices SET type = 10, diskMedia = 3, diskRemovable = 2, diskCapacity = 62522712 WHERE host_id = 9001 AND `index` = 124');
	hmib_test_sql('UPDATE plugin_hmib_hrDevices SET type = 8, ifIndex = 1 WHERE host_id = 9001 AND `index` = 2');
	hmib_test_sql('UPDATE plugin_hmib_hrDevices SET type = 8, ifIndex = 5 WHERE host_id = 9001 AND `index` = 3');

	$page = hmib_e2e_page('hardware');

	hmib_e2e_assert_clean($page);
	expect($page['body'])->toContain('Hard Disk, 59.63G, Fixed')->toContain('em0 &lt;i&gt;</a>')->not->toContain('em0 <i>');
	expect(substr_count($page['body'], 'graph_add=611&amp;'))->toBe(1);
	expect(substr_count($page['body'], 'graph_add='))->toBe(1);
});
