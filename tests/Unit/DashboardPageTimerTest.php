<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The Host and Fleet dashboards arm Cacti's page timer through
 * set_page_refresh(). Its globals outlive ajax navigation, so each dashboard
 * starts a guard that resets the timer to Cacti's default once its grid has
 * left the screen, if the timer still points at that dashboard.
 */

describe('dashboard page timer', function () {
	$read = function (string $relative): string {
		$contents = file_get_contents(__DIR__ . '/../../' . $relative);

		expect($contents)->not->toBeFalse("Unable to read {$relative}");

		return (string) $contents;
	};

	it('resets Cacti\'s page timer once a dashboard has left the screen', function () use ($read) {
		$js    = $read('js/hmib_dashboard.js');
		$start = strpos($js, 'function hmibDashGuardPageTimer(grid, gridSelector, match) {');
		$guard = substr($js, (int) $start, (int) strpos($js, "\n}\n", (int) $start) - (int) $start);

		expect($start)->toBeGreaterThan(0);
		expect($guard)->toContain('if ($(gridSelector).length) {');
		expect($guard)->toContain('!match.test(window.refreshPage)');
		expect($guard)->toContain('clearTimeout(window.myRefresh);');
		expect($guard)->toContain("window.refreshPage     = (window.urlPath || '/') + 'logout.php?action=timeout';");
		expect($guard)->toContain('window.setupPageTimeout();');
		expect($guard)->not->toContain('document.');
	});

	it('starts the guard for both dashboards, each matching only its own page', function () use ($read) {
		$js  = $read('js/hmib_dashboard.js');
		$php = $read('hmib.php');

		expect($js)->toContain("hmibDashGuardPageTimer(grid, '#' + opts.gridId, opts.refreshMatch);");
		expect($js)->toContain('refreshMatch:  /plugins\/hmib\/hmib\.php\?action=dashboard\b/,');
		expect($js)->toContain('refreshMatch:  /plugins\/hmib\/hmib\.php\?action=summary_dashboard\b/,');
		expect(substr_count($php, "data-session-timeout=\"' . max(60, (int) ini_get('session.gc_maxlifetime')) . '\""))->toBe(2);
	});
});
