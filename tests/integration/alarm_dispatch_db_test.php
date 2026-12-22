<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the dispatcher of includes/alarms.php against MariaDB, delivering through
 * a stub alarmmanager_submit hook registered in the test database.
 */

require_once __DIR__ . '/../support/db.php';

const HMIB_DISPATCH_TEST_TABLES = array('host', 'settings', 'plugin_hmib_alarms', 'plugin_hmib_alarm_outbox');

// The unit bootstrap has no hook runner; this one reads plugin_hooks like core.
if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $parm = null) {
		foreach (hmib_test_sql('SELECT `function` FROM plugin_hooks WHERE status = 1 AND hook = ?', array($name))->fetchAll(PDO::FETCH_COLUMN) as $function) {
			if (function_exists($function)) {
				$parm = $function($parm);
			}
		}

		return $parm;
	}
}

function hmib_test_alarm_submit_hook(array $envelope): array {
	$GLOBALS['__test_submitted'][] = $envelope;
	$envelope['status']            = 'accepted';

	return $envelope;
}

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	hmib_test_reset_db_mocks();
	$GLOBALS['__test_config']    = array('hmib_instance_uuid' => '11111111-2222-4333-8444-555555555555');
	$GLOBALS['__test_submitted'] = array();
	$GLOBALS['hmib_on_behalf']   = false;
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_DISPATCH_TEST_TABLES);
	$GLOBALS['__test_pdo']         = hmib_test_connect();
	$GLOBALS['__test_db_calls']    = array();
	$GLOBALS['database_sessions']  = array('::' => $GLOBALS['__test_pdo']);

	hmib_test_sql("INSERT INTO host (id, hostname, description, poller_id) VALUES (9001, 'h1', 'one', 1)");
	hmib_test_sql("DELETE FROM plugin_hooks WHERE name = 'hmib_test'");
	hmib_test_sql("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('hmib_test', 'alarmmanager_submit', '', 'hmib_test_alarm_submit_hook', 1)");
});

afterEach(function () {
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_config'] = array();

	if (hmib_test_connect() !== null) {
		hmib_test_sql("DELETE FROM plugin_hooks WHERE name = 'hmib_test'");
		hmib_test_restore(HMIB_DISPATCH_TEST_TABLES);
	}
});

function hmib_test_dispatch_apply(?string $want): ?string {
	$host = array('id' => 9001, 'hostname' => 'h1', 'description' => 'one', 'poller_id' => 1);

	return hmib_alarm_apply($host, 'cpu', '', $want, array('summary' => 'CPU "high" – 95%', 'value' => 95, 'threshold' => 90));
}

function hmib_test_dispatch_column(string $sql): array {
	return hmib_test_sql($sql)->fetchAll(PDO::FETCH_COLUMN);
}

it('delivers end to end through a stub alarmmanager_submit hook', function () {
	hmib_test_dispatch_apply('critical');
	$stored = json_decode(hmib_test_dispatch_column('SELECT payload FROM plugin_hmib_alarm_outbox')[0], true);

	expect(hmib_alarms_dispatch(2)['delivered'])->toBe(0);
	expect(hmib_alarms_dispatch(1)['delivered'])->toBe(1);
	expect($GLOBALS['__test_submitted'])->toBe(array(array('contract_version' => 1, 'status' => 'unhandled', 'event' => $stored)));
	expect($stored['alarm_key'])->toBe('hmib:9001:cpu');
	expect(hmib_test_dispatch_column('SELECT state FROM plugin_hmib_alarm_outbox'))->toBe(array('delivered'));
	expect((int) hmib_test_dispatch_column('SELECT raise_delivered FROM plugin_hmib_alarms')[0])->toBe(1);

	// Nothing is sent twice.
	expect(hmib_alarms_dispatch(1)['delivered'])->toBe(0);
});

it('raises a new episode when a condition outlasts maintenance', function () {
	$in_maint = function () {
		return true;
	};
	$after = function () {
		return false;
	};

	hmib_test_dispatch_apply('critical');
	expect(hmib_alarms_dispatch(1, null, $in_maint)['suppressed'])->toBe(1);
	expect(hmib_test_dispatch_apply('critical'))->toBeNull();

	hmib_alarms_dispatch(1, null, $after);
	expect(hmib_test_dispatch_apply('critical'))->toBe('raised');
	expect(hmib_alarms_dispatch(1, null, $after)['delivered'])->toBe(1);
	expect($GLOBALS['__test_submitted'][0]['event']['episode_id'])->toBe('2');
});

it('suppresses the recovery of a raise that maintenance swallowed, and prunes old rows', function () {
	hmib_test_dispatch_apply('critical');
	hmib_alarms_dispatch(1, null, function () {
		return true;
	});
	hmib_test_dispatch_apply(null);

	expect(hmib_alarms_dispatch(1, null, function () {
		return false;
	})['suppressed'])->toBe(1);
	expect($GLOBALS['__test_submitted'])->toBe(array());

	hmib_test_sql('UPDATE plugin_hmib_alarm_outbox SET updated = NOW() - INTERVAL 31 DAY WHERE transition = \'raised\'');
	hmib_alarms_prune(30);
	expect(hmib_test_dispatch_column('SELECT transition FROM plugin_hmib_alarm_outbox'))->toBe(array('recovered'));
	expect(hmib_test_dispatch_column('SELECT COUNT(*) FROM plugin_hmib_alarms'))->toEqual(array(1));
});
