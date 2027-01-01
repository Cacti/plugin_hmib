<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A remote Data Collector's local tables and its cut-off mode
 * (includes/remote_sync.php and includes/remote.php). The two servers are only
 * names here; tests/integration/remote_sync_db_test.php uses real ones.
 */

require_once __DIR__ . '/../support/remote.php';

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	hmib_test_remote_save();
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_config']   = array();
});

afterEach(function () {
	hmib_test_remote_restore();
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
});

/** The recorded statements that start with $start. */
function hmib_test_sync_calls(string $start): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], $start)));
}

it('goes to the local database and stays there while cut off', function () {
	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();
	expect(hmib_is_cut_off())->toBeFalse();

	hmib_remote_go_local();
	expect(hmib_is_cut_off())->toBeTrue();
	expect(hmib_test_default_connection())->toBe('local connection');
	hmib_remote_use_local_db();      // around an Alarm Manager call
	hmib_remote_restore_main_db();
	expect(hmib_test_default_connection())->toBe('local connection');
	expect($GLOBALS['config']['config_options_array'])->toBe(array());
});

it('reads its paths from the local database once cut off, also after a setting is written', function () {
	hmib_test_remote_servers('online');
	hmib_test_mock_db('db_fetch_assoc', 'FROM settings', array(array('name' => 'path_php_binary', 'value' => '/opt/old/bin/php')));
	hmib_remote_use_main_db();
	expect(read_config_option('path_php_binary'))->toBe('/opt/old/bin/php');

	hmib_remote_go_local();
	$GLOBALS['__test_config'] = array('path_php_binary' => '/opt/new/bin/php');
	hmib_poller_heartbeat();

	expect(read_config_option('path_php_binary'))->toBe('/opt/new/bin/php');
});

it('creates its tables in the local database only', function () {
	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();
	$GLOBALS['config']['config_options_array'] = array('hmib_instance_uuid' => 'of main');

	// The setup reads the UUID back, which core then caches: here the local server's.
	hmib_test_mock_db('db_execute_prepared', 'INSERT IGNORE INTO settings', function () {
		$GLOBALS['config']['config_options_array']['hmib_instance_uuid'] = 'of the remote';

		return true;
	});

	$queries = array();
	hmib_test_mock_db('db_fetch_assoc', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return false;
	}, null);

	hmib_remote_tables();

	expect(array_unique(array_column($GLOBALS['__test_db_calls'], 'conn')))->toBe(array('local connection'));

	$creates = implode("\n", array_column(hmib_test_sync_calls('CREATE TABLE'), 'sql'));
	expect(hmib_test_sync_calls('CREATE TABLE'))->toHaveCount(26);
	expect($creates)->toContain('`plugin_hmib_hrSystem`', '`plugin_hmib_hrFS`', '`plugin_hmib_hrSystemTypes`', '`plugin_hmib_alarm_outbox`', '`plugin_hmib_sync_outbox`', '`plugin_hmib_hrSWInstalled_events`');

	// No OS types, core index or InnoDB conversion.
	expect(hmib_test_sync_calls('INSERT INTO'))->toBe(array());
	expect(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => preg_match('/ALTER TABLE (?!`plugin_hmib_)|ALTER.*ENGINE/', $sql) === 1))->toBe(array());
	expect($queries)->toBe(array());

	expect(hmib_test_default_connection())->toBe('main connection');
	expect($GLOBALS['config']['config_options_array'])->toBe(array('hmib_instance_uuid' => 'of main'));
});

it('leaves the default connection where it found it', function (callable $start, string $expected) {
	hmib_test_remote_servers('online');
	$start();
	hmib_remote_tables();

	expect(hmib_test_default_connection())->toBe($expected);

	// Also when a table cannot be made.
	hmib_test_mock_db('db_execute', 'plugin_hmib_watch', fn () => throw new RuntimeException('boom'));

	expect(fn () => hmib_remote_tables())->toThrow(RuntimeException::class, 'boom');
	expect(hmib_test_default_connection())->toBe($expected);
})->with(array(
	'on main'                       => array(fn () => hmib_remote_use_main_db(), 'main connection'),
	'before the first switch'       => array(fn () => null, 'local connection'),
	'cut off'                       => array(fn () => hmib_remote_go_local(), 'local connection'),
	'around an Alarm Manager call'  => array(function () {
		hmib_remote_use_main_db();
		hmib_remote_use_local_db();
	}, 'local connection'),
));

it('lets memUsed be NULL in the local database, so that a copy of the unknown memory use of main fits', function () {
	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();
	hmib_test_mock_db('db_fetch_row', fn ($sql, $params, $conn) => str_contains($sql, "Field = 'memUsed'") && $conn === 'local connection', array('Field' => 'memUsed', 'Null' => 'NO'));

	hmib_remote_tables();

	$modify = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'MODIFY `memUsed` FLOAT NULL')));
	expect($modify)->toHaveCount(1);
	expect($modify[0]['conn'])->toBe('local connection');
	expect(array_filter(hmib_test_sync_calls('UPDATE'), fn ($call) => str_contains($call['sql'], 'plugin_hmib_hrSystem')))->toBe(array());
});

it('asks the local database itself whether the sync outbox is there', function () {
	hmib_test_remote_servers('online');
	hmib_remote_use_main_db();

	// Core remembers its answer for the default connection across a switch, so
	// only a question with the local connection gets a true one.
	hmib_test_mock_db('db_fetch_cell_prepared', fn ($sql, $params, $conn) => str_starts_with($sql, 'SHOW TABLES') && $conn === 'local connection', 'plugin_hmib_sync_outbox');

	hmib_sync_setup();

	expect(hmib_test_sync_calls('CREATE TABLE'))->toBe(array());
});
