<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Pollers sharing the main database (includes/remote.php and the worker
 * launcher of poller_hmib.php), against MariaDB: each poller's process slots
 * and the hosts each poller collects. exec_background() is stubbed, so no
 * worker ever starts.
 */

require_once __DIR__ . '/../support/db.php';

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__exec_background'][] = $filename . $args;
	}
}

if (!function_exists('debug')) {
	function debug($message) {
		$GLOBALS['__debug_out'][] = (string) $message;
	}
}

const HMIB_REMOTE_TEST_TABLES = array('host', 'settings', 'plugin_hmib_processes');

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';

	defined('HMIB_MAX_RUNTIME') || define('HMIB_MAX_RUNTIME', 600);
	defined('HMIB_DISCOVERY_TIMEOUT') || define('HMIB_DISCOVERY_TIMEOUT', 0.4);

	foreach (array('hmib_launch_workers', 'hmib_wait_workers', 'process_host', 'hmib_discover_host') as $fn) {
		hmib_test_define_function('poller_hmib.php', $fn);
	}
});

beforeEach(function () {
	if (hmib_test_connect() === null) {
		$this->markTestSkipped('No MariaDB with a Cacti schema is reachable (see tests/support/db.php).');
	}

	$GLOBALS['__hmib_config_restore'] = $GLOBALS['config'];

	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/database.php', "<?php\n");
	$GLOBALS['config']['library_path'] = $stub;

	hmib_test_reset_db_mocks();
	hmib_test_create_plugin_tables();
	hmib_test_snapshot(HMIB_REMOTE_TEST_TABLES);

	$GLOBALS['__test_pdo']        = hmib_test_connect();
	$GLOBALS['__test_db_calls']   = array();
	$GLOBALS['__exec_background'] = array();
	$GLOBALS['__test_config']     = array('path_php_binary' => '/usr/bin/php', 'poller_interval' => '60');
	$GLOBALS['start']             = microtime(true);
	$GLOBALS['seed']              = 77;
	$GLOBALS['key']               = '';
	$GLOBALS['forcerun']          = false;
	$GLOBALS['debug']             = false;
});

afterEach(function () {
	unset($GLOBALS['__test_pdo']);

	if (hmib_test_connect() !== null) {
		hmib_test_restore(HMIB_REMOTE_TEST_TABLES);
	}

	$GLOBALS['config']        = $GLOBALS['__hmib_config_restore'];
	$GLOBALS['__test_config'] = array();
});

/** The process rows of one poller. */
function hmib_test_slots(int $poller_id): int {
	return (int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE poller_id = ?', array($poller_id))->fetchColumn();
}

it('scopes process slots by poller', function () {
	// Each poller numbers its launch keys from the same start, and two hosts can run one pid.
	hmib_test_sql('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (2147483648, 1, 1), (2147483648, 2, 3)');
	hmib_test_sql('DELETE FROM plugin_hmib_processes');

	ob_start();

	$GLOBALS['config']['poller_id'] = 1;
	expect(hmib_launch_workers(array(11, 12), 'host-id', 2, microtime(true) + 60))->toBe(2);

	// Main's full pool does not hold the remote back: it fills its own.
	$GLOBALS['config']['poller_id'] = 3;
	$GLOBALS['seed']                = 78;
	expect(hmib_launch_workers(array(31, 32), 'host-id', 2, microtime(true) + 60))->toBe(2);
	expect(hmib_launch_workers(array(33), 'host-id', 2, microtime(true) + 0.3))->toBe(0);

	ob_end_clean();

	expect(hmib_test_slots(1))->toBe(2);
	expect(hmib_test_slots(3))->toBe(2);
	expect(hmib_wait_workers(microtime(true)))->toBe(2);

	// A worker drops only its own poller's placeholder.
	$key = hmib_test_sql('SELECT pid FROM plugin_hmib_processes WHERE poller_id = 3 ORDER BY pid LIMIT 1')->fetchColumn();
	hmib_test_sql('INSERT INTO plugin_hmib_processes (pid, taskid, poller_id) VALUES (?, 77, 1)', array($key));
	$GLOBALS['key'] = $key;

	hmib_discover_host(999999);

	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE pid = ?', array($key))->fetchColumn())->toBe(1);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE pid = ? AND poller_id = 1', array($key))->fetchColumn())->toBe(1);
	expect((int) hmib_test_sql('SELECT COUNT(*) FROM plugin_hmib_processes WHERE pid = ? AND poller_id = 3', array(getmypid()))->fetchColumn())->toBe(1);
});

it('adds the poller to the process table of an earlier version', function () {
	hmib_test_sql('DROP TABLE plugin_hmib_processes');
	hmib_test_sql("CREATE TABLE plugin_hmib_processes (`pid` int(10) unsigned NOT NULL, `taskid` int(10) unsigned NOT NULL, `started` timestamp NOT NULL default CURRENT_TIMESTAMP, PRIMARY KEY (`pid`)) ENGINE=MEMORY");

	// What core's api_plugin_db_add_column() does with the column the setup asks for.
	hmib_test_sql("ALTER TABLE plugin_hmib_processes ADD COLUMN `poller_id` int(10) unsigned NOT NULL DEFAULT '1'");

	$GLOBALS['__test_added_columns'] = array();
	hmib_processes_setup();

	expect($GLOBALS['__test_added_columns'])->toBe(array(array('plugin_hmib_processes', array('name' => 'poller_id', 'type' => 'int(10) unsigned', 'NULL' => false, 'default' => '1'))));

	$key = hmib_test_sql("SHOW KEYS FROM plugin_hmib_processes WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN, 4);

	expect($key)->toBe(array('pid', 'poller_id'));
	expect(hmib_test_sql('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', array('plugin_hmib_processes'))->fetchColumn())->toBe('MEMORY');

	// The same as a new install's, so the rows of one copy into the other.
	expect(hmib_test_sql('SHOW COLUMNS FROM plugin_hmib_processes')->fetchAll(PDO::FETCH_COLUMN))->toBe(array('pid', 'taskid', 'started', 'poller_id'));

	// Run again, it changes nothing.
	$GLOBALS['__test_db_calls'] = array();
	hmib_processes_setup();

	expect(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_starts_with($sql, 'ALTER')))->toBe(array());
});

it('collects its own hosts, on main also those of remotes without hmib, and never deleted ones', function () {
	foreach (array(9001 => array(1, ''), 9002 => array(3, ''), 9003 => array(4, ''), 9004 => array(3, 'on'), 9005 => array(4, 'on')) as $id => [$poller, $deleted]) {
		hmib_test_sql('INSERT INTO host (id, description, hostname, poller_id, deleted) VALUES (?, ?, ?, ?, ?)', array($id, "d$id", "d$id", $poller, $deleted));
	}

	$GLOBALS['__test_config']['hmib_poller_heartbeat_3'] = (string) time();

	hmib_test_mock_db('db_fetch_assoc', 'FROM poller', array(array('id' => 3), array('id' => 4)));

	$hosts = function (): array {
		$params = array();
		$sql    = hmib_poller_hosts_sql($params);

		return array_map('intval', hmib_test_sql("SELECT id FROM host WHERE id >= 9000 AND $sql ORDER BY id", $params)->fetchAll(PDO::FETCH_COLUMN));
	};

	$GLOBALS['config']['poller_id'] = 3;
	expect($hosts())->toBe(array(9002));
	expect(hmib_on_behalf_hosts())->toBe(array());

	$GLOBALS['config']['poller_id'] = 1;
	expect($hosts())->toBe(array(9001, 9003));
	expect(array_values(array_filter(hmib_on_behalf_hosts(), fn ($id) => $id >= 9000)))->toBe(array(9003));

	// A remote whose master stopped is collected by main again.
	$GLOBALS['__test_config']['hmib_poller_heartbeat_3'] = (string) (time() - 181);
	expect($hosts())->toBe(array(9001, 9002, 9003));
});
