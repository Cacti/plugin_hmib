<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * What the lists read from a search (includes/search.php), and the visual
 * builder's script. tests/integration/search_db_test.php runs the SQL.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/search.php';
});

/** A condition as the builder writes it. */
function hmib_search_row(string $field, string $operator, string $value, string $join = 'AND', bool $negative = false): array {
	return array('join' => $join, 'negative' => $negative, 'field' => $field, 'operator' => $operator, 'value' => $value);
}

it('names the Device only when every row is of it', function (array $rows, int $device) {
	expect(hmib_search_device($rows))->toBe($device);
})->with(array(
	'none'          => array(array(), 0),
	'one'           => array(array(hmib_search_row('device_id', '=', '49')), 49),
	'and more'      => array(array(hmib_search_row('device', 'contains', 'x'), hmib_search_row('device_id', '=', '49')), 49),
	'or another'    => array(array(hmib_search_row('device_id', '=', '49'), hmib_search_row('device_id', '=', '50', 'OR')), 0),
	'not'           => array(array(hmib_search_row('device_id', '=', '49', 'AND', true)), 0),
	'other compare' => array(array(hmib_search_row('device_id', '>', '49')), 0),
	'in a group'    => array(array(array('join' => 'AND', 'negative' => false, 'rows' => array(hmib_search_row('device_id', '=', '49')))), 0),
));

it('finds a field also inside a group', function () {
	$rows = array(hmib_search_row('device', 'contains', 'x'), array('join' => 'OR', 'negative' => false, 'rows' => array(hmib_search_row('status', '=', '3'))));

	expect(hmib_search_uses($rows, array('type', 'status')))->toBeTrue();
	expect(hmib_search_uses($rows, array('process')))->toBeFalse();
});

it('highlights the first text that is looked for', function () {
	expect(hmib_search_highlight(array(hmib_search_row('device', 'contains', 'no', 'AND', true), hmib_search_row('device', 'contains', 'web'))))->toBe('web');
	expect(hmib_search_highlight(array(hmib_search_row('device', '=', 'web'))))->toBe('');
	expect(hmib_search_highlight(array(hmib_search_row('device', '=', 'web'), array('join' => 'AND', 'negative' => false, 'rows' => array(hmib_search_row('device', 'contains', 'db'))))))->toBe('db');
});

it('starts the event lists with the last week', function () {
	expect(hmib_search_default('events'))->toBe('{"version":1,"conditions":[{"join":"AND","negative":false,"field":"time","operator":"last","value":"604800"}]}');
	expect(hmib_search_default('alarms'))->toBe('');
});

it('builds, reads and refuses searches in the browser script', function () {
	$node = trim((string) shell_exec('command -v node 2>/dev/null'));

	if ($node === '') {
		$this->markTestSkipped('Node.js is not installed');
	}

	exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/filter_builder.cjs') . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/include/js') . ' 2>&1', $output, $status);

	if ($status === 77) {
		$this->markTestSkipped(implode("\n", $output));
	}

	expect($status)->toBe(0, implode("\n", $output));
});
