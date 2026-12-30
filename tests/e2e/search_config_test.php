<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The query builder gets each text as it was entered. Cacti's html_escape()
 * leaves an HTML entity as it is, and the stub of the unit tests does not, so
 * this runs on real pages.
 */

require_once __DIR__ . '/../support/e2e.php';

const HMIB_E2E_CONFIG_TABLES = array('plugin_hmib_searches', 'settings_user');

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(function () {
	hmib_e2e_test_start($this, HMIB_E2E_CONFIG_TABLES, true);
});

afterEach(fn () => hmib_e2e_test_end(HMIB_E2E_CONFIG_TABLES));

it('gives the query builder a text with HTML characters as it was entered', function (string $text) {
	$query = json_encode(array('version' => 1, 'conditions' => array(array('join' => 'AND', 'negative' => false, 'field' => 'process', 'operator' => 'contains', 'value' => $text))));

	hmib_test_sql("INSERT INTO plugin_hmib_searches (user_id, view, name, query, is_global) VALUES (0, 'running', ?, ?, 'on')", array($text, $query));

	$page = hmib_e2e_get($GLOBALS['__hmib_e2e'], 'hmib.php?action=running&header=false&query=' . rawurlencode($query));

	hmib_e2e_assert_clean($page);

	$config = hmib_e2e_search($page);

	expect($config)->toBeArray();
	expect($config['query']['conditions'][0]['value'])->toBe($text);
	expect(array_column($config['saved'], 'name'))->toBe(array($text));

	$id = array_key_first($config['saved']);
	expect(preg_match("/<option value='$id' selected>([^<]*)<\/option>/", $page['body'], $match))->toBe(1);
	expect(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($text);
})->with(array(
	'quote entity'      => array('a &quot; b'),
	'ampersand entity'  => array('a &amp; b'),
	'apostrophe entity' => array('a &#39; b'),
	'plain characters'  => array('a " & \' < b'),
));
