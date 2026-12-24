<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A remote Data Collector's two servers for the tests: the globals core's
 * include/global.php sets on a remote, and their clean-up. This file only
 * declares functions and does nothing when a web server executes it.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

const HMIB_REMOTE_TEST_FIELDS = array('default', 'hostname', 'username', 'password', 'port', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca');

/**
 * Keeps Cacti's configuration and connection settings for
 * hmib_test_remote_restore(). Call before hmib_test_remote_servers().
 *
 * @return void
 */
function hmib_test_remote_save(): void {
	$GLOBALS['__remote_restore'] = array('config' => $GLOBALS['config']);

	foreach (array('database_', 'rdatabase_') as $prefix) {
		foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
			$GLOBALS['__remote_restore']['globals'][$prefix . $field] = $GLOBALS[$prefix . $field] ?? null;
		}
	}
}

/**
 * Puts back what hmib_test_remote_save() kept and forgets both servers and the
 * plugin's own record of its switches.
 *
 * @return void
 */
function hmib_test_remote_restore(): void {
	$GLOBALS['config'] = $GLOBALS['__remote_restore']['config'];

	foreach ($GLOBALS['__remote_restore']['globals'] as $name => $value) {
		if ($value === null) {
			unset($GLOBALS[$name]);
		} else {
			$GLOBALS[$name] = $value;
		}
	}

	unset($GLOBALS['hmib_local_db'], $GLOBALS['hmib_local_paths'], $GLOBALS['hmib_cut_off'], $GLOBALS['hmib_main_lost'], $GLOBALS['database_sessions'], $GLOBALS['local_db_cnn_id'], $GLOBALS['remote_db_cnn_id']);
}

/**
 * Sets up a remote's two servers: config.php's local one, the default, and the
 * main one.
 *
 * @param string     $connection Core's connection state: online, offline or recovery.
 * @param int        $poller_id  This poller.
 * @param PDO|string $local      The local connection; a name when no statement is to run.
 * @param PDO|string $main       The main connection, likewise.
 *
 * @return void
 */
function hmib_test_remote_servers(string $connection, int $poller_id = 3, $local = 'local connection', $main = 'main connection'): void {
	$GLOBALS['config']['poller_id']  = $poller_id;
	$GLOBALS['config']['connection'] = $connection;

	foreach (HMIB_REMOTE_TEST_FIELDS as $field) {
		$GLOBALS['database_' . $field]  = 'local_' . $field;
		$GLOBALS['rdatabase_' . $field] = 'main_' . $field;
	}

	$GLOBALS['local_db_cnn_id']   = $local;
	$GLOBALS['remote_db_cnn_id']  = $main;
	$GLOBALS['database_sessions'] = array(
		'local_hostname:local_port:local_default' => $local,
		'main_hostname:main_port:main_default'    => $main,
	);
}

/** An empty stand-in for core's lib/, which the lock and setup code include. */
function hmib_test_lib_stub(): string {
	$stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hmib-test-lib-stub';

	if (!is_dir($stub)) {
		mkdir($stub, 0777, true);
	}

	file_put_contents($stub . '/poller.php', "<?php\n");
	file_put_contents($stub . '/database.php', "<?php\n");

	return $stub;
}
