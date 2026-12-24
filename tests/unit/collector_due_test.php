<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the per OS type collection frequency and the per Device due
 * check in includes/health.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/health.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config'] = array('hmib_hrStorage_freq' => '3600');
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
});

it('uses the OS type override when set', function () {
	expect(hmib_collector_frequency('hrStorage', array('hrStorage_freq' => '86400')))->toBe(86400);
	expect(hmib_collector_frequency('hrStorage', array('hrStorage_freq' => '-1')))->toBe(-1);
});

it('falls back to the global frequency', function () {
	expect(hmib_collector_frequency('hrStorage', null))->toBe(3600);
	expect(hmib_collector_frequency('hrStorage', array('hrStorage_freq' => null)))->toBe(3600);
});

it('is due from the last attempt, so failing tables keep their pace', function () {
	$now  = 1000000;
	$last = fn (int $age) => date('c', $now - $age);

	expect(hmib_collector_due($last(269), 300, $now, false))->toBeFalse();
	expect(hmib_collector_due($last(270), 300, $now, false))->toBeTrue();
});

it('is always due on force and when never attempted', function () {
	expect(hmib_collector_due(null, 300, 1000000, false))->toBeTrue();
	expect(hmib_collector_due(date('c', 1000000), 300, 1000000, true))->toBeTrue();
	expect(hmib_collector_due(null, -1, 1000000, true))->toBeTrue();
});

it('never collects a disabled table unless forced', function () {
	expect(hmib_collector_due(null, -1, 1000000, false))->toBeFalse();
	expect(hmib_collector_due(null, 0, 1000000, false))->toBeFalse();
});

it('reads the last attempt of each collector of a Device', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'UNIX_TIMESTAMP(last_attempt)', array(array('collector' => 'hrStorage', 'attempted' => '1000000')));

	expect(hmib_collector_last_attempts(5))->toBe(array('hrStorage' => date('c', 1000000)));
});
