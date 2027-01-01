<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The Avg and Max Memory columns of the Summary process table: hrSWRunPerfMem is
 * in KBytes and the columns are headed MB.
 */

beforeAll(function () {
	hmib_test_define_function('hmib.php', 'hmib_format_kbytes_as_mb');
});

it('shows KBytes as MB, dividing by 1024', function ($kbytes, string $expected) {
	$GLOBALS['__test_format_i18n'] = true;

	try {
		expect(hmib_format_kbytes_as_mb($kbytes))->toBe($expected);
	} finally {
		unset($GLOBALS['__test_format_i18n']);
	}
})->with(array(
	'one MB'          => array('1024', '1.00 MB'),
	'the lab process' => array('1116', '1.09 MB'),
	'a GB'            => array(1048576, '1,024.00 MB'),
	'nothing'         => array(null, '0.00 MB'),
));

it('keeps number_format_i18n() from adding a K, M or G before MB', function () {
	$source = plugin_test_read_source('hmib.php');

	expect(preg_match('/^function hmib_format_kbytes_as_mb\(.*?^}\n/ms', $source, $match))->toBe(1);

	// Core's number_format_i18n() scales and adds a prefix whenever decimals are
	// given and the base unit is above 0 (include/global_languages.php).
	expect($match[0])->toContain('number_format_i18n((float) $kbytes / 1024, 2, -1)');
	expect($source)->not->toContain('number_format_i18n($row[\'avgMemory\'] / 1000');
	expect($source)->not->toContain('number_format_i18n($row[\'maxMemory\'] / 1000');
});
