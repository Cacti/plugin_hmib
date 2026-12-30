<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The OS type list sorts on the columns of a shift-click multi-column sort,
 * which Cacti core keeps in $_SESSION['sort_data'], and only on the columns
 * the list shows, as those reach the ORDER BY.
 */

// Cacti core's page key for the sort it keeps in $_SESSION['sort_data'];
// the same stub as tests/security/summary_order_by_test.php, which may define it first.
if (!function_exists('get_order_string_page')) {
	function get_order_string_page($increment = true) {
		return '0_hmib';
	}
}

if (!function_exists('set_request_var')) {
	function set_request_var($name, $value) {
	}
}

beforeAll(function () {
	hmib_test_define_function('hmib_types.php', 'hmib_host_type_sort_columns');
	hmib_test_define_function('hmib_types.php', 'hmib_get_host_types');
});

beforeEach(function () {
	hmib_test_reset_db_mocks();
	$_SESSION = array();

	hmib_test_mock_db('db_fetch_assoc', 'FROM plugin_hmib_hrSystemTypes', function ($sql) {
		$GLOBALS['__host_type_sql'] = $sql;

		return array();
	});
});

/** The ORDER BY of the OS type list query. */
function hmib_test_host_type_order(): string {
	$sql_where = '';

	hmib_get_host_types($sql_where, 30, false);

	preg_match('/ORDER BY [^\n]*/', $GLOBALS['__host_type_sql'], $order);

	return trim($order[0]);
}

it('sorts on every column of a multi-column sort, in click order', function () {
	$_SESSION['sort_data'][get_order_string_page(false)] = array('totals' => 'DESC', 'name' => 'ASC');

	expect(hmib_test_host_type_order())->toBe('ORDER BY `totals` DESC, `name` ASC');
});

it('drops the parts of a multi-column sort the list does not show', function () {
	$_SESSION['sort_data'][get_order_string_page(false)] = array('version' => 'desc', 'id; DROP TABLE host' => 'ASC', 'sysDescrMatch' => 'sideways');

	expect(hmib_test_host_type_order())->toBe('ORDER BY `version` DESC, `sysDescrMatch` ASC');
});

it('falls back to the name when the kept sort has only a column the list does not show', function () {
	$_SESSION['sort_data'][get_order_string_page(false)] = array('nosuchcolumn' => 'DESC');

	expect(hmib_test_host_type_order())->toBe('ORDER BY `name` ASC');
});

it('sorts on the single column when there is no multi-column sort', function () {
	expect(hmib_test_host_type_order())->toBe('ORDER BY `name` ASC');
});

it('registers the columns it sorts on with core', function () {
	expect(plugin_test_read_source('hmib_types.php'))->toContain("validate_store_request_vars(\$filters, 'sess_hmib_ht', hmib_host_type_sort_columns());");
});
