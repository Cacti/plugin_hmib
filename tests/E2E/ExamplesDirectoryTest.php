<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end test for the examples/ directory: a browser that opens it is sent
 * back to the plugin instead of getting a directory listing. See
 * tests/support/e2e.php.
 */

require_once __DIR__ . '/../support/e2e.php';

beforeAll(fn () => hmib_e2e_suite_open());

afterAll(fn () => hmib_e2e_suite_close());

beforeEach(fn () => hmib_e2e_test_start($this, array()));

afterEach(fn () => hmib_e2e_test_end(array()));

it('redirects the examples directory to the plugin', function () {
	$response = hmib_e2e_http($GLOBALS['__hmib_e2e']['server'], 'GET', 'plugins/hmib/examples/index.php');

	expect($response['status'])->toBe(302);
	expect($response['headers']['location'] ?? array())->toBe(array('../index.php'));
	expect($response['body'])->toBe('');
});
