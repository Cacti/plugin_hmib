<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for hmib_config_settings() in setup.php, which registers the
 * Host MIB tab of Cacti's settings page.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['tabs']      = array();
	$GLOBALS['settings']  = array();
	$GLOBALS['item_rows'] = array(10 => '10');
	test_set_current_page('settings.php');
});

afterEach(function () {
	test_set_current_page('');
});

it('keeps process history unless a retention period is chosen', function () {
	hmib_config_settings();

	$retention = $GLOBALS['settings']['hmib']['hmib_history_retention_days'];

	expect($retention['method'])->toBe('drop_array');
	expect($retention['default'])->toBe('0');
	expect($retention['array'][0])->toBe('Never Purge');
	expect(array_keys($retention['array']))->toBe(array(0, 30, 90, 180, 365, 730));
});

it('describes auto purge as removing devices, not process history', function () {
	hmib_config_settings();

	expect($GLOBALS['settings']['hmib']['hmib_autopurge']['description'])->not->toContain('history');
});

it('shows the alerting status as one row of text, not as section headers', function () {
	hmib_config_settings();

	$fields = $GLOBALS['settings']['hmib'];
	$notes  = array_filter(array_keys($fields), fn ($name) => str_starts_with($name, 'hmib_alert_') && $fields[$name]['method'] === 'spacer');

	expect($fields['hmib_alert_status']['method'])->toBe('custom');
	expect($fields['hmib_alert_status']['friendly_name'])->toBe('thold is handling threshold alerts · Alarm Manager: delivering · maint: suppressing in maintenance windows');
	expect(array_values($notes))->toBe(array('hmib_alert_header'));
	expect($fields)->not->toHaveKey('hmib_alert_thold_list');
});

it('says how many Devices have hmib thresholds that notify no one', function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_notification_lists', true);
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM thold_data', '3');
	test_set_current_page('settings.php');

	hmib_config_settings();

	$note = $GLOBALS['settings']['hmib']['hmib_alert_note_thold_lists'];
	expect($note['method'])->toBe('custom');
	expect($note['friendly_name'])->toContain('notify no one');

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM thold_data', '0');
	$GLOBALS['settings'] = array();
	hmib_config_settings();
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_note_thold_lists');

	$GLOBALS['__test_disabled_plugins'] = array('thold');
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM thold_data', '3');
	$GLOBALS['settings'] = array();
	hmib_config_settings();
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_note_thold_lists');

	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_test_reset_db_mocks();
});

it('reads no thold tables outside the settings page', function () {
	$reads = array();
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_notification_lists', function ($table) use (&$reads) {
		$reads[] = $table;

		return true;
	});
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM thold_data', function ($sql) use (&$reads) {
		$reads[] = $sql;

		return '3';
	});

	// every Cacti process registers the settings, each collector worker too
	test_set_current_page('poller_hmib.php');
	hmib_config_settings();
	hmib_test_reset_db_mocks();

	expect($reads)->toBe(array());
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_note_thold_lists');
});
