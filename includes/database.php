<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Creates every table and column of this plugin that is missing, without the
 * default rows. An install and a remote's local database share it.
 *
 * @return void
 */
function hmib_tables_create(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrDevices` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`type` int(10) unsigned NOT NULL DEFAULT '1',
		`description` varchar(255) NOT NULL DEFAULT '',
		`status` int(10) unsigned NOT NULL DEFAULT '0',
		`errors` int(10) unsigned NOT NULL DEFAULT '0',
		`present` tinyint(3) unsigned NOT NULL DEFAULT '1',
		PRIMARY KEY (`host_id`,`index`),
		INDEX `description` (`description`),
		INDEX `index` (`index`))
		ENGINE=InnoDB
		COMMENT='Stores Device Information';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWInstalled` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`name` varchar(255) NOT NULL default '',
		`type` int(10) unsigned NOT NULL default '1',
		`date` timestamp NULL default NULL,
		`present` tinyint(3) unsigned NOT NULL default '1',
		PRIMARY KEY  (`host_id`,`index`),
		INDEX `name` (`name`),
		INDEX `index` (`index`))
		ENGINE=InnoDB
		COMMENT='Catalogue of Installed Software';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrProcessor` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`load` int(10) unsigned NOT NULL default '0',
		`present` tinyint(3) unsigned NOT NULL default '1',
		PRIMARY KEY  (`host_id`,`index`),
		INDEX `index` (`index`))
		ENGINE=InnoDB
		COMMENT='Stores Processor Information';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrStorage` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`type` int(10) unsigned NOT NULL default '1',
		`description` varchar(255) NOT NULL default '',
		`allocationUnits` int(10) unsigned NOT NULL default '0',
		`size` int(10) unsigned NOT NULL default '0',
		`used` int(10) unsigned NOT NULL default '0',
		`failures` int(10) unsigned NOT NULL default '0',
		`present` tinyint(3) unsigned NOT NULL default '1',
		PRIMARY KEY  (`host_id`,`index`),
		INDEX `description` (`description`),
		INDEX `index` (`index`))
		ENGINE=InnoDB
		COMMENT='Stores the Storage Information';");

	hmib_filesystems_setup();

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWRun` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`name` varchar(64) NOT NULL default '',
		`path` varchar(255) NOT NULL default '',
		`parameters` varchar(255) NOT NULL default '',
		`type` int(10) unsigned NOT NULL default '1',
		`status` int(10) unsigned NOT NULL default '0',
		`perfCPU` int(10) unsigned NOT NULL default '0',
		`perfMemory` int(10) unsigned NOT NULL default '0',
		`first_seen` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`cpu_percent` float default NULL,
		`perf_time` int(10) unsigned default NULL,
		`present` tinyint(3) unsigned NOT NULL default '1',
		PRIMARY KEY  (`index`,`host_id`),
		INDEX `host_id` (`host_id`),
		INDEX `name` (`name`),
		INDEX `index` (`index`))
		ENGINE=InnoDB
		COMMENT='Displays Running Process Information';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWRun_last_seen` (
		`host_id` int(10) unsigned NOT NULL,
		`name` varchar(64) NOT NULL,
		`total_time` bigint(20) unsigned NOT NULL default '0',
		`last_seen` timestamp NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY  (`host_id`, `name`),
		INDEX `name` (`name`))
		ENGINE=InnoDB
		COMMENT='Displays when a binary was last seen running on the host';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSystem` (
		`host_id` int(10) unsigned NOT NULL,
		`host_type` int(10) unsigned NOT NULL default '0',
		`host_status` int(10) unsigned NOT NULL default '0',
		`uptime` int(10) unsigned NOT NULL default '0',
		`date` timestamp NULL default NULL,
		`initLoadDevice` int(10) unsigned NOT NULL default '0',
		`initLoadParams` varchar(255) NOT NULL default '',
		`users` int(10) unsigned NOT NULL default '0',
		`cpuPercent` int(10) unsigned NOT NULL default '0',
		`numCpus` int(10) unsigned NOT NULL default '0',
		`processes` int(10) unsigned NOT NULL default '0',
		`maxProcesses` int(10) unsigned NOT NULL default '0',
		`memSize` BIGINT unsigned NOT NULL default '0',
		`memUsed` FLOAT NULL default NULL,
		`swapSize` BIGINT UNSIGNED NOT NULL default '0',
		`swapUsed` FLOAT NOT NULL default '0',
		`sysDescr` varchar(255) NOT NULL default '',
		`sysObjectID` varchar(128) NOT NULL default '',
		`sysUptime` int(10) unsigned NOT NULL default '0',
		`sysName` varchar(64) NOT NULL default '',
		`sysContact` varchar(128) NOT NULL default '',
		`sysLocation` varchar(255) NOT NULL default '',
		PRIMARY KEY  (`host_id`),
		INDEX `host_type` (`host_type`),
		INDEX `host_status` (`host_status`))
		ENGINE=InnoDB
		COMMENT='Contains all Hosts that support hostMib';");

	hmib_collector_status_setup();
	hmib_process_events_setup();
	hmib_software_events_setup();
	hmib_searches_setup();
	hmib_alarms_setup();
	hmib_watch_setup();

	hmib_processes_setup();

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_types` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`oid` varchar(40) NOT NULL,
		`description` varchar(30) NOT NULL,
		PRIMARY KEY (`oid`),
		INDEX `id`(`id`))
		ENGINE=InnoDB
		COMMENT='OID Types for the Host MIB Resources';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSystemTypes` (
		`id` INT(10) unsigned NOT NULL AUTO_INCREMENT,
		`sysObjectID` VARCHAR(100) NOT NULL,
		`sysDescrMatch` VARCHAR(100) NOT NULL,
		`name` VARCHAR(40) NOT NULL,
		`version` VARCHAR(10) NOT NULL,
		PRIMARY KEY (`sysObjectID`, `sysDescrMatch`),
		INDEX `name`(`name`),
		INDEX `id`(`id`))
		ENGINE=InnoDB
		COMMENT='Maps OS Names and Versions to Object ID';");

	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrSWRun_ignore` (
		`name` varchar(64) NOT NULL,
		`enabled` char(2) NOT NULL default '',
		`notes` varchar(255) NOT NULL default '',
		PRIMARY KEY  (`name`))
		ENGINE=InnoDB
		COMMENT='The process names that we are interested in tracking at the host level';");

	hmib_type_frequency_setup();
	hmib_hrsystem_setup();
	// A remote's local tables come from here, not from the upgrade.
	hmib_hrswrun_index_setup();
	hmib_date_columns_setup();
}

/**
 * Creates (if not already present) all of this plugin's database
 * tables, fills in the default OS types and Host Resources types, and adds
 * the indexes it needs on core's tables. Called from plugin_hmib_install().
 *
 * @return void
 *
 * @global array $config           Cacti global configuration array;
 *                                 used to include the database library.
 * @global mixed $database_default Reserved/declared for parity with
 *                                 other setup functions; not used
 *                                 directly here.
 */
function hmib_setup_table(): void {
	global $config, $database_default;
	include_once($config['library_path'] . '/database.php');

	hmib_tables_create();

	db_execute("INSERT INTO `plugin_hmib_hrSystemTypes` (id, sysObjectID, sysDescrMatch, name, version) VALUES
		(1,'.1.3.6.1.4.1.311.1.1.3.1.1',  'Version 6.1','Windows 7','7'),
		(2,'.1.3.6.1.4.1.311.1.1.3.1.2',  'Version 6.1','Windows 2008 Server','2008'),
		(3,'.1.3.6.1.4.1.311.1.1.3.1.3',  'Version 6.1','Windows 2008 Domain Contr','2008'),
		(4,'.1.3',                        'Linux NAS%armv5tejl','DNS-321',''),
		(5,'.1.3.6.1.4.1.2.3.1.2.1.1.3',  'IBM%AIX%05.03','AIX','5.3'),
		(6,'.1.3.6.1.4.1.8072.3.2.10',    'Linux%2.6.16.21-0.8%','SUSE','10.2'),
		(7,'.1.3.6.1.4.1.311.1.1.3.1.1',  'EM64T%Windows Version 5.2','Windows XP x64','5.2'),
		(8,'.1.3.6.1.4.1.311.1.1.3.1.1',  'Windows 2000 Version 5.0','Windows 2000','5.0'),
		(9,'.1.3.6.1.4.1.311.1.1.3.1.1',  'Windows 2000 Version 5.1','Windows XP','5.1'),
		(10,'.1.3.6.1.4.1.8072.3.2.10',   'Linux%2.6.16.60','SUSE','9.0'),
		(11,'.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows 2000 Version 5.0','Windows 2000 Server','2000'),
		(12,'.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows 2000 Version 5.1','Windows 2000 Server','2000'),
		(13,'.1.3.6.1.4.1.311.1.1.3.1.3', 'Windows Version 5.2','Windows 2003 DC','2003'),
		(14,'.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows Version 5.2','Windows 2003 Server','2003'),
		(16,'.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows Version 6.2','Windows 2012 Server','2012'),
		(17,'.1.3.6.1.4.1.311.1.1.3.1.2', 'Windows Version 6.3','Windows Server','other'),
		(18,'.1.3.6.1.4.1.8072.3.2.10', 'Linux','Linux','Linux'),
		(19,'.1.3.6.1.4.1.8072.3.2.10', 'Linux%gentoo%','Gentoo Linux','Gentoo'),
		(20,'.1.3.6.1.4.1.8072.3.2.10', 'Linux%ubuntu%','Ubuntu','ubuntu'),
		(22,'.1.3.6.1.4.1.8072.3.2.10', 'Linux%ndlp%','McAfee Network DLP','DLP'),
		(23,'.1.3', 'Linux%PAE%','Cisco UCM or CCX','UCM'),
		(24,'.1.3', 'Identity Services Engine','Cisco ISE','ISE'),
		(25,'.1.3', 'Cisco Prime Infrastructure','Cisco Prime Infrastructure','Prime'),
		(26,'.1.3', 'AsyncOS','Cisco Web Security Appliance','WSA'),
		(27,'.1.3', 'UCOS','Cisco Unity','CUC'),
		(28,'.1.3.6.1.4.1.2.3.1.2.1.1.3', 'IBM%AIX%06.01%','AIX','6.1'),
		(29,'', 'VMware ESXi','VMware ESXi','ESXi');");

	hmib_os_types_setup();

	db_execute("INSERT INTO `plugin_hmib_types` VALUES
		(1,'.1.3.6.1.2.1.25.3.1.12','Co-Processor'),
		(2,'.1.3.6.1.2.1.25.3.1.11','Audio'),
		(3,'.1.3.6.1.2.1.25.3.1.10','Video'),
		(4,'.1.3.6.1.2.1.25.3.1.2','Unknown'),
		(5,'.1.3.6.1.2.1.25.3.1.1','Other'),
		(6,'.1.3.6.1.2.1.25.3.1.13','Keyboard'),
		(7,'.1.3.6.1.2.1.25.3.1.3','Processor'),
		(8,'.1.3.6.1.2.1.25.3.1.4','Network'),
		(9,'.1.3.6.1.2.1.25.3.1.5','Printer'),
		(10,'.1.3.6.1.2.1.25.3.1.6','Disk'),
		(11,'.1.3.6.1.2.1.25.2.1.1','Other Storage'),
		(12,'.1.3.6.1.2.1.25.2.1.2','Ram Memory'),
		(13,'.1.3.6.1.2.1.25.2.1.3','Virtual Memory'),
		(14,'.1.3.6.1.2.1.25.2.1.4','Fixed Disk'),
		(15,'.1.3.6.1.2.1.25.2.1.5','Removable Disk'),
		(16,'.1.3.6.1.2.1.25.2.1.6','Floppy Disk'),
		(17,'.1.3.6.1.2.1.25.2.1.7','Compact Disk'),
		(18,'.1.3.6.1.2.1.25.2.1.8','Ram Disk'),
		(19,'.1.3.6.1.2.1.25.2.1.9','Flash Memory'),
		(20,'.1.3.6.1.2.1.25.2.1.10','Network Disk'),
		(21,'.1.3.6.1.2.1.25.3.1.14','Modem'),
		(22,'.1.3.6.1.2.1.25.3.1.18','Tape'),
		(23,'.1.3.6.1.2.1.25.3.1.15','Parllel Port'),
		(24,'.1.3.6.1.2.1.25.3.1.16','Pointing'),
		(25,'.1.3.6.1.2.1.25.3.1.17','Serial Port'),
		(26,'.1.3.6.1.2.1.25.3.1.19','Clock'),
		(27,'.1.3.6.1.2.1.25.3.1.20','Volatile Memory'),
		(28,'.1.3.6.1.2.1.25.3.1.21','Non Volatile Memory'),
		(29,'.1.3.6.1.2.1.25.3.9.1','Other'),
		(30,'.1.3.6.1.2.1.25.3.9.2','Unknown'),
		(31,'.1.3.6.1.2.1.25.3.9.3','BerkleyFS'),
		(32,'.1.3.6.1.2.1.25.3.9.4','Sys5FS'),
		(33,'.1.3.6.1.2.1.25.3.9.6','HPFS'),
		(34,'.1.3.6.1.2.1.25.3.9.7','HFS'),
		(35,'.1.3.6.1.2.1.25.3.9.8','MFS'),
		(36,'.1.3.6.1.2.1.25.3.9.10','VNode'),
		(37,'.1.3.6.1.2.1.25.3.9.11','Journaled'),
		(38,'.1.3.6.1.2.1.25.3.9.12','iso9660'),
		(39,'.1.3.6.1.2.1.25.3.9.13','RockRidge'),
		(40,'.1.3.6.1.2.1.25.3.9.14','NFS'),
		(41,'.1.3.6.1.2.1.25.3.9.15','Netware'),
		(42,'.1.3.6.1.2.1.25.3.9.16','AFS'),
		(43,'.1.3.6.1.2.1.25.3.9.17','DFS'),
		(44,'.1.3.6.1.2.1.25.3.9.18','AppleShare'),
		(45,'.1.3.6.1.2.1.25.3.9.19','RFS'),
		(46,'.1.3.6.1.2.1.25.3.9.20','DGCFS'),
		(47,'.1.3.6.1.2.1.25.3.9.21','BFS'),
		(48,'.1.3.6.1.2.1.25.3.9.22','FAT32'),
		(49,'.1.3.6.1.2.1.25.3.9.23','Ext2'),
		(50,'.1.3.6.1.2.1.25.3.9.5','FAT'),
		(51,'.1.3.6.1.2.1.25.3.9.9','NTFS')");

	// optimizations
	if (!db_index_exists('data_input_data', 'data_template_data_id')) {
		db_execute('ALTER TABLE data_input_data ADD INDEX data_template_data_id(data_template_data_id)');
	}

	if (!db_index_exists('data_input_data', 'data_input_field_id')) {
		db_execute('ALTER TABLE data_input_data ADD INDEX data_input_field_id(data_input_field_id)');
	}

	if (!db_index_exists('snmp_query_graph', 'graph_template_id')) {
		db_execute('ALTER TABLE snmp_query_graph ADD INDEX graph_template_id(graph_template_id)');
	}

	if (!db_index_exists('snmp_query_graph', 'snmp_query_id')) {
		db_execute('ALTER TABLE snmp_query_graph ADD INDEX snmp_query_id(snmp_query_id)');
	}
}

/**
 * Indexes the running processes by Device. The collector marks and prunes a
 * Device's rows by host_id, which the primary key (index, host_id) cannot serve,
 * so each Device scanned, and on InnoDB locked, the rows of every Device. Also
 * adds first_seen, from which the Running Processes view shows how long each
 * process id has run, and dates the processes running at the upgrade from the
 * process events state, and cpu_percent and perf_time, from which the view shows
 * each process's CPU use between two performance collections. Called on install
 * and upgrade.
 *
 * @return void
 */
function hmib_hrswrun_index_setup(): void {
	if (!db_index_exists('plugin_hmib_hrSWRun', 'host_id')) {
		db_execute('ALTER TABLE `plugin_hmib_hrSWRun` ADD INDEX `host_id` (`host_id`)');
	}

	// Asked directly, as core caches what it knows of a table's columns.
	$added = !db_fetch_cell("SHOW COLUMNS FROM `plugin_hmib_hrSWRun` LIKE 'first_seen'");

	api_plugin_db_add_column('hmib', 'plugin_hmib_hrSWRun', ['name' => 'first_seen', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP', 'after' => 'perfMemory']);

	// An epoch, as core cannot add a nullable timestamp on every server.
	api_plugin_db_add_column('hmib', 'plugin_hmib_hrSWRun', ['name' => 'cpu_percent', 'type' => 'float', 'NULL' => true, 'after' => 'first_seen']);
	api_plugin_db_add_column('hmib', 'plugin_hmib_hrSWRun', ['name' => 'perf_time', 'type' => 'int(10) unsigned', 'NULL' => true, 'after' => 'cpu_percent']);

	// Otherwise every process would start at the upgrade. The state is kept by
	// name, so each process id of a name gets the oldest one's time.
	if ($added) {
		db_execute('UPDATE plugin_hmib_hrSWRun AS hrswr
			INNER JOIN plugin_hmib_hrSWRun_state AS state
			ON state.host_id = hrswr.host_id
			AND state.name = hrswr.name
			SET hrswr.first_seen = FROM_UNIXTIME(state.since)
			WHERE state.up = 1
			AND state.since > 0
			AND state.since < UNIX_TIMESTAMP(hrswr.first_seen)');
	}
}

/**
 * Creates the filesystem table, and adds the network and disk columns of the
 * hardware, when they are missing. ro_since is when a mount seen writable
 * turned read-only; it stays NULL for a mount read-only from the start.
 *
 * @return void
 */
function hmib_filesystems_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_hrFS` (
		`host_id` int(10) unsigned NOT NULL,
		`index` int(10) unsigned NOT NULL,
		`mountPoint` varchar(255) NOT NULL default '',
		`remoteMountPoint` varchar(255) NOT NULL default '',
		`type` int(10) unsigned NOT NULL default '0',
		`access` tinyint(3) unsigned NOT NULL default '0',
		`storageIndex` int(10) unsigned NOT NULL default '0',
		`ro_since` timestamp NULL default NULL,
		`present` tinyint(3) unsigned NOT NULL default '1',
		PRIMARY KEY (`host_id`, `index`),
		INDEX `storage` (`host_id`, `storageIndex`))
		ENGINE=InnoDB
		COMMENT='Filesystems mounted on each Device';");

	foreach (['ifIndex' => 'int(10) unsigned', 'diskMedia' => 'tinyint(3) unsigned', 'diskRemovable' => 'tinyint(3) unsigned', 'diskCapacity' => 'int(10) unsigned'] as $column => $type) {
		api_plugin_db_add_column('hmib', 'plugin_hmib_hrDevices', ['name' => $column, 'type' => $type, 'NULL' => false, 'default' => '0']);
	}
}

/**
 * Lets the times an agent reports be unknown, and keeps them when their row is
 * written again. Older versions gave them CURRENT_TIMESTAMP, so every write of
 * a row, and a time the agent did not know, replaced them with the time of the
 * write. Called on install, upgrade and every collection.
 *
 * @return void
 */
function hmib_date_columns_setup(): void {
	foreach (['plugin_hmib_hrSystem', 'plugin_hmib_hrSWInstalled'] as $table) {
		// Asked directly, as core caches what it knows of a table's columns.
		$column = db_fetch_row("SHOW COLUMNS FROM `$table` WHERE Field = 'date'");

		if (($column['Null'] ?? '') === 'NO') {
			db_execute("ALTER TABLE `$table` MODIFY `date` timestamp NULL default NULL");
		}
	}
}

/**
 * Runs a statement that stores Unix times with FROM_UNIXTIME() in a UTC
 * session. In a time zone with summer time, the hour the clocks go back gives
 * one wall time to two Unix times, and MySQL and MariaDB before 11.8 store the
 * first for both. The session gets its time zone back afterwards.
 *
 * @param string $sql    The statement.
 * @param array  $params Its bound values.
 *
 * @return bool Whether it ran.
 */
function hmib_db_execute_utc(string $sql, array $params): bool {
	$zone = db_fetch_cell('SELECT @@session.time_zone');

	// Without the time zone to go back to, the session keeps its own.
	if ($zone) {
		db_execute("SET time_zone = '+00:00'");
	}

	try {
		return (bool) db_execute_prepared($sql, $params);
	} finally {
		if ($zone) {
			db_execute_prepared('SET time_zone = ?', [$zone]);
		}
	}
}

/**
 * Converts the plugin tables that older versions created as MyISAM to InnoDB.
 * Called on upgrade; the MEMORY process table is left alone.
 *
 * @return array<int, string> The names of the tables converted.
 */
function hmib_convert_innodb(): array {
	$tables = db_fetch_assoc("SELECT TABLE_NAME AS name
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME LIKE 'plugin\_hmib\_%'
		AND ENGINE = 'MyISAM'");

	$converted = [];

	foreach ($tables as $table) {
		$name = $table['name'];

		// The name goes into the statement, which cannot bind identifiers.
		if (!preg_match('/^plugin_hmib_[A-Za-z0-9_]+$/D', $name)) {
			continue;
		}

		$start = microtime(true);

		if (db_execute("ALTER TABLE `$name` ENGINE=InnoDB")) {
			cacti_log(sprintf('NOTE: Converted table %s to InnoDB in %.2f seconds', $name, microtime(true) - $start), false, 'HMIB');
			$converted[] = $name;
		} else {
			cacti_log(sprintf('WARNING: Could not convert table %s to InnoDB', $name), false, 'HMIB');
		}
	}

	return $converted;
}

/**
 * The OS types of the current operating systems, in the order they must have:
 * each one after the more generic types it refines. examples/hmib_os_types.csv
 * holds the same types, in the same order, for import.
 *
 * Windows types tell the role (workstation, server or domain controller) from
 * the sysObjectID and the release from the build. Linux types read the kernel
 * release: RHEL, Rocky, Alma and Oracle Linux with the Red Hat kernel share it,
 * as do SLES and openSUSE Leap. A Net-SNMP agent that appends
 * '[os=<ID> <VERSION_ID>]' from /etc/os-release to its sysDescr, as
 * examples/hmib-sysdescr.sh does, gets the exact distribution. The appliances
 * built on these systems come last, so they keep their own type.
 *
 * @return array[] sysObjectID prefix, sysDescr pattern, name and version of
 *                 each type. No pattern has '_', which LIKE reads as any
 *                 character.
 */
function hmib_os_types(): array {
	$windows = '.1.3.6.1.4.1.311.1.1.3.1';
	$linux   = '.1.3.6.1.4.1.8072.3.2.10';
	$aix     = '.1.3.6.1.4.1.2.3.1.2.1.1.3';

	// sysObjectID prefix, sysDescr pattern, name, version
	$types = [
		// The SNMP service reports Version 6.3 from 2012 R2 on, so only the build tells them apart.
		[$windows, 'Windows Version 6.3 (Build 14393', 'Windows 2016 Server', '2016'],
		[$windows, 'Windows Version 6.3 (Build 17763', 'Windows 2019 Server', '2019'],
		[$windows, 'Windows Version 6.3 (Build 20348', 'Windows 2022 Server', '2022'],
		[$windows, 'Windows Version 6.3 (Build 26100', 'Windows 2025 Server', '2025'],
		// After the servers: Windows 10 LTSC and Windows 11 24H2 share their builds.
		[$windows . '.1', 'Windows Version 6.3 (Build 1', 'Windows 10', '10'],
		[$windows . '.1', 'Windows Version 6.3 (Build 2', 'Windows 11', '11'],
		[$linux, 'Linux%Debian%', 'Debian', 'Debian'],
		[$linux, 'Linux%.el7%', 'RHEL/CentOS 7', '7'],
		[$linux, 'Linux%.el8%', 'RHEL/Rocky/Alma 8', '8'],
		[$linux, 'Linux%.el9%', 'RHEL/Rocky/Alma 9', '9'],
		[$linux, 'Linux%.el10%', 'RHEL/Rocky/Alma 10', '10'],
		[$linux, 'Linux%uek%', 'Oracle Linux', 'OL'],
		[$linux, 'Linux%amzn2%', 'Amazon Linux 2', '2'],
		[$linux, 'Linux%amzn2023%', 'Amazon Linux 2023', '2023'],
		[$linux, 'Linux%-default%', 'SUSE', 'SUSE'],
		[$linux, 'Linux%-pve%', 'Proxmox VE', 'PVE'],
		['.1.3', 'FreeBSD', 'FreeBSD', 'FreeBSD'],
		['.1.3', 'pfSense', 'pfSense', 'pfSense'],
		['.1.3', 'TrueNAS', 'TrueNAS', 'TrueNAS'],
		['.1.3', 'Darwin', 'macOS', 'macOS'],
		['.1.3', 'SunOS', 'Solaris', 'Solaris'],
		[$aix, 'IBM%AIX%07.01%', 'AIX', '7.1'],
		[$aix, 'IBM%AIX%07.02%', 'AIX', '7.2'],
		[$aix, 'IBM%AIX%07.03%', 'AIX', '7.3'],
	];

	// The workstation sysObjectID does not tell an LTSB/LTSC edition from the release that shares its build.
	foreach (['14393' => '1607', '17763' => '1809', '19044' => '21H2', '19045' => '22H2'] as $build => $release) {
		$types[] = [$windows . '.1', "Windows Version 6.3 (Build $build ", 'Windows 10', $release];
	}

	foreach (['22000' => '21H2', '22621' => '22H2', '22631' => '23H2', '26100' => '24H2', '26200' => '25H2', '26300' => '26H2', '28000' => '26H1'] as $build => $release) {
		$types[] = [$windows . '.1', "Windows Version 6.3 (Build $build ", 'Windows 11', $release];
	}

	foreach (['.2' => 'Windows Server', '.3' => 'Windows Server DC'] as $role => $name) {
		foreach (['9600' => '2012 R2', '14393' => '2016', '17763' => '2019', '20348' => '2022', '25398' => '23H2', '26100' => '2025'] as $build => $release) {
			$types[] = [$windows . $role, "Windows Version 6.3 (Build $build ", $name, $release];
		}
	}

	// CentOS Stream kernels have no _<minor> after the el<major>, AlmaLinux Kitten's neither.
	foreach (['9', '10'] as $major) {
		$types[] = [$linux, "Linux %.el$major.", 'CentOS Stream / Alma Kitten', $major];
	}

	foreach (['8', '9', '10'] as $major) {
		$types[] = [$linux, "Linux %.el{$major}uek", 'Oracle Linux (UEK)', $major];
		$types[] = [$linux, "Linux %.el$major%ciq", 'Rocky Linux from CIQ', $major];
	}

	foreach (['43', '44', '45', '46'] as $release) {
		$types[] = [$linux, "Linux %.fc$release.", 'Fedora', $release];
	}

	// The kernel series of each release, then the HWE kernels, which name their release.
	foreach (['5.4.0' => '20.04 LTS', '5.15.0' => '22.04 LTS', '6.8.0' => '24.04 LTS', '6.17.0' => '25.10', '7.0.0' => '26.04 LTS'] as $kernel => $release) {
		$types[] = [$linux, "Linux % $kernel-%-Ubuntu ", 'Ubuntu', $release];
	}

	foreach (['20.04', '22.04', '24.04', '26.04'] as $release) {
		$types[] = [$linux, "Linux %~$release.%-Ubuntu ", 'Ubuntu', "$release LTS"];
	}

	array_push($types,
		[$linux, 'Linux %Debian 5.10.', 'Debian', '11'],
		[$linux, 'Linux %Debian 6.1.', 'Debian', '12'],
		[$linux, 'Linux %Debian 6.12.', 'Debian', '13'],
		[$linux, 'Linux %Debian 6.19.', 'Debian', '14 testing'],
		// Debian 11 and 12 can run the kernel of a later release from backports or updates.
		[$linux, 'Linux %~bpo11', 'Debian', '11'],
		[$linux, 'Linux %~bpo12', 'Debian', '12'],
		[$linux, 'Linux %~deb12', 'Debian', '12'],
		[$linux, 'Linux %+deb12', 'Debian', '12'],
		[$linux, 'Linux %+deb13', 'Debian', '13'],
		[$linux, 'Linux %+deb14', 'Debian', '14 testing'],
		[$linux, 'Linux % 4.12.14-122.', 'SUSE Linux Enterprise', '12 SP5']
	);

	// The SUSE Linux Enterprise kernels carry their code stream, which openSUSE Leap shares.
	foreach (['150400' => '15 SP4', '150500' => '15 SP5', '150600' => '15 SP6', '150700' => '15 SP7', '160000' => '16.0', '160100' => '16.1'] as $code => $release) {
		$types[] = [$linux, "Linux %-$code.", 'SLES / openSUSE Leap', $release];
	}

	foreach (['13', '14', '15'] as $release) {
		$types[] = ['.1.3', "FreeBSD % $release.", 'FreeBSD', $release];
	}

	array_push($types,
		['.1.3', 'OpenBSD ', 'OpenBSD', 'other'],
		['.1.3', 'NetBSD ', 'NetBSD', 'other'],
		['.1.3', 'DragonFly ', 'DragonFly BSD', 'other'],
		['.1.3', 'Darwin % 24.', 'macOS', '15'],
		['.1.3', 'Darwin % 25.', 'macOS', '26'],
		['.1.3', 'Darwin % 26.', 'macOS', '27'],
		['.1.3', 'SunOS % 5.10 ', 'Oracle Solaris', '10'],
		['.1.3', 'SunOS % 5.11 11.3', 'Oracle Solaris', '11.3'],
		['.1.3', 'SunOS % 5.11 11.4', 'Oracle Solaris', '11.4'],
		['.1.3', 'SunOS % 5.11 illumos', 'illumos', 'other'],
		['.1.3', 'SunOS % 5.11 omnios', 'OmniOS', 'other'],
		['.1.3', 'SunOS % 5.11 joyent', 'SmartOS', 'other'],
		// Net-SNMP on AIX: release and version of uname
		['.1.3.6.1.4.1.8072.3.2.15', 'AIX % 2 7 ', 'AIX', '7.2'],
		['.1.3.6.1.4.1.8072.3.2.15', 'AIX % 3 7 ', 'AIX', '7.3'],
		['.1.3.6.1.4.1.6876', 'VMware ESXi 8.', 'VMware ESXi', '8'],
		['.1.3.6.1.4.1.6876', 'VMware ESXi 9.', 'VMware ESXi', '9']
	);

	// '[os=<ID> <VERSION_ID>]' from /etc/os-release, see examples/hmib-sysdescr.sh
	$os_release = [];

	foreach (['rhel' => 'Red Hat Enterprise Linux', 'rocky' => 'Rocky Linux', 'rlc' => 'Rocky Linux from CIQ', 'almalinux' => 'AlmaLinux', 'ol' => 'Oracle Linux'] as $id => $name) {
		foreach (['8', '9', '10'] as $major) {
			$os_release[] = ["$id $major.", $name, $major];
		}
	}

	array_push($os_release,
		['rhel 7.', 'Red Hat Enterprise Linux', '7'],
		['almalinux-kitten ', 'AlmaLinux Kitten', '10'],
		['centos 7', 'CentOS', '7'],
		['centos-stream 9]', 'CentOS Stream', '9'],
		['centos-stream 10]', 'CentOS Stream', '10']
	);

	foreach (['43', '44', '45', '46'] as $release) {
		$os_release[] = ["fedora $release]", 'Fedora', $release];
	}

	foreach (['20.04' => '20.04 LTS', '22.04' => '22.04 LTS', '24.04' => '24.04 LTS', '25.10' => '25.10', '26.04' => '26.04 LTS', '26.10' => '26.10'] as $version_id => $release) {
		$os_release[] = ["ubuntu $version_id]", 'Ubuntu', $release];
	}

	foreach (['11', '12', '13'] as $release) {
		$os_release[] = ["debian $release]", 'Debian', $release];
	}

	$os_release[] = ['debian forky]', 'Debian', '14 testing'];

	foreach (['sles' => 'SUSE Linux Enterprise Server', 'sles-sap' => 'SLES for SAP Applications'] as $id => $name) {
		foreach (['12.5' => '12 SP5', '15.4' => '15 SP4', '15.5' => '15 SP5', '15.6' => '15 SP6', '15.7' => '15 SP7', '16.0' => '16.0', '16.1' => '16.1'] as $version_id => $release) {
			$os_release[] = ["$id $version_id]", $name, $release];
		}
	}

	foreach (['15.5', '15.6', '16.0', '16.1'] as $release) {
		$os_release[] = ["opensuse-leap $release]", 'openSUSE Leap', $release];
	}

	array_push($os_release,
		['opensuse-tumbleweed ', 'openSUSE Tumbleweed', 'rolling'],
		['opensuse-slowroll ', 'openSUSE Slowroll', 'rolling'],
		['sle-micro 5.', 'SLE Micro', '5'],
		['sl-micro 6.', 'SUSE Linux Micro', '6'],
		['amzn 2]', 'Amazon Linux', '2'],
		['amzn 2023]', 'Amazon Linux', '2023']
	);

	foreach ($os_release as [$tag, $name, $release]) {
		$types[] = ['.1.3', "[os=$tag", $name, $release];
	}

	// Appliances on the systems above keep their type, also when they carry the tag of their base system.
	array_push($types,
		[$linux, 'Linux %-pve', 'Proxmox VE', 'PVE'],
		['.1.3', 'pfSense%FreeBSD', 'pfSense', 'pfSense'],
		['.1.3', 'TrueNAS%', 'TrueNAS', 'TrueNAS'],
		[$linux, 'Linux%ndlp', 'McAfee Network DLP', 'DLP']
	);

	return $types;
}

/**
 * Adds the current operating systems to the OS types (see hmib_os_types()).
 * The collector gives each Device the last type, in id order, that matches it,
 * so the rows are appended after the existing types, each one after the more
 * generic rows it refines. Rows whose sysObjectID and sysDescrMatch already
 * exist are kept, and moved after the new rows that must come before them,
 * with the Devices and watch rules of their type. Also names the stock
 * 'Windows Version 6.3' server type, which matches the Windows Server builds no
 * other type names, Windows Server [other], unless an administrator has renamed
 * it, and removes the stock CentOS type, which no current kernel matches, unless
 * an administrator changed it or a watch rule uses it. Called from
 * hmib_setup_table() and once on upgrade from a version before 4.1.0.
 *
 * @return void
 */
function hmib_os_types_setup(): void {
	$types = hmib_os_types();

	db_execute_prepared('INSERT IGNORE INTO `plugin_hmib_hrSystemTypes` (sysObjectID, sysDescrMatch, name, version) VALUES ' .
		implode(', ', array_fill(0, cacti_sizeof($types), '(?, ?, ?, ?)')),
		array_merge(...$types));

	// A type that was there already keeps its id, which may come before a more generic
	// one added now: each one out of order moves to the end, and what refers to it with it.
	// shortcut: a type an administrator added after a moved one, to refine it, now comes
	// before it; move those along too if that turns up.
	$max  = (int) db_fetch_cell('SELECT MAX(id) FROM plugin_hmib_hrSystemTypes');
	$next = $max;
	$last = 0;

	foreach ($types as $type) {
		$id = (int) db_fetch_cell_prepared('SELECT id FROM plugin_hmib_hrSystemTypes WHERE sysObjectID = ? AND sysDescrMatch = ?', array_slice($type, 0, 2));

		if ($id > 0 && $id < $last) {
			$next++;
			db_execute_prepared('UPDATE plugin_hmib_hrSystemTypes SET id = ? WHERE id = ?', [$next, $id]);
			db_execute_prepared('UPDATE plugin_hmib_hrSystem SET host_type = ? WHERE host_type = ?', [$next, $id]);
			db_execute_prepared('UPDATE plugin_hmib_watch SET host_type_id = ? WHERE host_type_id = ?', [$next, $id]);
			$id = $next;
		}

		$last = max($last, $id);
	}

	// MySQL 5.7 leaves the counter below an id set by UPDATE; a value under the largest id sets it past that.
	if ($next > $max) {
		db_execute('ALTER TABLE `plugin_hmib_hrSystemTypes` AUTO_INCREMENT = 1');
	}

	db_execute("UPDATE `plugin_hmib_hrSystemTypes`
		SET name = 'Windows Server', version = 'other'
		WHERE sysObjectID = '.1.3.6.1.4.1.311.1.1.3.1.2'
		AND sysDescrMatch = 'Windows Version 6.3'
		AND name IN ('Windows 2016 Server', 'Windows 2012 R2 Server')");

	// No CentOS kernel names CentOS, save CentOS Plus of CentOS 7 and before, which the
	// RHEL family types cover. Its Devices get their type again on their next collection.
	$centos = (int) db_fetch_cell("SELECT id
		FROM `plugin_hmib_hrSystemTypes`
		WHERE sysObjectID = '.1.3.6.1.4.1.8072.3.2.10'
		AND sysDescrMatch = 'Linux%centos%'
		AND name = 'CentOS'
		AND version = 'CentOS'");

	if ($centos > 0 && !db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hmib_watch WHERE host_type_id = ?', [$centos])) {
		db_execute_prepared('UPDATE plugin_hmib_hrSystem SET host_type = 0 WHERE host_type = ?', [$centos]);
		db_execute_prepared('DELETE FROM plugin_hmib_hrSystemTypes WHERE id = ?', [$centos]);
	}
}

/**
 * Adds the per OS type collection frequency columns when they are missing.
 * NULL means the global setting applies. Signed, as Disabled is -1.
 *
 * @return void
 */
function hmib_type_frequency_setup(): void {
	foreach (['hrDevices', 'hrSWRun', 'hrSWRunPerf', 'hrSWInstalled', 'hrStorage', 'hrProcessor'] as $collector) {
		api_plugin_db_add_column('hmib', 'plugin_hmib_hrSystemTypes', ['name' => $collector . '_freq', 'type' => 'int(10)', 'NULL' => true]);
	}
}

/**
 * Adds the RAM size the agent reports (hrMemorySize, in KB) when it is missing.
 * 0 means the agent did not answer it. Also lets the memory use (memUsed) be
 * unknown: NULL where the agent does not report it, which older versions stored
 * as 0. Rows stored before keep their value. Called on install, upgrade, every
 * collection and for a remote's local tables.
 *
 * @return void
 */
function hmib_hrsystem_setup(): void {
	api_plugin_db_add_column('hmib', 'plugin_hmib_hrSystem', ['name' => 'hrMemorySize', 'type' => 'int(10) unsigned', 'NULL' => false, 'default' => '0', 'after' => 'memSize']);

	// Asked directly, as core caches what it knows of a table's columns.
	$column = db_fetch_row("SHOW COLUMNS FROM `plugin_hmib_hrSystem` WHERE Field = 'memUsed'");

	if (($column['Null'] ?? '') === 'NO') {
		db_execute('ALTER TABLE `plugin_hmib_hrSystem` MODIFY `memUsed` FLOAT NULL default NULL');
	}
}

/**
 * Creates the table of running collector processes, which every poller shares
 * in the main database, and adds the poller to one from an earlier version:
 * each poller numbers its launch placeholders from the same start, and two
 * hosts can run the same process id.
 *
 * @return void
 */
function hmib_processes_setup(): void {
	db_execute("CREATE TABLE IF NOT EXISTS `plugin_hmib_processes` (
		`pid` int(10) unsigned NOT NULL,
		`taskid` int(10) unsigned NOT NULL,
		`started` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`poller_id` int(10) unsigned NOT NULL default '1',
		PRIMARY KEY (`pid`, `poller_id`))
		ENGINE=MEMORY
		COMMENT='Running collector processes';");

	api_plugin_db_add_column('hmib', 'plugin_hmib_processes', ['name' => 'poller_id', 'type' => 'int(10) unsigned', 'NULL' => false, 'default' => '1']);

	if (!cacti_sizeof(db_fetch_row("SHOW KEYS FROM `plugin_hmib_processes` WHERE Key_name = 'PRIMARY' AND Column_name = 'poller_id'"))) {
		db_execute('ALTER TABLE `plugin_hmib_processes` DROP PRIMARY KEY, ADD PRIMARY KEY (`pid`, `poller_id`)');
	}
}
