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
 * The shipped thold templates against a real thold: import and threshold
 * creation run in tests/support/thold_live.php, a separate process, because the
 * stubs of this test run would stand in for Cacti. thold is enabled for that
 * run only; the other tests expect it off.
 */

require_once __DIR__ . '/../support/db.php';

/**
 * Enables or disables thold through Cacti's own command line tool.
 *
 * @param string $action 'enable' or 'disable'.
 *
 * @return void
 */
function hmib_test_thold_plugin(string $action): void {
	$cli = dirname(__DIR__, 4) . '/cli/plugin_manage.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --plugin=thold --' . $action . ' 2>&1');
}

/**
 * Why this test cannot run here.
 *
 * @return string|null The reason, or null when it can.
 */
function hmib_test_thold_missing(): ?string {
	$pdo = hmib_test_connect();

	if ($pdo === null) {
		return 'No MariaDB with a Cacti schema is reachable (see tests/support/db.php).';
	}

	if (!is_file(dirname(__DIR__, 3) . '/thold/includes/functions.php') || !$pdo->query("SHOW TABLES LIKE 'thold_data'")->fetchColumn()) {
		return 'thold is not installed in this Cacti.';
	}

	return null;
}

it('imports the shipped templates into thold and creates thresholds once', function () {
	$missing = hmib_test_thold_missing();

	if ($missing !== null) {
		$this->markTestSkipped($missing);
	}

	$was_enabled = (int) hmib_test_connect()->query("SELECT status FROM plugin_config WHERE directory = 'thold'")->fetchColumn() === 1;

	try {
		hmib_test_thold_plugin('enable');

		$output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../support/thold_live.php') . ' 2>&1');
	} finally {
		if (!$was_enabled) {
			hmib_test_thold_plugin('disable');
		}
	}

	$result = json_decode(substr($output, (int) strpos($output, '{')), true);

	expect($result)->toBeArray($output);

	if (isset($result['skip'])) {
		$this->markTestSkipped($result['skip']);
	}

	expect($result['mode'])->toBe('thold');
	expect($result['imported'])->toBe(3);
	expect($result['again'])->toBe(0);
	expect($result['templates'])->toHaveCount(3);

	// name order: CPU, process count, storage
	expect(array_column($result['templates'], 'thold_hi'))->toEqual(array('90', '1000', '90'));
	expect(array_column($result['templates'], 'thold_warning_hi'))->toEqual(array('70', '500', ''));
	expect($result['templates'][2]['percent_ds'])->toBe('hdd_total');

	// CPU, processes and the one fixed disk: not memory, not the ignored mount
	expect(array_column($result['thresholds'], 'data_source_name'))->toBe(array('cpu', 'hdd_used', 'proc'));
	expect($result['thresholds'][1]['snmp_index'])->toBe('31');
	expect($result['thresholds'][1]['percent_ds'])->toBe('hdd_total');
	expect($result['second'])->toBe(0);

	// the Device's list is where thold sends both severities
	expect(array_column($result['notify'], 'notify_alert'))->toEqual(array_fill(0, 3, $result['list']));
	expect(array_column($result['notify'], 'notify_warning'))->toEqual(array_fill(0, 3, $result['list']));
	expect($result['emails'])->toBe(array_fill(0, 3, array('ops@example.invalid', 'ops@example.invalid')));

	// changes reach the thresholds: the Device off its list (the unlinked process threshold keeps it), CPU off, storage warning at 60
	expect(array_column($result['off'], 'thold_enabled'))->toBe(array('off', 'on', 'on'));
	expect(array_column($result['off'], 'thold_warning_hi'))->toEqual(array('', '60', '500'));
	expect(array_column($result['off'], 'notify_alert'))->toEqual(array(0, 0, $result['list']));
	expect($result['on'][0])->toEqual(array('data_source_name' => 'cpu', 'thold_enabled' => 'on', 'thold_hi' => '95', 'thold_warning_hi' => ''));
});
