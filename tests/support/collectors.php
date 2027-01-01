<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Recorders that stand in for the poller_hmib.php collectors in tests that
 * define checkHost().
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

if (!function_exists('collect_hrSystem')) {
	function collect_hrSystem(array &$host): bool {
		$GLOBALS['__collected'][] = 'hrSystem';

		// A test that needs the real collector defines it under this name.
		if (!empty($GLOBALS['__real_hrSystem'])) {
			return hmib_real_collect_hrSystem($host);
		}

		return $GLOBALS['__has_hr_mib'] ?? true;
	}
}

if (!function_exists('collect_hrDevices')) {
	function collect_hrDevices(array &$host) {
		$GLOBALS['__collected'][] = 'hrDevices';
		$GLOBALS['__attempt_start'] = $host['hmib_attempt_start'] ?? null;

		return 'ok';
	}
}

if (!function_exists('collect_hrSWRun')) {
	function collect_hrSWRun(array &$host) {
		$GLOBALS['__collected'][] = 'hrSWRun';

		return $GLOBALS['__hrswrun_status'] ?? 'failed';
	}
}

if (!function_exists('collect_hrSWRunPerf')) {
	function collect_hrSWRunPerf(array &$host) {
		$GLOBALS['__collected'][] = 'hrSWRunPerf';

		return $GLOBALS['__perf_outcome'] ?? 'ok';
	}
}

if (!function_exists('collect_hrSWInstalled')) {
	function collect_hrSWInstalled(array &$host) {
		$GLOBALS['__collected'][] = 'hrSWInstalled';

		return 'ok';
	}
}

if (!function_exists('collect_hrStorage')) {
	function collect_hrStorage(array &$host) {
		$GLOBALS['__collected'][] = 'hrStorage';

		return 'failed';
	}
}

if (!function_exists('collect_hrProcessor')) {
	function collect_hrProcessor(array &$host) {
		$GLOBALS['__collected'][] = 'hrProcessor';

		return 'failed';
	}
}
