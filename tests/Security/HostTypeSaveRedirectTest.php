<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The save action redirects to the OS type list after form_save() returns, so
 * every redirect form_save() sends must end the request; otherwise the list
 * redirect replaces it and the CSV import results page is never shown.
 * hmib_types.php dispatches at the top level and exits, so it is checked as
 * source.
 */

it('ends the request after every redirect form_save() sends', function () {
	$source = plugin_test_read_source('hmib_types.php');

	preg_match('/function form_save\(\): void \{.*?\n\}/s', $source, $body);

	expect($body)->not->toBe(array());

	$redirects = preg_match_all('/header\(\'Location: [^;]*\);/', $body[0]);
	$exits     = preg_match_all('/header\(\'Location: [^;]*\);\s*exit;/', $body[0]);

	expect($redirects)->toBeGreaterThan(0);
	expect($exits)->toBe($redirects);
});
