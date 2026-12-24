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
 * Adds or removes the scale benchmark's devices on a Cacti server. Run it
 * from an installed plugin: plugins/hmib/tests/bench/.
 */

// tests/ can sit inside the web root on a git-clone install.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

const HMIB_BENCH_SITE = 'hmib-bench';

/**
 * Expands a port range such as '1161-1164'.
 *
 * @param string $range A port or a range of ports.
 *
 * @return array<int, int>
 */
function hmib_bench_ports(string $range): array {
	if (preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $range, $m)) {
		$first = (int) $m[1];
		$last  = (int) ($m[2] ?? $m[1]);

		if ($first >= 1 && $first <= $last && $last <= 65535) {
			return range($first, $last);
		}
	}

	throw new InvalidArgumentException("Invalid ports: $range");
}

/**
 * Parses '--name=value' options, refusing anything else: a typo of --dry-run
 * must not add hundreds of devices.
 *
 * @param array<int, string> $args    The arguments.
 * @param array<int, string> $allowed The option names accepted.
 *
 * @return array<string, string> name => value.
 */
function hmib_bench_parse_args(array $args, array $allowed): array {
	$options = [];

	foreach ($args as $arg) {
		[$name, $value] = array_pad(explode('=', $arg, 2), 2, '');

		if (!str_starts_with($name, '--') || !in_array(substr($name, 2), $allowed, true)) {
			throw new InvalidArgumentException("Unknown option: $arg");
		}

		$name = substr($name, 2);

		if ($name == 'dry-run' && $arg !== '--dry-run') {
			throw new InvalidArgumentException("--dry-run takes no value: $arg");
		}

		if ($name == 'count' && (!ctype_digit($value) || $value < 1)) {
			throw new InvalidArgumentException("--count must be a positive number: $arg");
		}

		$options[$name] = $value;
	}

	return $options;
}

/**
 * A device's simulator port. Round-robin shifted by one each cycle: plain
 * round-robin over an even number of ports puts every even (Linux, larger)
 * device on every second agent. capacity.sh uses the same mapping.
 *
 * @param int             $device The device number, from 1.
 * @param array<int, int> $ports  The simulator's ports.
 *
 * @return int
 */
function hmib_bench_port(int $device, array $ports): int {
	return $ports[($device - 1 + intdiv($device - 1, count($ports))) % count($ports)];
}

/**
 * The add_device.php arguments of one benchmark device. Its community names
 * its snmpsim data file, and --proxy lets all devices share one address.
 *
 * @param int             $device      The device number, from 1.
 * @param string          $target      The simulator's address.
 * @param array<int, int> $ports       The simulator's ports.
 * @param int             $site_id     The benchmark site.
 * @param int             $template_id The benchmark device template.
 *
 * @return array<int, string>
 */
function hmib_bench_add_args(int $device, string $target, array $ports, int $site_id, int $template_id): array {
	return [
		sprintf('--description=hmib-bench-%04d', $device),
		'--ip=' . $target,
		'--port=' . hmib_bench_port($device, $ports),
		sprintf('--community=bench%04d', $device),
		'--version=2',
		'--avail=none',
		'--proxy',
		'--poller=1',
		'--site=' . $site_id,
		'--template=' . $template_id,
	];
}

/**
 * The shell command that runs a Cacti CLI script.
 *
 * @param string             $script The script's path.
 * @param array<int, string> $args   Its arguments.
 *
 * @return string
 */
function hmib_bench_command(string $script, array $args): string {
	return implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY, $script], $args))) . ' 2>&1';
}

/**
 * The id of the named row of a table, creating the row when asked to.
 *
 * @param string $table  'sites' or 'host_template'.
 * @param bool   $create Whether to create a missing row.
 *
 * @return int 0 when there is no such row.
 */
function hmib_bench_row_id(string $table, bool $create = false): int {
	$id = (int) db_fetch_cell_prepared("SELECT id FROM $table WHERE name = ?", [HMIB_BENCH_SITE]);

	if (!$id && $create) {
		if ($table == 'sites') {
			db_execute_prepared('INSERT INTO sites (name) VALUES (?)', [HMIB_BENCH_SITE]);
		} else {
			db_execute_prepared('INSERT INTO host_template (hash, name) VALUES (?, ?)', [md5(HMIB_BENCH_SITE), HMIB_BENCH_SITE]);
		}

		return hmib_bench_row_id($table);
	}

	return $id;
}

/**
 * Adds the benchmark devices, skipping those that exist, and registers each as
 * a Host MIB device so the next run collects it without auto discovery.
 *
 * @param int             $count  The number of devices.
 * @param string          $target The simulator's address.
 * @param array<int, int> $ports  The simulator's ports.
 *
 * @return int The exit code.
 */
function hmib_bench_add(int $count, string $target, array $ports): int {
	global $config;

	$site_id     = hmib_bench_row_id('sites', true);
	$template_id = hmib_bench_row_id('host_template', true);

	for ($device = 1; $device <= $count; $device++) {
		$name    = sprintf('hmib-bench-%04d', $device);
		$find    = 'SELECT id FROM host WHERE site_id = ? AND description = ?';
		$host_id = db_fetch_cell_prepared($find, [$site_id, $name]);

		if ($host_id) {
			$port    = hmib_bench_port($device, $ports);
			$current = db_fetch_row_prepared('SELECT hostname, snmp_port FROM host WHERE id = ?', [$host_id]);

			if ($current['hostname'] !== $target || (int) $current['snmp_port'] !== $port) {
				print "WARNING: $name keeps {$current['hostname']}:{$current['snmp_port']}, not $target:$port; run 'remove' first to change it\n";
			}
		} else {
			$output = [];

			exec(hmib_bench_command($config['base_path'] . '/cli/add_device.php', hmib_bench_add_args($device, $target, $ports, $site_id, $template_id)), $output, $status);

			$host_id = db_fetch_cell_prepared($find, [$site_id, $name]);

			if ($status !== 0 || !$host_id) {
				print "ERROR: Failed to add $name\n" . implode("\n", $output) . "\n";

				return 1;
			}
		}

		db_execute_prepared('INSERT INTO plugin_hmib_hrSystem (host_id) VALUES (?)
			ON DUPLICATE KEY UPDATE host_id = VALUES(host_id)', [$host_id]);

		if ($device % 50 == 0 || $device == $count) {
			print "NOTE: $device of $count devices present\n";
		}
	}

	return 0;
}

/**
 * Removes every device of the benchmark site, their hmib rows, and then the
 * site and device template.
 *
 * @return int The exit code.
 */
function hmib_bench_remove(): int {
	global $config;

	$site_id = hmib_bench_row_id('sites');

	if (!$site_id) {
		print "NOTE: There is no hmib-bench site, nothing to remove\n";

		return 0;
	}

	$ids = array_column(db_fetch_assoc_prepared('SELECT id FROM host WHERE site_id = ?', [$site_id]), 'id');

	// Every plugin table keyed by Device, including ones added after this script.
	$tables = array_column(db_fetch_assoc("SELECT TABLE_NAME AS name FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE 'plugin\\_hmib\\_%'
		AND COLUMN_NAME = 'host_id'"), 'name');

	foreach (array_chunk($ids, 100) as $chunk) {
		// Rows first: an interrupted remove then leaves Devices to remove again,
		// not rows without a Device.
		foreach ($tables as $table) {
			db_execute_prepared("DELETE FROM `$table` WHERE host_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
		}

		$output = [];

		exec(hmib_bench_command($config['base_path'] . '/cli/remove_device.php', ['--id=' . implode(',', $chunk), '--confirm']), $output, $status);

		if ($status !== 0) {
			print "ERROR: remove_device.php failed\n" . implode("\n", $output) . "\n";

			return 1;
		}
	}

	db_execute_prepared('DELETE FROM sites WHERE id = ?', [$site_id]);
	db_execute_prepared('DELETE FROM host_template WHERE id = ?', [hmib_bench_row_id('host_template')]);

	print 'NOTE: Removed ' . count($ids) . " devices\n";

	return 0;
}

if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
	// Not $action: plugins such as audit set the global $action while cli_check.php loads.
	$hmib_bench_action = $_SERVER['argv'][1] ?? '';

	try {
		$options = hmib_bench_parse_args(array_slice($_SERVER['argv'], 2), ['count', 'target', 'ports', 'dry-run']);
		$ports   = hmib_bench_ports($options['ports'] ?? '1161-1166');
	} catch (InvalidArgumentException $e) {
		print 'ERROR: ' . $e->getMessage() . "\n";

		exit(1);
	}

	$count  = (int) ($options['count'] ?? 0);
	$target = $options['target'] ?? '';
	$dryrun = isset($options['dry-run']);

	if (($hmib_bench_action != 'add' && $hmib_bench_action != 'remove') || ($hmib_bench_action == 'add' && ($count < 1 || $target == ''))) {
		print "usage: bench_devices.php add --count=N --target=<address> [--ports=1161-1166] [--dry-run]\n";
		print "       bench_devices.php remove\n";

		exit(1);
	}

	// A dry run needs no Cacti; the site and template ids are not known yet.
	if ($dryrun) {
		if ($hmib_bench_action == 'add') {
			for ($device = 1; $device <= $count; $device++) {
				print hmib_bench_command('cli/add_device.php', hmib_bench_add_args($device, $target, $ports, 0, 0)) . "\n";
			}
		} else {
			print "cli/remove_device.php --id=<devices of site hmib-bench> --confirm\n";
		}

		exit(0);
	}

	chdir(__DIR__ . '/../../../..');

	include './include/cli_check.php';

	exit($hmib_bench_action == 'add' ? hmib_bench_add($count, $target, $ports) : hmib_bench_remove());
}
