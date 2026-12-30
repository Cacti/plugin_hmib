<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The compiler of the query builder's filter documents: what it binds, and
 * what it refuses. tests/integration/search_db_test.php runs the SQL.
 */

use Cacti\Hmib\QueryBuilder;

beforeAll(function () {
	require_once __DIR__ . '/../../includes/QueryBuilder.php';
});

/** Compile conditions against a few fields of every type. */
function hmib_qb_compile(array $conditions): array {
	$compare = array('=', '!=', '>', '>=', '<', '<=');

	return QueryBuilder::compile((string) json_encode(array('version' => 1, 'conditions' => $conditions)), array(
		'name'    => array('type' => 'string', 'columns' => array('t.name'), 'operators' => array('contains', 'begins', 'ends', '=', '!=', 'sounds')),
		'any'     => array('type' => 'string', 'columns' => array('t.name', 't.path'), 'operators' => array('contains')),
		'id'      => array('type' => 'integer', 'columns' => array('t.id'), 'operators' => $compare),
		'cpu'     => array('type' => 'number', 'columns' => array('t.cpu'), 'operators' => $compare),
		'status'  => array('type' => 'choice', 'columns' => array('t.status'), 'operators' => array('=', '!=')),
		'time'    => array('type' => 'date', 'columns' => array('t.time'), 'operators' => array_merge(array('last', 'during'), $compare)),
		'process' => array('type' => 'string', 'columns' => array('p.name'), 'operators' => array('contains', '=', '!='), 'exists' => 'EXISTS (SELECT 1 FROM p WHERE p.id = t.id AND (%s))'),
	));
}

function hmib_qb_row($field, $operator, $value, $extra = array()): array {
	return $extra + array('field' => $field, 'operator' => $operator, 'value' => $value);
}

it('binds every value', function (string $field, string $operator, $value, string $sql, array $params) {
	expect(hmib_qb_compile(array(hmib_qb_row($field, $operator, $value))))->toBe(array('sql' => $sql, 'params' => $params));
})->with(array(
	'wildcards are literal' => array('name', 'contains', '50%_!', "(t.name LIKE ? ESCAPE '!')", array('%50!%!_!!%')),
	'begins'                => array('name', 'begins', "o'neil", "(t.name LIKE ? ESCAPE '!')", array("o'neil%")),
	'ends'                  => array('name', 'ends', 'd', "(t.name LIKE ? ESCAPE '!')", array('%d')),
	'zero'                  => array('name', '=', '0', '(t.name = ?)', array('0')),
	'decimal'               => array('cpu', '>', '12.5', '(t.cpu > ?)', array('12.5')),
	'JSON number'           => array('cpu', '<=', 7, '(t.cpu <= ?)', array('7')),
	'integer'               => array('id', '!=', '9', '(t.id != ?)', array('9')),
	'negative choice'       => array('status', '=', '-2', '(t.status = ?)', array('-2')),
	'word choice'           => array('status', '=', 'restart', '(t.status = ?)', array('restart')),
	'several columns'       => array('any', 'contains', 'x', "(t.name LIKE ? ESCAPE '!' OR t.path LIKE ? ESCAPE '!')", array('%x%', '%x%')),
	'date'                  => array('time', '>=', '2028-02-29', '(t.time >= ?)', array('2028-02-29')),
	'date and time'         => array('time', '<', '2026-02-28 23:59:59', '(t.time < ?)', array('2026-02-28 23:59:59')),
	'related row'           => array('process', '=', 'java', '(EXISTS (SELECT 1 FROM p WHERE p.id = t.id AND (p.name = ?)))', array('java')),
	'no related row'        => array('process', '!=', 'java', '(NOT EXISTS (SELECT 1 FROM p WHERE p.id = t.id AND (p.name = ?)))', array('java')),
	'last seconds'          => array('time', 'last', '604800', '(t.time BETWEEN NOW() - INTERVAL 604800 SECOND AND NOW())', array()),
	'last months'           => array('time', 'last', '3months', '(t.time BETWEEN NOW() - INTERVAL 3 MONTH AND NOW())', array()),
	'last years'            => array('time', 'last', '2years', '(t.time BETWEEN NOW() - INTERVAL 2 YEAR AND NOW())', array()),
	'this day'              => array('time', 'during', 'this_day', '(t.time >= CURDATE() AND t.time < CURDATE() + INTERVAL 1 DAY)', array()),
	'previous year'         => array('time', 'during', 'previous_year', '(t.time >= MAKEDATE(YEAR(CURDATE()), 1) - INTERVAL 1 YEAR AND t.time < MAKEDATE(YEAR(CURDATE()), 1))', array()),
	'day shift'             => array('time', 'during', 'day_shift', '(t.time >= CURDATE() + INTERVAL 420 MINUTE AND t.time < CURDATE() + INTERVAL 1080 MINUTE)', array()),
));

it('joins, negates and groups conditions', function () {
	$compiled = hmib_qb_compile(array(
		hmib_qb_row('name', '=', 'a'),
		array('join' => 'OR', 'negative' => true, 'rows' => array(
			hmib_qb_row('id', '>', '1'),
			hmib_qb_row('cpu', '<', '2', array('join' => 'AND', 'negative' => true)),
		)),
	));

	expect($compiled)->toBe(array('sql' => '(t.name = ?) OR (NOT ((t.id > ?) AND (NOT (t.cpu < ?))))', 'params' => array('a', '1', '2')));
});

it('refuses a condition that does not fit its field', function ($field, $operator, $value) {
	hmib_qb_compile(array(hmib_qb_row($field, $operator, $value)));
})->throws(InvalidArgumentException::class)->with(array(
	'exponent'          => array('cpu', '>', '1e3'),
	'negative number'   => array('cpu', '>', '-1'),
	'text as number'    => array('cpu', '>', 'abc'),
	'trailing newline'  => array('id', '=', "1\n"),
	'decimal integer'   => array('id', '=', '1.5'),
	'SQL in a choice'   => array('status', '=', '1 OR 1'),
	'no such date'      => array('time', '=', '2026-02-30'),
	'no such hour'      => array('time', '=', '2026-02-28 24:00'),
	'unknown preset'    => array('time', 'last', '5'),
	'preset of the other operator' => array('time', 'during', '3600'),
	'unknown field'     => array('t.name', '=', 'x'),
	'unknown operator'  => array('name', 'like', 'x'),
	'operator without SQL' => array('name', 'sounds', 'x'),
	'empty value'       => array('name', '=', ''),
	'long value'        => array('name', '=', str_repeat('x', 2049)),
	'array value'       => array('name', '=', array('x')),
	'array field'       => array(array('name'), '=', 'x'),
));

it('refuses a malformed document', function (string $json) {
	QueryBuilder::compile($json, array('name' => array('type' => 'string', 'columns' => array('t.name'), 'operators' => array('='))));
})->throws(InvalidArgumentException::class)->with(function () {
	$row  = '{"field":"name","operator":"=","value":"x"}';
	$and  = '{"join":"AND","field":"name","operator":"=","value":"x"}';
	$wrap = fn (string $conditions): string => '{"version":1,"conditions":' . $conditions . '}';

	return array(
		'empty'             => array(''),
		'not JSON'          => array('{'),
		'other version'     => array('{"version":2,"conditions":[' . $row . ']}'),
		'no conditions'     => array('{"version":1}'),
		'empty conditions'  => array($wrap('[]')),
		'scalar conditions' => array($wrap('"x"')),
		'scalar condition'  => array($wrap('["x"]')),
		'extra key'         => array('{"version":1,"sql":"1","conditions":[' . $row . ']}'),
		'extra row key'     => array($wrap('[{"sql":"1","field":"name","operator":"=","value":"x"}]')),
		'missing join'      => array($wrap("[$row,$row]")),
		'other join'        => array($wrap("[$row," . str_replace('AND', 'XOR', $and) . ']')),
		'array join'        => array($wrap("[$row," . str_replace('"AND"', '["AND"]', $and) . ']')),
		'text negative'     => array($wrap('[{"negative":"no","field":"name","operator":"=","value":"x"}]')),
		'too long'          => array($wrap('[' . $row . ']') . str_repeat(' ', 8192)),
		'too many'          => array($wrap('[' . $row . str_repeat(',{"join":"OR","rows":[' . $row . ']}', 64) . ']')),
		'too deep'          => array($wrap(str_repeat('[{"rows":', 17) . "[$row]" . str_repeat('}]', 17))),
	);
});
