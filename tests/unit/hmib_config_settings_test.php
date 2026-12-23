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

it('offers the thold notification lists, and warns while none is chosen', function () {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_notification_lists', true);
	hmib_test_mock_db('db_fetch_assoc', 'plugin_notification_lists', array(array('id' => '4', 'name' => 'Operators', 'enabled' => 'on', 'emails' => 'ops@example.invalid')));

	hmib_config_settings();

	$fields = $GLOBALS['settings']['hmib'];
	expect($fields['hmib_alert_thold_list']['method'])->toBe('drop_array');
	expect($fields['hmib_alert_thold_list']['array'])->toBe(array(0 => 'None', 4 => 'Operators'));
	expect($fields['hmib_alert_note_thold_list']['friendly_name'])->toContain('notify no one');

	$GLOBALS['__test_config'] = array('hmib_alert_thold_list' => '4');
	$GLOBALS['settings']      = array();
	hmib_config_settings();
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_note_thold_list');

	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['settings']                = array();
	hmib_config_settings();
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_thold_list');

	$GLOBALS['__test_disabled_plugins'] = array();
	hmib_test_reset_db_mocks();
});

it('warns when the chosen thold list cannot reach anyone', function (string $enabled, string $emails, bool $warns) {
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_notification_lists', true);
	hmib_test_mock_db('db_fetch_assoc', 'plugin_notification_lists', array(
		array('id' => '4', 'name' => 'Operators', 'enabled' => $enabled, 'emails' => $emails),
	));
	$GLOBALS['__test_config'] = array('hmib_alert_thold_list' => '4');

	hmib_config_settings();

	expect(isset($GLOBALS['settings']['hmib']['hmib_alert_note_thold_list']))->toBe($warns);

	$GLOBALS['__test_config'] = array();
	hmib_test_reset_db_mocks();
})->with(array(
	'usable'       => array('on', 'ops@example.invalid', false),
	'disabled'     => array('', 'ops@example.invalid', true),
	'no addresses' => array('on', '  ', true),
));

it('reads no thold lists outside the settings page, and still defaults the list to None', function () {
	$reads = array();
	hmib_test_reset_db_mocks();
	hmib_test_mock_db('db_table_exists', 'plugin_notification_lists', function ($table) use (&$reads) {
		$reads[] = $table;

		return true;
	});
	hmib_test_mock_db('db_fetch_assoc', 'plugin_notification_lists', function ($sql) use (&$reads) {
		$reads[] = $sql;

		return array(array('id' => '4', 'name' => 'Operators', 'enabled' => 'on', 'emails' => 'ops@example.invalid'));
	});

	// every Cacti process registers the settings, each collector worker too
	test_set_current_page('poller_hmib.php');
	hmib_config_settings();
	hmib_test_reset_db_mocks();

	$field = $GLOBALS['settings']['hmib']['hmib_alert_thold_list'];
	expect($reads)->toBe(array());
	expect($field['default'])->toBe('0');
	expect($field['array'])->toBe(array(0 => 'None'));
	expect($GLOBALS['settings']['hmib'])->not->toHaveKey('hmib_alert_note_thold_list');
});
