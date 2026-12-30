<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A rescan deletes the 'New Type' placeholder types it added before and adds
 * them again for the Devices that still match nothing. The poller only sets the
 * type of a Device that matches one, so the Devices of a deleted type kept its
 * id forever. The rescan now sets every Device whose type no longer exists back
 * to 0 after the delete, before it reads the unclassified Devices and matches
 * them. The statement runs against MariaDB in
 * tests/integration/os_types_rescan_db_test.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/types.php';
	hmib_test_define_function('hmib_types.php', 'rescan_types');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__affected_rows'] = 0;
	$GLOBALS['__hmib_rescan_read_at'] = null;
	$_SESSION = array();

	// notes how many statements had run when the unclassified Devices were read
	hmib_test_mock_db('db_fetch_assoc', 'SELECT DISTINCT sysObjectID', function () {
		$GLOBALS['__hmib_rescan_read_at'] = cacti_sizeof($GLOBALS['__test_db_calls']);

		return array(array('sysObjectID' => '.1.3.6', 'sysDescr' => 'Linux', 'host_type' => 0));
	});
});

function hmib_test_rescan_position(string $needle): int {
	foreach ($GLOBALS['__test_db_calls'] as $position => $call) {
		if (strpos($call['sql'], $needle) !== false) {
			return $position;
		}
	}

	return -1;
}

it('sets the Devices of an OS type that no longer exists back to no type', function () {
	rescan_types();

	$position = hmib_test_rescan_position('hrst.id IS NULL');

	expect($position)->toBeGreaterThan(-1);

	$sql = preg_replace('/\s+/', ' ', $GLOBALS['__test_db_calls'][$position]['sql']);

	expect($sql)->toContain('UPDATE plugin_hmib_hrSystem AS hrs LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrst.id = hrs.host_type');
	expect($sql)->toContain('SET hrs.host_type = 0');
	expect($sql)->toContain('WHERE hrs.host_type != 0 AND hrst.id IS NULL');
});

it('repairs after it deleted the placeholder types and before it matches the unclassified Devices', function () {
	rescan_types();

	$delete = hmib_test_rescan_position('DELETE FROM plugin_hmib_hrSystemTypes');
	$repair = hmib_test_rescan_position('hrst.id IS NULL');
	$assign = hmib_test_rescan_position('SET host_type = ?');

	expect($delete)->toBeGreaterThan(-1);
	expect($repair)->toBeGreaterThan($delete);
	expect($GLOBALS['__hmib_rescan_read_at'])->toBe($repair + 1);

	// the stored types are matched only once there is a stored type to match
	expect($assign)->toBe(-1);
});

it('matches the repaired Devices against the stored types', function () {
	hmib_test_mock_db('db_fetch_assoc', 'SELECT id, sysDescrMatch', array(
		array('id' => '4', 'sysDescrMatch' => 'Linux', 'sysObjectID' => '.1.3.6'),
	));

	rescan_types();

	expect(hmib_test_rescan_position('SET host_type = ?'))->toBeGreaterThan(hmib_test_rescan_position('hrst.id IS NULL'));
});

it('repairs Devices of every missing type, and touches no Device with a type', function () {
	hmib_clear_missing_host_types();

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(1);
	expect($calls[0]['fn'])->toBe('db_execute');
	expect($calls[0]['sql'])->toContain('LEFT JOIN');
	expect($calls[0]['sql'])->not->toContain('?');
});
