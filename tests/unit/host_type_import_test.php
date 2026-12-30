<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The OS type CSV import. plugin_hmib_hrSystemTypes is keyed on the pair of
 * patterns, and its id is only an index, so the import itself has to keep two
 * types from sharing an id: a new row with the id of another type is refused,
 * one without an id gets a new one, and an existing type keeps its id, which
 * Devices and watch rules refer to. The header may start with a byte order mark
 * and need not have an id column, as the notes on the import page say. A value
 * comes back as it was exported: the leading quote the export adds to keep a
 * spreadsheet from reading it as a formula is taken off again.
 */

beforeAll(function () {
	hmib_test_define_function('hmib_types.php', 'hmib_csv_field');
	hmib_test_define_function('hmib_types.php', 'hmib_csv_value');
	hmib_test_define_function('hmib_types.php', 'hmib_host_type_import_processor');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_request']  = array();
});

afterEach(function () {
	$GLOBALS['__test_request'] = array();
});

/**
 * Runs the import of the given lines.
 *
 * @param string[] $lines The file, one line each, with their line ends.
 *
 * @return string[] The messages it reports.
 */
function hmib_test_import(array $lines): array {
	return hmib_host_type_import_processor($lines);
}

/** The statements that write to the OS types. */
function hmib_test_import_writes(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return preg_match('/^(INSERT|UPDATE)/', ltrim($call['sql'])) === 1;
	}));
}

/** An existing type with the patterns given, for the lookup by patterns. */
function hmib_test_import_existing(string $oid, string $descr, array $row): void {
	hmib_test_mock_db('db_fetch_row_prepared', function ($sql, $params) use ($oid, $descr) {
		return strpos($sql, 'WHERE sysObjectID = ?') !== false && $params === array($oid, $descr);
	}, $row);
}

/** An existing type with the id given, for the lookup by id. */
function hmib_test_import_id_taken(int $id, array $row): void {
	hmib_test_mock_db('db_fetch_row_prepared', function ($sql, $params) use ($id) {
		return strpos($sql, 'WHERE id = ?') !== false && $params === array($id);
	}, $row);
}

it('accepts a header without an id column and gives the new type a new id', function () {
	$result = hmib_test_import(array("name,version,sysDescrMatch,sysObjectID\n", "Haiku,R1,Haiku,.1.3.6\n"));

	expect($result[0])->toContain('HEADER LINE PROCESSED OK');

	$writes = hmib_test_import_writes();

	expect($writes)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $writes[0]['sql']))->toContain('(name, version, sysDescrMatch, sysObjectID) VALUES (?, ?, ?, ?)');
	expect($writes[0]['params'])->toBe(array('Haiku', 'R1', 'Haiku', '.1.3.6'));
});

it('reads a header that starts with a byte order mark', function () {
	$result = hmib_test_import(array("\xEF\xBB\xBFid,name,version,sysDescrMatch,sysObjectID\r\n", "7,Haiku,R1,Haiku,.1.3.6\r\n"));

	expect($result[0])->toContain('HEADER LINE PROCESSED OK');
	expect(hmib_test_import_writes()[0]['params'])->toBe(array(7, 'Haiku', 'R1', 'Haiku', '.1.3.6'));
});

it('names the required columns a header lacks and imports nothing', function () {
	$result = hmib_test_import(array("id,version\n", "1,5\n"));

	expect($result)->toHaveCount(1);
	expect($result[0])->toContain('HEADER LINE PROCESSING ERROR');
	expect(hmib_test_import_writes())->toBe(array());
});

it('refuses a new type whose id another type has', function (bool $update) {
	if ($update) {
		$GLOBALS['__test_request']['allow_update'] = 'on';
	}

	hmib_test_import_id_taken(18, array('name' => 'Linux', 'version' => 'Linux'));

	$result = hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", "18,Haiku,R1,Haiku,.1.3.6\n"));

	expect(hmib_test_import_writes())->toBe(array());
	expect($result[1])->toContain('INSERT REFUSED');
})->with(array('without updates' => array(false), 'with updates' => array(true)));

it('refuses the second of two new rows with one id', function () {
	$inserted = false;

	hmib_test_mock_db('db_execute_prepared', function ($sql) use (&$inserted) {
		if (strpos($sql, 'INSERT') !== false) {
			$inserted = true;
		}

		return false;
	}, true);

	hmib_test_mock_db('db_fetch_row_prepared', function ($sql) use (&$inserted) {
		return $inserted && strpos($sql, 'WHERE id = ?') !== false;
	}, array('name' => 'Haiku', 'version' => 'R1'));

	$result = hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", "30,Haiku,R1,Haiku,.1.3.6\n", "30,Other,1,Other,.1.3.7\n"));

	expect(cacti_sizeof(hmib_test_import_writes()))->toBe(1);
	expect($result[1])->toContain('INSERT SUCCEEDED');
	expect($result[2])->toContain('INSERT REFUSED');
});

it('keeps its own id when the id of a new row is free', function () {
	hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", "100001,Haiku,R1,Haiku,.1.3.6\n"));

	$writes = hmib_test_import_writes();

	expect(preg_replace('/\s+/', ' ', $writes[0]['sql']))->toContain('(id, name, version, sysDescrMatch, sysObjectID) VALUES (?, ?, ?, ?, ?)');
	expect($writes[0]['params'][0])->toBe(100001);
});

it('gives a new row with an empty or zero id a new one', function (string $id) {
	hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", $id . ",Haiku,R1,Haiku,.1.3.6\n"));

	expect(hmib_test_import_writes()[0]['params'])->toBe(array('Haiku', 'R1', 'Haiku', '.1.3.6'));
})->with(array('empty' => array(''), 'zero' => array('0'), 'spaces' => array(' ')));

it('skips an existing type unless updates are allowed', function () {
	hmib_test_import_existing('.1.3.6', 'Linux', array('id' => '18', 'name' => 'Linux', 'version' => 'Linux'));

	$result = hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", "18,Renamed,5,Linux,.1.3.6\n"));

	expect($result[1])->toContain('INSERT SKIPPED, EXISTING');
	expect(hmib_test_import_writes())->toBe(array());
});

it('updates the name and version of an existing type, and never its id', function () {
	$GLOBALS['__test_request']['allow_update'] = 'on';

	hmib_test_import_existing('.1.3.6', 'Linux', array('id' => '18', 'name' => 'Linux', 'version' => 'Linux'));

	hmib_test_import(array("id,name,version,sysDescrMatch,sysObjectID\n", "25,Renamed,5,Linux,.1.3.6\n"));

	$writes = hmib_test_import_writes();

	expect($writes)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $writes[0]['sql']))->toContain('UPDATE plugin_hmib_hrSystemTypes SET name = ?, version = ? WHERE sysObjectID = ? AND sysDescrMatch = ?');
	expect($writes[0]['sql'])->not->toContain('id =');
	expect($writes[0]['params'])->toBe(array('Renamed', '5', '.1.3.6', 'Linux'));
});

it('leaves the version of an existing type when the file has no version column', function () {
	$GLOBALS['__test_request']['allow_update'] = 'on';

	hmib_test_import_existing('.1.3.6', 'Linux', array('id' => '18', 'name' => 'Linux', 'version' => 'Linux'));

	hmib_test_import(array("name,sysDescrMatch,sysObjectID\n", "Renamed,Linux,.1.3.6\n"));

	expect(hmib_test_import_writes()[0]['params'])->toBe(array('Renamed', '.1.3.6', 'Linux'));
});

it('stores the name trimmed, as the edit form does, and refuses a blank one', function () {
	$result = hmib_test_import(array("name,version,sysDescrMatch,sysObjectID\n", "\"  Haiku \",R1,Haiku,.1.3.6\n", "\"   \",R1,Plan9,.1.3.7\n"));

	$writes = hmib_test_import_writes();

	expect($writes)->toHaveCount(1);
	expect($writes[0]['params'][0])->toBe('Haiku');
	expect($result[2])->toContain('INSERT FAILED');
});

it('binds every value and skips blank lines', function () {
	hmib_test_import(array("name,version,sysDescrMatch,sysObjectID\n", "\n", "\"x' OR '1'='1\",1,\"it's, here\",.1.3.9\n", "\r\n"));

	$writes = hmib_test_import_writes();

	expect($writes)->toHaveCount(1);
	expect($writes[0]['sql'])->not->toContain("x'");
	expect($writes[0]['params'])->toBe(array("x' OR '1'='1", '1', "it's, here", '.1.3.9'));
});

it('takes off the quote the export adds to a value that starts like a formula', function () {
	hmib_test_import(array("name,version,sysDescrMatch,sysObjectID\n", "\"'=Copy\",\"'-1\",\"'--dup--Linux\",\"'--dup--.1.3.6\"\n"));

	expect(hmib_test_import_writes()[0]['params'])->toBe(array('=Copy', '-1', '--dup--Linux', '--dup--.1.3.6'));
});

it('keeps a leading quote the export did not add', function () {
	expect(hmib_csv_value("'quoted"))->toBe("'quoted");
	expect(hmib_csv_value("'"))->toBe("'");
	expect(hmib_csv_value('plain'))->toBe('plain');
	expect(hmib_csv_value(''))->toBe('');
});

it('imports every value exactly as it was exported', function (string $value) {
	$field = str_getcsv(hmib_csv_field($value), ',', '"', '')[0];

	expect(hmib_csv_value($field))->toBe($value);
})->with(array(
	'formula'        => array('=SUM(A1)'),
	'plus'           => array('+5'),
	'minus'          => array('-5'),
	'copy pattern'   => array('--dup--Linux'),
	'at'             => array('@name'),
	'tab'            => array("\tx"),
	'quote'          => array("'abc"),
	'quote formula'  => array("'=x"),
	'two quotes'     => array("''"),
	'plain'          => array('Linux'),
	'empty'          => array(''),
	'embedded quote' => array('a "b" c'),
));

it('lists the id column in the notes on the import page', function () {
	$source = plugin_test_read_source('hmib_types.php');

	preg_match('/function hmib_host_type_import\(\): void \{.*?\n\}/s', $source, $body);

	expect($body)->not->toBe(array());
	expect($body[0])->toContain('<strong>id</strong>');
	expect($body[0])->toContain('<strong>name</strong>');
	expect($body[0])->toContain('<strong>sysDescrMatch</strong>');
	expect($body[0])->toContain('<strong>sysObjectID</strong>');
});

it('reports a row the database refused', function (bool $exists, string $message) {
	$GLOBALS['__test_request']['allow_update'] = 'on';

	if ($exists) {
		hmib_test_import_existing('.1.3.6', 'Haiku', array('id' => '30', 'name' => 'Haiku', 'version' => 'R0'));
	}

	hmib_test_mock_db('db_execute_prepared', 'plugin_hmib_hrSystemTypes', false);

	$result = hmib_test_import(array("name,version,sysDescrMatch,sysObjectID\n", "Haiku,R1,Haiku,.1.3.6\n"));

	expect($result[1])->toContain($message);
})->with(array('new' => array(false, 'INSERT FAILED'), 'existing' => array(true, 'UPDATE FAILED')));
