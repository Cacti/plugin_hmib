# hmib

The hmib plugin is designed to collect SNMP information from Cacti Devices that
support the SNMP Host Resources MIB (HOST-RESOURCES-MIB).  This SNMP information
includes performance metrics like:

* CPU utilization

* Running processes

* Running applications

* Physical and Virtual Memory utilization

* Hardware details, with the size of each disk and a link from each network
  device to its interface graphs

* Device details

* Storage details, with the filesystem of each volume and whether it is
  read-only

* Installed software

This Host MIB information is stored in the Cacti database and grouped into a
series of Dashboards for Cacti Administrators to be able to view the status of
their Devices.  Once the plugin is enabled and its poller is turned on, it
discovers the Cacti Devices that answer for the Host Resources MIB and adds them
to hmib.  You can then classify each of the discovered Devices by operating
system, and when that step is completed properly, the Cacti 'Host MIB' tab will
report system usage by Operating System.

The hmib plugin also includes several Graph Templates that allow you to track
application memory and cpu utilization across your environment as well as
several other Cacti Graphs.

A few of these Cacti Graph Templates include script files that allow Cacti to
use the HMIB data for graphing instead of accessing the Cacti Devices directly
for that information.  This approach reduces Cacti polling times by removing the
latency of obtaining the information from the Device.

## Versions and compatibility

This README describes the `develop` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [Source branch](https://github.com/Cacti/plugin_hmib/blob/develop/INFO) | 4.1.0 | 1.2.29 |
| [Published v4.0.3](https://github.com/Cacti/plugin_hmib/releases/tag/v4.0.3) | 4.0.3 | 1.2.25 |
| [Published v4.0.2](https://github.com/Cacti/plugin_hmib/releases/tag/v4.0.2) | 4.0.2 | 1.2.25 |
| [Published v4.0.1](https://github.com/Cacti/plugin_hmib/releases/tag/v4.0.1) | 4.0.1 | 1.2.25 |
| [Published v4.0](https://github.com/Cacti/plugin_hmib/releases/tag/v4.0) | 4.0 | 1.2.25 |

Use the published release’s assets and tagged documentation when installing that
package. Branch code can include later changes, even when its version number
matches the release. Cacti’s own PHP and database requirements also apply.

Install this plugin in **`<cacti-root>/plugins/hmib`**, using the directory
name `hmib` rather than `plugin_hmib`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_hmib/blob/develop/CHANGELOG.md) for the version history.

## Requirements

* Cacti 1.2.29 or later.  The plugin's INFO file declares `compat = 1.2.29`, and
  Cacti's Plugin Management page shows it as 'Requires: Cacti >= 1.2.29'.  The
  current plugin supplies a compatibility helper for the Graphs tab on Cacti
  releases whose graph-template filter helper is otherwise loaded only by
  `graph_view.php`. This avoids the older undefined-function failure on 1.2.32.

* PHP 8.0 or later.  setup.php and hmib.php use union types, so they do not
  parse on PHP 7.4. Use the higher of the plugin and Cacti PHP requirements.
  The integration workflow covers PHP 8.2 through 8.5, with PHP 8.6 experimental.

* MariaDB or MySQL, the database Cacti itself uses.  The plugin creates its
  tables itself; see 'Database tables'.

* Devices with SNMP enabled in Cacti (an SNMP version other than 'None') whose
  SNMP agent implements the Host Resources MIB groups listed under 'SNMP data'.
  The plugin polls with the Device's own SNMP settings: version, community or
  SNMPv3 credentials, port, timeout and maximum OIDs per request.  The number of
  retries is Cacti's global 'SNMP Retries' setting.  The agent has to expose
  all of the Host Resources MIB, not only its system group; see 'Configuring
  the SNMP agent'.

* The Cacti poller.  The plugin starts its own poller at the end of every Cacti
  polling cycle, so Cacti's regular polling has to be running.

* Remote data collectors are supported.  The main server collects their Devices,
  or each remote collects its own; see 'Remote collectors'.

* Optional: the Alarm Manager plugin to deliver alerts, thold to handle
  threshold alerting, and maint to mute alerts in maintenance windows.  hmib
  works without any of them.

### Locks and high availability

Host MIB keeps the work that must not run twice at once (the main collector
run, and the collection of one Device, which a scheduled run and a Poll Now can
both ask for) in Cacti's process registry rather than in `GET_LOCK()`.  A named
lock lives on one database server, so it is neither shared by the nodes of a
Galera cluster or a proxy that spreads connections over them, nor kept across a
failover.  The registry is a table in the Cacti database, so it is shared by
every node once it is InnoDB with a unique key on the task.  Until then Host
MIB keeps its named locks, which are only safe when every Cacti connection goes
to one database server.  The run of a remote Data Collector is the exception:
it holds a named lock on the remote's own database.

#### The process registry must be InnoDB in an HA setup

| Cacti version | `processes` table | Action |
| --- | --- | --- |
| 1.3.0 and later | Converted to InnoDB with the unique `task` key by the 1.3.0 upgrade; each row records its host | None |
| 1.2.32 and later 1.2.x | Converted to InnoDB with the unique `task` key by Cacti itself, but its poller maintenance removes the live rows of other hosts (Cacti/cacti#9360) | Not supported for HA until that is fixed; Host MIB keeps its named locks — route every connection to one database server |
| 1.2.29 to 1.2.31 | Created as `MEMORY`, keyed on the pid | Convert it by hand, as below, before relying on Host MIB's locks in an HA setup |

On Cacti 1.2.29, 1.2.30 or 1.2.31 only, run the same change that 1.2.32 makes,
once, against the Cacti database, on one node and while the Cacti poller is
stopped (between polling cycles).  Run the three statements in this order:
Galera does not replicate changes to the rows of a `MEMORY` table, so the
table is made InnoDB first, and the `DELETE`, which keeps the newest row of any
task registered twice, then replicates before the unique key is added (it can
not be added while duplicates exist):

```sql
ALTER TABLE processes ENGINE=InnoDB;

DELETE older
	FROM processes AS older
	INNER JOIN processes AS newer
	ON older.tasktype = newer.tasktype
	AND older.taskname = newer.taskname
	AND older.taskid = newer.taskid
	AND older.id < newer.id;

ALTER TABLE processes ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`);
```

Each node converts its own `MEMORY` rows, and the `DELETE` replicates the rows
it removed rather than its condition, so nodes that held different
registrations still differ afterwards.  On a Galera cluster, stop the poller on
every Cacti host and run `TRUNCATE TABLE processes;` in place of the `DELETE`,
which empties the registry on every node before the key is added.

Check the result with:

```sql
SELECT t.ENGINE,
	(SELECT COUNT(*)
		FROM information_schema.STATISTICS AS s
		WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
		AND s.TABLE_NAME = t.TABLE_NAME
		AND s.INDEX_NAME = 'task'
		AND s.NON_UNIQUE = 0) AS task_key
	FROM information_schema.TABLES AS t
	WHERE t.TABLE_SCHEMA = SCHEMA()
	AND t.TABLE_NAME = 'processes';
```

which should report `InnoDB` and a `task_key` of 3.  Host MIB detects the
converted table and uses the registry from then on.  A Host MIB process keeps
the lock type it chose when it started, so convert the table between polling
cycles, or wait until the main run and the Device collectors already running
have finished, so that every holder switches to the registry together.  Do not
run it on other Cacti versions: later ones convert the table themselves.  A
single database server without failover does not need the change.

With more than one Cacti host sharing the database, Host MIB uses the registry
only on a Cacti whose registry records each row's host and whose poller
maintenance prunes only its own host's entries
([Cacti/cacti#9353](https://github.com/Cacti/cacti/pull/9353)).  Cacti 1.2.32
and later 1.2.x prune every entry whose process is not running on the local
host, including a collector still running on another host
([Cacti/cacti#9360](https://github.com/Cacti/cacti/issues/9360)), so Host MIB
keeps its named locks there.

## Installation

Just like any other Cacti plugin, untar the package to the Cacti plugins
directory, rename the directory to 'hmib', and then from Cacti's Plugin
Management interface, Install and Enable the plugin.  The same can be done from
the command line, in the Cacti directory:

    php cli/plugin_manage.php --plugin=hmib --install --enable

Installing the plugin:

* creates the database tables described below, with 28 operating system types
  and 51 Host Resources type names already in them;

* registers two realms, 'Host MIB Viewer' (hmib.php) and 'Host MIB Admin'
  (hmib_types.php and hmib_watch.php), and grants them to the Cacti 'admin' account.  Give them to
  other users from User Management: edit the user and open the Permissions tab;

* adds a 'Host MIB' tab to Cacti's top tabs for users who have the Viewer realm,
  an 'HMIB' section in the console menu with 'OS Types' and 'Watch Lists',
  and a 'Host MIB' tab on Cacti's Settings page.

After installing, turn the poller on: go to Cacti's Settings page, open the
'Host MIB' tab and check 'Host MIB Poller Enabled'.  It is off by default, and
until it is checked poller_hmib.php and poller_graphs.php exit with 'The Host
Mib Collection is Down!'.  On that page you can also set the collection
frequencies and the levels of parallelism, and turn on the automatic discovery
of Cacti Devices and the automatic creation of Graphs.

Once you have installed the hmib plugin, you need to install two Packages for
Graphing.  Both are in the plugin's templates directory and can be imported from
Import/Export, Import Templates, or from the command line:

    php cli/import_package.php --filename=plugins/hmib/templates/Host_Mib_Summary_Device.xml.gz

First you need to install the 'Host_Mib_Summary_Device.xml.gz' package.  This
Device Package installs a Device Template ('Host Mib Summary Device') and
associated Data Queries ('Host MIB - Summary Application Stats' and 'Host MIB -
Host Type Graphs') and seven Graph Templates to track roll-up statistics by OS
Type and by application name.  It also copies the script server scripts
ss_hmib_sum_apps.php and ss_hmib_htypes.php into Cacti's scripts directory and
their definitions into resource/script_server.

The second package to install is the
'Host_Mib_Device_Level_Application_Stats.xml.gz'.  This package includes a Data
Query ('Host Mib - Device Level Application Stats') to track Application memory
and CPU use at the individual Device level, the three 'Host MIB - Total App'
Graph Templates it uses, and the script ss_hmib_apps.php.  You will need to
manually add this Data Query to either the Device Template for your HMIB type
devices and Sync Templates, or manually add it to devices that you wish to track
specific memory and CPU stats by application.  For this specific Data Query, you
will either have to manually create the Graphs, or create an automation rule to
create the Graphs that you are interested in.

The scripts and script server definitions both packages install are kept, as
source, under templates/scripts and templates/resource/script_server; the
packages are built from those files.  When upgrading from an earlier release,
import both packages again so Cacti's scripts directory gets the current
scripts.
The Summary tab shows 'NOTE: Import the Host MIB Device Package to view Graphs.'
until every Data Query and Graph Template it links to exists: the two Data
Queries and the Device Template of the Summary package, and the 'SNMP - Get
Processor Information' Data Query and the 'Host MIB - Logged in Users' and 'Host
MIB - Processes' Graph Templates that come with Cacti's Net-SNMP Device
package.

### Automatic Graphs

If 'Automatically Add New Graphs' is set to something other than 'Never', the
poller starts poller_graphs.php after each collection.  The script runs when the
time since its last run is greater than the interval chosen in the setting.
When it runs, it:

* creates a Device named 'Summary Device' from the 'Host Mib Summary Device'
  template if one does not exist yet, and creates the Graphs of its Data Queries
  and Graph Templates;

* for every Host MIB Device that is up and enabled, adds the 'Host MIB - Logged
  in Users' and 'Host MIB - Processes' Graph Templates, and Graphs for the 'SNMP
  - Get Processor Information' Data Query and for the filesystems of the 'SNMP -
  Get Mounted Partitions' Data Query that report a size greater than zero.

The 'Host MIB - Logged in Users' and 'Host MIB - Processes' Graph Templates and
the two 'SNMP - Get' Data Queries are not part of hmib.  They come with Cacti's
Net-SNMP Device package; where one is missing, those Graphs are skipped.

### Upgrade

Replace the plugin files and open Cacti's Plugin Management page or the Host MIB
tab.  Upgrading to 4.1.0 also converts the plugin's MyISAM tables to InnoDB,
creates the alarm and watch list tables, adds hmib_watch.php to the 'Host MIB
Admin' realm, and removes the old `hmib_*_lastrun` settings of the collectors.
With thold 2.0 or later enabled, the next main poller run after the upgrade
imports the thold templates (see 'thold mode'); the upgrade itself does not.  When the version in INFO differs from the one Cacti has stored, the plugin
updates the stored version, enables its current hooks, adds the
`total_time` column to plugin_hmib_hrSWRun_last_seen if it is missing, removes a
retired `config_form` hook, and deletes the `tests` directory and `phpunit.xml`
from the plugin directory.  It also writes a warning to the Cacti log for every
top-level entry of the plugin directory that manifest.json does not list.

Before upgrading to 4.1.0, note that:

* **Threshold alerts start at once.**  The CPU, memory and storage levels
  default to 70% (warning) and 90% (critical), and are live from the upgrade.
  Without thold, the first collections can raise warnings across the fleet.  To
  start with them off, set the levels blank before you upgrade:

  ```sql
  REPLACE INTO settings (name, value) VALUES
    ('hmib_alert_cpu_warning', ''), ('hmib_alert_cpu_critical', ''),
    ('hmib_alert_memory_warning', ''), ('hmib_alert_memory_critical', ''),
    ('hmib_alert_storage_warning', ''), ('hmib_alert_storage_critical', '');
  ```

* **Remote collection is off.**  The main server collects every Device, also
  those of remote Data Collectors, until you turn on 'Remote Data Collectors
  Collect Their Own Devices'; see 'Remote collectors'.

* **thold mode covers existing graphs.**  With thold 2.0 or later enabled, hmib
  creates thresholds on every existing hmib CPU, storage and Process Count
  graph, at most 200 per poller run.  Process Count thresholds warn at 500 and
  are critical at 1000 processes.
* **The InnoDB conversion runs in the upgrade request.**  Upgrade in a quiet
  period; the larger the process tables, the longer it takes.  On the lab, where
  hmib collected two Devices, each table took under 0.1 seconds.

### Uninstall

Disable and Uninstall the plugin from Plugin Management, or from the command
line:

    php cli/plugin_manage.php --plugin=hmib --disable
    php cli/plugin_manage.php --plugin=hmib --uninstall

Uninstalling drops the plugin's tables, including watch rules and alarms, and removes its hooks and realms, and
its Intropage panels when Intropage is installed.  It also removes the run
times and heartbeats the pollers keep in Cacti's settings
(`hmib_autodiscovery_lastrun` and its per-Data Collector copies,
`hmib_automation_lastrun`, `hmib_watch_graphs_lastrun`, the retired
`hmib_<collector>_lastrun` and `hmib_poller_heartbeat_<id>`), so discovery runs
on the first poll after a reinstall.  It
leaves the saved 'Host MIB' settings, the indexes the plugin added to Cacti's
data_input_data and snmp_query_graph tables, and everything the two Packages
imported (templates, queries and script files).  The thold templates it imported
('Host MIB - CPU Utilization', 'Host MIB - Storage Used Percent' and 'Host MIB -
Process Count') and the thresholds made from them also
stay in thold; delete them in thold if you no longer want them.  The plugin's
tables in a remote Data Collector's local database also stay.

## Using the plugin

The Host MIB tab has these pages:

* Fleet Dashboard: cards for all Devices, or for one OS Type.  The Sites filter
  limits the cards to the Devices of the Cacti sites you select; 'No Site' is
  the Devices without a site (or whose site was deleted).  'All Sites', the
  first option, clears the other choices, choosing a site clears 'All Sites',
  and clearing every choice selects 'All Sites' again.  On Cacti releases that
  ship select2 the filter is Cacti's own 'N Selected' list, otherwise a
  jquery.multiselect list.  The OS Type and the sites are remembered
  for each user.  A card added in a later release joins a saved card layout
  once, at the end; removing it keeps it removed.

* Summary: statistics by OS Type, and by process name.

* Devices: one row per Device, with links to its other pages.  The Collection
  column shows whether its collectors got data; see 'Collection health'.

* Dashboard: cards for one Device.  The tab appears after you open it from a
  Device row.

* Processes: the processes running now, busiest first, with their CPU % (as a
  share of all of the Device's processors), CPU time, memory and its share of
  the Device's RAM, how long each has been running (days:hours:minutes), and
  its restarts and stops of the last 7 days, which link to its Process Events.
  SNMP does not report when a process started, so the time counts from the
  collection that first found its process id.  A search on Status finds the not
  runnable processes (on Linux, waiting on disk or stopped) and the invalid
  ones (zombies, and idle kernel threads); kernel threads are hidden unless
  Kernel Threads shows them, or the search has a Status, Type or Process, as
  Net-SNMP reports a zombie as a kernel thread.  Under the table are the number of processes, how many are not
  runnable or invalid, their memory and, for one Device, their CPU % and
  memory %.

* Storage, Hardware, Inventory (installed software).  In the Inventory, a
  search on Changed lists only the software installed or upgraded in that time
  (see 'Software changes').

* Use History: for each Device and process name, when the process was last seen
  and for how long (days:hours:minutes) it has been seen running: each scheduled
  performance collection adds one interval, except the first one of a Device and
  the first after it was down.  'Process History Retention' deletes the rows of
  processes not seen for that long.

* Process Events: when long-running processes started, stopped or restarted,
  and when a Device rebooted (see 'Process events'), the Software Changes view
  (see 'Software changes') and the Alarms view (see 'Alerting').

* Graphs: Graphs of the Host MIB Devices.

### Searching the lists

The Devices, Storage, Hardware, Processes, Use History, Process Events and
Inventory lists have the same search.  It is a list of conditions, each a field,
an operator and a value.  'Collapse filters' folds it to the search in words and
'Edit filters' opens it again; your browser remembers which you chose.

* Each list starts on its main field, such as Process.  Type some text and press
  Enter to search it, or choose another field first.

* For a Device and a process, enter the process, click AND, and choose Device in
  the new condition.  AND, OR and NOT add a condition, and Group adds conditions
  in parentheses.  Without a group, AND is done before OR.

* Choose a field such as Process, CPU %, Status or Site for a more exact search.
  Device, Hostname, Device ID, Process and Package suggest values as you type.

* A date field takes 'in the last' (30 minutes to 2 years), 'in the range'
  (such as this week or the previous month) or a date.  Process Events and
  Software Changes start with the last week.

* A number that was not measured, such as the CPU % of a process seen once,
  matches no comparison.

Search or Enter runs the search, and Clear goes back to how the list starts.  The
search is in the address of the page, so it can be bookmarked or sent to a
colleague, and links made before this search existed still work.  A search that
is not valid lists nothing, and says so.

Manage, Save Search keeps a search under a name, for that list.  It is yours alone unless you
make it global, which needs the Host MIB Admin realm; everyone can then use it.
'Start this list with it' makes it what the list opens with, and what Clear goes
back to, for you.  To change a saved search, save it again with the same name.

### Operating system types

Each Device is assigned an OS Type by comparing what it reports with the types
under HMIB, OS Types (needs the Host MIB Admin realm).  A type matches a
Device when the Device's sysDescr contains the type's 'System Description Match'
(SQL LIKE wildcards such as % are allowed) and its sysObjectID starts with the
type's 'Vendor snmp Object ID'.

* After every collection the poller applies every type in turn, to all Devices,
  so with overlapping patterns the type that comes last in the table wins.
  `php plugins/hmib/associate_os_type.php` does the same on demand.

* 'Rescan' gives the Devices that have no type the one the poller would: the
  last type in the table that matches.  It then adds a placeholder type
  named 'New Type' with version 'Unknown' for the sysDescr and sysObjectID of
  the Devices that still have none.  Rename those types and give them real
  patterns.  Rescan does not change a Device that already has a type.

* 'Export' downloads cacti_host_type_xport.csv.  Its first line is
  `"id","name","version","sysDescrMatch","sysObjectID"`, followed by one quoted
  line per type.

* 'Import' reads the same format.  The header line must contain the columns
  `name`, `sysDescrMatch` and `sysObjectID`; `id` and `version` are optional and
  other columns are ignored.  A row with the sysDescrMatch and sysObjectID of an
  existing type is skipped, or updates its name and version when 'Allow Existing
  Rows to be Updated?' is checked; the type keeps its id.  A new row is refused
  when another type has its id, and any row with too few fields, no name or
  neither pattern is.  An Export adds a `'` before a value that starts with `=`,
  `+`, `-`, `@` or `'`, and an Import takes it off.

#### Current operating systems

An install, and the upgrade from a version before 4.1.0, add OS types for the
current operating systems, each after the more generic types it refines:

* Windows: the role from the sysObjectID (workstation, server or domain
  controller) and the release from the build: Windows 10 1607 to 22H2,
  Windows 11 21H2 to 26H2, and Windows Server 2012 R2 to 2025 and 23H2.
* Linux, from the kernel release that Net-SNMP reports in sysDescr: the
  RHEL family by major release (8, 9, 10), with CentOS Stream, Oracle Linux
  UEK and Rocky Linux from CIQ kernels apart; Fedora; Ubuntu 20.04 to 26.04
  (including HWE kernels); Debian 11 to 14; SLES 12 SP5 and SLES / openSUSE
  Leap 15 SP4 to 16.1.
* FreeBSD 13 to 15, OpenBSD, NetBSD, DragonFly BSD, macOS 15 to 27, Oracle
  Solaris 10 to 11.4, illumos, OmniOS, SmartOS, AIX 7.2 and 7.3 with
  Net-SNMP, and VMware ESXi 8 and 9. pfSense, TrueNAS and McAfee Network DLP
  keep their own type, as does Proxmox VE with the tag below.

RHEL, Rocky Linux, AlmaLinux and Oracle Linux with the Red Hat kernel run the
same kernel, as do SLES and openSUSE Leap, so a kernel alone does not tell them
apart. [examples/hmib-sysdescr.sh](examples/hmib-sysdescr.sh) makes Net-SNMP
append `[os=<ID> <VERSION_ID>]` from /etc/os-release to the kernel information
in sysDescr, for example `[os=rocky 9.6]`, and the OS types then name the
distribution and its release. The script's header shows how to install it; it
runs each time snmpd starts.

[examples/hmib_os_types.csv](examples/hmib_os_types.csv) holds the same OS types
for 'Import', to add them to a version before 4.1.0. Import it without 'Allow
Existing Rows to be Updated?'. Its ids start at 100001 and follow its order, so
check first that no OS type has an id that high. The upgrade to 4.1.0 then
finds them all and adds none of its own. The poller gives the Devices their new
type after their next collection; `php plugins/hmib/associate_os_type.php` does
it at once.

### Collection frequencies per OS type

The OS type edit form under HMIB, OS Types, has a 'Collection Frequencies'
section with one choice per table.  'Use global setting', the default, takes the
frequency from the Settings page.  Whether a table is due is decided per Device,
from the last time it was attempted, successful or not.  The OS type CSV export
and import do not carry these frequencies.

### Settings

Cacti's Settings page, 'Host MIB' tab.  A frequency is Disabled, or 1, 5, 10 or
20 minutes, or 1, 2, 4 or 12 hours, or 1 day.

| Setting | Name | Default | Values |
|---------|------|---------|--------|
| hmib_enabled | Host MIB Poller Enabled | off | on, off |
| hmib_remote_collection | Remote Data Collectors Collect Their Own Devices | off | on, off; see 'Remote collectors' |
| hmib_autodiscovery | Automatically Discover Cacti Devices | on | on, off |
| hmib_autopurge | Automatically Purge Devices | on | on, off |
| hmib_history_retention_days | Process History Retention | Never Purge | Never Purge, 30, 90 or 180 days, 1 or 2 years |
| hmib_events_retention_days | Process Event Retention | 30 days | Never Purge, 7, 30, 90 or 180 days, 1 year |
| hmib_os_type_rows | Default Row Count | 10 | Cacti's row counts, or Default |
| hmib_top_types | Default Top Host Types | 10 | 5, 8, 10, 15 |
| hmib_top_processes | Default Top Processes | 10 | 5, 10, 20, 30 |
| hmib_concurrent_processes | Maximum Concurrent Collectors | 10 | 1, 2, 3, 4, 5, 10, 20, 30, 40, 50 |
| hmib_autodiscovery_freq | Auto Discovery Frequency | 5 minutes | a frequency |
| hmib_automation_frequency | Automatically Add New Graphs | Never | Never, 1 Hour, 12 Hours, 1 Day, 2 Days |
| hmib_hrSWRun_freq | Running Programs Frequency | 5 minutes | a frequency |
| hmib_hrSWRunPerf_freq | Running Programs CPU/Memory Frequency | 5 minutes | a frequency |
| hmib_hrSWInstalled_freq | Installed Software Frequency | 1 day | a frequency |
| hmib_hrStorage_freq | Storage Frequency | 1 hour | a frequency |
| hmib_hrDevices_freq | Device Frequency | 1 hour | a frequency |
| hmib_hrProcessor_freq | Processor Frequency | 5 minutes | a frequency |
| hmib_alert_email | Alert Email Addresses | (blank) | email addresses separated by commas; used only without Alarm Manager; blank sends none |
| hmib_alert_cpu_warning | CPU Warning Level (%) | 70 | a percentage up to 100; blank or 0 is off |
| hmib_alert_cpu_critical | CPU Critical Level (%) | 90 | a percentage up to 100; blank or 0 is off |
| hmib_alert_memory_warning | Memory Warning Level (%) | 70 | a percentage up to 100; blank or 0 is off |
| hmib_alert_memory_critical | Memory Critical Level (%) | 90 | a percentage up to 100; blank or 0 is off |
| hmib_alert_storage_warning | Storage Warning Level (%) | 70 | a percentage up to 100; blank or 0 is off |
| hmib_alert_storage_critical | Storage Critical Level (%) | 90 | a percentage up to 100; blank or 0 is off |
| hmib_alert_storage_ignore | Ignored Storage Volumes | `^/(snap\|run\|dev\|sys\|proc)(/\|$)\|squashfs\|tmpfs\|devfs` | a regular expression without delimiters; empty ignores none |
| hmib_alert_collection_failures | Collection Failures Before Alerting | 3 | 1 or more |

Auto discovery looks at the Cacti Devices that are enabled, not down, and have
SNMP enabled, and adds the ones that answer for the Host MIB system group.  With
'Automatically Purge Devices' on, data of Devices that were deleted from Cacti
is deleted too.

A discovered Device stays in hmib.  On each cycle its collectors run only while
SNMP is still enabled for it and it still answers for the Host MIB system group;
when it does not, the other walks are skipped.  When the walk of a table fails
or times out, or the database refuses its rows, the stored rows of that table
are kept.  An empty answer clears them only when the Device still answers a
sysUpTime request.

### Collection health

After every run of a collector the poller records its outcome for the Device in
plugin_hmib_collector_status: OK (the walk returned rows, and how many), No
Data (the agent answered but the table was empty) or Failed (the walk failed or
timed out, with the SNMP error, or the database refused the rows).  The last
successful run is kept, so a failing collector shows how old its data is.

* The Devices tab has a Collection column: OK, Incomplete (a collector failed or
  returned no data), Failing (the Device no longer answers for the Host MIB
  system group, so nothing else is collected) or Pending (nothing collected
  yet).  Its tooltip names the collectors with a problem, and it links to the
  Device's Dashboard.

* The Device Dashboard shows a notice above the cards when collection is
  Incomplete or Failing, and a Collection Health card with each collector's
  last outcome, row count, last success and, when it got no data, why.  Users
  whose card layout was saved before this card existed get it added once at the
  end; removing it keeps it removed.

* The Processes, Storage, Hardware and Inventory lists, when searched for one
  Device ID and empty, say why when that Device's collector got no data.

* Poll Now, on the Device Dashboard toolbar, collects every table of the Device
  straight away, whatever the collection frequencies, then updates its CPU,
  memory and OS type figures and reloads the Dashboard.  It needs the Host MIB
  Admin realm, counts as an attempt (the next scheduled collection of each table
  is one interval later), never raises or recovers an alarm, does
  not add use time to the Use History of the running processes, and is
  refused while the Device is being collected.  It runs
  `poller_hmib.php --host-id=N --force --manual --poll-token=T` in the
  background as the web server user, and logs who started it.  The token names
  the run, so the Dashboard waits for that worker to finish rather than for any
  collection of the Device, and says so if the worker stops part way.  For a
  remote's Device that the remote collects, it records no process events (the
  remote's next run does); see 'Remote collectors' for what it does while that
  remote is cut off.

No Data on a Device that certainly has processes or storage nearly always means
the agent's SNMP view hides that part of the Host Resources MIB; see
'Configuring the SNMP agent'.

### Process events

After each running-process collection the poller compares the processes of the
Device with the previous collection, by process name and process id, and
records events in plugin_hmib_hrSWRun_events.

A Device runs many short-lived processes, such as cron jobs, shells and the
Cacti poller's own children, that come and go between two collections.  To
keep them out, a process name is only followed once it is up: one of its
process ids was seen in two collections in a row.  Then:

* Stop: an up process has no instance left.
* Restart: an up process still runs, but none of its process ids survived, so
  every instance was replaced between two collections.  A worker pool whose
  workers change while its parent keeps running is not a restart.
* Start: a process becomes up after not being up, such as a new service or a
  stopped one that came back.  The processes already running when hmib first
  collects a Device are not reported as started.
* Reboot: at least 5 processes were up and 80% or more of them stopped or
  restarted at once.  This is recorded as one event without a process name.

Stop and restart events record how long the process had been up.  Events are
only as fine as the 'Running Programs Frequency': a process that stops and
starts again between two collections shows as a restart, and a process that
lives shorter than one collection interval is never followed.  Nothing is
compared when a collection fails or returns no processes.

The Process Events tab lists the events (the Events view) or, in the Stability
view, one row per Device and process with its restarts, stops and starts in the
chosen range, its last event and how long it ran on average before stopping or
restarting, most restarts first.  The Device Dashboard has a Process Events
card with the restarts and stops of the last 7 days and the latest events; its
header turns amber when a process stopped or restarted in the last day.
The Recently Restarted Processes card lists each process that restarted in the
last 24 hours, with its number of restarts and its last restart, latest first.
The Fleet Dashboard has the same card for the Devices in its scope, with the
Device of each process; it lists the 30 latest.
'Process Event Retention' deletes older events.

### Software changes

Each installed-software collection is compared with the one before it, by
package name: a name that appeared was installed and a name that went away was
removed.  Debian and Ubuntu name a package with its version and architecture
(`openssl_3.4.1-1ubuntu4_amd64`), so a removed and an installed name of the same
package and architecture count as one upgrade, which also shows the name it
replaced.  Other systems show installs and removals only, and a downgrade shows
as an upgrade.  The first collection of a Device records nothing, and a failed
collection is not compared.

The Process Events tab's Software Changes view lists the changes; a search on
Change finds those Installed, Upgraded or Removed.  Both dashboards have a Software Changes card:
the Device Dashboard's shows the Device's latest changes, and the Fleet
Dashboard's those of the last 30 days across the Devices in scope.  'Process
Event Retention' also deletes older software changes.

### Alerting

hmib delivers alerts through the Alarm Manager plugin (event contract version
1), which sends them on to email, Slack and so on.  Without it, hmib emails them to
'Alert Email Addresses' when that is set.  It raises these alarms:

| Alarm | Raised when | Severity | Recovers when |
|-------|-------------|----------|---------------|
| process_missing | a watch rule's process count is too low two collections in a row; see 'Watch lists' | the rule's | the count is met again |
| process_restart | a watch rule's process restarted or started, and has been up for less than the rule's 'Minimum Uptime' | the rule's 'Restart Severity' | it has been up that long |
| collection_failed | a collector fails (or a table comes back empty) 'Collection Failures Before Alerting' times in a row while Cacti shows the Device up | major | it succeeds |
| memory_sustained, memory_baseline, memory_rapid, memory_growth, memory_repeated | a watch rule's memory check is met; see 'Process memory' | the rule's | see 'Process memory' |
| device_reboot | the reboot rule of 'Process events' matches | warning | a single event, no recovery |
| cpu, memory, storage | use reaches the warning or critical level (CPU two collections in a row), while thold 2.0 or later is not enabled | warning, critical | use drops below the warning level |
| filesystem_read_only | a mounted filesystem that was writable turns read-only, as Linux does after a disk error; a mount read-only since it was first seen never raises | major | it is writable again, or no longer mounted |

Collection failures count for the system group on every Device, for running
processes only when a watch rule applies to the Device, and for storage and
processors only while hmib handles the thresholds.

**Thresholds.**  These apply only while thold 2.0 or later is not enabled.  CPU is the
average load of the processors, and raises an alarm only when it is at or over
a level two collections in a row.  Memory is the used RAM without buffers and
cache, as on the dashboard.  Storage is checked for each fixed disk or file
system volume that does not match 'Ignored Storage Volumes'.  A level saved
blank or 0 is off: no threshold, no alarm.  Settings changes take effect on the
next main poller run.

**Delivery.**  Each poller sends the alarms of its own Devices at the end of its
run.  A delivery Alarm Manager does not accept is retried for up to 24 hours,
then marked failed and logged; an event it rejects as invalid fails at once.
While Alarm Manager is not enabled, alarms are emailed to 'Alert Email
Addresses' with Cacti's mail settings, one mail per address, and retried the
same way until one address is accepted.  Left blank, alarms still show in hmib
and nothing is sent.  An alarm that was emailed also recovers by email, to the
addresses it was first sent to, and one that Alarm Manager has open waits up to
24 hours for it to be enabled again.

**Maintenance.**  With the maint plugin enabled, alerts of a Device in a
maintenance window are not sent and the Alarms view shows them as Suppressed.
A problem that is still there when the window ends is raised again.  A recovery
is sent only when its alert was, and the same way.

The Process Events tab's Alarms view lists open alarms first, then recently
closed ones, limited to the Devices you may see.  The Device Dashboard has an
'Open Alarms' card, and Intropage a 'Host MIB alarms' panel.  Alarms of a
disabled or down Device stay open, because its state is unknown.  Alarms of a
Device removed from Cacti are recovered.  Finished deliveries are deleted after
'Process Event Retention'.

### Watch lists

HMIB, Watch Lists ('Host MIB Admin' realm) names the processes that must
be running.  A rule has:

* a process name, as the Device reports it (case-sensitive, without any part
  after a '/'), matched exactly or with the wildcards * and ?.  Click the field to
  choose from the processes running now on the rule's Device or OS type, or type
  the name of one that is not running;
* an optional OS type and an optional Device, 'Any' by default;
* the minimum number running (default 1), a severity (default major), and a
  description that is sent with the alarm;
* optionally a 'Minimum Uptime', such as 15m (up to 24h), with its own severity;
  blank, the default, is off.  See 'Process restarts';
* optionally 'Watch Memory', off by default, which raises alarms on the memory
  of the matching processes: a static limit, a learned baseline, rapid growth,
  long-term growth and repeated use over a limit; see 'Process memory'.  Turning
  it off clears those conditions;
* 'Send Notifications', on by default.  When off, the rule's alarms still open
  and close in hmib, with Skipped as their delivery, but are not sent.  The
  recovery of an alarm that was already sent still is.  Turned on again, it
  applies from the next alarm: one that is already open is not sent.

A watch rule does not choose who is notified: the alarm rules of Alarm Manager
do.  They can filter on the source (hmib), the severity, the Device and the
summary, which holds the process name.  While Alarm Manager is not
enabled, a rule emails its own 'Email Addresses', or 'Alert Email Addresses'
when it has none.

Rules are checked after each successful running-process collection.  A failed or
empty one is never evaluated; a 'collection_failed' alarm covers that case.
Deleting or disabling a rule recovers its open alarms.

### Process restarts

Only the processes you choose raise restart alarms: those of a watch rule with a
'Minimum Uptime'.  A wildcard that matches every process is refused there.  The
rule raises an alarm when a matching process restarts, or starts, and keeps it open until the process has been up that long.
A process that keeps crashing so has one open alarm instead of one per restart.
The summary says how long the process ran before.

* Restarts are found as described in 'Process events', so a worker pool whose
  workers change while its parent keeps running raises nothing.
* A Minimum Uptime shorter than the 'Running Programs Frequency' still raises, and
  recovers at the next collection.  The uptime counts from the collection that
  first saw the process.
* Processes that already ran when hmib first collected the Device raise nothing
  until they restart, as their start is not known.
* After a Device reboot (as 'Process events' finds it), starts within the Minimum
  Uptime raise nothing; the device_reboot alarm covers it.
* While no matching process runs, an open alarm stays open.  Set 'Minimum
  Running' to 1 or more to be told that it is missing.
* When a wildcard matches several processes and the one that restarted is gone, the
  alarm stays open until the Minimum Uptime has passed without another start.
* Use it for services.  A process that is meant to be short-lived, such as a cron
  job, raises an alarm each time a collection finds it.

### Process memory

With 'Watch Memory' on, a watch rule has these checks.  Each is off until it is
turned on, and then shows its own fields.  Each has its own severity, which is
among the options 'Show Advanced Options' adds:

| Check | Raised when | Recovers when |
|-------|-------------|---------------|
| Static Limit | memory stays over a fixed number of MB for a time | it falls to the recovery level (90% of the limit) |
| Baseline | memory stays a percentage (20%) above the baseline of the Device for a time (30m) | it is back near normal, or someone clears or rebaselines it |
| Rapid Growth | memory climbs by a percentage (10%) within a time (1h) and, where a baseline is learned, is above its usual range | someone clears or rebaselines it |
| Long-term Growth | memory grew by a percentage over a long period, as with a slow leak | growth falls to the recovery level |
| Repeated Use | collections find it over a limit a number of times within a time | fewer do |

A baseline is optional: use a static limit alone if one number suits all Devices.

**Baselines.**  hmib learns what the process normally uses on each Device over
'Learn Over' (7 days by default), without the warm-up, and stores the average and
the usual range.  The first baseline of a Device is learned by itself, also when
the Device is added later.  After that it stays as it is: restarts, failovers and
upgrades do not change it.  While it is learned the Baseline check waits, and
rapid growth alarms on the climb alone.  The rule's page lists the baseline of
every Device and where it stands:

* *Still climbing while learned*: memory did not settle, which may be a leak.  The
  baseline is not used until you accept it or rebaseline.
* *Out of date*: the process name, match or measure of the rule changed.  The
  baseline is not used until you rebaseline.

**Clear and Rebaseline** need the 'Host MIB Admin' realm.  Open alarms of these two
checks have links for them in the Alarms view:

* *Clear* closes the rapid growth and baseline alarms of that rule on that Device.
  The baseline stays, and a new alarm needs as much of a climb again from where
  memory was when you cleared, until the process restarts.
* *Rebaseline* does the same and learns the baseline again, for example after an
  application change that uses more memory.  It is also on the rule's page, for
  chosen Devices, and in the actions of Watch Lists, for all Devices of a rule.  Who
  asked for it, when, and the baseline before are kept.  Rebaselining during a
  leak makes the leak the new normal.

Rapid growth alarms stay open when memory drops or the process restarts, so that
someone looks at them.  Untick 'Keep Open Until Cleared' to let them recover once
memory no longer climbs.

Things to know:

* A wildcard rule has one baseline per Device for everything it matches.
* A CPU/memory collection that runs without a running-process collection stores a
  new process without its name.  While the Device has such a process, a rule that
  matches no running process is not checked and its alarms stay as they are, and a
  rule that adds up all processes and still matches some can raise but, except on
  a restart, recovers nothing.  This lasts until a running-process collection has seen those
  processes.  A rule is left unchecked only while its last reading is no older than
  'Missed Process Collections Allowed' permits at the longer of 'Running Programs
  Frequency' and 'Running Programs CPU/Memory Frequency'.  Neither applies while
  'Running Programs Frequency' is Disabled, or once the last good running-process
  collection is older than that setting permits at that frequency.
* 'Within' of rapid growth should span at least six collections: 30 minutes at the
  default of 5 minutes.
* For a Device of a Remote Data Collector, Clear and Rebaseline take effect at its
  next collection.  A collector that is cut off from the main server learns its own
  baselines until it is back.
* Acknowledging an alarm in Alarm Manager does not clear it in hmib.

### thold mode

thold mode requires thold 2.0 or later.  While it is enabled it handles
threshold alerting.  hmib raises no CPU, memory or storage alarms of its own,
and closes the open ones as 'threshold alerting moved to thold'.  Disable thold
to get hmib's own thresholds back.  With an older thold enabled, hmib keeps
alerting natively.

Choose who is notified on each Device's page: set 'Threshold Up/Down Email
Notification' to 'List Below' (or 'Global and List Below') and pick its
'Notification List'.  On every main poller run hmib gives the thresholds made
from its templates that list, the same one thold mails when the Device goes
down or up.  A Device without one, or whose list is disabled or has no email
addresses, **notifies nobody**.  A threshold you unlink from its template in
thold keeps the list you give it.  thold 2.1 has no Alarm Manager integration,
so these alerts are thold's emails, not Alarm Manager or Slack.  The other hmib
alarms still go through Alarm Manager.

On every main poller run hmib imports any of its thold templates that are
missing and creates missing thresholds (at most 200 per run) on the graphs of
its Devices.  Graph automation does not have to be on, but a CPU, volume or
process count without a graph has no threshold, and so no alert.  The templates
are:

* Host MIB - CPU Utilization, with the CPU levels;
* Host MIB - Storage Used Percent, with the storage levels, on the volumes that
  are not ignored;
* Host MIB - Process Count, warning at 500 and critical at 1000 processes.

There is no memory template; create a memory threshold in thold if you want one.
A metric with both levels off gets no thresholds, and existing ones are disabled.

Changing an hmib level or the list applies the template again to the thresholds
made from it.  That overwrites changes made to them, and re-enables a threshold
disabled by hand, unless template propagation is turned off on that threshold.
A deleted threshold is created again on the next run.

### Remote collectors

The setting 'Remote Data Collectors Collect Their Own Devices' (Settings, 'Host
MIB' tab) decides who collects the Devices of a remote Data Collector.  It is
off by default: the main server collects every Device, also those of remotes, so
it has to reach them with SNMP.

Turn it on to have each remote collect its own Devices, write to the main Cacti
database and send its own alarms.  A remote whose main server goes out of reach
then keeps collecting and alerting.  Before you turn it on:

* Every enabled remote has to run Host MIB.  The main server leaves a remote's
  Devices to it whether it runs or not, so the Devices of a remote that does not
  run Host MIB are collected by nobody.  The main server still collects those of
  a disabled Data Collector.

* Install Alarm Manager on each remote, set up to send from there, and maint if
  you use maintenance windows.  A remote sends the alarms of its Devices through
  its own Alarm Manager, connected or not; the main server does not send them
  for it.  Without it, they are never sent.

* Leave the remote's 'Sync Interval' (Data Collectors page) enabled.  Cacti's
  sync brings the remote the settings, OS types, watch lists and maintenance
  windows it needs to work alone.

A remote can only work alone once it holds a complete copy: those settings from
a sync, and the state of its Devices, which it copies on every run that reaches
the main server.  Until then a run that cannot reach the main server is skipped.

**During an outage** the remote collects into its local database and raises and
sends alarms as usual.  While thold 2.0 or later handles the thresholds, it
raises no CPU, memory or storage alarms.  The main server's pages keep showing
what they held before the outage, except for a Device you Poll Now there.

**After reconnecting**, the remote sends its alarms and process events to the
main server, then collects into the main database again.  That is usually one or
two runs later, as Cacti first sends its own stored data and the remote stays on
its local database until then.  The main server does not send again what the
remote's Alarm Manager already accepted.
What the remote collected during the outage (such as storage, processor and
process figures, and installed software) stays on the remote and never appears
on the main server.  Software changes during the outage show on the main server
from its first installed-software collection after the outage, at that time.

Limits:

* When the network drops packets instead of refusing the connection, the run in
  progress gives up after about 2 minutes, and local collection starts after
  that.  Each run then starts about 12 seconds late, as Cacti tries the main
  server first.

* Update hmib on the main server first.  When the main server refuses the alarms
  and process events of a remote with a newer version, the remote stays on its
  local database, with a warning in the log on every run, until the main server
  is updated.

* Use History does not count the time a remote was cut off.

* A cut-off remote still applies 'Process Event Retention': the main server
  never gets process events, or records of finished alarm deliveries, that grew
  older than that during the outage.  With 'Never Purge', they stay until the
  remote reconnects.

* Poll Now runs on the web server that takes the request.  From the main server
  it collects a remote's Device itself, over SNMP, even while the remote is cut
  off; from a cut-off remote it collects nothing.

* Switching the setting off during an outage makes both servers collect: a
  process event can be recorded twice, and an alarm that both raised can stay
  open in the remote's Alarm Manager.

After you switch the setting off, keep Host MIB running on the remotes: an alarm
a remote raised is still updated and recovered through that remote's Alarm
Manager.  Purging, summaries, graph automation and Intropage stay on the main
server; only a cut-off remote purges its own events and alarm history.

### Intropage integration

When the Intropage plugin is installed, every Fleet Dashboard card, and the open
alarms, is also an Intropage panel that users can add to their dashboards.  Every panel is one
Intropage column wide (quarter-panel) and starts at the normal height:

| Panel id | Title |
|----------|-------|
| hmib_fleet_overview | Fleet Overview |
| hmib_fleet_utilization | Resource Utilization |
| hmib_fleet_status | Device Status |
| hmib_fleet_storage | Storage Utilization |
| hmib_fleet_uptime | Uptime Distribution |
| hmib_fleet_ostypes | OS Type Distribution |
| hmib_fleet_top_cpu | Top Processes by CPU |
| hmib_fleet_top_memory | Top Processes by Memory |
| hmib_fleet_restarts | Recently Restarted Processes |
| hmib_alarms | Host MIB alarms |

Like Intropage's own panels, a panel shows as many rows as the user's
Intropage 'Number of lines' allows (twice as many at double height, three
times at triple).  Every table, list or bar row, and every line of two
summary tiles, counts as one row.  When a card has more, the panel ends with
a '+N more' line that opens the Fleet Dashboard.

The panels are registered when the plugin is installed, checked on every poller
run (they are registered again only when their definitions or the plugin
version change, or Intropage lost some of them), and removed when the plugin is
uninstalled.  They are per-user panels (PANEL_USER) refreshed every 5 minutes:
each shows the card for all OS Types and only the Devices the user may see,
and a user without the 'Host MIB Viewer' realm sees a notice instead.  The
panel's alarm follows the card: red for a Down state, yellow for a warning,
green when all is well and grey when the card has no severity.  Each panel
starts with a link to the plugin's css/hmib.css, whose rules are all scoped to
hmib classes, for the card tables that the Card API stylesheet Intropage loads
does not style.

Each panel declares a `site` request variable (type `numeric_list` when the
installed Intropage supports it, otherwise `string`; default `-1`).  The type
is part of the panel definitions, so upgrading Intropage registers the panels
again with the new type on the next poller run.
Its value is a comma separated list, or an array, of Cacti site ids: `-1` or
empty is All Sites, `0` is No Site, a positive number is that site, and values
combine (for example `3,7,0`).  Intropage passes it to the update function as
`$panel['vars']['site']`; without it a panel shows All Sites.  The update
function always saves its result with save_panel_result(): for a filtered
dashboard Intropage marks the panel transient and keeps that result out of
the stored panel row (Cacti/plugin_intropage#512), and poller runs pass no
filter.

### SNMP data

The collectors walk these parts of the Host Resources MIB, each at its own
frequency, plus the MIB-II system group (sysDescr, sysObjectID, sysUpTime,
sysContact, sysName, sysLocation):

| Collector | OID |
|-----------|-----|
| System | .1.3.6.1.2.1.25.1 (hrSystem), memory size from .1.3.6.1.2.1.25.2.2.0 |
| Running programs | .1.3.6.1.2.1.25.4.2.1 (hrSWRunTable) |
| Running programs CPU and memory | .1.3.6.1.2.1.25.5.1.1 (hrSWRunPerfTable) |
| Installed software | .1.3.6.1.2.1.25.6.3.1 (hrSWInstalledTable) |
| Storage | .1.3.6.1.2.1.25.2.3 (hrStorageTable), then the filesystems from .1.3.6.1.2.1.25.3.8.1 (hrFSTable) |
| Devices | .1.3.6.1.2.1.25.3.2.1 (hrDeviceTable), with .1.3.6.1.2.1.25.3.4.1.1 (hrNetworkIfIndex) and .1.3.6.1.2.1.25.3.6.1 (hrDiskStorageTable) |
| Processors | .1.3.6.1.2.1.25.3.3.1 (hrProcessorTable) |

A process's CPU % is computed from hrSWRunPerfCPU, the CPU time it used,
between two performance collections, so it shows '—' until the second one
after the process started.  It also shows '—' when it was measured more than
three performance collections ago, as when the Device stopped answering, and
while the performance collection is disabled.  A Poll Now within 30 seconds
of the last measure keeps it, as Net-SNMP answers from a 30 second cache.
That cache also makes a measure up to 30 seconds off: about 10% of the
default 5 minute frequency, but up to half of a 1 minute one, where a busy
single-threaded process can show well over 100% of one core.  Keep the
performance frequency at 5 minutes or more when the figures must be exact.

The memory size is the agent's hrMemorySize when it answers, and otherwise the
largest hrStorage row of type RAM.  bsnmpd (FreeBSD, pfSense, OPNsense) also
lists its kernel memory zones as RAM, some with sizes in terabytes, so only
hrMemorySize gives its real size.  Memory and swap use are computed from the
hrStorage rows of type RAM and virtual memory.  Memory use leaves out the
'Memory buffers' and 'Cached memory' rows, when the agent reports them.  When
the agent reports hrMemorySize, only a RAM row of about that size is all of the
RAM.  bsnmpd reports no row of all the RAM in use, so its memory use is not
known, and is shown as N/A and left out of averages, alarms and forecasts.
Net-SNMP lists its virtual memory (RAM plus swap) and its swap space both as
virtual memory, so when a virtual memory row's name starts with 'swap', only
those rows are swap.

### Configuring the SNMP agent

The agent has to expose the whole Host Resources MIB (.1.3.6.1.2.1.25) and the
MIB-II system group (.1.3.6.1.2.1.1) to the community or SNMPv3 user that Cacti
polls with.

The Net-SNMP `snmpd.conf` that Debian, Ubuntu and some other distributions ship
only exposes a `systemonly` view:

```
view   systemonly  included   .1.3.6.1.2.1.1
view   systemonly  included   .1.3.6.1.2.1.25.1
rocommunity  public default -V systemonly
```

With that view hmib discovers the Device and detects its OS type, but every
other Host Resources table is hidden.  The Device then shows no running
processes, storage, processors, devices or installed software, and 0 CPUs and 0
memory.  A walk of the running programs table from the Cacti server shows the
problem:

```
$ snmpwalk -v2c -c public 127.0.0.1 .1.3.6.1.2.1.25.4.2.1.2
iso.3.6.1.2.1.25.4.2.1.2 = No more variables left in this MIB View (It is past the end of the MIB tree)
```

The simplest fix is to add the whole Host Resources MIB to that view in
`/etc/snmp/snmpd.conf` and restart snmpd:

```
view   systemonly  included   .1.3.6.1.2.1.25
```

[examples/snmpd.conf.example](examples/snmpd.conf.example) shows this and a
dedicated read-only view limited to the Cacti poller, for SNMPv2c and SNMPv3.
After the change the walk above lists the names of the running processes.  Each
collector then picks up its table at its own frequency (see 'Settings'): with
the defaults, the Storage and Hardware tabs can stay empty for up to an hour and
installed software for up to a day.  To collect everything for one Device right
away, use Poll Now on its Dashboard (see 'Collection health'), or run
`php plugins/hmib/poller_hmib.php --host-id=N --force --manual` as the user
Cacti runs as (see 'Command line').

### Database tables

Created on install, dropped on uninstall: plugin_hmib_hrDevices,
plugin_hmib_hrProcessor, plugin_hmib_hrSWInstalled, plugin_hmib_hrSWRun,
plugin_hmib_hrSWRun_ignore, plugin_hmib_hrSWRun_last_seen,
plugin_hmib_hrSWRun_events, plugin_hmib_hrSWRun_state, plugin_hmib_hrStorage,
plugin_hmib_hrFS, plugin_hmib_hrSWInstalled_events, plugin_hmib_hrSystem,
plugin_hmib_hrSystemTypes, plugin_hmib_types, plugin_hmib_searches,
plugin_hmib_collector_status, plugin_hmib_alarms, plugin_hmib_alarm_outbox and
plugin_hmib_watch are InnoDB tables; plugin_hmib_processes, which tracks the
collector processes, is a MEMORY table.

A remote that collects its own Devices also has these tables, and
plugin_hmib_sync_outbox (changes waiting to go to the main server), in its local
database.  They stay there after an uninstall.

### Command line

The scripts are run by the plugin; you can also run them by hand, in any
directory, as the user Cacti runs as.  All of them print their version with
`--version`, and their usage with `--help`.

    php plugins/hmib/poller_hmib.php [-M] [-f] [-fd] [-d]
    php plugins/hmib/poller_hmib.php --host-id=N [--seed=N] [-f] [--manual] [-d]

poller_hmib.php is started by Cacti at the end of every polling cycle with -M,
the master process.  It runs the auto discovery (checking several Devices at
once, newest first) and the collectors that are due, starts one child process
per Device (up to the Maximum Concurrent Collectors),
waits for them, assigns the OS Types, and then starts poller_graphs.php.  It
holds a database lock for the whole run, so a master started while another is
running exits.  Auto discovery, launching children and waiting for them all
stop 10 minutes after the master started.  A child is started with
`--host-id`; it holds a lock for its Device, so a second child for the same
Device, from the master or from Poll Now, exits.  `-f` or `--force` runs every
collector whatever its frequency, `--manual` then updates the Device's CPU,
memory and OS type figures as the master does for all Devices and adds no use
time to the processes' Use History, `--poll-token` names the Poll Now run the
child reports its progress to, and `-d` or `--debug` prints more.  `--key` and `--start` are
passed from the master to the child, and `-fd` or `--force-discovery` is
accepted and has no effect.  A remote that cannot reach the main server also
passes `--cut-off`, which makes the child use the remote's local database.

    php plugins/hmib/poller_graphs.php [--force] [--debug]

Creates the Summary Device and the Graphs described under 'Automatic Graphs'
when 'Automatically Add New Graphs' is due; `--force` runs it regardless.

    php plugins/hmib/associate_os_type.php [--debug]

Assigns the OS Types to all Devices, as described under 'Operating system
types'.

## Benchmark

tests/bench/ measures collection time against simulated SNMP agents (snmpsim).
[tests/bench/README.md](tests/bench/README.md) explains the simulator data and
containers.  The tests directory is removed by an upgrade, so copy it back to
the installed plugin first.  Then, from plugins/hmib/tests/bench on the Cacti
server:

    php bench_devices.php add --count=400 --target=<simulator host>
    php bench_run.php --count=400 --mode=gated
    php bench_run.php --count=400 --mode=sweep
    php bench_devices.php remove

The gate: 400 devices with every table except installed software
(hrSWInstalled) due are collected in under 60 seconds, with nothing failed or
empty, in 3 runs.  The installed software sweep is timed separately against 300
seconds.

Every main run ends by starting poller_graphs.php in the background.  With `-f`
it is started with `--force` and creates graphs even when graph automation is
off.  bench_run.php does not use `-f`; turn graph automation off, or let it
finish between runs.

Results on the lab (Cacti 1.2.32 with MariaDB on one 4-core, 8 GB server; six
snmpsim containers on a separate 6-core host), December 2026:

| Devices | Maximum Concurrent Collectors | gated (3 runs) | sweep |
|---|---|---|---|
| 400 | 30 | 58.5, 58.1, 58.1 s: passes | 80.3 s: passes |
| 400 | 10 | 64.2, 64.8, 64.4 s | |
| 500 | 30 to 50 | 72.6 to 74.6 s | |
| 500 | 10 | 80.3 to 81.7 s | 103.3 s |

Nothing failed and nothing was empty in any run.  With 30 or more collectors
the Cacti server's CPU is the limit: hmib starts one PHP process per Device,
and booting Cacti costs about 0.14 s of CPU of the 0.39 s a Device takes.  The
simulators alone need 49 s to answer the gated tables of 500 devices.  A
larger fleet needs more CPU on the Cacti server, a longer polling window, or
a higher 'Maximum Concurrent Collectors' than the default 10.

## Translations

The text domain is 'hmib'.  The translation sources are the .po files in
locales/po (23 languages) and the template locales/po/cacti.pot; the compiled
.mo files are in locales/LC_MESSAGES.  locales/build_gettext.sh rebuilds the
template, merges it into every .po file and compiles the .mo files.  It needs GNU
gettext (xgettext, msgmerge and msgfmt) and `realpath`.  A pull request that
changes translatable strings has to include the updated locales/po/cacti.pot.

## Development

The tests are Pest tests that run inside a Cacti checkout, with the plugin in
its plugins directory and Cacti's Composer packages installed (the checkout's
include/vendor/autoload.php is loaded by tests/bootstrap-unit.php).  The file
tests/.cacti-version holds `1.2.x` or `develop`, or the exact version of the
checkout.  From the Cacti directory:

    include/vendor/bin/pest --configuration=plugins/hmib/phpunit.xml

The tests replace Cacti's database and request functions with stubs and do not
need a database.  With Xdebug, to measure coverage:

    php -d xdebug.mode=coverage include/vendor/bin/pest --configuration=plugins/hmib/phpunit.xml --coverage-clover=plugins/hmib/coverage/clover.xml

From the plugin directory:

    php tests/bin/validate-manifest.php
    php tests/bin/check-i18n-pot.php <base-ref>
    php tests/bin/patch-coverage.php coverage/clover.xml <base-ref> 100

validate-manifest.php checks the top-level entries of the plugin directory
against manifest.json (run it before creating a coverage directory, or remove
the directory).  check-i18n-pot.php fails when translatable strings changed
since `<base-ref>` and locales/po/cacti.pot did not.  patch-coverage.php fails
when less than the given percentage of the lines changed since `<base-ref>` is
covered by the Clover file; hmib.php, hmib_types.php and poller_hmib.php cannot
be loaded by the tests and are not measured.

GitHub Actions (.github/workflows/plugin-ci-workflow.yml) runs on pushes and
pull requests to main and develop.  It installs Cacti 1.2.x and the plugin on a
MariaDB 11.8 database with PHP 8.2 through 8.5 (plus an experimental PHP 8.6
job), checks the manifest, runs
`php -l` on every PHP file, runs the tests, and then runs a Cacti poller cycle.
On pull requests it also runs the gettext check and, in three more PHP 8.4 jobs
that each take a part of the tests (security, unit and integration; the slow
end-to-end files, tagged with the Pest group `slow`; the other end-to-end
files), records with pcov which lines every test ran.  A last job merges
what they recorded and fails when a changed line was not run
(tests/bin/merge-coverage.php and tests/bin/patch-coverage.php).

## Bugs and Feature Enhancements

Bug and feature enhancements for the hmib plugin are handled in GitHub, at
https://github.com/Cacti/plugin_hmib.  If you find a bug, first search the Cacti
forums for a solution before creating an issue in GitHub.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
