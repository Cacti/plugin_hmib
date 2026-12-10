<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the per-device permission helpers in
 * includes/permissions.php: which Devices the current user may see, the SQL
 * condition hmib.php appends to its queries, and the single-Device check.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/permissions.php';
});

beforeEach(function () {
	$GLOBALS['__test_config']              = array('auth_method' => '1');
	$GLOBALS['__test_simple_device_perms'] = false;
	$GLOBALS['__test_allowed_devices']     = array(4, '12');
	$_SESSION['sess_user_id']              = 3;

	hmib_allowed_hosts(true);

	$GLOBALS['__test_allowed_devices_calls'] = array();
});

afterEach(function () {
	$GLOBALS['__test_config'] = array();
	unset($_SESSION['sess_user_id'], $GLOBALS['__test_simple_device_perms'], $GLOBALS['__test_allowed_devices']);

	hmib_allowed_hosts(true);
});

it('lists the allowed Devices as integers, asking core without a count query', function () {
	expect(hmib_allowed_hosts(true))->toBe(array(4, 12));
	expect($GLOBALS['__test_allowed_devices_calls'])->toBe(array(array('', '', '', -1)));
});

it('works the list out once per request', function () {
	hmib_allowed_hosts(true);
	$GLOBALS['__test_allowed_devices'] = array(99);

	expect(hmib_allowed_hosts())->toBe(array(4, 12));
	expect($GLOBALS['__test_allowed_devices_calls'])->toHaveCount(1);
	expect(hmib_allowed_hosts(true))->toBe(array(99));
});

it('leaves every Device visible without authentication or with simple permissions', function (array $config, bool $simple) {
	$GLOBALS['__test_config']              = $config;
	$GLOBALS['__test_simple_device_perms'] = $simple;

	expect(hmib_allowed_hosts(true))->toBeNull();
	expect(hmib_host_filter_sql('hrs.host_id'))->toBe('');
	expect(hmib_host_allowed(77))->toBeTrue();
	expect($GLOBALS['__test_allowed_devices_calls'])->toBe(array());
})->with(array(
	'no authentication'  => array(array('auth_method' => '0'), false),
	'simple permissions' => array(array('auth_method' => '1'), true),
));

it('allows nothing when no user is logged in', function () {
	unset($_SESSION['sess_user_id']);

	expect(hmib_allowed_hosts(true))->toBe(array());
	expect(hmib_host_allowed(4))->toBeFalse();
});

it('restricts a host id column to the allowed Devices', function () {
	expect(hmib_host_filter_sql('hrs.host_id'))->toBe(' AND hrs.host_id IN (4,12)');
	expect(hmib_host_filter_sql('h.id', ' WHERE '))->toBe(' WHERE h.id IN (4,12)');
});

it('matches nothing when no Device is allowed', function () {
	$GLOBALS['__test_allowed_devices'] = array();

	hmib_allowed_hosts(true);

	expect(hmib_host_filter_sql('hrs.host_id'))->toBe(' AND 1 = 0');
	expect(hmib_host_filter_sql('hrs.host_id', ' WHERE '))->toBe(' WHERE 1 = 0');
});

it('allows a single Device only when it is in the list', function () {
	expect(hmib_host_allowed(12))->toBeTrue();
	expect(hmib_host_allowed(5))->toBeFalse();
});
