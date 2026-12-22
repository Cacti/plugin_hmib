<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The scale benchmark's data and device generators in tests/bench/.
 */

beforeAll(function () {
	require_once __DIR__ . '/../bench/make_snmprec.php';
	require_once __DIR__ . '/../bench/bench_devices.php';
});

/** A small snmpwalk -On output with two processes' worth of each table. */
function hmib_test_bench_walk(string $os): string {
	$walk = '.1.3.6.1.2.1.1.1.0 = STRING: "' . $os . " host\nsecond \\\"line\\\"\"\n"
		. ".1.3.6.1.2.1.1.2.0 = OID: .1.3.6.1.4.1.8072.3.2.10\n"
		. ".1.3.6.1.2.1.1.3.0 = Timeticks: (12345) 0:02:03.45\n"
		. ".1.3.6.1.2.1.25.1.2.0 = Hex-STRING: 07 EA 0C 16 0A 00 00 00 \n"
		. ".1.3.6.1.2.1.25.1.6.0 = Gauge32: 6\n";

	foreach (array(1, 2, 3) as $column) {
		foreach (range(10, 15) as $pid) {
			$value = $column == 1 ? "INTEGER: $pid" : ($column == 2 ? 'STRING: "proc' . $pid . '"' : '""');
			$walk .= ".1.3.6.1.2.1.25.4.2.1.$column.$pid = $value\n";
		}
	}

	foreach (range(10, 15) as $pid) {
		$walk .= ".1.3.6.1.2.1.25.5.1.1.2.$pid = INTEGER: 2048 KBytes\n";
	}

	foreach (range(1, 8) as $i) {
		$walk .= ".1.3.6.1.2.1.25.6.3.1.2.$i = STRING: \"package$i\"\n";
	}

	return $walk . ".1.3.6.1.2.1.25.6.3.1.5.1 = No more variables left in this MIB View (It is past the end of the MIB tree)\n";
}

/** The records of one table in a generated .snmprec file. */
function hmib_test_bench_table(string $dir, int $device, string $prefix): array {
	$lines = file(sprintf('%s/bench%04d.snmprec', $dir, $device), FILE_IGNORE_NEW_LINES);

	return array_values(preg_grep('/^' . preg_quote($prefix . '.', '/') . '/', $lines));
}

it('produces distinct process and software tables per device', function () {
	$dir = sys_get_temp_dir() . '/hmib_bench_' . getmypid();
	@mkdir($dir);
	file_put_contents("$dir/linux.txt", hmib_test_bench_walk('Linux'));
	file_put_contents("$dir/windows.txt", hmib_test_bench_walk('Windows'));

	hmib_bench_make("$dir/linux.txt", "$dir/windows.txt", 4, $dir);

	// Devices 2 and 4 come from the same walk, so only the variation differs.
	foreach (array('1.3.6.1.2.1.25.4.2', '1.3.6.1.2.1.25.5.1', '1.3.6.1.2.1.25.6.3') as $table) {
		expect(hmib_test_bench_table($dir, 2, $table))->not->toBe(hmib_test_bench_table($dir, 4, $table))
			->and(cacti_sizeof(hmib_test_bench_table($dir, 2, $table)))->toBeGreaterThan(0);
	}

	$names = function ($device, $table) use ($dir) {
		return array_map(function ($line) {
			return explode('|', $line)[2];
		}, hmib_test_bench_table($dir, $device, $table));
	};

	expect(preg_grep('/-0002$/', $names(2, '1.3.6.1.2.1.25.4.2.1.2')))->toHaveCount(3);
	expect(preg_grep('/-0002$/', $names(2, '1.3.6.1.2.1.25.6.3.1.2')))->toHaveCount(5);

	// The run index, its OID and the performance rows keep naming the same PID.
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.25.4.2.1.1')[0])->toBe('1.3.6.1.2.1.25.4.2.1.1.200010|2|200010');
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.25.5.1.1.2')[0])->toBe('1.3.6.1.2.1.25.5.1.1.2.200010|2|2048');

	expect(hmib_test_bench_table($dir, 1, '1.3.6.1.2.1.1.1')[0])->toBe('1.3.6.1.2.1.1.1.0|4x|' . bin2hex("Windows host\nsecond \"line\""));
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.1.2')[0])->toBe('1.3.6.1.2.1.1.2.0|6|1.3.6.1.4.1.8072.3.2.10');
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.1.3')[0])->toBe('1.3.6.1.2.1.1.3.0|67|12345');
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.25.1.2')[0])->toBe('1.3.6.1.2.1.25.1.2.0|4x|07ea0c160a000000');
	expect(hmib_test_bench_table($dir, 2, '1.3.6.1.2.1.25.6.3.1.5'))->toBe(array());

	// snmpsim needs the records in OID order.
	$oids   = array_map(function ($line) {
		return explode('|', $line)[0];
	}, file("$dir/bench0002.snmprec", FILE_IGNORE_NEW_LINES));
	$sorted = $oids;
	usort($sorted, 'version_compare');

	expect($oids)->toBe($sorted);

	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});

it('spreads benchmark devices round-robin over the simulator ports', function () {
	$ports = hmib_bench_ports('1161-1164');

	expect($ports)->toBe(array(1161, 1162, 1163, 1164));

	$args = hmib_bench_add_args(6, '192.0.2.1', $ports, 7, 3);

	expect($args)->toContain('--description=hmib-bench-0006', '--community=bench0006', '--port=1162', '--ip=192.0.2.1', '--site=7', '--template=3', '--proxy');
});
