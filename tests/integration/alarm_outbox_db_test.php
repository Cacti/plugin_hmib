<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the alarm and outbox statements of includes/alarms.php against MariaDB.
 */

require_once __DIR__ . '/../support/db.php';

const HMIB_ALARM_TEST_TABLES = array('host', 'settings', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config'] = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_ALARM_TEST_TABLES);
	$GLOBALS['__test_pdo']      = hmib_test_connect();
	$GLOBALS['__test_db_calls'] = array();

	// Where core keeps its default connection, under the unset server settings.
	$GLOBALS['database_sessions'] = array('::' => $GLOBALS['__test_pdo']);

	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9001, 'h1', 'one', 1), (9002, 'h2', 'two', 1)");
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_config'] = array();

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_ALARM_TEST_TABLES);
	}
});

function hmib_test_alarm_host(int $id = 9001): array {
	return array('id' => $id, 'hostname' => 'h', 'description' => 'd', 'poller_id' => 1);
}

function hmib_test_outbox(): array {
	return hmib_test_sql('SELECT * FROM plugin_hmib_alarm_outbox ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

it('writes the alarm and its outbox row together', function () {
	$detail = array('summary' => 'CPU high', 'value' => 95, 'threshold' => 90);

	expect(hmib_alarm_apply(hmib_test_alarm_host(), 'cpu', '', 'critical', $detail))->toBe('raised');
	expect(hmib_alarm_apply(hmib_test_alarm_host(), 'cpu', '', 'critical', $detail))->toBeNull();

	$alarms = hmib_test_sql('SELECT * FROM plugin_hmib_alarms')->fetchAll(PDO::FETCH_ASSOC);
	expect($alarms)->toHaveCount(1);
	expect($alarms[0]['alarm_key'])->toBe('hmib:9001:cpu');
	expect($alarms[0]['status'])->toBe('raised');
	expect((float) $alarms[0]['value'])->toBe(95.0);
	expect($alarms[0]['first_raised'])->not->toBeNull();

	$outbox = hmib_test_outbox();
	expect($outbox)->toHaveCount(1);
	expect((int) $outbox[0]['alarm_id'])->toBe((int) $alarms[0]['id']);
	expect($outbox[0]['state'])->toBe('pending');
	expect(json_decode($outbox[0]['payload'], true)['alarm_key'])->toBe('hmib:9001:cpu');
});

it('closes a collection alarm whose collector is no longer checked', function () {
	$tables = array('plugin_hmib_hrSystem', 'plugin_hmib_hrSystemTypes');
	$host   = hmib_test_alarm_host() + array('status' => 3);

	hmib_test_snapshot($tables);
	$GLOBALS['__test_config']['hmib_hrStorage_freq'] = '-1';

	hmib_alarm_apply($host, 'collection_failed', 'hrStorage', 'major', array());
	hmib_alarms_evaluate_collection($host, array());

	$status = hmib_test_sql('SELECT status FROM plugin_hmib_alarms')->fetchColumn();

	hmib_test_restore($tables);

	expect($status)->toBe('cleared');
	expect(array_column(hmib_test_outbox(), 'transition'))->toBe(array('raised', 'recovered'));
});

it('keeps sequence increasing across episodes', function () {
	hmib_alarm_apply(hmib_test_alarm_host(), 'process_missing', '4', 'major', array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'process_missing', '4', null, array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'process_missing', '4', 'major', array());

	$events = array_map(function ($row) {
		$event = json_decode($row['payload'], true);

		return array($row['transition'], $event['sequence'], $event['episode_id']);
	}, hmib_test_outbox());

	expect($events)->toBe(array(array('raised', 1, '1'), array('recovered', 2, '1'), array('raised', 3, '2')));
});

it('recovers matching alarms on close', function () {
	hmib_alarm_apply(hmib_test_alarm_host(), 'cpu', '', 'warning', array('summary' => 'CPU'));
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', '31', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(9002), 'storage', '31', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'process_missing', '4', 'major', array());

	expect(hmib_alarms_close(HMIB_THRESHOLD_KINDS, 'moved to thold', 9001, '31'))->toBe(1);
	expect(hmib_alarms_close(HMIB_THRESHOLD_KINDS, 'moved to thold'))->toBe(2);
	expect(hmib_alarms_close(array(), 'nothing'))->toBe(0);

	$open = hmib_test_sql("SELECT kind FROM plugin_hmib_alarms WHERE status = 'raised'")->fetchAll(PDO::FETCH_COLUMN);
	expect($open)->toBe(array('process_missing'));

	$outbox = hmib_test_outbox();
	expect($outbox)->toHaveCount(7);
	expect(json_decode($outbox[6]['payload'], true)['details'])->toBe('moved to thold');
});

it('refuses to write inside a transaction the caller has open', function () {
	$GLOBALS['__test_cacti_log'] = array();
	hmib_test_sql('START TRANSACTION');

	try {
		expect(hmib_alarm_apply(hmib_test_alarm_host(), 'cpu', '', 'major', array()))->toBeNull();
		expect((int) hmib_test_sql('SELECT @@in_transaction')->fetchColumn())->toBe(1);
	} finally {
		hmib_test_sql('ROLLBACK');
	}

	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_alarms')->fetchColumn())->toBe(0);
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('keeps the stored instance UUID', function () {
	hmib_test_sql("DELETE FROM settings WHERE name = 'hmib_instance_uuid'");
	hmib_test_sql("INSERT INTO settings (name, value) VALUES ('hmib_instance_uuid', 'first')");
	// A stale cache that has not seen the row must not replace it.
	$GLOBALS['__test_config'] = array();

	hmib_alarms_setup();

	expect(hmib_test_sql("SELECT value FROM settings WHERE name = 'hmib_instance_uuid'")->fetchColumn())->toBe('first');
});

it('keeps a restricted user to their Devices\' alarms on the panel', function () {
	require_once __DIR__ . '/../../includes/intropage.php';

	hmib_alarm_apply(hmib_test_alarm_host(9001), 'cpu', '', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(9002), 'cpu', '', 'critical', array());

	$GLOBALS['__test_config']['auth_method'] = '1';
	hmib_test_mock_db('db_fetch_cell_prepared', 'AS allow_all', '0');
	hmib_test_mock_db('db_fetch_assoc', 'SELECT DISTINCT h.id', array(array('id' => 9001)));
	hmib_set_permission_user(7);
	hmib_allowed_hosts(true);

	try {
		$alarms = hmib_open_alarms('', array(), 1);
		$panel  = hmib_intropage_alarms_body(array(), 5);
	} finally {
		hmib_set_permission_user(null);
		hmib_allowed_hosts(true);
	}

	expect($alarms['total'])->toBe(1);
	expect(array_column($alarms['rows'], 'description'))->toBe(array('one'));
	// The hidden Device's critical alarm neither shows nor colours the panel.
	expect($panel['alarm'])->toBe('yellow');
	expect($panel['data'])->toContain('one')->not->toContain('two')->not->toContain('+1 more');
});

it('keeps subjects that differ only in case apart, and closes a hashed one', function () {
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', '/srv/Data', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', '/srv/data', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', 'C:\\ Label:Data', 'warning', array());

	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_alarms')->fetchColumn())->toBe(3);
	expect(hmib_alarms_close(array('storage'), 'gone', 9001, 'C:\\ Label:Data'))->toBe(1);
});

it('sees a transaction started with a plain statement', function () {
	db_execute('START TRANSACTION');
	expect($GLOBALS['__test_pdo']->inTransaction())->toBeTrue();

	db_execute('ROLLBACK');
	expect($GLOBALS['__test_pdo']->inTransaction())->toBeFalse();
});

it('logs once when close is called inside a transaction', function () {
	hmib_alarm_apply(hmib_test_alarm_host(), 'cpu', '', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(9002), 'cpu', '', 'warning', array());
	$GLOBALS['__test_cacti_log'] = array();
	hmib_test_sql('START TRANSACTION');

	try {
		expect(hmib_alarms_close(array('cpu'), 'gone'))->toBe(0);
	} finally {
		hmib_test_sql('ROLLBACK');
	}

	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
});

it('closes only the subject with the exact case', function () {
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', '/srv/Data', 'warning', array());
	hmib_alarm_apply(hmib_test_alarm_host(), 'storage', '/srv/data', 'warning', array());

	expect(hmib_alarms_close(array('storage'), 'gone', 9001, '/srv/data'))->toBe(1);

	$open = hmib_test_sql("SELECT subject FROM plugin_hmib_alarms WHERE status = 'raised'")->fetchAll(PDO::FETCH_COLUMN);
	expect($open)->toBe(array('/srv/Data'));
});

it('raises threshold alarms from the stored rows and hands them over to thold', function () {
	$tables = array('plugin_hmib_hrStorage', 'plugin_hmib_hrProcessor');
	$host   = hmib_test_alarm_host() + array('status' => 3);

	hmib_test_snapshot($tables);
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_sql("INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, size, used, allocationUnits) VALUES (9001, 31, 14, '/var', 100, 95, 1024)");
	hmib_test_sql('INSERT INTO plugin_hmib_hrProcessor (host_id, `index`, `load`) VALUES (9001, 1, 100), (9001, 2, 50)');

	// cpu raises on the second collection at or over a level
	hmib_alarms_evaluate_thresholds($host, array('hrStorage' => 'ok', 'hrProcessor' => 'ok'));
	$first = hmib_test_sql("SELECT alarm_key FROM plugin_hmib_alarms WHERE status = 'raised' ORDER BY alarm_key")->fetchAll(PDO::FETCH_COLUMN);
	hmib_alarms_evaluate_thresholds($host, array('hrStorage' => 'ok', 'hrProcessor' => 'ok'));
	$open = hmib_test_sql("SELECT alarm_key FROM plugin_hmib_alarms WHERE status = 'raised' ORDER BY alarm_key")->fetchAll(PDO::FETCH_COLUMN);

	$GLOBALS['__test_disabled_plugins'] = array();
	// no thold tables to these stubs: only the hand over of the alarms is under test
	hmib_test_mock_db('db_table_exists', 'thold_template', false);
	hmib_threshold_mode_sync();
	$left = (int) hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_alarms WHERE status = 'raised'")->fetchColumn();

	hmib_test_restore($tables);

	expect($first)->toBe(array('hmib:9001:storage:31'));
	expect($open)->toBe(array('hmib:9001:cpu', 'hmib:9001:storage:31'));
	expect($left)->toBe(0);
});

it('raises a read-only filesystem alarm for a mount that turned read-only, until it is writable again or gone', function () {
	$host = hmib_test_alarm_host() + array('status' => 3, 'hmib_fs_outcome' => 'ok');
	$open = fn (): array => hmib_test_sql("SELECT subject, severity FROM plugin_hmib_alarms WHERE kind = 'filesystem_read_only' AND status = 'raised' ORDER BY subject")->fetchAll(PDO::FETCH_KEY_PAIR);
	$set  = function (string $mount, int $access, bool $dated): void {
		hmib_test_sql('UPDATE plugin_hmib_hrFS SET access = ?, ro_since = IF(?, NOW(), NULL) WHERE host_id = 9001 AND mountPoint = ?', array($access, (int) $dated, $mount));
	};

	hmib_test_snapshot(array('plugin_hmib_hrFS'));

	try {
		hmib_test_sql("INSERT INTO plugin_hmib_hrFS (host_id, `index`, mountPoint, access, storageIndex, ro_since) VALUES
			(9001, 1, '/data', 2, 31, NOW()), (9001, 2, '/run/credentials/getty@tty1.service', 2, 0, NULL), (9001, 3, '/home', 1, 32, NULL), (9002, 1, '/data', 2, 31, NOW())");

		hmib_alarms_after_collection($host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array('/data' => 'major'));

		// Only after a storage collection of a Device that is up.
		$set('/data', 1, false);
		hmib_alarms_evaluate_filesystems($host, array('hrProcessor' => 'ok'));
		hmib_alarms_evaluate_filesystems(array('status' => 1) + $host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array('/data' => 'major'));

		// Still read-only, though another mount on its index cleared the date.
		$set('/data', 2, false);
		hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array('/data' => 'major'));

		// Without a full read of the mounts, it recovers nothing, and says why.
		$set('/data', 1, false);
		$GLOBALS['__test_cacti_log'] = array();
		hmib_alarms_evaluate_filesystems(array('hmib_fs_outcome' => 'failed') + $host, array('hrStorage' => 'ok'));
		hmib_alarms_evaluate_filesystems(array('hmib_fs_outcome' => 'failed') + $host, array('hrStorage' => 'failed'));
		expect($open())->toBe(array('/data' => 'major'));
		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('filesystems not evaluated: their collection failed');

		hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array());

		$set('/data', 2, true);
		hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array('/data' => 'major'));

		// Unable to read the mounts, it closes nothing.
		$GLOBALS['__test_cacti_log'] = array();
		hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_hrFS', false);
		hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		hmib_test_reset_db_mocks();
		expect($open())->toBe(array('/data' => 'major'));
		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('filesystems not evaluated');

		hmib_test_sql("DELETE FROM plugin_hmib_hrFS WHERE host_id = 9001 AND mountPoint = '/data'");
		hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		expect($open())->toBe(array());
		expect(hmib_test_sql("SELECT COUNT(*) FROM plugin_hmib_alarms WHERE host_id = 9002")->fetchColumn())->toEqual(0);
	} finally {
		hmib_test_restore(array('plugin_hmib_hrFS'));
	}
});

it('raises one read-only filesystem alarm for a path mounted twice, and none for a mount without a path', function () {
	$host        = hmib_test_alarm_host() + array('status' => 3, 'hmib_fs_outcome' => 'ok');
	$transitions = function (int $collections) use ($host): array {
		for ($i = 0; $i < $collections; $i++) {
			hmib_alarms_evaluate_filesystems($host, array('hrStorage' => 'ok'));
		}

		return array_column(hmib_test_outbox(), 'transition');
	};

	hmib_test_snapshot(array('plugin_hmib_hrFS'));

	try {
		// One of the two mounts on /data turned read-only, and one without a path was
		// dated, as a read-only CD taking a removed volume's index was.
		hmib_test_sql("INSERT INTO plugin_hmib_hrFS (host_id, `index`, mountPoint, access, storageIndex, ro_since) VALUES
			(9001, 1, '/data', 1, 31, NULL), (9001, 2, '/data', 2, 32, NOW()), (9001, 3, '', 2, 33, NOW()), (9001, 4, '', 1, 34, NULL)");

		expect($transitions(3))->toBe(array('raised'));
		expect(hmib_test_sql("SELECT subject FROM plugin_hmib_alarms WHERE status = 'raised'")->fetchAll(PDO::FETCH_COLUMN))->toBe(array('/data'));

		// Still read-only, though another mount on its index cleared the date.
		hmib_test_sql('UPDATE plugin_hmib_hrFS SET ro_since = NULL WHERE host_id = 9001 AND `index` = 2');
		expect($transitions(2))->toBe(array('raised'));

		hmib_test_sql('UPDATE plugin_hmib_hrFS SET access = 1 WHERE host_id = 9001 AND `index` = 2');
		expect($transitions(3))->toBe(array('raised', 'recovered'));
	} finally {
		hmib_test_restore(array('plugin_hmib_hrFS'));
	}
});
