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
 * Builds snmpsim data for the scale benchmark from two recorded walks:
 *   snmpwalk -v2c -On -c <community> <host> .1.3.6.1.2.1.1 (and .1.3.6.1.2.1.25)
 * Writes bench0001.snmprec ... benchNNNN.snmprec, one per community.
 */

// tests/ can sit inside the web root on a git-clone install.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

/**
 * Parses 'snmpwalk -On' output into snmprec records.
 *
 * @param string $text The walk output.
 *
 * @return array<string, array{0: string, 1: string}> OID => (snmprec tag, value), in OID order.
 */
function hmib_bench_parse_walk(string $text): array {
	$records = [];

	// A value can run over several lines, so split only where an OID starts one.
	foreach (preg_split('/\R(?=\.\d+(?:\.\d+)* = )/', rtrim($text, "\r\n")) as $entry) {
		if (!preg_match('/^\.(\d+(?:\.\d+)*) = (?:([A-Za-z0-9-]+): ?)?(.*)$/s', $entry, $m)) {
			continue;
		}

		[, $oid, $type, $value] = $m;

		switch ($type) {
			case 'INTEGER':
				$record = ['2', preg_match('/\((-?\d+)\)|(-?\d+)/', $value, $n) ? end($n) : '0'];

				break;
			case 'Counter32':
			case 'Gauge32':
			case 'Counter64':
				$record = [$type == 'Counter32' ? '65' : ($type == 'Gauge32' ? '66' : '70'), (string) (int) $value];

				break;
			case 'Timeticks':
				$record = ['67', preg_match('/\((\d+)\)/', $value, $n) ? $n[1] : '0'];

				break;
			case 'OID':
				$record = ['6', ltrim(trim($value), '.')];

				break;
			case 'IpAddress':
				$record = ['64', trim($value)];

				break;
			case 'Hex-STRING':
				$record = ['4x', strtolower(preg_replace('/\s+/', '', $value))];

				break;
			case 'STRING':
			case '':
				// Anything untyped other than "" is an exception message, not a value.
				if ($type == '' && $value !== '""') {
					continue 2;
				}

				$value  = preg_replace('/\\\\([\\\\"])/', '$1', preg_replace('/^"(.*)"$/s', '$1', $value));
				$record = preg_match('/[^\x20-\x7e]/', $value) ? ['4x', bin2hex($value)] : ['4', $value];

				break;
			default:
				continue 2;
		}

		$records[$oid] = $record;
	}

	uksort($records, 'version_compare');

	return $records;
}

/**
 * The snmprec file of one simulated device: its walk with its own PIDs, three
 * renamed processes, five renamed packages and its own sysName.
 *
 * @param array<string, array{0: string, 1: string}> $records From hmib_bench_parse_walk().
 * @param int                                        $device  The device number, from 1.
 *
 * @return string
 */
function hmib_bench_snmprec(array $records, int $device): string {
	$suffix = sprintf('-%04d', $device);
	$offset = $device * 100000;
	$rename = [];

	foreach (['1.3.6.1.2.1.25.4.2.1.2.' => 3, '1.3.6.1.2.1.25.6.3.1.2.' => 5] as $prefix => $wanted) {
		$oids = array_values(array_filter(array_keys($records), function ($oid) use ($prefix) {
			return str_starts_with($oid, $prefix);
		}));

		// Spread over the table, starting at a row that moves with the device.
		for ($i = 0; $i < min($wanted, count($oids)); $i++) {
			$rename[$oids[($device + $i * intdiv(count($oids), $wanted) + $i * (count($oids) < $wanted)) % count($oids)]] = true;
		}
	}

	$out = '';

	foreach ($records as $oid => [$tag, $value]) {
		if (isset($rename[$oid])) {
			$value = $tag == '4x' ? $value . bin2hex($suffix) : $value . $suffix;
		} elseif ($oid === '1.3.6.1.2.1.1.5.0') {
			[$tag, $value] = ['4', 'hmib-bench' . $suffix];
		}

		// hrSWRunTable and hrSWRunPerfTable are indexed by PID.
		if (preg_match('/^(1\.3\.6\.1\.2\.1\.25\.(?:4\.2\.1|5\.1\.1)\.(\d+))\.(\d+)$/', $oid, $m)) {
			$oid = $m[1] . '.' . ($m[3] + $offset);

			// Column 1 of hrSWRunTable is the PID itself.
			if ($m[2] == '1' && str_contains($m[1], '.25.4.2.1.')) {
				$value = (string) ($value + $offset);
			}
		}

		$out .= "$oid|$tag|$value\n";
	}

	return $out;
}

/**
 * Writes the data files of a benchmark fleet: even devices are Linux, odd
 * ones Windows.
 *
 * @param string $linux   Path of the Linux walk.
 * @param string $windows Path of the Windows walk.
 * @param int    $count   The number of devices.
 * @param string $out     The output directory.
 *
 * @return void
 */
function hmib_bench_make(string $linux, string $windows, int $count, string $out): void {
	$walks = [];

	foreach ([$linux, $windows] as $i => $file) {
		$walks[$i] = is_readable($file) ? hmib_bench_parse_walk(file_get_contents($file)) : [];

		if (!$walks[$i]) {
			throw new RuntimeException("No SNMP records in walk file: $file");
		}
	}

	if (!is_dir($out) && !mkdir($out, 0755, true)) {
		throw new RuntimeException("Cannot create directory: $out");
	}

	for ($device = 1; $device <= $count; $device++) {
		if (file_put_contents(sprintf('%s/bench%04d.snmprec', $out, $device), hmib_bench_snmprec($walks[$device % 2], $device)) === false) {
			throw new RuntimeException("Cannot write to directory: $out");
		}
	}
}

if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
	$options = getopt('', ['linux:', 'windows:', 'count:', 'out:']);

	if (!isset($options['linux'], $options['windows'], $options['out']) || (int) ($options['count'] ?? 0) < 1) {
		print "usage: make_snmprec.php --linux=<walk.txt> --windows=<walk.txt> --count=N --out=<dir>\n";

		exit(1);
	}

	hmib_bench_make($options['linux'], $options['windows'], (int) $options['count'], $options['out']);

	print "NOTE: Wrote {$options['count']} devices to {$options['out']}\n";
}
