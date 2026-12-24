<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end test for the package source directories under templates/: a
 * browser that opens one is sent back instead of getting a directory listing.
 * See tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/e2e.php';

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(fn () => hmib_e2e_test_start($this, array()));

afterEach(fn () => hmib_e2e_test_end(array()));

it('redirects the package source directories', function (string $directory) {
	$response = hmib_e2e_http($GLOBALS['__hmib_e2e']['server'], 'GET', 'plugins/hmib/templates/' . $directory . '/index.php');

	expect($response['status'])->toBe(302);
	expect($response['headers']['location'] ?? array())->toBe(array('../index.php'));
	expect($response['body'])->toBe('');
})->with(array('scripts', 'resource', 'resource/script_server', 'thold'));
