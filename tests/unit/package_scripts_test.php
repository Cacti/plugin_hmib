<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The script server sources of the data query packages in templates/
 * (Cacti/plugin_hmib#37). A process name comes from the monitored host, so it
 * must be bound, never pasted into the SQL.
 */

beforeAll(function () {
	$called_by_script_server = true;

	require_once __DIR__ . '/../../setup.php';

	foreach (array('ss_hmib_apps', 'ss_hmib_sum_apps', 'ss_hmib_htypes') as $script) {
		require_once __DIR__ . '/../../templates/scripts/' . $script . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__script_sql'] = array();

	foreach (array('db_fetch_cell', 'db_fetch_cell_prepared') as $fn) {
		hmib_test_mock_db($fn, function () {
			return true;
		}, function ($sql, $params) {
			$GLOBALS['__script_sql'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

			return array_key_exists('__script_value', $GLOBALS) ? $GLOBALS['__script_value'] : '5';
		});
	}

	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_hrSWRun_last_seen', array(array('name' => 'a'), array('name' => "it's")));
	hmib_test_mock_db('db_fetch_assoc', 'plugin_hmib_hrSWRun_last_seen', array(array('name' => 'a'), array('name' => "it's")));
	hmib_test_mock_db('db_fetch_assoc', function ($sql) {
		return str_contains($sql, 'hrst.id') && !str_contains($sql, 'AS value');
	}, array(array('id' => '2'), array('id' => '7')));
	hmib_test_mock_db('db_fetch_assoc', 'AS value', array(array('id' => '7', 'value' => 'Linux')));
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['__script_value']);
});

it('binds the process name and Device of a get', function () {
	expect(ss_hmib_apps('12', 'get', 'perfCpu', "it's' OR 1=1 -- \n"))->toBe('5');
	expect(ss_hmib_sum_apps('get', 'running', "it's"))->toBe('5');

	expect($GLOBALS['__script_sql'][0])->toBe(array('SELECT SUM(perfCpu) FROM plugin_hmib_hrSWRun WHERE name = ? AND host_id = ?', array("it's' OR 1=1 -- ", 12)));
	expect($GLOBALS['__script_sql'][1])->toBe(array('SELECT COUNT(*) FROM plugin_hmib_hrSWRun WHERE name = ?', array("it's")));
});

it('answers 0 for a process that is not running and U for an unknown column', function () {
	$GLOBALS['__script_value'] = null;

	expect(ss_hmib_apps(12, 'get', 'perfMemory', 'a'))->toBe('0');
	expect(ss_hmib_apps(12, 'get', 'bogus', 'a'))->toBe('U');
	expect(ss_hmib_sum_apps('get', 'bogus', 'a'))->toBe('U');
	expect(ss_hmib_htypes('get', 'bogus', '7'))->toBe('U');
	expect($GLOBALS['__script_sql'])->toHaveCount(1);
});

it('prints one line per index for index and query, and counts them for num_indexes', function () {
	foreach (array(fn ($cmd, $arg) => ss_hmib_apps(12, $cmd, $arg), fn ($cmd, $arg) => ss_hmib_sum_apps($cmd, $arg)) as $script) {
		ob_start();
		$script('index', '');
		$script('query', 'appName');
		$script('query', 'bogus');
		$output = ob_get_clean();

		expect($output)->toBe("a\nit's\na!a\nit's!it's\n");
		expect($script('num_indexes', ''))->toBe(2);
	}

	ob_start();
	ss_hmib_htypes('index');
	ss_hmib_htypes('query', 'name');
	ss_hmib_htypes('query', 'bogus');
	$output = ob_get_clean();

	expect($output)->toBe("2\n7\n7!Linux\n");
	expect(ss_hmib_htypes('num_indexes'))->toBe(2);
});

it('binds the OS type of a get and counts disabled Devices of that type only', function () {
	expect(ss_hmib_htypes('get', 'disabled', '7'))->toBe('5');
	expect(ss_hmib_htypes('get', 'maxCpu', '7'))->toBe('5');
	expect(ss_hmib_htypes('get', 'up', '7 OR 1=1'))->toBe('U');

	expect($GLOBALS['__script_sql'][0])->toBe(array("SELECT COUNT(*) FROM plugin_hmib_hrSystem AS hrs INNER JOIN host ON host.id = hrs.host_id WHERE (host.disabled = 'on' OR host.status = 0) AND hrs.host_type = ?", array(7)));
	expect($GLOBALS['__script_sql'][1])->toBe(array('SELECT MAX(cpuPercent) FROM plugin_hmib_hrSystem AS hrs WHERE hrs.host_type = ?', array(7)));
	expect($GLOBALS['__script_sql'])->toHaveCount(2);
});

it('answers U, not 0, for the memory use of an OS type none of whose Devices reports it', function () {
	$GLOBALS['__script_value'] = null;

	expect(ss_hmib_htypes('get', 'avgMem', '7'))->toBe('U');
	expect(ss_hmib_htypes('get', 'maxMem', '7'))->toBe('U');
	// the other aggregates of no Device stay 0
	expect(ss_hmib_htypes('get', 'avgSwap', '7'))->toBe('0');
	expect(ss_hmib_htypes('get', 'users', '7'))->toBe('0');

	$GLOBALS['__script_value'] = '42.5';

	expect(ss_hmib_htypes('get', 'avgMem', '7'))->toBe('42.5');
});

it('replaces the earlier fixed OS type script the plugin put in place, and leaves a changed one alone', function () {
	$current = file_get_contents(__DIR__ . '/../../templates/scripts/ss_hmib_htypes.php');

	// The version before the unknown memory use answered U.
	$earlier = str_replace(
		array(
			" * @return string The value, 0 when no Device has the type, or U for an\n *                unknown column, a non-numeric index, or a memory use that\n *                no Device of the type reports (NULL).",
			"\t// A memory use no agent of the type reports is unknown, not 0%.\n\tif (\$value === null && in_array(\$column, array('avgMem', 'maxMem'), true)) {\n\t\treturn 'U';\n\t}\n\n",
		),
		array(
			" * @return string The value, 0 when no Device has the type, or U for an\n *                unknown column or a non-numeric index.",
			'',
		),
		$current
	);

	expect(HMIB_PACKAGE_SUPERSEDED['scripts/ss_hmib_htypes.php'])->toContain(hash('sha256', $earlier));
	expect(HMIB_PACKAGE_SUPERSEDED['scripts/ss_hmib_htypes.php'])->not->toContain(hash('sha256', $current));

	$base = sys_get_temp_dir() . '/hmib-superseded-' . getmypid();
	mkdir($base . '/scripts', 0777, true);

	$installed = $base . '/scripts/ss_hmib_htypes.php';
	$restore   = $GLOBALS['config'];

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_cacti_log']    = array();

	try {
		file_put_contents($installed, $earlier);
		hmib_refresh_package_files();

		expect(file_get_contents($installed))->toBe($current);
		expect(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('Replaced');

		file_put_contents($installed, $earlier . "// changed by the administrator\n");
		hmib_refresh_package_files();

		expect(file_get_contents($installed))->toContain('changed by the administrator');

		file_put_contents($installed, $earlier);
		chmod($installed, 0400);
		hmib_refresh_package_files();

		expect(file_get_contents($installed))->toBe($earlier);
		expect(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('is an earlier version and not writable');

		chmod($installed, 0600);
	} finally {
		$GLOBALS['config'] = $restore;
		array_map('unlink', glob($base . '/scripts/*'));
		array_map('rmdir', array($base . '/scripts', $base));
	}
});

it('asks for the index count in every packaged script query', function (string $file) {
	$xml = simplexml_load_file(__DIR__ . '/../../templates/resource/script_server/' . $file);

	expect((string) $xml->arg_num_indexes)->toBe('num_indexes');
})->with(array('hmib_apps.xml', 'hmib_sum_apps.xml', 'hmib_host_types.xml'));

/** The files in the two packages: name => contents. */
function hmib_test_package_files(): array {
	$files = array();

	foreach (array('Host_Mib_Device_Level_Application_Stats', 'Host_Mib_Summary_Device') as $package) {
		$xml = simplexml_load_string(gzdecode(file_get_contents(__DIR__ . '/../../templates/' . $package . '.xml.gz')));

		foreach ($xml->files->file as $file) {
			if (preg_match('#^(scripts|resource)/#', (string) $file->name)) {
				$files[(string) $file->name] = base64_decode((string) $file->data);
			}
		}
	}

	return $files;
}

it('knows every file of the packages that differs from the one in templates', function () {
	$outdated = array();

	foreach (hmib_test_package_files() as $name => $contents) {
		if ($contents !== file_get_contents(__DIR__ . '/../../templates/' . $name)) {
			$outdated[$name] = hash('sha256', $contents);
		}
	}

	ksort($outdated);
	$known = HMIB_PACKAGE_OUTDATED;
	ksort($known);

	expect($known)->toBe($outdated);
});

it('replaces the outdated scripts a package installed, and no other', function () {
	$base = sys_get_temp_dir() . '/hmib-scripts-' . getmypid();
	mkdir($base . '/scripts', 0777, true);
	mkdir($base . '/resource/script_server', 0777, true);

	$packaged = hmib_test_package_files();
	$apps     = $base . '/scripts/ss_hmib_apps.php';
	$sum      = $base . '/scripts/ss_hmib_sum_apps.php';
	$restore  = $GLOBALS['config'];

	file_put_contents($apps, $packaged['scripts/ss_hmib_apps.php']);
	file_put_contents($sum, "<?php\n// changed by the administrator\n");

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_cacti_log']    = array();

	try {
		hmib_refresh_package_files();

		expect(file_get_contents($apps))->toBe(file_get_contents(__DIR__ . '/../../templates/scripts/ss_hmib_apps.php'));
		expect(file_get_contents($sum))->toContain('changed by the administrator');
		expect(file_exists($base . '/scripts/ss_hmib_htypes.php'))->toBeFalse();
		expect(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('Replaced')->toContain('ss_hmib_apps.php');

		$GLOBALS['__test_cacti_log'] = array();
		hmib_refresh_package_files();
		expect($GLOBALS['__test_cacti_log'])->toBe(array());

		// one it may not write is reported
		file_put_contents($apps, $packaged['scripts/ss_hmib_apps.php']);
		chmod($apps, 0400);
		hmib_refresh_package_files();
		expect(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('WARNING')->toContain('ss_hmib_apps.php');
	} finally {
		$GLOBALS['config'] = $restore;
		chmod($apps, 0600);
		array_map('unlink', glob($base . '/scripts/*'));
		array_map('rmdir', array($base . '/scripts', $base . '/resource/script_server', $base . '/resource', $base));
	}
});
