<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the thold templates and the thresholds created from them.
 * thold itself is replaced by the recorders below.
 */

if (!function_exists('thold_template_import')) {
	function thold_template_import($xml) {
		$GLOBALS['__thold_imports'][] = $xml;

		if (($GLOBALS['__thold_throw'] ?? '') === 'import') {
			throw new RuntimeException('import broke');
		}

		return $GLOBALS['__thold_import_result'] ?? array();
	}
}

if (!function_exists('thold_create_from_template')) {
	function thold_create_from_template($local_data_id, $local_graph_id, $data_template_rrd_id, $template, &$message) {
		if (($GLOBALS['__thold_throw'] ?? '') === 'create' || in_array($local_data_id, $GLOBALS['__thold_throw_ids'] ?? array(), true)) {
			throw new RuntimeException('create broke');
		}

		$GLOBALS['__thold_creates'][] = array($local_data_id, $local_graph_id, $data_template_rrd_id, $template);

		return $GLOBALS['__thold_create_result'] ?? true;
	}
}

if (!function_exists('thold_template_update_thresholds')) {
	function thold_template_update_thresholds($id) {
		if (($GLOBALS['__thold_throw'] ?? '') === 'update') {
			throw new RuntimeException('update broke');
		}

		$GLOBALS['__thold_pushes'][] = $id;
	}
}

beforeAll(function () {
	foreach (array('thresholds', 'alarms', 'thold') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'thold_template', true);
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	$GLOBALS['__thold_imports']         = array();
	$GLOBALS['__thold_creates']         = array();
	$GLOBALS['__thold_pushes']          = array();
	$GLOBALS['__thold_import_result']   = array('success' => array('Imported'));
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	unset($GLOBALS['__thold_throw'], $GLOBALS['__thold_create_result'], $GLOBALS['hmib_thold_functions'],
		$GLOBALS['__thold_throw_ids'], $GLOBALS['hmib_thold_load_logged']);
});

/**
 * Fakes the three imported templates: ids 1 (cpu), 2 (storage), 3 (processes).
 *
 * @return void
 */
function hmib_test_thold_imported(): void {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', function ($sql, $params) {
		$rows = array();
		$id   = 0;

		foreach (HMIB_THOLD_TEMPLATES as $template) {
			$id++;

			if (in_array($template['hash'], $params, true)) {
				$rows[] = array('id' => $id, 'hash' => $template['hash']);
			}
		}

		return $rows;
	});
}

/**
 * One row of the data source query.
 *
 * @param string      $metric      Whose template it matches.
 * @param int         $id          The local data id.
 * @param int|null    $type        hrStorage type, null without a row.
 * @param string|null $description hrStorage description.
 *
 * @return array The row.
 */
function hmib_test_thold_ds(string $metric, int $id, ?int $type = null, ?string $description = null): array {
	return array('thold_template_id' => array_search($metric, array_keys(HMIB_THOLD_TEMPLATES), true) + 1,
		'hash' => HMIB_THOLD_TEMPLATES[$metric]['hash'], 'local_data_id' => $id, 'local_graph_id' => $id + 1000,
		'data_template_rrd_id' => $id + 2000, 'type' => $type, 'description' => $description, 'size' => $type === null ? null : 100);
}

/**
 * Fakes the data source query. Rows of templates not asked for are left out, and
 * so are those in $existing when only missing thresholds are asked for.
 *
 * @param array $rows     hmib_test_thold_ds() rows.
 * @param int[] $existing Local data ids that have a threshold.
 *
 * @return void
 */
function hmib_test_thold_sources(array $rows, array $existing = array()): void {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM data_local', function ($sql, $params) use ($rows, $existing) {
		$missing_only = str_contains($sql, 'td.id IS NULL');

		return array_values(array_filter($rows, fn ($row) => in_array($row['hash'], $params, true)
			&& !($missing_only && in_array($row['local_data_id'], $existing, true))));
	});
}

/**
 * The writes made to thold_template, as id => column => value.
 *
 * @return array
 */
function hmib_test_thold_writes(): array {
	$writes = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_starts_with($call['sql'], 'UPDATE thold_template SET')) {
			preg_match_all('/(\w+) = \?/', strstr($call['sql'], 'WHERE', true), $columns);
			$values = $call['params'];
			$id     = array_pop($values);

			$writes[$id] = array_combine($columns[1], $values);
		}
	}

	$GLOBALS['__test_db_calls'] = array();

	return $writes;
}

it('does nothing when thold is not enabled', function () {
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));

	expect(hmib_thold_templates_import())->toBe(0);
	expect(hmib_thold_eligible(5))->toBe(array());
	expect(hmib_thold_create_for_host(5))->toBe(0);
	expect(hmib_thold_create_missing())->toBe(0);
	expect($GLOBALS['__thold_imports'])->toBe(array());
	expect($GLOBALS['__thold_creates'])->toBe(array());
});

it('does nothing when thold is enabled without its tables', function () {
	hmib_test_reset_db_mocks();

	expect(hmib_thold_templates_import())->toBe(0);
	expect(hmib_thold_create_missing())->toBe(0);
	expect($GLOBALS['__thold_imports'])->toBe(array());
});

it('imports only the templates thold does not have, with the configured levels', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_warning' => '', 'hmib_alert_storage_critical' => '85');

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', array(array('id' => 1, 'hash' => HMIB_THOLD_CPU_HASH)));

	expect(hmib_thold_templates_import())->toBe(2);
	expect($GLOBALS['__thold_imports'][0])->toContain(HMIB_THOLD_STORAGE_HASH)
		->toContain('<thold_hi>85</thold_hi>')->toContain('<thold_warning_hi></thold_warning_hi>');
	expect($GLOBALS['__thold_imports'][1])->toContain(HMIB_THOLD_PROCESSES_HASH)
		->toContain('<thold_hi>1000</thold_hi>')->toContain('<thold_warning_hi>500</thold_warning_hi>');
});

it('neither imports nor creates for a metric with both levels off', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_cpu_warning' => '', 'hmib_alert_cpu_critical' => '0');

	expect(hmib_thold_templates_import())->toBe(2);
	expect(implode('', $GLOBALS['__thold_imports']))->not->toContain(HMIB_THOLD_CPU_HASH);

	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));

	expect(hmib_thold_create_for_host(5))->toBe(0);
	expect(hmib_thold_create_missing())->toBe(0);
});

it('writes the levels into the templates and pushes them to the thresholds, and never a notification list', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_warning' => '');
	hmib_test_thold_imported();

	hmib_thold_templates_import();

	expect(hmib_test_thold_writes())->toEqual(array(
		1 => array('thold_hi' => '90', 'thold_warning_hi' => '70', 'thold_enabled' => 'on'),
		2 => array('thold_hi' => '90', 'thold_warning_hi' => '', 'thold_enabled' => 'on'),
	));
	expect($GLOBALS['__thold_pushes'])->toBe(array(1, 2));
});

it('gives the hmib thresholds the notification lists of their Devices, after creating the missing ones', function () {
	$creates = null;
	$updates = array();
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));
	hmib_test_mock_db('db_execute_prepared', 'UPDATE thold_data', function ($sql, $params) use (&$creates, &$updates) {
		$creates   = count($GLOBALS['__thold_creates']);
		$updates[] = $params;

		return true;
	});

	hmib_threshold_mode_sync();

	expect($updates)->toBe(array(array_column(HMIB_THOLD_TEMPLATES, 'hash')));
	expect($creates)->toBe(1);
});

it('imports the templates thold lacks on the main poller run, as the upgrade leaves that to it', function () {
	hmib_test_thold_sources(array());

	hmib_threshold_mode_sync();

	expect($GLOBALS['__thold_imports'])->toHaveCount(cacti_count(HMIB_THOLD_TEMPLATES));
});

it('sets no notification lists outside thold mode', function () {
	$GLOBALS['__test_disabled_plugins'] = array('thold');

	hmib_thold_lists_sync();

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'thold_data')))->toBe(array());
});

it('pushes only what a settings change touched', function () {
	hmib_test_thold_imported();
	hmib_thold_templates_import();
	hmib_test_thold_writes();
	$GLOBALS['__thold_pushes'] = array();

	hmib_thold_templates_import();
	expect($GLOBALS['__thold_pushes'])->toBe(array());

	$GLOBALS['__test_config']['hmib_alert_cpu_warning'] = '60';
	hmib_thold_templates_import();
	expect(hmib_test_thold_writes())->toEqual(array(1 => array('thold_hi' => '90', 'thold_warning_hi' => '60', 'thold_enabled' => 'on')));
	expect($GLOBALS['__thold_pushes'])->toBe(array(1));
});

it('disables the thresholds of a metric with both levels off, and enables them again', function () {
	hmib_test_thold_imported();
	hmib_thold_templates_import();
	hmib_test_thold_writes();

	$GLOBALS['__test_config']['hmib_alert_cpu_warning']  = '';
	$GLOBALS['__test_config']['hmib_alert_cpu_critical'] = '0';
	hmib_thold_templates_import();
	expect(hmib_test_thold_writes())->toEqual(array(1 => array('thold_hi' => '', 'thold_warning_hi' => '', 'thold_enabled' => 'off')));

	$GLOBALS['__test_config']['hmib_alert_cpu_critical'] = '95';
	hmib_thold_templates_import();
	expect(hmib_test_thold_writes())->toEqual(array(1 => array('thold_hi' => '95', 'thold_warning_hi' => '', 'thold_enabled' => 'on')));
});

it('applies the settings again to a template that had to be imported again', function () {
	hmib_test_thold_imported();
	hmib_thold_templates_import();
	hmib_test_thold_writes();

	// thold reinstalled: the templates are gone, then there again
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', array());
	hmib_thold_templates_import();
	hmib_test_thold_imported();
	hmib_thold_templates_import();

	expect(hmib_test_thold_writes()[1])->toEqual(array('thold_hi' => '90', 'thold_warning_hi' => '70', 'thold_enabled' => 'on'));
});

it('creates thresholds only for eligible storage rows', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(
		hmib_test_thold_ds('storage', 1, 14, '/'),
		hmib_test_thold_ds('storage', 2, 14, '/run/lock'),
		hmib_test_thold_ds('storage', 3, 12, 'Physical memory'),
		hmib_test_thold_ds('storage', 4),
	));

	expect(hmib_thold_eligible(5))->toBe(array(
		array('local_data_id' => 1, 'local_graph_id' => 1001, 'data_template_rrd_id' => 2001, 'thold_template_id' => 2),
	));
	expect(hmib_thold_create_for_host(5))->toBe(1);
	expect($GLOBALS['__thold_creates'])->toBe(array(array(1, 1001, 2001, 2)));
});

it('does not create duplicates', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1), hmib_test_thold_ds('processes', 2)), array(1));

	expect(hmib_thold_create_for_host(5))->toBe(1);
	expect($GLOBALS['__thold_creates'])->toBe(array(array(2, 1002, 2002, 3)));
});

it('creates at most a batch of missing thresholds per run', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array_map(fn ($id) => hmib_test_thold_ds('cpu', $id), range(1, HMIB_THOLD_BATCH + 50)));

	expect(hmib_thold_create_missing())->toBe(HMIB_THOLD_BATCH);
});

it('creates thresholds for graphs that already exist on every run, without graph automation', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));

	hmib_threshold_mode_sync();

	expect($GLOBALS['__thold_creates'])->toBe(array(array(1, 1001, 2001, 1)));
});

it('logs once and continues when import fails', function () {
	$GLOBALS['__thold_import_result'] = array('failure' => array('Errors encountered'));

	expect(hmib_thold_templates_import())->toBe(0);
	expect(hmib_thold_templates_import())->toBe(0);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('Errors encountered');

	// once everything is there, the next failure is logged again
	hmib_test_thold_imported();
	expect(hmib_thold_templates_import())->toBe(0);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', array());
	expect(hmib_thold_templates_import())->toBe(0);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(2);
});

it('logs an import that throws', function () {
	$GLOBALS['__thold_throw'] = 'import';

	expect(hmib_thold_templates_import())->toBe(0);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('import broke');
});

it('logs once when thold cannot be loaded, and creates nothing', function () {
	$real = $GLOBALS['config']['base_path'];

	// no thold there: the real one of this tree must not be loaded over the recorders
	$GLOBALS['config']['base_path']  = '/nonexistent';
	$GLOBALS['hmib_thold_functions'] = array('hmib_test_no_such_function');

	expect(hmib_thold_templates_import())->toBe(0);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('thold cannot be loaded');

	// clears the flag that logs this once
	$GLOBALS['__test_config']    = array();
	$GLOBALS['__test_cacti_log'] = array();
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));

	hmib_thold_templates_import();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('thold cannot be loaded');
	expect(hmib_test_thold_writes())->toBe(array());
	expect(hmib_thold_create_missing())->toBe(0);

	$GLOBALS['config']['base_path'] = $real;
});

it('includes thold from the Cacti base path', function () {
	$base = sys_get_temp_dir() . '/hmib-thold-' . bin2hex(random_bytes(6));
	$real = $GLOBALS['config']['base_path'];

	mkdir($base . '/plugins/thold/includes', 0700, true);
	mkdir($base . '/lib', 0700);
	file_put_contents($base . '/lib/xml.php', '<?php');
	file_put_contents($base . '/plugins/thold/includes/functions.php', '<?php function hmib_test_fake_thold() {}');

	$GLOBALS['config']['base_path']  = $base;
	$GLOBALS['hmib_thold_functions'] = array('hmib_test_fake_thold');

	try {
		expect(hmib_thold_load())->toBeTrue();
	} finally {
		$GLOBALS['config']['base_path'] = $real;
		array_map('unlink', array($base . '/lib/xml.php', $base . '/plugins/thold/includes/functions.php'));
		array_map('rmdir', array($base . '/lib', $base . '/plugins/thold/includes', $base . '/plugins/thold', $base . '/plugins', $base));
	}
});

it('logs a push that fails and tries again on the next run', function () {
	$GLOBALS['__thold_throw'] = 'update';
	hmib_test_thold_imported();

	hmib_thold_templates_import();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('update broke');

	unset($GLOBALS['__thold_throw']);
	hmib_thold_templates_import();
	expect($GLOBALS['__thold_pushes'])->toBe(array(1, 2));
});

it('logs a threshold thold refuses to create, and one that throws', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 41)));

	$GLOBALS['__thold_create_result'] = false;
	expect(hmib_thold_create_for_host(5))->toBe(0);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('DS[41]');

	$GLOBALS['__thold_throw'] = 'create';
	expect(hmib_thold_create_for_host(5))->toBe(0);
	expect($GLOBALS['__test_cacti_log'][1])->toContain('create broke');
});

it('creates nothing when the data source query fails', function () {
	hmib_test_thold_imported();
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM data_local', false);

	expect(hmib_thold_create_missing())->toBe(0);
});

it('goes on to the next data source when one throws, and names it once', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 41), hmib_test_thold_ds('cpu', 42)));
	$GLOBALS['__thold_throw_ids'] = array(41);

	expect(hmib_thold_create_missing())->toBe(1);
	expect($GLOBALS['__thold_creates'])->toBe(array(array(42, 1042, 2042, 1)));
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('DS[41]');
});

it('writes a template again when the update failed', function () {
	hmib_test_thold_imported();
	hmib_test_mock_db('db_execute_prepared', 'UPDATE thold_template', false);

	hmib_thold_templates_import();
	expect($GLOBALS['__thold_pushes'])->toBe(array());
	expect($GLOBALS['__test_config'])->not->toHaveKey('hmib_thold_applied');
	expect($GLOBALS['__test_cacti_log'][0])->toContain('could not be updated');

	hmib_test_mock_db('db_execute_prepared', 'UPDATE thold_template', true);
	hmib_thold_templates_import();
	expect($GLOBALS['__thold_pushes'])->toBe(array(1, 2));
});

it('logs once that thold cannot be loaded for creating thresholds', function () {
	$real = $GLOBALS['config']['base_path'];

	$GLOBALS['config']['base_path']  = '/nonexistent';
	$GLOBALS['hmib_thold_functions'] = array('hmib_test_no_such_function');
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(hmib_test_thold_ds('cpu', 1)));

	try {
		expect(hmib_thold_create_for_host(5))->toBe(0);
		expect(hmib_thold_create_for_host(6))->toBe(0);
	} finally {
		$GLOBALS['config']['base_path'] = $real;
	}

	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('thold cannot be loaded');
});
