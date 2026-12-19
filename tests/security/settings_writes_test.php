<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The pollers store their run times and statistics through Cacti's
 * set_config_option(), which binds the value and keeps the process's settings
 * cache current. The rows they leave are checked end to end in
 * tests/e2e/pollers_test.php. The Poll Now state rows in includes/health.php
 * are written directly on purpose: they pass between processes and must be
 * read from the table, not from a settings cache.
 */

it('writes the poller settings through set_config_option()', function (string $file, array $names) {
	$source = plugin_test_read_source($file);

	expect($source)->not->toMatch('/INTO\s+settings/i');

	foreach ($names as $name) {
		expect($source)->toContain("set_config_option('" . $name . "', ");
	}
})->with(array(
	'main run' => array('poller_hmib.php', array(
		'hmib_hrDevices_lastrun', 'hmib_hrSWRun_lastrun', 'hmib_hrSWRunPerf_lastrun', 'hmib_hrSWInstalled_lastrun',
		'hmib_hrStorage_lastrun', 'hmib_hrProcessor_lastrun', 'hmib_autodiscovery_lastrun', 'stats_hmib',
	)),
	'graph automation' => array('poller_graphs.php', array('hmib_automation_lastrun')),
));
