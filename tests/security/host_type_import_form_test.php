<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The import page drew a form without an id, which core's form_end() script
 * then looked up as $('#'), a JavaScript error. It is now core's form_start()
 * with an id and multipart encoding, and the save button ends it without
 * core's ajax submit, which would not send the file.
 * hmib_types.php dispatches at the top level and cannot be included, so the
 * function is checked as source.
 */

function hmib_test_import_page(): string {
	preg_match('/function hmib_host_type_import\(\): void \{.*?\n\}/s', plugin_test_read_source('hmib_types.php'), $body);

	return $body[0] ?? '';
}

it('starts the import form with core\'s form_start(), an id and multipart encoding', function () {
	$page = hmib_test_import_page();

	expect($page)->not->toBe('');
	expect($page)->toMatch("/form_start\\('hmib_types\\.php', '[a-z_]+', true\\);/");
	expect(stripos($page, '<form'))->toBe(false);
});

it('ends the import form without core\'s ajax submit', function () {
	$page = hmib_test_import_page();

	expect($page)->toMatch("/form_save_button\\([^;]*, false\\);/");
	expect($page)->not->toContain("form_save_button('return', 'import');");
});

it('keeps the file field and the hidden import flag inside the form', function () {
	$page = hmib_test_import_page();

	$start = strpos($page, 'form_start(');
	$end   = strpos($page, 'form_save_button(');

	expect(strpos($page, "name='import_file'"))->toBeGreaterThan($start);
	expect(strpos($page, "form_hidden_box('save_component_import'"))->toBeGreaterThan($start);
	expect($end)->toBeGreaterThan(strpos($page, "form_hidden_box('save_component_import'"));
});
