<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for process events in includes/events.php: the rules that
 * turn two running-process collections into start, stop, restart and reboot
 * events, and the poller step that stores them.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/events.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
});

/**
 * Runs the collections in order through the diff, as the poller would, and
 * returns every event with the collection number it came from.
 */
function hmib_test_run_collections(array $collections, int $start = 1796000000, int $step = 300): array {
	$state  = array();
	$events = array();

	foreach ($collections as $n => $current) {
		$result = hmib_process_events_diff($state, $current, $start + $n * $step);
		$state  = $result['state'];

		foreach ($result['events'] as $event) {
			$events[] = array('at' => $n) + $event;
		}
	}

	return $events;
}

function hmib_test_event_summary(array $events): array {
	return array_map(function ($event) {
		return $event['at'] . ':' . $event['event'] . ':' . $event['name'];
	}, $events);
}

it('records nothing for the processes already running when the Device is first collected', function () {
	$events = hmib_test_run_collections(array(
		array('sshd' => array(100), 'cron' => array(200)),
		array('sshd' => array(100), 'cron' => array(200)),
		array('sshd' => array(100), 'cron' => array(200)),
	));

	expect($events)->toBe(array());
});

it('records a stop when every instance of a long-running process is gone, with how long it ran', function () {
	$events = hmib_test_run_collections(array(
		array('sshd' => array(100), 'nginx' => array(300, 301)),
		array('sshd' => array(100), 'nginx' => array(300, 301)),
		array('sshd' => array(100), 'nginx' => array(300, 301)),
		array('sshd' => array(100)),
	));

	expect(hmib_test_event_summary($events))->toBe(array('3:stop:nginx'));
	expect($events[0]['before'])->toBe(2);
	expect($events[0]['after'])->toBe(0);
	expect($events[0]['up_seconds'])->toBe(900);
});

it('records a restart when a long-running process runs on with none of its process ids', function () {
	$events = hmib_test_run_collections(array(
		array('mysqld' => array(500)),
		array('mysqld' => array(500)),
		array('mysqld' => array(777)),
	));

	expect(hmib_test_event_summary($events))->toBe(array('2:restart:mysqld'));
	expect($events[0]['up_seconds'])->toBe(600);
});

it('records nothing for a worker pool whose processes change while some survive', function () {
	$events = hmib_test_run_collections(array(
		array('php-fpm' => array(1, 10, 11)),
		array('php-fpm' => array(1, 12, 13)),
		array('php-fpm' => array(1, 14)),
	));

	expect($events)->toBe(array());
});

it('records nothing for short-lived processes that come and go between collections', function () {
	$events = hmib_test_run_collections(array(
		array('sshd' => array(100)),
		array('sshd' => array(100), 'sh' => array(901), 'spine' => array(902)),
		array('sshd' => array(100), 'sh' => array(950)),
		array('sshd' => array(100), 'rrdtool' => array(990)),
		array('sshd' => array(100)),
	));

	expect($events)->toBe(array());
});

it('records a start once a new process has run across two collections', function () {
	$events = hmib_test_run_collections(array(
		array('sshd' => array(100)),
		array('sshd' => array(100), 'redis' => array(400)),
		array('sshd' => array(100), 'redis' => array(400)),
	));

	expect(hmib_test_event_summary($events))->toBe(array('2:start:redis'));
});

it('counts how long a process has been up from the collection that first saw it', function () {
	$first = hmib_process_events_diff(array('sshd' => array('pids' => array(1), 'up' => true, 'since' => 100, 'new' => false)), array('sshd' => array(1), 'redis' => array(400)), 1000)['state'];
	expect($first['redis'])->toBe(array('pids' => array(400), 'up' => false, 'since' => 1000, 'new' => true));

	$second = hmib_process_events_diff($first, array('sshd' => array(1), 'redis' => array(400)), 1300)['state'];
	expect($second['redis'])->toBe(array('pids' => array(400), 'up' => true, 'since' => 1000, 'new' => true));

	// stored by a version that did not note it yet
	$first['redis']['since'] = 0;
	expect(hmib_process_events_diff($first, array('sshd' => array(1), 'redis' => array(400)), 1300)['state']['redis']['since'])->toBe(1300);
});

it('records a start when a stopped service comes back', function () {
	$events = hmib_test_run_collections(array(
		array('sshd' => array(100), 'nginx' => array(300)),
		array('sshd' => array(100), 'nginx' => array(300)),
		array('sshd' => array(100)),
		array('sshd' => array(100), 'nginx' => array(310)),
		array('sshd' => array(100), 'nginx' => array(310)),
	));

	expect(hmib_test_event_summary($events))->toBe(array('2:stop:nginx', '4:start:nginx'));
});

it('records one reboot instead of a restart per process when nearly everything restarted', function () {
	$before = array();
	$after  = array();

	foreach (array('a', 'b', 'c', 'd', 'e', 'f') as $i => $name) {
		$before[$name] = array(100 + $i);
		$after[$name]  = array(200 + $i);
	}

	$events = hmib_test_run_collections(array($before, $before, $after));

	expect(hmib_test_event_summary($events))->toBe(array('2:reboot:'));
	expect($events[0]['before'])->toBe(6);
	expect($events[0]['after'])->toBe(0);
});

it('keeps per-process events when only a few of many processes restarted', function () {
	$before = array();

	foreach (array('a', 'b', 'c', 'd', 'e', 'f') as $i => $name) {
		$before[$name] = array(100 + $i);
	}

	$after      = $before;
	$after['a'] = array(999);

	$events = hmib_test_run_collections(array($before, $before, $after));

	expect(hmib_test_event_summary($events))->toBe(array('2:restart:a'));
});

it('formats how long a process was up', function () {
	expect(hmib_process_event_duration(null))->toBe('-');
	expect(hmib_process_event_duration(30))->toBe('1m');
	expect(hmib_process_event_duration(7 * 60))->toBe('7m');
	expect(hmib_process_event_duration(5 * 3600 + 12 * 60))->toBe('5h 12m');
	expect(hmib_process_event_duration(3 * 86400 + 4 * 3600))->toBe('3d 4h');
});

it('leaves the events and state alone when the collection returned no processes', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', array(
		array('name' => 'sshd', 'pids' => '100', 'up' => '1', 'since' => '1796000000', 'is_new' => '0'),
	));

	expect(hmib_track_process_events(49, 1796000600))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('stores the events and replaces the state of the Device', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', array(
		array('name' => 'sshd', 'pids' => '100', 'up' => '1', 'since' => '1796000000', 'is_new' => '0'),
		array('name' => 'nginx', 'pids' => '300,301', 'up' => '1', 'since' => '1796000000', 'is_new' => '0'),
	));
	hmib_test_mock_db('db_fetch_assoc_prepared', 'System Idle Process', array(
		array('name' => 'sshd', 'index' => '100'),
	));

	$result = hmib_track_process_events(49, 1796000600);

	expect($result)->toHaveCount(1);
	expect($result[0]['event'])->toBe('stop');
	expect($result[0]['name'])->toBe('nginx');

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(3);
	expect($calls[0]['sql'])->toContain('INSERT INTO plugin_hmib_hrSWRun_events');
	expect($calls[0]['params'])->toBe(array(49, 'nginx', 'stop', 2, 0, 600, 1796000600));
	expect($calls[1]['sql'])->toBe('DELETE FROM plugin_hmib_hrSWRun_state WHERE host_id = ?');
	expect($calls[2]['params'])->toBe(array(49, 'sshd', '100', 1, 1796000000, 0));
});

it('records nothing when the state or the processes cannot be read', function (string $query) {
	$GLOBALS['__test_cacti_log'] = array();

	// Every tracked process gone: read as data this would be a reboot.
	$state = array();

	foreach (range(1, 6) as $i) {
		$state[] = array('name' => 'svc' . $i, 'pids' => (string) $i, 'up' => '1', 'since' => '1796000000', 'is_new' => '0');
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWRun_state', $state);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'System Idle Process', array(array('name' => 'other', 'index' => '9')));
	hmib_test_mock_db('db_fetch_assoc_prepared', $query, false);

	expect(hmib_track_process_events(49, 1796000600))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
})->with(array('FROM plugin_hmib_hrSWRun_state', 'System Idle Process'));

it('reads no process ids from an empty list', function () {
	expect(hmib_process_events_pids(''))->toBe(array());
});

it('labels every event type, in display order', function () {
	$types = hmib_process_event_types();

	expect(array_keys($types))->toBe(array('restart', 'stop', 'start', 'reboot'));
	expect(array_column($types, 'label'))->toBe(array('Restart', 'Stop', 'Start', 'Reboot'));
	expect(array_column($types, 'class'))->toBe(array('ccPill--warn', 'ccPill--down', 'ccPill--up', 'ccPill--none'));
});

it('pairs a removed and an installed Debian package of the same name and architecture as an upgrade', function () {
	$before = array('openssl_3.4.1-1ubuntu4_amd64', 'libc6_2.39-0ubuntu8_amd64', 'libc6_2.39-0ubuntu8_i386', 'zlib1g_1.3_amd64', 'vim_9.1_amd64', 'Linux 6.8', 'Linux 6.8');
	$after  = array('openssl_3.4.1-1ubuntu4.1_amd64', 'libc6_2.39-0ubuntu8_amd64', 'libc6_2.39-0ubuntu9_i386', 'zlib1g_1.3_i386', 'curl_8.5.0-2_amd64', 'Linux 6.9', 'Linux 6.9');

	expect(array_map(fn (array $change): string => trim(implode(' ', $change)), hmib_software_events_diff($before, $after)))->toBe(array(
		'upgraded openssl_3.4.1-1ubuntu4.1_amd64 openssl_3.4.1-1ubuntu4_amd64',
		'upgraded libc6_2.39-0ubuntu9_i386 libc6_2.39-0ubuntu8_i386',
		'installed zlib1g_1.3_i386',
		'installed curl_8.5.0-2_amd64',
		'installed Linux 6.9',
		'removed zlib1g_1.3_amd64',
		'removed vim_9.1_amd64',
		'removed Linux 6.8',
	));
	expect(hmib_software_events_diff(array('a_1_all'), array('a_2_all')))->toBe(array(array('event' => 'upgraded', 'name' => 'a_2_all', 'previous' => 'a_1_all')));
	expect(hmib_software_events_diff($after, $after))->toBe(array());
});

it('stores the software changes of a Device in one statement', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWInstalled WHERE', array(array('name' => 'curl_8.5.0-2_amd64'), array('name' => 'bash_5.2-2_amd64')));

	hmib_record_software_events(49, array('bash_5.2-1_amd64', 'vim_9.1_amd64'));

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(1);
	expect($calls[0]['sql'])->toContain('INSERT INTO plugin_hmib_hrSWInstalled_events (host_id, name, previous, event) VALUES (?, ?, ?, ?), (?, ?, ?, ?), (?, ?, ?, ?)');
	expect($calls[0]['params'])->toBe(array(49, 'curl_8.5.0-2_amd64', '', 'installed', 49, 'bash_5.2-2_amd64', 'bash_5.2-1_amd64', 'upgraded', 49, 'vim_9.1_amd64', '', 'removed'));
});

it('stores no software change when nothing changed or the installed software cannot be read', function ($after) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrSWInstalled WHERE', $after);

	hmib_record_software_events(49, array('bash_5.2-1_amd64'));

	expect($GLOBALS['__test_db_calls'])->toBe(array());
})->with(array('unchanged' => array(array(array('name' => 'bash_5.2-1_amd64'))), 'unreadable' => array(false)));

it('creates the software change table through the plugin API, and leaves it alone once it is there', function () {
	$GLOBALS['__test_created_tables'] = array();

	hmib_software_events_setup();
	expect($GLOBALS['__test_created_tables'])->toBe(array('plugin_hmib_hrSWInstalled_events'));

	// Core would compare its columns on every poller run.
	$GLOBALS['__test_created_tables'] = array();
	hmib_test_mock_db('db_fetch_cell_prepared', 'SHOW TABLES', 'plugin_hmib_hrSWInstalled_events');

	hmib_software_events_setup();
	expect($GLOBALS['__test_created_tables'])->toBe(array());
});

it('labels every software change, in display order', function () {
	expect(array_map(fn (array $type): string => $type['label'], hmib_software_event_types()))->toBe(array('installed' => 'Installed', 'upgraded' => 'Upgraded', 'removed' => 'Removed'));
	expect(hmib_process_event_pill('removed', hmib_software_event_types()) . hmib_process_event_pill('stop'))
		->toBe('<span class="ccPill ccPill--down">Removed</span><span class="ccPill ccPill--down">Stop</span>');
});
