<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * The Host and Fleet dashboards arm Cacti's page timer through
 * set_page_refresh(). Cacti's ajax navigation cancels every timer, so each
 * dashboard watches for its grid leaving with a MutationObserver and, if the
 * timer still points at it, restores the timer Cacti's footer arms without a
 * page refresh.
 */

describe('dashboard page timer', function () {
	$read = function (string $relative): string {
		$contents = file_get_contents(__DIR__ . '/../../' . $relative);

		expect($contents)->not->toBeFalse("Unable to read {$relative}");

		return (string) $contents;
	};

	it('watches for the grid leaving with an observer and restores Cacti\'s timer policy', function () use ($read) {
		$js    = $read('js/hmib_dashboard.js');
		$start = strpos($js, 'function hmibDashGuardPageTimer(grid, gridSelector, match) {');
		$guard = substr($js, (int) $start, (int) strpos($js, "\n}\n", (int) $start) - (int) $start);

		expect($start)->toBeGreaterThan(0);
		expect($js)->toContain("hmibDashGuardPageTimer(grid, '#' + opts.gridId, opts.refreshMatch);");
		expect($guard)->toContain('var timer  = $(grid).data(\'coreTimer\');');
		expect($guard)->toContain('var observer = new MutationObserver(function() {');
		expect($guard)->toContain('if ($(gridSelector).length || typeof window.refreshPage !== \'string\' || !match.test(window.refreshPage)) {');
		expect($guard)->toContain('window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;');
		expect($guard)->not->toContain('setInterval');
		expect($guard)->not->toContain('document.');
		expect(substr_count($read('hmib.php'), "data-core-timer=\"' . html_escape((string) json_encode(hmib_dashboard_core_timer())) . '\""))->toBe(2);
	});

	it('computes the timer Cacti\'s footer arms without a page refresh', function () use ($read) {
		$php = $read('setup.php');

		expect($php)->toContain('function hmib_dashboard_core_timer(): array {');
		expect($php)->toContain('read_config_option(\'auth_cache_enabled\') == \'on\' && !empty($_SESSION[\'cacti_remembers\'])');
		expect($php)->toContain("read_user_setting('user_auto_logout_time') > 0 && is_realm_allowed(8)");
		expect($php)->toContain("(int) ini_get('session.gc_maxlifetime')");
		expect($php)->toContain('if ($guest || read_config_option(\'auth_method\') == 2) {');
	});

	it('matches each dashboard only against its own page', function () use ($read) {
		$js = $read('js/hmib_dashboard.js');

		expect($js)->toContain('refreshMatch:  /plugins\/hmib\/hmib\.php\?action=dashboard\b/,');
		expect($js)->toContain('refreshMatch:  /plugins\/hmib\/hmib\.php\?action=summary_dashboard\b/,');
	});

	it('restores Cacti\'s own page timer after ajax navigation clears every timer', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/page_timer_guard.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});

	it('passes a card chosen in select2 on to the card controller', function () use ($read) {
		expect($read('js/hmib_dashboard.js'))->toContain('hmibDashBridgeAddSelect(document.getElementById(opts.addId));');

		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/add_card_select.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});
});
