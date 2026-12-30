<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for hmib_setup_table() in setup.php.
 *
 * It include_once()s Cacti core's database.php via $config['library_path'],
 * so that is pointed at a throwaway empty stub file for the duration of
 * these tests.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();
});

it('creates every table the plugin owns', function () {
	hmib_setup_table();

	$sql = implode("\n", array_column($GLOBALS['__test_db_calls'], 'sql'));

	foreach (array(
		'plugin_hmib_hrDevices',
		'plugin_hmib_hrSWInstalled',
		'plugin_hmib_hrProcessor',
		'plugin_hmib_hrStorage',
		'plugin_hmib_hrFS',
		'plugin_hmib_hrSWRun',
		'plugin_hmib_hrSWRun_last_seen',
		'plugin_hmib_hrSystem',
		'plugin_hmib_processes',
		'plugin_hmib_types',
		'plugin_hmib_hrSystemTypes',
		'plugin_hmib_hrSWRun_ignore',
		'plugin_hmib_collector_status',
		'plugin_hmib_hrSWRun_events',
		'plugin_hmib_hrSWRun_state',
		'plugin_hmib_alarms',
		'plugin_hmib_alarm_outbox',
		'plugin_hmib_watch',
		'plugin_hmib_watch_memory',
		'plugin_hmib_watch_history',
		'plugin_hmib_watch_breaches',
		'plugin_hmib_watch_recent',
		'plugin_hmib_watch_baseline',
	) as $table) {
		expect($sql)->toContain($table);
	}

	// A remote's local database alone has this one.
	expect($sql)->not->toContain('plugin_hmib_sync_outbox');
});

it('creates InnoDB tables, except the MEMORY process table', function () {
	hmib_setup_table();

	foreach (array_column($GLOBALS['__test_db_calls'], 'sql') as $sql) {
		if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`/', $sql, $match)) {
			$engine = $match[1] === 'plugin_hmib_processes' ? 'MEMORY' : 'InnoDB';

			expect($sql)->toMatch('/ENGINE\s*=\s*' . $engine . '\b/');
		}
	}
});

it('adds the event id and email of the alarm outbox, the poller of the process table, the frequency columns of the OS types and when a running process was first seen and its CPU measured', function () {
	$GLOBALS['__test_added_columns'] = array();

	hmib_setup_table();

	expect(array_column(array_column($GLOBALS['__test_added_columns'], 1), 'name'))
		->toBe(array('ifIndex', 'diskMedia', 'diskRemovable', 'diskCapacity', 'event_id', 'email', 'last_start', 'memory_measure', 'memory_warmup', 'growth_percent', 'growth_min_mb', 'growth_period', 'growth_severity', 'sustained_mb', 'sustained_time',
		'sustained_severity', 'repeated_mb', 'repeated_count', 'repeated_window', 'repeated_severity', 'graph', 'notify', 'email',
		'rapid_percent', 'rapid_min_mb', 'rapid_time', 'rapid_severity', 'rapid_manual', 'baseline_percent', 'baseline_min_mb', 'baseline_time', 'baseline_learn', 'baseline_severity', 'restart_uptime', 'restart_severity', 'poller_id', 'hrDevices_freq', 'hrSWRun_freq', 'hrSWRunPerf_freq', 'hrSWInstalled_freq', 'hrStorage_freq', 'hrProcessor_freq', 'hrMemorySize', 'first_seen', 'cpu_percent', 'perf_time'));
	expect(array_values(array_unique(array_slice(array_column($GLOBALS['__test_added_columns'], 0), 0, 36))))->toBe(array('plugin_hmib_hrDevices', 'plugin_hmib_alarm_outbox', 'plugin_hmib_alarms', 'plugin_hmib_watch', 'plugin_hmib_processes'));
});

/**
 * Returns the OS types a fresh install seeds, in id order, each as
 * [sysObjectID, sysDescrMatch, name, version].
 *
 * @return array<int, array<int, string>>
 */
function hmib_test_seeded_os_types(): array {
	$GLOBALS['__test_db_calls'] = array();

	hmib_setup_table();

	$types = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'], 'INSERT INTO `plugin_hmib_hrSystemTypes`') === 0) {
			preg_match_all("/\((\d+),'([^']*)',\s*'([^']*)','([^']*)','([^']*)'\)/", $call['sql'], $rows, PREG_SET_ORDER);

			foreach ($rows as $row) {
				$types[(int) $row[1]] = array_slice($row, 2);
			}
		} elseif (strpos($call['sql'], 'INSERT IGNORE INTO `plugin_hmib_hrSystemTypes`') === 0) {
			// no explicit id: AUTO_INCREMENT appends them after the seeded ids
			foreach (array_chunk($call['params'], 4) as $row) {
				$types[] = $row;
			}
		}
	}

	return $types;
}

/**
 * Emulates a case-insensitive SQL LIKE.
 *
 * @param string $value   The value tested.
 * @param string $pattern The LIKE pattern.
 *
 * @return bool True when the value matches.
 */
function hmib_test_like(string $value, string $pattern): bool {
	return (bool) preg_match('/^' . strtr(preg_quote($pattern, '/'), array('%' => '.*', '_' => '.')) . '$/is', $value);
}

/**
 * Detects a Device's OS type as poller_hmib.php does: every type that
 * matches, in id order, overwrites the one before.
 *
 * @param array  $types       The OS types, in id order.
 * @param string $sysObjectID The Device's sysObjectID.
 * @param string $sysDescr    The Device's sysDescr.
 *
 * @return array|null The [name, version] detected, or null.
 */
function hmib_test_os_type(array $types, string $sysObjectID, string $sysDescr): ?array {
	$detected = null;

	foreach ($types as $type) {
		if (hmib_test_like($sysObjectID, $type[0] . '%') && hmib_test_like($sysDescr, '%' . $type[1] . '%')) {
			$detected = array($type[2], $type[3]);
		}
	}

	return $detected;
}

it('seeds OS types that fit their columns and that INSERT IGNORE does not drop as duplicates', function () {
	$types = hmib_test_seeded_os_types();

	expect(count($types))->toBeGreaterThan(50);
	expect(array_unique(array_map(fn ($type) => $type[0] . '|' . $type[1], $types)))->toHaveCount(count($types));

	foreach ($types as $type) {
		expect(strlen($type[0]))->toBeLessThanOrEqual(100);
		expect(strlen($type[1]))->toBeLessThanOrEqual(100);
		expect(strlen($type[2]))->toBeLessThanOrEqual(40);
		expect(strlen($type[3]))->toBeLessThanOrEqual(10);
	}
});

it('detects the OS type of a Device from its sysObjectID and sysDescr', function (string $sysObjectID, string $sysDescr, array $expected) {
	expect(hmib_test_os_type(hmib_test_seeded_os_types(), $sysObjectID, $sysDescr))->toBe($expected);
})->with(array(
	'Windows Server, a build no type names' => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 143 Stepping 8 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 29500 Multiprocessor Free)', array('Windows Server', 'other')),
	'Windows Server 2012 R2' => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 63 Stepping 2 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 9600 Multiprocessor Free)', array('Windows Server', '2012 R2')),
	'Windows Server 2016' => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 85 Stepping 4 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 14393 Multiprocessor Free)', array('Windows Server', '2016')),
	'Windows Server 2019' => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 85 Stepping 7 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 17763 Multiprocessor Free)', array('Windows Server', '2019')),
	'Windows Server 2022 DC' => array('.1.3.6.1.4.1.311.1.1.3.1.3', 'Hardware: Intel64 Family 6 Model 106 Stepping 6 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 20348 Multiprocessor Free)', array('Windows Server DC', '2022')),
	'Windows Server 2025' => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 143 Stepping 8 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 26100 Multiprocessor Free)', array('Windows Server', '2025')),
	'Windows 10 1809' => array('.1.3.6.1.4.1.311.1.1.3.1.1', 'Hardware: Intel64 Family 6 Model 142 Stepping 10 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 17763 Multiprocessor Free)', array('Windows 10', '1809')),
	'Windows 10 22H2' => array('.1.3.6.1.4.1.311.1.1.3.1.1', 'Hardware: Intel64 Family 6 Model 158 Stepping 10 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 19045 Multiprocessor Free)', array('Windows 10', '22H2')),
	'Windows 11 24H2' => array('.1.3.6.1.4.1.311.1.1.3.1.1', 'Hardware: Intel64 Family 6 Model 186 Stepping 2 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 26100 Multiprocessor Free)', array('Windows 11', '24H2')),
	'Ubuntu' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux web01 5.15.0-91-generic #101-Ubuntu SMP Tue Nov 14 13:30:08 UTC 2023 x86_64', array('Ubuntu', '22.04 LTS')),
	'Debian 12' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux db01 6.1.0-17-amd64 #1 SMP PREEMPT_DYNAMIC Debian 6.1.69-1 (2023-12-30) x86_64', array('Debian', '12')),
	'CentOS 7' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux app01 3.10.0-1160.el7.x86_64 #1 SMP Mon Oct 19 16:18:59 UTC 2020 x86_64', array('RHEL/CentOS 7', '7')),
	'Rocky Linux 8' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux app02 4.18.0-513.24.1.el8_9.x86_64 #1 SMP Thu Apr 4 18:13:02 UTC 2024 x86_64', array('RHEL/Rocky/Alma 8', '8')),
	'AlmaLinux 9' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux app03 5.14.0-427.13.1.el9_4.x86_64 #1 SMP PREEMPT_DYNAMIC Wed May 1 19:11:28 UTC 2024 x86_64', array('RHEL/Rocky/Alma 9', '9')),
	'RHEL 10' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux app04 6.12.0-55.9.1.el10_0.x86_64 #1 SMP PREEMPT_DYNAMIC x86_64', array('RHEL/Rocky/Alma 10', '10')),
	'Oracle Linux UEK' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux ora01 5.15.0-200.131.27.el9uek.x86_64 #2 SMP Wed Jun 19 11:50:18 PDT 2024 x86_64', array('Oracle Linux (UEK)', '9')),
	'Amazon Linux 2' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux ip-10-0-0-1 5.10.205-195.807.amzn2.x86_64 #1 SMP Tue Jan 16 18:28:59 UTC 2024 x86_64', array('Amazon Linux 2', '2')),
	'Amazon Linux 2023' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux ip-10-0-0-2 6.1.72-96.166.amzn2023.x86_64 #1 SMP PREEMPT_DYNAMIC Wed Jan 10 22:58:41 UTC 2024 x86_64', array('Amazon Linux 2023', '2023')),
	'SLES 15' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux sles01 5.14.21-150500.55.39-default #1 SMP PREEMPT_DYNAMIC Wed Dec 6 06:51:31 UTC 2023 (a6e2d58) x86_64', array('SLES / openSUSE Leap', '15 SP5')),
	'Proxmox VE' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux pve1 6.8.12-4-pve #1 SMP PREEMPT_DYNAMIC PMX 6.8.12-4 (2024-11-06T15:04Z) x86_64', array('Proxmox VE', 'PVE')),
	'other Linux' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux arch01 6.6.8-arch1-1 #1 SMP PREEMPT_DYNAMIC Thu, 21 Dec 2023 19:01:01 +0000 x86_64', array('Linux', 'Linux')),
	'TrueNAS SCALE' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux nas01 6.6.44-production+truenas #1 SMP PREEMPT_DYNAMIC Mon Aug 12 16:56:31 UTC 2024 x86_64', array('TrueNAS', 'TrueNAS')),
	'TrueNAS CORE' => array('.1.3.6.1.4.1.8072.3.2.8', 'FreeBSD nas02.local 13.1-RELEASE-p9 FreeBSD 13.1-RELEASE-p9 n245429-296d095698e TRUENAS amd64', array('TrueNAS', 'TrueNAS')),
	'FreeBSD' => array('.1.3.6.1.4.1.8072.3.2.8', 'FreeBSD mx01 14.1-RELEASE FreeBSD 14.1-RELEASE releng/14.1-n267679-10e31f0946d8 GENERIC amd64', array('FreeBSD', '14')),
	'pfSense' => array('.1.3.6.1.4.1.12325.1.1.2.1.1', 'pfSense fw01.example.com 2.7.2-RELEASE pfSense FreeBSD 14.0-CURRENT amd64', array('pfSense', 'pfSense')),
	'macOS' => array('.1.3.6.1.4.1.8072.3.2.16', 'Darwin mac01 23.2.0 Darwin Kernel Version 23.2.0: Wed Nov 15 21:53:18 PST 2023; root:xnu-10002.61.3~2/RELEASE_ARM64_T6000 arm64', array('macOS', 'macOS')),
	'Solaris 11' => array('.1.3.6.1.4.1.8072.3.2.3', 'SunOS sol01 5.11 11.4.0.15.0 i86pc', array('Oracle Solaris', '11.4')),
	'AIX 7.2' => array('.1.3.6.1.4.1.2.3.1.2.1.1.3', "IBM PowerPC CHRP Computer\nMachine Type: 0x0800004c Processor id: 00F9C1A84C00\nBase Operating System Runtime AIX version: 07.02.0005.0000\nTCP/IP Client Support  version: 07.02.0005.0000", array('AIX', '7.2')),
	'AIX 7.3' => array('.1.3.6.1.4.1.2.3.1.2.1.1.3', "IBM PowerPC CHRP Computer\nMachine Type: 0x0800004c Processor id: 00F9C1A84C00\nBase Operating System Runtime AIX version: 07.03.0001.0000\nTCP/IP Client Support  version: 07.03.0001.0000", array('AIX', '7.3')),
	'VMware ESXi' => array('.1.3.6.1.4.1.6876.4.1', 'VMware ESXi 8.0.2 build-22380479 VMware, Inc. x86_64', array('VMware ESXi', '8')),
));
