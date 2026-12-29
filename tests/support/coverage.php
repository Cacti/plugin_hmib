<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Per-test coverage for the test process itself, for tests/bin/merge-coverage.php.
 *
 * The unit tests run functions that tests/bootstrap-unit.php cuts out of
 * hmib.php, hmib_types.php and the pollers and loads from a temporary file, so
 * the usual coverage report cannot attribute them to the real file. When
 * HMIB_COVERAGE_DIR names a directory, tests/bootstrap-unit.php calls
 * hmib_cov_register(): pcov coverage starts before each test and, afterwards,
 * the lines that ran are written, with the temporary files mapped back to the
 * source file and line, in the same format as tests/bin/coverage-prepend.php.
 * This replaces PHPUnit's own coverage run, so use it without --coverage-*, set
 * HMIB_COVERAGE_PER_TEST=1, and start PHP with -d pcov.directory=/ so that pcov
 * measures the temporary files as well as the plugin.
 *
 * It only declares functions and does nothing when a web server executes it.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

/**
 * Whether per-test coverage was asked for (HMIB_COVERAGE_PER_TEST=1) and is available.
 *
 * @return bool
 */
function hmib_cov_enabled() {
	$directory = getenv('HMIB_COVERAGE_DIR');

	return getenv('HMIB_COVERAGE_PER_TEST') === '1' && $directory !== false && $directory !== '' && is_dir($directory) && is_writable($directory) && function_exists('pcov\\start') && (bool) ini_get('pcov.enabled');
}

/**
 * Start collecting for the test that is about to run.
 *
 * @return void
 */
function hmib_cov_start() {
	\pcov\start();
}

/**
 * Stop collecting and write the dump for one test.
 *
 * @param string $name The test name.
 *
 * @return void
 */
function hmib_cov_dump($name) {
	\pcov\stop();

	$plugin = dirname(__DIR__, 2) . '/';
	$files  = array_filter(\pcov\waiting(), fn ($file) => isset($GLOBALS['__hmib_function_map'][$file]) || (strncmp($file, $plugin, strlen($plugin)) === 0 && strncmp($file, $plugin . 'tests/', strlen($plugin) + 6) !== 0));
	$kept   = array();

	foreach ($files === array() ? array() : \pcov\collect(\pcov\inclusive, array_values($files)) as $file => $lines) {
		$map            = $GLOBALS['__hmib_function_map'][$file] ?? null;
		[$real, $shift] = $map === null ? array(substr($file, strlen($plugin)), 0) : array($map[0], $map[1] - 2);

		// A copy and the real file can both report a line: a run (1) beats a miss (-1).
		foreach ($lines as $number => $state) {
			$kept[$real]['lines'][$number + $shift] = max($state, $kept[$real]['lines'][$number + $shift] ?? -1);
		}
	}

	\pcov\clear();

	if ($kept !== array()) {
		$tag = ltrim((string) preg_replace('/[^A-Za-z0-9_.-]/', '_', substr($name, 0, 120)), '.') ?: 'untagged';

		file_put_contents(getenv('HMIB_COVERAGE_DIR') . '/' . sprintf('%s.%d.%s.json', $tag, getmypid(), bin2hex(random_bytes(4))), json_encode($kept), LOCK_EX);
	}
}

/**
 * Hook the collection into PHPUnit's test events.
 *
 * @return void
 */
function hmib_cov_register() {
	$start = new class implements PHPUnit\Event\Test\PreparationStartedSubscriber {
		public function notify(PHPUnit\Event\Test\PreparationStarted $event): void {
			hmib_cov_start();
		}
	};

	$finish = new class implements PHPUnit\Event\Test\FinishedSubscriber {
		public function notify(PHPUnit\Event\Test\Finished $event): void {
			$id = $event->test()->id();

			hmib_cov_dump(substr($id, (int) strrpos($id, ':') + 1));
		}
	};

	PHPUnit\Event\Facade::instance()->registerSubscribers($start, $finish);
}
