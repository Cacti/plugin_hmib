<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Storage sizes. hrStorageSize and hrStorageUsed count allocation units of
 * hrStorageAllocationUnits bytes: the Storage tab, its sort and its search
 * read them in MB as count * units / 1048576. The Fleet Dashboard's Storage
 * card counts the volumes only, not the RAM, swap, buffers and cache an agent
 * also lists in hrStorage.
 *
 * The SQL runs on SQLite here (an in-memory copy of the columns it reads);
 * tests/integration/search_db_test.php runs the search fields on MariaDB.
 */

// Cacti core's page key for the sort it keeps in $_SESSION['sort_data'], and its
// request setter; the same stubs as tests/security/host_type_order_by_test.php.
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
	hmib_test_define_function('hmib.php', 'hmib_summary_order_by');
	hmib_test_define_function('hmib.php', 'hmib_storage_legacy_sort');

	require_once __DIR__ . '/../../includes/permissions.php';
	require_once __DIR__ . '/../../includes/summary.php';
	require_once __DIR__ . '/../../includes/search.php';
});

beforeEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config'] = array('auth_method' => '0');

	hmib_allowed_hosts(true);
});

afterEach(function () {
	hmib_test_reset_db_mocks();

	$GLOBALS['__test_config'] = array();

	hmib_allowed_hosts(true);
});

/**
 * An in-memory SQLite database with the hrStorage and hrSystem columns the
 * Storage queries read, and the hrStorage rows of a Net-SNMP Linux Device. The
 * counts are REAL, so that SQLite divides them as MariaDB does.
 *
 * @return PDO The database.
 */
function hmib_storage_sizes_db(): PDO {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE plugin_hmib_hrStorage (host_id INTEGER, idx INTEGER, type INTEGER, description TEXT, allocationUnits REAL, size REAL, used REAL)');
	$pdo->exec('CREATE TABLE plugin_hmib_hrSystem (host_id INTEGER, host_type INTEGER, host_status INTEGER)');
	$pdo->exec('INSERT INTO plugin_hmib_hrSystem VALUES (1, 301, 3)');

	$rows = array(
		// RAM, swap and the memory rows Net-SNMP lists in hrStorage
		array(1, 'Physical memory', 12, 1024, 8000000, 4000000),
		array(3, 'Virtual memory', 13, 1024, 10000000, 4500000),
		array(6, 'Memory buffers', 11, 1024, 8000000, 100000),
		array(7, 'Cached memory', 11, 1024, 2000000, 2000000),
		array(8, 'Shared memory', 11, 1024, 50000, 10000),
		array(10, 'Swap space', 13, 1024, 2000000, 500000),
		// the volumes: / of 4 KB units (55,256 MB used), /boot of 1 KB units, an NTFS volume
		array(31, '/', 14, 4096, 25000000, 14145536),
		array(32, '/boot', 14, 1024, 1048576, 262144),
		array(40, 'D:', 51, 4096, 2621440, 1310720),
		// a mounted ISO, always full, is not a volume either
		array(41, '/media/cdrom', 38, 2048, 300000, 300000),
	);

	$insert = $pdo->prepare('INSERT INTO plugin_hmib_hrStorage VALUES (1, ?, ?, ?, ?, ?, ?)');

	foreach ($rows as $row) {
		list($index, $description, $type, $units, $size, $used) = $row;

		$insert->execute(array($index, $type, $description, $units, $size, $used));
	}

	return $pdo;
}

it('searches the Storage tab on used and total MB of the allocation units', function () {
	$pdo    = hmib_storage_sizes_db();
	$fields = hmib_search_fields('storage');

	$mb = function (string $field, string $volume) use ($pdo, $fields): float {
		$query = $pdo->prepare('SELECT ' . $fields[$field]['columns'][0] . ' FROM plugin_hmib_hrStorage AS hrsto WHERE hrsto.description = ?');
		$query->execute(array($volume));

		return (float) $query->fetchColumn();
	};

	expect($mb('used', '/'))->toEqual(55256.0);
	expect($mb('size', '/'))->toEqual(97656.25);
	expect($mb('used', '/boot'))->toEqual(256.0);
	expect($mb('size', '/boot'))->toEqual(1024.0);
});

it('shows and sorts the Storage tab in MB of the allocation units, and labels the allocation unit in bytes', function () {
	$source = plugin_test_read_source('hmib.php');

	if (!preg_match('/^function hmib_storage\(\).*?^}\n/ms', $source, $match)) {
		throw new RuntimeException('Unable to locate hmib_storage() in hmib.php');
	}

	$view = $match[0];

	// Matched with any spacing and indentation: the code, not its layout, is checked.
	expect($view)->toMatch('/hrsto\.used\s*\*\s*hrsto\.allocationUnits\s+AS\s+used_bytes\s*,\s*hrsto\.size\s*\*\s*hrsto\.allocationUnits\s+AS\s+size_bytes/');
	expect($view)->toMatch("/'percent',\s*'used_bytes',\s*'size_bytes',\s*'allocationUnits'\s*\],\s*'hrsto\.description'\s*\)/");
	expect($view)->toMatch("/'used_bytes'\s*=>\s*\[\s*'display'\s*=>\s*__\(\s*'Used \(MB\)',\s*'hmib'\s*\)/");
	expect($view)->toMatch("/'size_bytes'\s*=>\s*\[\s*'display'\s*=>\s*__\(\s*'Total \(MB\)',\s*'hmib'\s*\)/");
	expect($view)->toMatch("/number_format_i18n\(\s*\\\$row\['used_bytes'\]\s*\/\s*1048576\s*,\s*0\s*\)/");
	expect($view)->toMatch("/number_format_i18n\(\s*\\\$row\['size_bytes'\]\s*\/\s*1048576\s*,\s*0\s*\)/");
	expect($view)->toMatch("/__\(\s*'Alloc \(Bytes\)',\s*'hmib'\s*\)/");
	expect($view)->not->toMatch('/\/\s*1024\s*,\s*0\s*\)/');
	expect($view)->not->toMatch("/__\(\s*'Alloc \(KB\)'/");

	// The SELECT of the view gives the bytes the cells print.
	$pdo   = hmib_storage_sizes_db();
	$bytes = $pdo->query("SELECT hrsto.used * hrsto.allocationUnits AS used_bytes, hrsto.size * hrsto.allocationUnits AS size_bytes FROM plugin_hmib_hrStorage AS hrsto WHERE hrsto.description = '/'")->fetch(PDO::FETCH_ASSOC);

	expect(number_format_i18n($bytes['used_bytes'] / 1048576, 0))->toBe('55,256');
	expect(number_format_i18n($bytes['size_bytes'] / 1048576, 0))->toBe('97,656');
});

it('counts only the volumes on the Fleet Storage card, not RAM, swap, buffers or cache', function () {
	$pdo = hmib_storage_sizes_db();

	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrStorage', function ($sql, $params) use ($pdo) {
		$query = $pdo->prepare($sql);
		$query->execute($params);

		return $query->fetch(PDO::FETCH_ASSOC);
	});

	$stats = hmib_summary_storage_stats(301);

	// /, /boot and D: only
	expect((int) $stats['volumes'])->toBe(3);
	expect((float) $stats['totalBytes'])->toEqual(25000000.0 * 4096 + 1048576 * 1024 + 2621440 * 4096);
	expect((float) $stats['usedBytes'])->toEqual(14145536.0 * 4096 + 262144 * 1024 + 1310720 * 4096);
	expect(round((float) $stats['maxPct'], 2))->toEqual(56.58);
	expect(round((float) $stats['minPct'], 2))->toEqual(25.0);

	// the card body needs Devices in scope
	hmib_test_mock_db('db_fetch_row_prepared', 'FROM plugin_hmib_hrSystem AS hrs', array('devices' => '1', 'up' => '1', 'recovering' => '0', 'down' => '0', 'disabled' => '0'));

	expect(hmib_summary_card_body('storage', 301))->toContain('<th>Volumes</th><td>3</td>');
});

it('takes the same rows for a volume in SQL as hmib_storage_candidates()', function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->exec('CREATE TABLE t (type INTEGER)');

	$insert = $pdo->prepare('INSERT INTO t VALUES (?)');

	for ($type = 0; $type <= 60; $type++) {
		$insert->execute(array($type));
	}

	$sql = array_map('intval', $pdo->query('SELECT type FROM t WHERE ' . hmib_storage_volume_sql('type') . ' ORDER BY type')->fetchAll(PDO::FETCH_COLUMN));

	$rows = array_map(fn (int $type): array => array('type' => $type, 'description' => 'v' . $type, 'size' => 1), range(0, 60));
	$php  = array_map(fn (array $row): int => $row['type'], hmib_storage_candidates($rows, null));

	expect($sql)->toBe($php);
	expect($php)->toContain(14)->toContain(51)->not->toContain(12)->not->toContain(13)->not->toContain(11)->not->toContain(38)->not->toContain(39);
});

it('keeps a Storage sort stored under the old used and size columns', function (string $old, string $new) {
	$saved = $_SESSION ?? array();
	$_SESSION = array('sess_hmib_st_sort_column' => $old, 'sess_hmib_st_sort_direction' => 'ASC');

	try {
		hmib_storage_legacy_sort();

		expect($_SESSION['sess_hmib_st_sort_column'])->toBe($new);
		expect(hmib_summary_order_by('st', array('hrsto.description', 'percent', 'used_bytes', 'size_bytes'), 'hrsto.description'))->toBe('ORDER BY ' . $new . ' ASC');
	} finally {
		$_SESSION = $saved;
	}
})->with(array(
	'used' => array('used', 'used_bytes'),
	'size' => array('size', 'size_bytes'),
));

it('keeps a shift-click Storage sort on the old columns, in its order', function () {
	$saved = $_SESSION ?? array();
	$_SESSION = array('sort_data' => array(get_order_string_page(false) => array('size' => 'DESC', 'hrsto.description' => 'ASC', 'used' => 'ASC')));

	try {
		hmib_storage_legacy_sort();

		expect(hmib_summary_order_by('st', array('hrsto.description', 'used_bytes', 'size_bytes'), 'hrsto.description'))->toBe('ORDER BY size_bytes DESC, hrsto.description ASC, used_bytes ASC');
	} finally {
		$_SESSION = $saved;
	}
});

it('renames the old sort columns before the Storage tab builds its ORDER BY', function () {
	$source = plugin_test_read_source('hmib.php');

	expect(preg_match('/^function hmib_storage\(\).*?^}\n/ms', $source, $match))->toBe(1);
	expect($match[0])->toMatch("/hmib_storage_legacy_sort\(\);\s*\\\$sql_order\s*=\s*hmib_summary_order_by\(\s*'st'/");
});
