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

		return $GLOBALS['__thold_import_result'] ?? array();
	}
}

if (!function_exists('thold_create_from_template')) {
	function thold_create_from_template($local_data_id, $local_graph_id, $data_template_rrd_id, $template, &$message) {
		$GLOBALS['__thold_creates'][] = array($local_data_id, $local_graph_id, $data_template_rrd_id, $template);

		return true;
	}
}

beforeAll(function () {
	foreach (array('thresholds', 'thold') as $file) {
		require_once __DIR__ . '/../../includes/' . $file . '.php';
	}
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_disabled_plugins'] = array();
	$GLOBALS['__thold_imports']         = array();
	$GLOBALS['__thold_creates']         = array();
	$GLOBALS['__thold_import_result']   = array('success' => array('Imported'));
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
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
				$rows[] = array('id' => $id, 'hash' => $template['hash'], 'data_template_id' => 100 + $id, 'data_source_name' => $template['data_source']);
			}
		}

		return $rows;
	});
}

/**
 * One data source of the eligibility query, with its joined hrStorage row.
 *
 * @param int         $id          The local data id.
 * @param int|null    $type        hrStorage type, null without a row.
 * @param string|null $description hrStorage description.
 *
 * @return array The row.
 */
function hmib_test_thold_ds(int $id, ?int $type = null, ?string $description = null): array {
	return array('local_data_id' => $id, 'local_graph_id' => $id + 1000, 'data_template_rrd_id' => $id + 2000,
		'type' => $type, 'description' => $description, 'size' => $type === null ? null : 100);
}

/**
 * Fakes the data sources of one Device, per data template id.
 *
 * @param array<int, array> $by_template data_template_id => rows.
 *
 * @return void
 */
function hmib_test_thold_sources(array $by_template): void {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM data_local', function ($sql, $params) use ($by_template) {
		return $by_template[end($params)] ?? array();
	});
}

it('does nothing when thold is not enabled', function () {
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_thold_sources(array(101 => array(hmib_test_thold_ds(1))));

	expect(hmib_thold_templates_import())->toBe(0);
	expect(hmib_thold_eligible(5))->toBe(array());
	expect(hmib_thold_create_for_host(5))->toBe(0);
	expect($GLOBALS['__thold_imports'])->toBe(array());
	expect($GLOBALS['__thold_creates'])->toBe(array());
});

it('imports only the templates thold does not have, with the configured levels', function () {
	$GLOBALS['__test_config'] = array('hmib_alert_storage_warning' => '', 'hmib_alert_storage_critical' => '85');

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM thold_template', array(array('hash' => HMIB_THOLD_CPU_HASH)));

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
	hmib_test_thold_sources(array(101 => array(hmib_test_thold_ds(1))));

	expect(hmib_thold_create_for_host(5))->toBe(0);
});

it('creates thresholds only for eligible storage rows', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(102 => array(
		hmib_test_thold_ds(1, 14, '/'),
		hmib_test_thold_ds(2, 14, '/run/lock'),
		hmib_test_thold_ds(3, 12, 'Physical memory'),
		hmib_test_thold_ds(4),
	)));

	expect(hmib_thold_eligible(5))->toBe(array(
		array('local_data_id' => 1, 'local_graph_id' => 1001, 'data_template_rrd_id' => 2001, 'thold_template_id' => 2),
	));
	expect(hmib_thold_create_for_host(5))->toBe(1);
	expect($GLOBALS['__thold_creates'])->toBe(array(array(1, 1001, 2001, 2)));
});

it('does not create duplicates', function () {
	hmib_test_thold_imported();
	hmib_test_thold_sources(array(101 => array(hmib_test_thold_ds(1)), 103 => array(hmib_test_thold_ds(2))));
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM thold_data', function ($sql, $params) {
		return $params === array(1, 1) ? '1' : '0';
	});

	expect(hmib_thold_create_for_host(5))->toBe(1);
	expect($GLOBALS['__thold_creates'])->toBe(array(array(2, 1002, 2002, 3)));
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
	hmib_test_reset_db_mocks();
	expect(hmib_thold_templates_import())->toBe(0);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(2);
});
