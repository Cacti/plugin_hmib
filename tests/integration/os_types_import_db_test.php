<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The current OS types, from the upgrade to 4.1.0 or from an import of
 * examples/hmib_os_types.csv as 'Import' under HMIB, OS Types does, and the
 * type the collector then gives Devices of current operating systems.
 */

require_once __DIR__ . '/../support/db.php';
require_once __DIR__ . '/../support/fixtures.php';

const HMIB_OS_IMPORT_TEST_TABLES = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes', 'plugin_hmib_watch');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	// creating the plugin tables include_once()s core's lib/database.php
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");

	$GLOBALS['__hmib_config_restore'] = $GLOBALS['config'];
	$GLOBALS['config']['library_path'] = $stub;

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_OS_IMPORT_TEST_TABLES);
	$GLOBALS['__test_pdo']         = hmib_test_connect();
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);

	if (isset($GLOBALS['__hmib_config_restore'])) {
		$GLOBALS['config'] = $GLOBALS['__hmib_config_restore'];
		unset($GLOBALS['__hmib_config_restore']);
	}

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_OS_IMPORT_TEST_TABLES);
	}
});

/**
 * The rows of the example file, keyed by its header line, parsed as the
 * importer parses them.
 *
 * @return array[]
 */
function hmib_test_os_import_rows(): array {
	$lines  = file(__DIR__ . '/../../examples/hmib_os_types.csv', FILE_IGNORE_NEW_LINES);
	$header = str_getcsv(array_shift($lines), ',', '"', '');

	return array_map(fn ($line) => array_combine($header, str_getcsv($line, ',', '"', '')), $lines);
}

/** The name and version of the type the collector gives a Device. */
function hmib_test_os_import_type(string $sysObjectID, string $sysDescr): string {
	$type = hmib_test_sql("SELECT CONCAT(name, ' [', version, ']') FROM plugin_hmib_hrSystemTypes
		WHERE ? LIKE CONCAT(sysObjectID, '%') AND ? LIKE CONCAT('%', sysDescrMatch, '%')
		ORDER BY id DESC
		LIMIT 1", array($sysObjectID, $sysDescr))->fetchColumn();

	return $type === false ? '' : $type;
}

/** The default OS types of an install from before 4.1.0 that matter here. */
function hmib_test_os_import_stock_types(): void {
	hmib_fx_type(17, '.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows Version 6.3', 'Windows 2016 Server', '2016');
	hmib_fx_type(18, '.1.3.6.1.4.1.8072.3.2.10', 'Linux', 'Linux', 'Linux');
	hmib_fx_type(20, '.1.3.6.1.4.1.8072.3.2.10', 'Linux%ubuntu%', 'Ubuntu', 'ubuntu');
	hmib_fx_type(22, '.1.3.6.1.4.1.8072.3.2.10', 'Linux%ndlp%', 'McAfee Network DLP', 'DLP');
}

/** Import the example file as the OS Types 'Import' does, without updating existing rows. */
function hmib_test_os_import_file(): void {
	foreach (hmib_test_os_import_rows() as $row) {
		hmib_test_sql('INSERT INTO plugin_hmib_hrSystemTypes (id, name, version, sysObjectID, sysDescrMatch) VALUES (?, ?, ?, ?, ?)', array_values($row));
	}
}

it('holds the OS types of the upgrade, in their order, after the default ones', function () {
	$rows = hmib_test_os_import_rows();

	expect(array_keys($rows[0]))->toBe(array('id', 'name', 'version', 'sysObjectID', 'sysDescrMatch'));
	expect(array_map(fn ($row) => array($row['sysObjectID'], $row['sysDescrMatch'], $row['name'], $row['version']), $rows))->toBe(hmib_os_types());
	expect(array_map('intval', array_column($rows, 'id')))->toBe(range(100001, 100000 + cacti_sizeof($rows)));

	foreach ($rows as $row) {
		// '_' would match any character in the LIKE comparison
		expect($row['sysDescrMatch'])->not->toContain('_');
		expect(strlen($row['name']))->toBeLessThanOrEqual(40);
		expect(strlen($row['version']))->toBeLessThanOrEqual(10);
	}
});

it('adds nothing on the upgrade to 4.1.0 after the example file was imported', function () {
	hmib_test_os_import_stock_types();
	hmib_test_os_import_file();

	$types = hmib_test_sql('SELECT id, sysObjectID, sysDescrMatch FROM plugin_hmib_hrSystemTypes ORDER BY id')->fetchAll();

	hmib_os_types_setup();

	expect(hmib_test_sql('SELECT id, sysObjectID, sysDescrMatch FROM plugin_hmib_hrSystemTypes ORDER BY id')->fetchAll())->toBe($types);
});

it('removes the stock CentOS type on upgrade unless a watch rule uses it or it was changed', function () {
	$linux = '.1.3.6.1.4.1.8072.3.2.10';

	hmib_test_os_import_stock_types();
	hmib_fx_type(21, $linux, 'Linux%centos%', 'CentOS', 'CentOS');
	hmib_fx_system(9001, 21, 'Linux c7 3.10.0-1160.el7.centos.plus.x86_64', $linux);

	hmib_os_types_setup();

	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE sysDescrMatch = ?', array('Linux%centos%'))->fetchColumn())->toBe(0);
	expect((int) hmib_test_sql('SELECT host_type FROM plugin_hmib_hrSystem WHERE host_id = 9001')->fetchColumn())->toBe(0);
	expect(hmib_test_os_import_type($linux, 'Linux c7 3.10.0-1160.el7.centos.plus.x86_64'))->toBe('RHEL/CentOS 7 [7]');

	// kept for a watch rule, and when an administrator renamed it
	foreach (array(array('CentOS', 1), array('CentOS boxes', 0)) as [$name, $watch]) {
		hmib_test_sql('DELETE FROM plugin_hmib_hrSystemTypes');
		hmib_test_sql('DELETE FROM plugin_hmib_watch');
		hmib_test_os_import_stock_types();
		hmib_fx_type(21, $linux, 'Linux%centos%', $name, 'CentOS');

		if ($watch) {
			hmib_test_sql("INSERT INTO plugin_hmib_watch (id, name, host_type_id) VALUES (1, 'sshd', 21)");
		}

		hmib_os_types_setup();

		expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes WHERE id = 21')->fetchColumn())->toBe(1);
	}
});

it('names the stock Windows Version 6.3 server type for the builds no other type names', function () {
	hmib_test_os_import_stock_types();
	hmib_os_types_setup();

	expect(hmib_test_os_import_type('.1.3.6.1.4.1.311.1.1.3.1.2', 'Software: Windows Version 6.3 (Build 29500 Multiprocessor Free)'))->toBe('Windows Server [other]');
	expect(hmib_test_os_import_type('.1.3.6.1.4.1.311.1.1.3.1.2', 'Software: Windows Version 6.3 (Build 9600 Multiprocessor Free)'))->toBe('Windows Server [2012 R2]');
});
it('gives Devices of current operating systems their OS type', function (string $oid, string $sysDescr, string $type) {
	// upgraded
	hmib_test_os_import_stock_types();
	hmib_os_types_setup();

	expect(hmib_test_os_import_type($oid, $sysDescr))->toBe($type);

	// the example file imported, then upgraded
	hmib_test_sql('DELETE FROM plugin_hmib_hrSystemTypes');
	hmib_test_os_import_stock_types();
	hmib_test_os_import_file();
	hmib_os_types_setup();

	expect(hmib_test_os_import_type($oid, $sysDescr))->toBe($type);
})->with(array(
	'Windows Server 2022'      => array('.1.3.6.1.4.1.311.1.1.3.1.2', 'Hardware: Intel64 Family 6 Model 85 Stepping 7 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 20348 Multiprocessor Free)', 'Windows Server [2022]'),
	'Windows Server 2025 DC'   => array('.1.3.6.1.4.1.311.1.1.3.1.3', 'Hardware: Intel64 Family 6 Model 85 Stepping 7 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 26100 Multiprocessor Free)', 'Windows Server DC [2025]'),
	'Windows 11 25H2'          => array('.1.3.6.1.4.1.311.1.1.3.1.1', 'Hardware: Intel64 Family 6 Model 154 Stepping 3 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 26200 Multiprocessor Free)', 'Windows 11 [25H2]'),
	'Windows 10 21H2'          => array('.1.3.6.1.4.1.311.1.1.3.1.1', 'Hardware: Intel64 Family 6 Model 85 Stepping 7 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 19044 Multiprocessor Free)', 'Windows 10 [21H2]'),
	'EL 9 kernel'              => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux r9 5.14.0-503.15.1.el9_5.x86_64 #1 SMP PREEMPT_DYNAMIC Tue Nov 26 17:24:29 UTC 2024 x86_64', 'RHEL/Rocky/Alma 9 [9]'),
	'Rocky Linux 9 tag'        => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux r9 5.14.0-503.15.1.el9_5.x86_64 #1 SMP PREEMPT_DYNAMIC Tue Nov 26 2024 x86_64 [os=rocky 9.5]', 'Rocky Linux [9]'),
	'AlmaLinux 9 tag'          => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux a9 5.14.0-503.15.1.el9_5.x86_64 #1 SMP PREEMPT_DYNAMIC Tue Nov 26 2024 x86_64 [os=almalinux 9.5]', 'AlmaLinux [9]'),
	'RHEL 10 tag'              => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux h10 6.12.0-55.9.1.el10_0.x86_64 #1 SMP PREEMPT_DYNAMIC Sat May 24 2025 x86_64 [os=rhel 10.0]', 'Red Hat Enterprise Linux [10]'),
	'RLC kernel'               => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux q9 5.14.0-611.36.1+2.1.el9_7_ciq.x86_64 #1 SMP PREEMPT_DYNAMIC 2026 x86_64', 'Rocky Linux from CIQ [9]'),
	'CentOS Stream 9 kernel'   => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux s9 5.14.0-611.el9.x86_64 #1 SMP PREEMPT_DYNAMIC Thu Sep 4 2025 x86_64', 'CentOS Stream / Alma Kitten [9]'),
	'Oracle Linux UEK'         => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux ol9 5.15.0-306.177.4.el9uek.x86_64 #2 SMP Fri Jan 10 2025 x86_64', 'Oracle Linux (UEK) [9]'),
	'Fedora 44'                => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux f44 6.19.10-300.fc44.x86_64 #1 SMP PREEMPT_DYNAMIC Thu Oct 1 2026 x86_64', 'Fedora [44]'),
	'Ubuntu 22.04 HWE'         => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux u22 6.8.0-52-generic #53~22.04.1-Ubuntu SMP PREEMPT_DYNAMIC Wed Jan 15 2025 x86_64', 'Ubuntu [22.04 LTS]'),
	'Ubuntu 24.04'             => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux u24 6.8.0-90-generic #91-Ubuntu SMP PREEMPT_DYNAMIC Tue Nov 18 2025 x86_64', 'Ubuntu [24.04 LTS]'),
	'Debian 12 with 6.12'      => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux d12 6.12.111+deb12-amd64 #1 SMP PREEMPT_DYNAMIC Debian 6.12.111-1~deb12u1 (2026-10-04) x86_64', 'Debian [12]'),
	'Debian 11 backport kernel' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux d11 6.1.0-0.deb11.21-amd64 #1 SMP PREEMPT_DYNAMIC Debian 6.1.90-1~bpo11+1 (2024-05-22) x86_64', 'Debian [11]'),
	'Debian 13'                => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux d13 6.12.113+deb13-amd64 #1 SMP PREEMPT_DYNAMIC Debian 6.12.113-1 (2026-10-20) x86_64', 'Debian [13]'),
	'SLES or Leap 15 SP7'      => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux sles 6.4.0-150700.53.90-default #1 SMP PREEMPT_DYNAMIC Thu Nov 27 2026 (a1b2c3d) x86_64', 'SLES / openSUSE Leap [15 SP7]'),
	'SLES 15 SP7 tag'          => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux sles 6.4.0-150700.53.90-default #1 SMP PREEMPT_DYNAMIC Thu Nov 27 2026 (a1b2c3d) x86_64 [os=sles 15.7]', 'SUSE Linux Enterprise Server [15 SP7]'),
	'openSUSE Leap 15.6 tag'   => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux leap 6.4.0-150600.23.25-default #1 SMP PREEMPT_DYNAMIC 2025 (a1b2c3d) x86_64 [os=opensuse-leap 15.6]', 'openSUSE Leap [15.6]'),
	'Proxmox VE stays'         => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux pve 6.8.12-4-pve #1 SMP PREEMPT_DYNAMIC PMX 6.8.12-4 (2024-11-06T15:04Z) x86_64', 'Proxmox VE [PVE]'),
	'Proxmox VE with its Debian tag' => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux pve 6.8.12-4-pve #1 SMP PREEMPT_DYNAMIC PMX 6.8.12-4 (2024-11-06T15:04Z) x86_64 [os=debian 12]', 'Proxmox VE [PVE]'),
	'McAfee DLP stays'         => array('.1.3.6.1.4.1.8072.3.2.10', 'Linux dlp 3.10.0-1160.el7.x86_64 ndlp #1 SMP x86_64', 'McAfee Network DLP [DLP]'),
	'FreeBSD 14'               => array('.1.3.6.1.4.1.8072.3.2.8', 'FreeBSD fbsd 14.4-RELEASE FreeBSD 14.4-RELEASE releng/14.4-n272871 GENERIC amd64', 'FreeBSD [14]'),
	'pfSense stays'            => array('.1.3.6.1.4.1.12325.1.1.2.1.1', 'pfSense fw.example.com 2.8.0-RELEASE FreeBSD 15.0-CURRENT amd64', 'pfSense [pfSense]'),
	'macOS 26'                 => array('.1.3.6.1.4.1.8072.3.2.16', 'Darwin mac 25.2.0 Darwin Kernel Version 25.2.0: Tue Nov 18 2025; root:xnu-12377 arm64', 'macOS [26]'),
	'Solaris 11.4'             => array('.1.3.6.1.4.1.8072.3.2.3', 'SunOS sol 5.11 11.4.81.193.1 sun4v', 'Oracle Solaris [11.4]'),
	'AIX 7.3'                  => array('.1.3.6.1.4.1.2.3.1.2.1.1.3', "IBM PowerPC CHRP Computer\r\nMachine Type: 0x0800004c Processor id: 00F9C1234C00\r\nBase Operating System Runtime AIX version: 07.03.0002.0000", 'AIX [7.3]'),
	'Cisco appliance untouched' => array('.1.3.6.1.4.1.9.1.1348', 'Linux release:4.18.0-553.el8_10.x86_64 machine:x86_64', ''),
));
