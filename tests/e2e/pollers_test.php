<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end tests for the command line entry points, run as subprocesses
 * against the Cacti install's database: graph automation
 * (poller_graphs.php), the per-device worker and the main run
 * (poller_hmib.php), and the OS type association (associate_os_type.php).
 * See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/fixtures.php';
require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_POLLER_TABLES = array(
	'settings',
	'host',
	'host_graph',
	'host_template',
	'host_template_graph',
	'host_snmp_query',
	'snmp_query',
	'graph_templates',
	'graph_local',
	'plugin_hmib_hrSystem',
	'plugin_hmib_hrSystemTypes',
	'plugin_hmib_hrSWRun',
	'plugin_hmib_hrSWRun_last_seen',
	'plugin_hmib_hrSWInstalled',
	'plugin_hmib_hrDevices',
	'plugin_hmib_hrStorage',
	'plugin_hmib_hrProcessor',
	'plugin_hmib_processes',
	'plugin_hmib_collector_status',
	'plugin_hmib_watch',
	'plugin_hmib_watch_memory',
	'plugin_hmib_watch_history',
	'plugin_hmib_watch_breaches',
	'plugin_hmib_watch_recent',
	'plugin_hmib_watch_baseline',
);

beforeEach(function () {
	if (($why = hmib_e2e_unavailable()) !== null) {
		$this->markTestSkipped($why);
	}

	hmib_e2e_tag($this->name());
	hmib_e2e_log_mark();
	hmib_test_snapshot(HMIB_E2E_POLLER_TABLES);

	$GLOBALS['__hmib_wrapper'] = hmib_e2e_php_wrapper();

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_enabled', 'on', 'hmib_automation_frequency', '1'));
});

afterEach(function () {
	if (isset($GLOBALS['__hmib_wrapper'])) {
		hmib_e2e_remove_wrapper($GLOBALS['__hmib_wrapper']);
		unset($GLOBALS['__hmib_wrapper']);
		hmib_test_restore(HMIB_E2E_POLLER_TABLES);
	}

	hmib_e2e_log_restore();
});

function hmib_e2e_graphs($arguments = array('--force', '--debug')) {
	$run = hmib_e2e_cli('plugins/hmib/poller_graphs.php', $arguments);

	if ($run['exit'] !== 0 || strpos($run['out'], 'Fatal error') !== false) {
		throw new RuntimeException('poller_graphs.php exited ' . $run['exit'] . "\nstdout:\n" . $run['out'] . "\nstderr:\n" . $run['err']);
	}

	return $run['out'];
}

function hmib_e2e_host_graphs() {
	return hmib_test_sql('SELECT host_id, graph_template_id FROM host_graph WHERE host_id >= 9000 ORDER BY graph_template_id')->fetchAll();
}

it('adds the users and processes graphs when both templates exist', function () {
	$ids = hmib_fx_templates();

	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	$out = hmib_e2e_graphs();

	expect($out)->toContain('DEBUG: Processing Users');
	expect($out)->toContain('DEBUG: Processing Processes');
	expect($out)->toContain("Adding Graph: 'users_gt' for Host: 9001");
	expect($out)->toContain("Adding Graph: 'procs_gt' for Host: 9001");
	expect($out)->toContain('Graph Added');
	expect(array_column(hmib_e2e_host_graphs(), 'graph_template_id'))->toEqual(array($ids['users_gt'], $ids['procs_gt']));
});

it('adds only the users graph when only the users template exists', function () {
	$id = hmib_fx_template_row('graph_templates', 'e8462bbe094e4e9e814d4e681671ea82', 'users_gt');

	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	$out = hmib_e2e_graphs();

	expect($out)->toContain('DEBUG: Processing Users');
	expect($out)->toContain('DEBUG: Processes Graph Template Not Set');
	expect(array_column(hmib_e2e_host_graphs(), 'graph_template_id'))->toEqual(array($id));
});

it('adds only the processes graph when only the processes template exists', function () {
	$id = hmib_fx_template_row('graph_templates', '62205afbd4066e5c4700338841e3901e', 'procs_gt');

	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	$out = hmib_e2e_graphs();

	expect($out)->toContain('DEBUG: Users Graph Template Not Set');
	expect($out)->toContain('DEBUG: Processing Processes');
	expect(array_column(hmib_e2e_host_graphs(), 'graph_template_id'))->toEqual(array($id));
});

it('adds no graph and no association when neither template exists', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	$out = hmib_e2e_graphs();

	expect($out)->toContain('DEBUG: Users Graph Template Not Set');
	expect($out)->toContain('DEBUG: Processes Graph Template Not Set');
	expect(hmib_e2e_host_graphs())->toBe(array());
});

/** A Device that runs nginx, and a rule that asks for its graphs. */
function hmib_e2e_graph_rule() {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');
	hmib_fx_process(9001, 1, 'nginx');
	hmib_test_sql("INSERT INTO plugin_hmib_watch (name, graph) VALUES ('nginx', 'on')");
	hmib_test_sql("REPLACE INTO settings (name, value) VALUES ('hmib_automation_frequency', '0'), ('hmib_watch_graphs_lastrun', '0')");
}

it('looks for missing process graphs hourly, also when graph automation is off', function () {
	hmib_e2e_graph_rule();
	$query = hmib_fx_template_row('snmp_query', 'fbe8833aa1f246bdc868e0a6d524e209', 'device_apps_dq');
	hmib_test_sql('INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (900001, ?, ?, ?, 900001)', array('hmibtest', $query, 'memory'));

	try {
		$first  = hmib_e2e_graphs(array('--debug'));
		$second = hmib_e2e_graphs(array('--debug'));
	} finally {
		hmib_test_sql('DELETE FROM snmp_query_graph WHERE id = 900001');
	}

	expect($first)->toContain('Processing Watched Processes of Host[9001]')->toContain('Graph Automation is Disabled');
	expect($second)->not->toContain('Watched Processes');
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = 9001 AND snmp_query_id = ?', array($query))->fetchColumn())->toBe(1);
});

it('says in the log which package the process graphs need', function () {
	hmib_e2e_graph_rule();
	hmib_e2e_graphs(array('--debug'));

	expect(file_get_contents(hmib_e2e_root() . '/log/cacti.log', false, null, $GLOBALS['__hmib_e2e_log_length']))->toContain('Host_Mib_Device_Level_Application_Stats.xml.gz');
});

it('does not add a graph for a device that is down or disabled', function () {
	hmib_fx_templates();
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, 'beta');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6', array('status' => 1));
	hmib_fx_system(9002, 1, 'Linux', '.1.3.6');
	hmib_test_sql('UPDATE host SET disabled = ? WHERE id = ?', array('on', 9002));

	$out = hmib_e2e_graphs();

	expect($out)->toContain('No Hosts Found');
	expect(hmib_e2e_host_graphs())->toBe(array());
});

it('creates the summary device from its template and gives it the template graphs', function () {
	$ids = hmib_fx_templates();

	hmib_test_sql('INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (?, ?)', array($ids['summary_ht'], $ids['users_gt']));

	$out = hmib_e2e_graphs();

	$summary = hmib_test_sql('SELECT id FROM host WHERE host_template_id = ?', array($ids['summary_ht']))->fetchAll(PDO::FETCH_COLUMN);

	expect($out)->toContain('Host MIB Summary Device Not Found, Adding');
	expect($summary)->toHaveCount(1);
	expect(hmib_test_sql('SELECT graph_template_id FROM host_graph WHERE host_id = ?', array($summary[0]))->fetchAll(PDO::FETCH_COLUMN))->toEqual(array($ids['users_gt']));
});

it('reindexes the summary device on the next run instead of creating another', function () {
	$ids = hmib_fx_templates();

	hmib_e2e_graphs();
	hmib_e2e_graphs();

	$out = hmib_e2e_graphs();

	expect($out)->toContain('Host Exists Hostname is');
	expect($out)->toContain('Reindexing Host');
	expect(hmib_test_sql('SELECT COUNT(*) FROM host WHERE host_template_id = ?', array($ids['summary_ht']))->fetchColumn())->toBe(1);
});

it('skips the summary device when its template is not imported', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	expect(hmib_e2e_graphs())->not->toContain('Host MIB Summary Device Not Found');
});

it('reports a disabled automation frequency without doing anything', function () {
	hmib_fx_templates();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_automation_frequency', '0'));

	$before = hmib_test_sql('SELECT COUNT(*) FROM host')->fetchColumn();

	expect(hmib_e2e_graphs(array('--debug')))->toContain('Graph Automation is Disabled');
	expect(hmib_test_sql('SELECT COUNT(*) FROM host')->fetchColumn())->toBe($before);
});

it('does not run the automation again before its frequency has passed', function () {
	hmib_fx_templates();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_automation_lastrun', (string) time()));

	expect(hmib_e2e_graphs(array('--debug')))->toContain('Not Time to Run Automation');
});

it('reads the automation frequency as hours', function () {
	hmib_fx_templates();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_automation_frequency', '1', 'hmib_automation_lastrun', (string) (time() - 7200)));

	expect(hmib_e2e_graphs(array('--debug')))->toContain("Frequency is '1' Hours")->toContain('Starting Automation Process');

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_automation_frequency', '12', 'hmib_automation_lastrun', (string) (time() - 7200)));

	expect(hmib_e2e_graphs(array('--debug')))->toContain("Frequency is '12' Hours")->toContain('Its Not Time to Run Automation');

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_automation_frequency', '12', 'hmib_automation_lastrun', (string) (time() - 13 * 3600)));

	expect(hmib_e2e_graphs(array('--debug')))->toContain('Starting Automation Process');
});

it('does nothing while the collection is disabled', function () {
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_enabled', ''));

	expect(hmib_e2e_graphs())->toContain('The Host Mib Collection is Down');
});

it('rejects an unknown argument', function () {
	$run = hmib_e2e_cli('plugins/hmib/poller_graphs.php', array('--no-such-option'));

	expect($run['out'])->toContain('Invalid Parameter');
});

it('prints its version and usage', function (string $flag, string $text) {
	$run = hmib_e2e_cli('plugins/hmib/poller_graphs.php', array($flag));

	expect($run['out'])->toContain($text);
})->with(array('version' => array('--version', 'Host MIB Graph Automator, Version'), 'help' => array('--help', 'usage: poller_graphs.php')));

it('describes its options, Poll Now ones included', function () {
	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--help'));

	expect($run['out'])->toContain('usage:');
	expect($run['out'])->toContain('--manual');
	expect($run['out'])->toContain('--poll-token');
});

/*
 * The per-device worker. The fixture host name does not resolve, so no
 * collector finds data; what is checked is how the worker treats the process
 * history it already has.
 */
function hmib_e2e_worker($perf_due, $swrun_due = false) {
	$now = time();

	foreach (array('hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor') as $name) {
		$due = ($perf_due && $name === 'hrSWRunPerf') || ($swrun_due && $name === 'hrSWRun');

		hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_' . $name . '_freq', $due ? '300' : '3600'));

		if (!$due) {
			hmib_test_sql("REPLACE INTO plugin_hmib_collector_status (host_id, collector, status, last_attempt) VALUES (9001, ?, 'ok', NOW())", array($name));
		}
	}

	return hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9001', '--start=' . $now, '--seed=4242', '--key=4243'));
}

function hmib_e2e_worker_fixture() {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');
	hmib_fx_process(9001, 1, 'sshd');
	hmib_fx_process(9001, 2, 'cron');
}

it('records processes it has seen without adding to their time when performance was not collected', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?', array('localhost', 'public', 9001));

	$run = hmib_e2e_worker(false);

	// The worker skips a device that does not answer the Host Resources MIB.
	if (hmib_test_sql('SELECT sysDescr FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn() === 'Linux') {
		$this->markTestSkipped('No SNMP agent answered on this machine.');
	}

	expect($run['exit'])->toBe(0);
	expect(hmib_test_sql('SELECT name, total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR))->toEqual(array('cron' => 0, 'sshd' => 0));
});

it('keeps the time seen total unchanged by a worker run that skips performance, run after run', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time) VALUES (9001, ?, ?)', array('sshd', 900));

	hmib_e2e_worker(false);
	hmib_e2e_worker(false);

	expect((int) hmib_test_sql('SELECT total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001 AND name = ?', array('sshd'))->fetchColumn())->toBe(900);
});

it('runs the performance collector when it is due and leaves no stale process lock', function () {
	hmib_e2e_worker_fixture();

	$run = hmib_e2e_worker(true);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->not->toContain('Fatal error');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes')->fetchColumn())->toBe(0);
});

it('adds the performance interval once per collection when an agent answers', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?', array('localhost', 'public', 9001));

	hmib_e2e_worker(true);

	$collected = hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWRun WHERE host_id = 9001')->fetchColumn();

	if ($collected === 0 || hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001')->fetchColumn() === 0) {
		$this->markTestSkipped('No SNMP agent answered on this machine.');
	}

	$first = hmib_test_sql('SELECT name, total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);

	hmib_e2e_worker(false);

	expect(hmib_test_sql('SELECT name, total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR))->toEqual($first);
	expect(max($first))->toBeLessThanOrEqual(300);
});

it('replaces the process list when the process collector is due and keeps the time seen history', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time) VALUES (9001, ?, ?)', array('sshd', 900));

	$run = hmib_e2e_worker(false, true);

	expect($run['exit'])->toBe(0);
	expect($run['out'])->not->toContain('Fatal error');
	expect((int) hmib_test_sql('SELECT total_time FROM plugin_hmib_hrSWRun_last_seen WHERE host_id = 9001 AND name = ?', array('sshd'))->fetchColumn())->toBe(900);
});

it('keeps the stored process list when the process walk returns nothing', function () {
	hmib_e2e_worker_fixture();

	$run = hmib_e2e_worker(false, true);

	expect($run['exit'])->toBe(0);
	expect(hmib_test_sql('SELECT name FROM plugin_hmib_hrSWRun WHERE host_id = 9001 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('cron', 'sshd'));
});

it('clears the stored process list when an agent that answers reports no processes', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?', array('localhost', 'public', 9001));

	$run = hmib_e2e_worker(false, true);

	expect($run['exit'])->toBe(0);
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWRun WHERE host_id = 9001 AND ((`index` = 1 AND name = ?) OR (`index` = 2 AND name = ?))', array('sshd', 'cron'))->fetchColumn())->toBe(0);
});

it('requires a device for a worker run', function () {
	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array());

	expect($run['out'])->toContain('You must specify a Cacti host-id run');
});

it('stops the worker while the collection is disabled', function () {
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_enabled', ''));

	expect(hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9001'))['out'])->toContain('Collection is Down');
});

it('does nothing for a device that is not in Cacti', function () {
	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9999', '--seed=1'));

	expect($run['exit'])->toBe(0);
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWRun_last_seen')->fetchColumn())->toBe(0);
});

/** The value of the settings row of a Poll Now run of device 9001. */
function hmib_e2e_poll_run($token = '0123456789abcdef') {
	return hmib_test_sql('SELECT value FROM settings WHERE name = ?', array('hmib_poll_run_9001_' . $token))->fetchColumn();
}

/**
 * Register a live holder of a Host MIB task in Cacti's process registry, as a
 * run in another process would. A run that keeps its named lock ignores it.
 */
function hmib_e2e_hold_task($task, $taskid) {
	hmib_test_sql('REPLACE INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
		VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
		array('hmib', $task, $taskid, getmypid(), 600));
}

function hmib_e2e_release_task($task, $taskid) {
	hmib_test_sql('DELETE FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?
		AND pid = ?',
		array('hmib', $task, $taskid, getmypid()));
}

/** The registry entries of a Host MIB task. */
function hmib_e2e_task_entries($task, $taskid) {
	return hmib_test_sql('SELECT COUNT(*)
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array('hmib', $task, $taskid))->fetchColumn();
}

it('marks a Poll Now run done once the worker has collected the device and updated its summaries', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_poll_run_9001_0123456789abcdef', 'queued:' . time()));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9001', '--force', '--manual', '--poll-token=0123456789abcdef'));

	expect($run['exit'])->toBe(0);
	expect($run['out'])->not->toContain('Fatal error');
	expect(hmib_e2e_poll_run())->toStartWith('done:');
	expect(hmib_e2e_task_entries('host', 9001))->toBe(0);
});

it('marks a Poll Now run busy, and removes the launch placeholder, while another collection holds the device', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_poll_run_9001_0123456789abcdef', 'queued:' . time()));
	hmib_test_sql('INSERT INTO plugin_hmib_processes (pid, taskid, started) VALUES (4243, 1, NOW())');

	$pdo = hmib_test_connect();

	expect((int) $pdo->query("SELECT GET_LOCK(CONCAT('hmib_host_', DATABASE(), '_9001'), 0)")->fetchColumn())->toBe(1);
	hmib_e2e_hold_task('host', 9001);

	try {
		$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9001', '--key=4243', '--force', '--manual', '--poll-token=0123456789abcdef'), 60);
	} finally {
		$pdo->query("SELECT RELEASE_LOCK(CONCAT('hmib_host_', DATABASE(), '_9001'))");
		hmib_e2e_release_task('host', 9001);
	}

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toContain('Device[9001] is already being collected');
	expect(hmib_e2e_poll_run())->toStartWith('busy:');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE pid = 4243')->fetchColumn())->toBe(0);
});

it('runs the main collection over the discovered devices and then the graph automation', function () {
	hmib_e2e_worker_fixture();
	hmib_fx_templates();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_autodiscovery', 'on', 'hmib_concurrent_processes', '2'));

	// A Poll Now whose Dashboard was closed a day ago, and one still being followed.
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array(
		'hmib_poll_run_9001_00000000000000aa', 'done:' . (time() - 90000),
		'hmib_poll_run_9001_00000000000000bb', 'running:' . time(),
	));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'));

	expect($run['exit'])->toBe(0);
	expect($run['out'])->toContain("Launching Host Collector For: 'alpha");
	expect($run['out'])->toContain('Host Mib Polling Completed');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes')->fetchColumn())->toBe(0);
	expect(hmib_e2e_poll_run('00000000000000aa'))->toBeFalse();
	expect(hmib_e2e_poll_run('00000000000000bb'))->toStartWith('running:');
	expect(hmib_e2e_task_entries('poller', 1))->toBe(0);
});

it('refuses a main run while another run holds the run lock, even after its collector rows look stale', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('INSERT INTO plugin_hmib_processes (pid, taskid, started) VALUES (4242, 1, NOW() - INTERVAL 700 SECOND)');

	$pdo = hmib_test_connect();

	expect((int) $pdo->query("SELECT GET_LOCK(CONCAT('hmib_poller_', DATABASE(), '_', 1), 0)")->fetchColumn())->toBe(1);
	hmib_e2e_hold_task('poller', 1);

	try {
		$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'), 60);
	} finally {
		$pdo->query("SELECT RELEASE_LOCK(CONCAT('hmib_poller_', DATABASE(), '_', 1))");
		hmib_e2e_release_task('poller', 1);
	}

	expect($run['out'])->toContain('Another Host Mib Collector is still running');
	expect($run['out'])->not->toContain('Launching Host Collector');
});

it('stops launching and waiting on collectors that never finish once the run time is up', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, 'beta');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');
	hmib_fx_system(9002, 1, 'Linux', '.1.3.6');

	// /bin/true stands in for PHP, so the collector placeholders are never removed.
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?)', array('hmib_concurrent_processes', '1', 'path_php_binary', '/bin/true', 'hmib_autodiscovery', ''));

	// short of the run time by enough for a slow start: the first collector still launches
	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--start=' . (time() - 585)), 60);

	expect($run['killed'])->toBeFalse();
	expect($run['out'])->toContain("Launching Host Collector For: 'alpha");
	expect($run['out'])->not->toContain("Launching Host Collector For: 'beta");
	expect($run['out'])->toContain('No free collector after 600 seconds');
	expect($run['out'])->toContain("Stopped waiting on '1' Processes after 600 seconds");
	expect($run['out'])->toContain('Host Mib Polling Completed');
});

it('discovers a device that answers the Host Resources MIB', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?', array('localhost', 'public', 9001));
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_autodiscovery', 'on'));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'), 120);

	if (strpos($run['out'], "Launching Host Collector For: 'alpha") === false) {
		$this->markTestSkipped('No SNMP agent answered on this machine.');
	}

	expect($run['out'])->toContain('Auto Discovery Complete');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes')->fetchColumn())->toBe(0);
});

it('stops autodiscovery once the run time is up', function () {
	hmib_fx_host(9001, 'alpha');
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?', array('localhost', 'public', 9001));
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_autodiscovery', 'on'));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force', '--start=' . (time() - 601)), 60);

	expect($run['out'])->toContain('AutoDiscovery stopped after 600 seconds');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBe(0);
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes')->fetchColumn())->toBe(0);
});

it('removes the autodiscovery lock when the run is stopped part way', function () {
	// An agent that never answers keeps the discovery worker, and so the waiting master, busy.
	$agent = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
	$name  = stream_socket_get_name($agent, false);

	hmib_fx_host(9001, 'alpha');
	hmib_test_sql('UPDATE host SET hostname = ?, snmp_community = ?, snmp_port = ?, snmp_timeout = ? WHERE id = ?', array('127.0.0.1', 'public', (int) substr($name, strrpos($name, ':') + 1), 2000, 9001));
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_autodiscovery', 'on', 'snmp_retries', '0'));

	$run     = hmib_e2e_spawn('plugins/hmib/poller_hmib.php', array('-M', '--force'));
	$started = false;

	// wait until the worker has registered under its own pid
	for ($i = 0; $i < 400 && !$started; $i++) {
		usleep(50000);

		$started = hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE taskid != 0 AND pid < 2147483648')->fetchColumn() > 0;
	}

	proc_terminate($run['process'], 15);

	$result = hmib_e2e_wait($run, 60);

	// the worker outlives the master; its row must be gone before the database is restored
	$workers = 1;

	for ($i = 0; $i < 600 && $workers > 0; $i++) {
		usleep(50000);

		$workers = (int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE taskid != 0')->fetchColumn();
	}

	fclose($agent);

	expect($started)->toBeTrue();
	expect($workers)->toBe(0);
	expect($result['out'])->not->toContain('Auto Discovery Complete');
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE taskid = 0')->fetchColumn())->toBe(0);
});

it('purges the rows of removed devices and keeps process history by default', function () {
	hmib_e2e_worker_fixture();
	hmib_fx_system(9005, 1, 'Linux', '.1.3.6');
	hmib_fx_process(9005, 1, 'gone');
	hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, description) VALUES (9005, 1, ?)', array('/'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time, last_seen) VALUES
		(9001, ?, 0, NOW()), (9001, ?, 0, NOW() - INTERVAL 400 DAY), (9005, ?, 0, NOW())', array('sshd', 'oldd', 'gone'));
	hmib_test_sql('INSERT INTO plugin_hmib_watch_memory (rule_id, host_id, pids) VALUES (900001, 9005, 1)');
	hmib_test_sql('INSERT INTO plugin_hmib_watch_history (rule_id, host_id, start) VALUES (900001, 9005, 1)');
	hmib_test_sql('INSERT INTO plugin_hmib_watch_breaches (rule_id, host_id, time) VALUES (900001, 9005, 1)');
	hmib_test_sql('INSERT INTO plugin_hmib_watch_recent (rule_id, host_id, time) VALUES (900001, 9005, 1)');
	hmib_test_sql('INSERT INTO plugin_hmib_watch_baseline (rule_id, host_id) VALUES (900001, 9005)');
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_autopurge', 'on'));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'), 120);

	expect($run['out'])->toContain("Purging Host with ID '9005'");
	expect(hmib_test_sql('SELECT (SELECT COUNT(*) FROM plugin_hmib_watch_memory) + (SELECT COUNT(*) FROM plugin_hmib_watch_history) + (SELECT COUNT(*) FROM plugin_hmib_watch_breaches) + (SELECT COUNT(*) FROM plugin_hmib_watch_recent) + (SELECT COUNT(*) FROM plugin_hmib_watch_baseline)')->fetchColumn())->toBe(0);
	expect(hmib_test_sql('SELECT host_id FROM plugin_hmib_hrSystem ORDER BY host_id')->fetchAll(PDO::FETCH_COLUMN))->toBe(array(9001));
	expect(hmib_test_sql('SELECT DISTINCT host_id FROM plugin_hmib_hrSWRun')->fetchAll(PDO::FETCH_COLUMN))->toBe(array(9001));
	expect(hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrStorage')->fetchColumn())->toBe(0);
	expect(hmib_test_sql('SELECT CONCAT(host_id, name) FROM plugin_hmib_hrSWRun_last_seen ORDER BY name')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('9001oldd', '9001sshd'));
});

it('collects the storage, hardware and processes of a Device again at the first run after it was down', function () {
	// Probe independently: a broken worker must fail, rather than masquerade as a missing agent.
	$probe = array();
	exec('snmpget -v2c -c public -t 1 -r 0 -Oqv localhost .1.3.6.1.2.1.1.1.0 2>/dev/null', $probe, $probe_exit);

	if ($probe_exit !== 0 || !cacti_sizeof($probe)) {
		$this->markTestSkipped('No SNMP agent answered on this machine.');
	}

	hmib_e2e_worker_fixture();
	hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, description) VALUES (9001, 1, ?)', array('/'));
	hmib_test_sql('INSERT INTO plugin_hmib_hrDevices (host_id, `index`, description) VALUES (9001, 1, ?)', array('eth0'));

	foreach (array('hrSystem', 'hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor') as $name) {
		hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_' . $name . '_freq', '3600'));
		hmib_test_sql("REPLACE INTO plugin_hmib_collector_status (host_id, collector, status, last_attempt) VALUES (9001, ?, 'ok', NOW())", array($name));
	}

	// The outage: the main run deletes the Device's rows and the times of their collectors.
	hmib_test_sql('UPDATE host SET status = 1 WHERE id = 9001');

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M'), 120);

	expect($run['exit'])->toBe(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrStorage WHERE host_id = 9001')->fetchColumn())->toBe(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrDevices WHERE host_id = 9001')->fetchColumn())->toBe(0);
	expect(hmib_test_sql('SELECT collector FROM plugin_hmib_collector_status WHERE host_id = 9001 ORDER BY collector')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('hrSWInstalled', 'hrSystem'));

	// Back up: the next worker run collects them, though their frequency of an hour has not passed.
	hmib_test_sql('UPDATE host SET status = 3, hostname = ?, snmp_community = ? WHERE id = 9001', array('localhost', 'public'));

	$run = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('--host-id=9001', '--start=' . time(), '--seed=4242', '--key=4243'));

	expect($run['exit'])->toBe(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrStorage WHERE host_id = 9001')->fetchColumn())->toBeGreaterThan(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrDevices WHERE host_id = 9001')->fetchColumn())->toBeGreaterThan(0);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSWRun WHERE host_id = 9001')->fetchColumn())->toBeGreaterThan(0);
	expect(hmib_test_sql("SELECT collector FROM plugin_hmib_collector_status WHERE host_id = 9001 AND collector IN ('hrDevices', 'hrStorage', 'hrSWRun') ORDER BY collector")->fetchAll(PDO::FETCH_COLUMN))->toBe(array('hrDevices', 'hrStorage', 'hrSWRun'));
});

it('drops only the process history older than the retention setting', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time, last_seen) VALUES
		(9001, ?, 0, NOW() - INTERVAL 10 DAY), (9001, ?, 0, NOW() - INTERVAL 40 DAY)', array('recentd', 'oldd'));
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', array('hmib_autopurge', '', 'hmib_history_retention_days', '30'));

	hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'), 120);

	expect(hmib_test_sql('SELECT name FROM plugin_hmib_hrSWRun_last_seen ORDER BY name')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('recentd'));
});

it('assigns the stored OS types to the devices that match them', function () {
	hmib_fx_type(1, '.1.3.6', 'Linux', 'Linux', '5');
	hmib_fx_type(2, '.1.3.7', 'Windows', 'Windows', '10');
	hmib_fx_host(9001, 'alpha');
	hmib_fx_host(9002, 'beta');
	hmib_fx_host(9003, 'gamma');
	hmib_fx_system(9001, 0, 'Linux box', '.1.3.6.1');
	hmib_fx_system(9002, 0, 'Windows 11', '.1.3.7');
	hmib_fx_system(9003, 0, 'Plan 9', '.1.3.8');

	$run = hmib_e2e_cli('plugins/hmib/associate_os_type.php');

	expect($run['exit'])->toBe(0);
	expect(hmib_test_sql('SELECT host_id, host_type FROM plugin_hmib_hrSystem ORDER BY host_id')->fetchAll(PDO::FETCH_KEY_PAIR))->toEqual(array(9001 => 1, 9002 => 2, 9003 => 0));
});

/**
 * Point path_php_binary at a wrapper that records the arguments of every call
 * before it runs PHP, so a test sees the argument list the shell produced.
 *
 * @return string The private directory holding the wrapper and its record.
 */
function hmib_e2e_recording_php() {
	$dir    = sys_get_temp_dir() . '/hmib-e2e-args-' . bin2hex(random_bytes(6));
	$script = $dir . '/php';

	mkdir($dir, 0700);

	file_put_contents($script, "#!/bin/sh\n" .
		"{ printf '%s\\n' '--call--'; printf '%s\\n' \"\$@\"; } >> " . escapeshellarg($dir . '/calls') . "\n" .
		'exec ' . implode(' ', array_map('escapeshellarg', array_merge(array(PHP_BINARY), hmib_e2e_php_options()))) . " \"\$@\"\n");
	chmod($script, 0700);

	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('path_php_binary', $script));

	return $dir;
}

/**
 * The calls hmib_e2e_recording_php() recorded, keyed by script name, and remove its directory.
 *
 * @param string $dir The directory.
 *
 * @return array script basename => list of argument lists.
 */
function hmib_e2e_recorded_calls($dir) {
	$calls = array();
	$lines = is_file($dir . '/calls') ? file($dir . '/calls', FILE_IGNORE_NEW_LINES) : array();

	foreach (array_slice(explode("\n--call--\n", "\n" . implode("\n", $lines)), 1) as $call) {
		$args = explode("\n", $call);

		$calls[basename($args[1] ?? '')][] = $args;
	}

	foreach (array('calls', 'php') as $file) {
		if (is_file($dir . '/' . $file)) {
			unlink($dir . '/' . $file);
		}
	}

	rmdir($dir);

	return $calls;
}

it('hands the summary device and graph ids to the core CLI scripts as single arguments', function () {
	$ids = hmib_fx_templates();

	hmib_fx_host(9001, 'alpha');
	hmib_fx_system(9001, 1, 'Linux', '.1.3.6');

	$dir = hmib_e2e_recording_php();

	try {
		hmib_e2e_graphs();
		hmib_e2e_graphs();
	} finally {
		$calls = hmib_e2e_recorded_calls($dir);
	}

	$summary = (int) hmib_test_sql('SELECT id FROM host WHERE host_template_id = ?', array($ids['summary_ht']))->fetchColumn();
	$root    = hmib_e2e_root();

	expect($calls['add_device.php'] ?? array())->toBe(array(array('-q', $root . '/cli/add_device.php', '--description=Summary Device', '--ip=summary', '--template=' . $ids['summary_ht'], '--version=0', '--avail=none')));
	expect($calls['poller_reindex_hosts.php'] ?? array())->toBe(array(array('-q', $root . '/cli/poller_reindex_hosts.php', '-id=' . $summary, '-qid=All')));
	expect($calls['add_graphs.php'][0] ?? array())->toBe(array('-q', $root . '/cli/add_graphs.php', '--graph-template-id=' . $ids['users_gt'], '--graph-type=cg', '--host-id=9001'));
});

it('records the discovery time and the run statistics in the settings, and no collector run times', function () {
	hmib_e2e_worker_fixture();
	hmib_test_sql('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hmib_autodiscovery', 'on'));

	$before = time();
	$run    = hmib_e2e_cli('plugins/hmib/poller_hmib.php', array('-M', '--force'), 120);
	$after  = time() + 1;

	expect($run['out'])->toContain('Host Mib Polling Completed');

	$settings = hmib_test_sql("SELECT name, value FROM settings WHERE name LIKE 'hmib\\_%\\_lastrun' OR name = 'stats_hmib'")->fetchAll(PDO::FETCH_KEY_PAIR);

	expect((float) $settings['hmib_autodiscovery_lastrun'])->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after);

	foreach (array('hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor') as $name) {
		expect($settings)->not->toHaveKey('hmib_' . $name . '_lastrun');
	}

	expect($settings['stats_hmib'])->toMatch('/^Time:[0-9.]+ Processes:[0-9]+ Hosts:1$/');
	expect($run['out'])->toContain('NOTE: Host Mib Polling Completed, ' . $settings['stats_hmib']);
});

it('records the graph automation run time in the settings', function () {
	$before = time();

	hmib_e2e_graphs();

	$value = hmib_test_sql('SELECT value FROM settings WHERE name = ?', array('hmib_automation_lastrun'))->fetchColumn();

	expect((int) $value)->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());
	expect(hmib_e2e_graphs(array('--debug')))->toContain('Not Time to Run Automation');
});
