<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Row builders for the end-to-end tests. Each one inserts a single row with
 * bound values into the Cacti database the tests run against; tests snapshot
 * and restore the tables they touch (see tests/support/db.php).
 *
 * This file only declares functions and does nothing when a web server
 * executes it.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

require_once __DIR__ . '/db.php';

/**
 * Cacti device.
 *
 * @param int    $id          Device id.
 * @param string $description Device description.
 * @param int    $status      Cacti status: 1 down, 2 recovering, 3 up.
 *
 * @return void
 */
function hmib_fx_host($id, $description, $status = 3) {
	hmib_test_sql('INSERT INTO host (id, description, hostname, status, snmp_version) VALUES (?, ?, ?, ?, 2)', array($id, $description, 'host' . $id . '.example.net', $status));
}

/**
 * Cacti site with the given Devices in it.
 *
 * @param int    $id    Site id.
 * @param string $name  Site name.
 * @param int[]  $hosts Device ids to move into the site.
 *
 * @return void
 */
function hmib_fx_site($id, $name, $hosts = array()) {
	hmib_test_sql('INSERT INTO sites (id, name) VALUES (?, ?)', array($id, $name));

	foreach ($hosts as $host_id) {
		hmib_test_sql('UPDATE host SET site_id = ? WHERE id = ?', array($id, $host_id));
	}
}

/**
 * Host MIB system row.
 *
 * @param int    $host_id Device id.
 * @param int    $type    plugin_hmib_hrSystemTypes id, 0 for unclassified.
 * @param string $descr   Reported sysDescr.
 * @param string $oid     Reported sysObjectID.
 * @param array  $extra   Overrides for status, users, cpu, cpus, processes, memory (mem, the percent used) and memsize (bytes).
 *
 * @return void
 */
function hmib_fx_system($host_id, $type, $descr, $oid, $extra = array()) {
	$values = array_merge(array('status' => 3, 'users' => 0, 'cpu' => 0, 'cpus' => 1, 'processes' => 0, 'mem' => 0, 'memsize' => 0), $extra);

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem
		(host_id, host_type, host_status, sysDescr, sysObjectID, users, cpuPercent, numCpus, processes, memUsed, memSize)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array($host_id, $type, $values['status'], $descr, $oid, $values['users'], $values['cpu'], $values['cpus'], $values['processes'], $values['mem'], $values['memsize']));
}

/**
 * Running process row.
 *
 * @param int    $host_id Device id.
 * @param int    $index   Process index.
 * @param string $name    Process name.
 * @param array  $extra   Overrides for path, parameters, cpu, memory, type, status
 *                        and cpu_percent (null: not measured; otherwise measured now).
 *
 * @return void
 */
function hmib_fx_process($host_id, $index, $name, $extra = array()) {
	$values = array_merge(array('path' => '', 'parameters' => '', 'cpu' => 0, 'memory' => 0, 'type' => 1, 'status' => 0, 'cpu_percent' => null), $extra);

	// A CPU % is measured now unless the row says when.
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun
		(host_id, `index`, name, path, parameters, perfCPU, perfMemory, type, status, cpu_percent, perf_time)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? IS NULL, NULL, UNIX_TIMESTAMP()))', array($host_id, $index, $name, $values['path'], $values['parameters'], $values['cpu'], $values['memory'], $values['type'], $values['status'], $values['cpu_percent'], $values['cpu_percent']));
}

/**
 * Host type row.
 *
 * @param int    $id      Type id.
 * @param string $oid     sysObjectID pattern.
 * @param string $descr   sysDescr pattern.
 * @param string $name    Type name.
 * @param string $version Type version.
 *
 * @return void
 */
function hmib_fx_type($id, $oid, $descr, $name, $version = '1') {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSystemTypes (id, sysObjectID, sysDescrMatch, name, version) VALUES (?, ?, ?, ?, ?)', array($id, $oid, $descr, $name, $version));
}

/**
 * Host MIB system row with every Dashboard-relevant column, for the device and
 * Fleet dashboards (which read swap, memory, uptime and the sys* identity
 * fields that hmib_fx_system() leaves at their defaults).
 *
 * @param int   $host_id Device id.
 * @param int   $type    plugin_hmib_hrSystemTypes id, 0 for unclassified.
 * @param array $extra   Overrides for any inserted column.
 *
 * @return void
 */
function hmib_fx_system_full($host_id, $type, $extra = array()) {
	$values = array_merge(array(
		'status'       => 3,
		'uptime'       => 8640000,
		'users'        => 4,
		'cpu'          => 12,
		'cpus'         => 2,
		'processes'    => 120,
		'maxProcesses' => 512,
		'memSize'      => 8589934592,
		'memUsed'      => 42,
		'swapSize'     => 2147483648,
		'swapUsed'     => 7,
		'sysDescr'     => 'Linux test 5.0',
		'sysObjectID'  => '.1.3.6',
		'sysUptime'    => 8640000,
		'sysName'      => 'node.example.net',
		'sysContact'   => 'ops@example.net',
		'sysLocation'  => 'Rack 1',
	), $extra);

	hmib_test_sql('INSERT INTO plugin_hmib_hrSystem
		(host_id, host_type, host_status, uptime, users, cpuPercent, numCpus, processes, maxProcesses,
		memSize, memUsed, swapSize, swapUsed, sysDescr, sysObjectID, sysUptime, sysName, sysContact, sysLocation)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array(
			$host_id, $type, $values['status'], $values['uptime'], $values['users'], $values['cpu'],
			$values['cpus'], $values['processes'], $values['maxProcesses'], $values['memSize'], $values['memUsed'],
			$values['swapSize'], $values['swapUsed'], $values['sysDescr'], $values['sysObjectID'],
			$values['sysUptime'], $values['sysName'], $values['sysContact'], $values['sysLocation']));
}

/**
 * Per-processor load row.
 *
 * @param int $host_id Device id.
 * @param int $index   Processor index.
 * @param int $load    Load percentage.
 *
 * @return void
 */
function hmib_fx_processor($host_id, $index, $load) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrProcessor (host_id, `index`, `load`) VALUES (?, ?, ?)', array($host_id, $index, $load));
}

/**
 * Storage volume row.
 *
 * @param int    $host_id     Device id.
 * @param int    $index       Volume index.
 * @param string $description Volume description.
 * @param int    $size        Size in allocation units.
 * @param int    $used        Used allocation units.
 * @param int    $alloc       Allocation unit size in bytes.
 *
 * @return void
 */
function hmib_fx_storage($host_id, $index, $description, $size, $used, $alloc = 4096) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrStorage (host_id, `index`, type, description, allocationUnits, size, used) VALUES (?, ?, 14, ?, ?, ?, ?)', array($host_id, $index, $description, $alloc, $size, $used));
}

/**
 * Hardware device row.
 *
 * @param int    $host_id     Device id.
 * @param int    $index       Device index.
 * @param string $description Device description.
 * @param int    $status      hrDeviceStatus value.
 * @param int    $errors      Error count.
 *
 * @return void
 */
function hmib_fx_hw_device($host_id, $index, $description, $status = 2, $errors = 0) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrDevices (host_id, `index`, description, status, errors) VALUES (?, ?, ?, ?, ?)', array($host_id, $index, $description, $status, $errors));
}

/**
 * Installed software row.
 *
 * @param int    $host_id Device id.
 * @param int    $index   Package index.
 * @param string $name    Package name.
 *
 * @return void
 */
function hmib_fx_software($host_id, $index, $name) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWInstalled (host_id, `index`, name) VALUES (?, ?, ?)', array($host_id, $index, $name));
}

/**
 * Process use-history row.
 *
 * @param int    $host_id    Device id.
 * @param string $name       Process name.
 * @param int    $total_time Accumulated run time in seconds.
 *
 * @return void
 */
function hmib_fx_history($host_id, $name, $total_time) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_last_seen (host_id, name, total_time) VALUES (?, ?, ?)', array($host_id, $name, $total_time));
}

/**
 * One process event row for a device.
 *
 * @param int    $host_id Device id.
 * @param string $name    Process name; '' for a Device reboot.
 * @param string $event   start, stop, restart or reboot.
 * @param int    $ago     Seconds before now the event happened.
 *
 * @return void
 */
function hmib_fx_event($host_id, $name, $event, $ago = 60) {
	hmib_test_sql('INSERT INTO plugin_hmib_hrSWRun_events (host_id, name, event, instances_before, instances_after, up_seconds, time) VALUES (?, ?, ?, 1, 0, 3600, NOW() - INTERVAL ? SECOND)', array($host_id, $name, $event, $ago));
}

/**
 * Alarm row.
 *
 * @param int    $host_id Device id.
 * @param string $subject Alarm subject; unique per host in a test.
 * @param array  $extra   Overrides for kind, status, severity, sequence, episode, value, threshold, summary, suppressed and ago (seconds since raised/changed).
 *
 * @return int The alarm id.
 */
function hmib_fx_alarm($host_id, $subject, $extra = array()) {
	$values = array_merge(array('kind' => 'process_missing', 'status' => 'raised', 'severity' => 'major', 'sequence' => 1, 'episode' => 1, 'value' => null, 'threshold' => null, 'summary' => '', 'suppressed' => 0, 'ago' => 60), $extra);

	hmib_test_sql('INSERT INTO plugin_hmib_alarms
		(alarm_key, host_id, kind, subject, status, severity, sequence, episode, value, threshold, summary, suppressed, first_raised, last_changed)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW() - INTERVAL ? SECOND, NOW() - INTERVAL ? SECOND)', array('hmib:' . $host_id . ':' . $values['kind'] . ':' . $subject, $host_id, $values['kind'], $subject, $values['status'], $values['severity'], $values['sequence'], $values['episode'], $values['value'], $values['threshold'], $values['summary'], $values['suppressed'], $values['ago'], $values['ago']));

	return (int) hmib_test_connect()->lastInsertId();
}

/**
 * Alarm outbox row.
 *
 * @param int    $alarm_id Alarm id.
 * @param int    $host_id  Device id.
 * @param string $state    Delivery state.
 *
 * @return void
 */
function hmib_fx_outbox($alarm_id, $host_id, $state) {
	hmib_test_sql("INSERT INTO plugin_hmib_alarm_outbox (alarm_id, host_id, transition, payload, state) VALUES (?, ?, 'raised', '{}', ?)", array($alarm_id, $host_id, $state));
}

/**
 * Many running-process rows for one device, to exercise paging.
 *
 * @param int $host_id Device id.
 * @param int $count   Number of rows; names are proc0, proc1, and so on, from index 1000.
 *
 * @return void
 */
function hmib_fx_bulk_processes($host_id, $count) {
	$pdo       = hmib_test_connect();
	$statement = $pdo->prepare('INSERT INTO plugin_hmib_hrSWRun (host_id, `index`, name, perfCPU) VALUES (?, ?, ?, ?)');

	$pdo->beginTransaction();

	for ($i = 0; $i < $count; $i++) {
		$statement->execute(array($host_id, 1000 + $i, 'proc' . $i, $i));
	}

	$pdo->commit();
}

/**
 * The templates and data queries the Summary tab looks up by hash, as bare rows.
 *
 * @return array Ids: hmib_fx_templates()['cpu'] and so on.
 */
function hmib_fx_templates() {
	$ids = array();

	foreach (array(
		'host_type_dq' => array('snmp_query', '137aeab842986a76cf5bdef41b96c9a3'),
		'cpu_dq'       => array('snmp_query', '0d1ab53fe37487a5d0b9e1d3ee8c1d0d'),
		'disk_dq'      => array('snmp_query', '9343eab1f4d88b0e61ffc9d020f35414'),
		'apps_dq'      => array('snmp_query', '6b0ef0fe7f1d85bbb6812801ca15a7c5'),
		'users_gt'     => array('graph_templates', 'e8462bbe094e4e9e814d4e681671ea82'),
		'procs_gt'     => array('graph_templates', '62205afbd4066e5c4700338841e3901e'),
		'summary_ht'   => array('host_template', '7c13344910097cc599f0d0485305361d'),
	) as $key => $row) {
		$ids[$key] = hmib_fx_template_row($row[0], $row[1], $key);
	}

	return $ids;
}

/**
 * Insert one template-like row with a fixed hash and return its id.
 *
 * @param string $table snmp_query, graph_templates or host_template.
 * @param string $hash  The hash the plugin looks up.
 * @param string $name  A name for the row.
 *
 * @return int The new id.
 */
function hmib_fx_template_row($table, $hash, $name) {
	$statements = array(
		'snmp_query'      => 'INSERT INTO snmp_query (hash, name) VALUES (?, ?)',
		'graph_templates' => 'INSERT INTO graph_templates (hash, name) VALUES (?, ?)',
		'host_template'   => 'INSERT INTO host_template (hash, name) VALUES (?, ?)',
	);

	hmib_test_sql($statements[$table], array($hash, $name));

	return (int) hmib_test_connect()->lastInsertId();
}
