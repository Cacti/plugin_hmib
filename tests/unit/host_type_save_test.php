<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Saving and duplicating an OS type. The pair of patterns is the key of
 * plugin_hmib_hrSystemTypes and core's sql_save() updates the row that has the
 * key, so a new type with the patterns of another one renamed that one, an edit
 * to them failed in the database yet said 'Save Successful', and a second copy
 * of a type overwrote the first. The save now refuses a blank name and the
 * patterns of another type, and reports a refused write; each copy gets
 * patterns of its own.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/types.php';
	hmib_test_define_function('hmib_types.php', 'hmib_type_frequency_fields');
	hmib_test_define_function('hmib_types.php', 'hmib_host_type_save');
	hmib_test_define_function('hmib_types.php', 'hmib_duplicate_host_type');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__hmib_lookups']    = array();
	$GLOBALS['__affected_rows']   = 1;
	$_SESSION                     = array();
});

afterEach(function () {
	unset($GLOBALS['__affected_rows']);
});

/**
 * Answers the lookup of a type by its patterns with the given rows, by pattern
 * pair, and notes each lookup.
 *
 * @param array $taken "sysObjectID|sysDescrMatch" => the row of the other type.
 *
 * @return void
 */
function hmib_test_types_taken(array $taken): void {
	hmib_test_mock_db('db_fetch_row_prepared', function ($sql) {
		return strpos($sql, 'AND id != ?') !== false;
	}, function ($sql, $params) use ($taken) {
		$GLOBALS['__hmib_lookups'][] = $params;

		return $taken[$params[0] . '|' . $params[1]] ?? array();
	});
}

/** The INSERT statements into the OS types. */
function hmib_test_type_inserts(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'INSERT INTO plugin_hmib_hrSystemTypes') !== false;
	}));
}

/** The source type of the duplicate tests. */
function hmib_test_dup_source(string $name = 'Linux', string $descr = 'Linux', array $extra = array()): void {
	hmib_test_mock_db('db_fetch_row_prepared', 'SELECT *', array_merge(array('id' => '18', 'name' => $name, 'version' => 'Linux', 'sysDescrMatch' => $descr, 'sysObjectID' => '.1.3.6'), $extra));
}

function hmib_test_type_updates(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return strpos($call['sql'], 'UPDATE plugin_hmib_hrSystemTypes') !== false;
	}));
}

it('refuses an edit to the patterns of another type', function () {
	hmib_test_types_taken(array('.1.3.6|Linux' => array('id' => '18', 'name' => 'Linux', 'version' => 'Linux')));

	expect(hmib_host_type_save(30, 'Haiku', 'R1', 'Linux', '.1.3.6'))->toBe(0);
	expect(hmib_test_type_updates())->toBe(array());
	expect($GLOBALS['__hmib_lookups'])->toBe(array(array('.1.3.6', 'Linux', 30)));
	expect($_SESSION['sess_error_fields'])->toHaveKey('sysDescrMatch');
});

it('refuses to create a type with the patterns of another type', function () {
	hmib_test_types_taken(array('.1.3.6|Linux' => array('id' => '18', 'name' => 'Linux', 'version' => 'Linux')));

	expect(hmib_host_type_save(0, 'Haiku', 'R1', 'Linux', '.1.3.6'))->toBe(0);
	expect($GLOBALS['__hmib_lookups'])->toBe(array(array('.1.3.6', 'Linux', 0)));
});

it('saves an edit that keeps its own patterns', function () {
	hmib_test_types_taken(array());

	expect(hmib_host_type_save(18, 'Linux', '6', 'Linux', '.1.3.6'))->toBe(18);

	$updates = hmib_test_type_updates();

	expect($updates)->toHaveCount(1);
	expect($updates[0]['params'])->toBe(array('Linux', '6', 'Linux', '.1.3.6', 18));
});

it('refuses a blank name, also on an edit', function (int $id, string $name) {
	hmib_test_types_taken(array());

	expect(hmib_host_type_save($id, $name, '1', 'Haiku', '.1.3.6'))->toBe(0);
	expect(hmib_test_type_updates())->toBe(array());
	expect($GLOBALS['__hmib_lookups'])->toBe(array());
})->with(array(
	'new, empty'   => array(0, ''),
	'edit, empty'  => array(18, ''),
	'edit, spaces' => array(18, '   '),
));

it('reports an edit the database refused', function () {
	hmib_test_types_taken(array());
	hmib_test_mock_db('db_execute_prepared', 'UPDATE plugin_hmib_hrSystemTypes', false);

	expect(hmib_host_type_save(18, 'A name longer than the forty characters of the column', '1', 'Linux', '.1.3.6'))->toBe(0);
});

it('gives each copy of a type patterns of its own', function () {
	hmib_test_dup_source();
	hmib_test_types_taken(array(
		'--dup--.1.3.6|--dup--Linux'   => array('id' => '31', 'name' => 'Linux (1)', 'version' => 'Linux'),
		'--dup2--.1.3.6|--dup2--Linux' => array('id' => '32', 'name' => 'Linux (1)', 'version' => 'Linux'),
	));

	hmib_duplicate_host_type(18, 0, '<description> (1)');

	expect($GLOBALS['__hmib_lookups'])->toBe(array(
		array('--dup--.1.3.6', '--dup--Linux', 0),
		array('--dup2--.1.3.6', '--dup2--Linux', 0),
		array('--dup3--.1.3.6', '--dup3--Linux', 0),
	));

	$inserts = hmib_test_type_inserts();

	expect($inserts)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $inserts[0]['sql']))->toContain('(`name`, `version`, `sysDescrMatch`, `sysObjectID`) VALUES (?, ?, ?, ?)');
	expect($inserts[0]['sql'])->not->toContain('ON DUPLICATE KEY');
	expect($inserts[0]['params'])->toBe(array('Linux (1)', 'Linux', '--dup3--Linux', '--dup3--.1.3.6'));
});

it('makes the first copy of a type as before, with its frequencies', function () {
	hmib_test_dup_source('Linux', 'Linux', array('hrStorage_freq' => '7200', 'hrSWRun_freq' => null));
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 0, '<description> (1)');

	expect($GLOBALS['__hmib_lookups'])->toBe(array(array('--dup--.1.3.6', '--dup--Linux', 0)));

	$inserts = hmib_test_type_inserts();

	expect($inserts)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $inserts[0]['sql']))->toContain('(`name`, `version`, `sysDescrMatch`, `sysObjectID`, `hrStorage_freq`) VALUES (?, ?, ?, ?, ?)');
	expect($inserts[0]['params'])->toBe(array('Linux (1)', 'Linux', '--dup--Linux', '--dup--.1.3.6', '7200'));
});

it('makes no copy whose patterns would be longer than their 100 characters', function () {
	hmib_test_dup_source('Linux', str_repeat('x', 95));
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 0, '<description> (1)');

	expect(hmib_test_type_inserts())->toBe(array());
});

it('counts the characters of the patterns of a copy, not their bytes', function () {
	hmib_test_dup_source('Linux', str_repeat("\u{e9}", 93));
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 0, '<description> (1)');

	expect(hmib_test_type_inserts()[0]['params'][2])->toBe('--dup--' . str_repeat("\u{e9}", 93));
});

it('makes no copy whose name would be longer than the 40 characters of its column, or empty', function (string $name, string $title) {
	hmib_test_dup_source($name);
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 0, $title);

	expect(hmib_test_type_inserts())->toBe(array());
})->with(array(
	'too long'              => array('A rather long name of an OS type', '<description> (copy 1)'),
	'blank, of a blank name' => array('', ' <description> '),
));

it('makes a copy whose name is just 40 characters', function () {
	hmib_test_dup_source('A rather long name of an OS type');
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 0, '<description> (copy1)');

	expect(hmib_test_type_inserts()[0]['params'][0])->toBe('A rather long name of an OS type (copy1)');
});

it('numbers a copy whose title has no placeholder for the name', function () {
	hmib_test_dup_source();
	hmib_test_types_taken(array());

	hmib_duplicate_host_type(18, 2, 'Copy');

	expect(hmib_test_type_inserts()[0]['params'][0])->toBe('Copy(2)');
});

it('reports a copy the database refused', function () {
	hmib_test_dup_source();
	hmib_test_types_taken(array());
	hmib_test_mock_db('db_execute_prepared', 'INSERT INTO plugin_hmib_hrSystemTypes', false);

	hmib_duplicate_host_type(18, 0, '<description> (1)');

	expect(hmib_test_type_inserts())->toHaveCount(1);
	expect(plugin_test_read_source('hmib_types.php'))->toMatch('/if \(!hmib_host_type_insert\(\$save\)\) \{\s*raise_message\(2\);/');
});

it('escapes a typed name for the message only where core does not', function () {
	expect(hmib_message_value('<b>Linux</b> & co', true))->toBe('<b>Linux</b> & co');
	expect(hmib_message_value('<b>Linux</b> & co', false))->toBe('&lt;b&gt;Linux&lt;/b&gt; &amp; co');

	// the bootstrap has no raise_message_html(), as Cacti before 1.2.32
	expect(function_exists('raise_message_html'))->toBe(false);
	expect(hmib_message_value('<b>x</b>'))->toBe('&lt;b&gt;x&lt;/b&gt;');
});

it('puts every typed name into its messages through hmib_message_value()', function () {
	$source = plugin_test_read_source('hmib_types.php');

	preg_match_all("/raise_message\('hmib_type_duplicate', (.*?)\);\n/", $source, $calls);

	expect(cacti_sizeof($calls[1]))->toBe(3);

	foreach ($calls[1] as $call) {
		expect($call)->toMatch('/__\(.*, hmib_message_value\(/');
		expect($call)->not->toMatch("/, \\$(other|host_type)\\['(name|version)'\\]/");
	}
});
