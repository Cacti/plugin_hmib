<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The coverage tools: the per-test recorder (tests/support/coverage.php), and
 * tests/bin/merge-coverage.php and patch-coverage.php, which must not report as
 * not run a line that no test can run.
 */

it('maps a copied function to its first and last line in the real file', function () {
	hmib_test_define_function('poller_hmib.php', 'hmib_host_lock_renew', 'hmib_coverage_test_copy');

	$entry = end($GLOBALS['__hmib_function_map']);
	$lines = file(dirname(__DIR__, 2) . '/poller_hmib.php');

	expect($entry[0])->toBe('poller_hmib.php')
		->and($lines[$entry[1] - 1])->toStartWith('function hmib_host_lock_renew(')
		->and($lines[$entry[2] - 1])->toBe("}\n");
});

it('keeps only the lines of a copied function, under the real file', function () {
	// A seven-line function on lines 100 to 106, copied after a "<?php" line.
	$GLOBALS['__hmib_function_map']['/tmp/hmib-coverage-test-copy'] = array('poller_hmib.php', 100, 106);

	// What pcov reports for the copy: line 9 is the copy's own end of file.
	$kept = hmib_cov_lines(array(
		'/tmp/hmib-coverage-test-copy' => array(3 => 1, 4 => 1, 7 => -1, 9 => -1),
		'/plugin/poller_hmib.php'      => array(101 => -1, 200 => -1),
	), '/plugin/');

	unset($GLOBALS['__hmib_function_map']['/tmp/hmib-coverage-test-copy']);

	expect($kept)->toBe(array('poller_hmib.php' => array('lines' => array(101 => 1, 102 => 1, 105 => -1, 200 => -1))));
});

it('does not count the closing brace after exit as a line to cover', function () {
	$repo = sys_get_temp_dir() . '/hmib-coverage-test-' . bin2hex(random_bytes(4));
	$git  = 'git -C ' . escapeshellarg($repo) . ' -c user.name=test -c user.email=test@example.com ';

	mkdir($repo . '/dumps', 0700, true);
	file_put_contents($repo . '/probe_exit.php', "<?php\n");
	exec($git . 'init -q && ' . $git . 'add probe_exit.php && ' . $git . 'commit -qm base');
	file_put_contents($repo . '/probe_exit.php', "<?php\nfunction probe_exit() {\n\tprint 'x';\n\n\texit;\n}\n");
	exec($git . 'commit -qam change');

	// What pcov reports once the function ran: the brace after exit, line 6, as not run.
	file_put_contents($repo . '/dumps/probe.json', json_encode(array('probe_exit.php' => array('lines' => array(3 => 1, 5 => 1, 6 => -1)))));

	// Both, as the workflow runs them: the second reads the Clover file of the first.
	$run = 'cd ' . escapeshellarg($repo) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin') . '/';
	exec($run . 'merge-coverage.php dumps HEAD~1 --clover=merged.xml 2>&1', $merge, $merge_status);
	exec($run . 'patch-coverage.php merged.xml HEAD~1 100 2>&1', $patch, $patch_status);
	exec('rm -rf ' . escapeshellarg($repo));

	expect(implode("\n", $merge))->toContain('executable    2  covered    2')
		->and($merge_status)->toBe(0)
		->and(implode("\n", $patch))->toBe('Patch coverage: 100.00% (2/2 lines)')
		->and($patch_status)->toBe(0);
});
