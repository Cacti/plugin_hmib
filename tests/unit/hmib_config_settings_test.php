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

it('shows only the Alerting header and its fields on the settings page, no status text', function () {
	test_set_current_page('settings.php');

	hmib_config_settings();

	$alerting = array_filter(array_keys($GLOBALS['settings']['hmib']), fn ($name) => str_starts_with($name, 'hmib_alert_'));

	expect(array_values($alerting))->toBe(array('hmib_alert_header', 'hmib_alert_email',
		'hmib_alert_cpu_warning', 'hmib_alert_cpu_critical', 'hmib_alert_memory_warning', 'hmib_alert_memory_critical',
		'hmib_alert_storage_warning', 'hmib_alert_storage_critical', 'hmib_alert_storage_ignore', 'hmib_alert_collection_failures',
		'hmib_alert_process_growth_percent', 'hmib_alert_process_growth_min_mb', 'hmib_alert_process_growth_period', 'hmib_alert_process_warmup',
		'hmib_alert_process_average', 'hmib_alert_process_missed', 'hmib_alert_process_clear'));
});

it('offers remote collection as one switch, off by default', function () {
	hmib_config_settings();
	$field = $GLOBALS['settings']['hmib']['hmib_remote_collection'];
	expect($field['method'])->toBe('checkbox');
	expect($field['default'])->toBe('');
	expect($field['friendly_name'])->toBe('Remote Data Collectors Collect Their Own Devices');
	expect($field['description'])->toBe('Each Remote Data Collector collects its own Devices, and keeps collecting and alerting through its own Alarm Manager when it cannot reach the main server. When unchecked, the main server collects every Device.');
});

it('starts the process memory settings with values their own filters accept', function () {
	hmib_config_settings();

	$defaults = array('growth_percent' => '20', 'growth_min_mb' => '50', 'growth_period' => '14d', 'warmup' => '24h', 'average' => '1d', 'missed' => '2', 'clear' => '90');

	foreach ($defaults as $name => $default) {
		$field = $GLOBALS['settings']['hmib']['hmib_alert_process_' . $name];

		expect($field['default'])->toBe($default);
		expect((string) filter_var($default, $field['filter'], $field['options']))->toBe($default);
	}
});

it('refuses a setting that is no duration or whole number', function () {
	expect(hmib_filter_duration(' 14d '))->toBe('14d');
	expect(hmib_filter_duration(''))->toBe('');
	expect(hmib_filter_duration('14'))->toBeFalse();
	expect(hmib_filter_whole_number('20'))->toBe('20');
	expect(hmib_filter_whole_number(''))->toBe('');
	expect(hmib_filter_whole_number('-1'))->toBeFalse();
	expect(hmib_filter_whole_number('2.5'))->toBeFalse();
	expect(hmib_filter_emails(' a@example.com , b@example.com'))->toBe('a@example.com,b@example.com');
	expect(hmib_filter_emails(' '))->toBe('');
	expect(hmib_filter_emails('a@example.com,'))->toBeFalse();
	expect(hmib_filter_emails('a@example.com,nobody'))->toBeFalse();
});
