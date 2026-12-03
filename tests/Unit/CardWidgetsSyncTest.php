<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * css/card-widgets.css is a verbatim copy of Cacti core's
 * include/css/card-widgets.css.  It is loaded only when the running core does
 * not ship the file.  The pinned hash is the core file as of Cacti/cacti#9095;
 * re-sync the file and update the hash together.
 */

test('the bundled card widget stylesheet is the pinned copy of the core file', function () {
	$file = dirname(__DIR__, 2) . '/css/card-widgets.css';

	expect(is_file($file))->toBeTrue()
		->and(hash_file('sha256', $file))->toBe('18635665d6d3a55fdbbda8c027a70be37ef2f44268e95f596b2e0536bbb91bf6');
});

test('the bundled card widget stylesheet carries the sparkline rules', function (string $selector) {
	$css = file_get_contents(dirname(__DIR__, 2) . '/css/card-widgets.css');

	expect(preg_match('/' . preg_quote($selector, '/') . '(?![A-Za-z-])/', $css))->toBe(1);
})->with([
	'.ccSpark', '.ccSpark--empty', '.ccSparkSvg', '.ccSparkLine',
	'.ccSparkLine--none', '.ccSparkLine--up', '.ccSparkLine--warn', '.ccSparkLine--down',
	'.ccSparkArea--none', '.ccSparkArea--up', '.ccSparkArea--warn', '.ccSparkArea--down',
]);

test('the bundled copy is loaded only when core does not ship the stylesheet', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/hmib.php');

	expect($source)->toContain("file_exists(\$config['base_path'] . '/include/css/card-widgets.css')")
		->and(substr_count($source, "get_md5_include_css('plugins/hmib/css/card-widgets.css')"))->toBe(1);
});
