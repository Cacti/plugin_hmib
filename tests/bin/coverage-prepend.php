<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * auto_prepend_file for the end-to-end tests (tests/E2E). The test process
 * starts the built-in web server and the CLI entry points with
 * "-d auto_prepend_file=<this file>" and pcov enabled for every directory, so
 * the code that really serves a request is measured, which an included test
 * function cannot show.
 *
 * It is inert unless HMIB_COVERAGE_DIR names an existing writable directory.
 * It reads nothing from the request. The tag in HMIB_COVERAGE_DIR/current-test,
 * written by the test process, names the test that is running, and is reduced
 * to [A-Za-z0-9_.-] without leading dots. At shutdown it writes one JSON file with the lines
 * that ran, and those that did not, in files below the plugin directory.
 *
 * tests/ can end up in the web root, so a direct request for this file, or any
 * SAPI other than cli and cli-server, gets a 404 and nothing else happens.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
	http_response_code(404);

	exit;
}

if (PHP_SAPI === 'cli-server' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	http_response_code(404);

	exit;
}

(function () {
	$directory = getenv('HMIB_COVERAGE_DIR');

	if ($directory === false || $directory === '' || !is_dir($directory) || !is_writable($directory) || !function_exists('pcov\\start') || !ini_get('pcov.enabled')) {
		return;
	}

	$directory = realpath($directory);
	$plugin    = dirname(__DIR__, 2);

	// The web server's document root holds a symlink to the install, so the
	// same file can be reported under that path as well.
	$prefixes = array($plugin . '/');

	foreach (explode(PATH_SEPARATOR, (string) getenv('HMIB_COVERAGE_PREFIXES')) as $prefix) {
		if ($prefix !== '' && $prefix[0] === '/') {
			$prefixes[] = rtrim($prefix, '/') . '/';
		}
	}

	// The test runner itself is measured one test at a time by tests/support/coverage.php.
	if (getenv('HMIB_COVERAGE_PER_TEST') === '1') {
		return;
	}

	\pcov\start();

	$dump = function () use ($directory, $prefixes) {
		\pcov\stop();

		// The plugin's files, by their path below the plugin directory.
		$names = array();

		foreach (\pcov\waiting() as $file) {
			foreach ($prefixes as $prefix) {
				if (strncmp($file, $prefix, strlen($prefix)) === 0 && strncmp($file, $prefix . 'tests/', strlen($prefix) + 6) !== 0) {
					$names[$file] = substr($file, strlen($prefix));

					break;
				}
			}
		}

		if ($names === array()) {
			return;
		}

		$tag = 'untagged';

		if (is_readable($directory . '/current-test')) {
			$tag = ltrim((string) preg_replace('/[^A-Za-z0-9_.-]/', '_', substr((string) file_get_contents($directory . '/current-test'), 0, 120)), '.') ?: 'untagged';
		}

		$kept = array();

		// The same file can be reported under two prefixes: a run (1) beats a miss (-1).
		foreach (\pcov\collect(\pcov\inclusive, array_keys($names)) as $file => $lines) {
			foreach ($lines as $number => $state) {
				$kept[$names[$file]]['lines'][$number] = max($state, $kept[$names[$file]]['lines'][$number] ?? -1);
			}
		}

		$name = sprintf('%s.%d.%s.json', $tag, getmypid(), bin2hex(random_bytes(4)));

		file_put_contents($directory . '/' . $name, json_encode($kept), LOCK_EX);
	};

	// Queued from a shutdown function, the dump runs after the shutdown
	// functions the script registers itself, so their lines are measured too.
	register_shutdown_function(function () use ($dump) {
		register_shutdown_function($dump);
	});
})();
