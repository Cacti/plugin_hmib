<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the collection health helpers in includes/health.php:
 * how a Device's collector rows reduce to one summary, the explanation shown
 * for each state, and the reason an empty list filtered to one Device gives.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/health.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();

	$cache = &hmib_collector_status_cache();
	$cache = array();
});

function hmib_test_status_row($status, $rows = 0, $message = '') {
	return array('status' => $status, 'row_count' => $rows, 'message' => $message, 'last_attempt' => '2026-12-01 02:00:00', 'last_success' => null);
}

/** The reads of the collector status table so far. */
function hmib_test_status_reads() {
	return $GLOBALS['__status_reads'] ?? array();
}

/** Answer reads of the collector status table with $rows, and record each one. */
function hmib_test_mock_status_rows(array $rows) {
	$GLOBALS['__status_reads'] = array();

	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_collector_status', function ($sql, $params) use ($rows) {
		$GLOBALS['__status_reads'][] = array('sql' => $sql, 'params' => $params);

		return array_values(array_filter($rows, function ($row) use ($params) {
			return in_array((int) $row['host_id'], array_map('intval', $params), true);
		}));
	});
}

it('reports nothing collected yet as pending', function () {
	expect(hmib_collection_summary(array()))->toBe('pending');
});

it('reports a Device whose collectors all returned data as ok', function () {
	expect(hmib_collection_summary(array(
		'hrSystem' => hmib_test_status_row('ok', 12),
		'hrSWRun'  => hmib_test_status_row('ok', 40),
	)))->toBe('ok');
});

it('reports a Device with an empty or failed collector as partial', function () {
	expect(hmib_collection_summary(array(
		'hrSystem' => hmib_test_status_row('ok', 12),
		'hrSWRun'  => hmib_test_status_row('empty'),
	)))->toBe('partial');

	expect(hmib_collection_summary(array(
		'hrSystem'  => hmib_test_status_row('ok', 12),
		'hrStorage' => hmib_test_status_row('failed', 0, 'Timeout'),
	)))->toBe('partial');
});

it('reports a Device that does not answer the system group as failing, whatever the other collectors last did', function () {
	expect(hmib_collection_summary(array(
		'hrSystem' => hmib_test_status_row('failed', 0, 'Timeout'),
		'hrSWRun'  => hmib_test_status_row('ok', 40),
	)))->toBe('failing');
});

it('points an empty table at the SNMP view and the example config', function () {
	$text = hmib_collector_status_explanation('hrSWRun', hmib_test_status_row('empty'));

	expect($text)->toContain('SNMP view');
	expect($text)->toContain('examples/snmpd.conf.example');
});

it('includes the SNMP error of a failed walk and says the old rows are kept', function () {
	$text = hmib_collector_status_explanation('hrStorage', hmib_test_status_row('failed', 0, 'Timeout'));

	expect($text)->toContain('failed');
	expect($text)->toContain('last successful collection');
});

it('explains nothing for a collector that returned data', function () {
	expect(hmib_collector_status_explanation('hrSWRun', hmib_test_status_row('ok', 40)))->toBe('');
});

it('gives the reason of the collector that feeds an empty list', function () {
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_collector_status', array(
		array('collector' => 'hrSystem') + hmib_test_status_row('ok', 12),
		array('collector' => 'hrSWRun') + hmib_test_status_row('empty'),
	));

	expect(hmib_collection_empty_reason(49, array('hrSWRun')))->toContain('SNMP view');
});

it('gives no reason for an empty list on a Device whose collector is fine or for no Device', function () {
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'plugin_hmib_collector_status', array(
		array('collector' => 'hrSystem') + hmib_test_status_row('ok', 12),
		array('collector' => 'hrStorage') + hmib_test_status_row('ok', 3),
	));

	expect(hmib_collection_empty_reason(50, array('hrStorage')))->toBe('');
	expect(hmib_collection_empty_reason(-1, array('hrStorage')))->toBe('');
});

it('keeps the last success time unless the run succeeded, and trims the message to fit', function () {
	hmib_record_collector_status(7, 'hrSWRun', 'failed', 0, str_repeat('x', 300));

	$call = end($GLOBALS['__test_db_calls']);

	expect($call['sql'])->toContain('last_success = IF(VALUES(status) = \'ok\', NOW(), last_success)');
	expect($call['params'][0])->toBe(7);
	expect($call['params'][1])->toBe('hrSWRun');
	expect($call['params'][2])->toBe('failed');
	expect(strlen($call['params'][4]))->toBe(255);
	// No start time given: the statement stamps the attempt with the current time.
	expect($call['params'][5])->toBeNull();
	expect($call['params'][6])->toBe('failed');
});

it('reports a Device whose system walk returned rows but failed part way as partial, not failing', function () {
	$statuses = array(
		'hrSystem' => hmib_test_status_row('failed', 9, 'Timeout'),
		'hrSWRun'  => hmib_test_status_row('ok', 40),
	);

	expect(hmib_system_unavailable($statuses['hrSystem']))->toBeFalse();
	expect(hmib_collection_summary($statuses))->toBe('partial');

	$text = hmib_collector_status_explanation('hrSystem', $statuses['hrSystem']);

	expect($text)->toContain('Part of the system information walk failed');
	expect($text)->toContain('other collectors still ran');
});

it('takes only a system walk with no rows as the Host Resources MIB being unavailable', function () {
	expect(hmib_system_unavailable(null))->toBeFalse();
	expect(hmib_system_unavailable(hmib_test_status_row('ok', 9)))->toBeFalse();
	expect(hmib_system_unavailable(hmib_test_status_row('empty')))->toBeTrue();
	expect(hmib_system_unavailable(hmib_test_status_row('failed', 0, 'Timeout')))->toBeTrue();
	expect(hmib_system_unavailable(array('status' => 'failed')))->toBeTrue();
	expect(hmib_collector_status_explanation('hrSystem', hmib_test_status_row('failed', 0, 'Timeout')))->toContain('other collectors are skipped');
});

it('reads the status rows of only the Devices on the page and keeps them for the tooltips', function () {
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_status_rows(array(
		array('host_id' => '61', 'collector' => 'hrSystem') + hmib_test_status_row('ok', 12),
		array('host_id' => '61', 'collector' => 'hrStorage') + hmib_test_status_row('failed', 0, 'Timeout'),
		array('host_id' => '62', 'collector' => 'hrSystem') + hmib_test_status_row('ok', 12),
		array('host_id' => '64', 'collector' => 'hrSystem') + hmib_test_status_row('ok', 12),
	));

	// 63 is on the page but has never been collected; 64 is a Device on another page.
	expect(hmib_get_collection_summaries(array('61', '62', 62, '63', 0)))->toBe(array(61 => 'partial', 62 => 'ok'));

	$reads = hmib_test_status_reads();

	expect($reads)->toHaveCount(1);
	expect($reads[0]['sql'])->toContain('WHERE host_id IN (?, ?, ?)');
	expect($reads[0]['params'])->toBe(array(61, 62, 63));

	$status = hmib_get_collector_status(61);

	expect(array_keys($status))->toBe(array('hrSystem', 'hrStorage'));
	expect($status['hrStorage']['message'])->toBe('Timeout');
	expect(hmib_get_collector_status(63))->toBe(array());
	expect(hmib_test_status_reads())->toHaveCount(1);

	// A Device the page did not show was not read, but still is on its own when asked for.
	expect(array_keys(hmib_get_collector_status(64)))->toBe(array('hrSystem'));
	expect(array_column(hmib_test_status_reads(), 'params'))->toBe(array(array(61, 62, 63), array(64)));
});

it('reads nothing for an empty page', function () {
	hmib_test_mock_db('db_table_exists', 'plugin_hmib_collector_status', true);
	hmib_test_mock_status_rows(array());

	expect(hmib_get_collection_summaries(array()))->toBe(array());
	expect(hmib_get_collection_summaries(array('0', '')))->toBe(array());
	expect(hmib_test_status_reads())->toBe(array());
});

it('names a Poll Now run after its Device and a token of 16 hexadecimal digits', function () {
	expect(hmib_poll_token_valid('0123456789abcdef'))->toBeTrue();
	expect(hmib_poll_token_valid('0123456789ABCDEF'))->toBeTrue();
	expect(hmib_poll_token_valid('0123456789abcde'))->toBeFalse();
	expect(hmib_poll_token_valid('0123456789abcdeg'))->toBeFalse();
	expect(hmib_poll_token_valid(''))->toBeFalse();
	expect(hmib_poll_run_name(49, '0123456789abcdef'))->toBe('hmib_poll_run_49_0123456789abcdef');
});

it('moves a Poll Now run to a new state, and leaves a scheduled run without a token alone', function () {
	hmib_poll_run_mark(49, '', 'running');
	hmib_poll_run_mark(49, 'not-a-token', 'running');

	expect($GLOBALS['__test_db_calls'])->toBe(array());

	hmib_poll_run_mark(49, '0123456789abcdef', 'done');

	$call = end($GLOBALS['__test_db_calls']);

	expect($call['sql'])->toBe('UPDATE settings SET value = ? WHERE name = ?');
	expect($call['params'][0])->toStartWith('done:');
	expect($call['params'][1])->toBe('hmib_poll_run_49_0123456789abcdef');
});

it('reads the state and time of a Poll Now run, or nothing for an unknown one', function () {
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM settings', 'running:1796092800');

	expect(hmib_poll_run_state(49, '0123456789abcdef'))->toBe(array('state' => 'running', 'time' => 1796092800));

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM settings', false);

	expect(hmib_poll_run_state(49, '0123456789abcdef'))->toBeNull();

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM settings', 'garbage');

	expect(hmib_poll_run_state(49, '0123456789abcdef'))->toBeNull();
});

it('removes only the Poll Now rows older than a day', function () {
	hmib_poll_runs_prune();

	$call = end($GLOBALS['__test_db_calls']);

	expect($call['sql'])->toContain("name LIKE 'hmib\\_poll\\_run\\_%'");
	expect($call['params'][0])->toBeGreaterThanOrEqual(time() - HMIB_POLL_RUN_RETENTION - 1);
	expect($call['params'][0])->toBeLessThanOrEqual(time() - HMIB_POLL_RUN_RETENTION);
});

it('labels each summary for its pill', function (string $summary, string $label, string $class) {
	expect(hmib_collection_summary_display($summary))->toBe(array('label' => $label, 'class' => $class));
})->with(array(
	'ok'      => array('ok', 'OK', 'ccPill--up'),
	'partial' => array('partial', 'Incomplete', 'ccPill--warn'),
	'failing' => array('failing', 'Failing', 'ccPill--down'),
	'pending' => array('pending', 'Pending', 'ccPill--none'),
));

it('explains a collector that has not run yet and points at Poll Now', function () {
	expect(hmib_collector_status_explanation('hrStorage', null))->toContain('use Poll Now');
});
