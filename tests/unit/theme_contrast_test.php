<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The Midwinter and Paper-plane overrides in css/ keep the Device Dashboard
 * card tools, the Poll Now icon and the Device status badges readable. The
 * check renders them in headless Chromium, so it needs Node.js, Playwright and
 * the themes of the Cacti checkout this plugin sits in.
 */

it('keeps the card tools and status badges readable on Midwinter and Paper-plane', function () {
	$node = trim((string) shell_exec('command -v node 2>/dev/null'));

	if ($node === '') {
		$this->markTestSkipped('Node.js is not installed');
	}

	exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/../js/theme_contrast.cjs') . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/include') . ' 2>&1', $output, $status);

	if ($status === 77) {
		$this->markTestSkipped(implode("\n", $output));
	}

	expect($status)->toBe(0, implode("\n", $output));
});
