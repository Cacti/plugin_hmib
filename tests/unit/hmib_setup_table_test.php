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

it('adds the event id and email of the alarm outbox, the poller of the process table and the frequency columns of the OS types', function () {
	$GLOBALS['__test_added_columns'] = array();

	hmib_setup_table();

	expect(array_column(array_column($GLOBALS['__test_added_columns'], 1), 'name'))
		->toBe(array('event_id', 'email', 'memory_measure', 'memory_warmup', 'growth_percent', 'growth_min_mb', 'growth_period', 'growth_severity', 'sustained_mb', 'sustained_time',
		'sustained_severity', 'repeated_mb', 'repeated_count', 'repeated_window', 'repeated_severity', 'graph', 'notify', 'email',
		'rapid_percent', 'rapid_min_mb', 'rapid_time', 'rapid_severity', 'rapid_manual', 'baseline_percent', 'baseline_min_mb', 'baseline_time', 'baseline_learn', 'baseline_severity', 'poller_id', 'hrDevices_freq', 'hrSWRun_freq', 'hrSWRunPerf_freq', 'hrSWInstalled_freq', 'hrStorage_freq', 'hrProcessor_freq'));
	expect(array_values(array_unique(array_slice(array_column($GLOBALS['__test_added_columns'], 0), 0, 29))))->toBe(array('plugin_hmib_alarm_outbox', 'plugin_hmib_watch', 'plugin_hmib_processes'));
});
