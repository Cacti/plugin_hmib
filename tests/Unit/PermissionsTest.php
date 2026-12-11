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
	$GLOBALS['__test_allow_all_sql']       = array();
	$_SESSION['sess_user_id']              = 3;

	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_fetch_cell_prepared', 'AS allow_all', function ($sql, $params) {
		$GLOBALS['__test_allow_all_sql'][] = array($sql, $params);

		return $GLOBALS['__test_simple_device_perms'] ? '1' : '0';
	});
	hmib_test_allow_devices(array(4, '12'));

	hmib_allowed_hosts(true);

	$GLOBALS['__test_policy_where_calls'] = array();
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config'] = array();
	unset($_SESSION['sess_user_id'], $GLOBALS['__test_simple_device_perms'], $GLOBALS['__test_allowed_devices'], $GLOBALS['__test_allow_all_sql']);

	hmib_set_permission_user(null);
	hmib_allowed_hosts(true);
});

it('checks the Device policies of the user and of its enabled groups for Device exceptions', function () {
	hmib_allowed_hosts(true);

	[$sql, $params] = $GLOBALS['__test_allow_all_sql'][0];

	expect($params)->toBe(array(3, 3));
	expect(substr_count($sql, 'type = 3'))->toBe(2);
	expect($sql)->not->toContain('type = 2');
	expect($sql)->toContain("uag.enabled = 'on'");
	expect(substr_count($sql, 'policy_hosts = 1'))->toBe(2);
});

it('lists the allowed Devices as integers, filtered by Cacti\'s policies for the user', function () {
	$GLOBALS['__test_config']['graph_auth_method'] = '1';

	expect(hmib_allowed_hosts(true))->toBe(array(4, 12));
	expect($GLOBALS['__test_policy_where_calls'])->toBe(array(array('1', array(array('id' => 3, 'type' => 'user', 'policy_hosts' => 2)), 'WHERE h.id > 0')));
});

it('works the list out once per request', function () {
	hmib_allowed_hosts(true);
	$GLOBALS['__test_allowed_devices'] = array(99);

	expect(hmib_allowed_hosts())->toBe(array(4, 12));
	expect($GLOBALS['__test_policy_where_calls'])->toHaveCount(1);
	expect(hmib_allowed_hosts(true))->toBe(array(99));
});

it('leaves every Device visible without authentication or with simple permissions', function (array $config, bool $simple) {
	$GLOBALS['__test_config']              = $config;
	$GLOBALS['__test_simple_device_perms'] = $simple;

	expect(hmib_allowed_hosts(true))->toBeNull();
	expect(hmib_host_filter_sql('hrs.host_id'))->toBe('');
	expect(hmib_host_allowed(77))->toBeTrue();
	expect($GLOBALS['__test_policy_where_calls'])->toBe(array());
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

it('answers for the user set for a panel and keeps each user\'s list apart', function () {
	hmib_set_permission_user(8);

	expect(hmib_permission_user())->toBe(8);
	expect(hmib_allowed_hosts())->toBe(array(4, 12));
	expect(end($GLOBALS['__test_allow_all_sql'])[1])->toBe(array(8, 8));

	$GLOBALS['__test_simple_device_perms'] = true;
	hmib_set_permission_user(9);

	expect(hmib_allowed_hosts())->toBeNull();

	hmib_set_permission_user(8);

	expect(hmib_allowed_hosts())->toBe(array(4, 12));

	hmib_set_permission_user(null);

	expect(hmib_permission_user())->toBe(3);
});

it('checks the Host MIB Viewer realm of a user and of the user\'s enabled groups', function () {
	$checks = array();

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM plugin_realms', function ($sql, $params) {
		return $params === array('hmib', 'hmib.php') ? '4' : '';
	});
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM user_auth AS ua', function ($sql, $params) use (&$checks) {
		$checks[] = array($sql, $params);

		return $params[0] === 5 ? '1' : '0';
	});

	expect(hmib_user_realm_allowed(5))->toBeTrue();
	expect(hmib_user_realm_allowed(6))->toBeFalse();
	expect(hmib_user_realm_allowed(0))->toBeFalse();
	expect(hmib_user_realm_allowed(5, 'hmib_types.php'))->toBeFalse();
	expect($checks)->toHaveCount(2);
	expect($checks[0][1])->toBe(array(5, 104, 104));
	expect($checks[0][0])->toContain('FROM user_auth_group_realm AS uagr');
	expect($checks[0][0])->toContain("uag.enabled = 'on'");

	$GLOBALS['__test_config']['auth_method'] = '0';

	expect(hmib_user_realm_allowed(0))->toBeTrue();
});