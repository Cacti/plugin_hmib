<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the plugin lifecycle contract functions in setup.php:
 * plugin_hmib_check_config(), plugin_hmib_upgrade(),
 * plugin_hmib_uninstall(), hmib_check_dependencies(), and
 * hmib_check_upgrade()'s page-guard and version-drift branches.
 *
 * hmib_check_upgrade() include_once()s Cacti core's database.php/
 * functions.php via $config['library_path'], so that is pointed at
 * throwaway empty stub files for the duration of these tests.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	$stubLibraryPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stubLibraryPath)) {
		mkdir($stubLibraryPath, 0777, true);
	}

	file_put_contents($stubLibraryPath . '/database.php', "<?php\n");
	file_put_contents($stubLibraryPath . '/functions.php', "<?php\n");

	$GLOBALS['config']['library_path'] = $stubLibraryPath;
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']            = array();
	$GLOBALS['__test_enabled_hooks_calls'] = array();
	test_set_current_page('hmib.php');

	// Sandbox base_path so any upgrade-path test (hmib_check_upgrade drifts and
	// runs hmib_prune_files) operates on a throwaway tree with a minimal
	// INFO, never the real checkout.
	$GLOBALS['__hmib_base_restore'] = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/hmib-test-' . uniqid();
	mkdir($base . '/plugins/hmib', 0777, true);
	file_put_contents($base . '/plugins/hmib/INFO', "[info]\nversion = 9.9.9\nname = hmib\nlongname = Host MIB\nauthor = x\nhomepage = x\n");
	$GLOBALS['config']['base_path'] = $base;
});

afterEach(function () {
	if (isset($GLOBALS['__hmib_base_restore'])) {
		$GLOBALS['config']['base_path'] = $GLOBALS['__hmib_base_restore'];
	}
});

it('reports the config as always valid', function () {
	expect(plugin_hmib_check_config())->toBeTrue();
});

it('reports that an upgrade always succeeds', function () {
	expect(plugin_hmib_upgrade())->toBeTrue();
});

it('registers the watch list page in the admin realm on upgrade', function () {
	$GLOBALS['__test_registered_realms'] = array();

	plugin_hmib_upgrade();

	expect(array_column($GLOBALS['__test_registered_realms'], 'file'))->toContain('hmib_types.php,hmib_watch.php');
});

it('reports that its dependencies are always satisfied', function () {
	expect(hmib_check_dependencies())->toBeTrue();
});

it('drops every table it owns on uninstall', function () {
	plugin_hmib_uninstall();

	$drops = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'DROP TABLE') !== false;
	});

	expect(count($drops))->toBe(25);
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_collector_status');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_hrSWRun_events')->toContain('plugin_hmib_hrSWInstalled_events')->toContain('plugin_hmib_searches');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_hrSWRun_state');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_alarms');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_watch');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_alarm_outbox');
	expect(implode("\n", array_column($drops, 'sql')))->toContain('plugin_hmib_watch_memory')->toContain('plugin_hmib_watch_history')->toContain('plugin_hmib_watch_breaches')->toContain('plugin_hmib_watch_recent')->toContain('plugin_hmib_watch_baseline')->toContain('plugin_hmib_hrFS');

	// The tables are gone, so core must not drop the columns added to them; it still drops the tables it created.
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain("DELETE FROM plugin_db_changes WHERE plugin = 'hmib' AND method = 'addcolumn' AND `table` LIKE 'plugin\\_hmib\\_%'");

	// A kept UUID with restarted sequences would be dropped as stale by Alarm Manager.
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain("DELETE FROM settings WHERE name = 'hmib_instance_uuid'")
		// What was sent to each remote goes; the setting itself stays, like every other.
		->toContain("DELETE FROM settings WHERE name LIKE 'hmib\\_remote\\_sent\\_%' OR name LIKE 'hmib\\_remote\\_asked\\_%'");
	expect(preg_grep('/hmib_remote_collection/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());
});

it('removes the run times and heartbeats on uninstall, and keeps the saved settings', function () {
	plugin_hmib_uninstall();

	$sql = "DELETE FROM settings WHERE name LIKE 'hmib\\_%\\_lastrun' OR name LIKE 'hmib\\_%\\_lastrun\\_%' OR name LIKE 'hmib\\_poller\\_heartbeat\\_%'";

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain($sql);

	// What the patterns match, as MySQL's LIKE does: % any text, _ one character, \_ an underscore.
	$like = function (string $name): bool {
		foreach (array('hmib\_%\_lastrun', 'hmib\_%\_lastrun\_%', 'hmib\_poller\_heartbeat\_%') as $pattern) {
			$regex = '';

			for ($i = 0; $i < strlen($pattern); $i++) {
				$char = $pattern[$i];

				if ($char === '\\') {
					$regex .= preg_quote($pattern[++$i], '/');
				} else {
					$regex .= $char === '%' ? '.*' : ($char === '_' ? '.' : preg_quote($char, '/'));
				}
			}

			if (preg_match('/\A' . $regex . '\z/s', $name)) {
				return true;
			}
		}

		return false;
	};

	foreach (array('hmib_autodiscovery_lastrun', 'hmib_autodiscovery_lastrun_2', 'hmib_automation_lastrun', 'hmib_watch_graphs_lastrun', 'hmib_hrSWRunPerf_lastrun', 'hmib_poller_heartbeat_1', 'hmib_poller_heartbeat_12') as $name) {
		expect($like($name))->toBeTrue();
	}

	// No setting of the settings page is removed.
	$GLOBALS['tabs']      = array();
	$GLOBALS['settings']  = array();
	$GLOBALS['item_rows'] = array(10 => '10');
	test_set_current_page('settings.php');
	hmib_config_settings();

	$saved = array_keys($GLOBALS['settings']['hmib']);

	expect($saved)->toContain('hmib_autodiscovery_freq')->toContain('hmib_automation_frequency');
	expect(array_values(array_filter($saved, $like)))->toBe(array());
	expect($like('hmib_autodiscovery_freq'))->toBeFalse();
	expect($like('hmib_lastrun'))->toBeFalse();
});

it('imports no thold templates in the upgrade, whose core arrays may still be loading', function () {
	hmib_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');
	// thold 2.0 or later, with its tables: hmib_thold_templates_import() would import.
	hmib_test_mock_db('db_table_exists', 'thold_template', true);

	expect(hmib_thold_ready())->toBeTrue();

	// Every template is there, so an import would only look them up.
	$looked = 0;

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', function ($sql, $params) use (&$looked) {
		$looked++;

		return array_map(fn ($hash) => array('id' => 1, 'hash' => $hash), $params);
	});

	hmib_check_upgrade();

	expect($looked)->toBe(0);
	expect(preg_grep('/thold_template/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toBe(array());

	// The next main poller run imports them.
	$poller = plugin_test_read_source('poller_hmib.php');

	expect(preg_match('/^function hmib_threshold_mode_sync\(.*?^}\n/ms', plugin_test_read_source('includes/alarms.php'), $sync))->toBe(1);
	expect($sync[0])->toContain('if (hmib_is_main()) {' . "\n\t\t\thmib_thold_templates_import();");
	expect($poller)->toContain("\thmib_threshold_mode_sync();\n");
});

it('skips the version check on pages that do not need it', function () {
	test_set_current_page('graphs.php');

	hmib_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('re-enables hooks and updates plugin_config when the version drifts', function () {
	hmib_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');

	$GLOBALS['__test_registered_hooks'] = array();

	hmib_check_upgrade();

	expect($GLOBALS['__test_enabled_hooks_calls'])->toBe(array('hmib'));
	expect(array_column($GLOBALS['__test_registered_hooks'], 'hook'))->toBe(array('global_settings_update', 'replicate_out'));

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	$info = plugin_hmib_version();

	expect($updates)->toHaveCount(2);
	expect($updates[0]['params'])->toBe(array($info['version']));
	expect($updates[1]['params'])->toBe(array($info['version'], $info['longname'], $info['author'], $info['homepage'], 'hmib'));
});

it('converts only validly named MyISAM tables when the version drifts', function () {
	hmib_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');
	hmib_test_mock_db('db_fetch_assoc', 'information_schema', array(
		array('name' => 'plugin_hmib_hrSWRun'),
		array('name' => 'plugin_hmib_x` ENGINE=MEMORY; -- '),
	));

	hmib_check_upgrade();

	$alters = array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return strpos($sql, 'ENGINE=InnoDB') !== false && strpos($sql, 'ALTER TABLE') === 0;
	});

	expect(array_values($alters))->toBe(array('ALTER TABLE `plugin_hmib_hrSWRun` ENGINE=InnoDB'));
});

it('adds the frequency columns and drops the global last run settings on upgrade', function () {
	$GLOBALS['__test_added_columns'] = array();
	hmib_test_mock_db('db_fetch_cell', 'plugin_config', '0.0.0');

	hmib_check_upgrade();

	$collectors = array('hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor');

	$deleted = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['sql'] === 'DELETE FROM settings WHERE name = ?';
	}));

	expect(array_column(array_column($deleted, 'params'), 0))->toBe(array_map(fn ($name) => 'hmib_' . $name . '_lastrun', $collectors));
	expect(array_column(array_column($GLOBALS['__test_added_columns'], 1), 'name'))->toBe(array_merge(array('ifIndex', 'diskMedia', 'diskRemovable', 'diskCapacity', 'event_id', 'email', 'last_start', 'memory_measure', 'memory_warmup', 'growth_percent', 'growth_min_mb', 'growth_period', 'growth_severity', 'sustained_mb', 'sustained_time',
		'sustained_severity', 'repeated_mb', 'repeated_count', 'repeated_window', 'repeated_severity', 'graph', 'notify', 'email',
		'rapid_percent', 'rapid_min_mb', 'rapid_time', 'rapid_severity', 'rapid_manual', 'baseline_percent', 'baseline_min_mb', 'baseline_time', 'baseline_learn', 'baseline_severity', 'restart_uptime', 'restart_severity', 'first_seen', 'cpu_percent', 'perf_time'), array_map(fn ($name) => $name . '_freq', $collectors), array('hrMemorySize', 'poller_id')));
	expect(end($GLOBALS['__test_added_columns'])[0])->toBe('plugin_hmib_processes');
});

it('adds the default OS types once, on the upgrade from a version before 4.1.0', function (string $old, int $inserts) {
	hmib_test_mock_db('db_fetch_cell', 'plugin_config', $old);

	hmib_check_upgrade();

	$added = array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return strpos($sql, 'INSERT IGNORE INTO `plugin_hmib_hrSystemTypes`') === 0;
	});

	expect($added)->toHaveCount($inserts);
})->with(array(
	'from 4.0.3' => array('4.0.3', 1),
	'from 4.1.0' => array('4.1.0', 0),
));
