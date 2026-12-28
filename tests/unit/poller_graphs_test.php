<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the graph automation in poller_graphs.php.
 *
 * The script chdir()s, includes cli_check.php and exits at the top level, so
 * it cannot be included. The functions under test are cut out of the source
 * and defined here, with the helpers they call replaced by recorders.
 *
 * The Test Data Source gate (test_data_sources()) mirrors Cacti's own
 * create_save_graph(): a Graph Template with 'Test Data Source' enabled must
 * not be graphed on a device whose data source returns no valid data.
 */

if (!function_exists('debug')) {
	function debug($message) {
		$GLOBALS['__debug_out'][] = (string) $message;
	}
}

if (!function_exists('cacti_escapeshellcmd')) {
	function cacti_escapeshellcmd($string) {
		return escapeshellcmd($string);
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string, $quote = true) {
		return escapeshellarg($string);
	}
}

if (!function_exists('exec_with_timeout')) {
	function exec_with_timeout($cmd, &$output, &$return_code, $timeout = 5) {
		$GLOBALS['__exec_count']++;
		$GLOBALS['__exec_commands'][] = $cmd;
		$output      = array('Graph Added');
		$return_code = 0;
	}
}

if (!function_exists('test_data_sources')) {
	function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = array()) {
		$GLOBALS['__graph_calls'][] = array('gt', $host_id, $graph_template_id);
		$GLOBALS['__tds_args'][]    = array($graph_template_id, $host_id, $snmp_query_id, $snmp_index);

		return $GLOBALS['__tds_return'];
	}
}

if (!function_exists('add_host_dq_graphs')) {
	function add_host_dq_graphs($host_id, $dq, $field = '', $regex = '', $include = true) {
		$GLOBALS['__graph_calls'][] = array_merge(array('dq', $host_id, $dq), $regex !== '' && $field === 'appName' ? array($field, $regex) : array());
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../includes/thresholds.php';
	require_once __DIR__ . '/../../includes/thold.php';
	require_once __DIR__ . '/../../setup.php';

	hmib_test_define_function('poller_graphs.php', 'add_watch_graphs');
	hmib_test_define_function('poller_graphs.php', 'add_host_based_graphs');
	hmib_test_define_function('poller_graphs.php', 'add_summary_graphs');
	hmib_test_define_function('poller_graphs.php', 'hmib_gt_graph');
	hmib_test_define_function('poller_graphs.php', 'hmib_dq_graphs');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_disabled_plugins'] = array('thold');
	$GLOBALS['__graph_calls'] = array();
	$GLOBALS['__tds_args']    = array();
	$GLOBALS['__debug_out']   = array();
	$GLOBALS['__tds_return']  = true;
	$GLOBALS['__exec_count']  = 0;

	$GLOBALS['__exec_commands'] = array();

	// The summary device code starts a PHP binary; `true` accepts the arguments and does nothing.
	$GLOBALS['__test_config'] = array('path_php_binary' => 'true');

	hmib_test_mock_db('db_fetch_assoc', 'plugin_hmib_hrSystem', array(
		array('host_id' => '9', 'description' => 'host nine'),
	));
});

function hmib_test_templates($users, $procs) {
	hmib_test_mock_db('db_fetch_cell', "hash='e8462bbe094e4e9e814d4e681671ea82'", $users);
	hmib_test_mock_db('db_fetch_cell', "hash='62205afbd4066e5c4700338841e3901e'", $procs);
}

it('adds the users and processes graph templates for a device', function () {
	hmib_test_templates('11', '12');

	add_host_based_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('gt', 9, 11), array('gt', 9, 12)));
});

it('does not add the processes graph when only the users template exists', function () {
	hmib_test_templates('11', false);

	add_host_based_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('gt', 9, 11)));
});

it('adds the processes graph when only the processes template exists', function () {
	hmib_test_templates(false, '12');

	add_host_based_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('gt', 9, 12)));
});

it('adds the disk and processor data query graphs when those queries exist', function () {
	hmib_test_templates(false, false);
	hmib_test_mock_db('db_fetch_cell', "hash='0d1ab53fe37487a5d0b9e1d3ee8c1d0d'", '21');
	hmib_test_mock_db('db_fetch_cell', "hash='9343eab1f4d88b0e61ffc9d020f35414'", '22');

	add_host_based_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('dq', '9', '22'), array('dq', '9', '21')));
});

it('creates the thresholds of each device after its graphs, in thold mode', function () {
	hmib_test_templates('11', false);
	$GLOBALS['__test_disabled_plugins'] = array();

	hmib_test_mock_db('db_table_exists', 'thold_template', true);
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM data_local', function () {
		$GLOBALS['__graph_calls'][] = array('thold');

		return array();
	});

	add_host_based_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('gt', 9, 11), array('thold')));
});

it('skips a device graph template when its Test Data Source check fails', function () {
	$GLOBALS['__tds_return'] = false;

	hmib_gt_graph(9, 11);

	expect($GLOBALS['__tds_args'])->toBe(array(array(11, 9, 0, '')));
	expect($GLOBALS['__exec_count'])->toBe(0);
	expect(implode(' ', $GLOBALS['__debug_out']))->toContain('Skipping Graph Template');
});

it('creates a device graph template when its Test Data Source check passes', function () {
	$GLOBALS['__tds_return'] = true;

	hmib_gt_graph(9, 11);

	expect($GLOBALS['__tds_args'])->toBe(array(array(11, 9, 0, '')));
	expect($GLOBALS['__exec_count'])->toBe(1);
});

it('skips a data query graph when its Test Data Source check fails', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', array(
		array('field_value' => 'disk one', 'snmp_index' => '7'),
	));

	$GLOBALS['__tds_return'] = false;

	hmib_dq_graphs(9, 3, 11, 5, 'hrStorageDescr');

	expect($GLOBALS['__tds_args'])->toBe(array(array(11, 9, 3, '7')));
	expect(implode(' ', $GLOBALS['__debug_out']))->toContain('Skipping Data Query Graph');
});

it('skips a summary template graph when its Test Data Source check fails', function () {
	$GLOBALS['__tds_return'] = false;

	// No data-query graphs; one directly-assigned host_graph template.
	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'FROM host_graph') !== false;
	}, array(
		array('graph_template_id' => 11),
	));

	add_summary_graphs(42, 5);

	expect($GLOBALS['__tds_args'])->toBe(array(array(11, 42, 0, '')));
	expect($GLOBALS['__exec_count'])->toBe(0);
	expect(implode(' ', $GLOBALS['__debug_out']))->toContain('Skipping Graph Template');
});

it('builds the summary graphs for the device it just created', function () {
	$queries = array();

	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM host', '42');
	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$queries) {
		$queries[] = array($sql, $params);

		return false;
	}, array());

	add_summary_graphs(0, 5);

	$data_query_lookup = array_values(array_filter($queries, function ($query) {
		return strpos($query[0], 'FROM host_snmp_query') !== false;
	}));

	expect($data_query_lookup)->toHaveCount(1);
	expect($data_query_lookup[0][1])->toBe(array(42));
});

it('keeps the existing summary device when there is one', function () {
	$queries = array();

	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) use (&$queries) {
		$queries[] = array($sql, $params);

		return false;
	}, array());

	add_summary_graphs(7, 5);

	expect($queries[0][1])->toBe(array(7));
});

it('quotes every id it passes to add_graphs.php for a device graph template', function () {
	hmib_gt_graph(9, 11);

	expect($GLOBALS['__exec_commands'])->toHaveCount(1);
	expect($GLOBALS['__exec_commands'][0])->toEndWith("/cli/add_graphs.php --graph-template-id='11' --graph-type=cg --host-id='9'");
});

it('quotes every id it passes to add_graphs.php for a summary template graph', function () {
	hmib_test_mock_db('db_fetch_assoc_prepared', function ($sql, $params) {
		return strpos($sql, 'FROM host_graph') !== false;
	}, array(
		array('graph_template_id' => '11'),
	));

	ob_start();
	add_summary_graphs(42, 5);
	ob_end_clean();

	expect($GLOBALS['__exec_commands'])->toHaveCount(1);
	expect($GLOBALS['__exec_commands'][0])->toEndWith("/cli/add_graphs.php --graph-template-id='11' --graph-type=cg --host-id='42'");
});

it('passes a data query value with shell characters to add_graphs.php as one argument', function () {
	// A stand-in PHP binary that writes out the arguments the shell gave it.
	$dir    = sys_get_temp_dir() . '/hmib-args-' . bin2hex(random_bytes(6));
	$script = $dir . '/php';
	$value  = "disk 'one'; touch " . $dir . '/ran; echo $(id) `id`';

	mkdir($dir, 0700);
	file_put_contents($script, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($dir . '/args') . "\nprintf 'Graph Added'\n");
	chmod($script, 0700);

	$GLOBALS['__test_config']['path_php_binary'] = $script;

	hmib_test_mock_db('db_fetch_assoc_prepared', 'host_snmp_cache', array(
		array('field_value' => $value, 'snmp_index' => '7'),
	));

	try {
		ob_start();
		hmib_dq_graphs(9, 3, 11, 5, 'hrStorageDescr');
		$out = ob_get_clean();

		$args = file($dir . '/args', FILE_IGNORE_NEW_LINES);
		$ran  = file_exists($dir . '/ran');
	} finally {
		foreach (array('args', 'ran', 'php') as $file) {
			if (is_file($dir . '/' . $file)) {
				unlink($dir . '/' . $file);
			}
		}

		rmdir($dir);
	}

	expect($args)->toBe(array('-q', $GLOBALS['config']['base_path'] . '/cli/add_graphs.php', '--graph-template-id=11', '--graph-type=ds',
		'--snmp-query-type-id=5', '--host-id=9', '--snmp-query-id=3', '--snmp-field=hrStorageDescr', '--snmp-value=' . $value));
	expect($ran)->toBeFalse();
	expect($out)->toContain('NOTE: Adding item');
});

afterEach(function () {
	$GLOBALS['__test_config']           = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

/** Rules with a graph, the processes that run, and the graphs there are. */
function hmib_test_watch_graph_mocks(array $rules, array $running, array $graphs, $query = '31') {
	hmib_test_mock_db('db_fetch_cell', "hash='fbe8833aa1f246bdc868e0a6d524e209'", $query);
	hmib_test_mock_db('db_fetch_assoc', 'FROM plugin_hmib_watch', $rules);
	hmib_test_mock_db('db_fetch_assoc', 'FROM plugin_hmib_hrSWRun', $running);
	hmib_test_mock_db('db_fetch_cell_prepared', 'FROM snmp_query_graph', '3');
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM graph_local', $graphs);
}

function hmib_test_graph_rule(array $extra): array {
	return $extra + array('id' => '1', 'name' => 'nginx', 'match_type' => 'exact', 'host_id' => '0', 'host_type_id' => '0');
}

it('graphs the running processes of the rules that ask for it', function () {
	hmib_test_watch_graph_mocks(array(
		hmib_test_graph_rule(array()),
		hmib_test_graph_rule(array('name' => 'php*', 'match_type' => 'wildcard', 'host_id' => '9')),
		hmib_test_graph_rule(array('name' => 'sshd', 'host_type_id' => '4')),
	), array(
		array('host_id' => '9', 'host_type' => '3', 'name' => 'nginx'),
		array('host_id' => '9', 'host_type' => '3', 'name' => 'php-fpm8.4'),
		array('host_id' => '9', 'host_type' => '3', 'name' => 'sshd'),
		array('host_id' => '10', 'host_type' => '4', 'name' => 'php-fpm8.4'),
		array('host_id' => '10', 'host_type' => '4', 'name' => 'sshd'),
	), array());

	add_watch_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(
		array('dq', 9, 31, 'appName', '\A(?:nginx|php\-fpm8\.4)\z'),
		array('dq', 10, 31, 'appName', '\A(?:sshd)\z'),
	));
});

it('leaves processes alone that have all their graphs', function () {
	hmib_test_watch_graph_mocks(array(hmib_test_graph_rule(array('name' => '*', 'match_type' => 'wildcard'))), array(
		array('host_id' => '9', 'host_type' => '3', 'name' => 'nginx'),
		array('host_id' => '9', 'host_type' => '3', 'name' => 'sshd'),
	), array(array('snmp_index' => 'nginx', 'graphs' => '3'), array('snmp_index' => 'sshd', 'graphs' => '2')));

	add_watch_graphs();

	expect($GLOBALS['__graph_calls'])->toBe(array(array('dq', 9, 31, 'appName', '\A(?:sshd)\z')));
});

it('says that the data query is missing only when a rule needs it', function () {
	hmib_test_watch_graph_mocks(array(), array(), array(), false);
	$GLOBALS['__test_cacti_log'] = array();
	add_watch_graphs();
	expect($GLOBALS['__test_cacti_log'])->toBe(array());

	hmib_test_watch_graph_mocks(array(hmib_test_graph_rule(array())), array(array('host_id' => '9', 'host_type' => '3', 'name' => 'nginx')), array(), false);
	add_watch_graphs();
	expect(implode(' ', $GLOBALS['__test_cacti_log']))->toContain('Host_Mib_Device_Level_Application_Stats.xml.gz');
	expect($GLOBALS['__graph_calls'])->toBe(array());
});
