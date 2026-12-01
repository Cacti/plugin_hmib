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
});

function hmib_test_status_row($status, $rows = 0, $message = '') {
	return array('status' => $status, 'row_count' => $rows, 'message' => $message, 'last_attempt' => '2026-12-01 02:00:00', 'last_success' => null);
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
	expect($call['params'][5])->toBe('failed');
});
