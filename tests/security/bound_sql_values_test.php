<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Values reach the database as bound parameters of the *_prepared helpers.
 * The statements below are the only unprepared ones that still put a PHP
 * variable into the SQL text, and none of them carries a value: a table name
 * from a fixed list, a multi-row insert of numbers cast in place, or a query
 * built from a validated filter whose parts are escaped with db_qstr() or
 * checked against the sortable columns. A new entry here needs the same
 * justification. The statements themselves run against MariaDB in
 * tests/integration/bound_values_db_test.php.
 */

const HMIB_UNPREPARED_SQL_ALLOWED = array(
	'hmib.php'          => array('db_fetch_assoc($sql)'),
	'hmib_types.php'    => array('db_fetch_assoc($query_string)', "db_fetch_cell('SELECT COUNT(*) FROM plugin_hmib_hrSystemTypes' . \$sql_where)"),
	'poller_graphs.php' => array(),
	'poller_hmib.php'   => array('db_execute("DELETE hr FROM $table AS hr', 'db_execute($sql_prefix . $sql_insert . $sql_suffix)', 'db_execute($sql_prefix . $sql_insert . $sql_suffix)'),
	'setup.php'         => array(),
);

/**
 * The unprepared db_* calls of a source file whose SQL text holds a variable.
 *
 * @param string $file Plugin-relative source file.
 *
 * @return string[] Each call, with its white space collapsed.
 */
function hmib_test_unprepared_sql_with_variables($file) {
	$found = array();

	// The arguments of these calls hold no semicolon or brace, which keeps a
	// match from running on into the next statement.
	preg_match_all('/\bdb_(?:execute|fetch_cell|fetch_row|fetch_assoc)\(([^;{}]*?)\);/s', plugin_test_read_source($file), $calls, PREG_SET_ORDER);

	foreach ($calls as $call) {
		if (strpos($call[1], '$') !== false) {
			$found[] = preg_replace('/\s+/', ' ', $call[0]);
		}
	}

	return $found;
}

it('binds every value it sends to the database', function (string $file) {
	$found   = hmib_test_unprepared_sql_with_variables($file);
	$allowed = HMIB_UNPREPARED_SQL_ALLOWED[$file];

	foreach ($found as $index => $call) {
		foreach ($allowed as $key => $prefix) {
			if (strpos($call, $prefix) === 0) {
				unset($found[$index], $allowed[$key]);

				break;
			}
		}
	}

	expect(array_values($found))->toBe(array());
})->with(array_keys(HMIB_UNPREPARED_SQL_ALLOWED));
