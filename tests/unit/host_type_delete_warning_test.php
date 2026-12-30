<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A watch rule for one OS type matches no Device once that type is deleted
 * (hmib_watch_rules_for_host() asks for host_type_id 0 or the Device's type),
 * so it stops raising alarms without a word. The delete confirmation of OS
 * types names those rules.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/types.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
});

it('reads the watch rules of the types to delete, with the ids bound', function () {
	$query = null;

	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$query) {
		$query = array($sql, $params);

		return strpos($sql, 'FROM plugin_hmib_watch') !== false;
	}, array(array('id' => '1', 'name' => 'sshd', 'enabled' => 'on', 'host_type_id' => '18')));

	$rules = hmib_host_type_watch_rules(array('18', '20', '18'));

	expect($rules)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $query[0]))->toContain('WHERE host_type_id IN (?, ?)');
	expect($query[1])->toBe(array(18, 20));
});

it('reads nothing when no type is chosen', function () {
	$asked = false;

	hmib_test_mock_db('db_fetch_assoc_prepared', function () use (&$asked) {
		$asked = true;

		return true;
	}, array());

	expect(hmib_host_type_watch_rules(array()))->toBe(array());
	expect(hmib_host_type_watch_rules(array('0')))->toBe(array());
	expect($asked)->toBe(false);
});

it('gives no rules when they cannot be read', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_watch', false);

	expect(hmib_host_type_watch_rules(array(18)))->toBe(array());
});

it('names each rule, escaped, and says which are disabled', function () {
	$html = hmib_host_type_delete_warning(array(
		array('id' => '1', 'name' => 'sshd', 'enabled' => 'on', 'host_type_id' => '18'),
		array('id' => '2', 'name' => '<b>cron</b>', 'enabled' => '', 'host_type_id' => '18'),
	));

	expect($html)->toContain('<li>sshd</li>');
	expect($html)->toContain('<li>&lt;b&gt;cron&lt;/b&gt; (disabled)</li>');
	expect($html)->not->toContain('<b>cron</b>');
	expect($html)->toContain('match no Device');
});

it('says nothing when no rule uses the types', function () {
	expect(hmib_host_type_delete_warning(array()))->toBe('');
});

it('shows the warning in the delete confirmation', function () {
	$source = plugin_test_read_source('hmib_types.php');

	preg_match('/function form_actions\(\): void \{.*?\n\}/s', $source, $body);

	expect($body)->not->toBe(array());

	preg_match("/drp_action'\) == '1'\) \{ \/\/ delete\s*print .*?\\\$save_html/s", $body[0], $delete);

	expect($delete)->not->toBe(array());
	expect($delete[0])->toContain('hmib_host_type_delete_warning(hmib_host_type_watch_rules($host_types_array))');
});
