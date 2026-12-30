<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for includes/thresholds.php: warning/critical levels, the
 * memory calculation, the storage ignore pattern and its settings.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/summary.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_config_writes'] = array();
	$GLOBALS['__test_request']       = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_request']          = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

/** A plugin_hmib_hrStorage row. */
function hmib_test_storage_row(int $type, string $description, int $size, int $used, int $units = 1024): array {
	return array('type' => $type, 'description' => $description, 'size' => $size, 'used' => $used, 'allocationUnits' => $units);
}

it('defaults every metric to 70 and 90', function (string $metric) {
	expect(hmib_threshold_levels($metric))->toBe(array('warning' => 70.0, 'critical' => 90.0));
})->with(array('cpu', 'memory', 'storage'));

it('takes a level saved blank as off, unlike one never saved', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '', 'hmib_alert_cpu_critical' => false);

	expect(hmib_threshold_levels('cpu'))->toBe(array('warning' => 0.0, 'critical' => 90.0));
});

it('colours nothing for a level saved blank', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '', 'hmib_alert_cpu_critical' => '');

	foreach (array(0, 75, 100) as $percent) {
		expect(hmib_dashboard_severity($percent, 'cpu'))->toBe('up');
	}
});

it('lets the settings page save a level blank and says what that does', function () {
	$GLOBALS['settings']  = array();
	$GLOBALS['item_rows'] = array();

	hmib_config_settings();

	foreach (array('cpu', 'memory', 'storage') as $metric) {
		foreach (array('warning', 'critical') as $level) {
			$field = $GLOBALS['settings']['hmib']['hmib_alert_' . $metric . '_' . $level];

			// as settings.php validates a textbox: false refuses the save
			foreach (array('', '0', '85.5', '100') as $good) {
				expect(filter_var($good, $field['filter'], $field['options']))->toBe($field['filter'] === FILTER_CALLBACK ? $good : false);
			}

			foreach (array('abc', '101', '-1') as $bad) {
				expect(filter_var($bad, $field['filter'], $field['options']))->toBeFalse();
			}

			expect($field['description'])->toContain('Leave blank or set to 0 to turn this level off.');
		}
	}
});

it('reads the configured levels and ignores values that are not numbers', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '50', 'hmib_alert_cpu_critical' => 'abc');

	expect(hmib_threshold_levels('cpu'))->toBe(array('warning' => 50.0, 'critical' => 90.0));
});

it('maps percent to warning and critical at the boundaries', function () {
	expect(hmib_threshold_severity(69.9, 'cpu'))->toBeNull();
	expect(hmib_threshold_severity(70, 'cpu'))->toBe('warning');
	expect(hmib_threshold_severity(89.9, 'cpu'))->toBe('warning');
	expect(hmib_threshold_severity(90, 'cpu'))->toBe('critical');
});

it('keeps dashboard colours identical at default settings', function () {
	foreach (array(0 => 'up', 69 => 'up', 70 => 'recovering', 89 => 'recovering', 90 => 'down', 100 => 'down') as $percent => $expected) {
		foreach (array('cpu', 'memory', 'storage') as $metric) {
			expect(hmib_dashboard_severity($percent, $metric))->toBe($expected);
		}

		expect(hmib_dashboard_severity($percent))->toBe($expected);
	}
});

it('colours each metric by its own levels', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_memory_warning' => '95', 'hmib_alert_memory_critical' => '99');

	expect(hmib_dashboard_severity(92, 'memory'))->toBe('up');
	expect(hmib_dashboard_severity(92, 'cpu'))->toBe('down');
});

it('uses the largest RAM row', function () {
	$rows = array(hmib_test_storage_row(12, 'Real Memory Metrics', 208003, 205230));

	for ($i = 0; $i < 50; $i++) {
		$rows[] = hmib_test_storage_row(12, 'MALLOC ' . $i, 100, 1);
	}

	expect(hmib_memory_used_percent($rows))->toBe(98.67);
});

it('picks the largest RAM row by bytes when allocation units differ', function () {
	expect(hmib_memory_used_percent(array(
		hmib_test_storage_row(12, 'Real', 208003, 104000, 4096),
		hmib_test_storage_row(12, 'Pool', 500000, 500000, 16),
	)))->toBe(50.0);
});

it('subtracts buffers and cached memory in bytes when their units differ', function () {
	expect(hmib_memory_used_percent(array(
		hmib_test_storage_row(12, 'Physical memory', 1000, 500, 4096),
		hmib_test_storage_row(11, 'Cached memory', 4000, 400, 1024),
	)))->toBe(40.0);
});

it('subtracts buffers and cached memory', function () {
	expect(hmib_memory_used_percent(array(
		hmib_test_storage_row(12, 'Physical memory', 9216000, 1293584),
		hmib_test_storage_row(11, 'Cached memory', 575569, 575569),
		hmib_test_storage_row(11, 'Memory buffers', 9216000, 0),
	)))->toBe(7.79);
});

it('ignores buffer rows that are absent', function () {
	expect(hmib_memory_used_percent(array(hmib_test_storage_row(12, 'Physical Memory', 1000, 250, 65536))))->toBe(25.0);
});

it('keeps the memory percentage between 0 and 100', function () {
	expect(hmib_memory_used_percent(array(
		hmib_test_storage_row(12, 'Physical memory', 100, 10),
		hmib_test_storage_row(11, 'Cached memory', 100, 50),
	)))->toBe(0.0);
	expect(hmib_memory_used_percent(array(hmib_test_storage_row(12, 'Physical memory', 100, 150))))->toBe(100.0);
});

it('returns null without a RAM row or with size 0', function () {
	expect(hmib_memory_used_percent(array()))->toBeNull();
	expect(hmib_memory_used_percent(array(hmib_test_storage_row(13, 'Swap space', 100, 50))))->toBeNull();
	expect(hmib_memory_used_percent(array(hmib_test_storage_row(12, 'Physical memory', 0, 0))))->toBeNull();
});

it('delimits the configured ignore pattern so slashes and hashes work', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => HMIB_STORAGE_IGNORE_DEFAULT);

	$pattern = hmib_storage_ignore_pattern();

	expect(preg_match($pattern, '/snap/core/1'))->toBe(1);
	expect(preg_match($pattern, '/run'))->toBe(1);
	expect(preg_match($pattern, '/runtime'))->toBe(0);
	expect(preg_match($pattern, '/var'))->toBe(0);

	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => '^#tmp');

	expect(preg_match(hmib_storage_ignore_pattern(), '#tmp'))->toBe(1);
});

it('ignores nothing when the pattern was cleared', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => '');

	expect(hmib_storage_ignore_pattern())->toBeNull();
});

it('falls back to the last valid ignore pattern', function (array $saved, ?string $expected) {
	$GLOBALS['__test_config'] = $saved;

	expect(hmib_storage_ignore_pattern())->toBe($expected === null ? null : hmib_storage_regex($expected));
})->with(array(
	'the last valid one'    => array(array('hmib_alert_storage_ignore' => '^/(snap|run', 'hmib_alert_storage_ignore_valid' => '^/snap'), '^/snap'),
	'none stored'           => array(array('hmib_alert_storage_ignore' => '^/(snap|run'), HMIB_STORAGE_IGNORE_DEFAULT),
	'a valid empty one'     => array(array('hmib_alert_storage_ignore' => '([', 'hmib_alert_storage_ignore_valid' => ''), null),
	'saved empty stays off' => array(array('hmib_alert_storage_ignore' => '', 'hmib_alert_storage_ignore_valid' => '^/snap'), null),
));

it('rejects an invalid ignore pattern', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_ignore' => '([');

	$warnings = array();
	set_error_handler(function ($errno, $message) use (&$warnings) {
		if (error_reporting() & $errno) {
			$warnings[] = $message;
		}

		return true;
	});

	$pattern = hmib_storage_ignore_pattern();

	restore_error_handler();

	expect($pattern)->toBe(hmib_storage_regex(HMIB_STORAGE_IGNORE_DEFAULT));
	expect($warnings)->toBe(array());
});

it('checks a pattern without reaching an error handler that ignores the @ operator', function () {
	// as Cacti 1.2.29-1.2.30's handler: under PHP 8 '@' leaves error_reporting() non-zero
	$calls = array();
	set_error_handler(function ($errno, $message) use (&$calls) {
		$calls[] = $message;

		return true;
	});

	try {
		expect(hmib_storage_regex('(['))->toBeNull();
		expect(hmib_storage_regex('^/mnt'))->toBe("\x01^/mnt\x01");

		$GLOBALS['__test_request'] = array('hmib_alert_storage_ignore' => '([');
		hmib_global_settings_update();
	} finally {
		restore_error_handler();
	}

	expect($calls)->toBe(array());
	expect(preg_match('/x/', 'x'))->toBe(1);
});

it('leaves the alarms to thold when it is enabled', function () {
	expect(hmib_threshold_mode())->toBe('thold');
});

it('uses native thresholds when thold is not enabled', function () {
	$GLOBALS['__test_disabled_plugins'] = array('thold');

	expect(hmib_threshold_mode())->toBe('native');
});

it('alerts natively while the enabled thold is older than 2.0', function () {
	unset($GLOBALS['hmib_thold_version']);
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_config', function ($sql, $params) {
		return $params === array('thold') ? '1.8.2' : '';
	});
	$GLOBALS['settings']  = array();
	$GLOBALS['item_rows'] = array();

	try {
		expect(hmib_threshold_mode())->toBe('native');

		hmib_config_settings();

		expect($GLOBALS['settings']['hmib'])->toHaveKey('hmib_alert_cpu_warning');
	} finally {
		unset($GLOBALS['hmib_thold_version']);
	}
});

it('reads the thold version once per process, and keeps thold mode when it cannot', function () {
	unset($GLOBALS['hmib_thold_version']);
	$version = false;
	$reads   = 0;
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_config', function () use (&$version, &$reads) {
		$reads++;

		return $version;
	});

	try {
		// a failed read must not switch threshold alerting to hmib
		expect(hmib_threshold_mode())->toBe('thold');

		$version = '1.8.2';
		expect(hmib_threshold_mode())->toBe('thold');
		expect($reads)->toBe(1);

		unset($GLOBALS['hmib_thold_version']);
		expect(hmib_threshold_mode())->toBe('native');

		$version = '2.1';
		unset($GLOBALS['hmib_thold_version']);
		expect(hmib_threshold_mode())->toBe('thold');
		expect($reads)->toBe(3);
	} finally {
		unset($GLOBALS['hmib_thold_version']);
	}
});

it('registers the alerting settings with their defaults', function () {
	$GLOBALS['settings']  = array();
	$GLOBALS['item_rows'] = array();

	hmib_config_settings();

	$defaults = array(
		'hmib_alert_cpu_warning'         => '70',
		'hmib_alert_cpu_critical'        => '90',
		'hmib_alert_memory_warning'      => '70',
		'hmib_alert_memory_critical'     => '90',
		'hmib_alert_storage_warning'     => '70',
		'hmib_alert_storage_critical'    => '90',
		'hmib_alert_storage_ignore'      => '^/(snap|run|dev|sys|proc)(/|$)|squashfs|tmpfs|devfs',
		'hmib_alert_collection_failures' => '3',
	);

	foreach ($defaults as $name => $default) {
		$field = $GLOBALS['settings']['hmib'][$name];

		expect($field['method'])->toBe('textbox');
		expect($field['default'])->toBe($default);
	}

	expect($GLOBALS['settings']['hmib']['hmib_alert_header']['method'])->toBe('spacer');
});

it('remembers a saved ignore pattern that compiles', function () {
	$GLOBALS['__test_request'] = array('hmib_alert_storage_ignore' => '^/mnt');

	hmib_global_settings_update();

	expect($GLOBALS['__test_config_writes'])->toBe(array(array('hmib_alert_storage_ignore_valid', '^/mnt')));
});

it('puts the previous ignore pattern back when the saved one does not compile', function (array $row, string $previous) {
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM settings', $row);
	$GLOBALS['__test_request'] = array('hmib_alert_storage_ignore' => '([');

	// PHPUnit counts even an @-suppressed warning against the test
	set_error_handler(function () {
		return true;
	});
	hmib_global_settings_update();
	restore_error_handler();

	expect($GLOBALS['__test_config_writes'])->toBe(array(array('hmib_alert_storage_ignore', $previous)));
})->with(array(
	'a saved one'         => array(array('value' => '^/mnt'), '^/mnt'),
	'a saved empty one'   => array(array('value' => ''), ''),
	'never saved: default' => array(array(), '^/(snap|run|dev|sys|proc)(/|$)|squashfs|tmpfs|devfs'),
));

it('warns, and keeps the levels, when a warning level is at or above its critical level', function (array $request, array $warned, ?array $stored = null) {
	$GLOBALS['__test_request']         = $request;
	$GLOBALS['__test_config']          = $stored ?? $request;
	// core's cache of the settings from before the save
	$GLOBALS['config']['config_options_array'] = array('hmib_alert_cpu_warning' => '10', 'hmib_alert_cpu_critical' => '20');
	$GLOBALS['__test_raised_messages'] = array();
	$GLOBALS['__test_format_i18n']     = true;

	try {
		hmib_global_settings_update();
	} finally {
		unset($GLOBALS['__test_format_i18n'], $GLOBALS['config']['config_options_array']);
	}

	expect(array_column($GLOBALS['__test_raised_messages'], 0))->toBe($warned);

	foreach ($GLOBALS['__test_raised_messages'] as $message) {
		expect($message[2])->toBe(MESSAGE_LEVEL_WARN);
	}

	// Nothing is put back: the levels stay as saved.
	expect($GLOBALS['__test_config_writes'])->toBe(array());
})->with(array(
	'warning above critical' => array(array('hmib_alert_cpu_warning' => '95', 'hmib_alert_cpu_critical' => '90'), array('hmib_alert_cpu_levels')),
	'equal'                  => array(array('hmib_alert_memory_warning' => '90', 'hmib_alert_memory_critical' => '90.0'), array('hmib_alert_memory_levels')),
	'all three'              => array(array(
		'hmib_alert_cpu_warning' => '80', 'hmib_alert_cpu_critical' => '50',
		'hmib_alert_memory_warning' => '99.5', 'hmib_alert_memory_critical' => '99',
		'hmib_alert_storage_warning' => '100', 'hmib_alert_storage_critical' => '1',
	), array('hmib_alert_cpu_levels', 'hmib_alert_memory_levels', 'hmib_alert_storage_levels')),
	'in order'               => array(array('hmib_alert_storage_warning' => '70', 'hmib_alert_storage_critical' => '90'), array()),
	'warning off: blank'     => array(array('hmib_alert_cpu_warning' => '', 'hmib_alert_cpu_critical' => '90'), array()),
	'critical off: 0'        => array(array('hmib_alert_cpu_warning' => '95', 'hmib_alert_cpu_critical' => '0'), array()),
	'both off'               => array(array('hmib_alert_cpu_warning' => '0', 'hmib_alert_cpu_critical' => ''), array()),
	'refused, not saved'     => array(array('hmib_alert_cpu_warning' => '150', 'hmib_alert_cpu_critical' => '90'), array(), array('hmib_alert_cpu_critical' => '90')),
	'refused, stored one above' => array(array('hmib_alert_cpu_warning' => '150', 'hmib_alert_cpu_critical' => '70'), array('hmib_alert_cpu_levels'), array('hmib_alert_cpu_warning' => '80', 'hmib_alert_cpu_critical' => '70')),
	'refused critical, stored one below' => array(array('hmib_alert_cpu_warning' => '80', 'hmib_alert_cpu_critical' => 'x'), array('hmib_alert_cpu_levels'), array('hmib_alert_cpu_warning' => '80', 'hmib_alert_cpu_critical' => '70')),
	'another tab'            => array(array(), array(), array('hmib_alert_cpu_warning' => '95', 'hmib_alert_cpu_critical' => '90')),
));

it('names the metric and both levels in the warning', function () {
	$GLOBALS['__test_request']         = array('hmib_alert_storage_warning' => '95', 'hmib_alert_storage_critical' => '90', 'hmib_alert_storage_ignore' => '^/mnt');
	$GLOBALS['__test_config']          = $GLOBALS['__test_request'];
	$GLOBALS['__test_raised_messages'] = array();
	$GLOBALS['__test_format_i18n']     = true;

	try {
		hmib_global_settings_update();
	} finally {
		unset($GLOBALS['__test_format_i18n']);
	}

	expect($GLOBALS['__test_raised_messages'])->toBe(array(array('hmib_alert_storage_levels', 'The Storage Warning Level (95) is not below its Critical Level (90), so it never raises a warning. Set it lower than the Critical Level, or leave it blank to turn it off.', MESSAGE_LEVEL_WARN)));
	// The ignore pattern of the same save is still kept.
	expect($GLOBALS['__test_config_writes'])->toBe(array(array('hmib_alert_storage_ignore_valid', '^/mnt')));
});

it('leaves the pattern alone when another settings tab is saved', function () {
	hmib_global_settings_update();

	expect($GLOBALS['__test_config_writes'])->toBe(array());
});
