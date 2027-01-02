ChangeLog

--- 4.1 ---
* security#138: The packages in templates still install the data query scripts that paste a process name into their SQL. The plugin now replaces those exact files with its fixed ones, on upgrade and hourly, and logs a warning when it may not write them
* issue#136: A Device deleted while the Host MIB poller runs no longer leaves a process lock that holds up collection for up to 10 minutes
* issue#136: When the database refuses the rows of a collection, the Device's stored rows of that table and their alarms are kept and Collection Health shows Failed; before, the stored rows were deleted and the collection counted as OK
* issue#136: On the current Cacti 1.2.x the link from a Host MIB row to its Device lost the Device id; it opens the Device again
* issue#136: Collecting running processes no longer reads and locks the whole running-process table for each Device: it is now indexed by Device
* issue#136: Memory use no longer counts buffers and cache, so Linux Devices show lower memory use than before
* issue#136: Cacti/cacti#5282 Fall back to SNMP in the Host CPU and Disk scripts when Host MIB has no data for a Device
* issue#138: A collection of process CPU and memory without any memory values now counts as failed; before, every process was stored as using no memory
* issue#142: The OS type Rescan gives a Device without a type the one the poller gives it, the last matching type in the table, with the sysObjectID matched from its start; before, it took the first match, so a Device could show a more generic type, such as Linux instead of Ubuntu, until the next collection
* issue#143: The CPU hours of the Running Processes view, its totals and the Summary's process table were 100 times too high: hrSWRunPerfCPU counts centiseconds, not seconds. They are now shown with two decimals
* issue#144: Clicking a column header of the Processes tab did nothing but put the cursor in the search box; it sorts the table again
* issue#145: The Process filters of the Process Events, Use History, Running Processes and Devices views, and the Fleet Summary's links to them, keep a process name such as (sd-pam) or c++ whole: they dropped or replaced its punctuation, so the name matched nothing.
* issue#148: A Device's time (hrSystemDate) and the install dates of its packages (hrSWInstalledDate) were stored as the time of the collection: an agent answers them as hex octets, which the plugin could not read. They are now read in every form an agent answers them, with their time zone, and a date the agent does not know is left empty (Unknown on the Device Dashboard), not set to the collection time. The upgrade lets these columns be empty and stops the database from setting them to the time each row is written
* issue#148: The uptime of a Device kept only its days: a walk answers it as days:hours:minutes:seconds, and the plugin stored the first number. The views read that number as hundredths of a second, so the Devices view showed an uptime of 000:00:00. The uptime is now stored in hundredths of a second
* issue#151: Filtering the Hardware tab by Device now lists that Device's hardware; before, it showed No Hardware Found for every Device
* issue#154: The default 'Windows Version 6.3' OS type is now named Windows Server, version other. It was named Windows 2016 Server but matched Windows Server 2012 R2 and every later Windows Server, which now have OS types of their own; a name an administrator gave it is kept
* issue#154: The default CentOS OS type is removed, unless an administrator changed it or a watch rule uses it: it looked for 'centos' in the kernel, which no CentOS kernel has but CentOS Plus of CentOS 7 and before, and the RHEL family OS types cover those
* issue#154: The OS Types list sorts on every column of a multi-column sort (shift-click on a second column header); it sorted on the first column only
* issue#156: When the agent leaves out the name of an installed package, the collection counts as failed and the Device's stored software is kept; before, the package was stored as '0' and Software Changes showed it removed and installed again
* issue#157: On Cacti 1.2.29, the Device Dashboard and the Watch List stopped with an error on texts that have a percent sign, such as how full the process table is or a watch rule's memory growth; the texts of threshold and memory alarms had the same fault
* issue#157: The OS Types list stopped with an error when its kept sort was a column it does not show
* issue#158: Saved searches of the same name, which an earlier development version could keep, are renamed on upgrade to a name that no other search has, so none is lost; until the poller has done so after an update of the files, saving a search shows an error instead of adding a second one of its name
* issue#160: Watch rules keep muted alarms quiet on deletion and retry failed delivery lookups. Memory alarms wait for complete process samples over the full observation period.
* issue#162: The CI recovery test uses a loopback SNMP view exposing Host Resources tables instead of the restricted default
* issue#162: Rescan keeps surviving placeholder OS type IDs and Device assignments reserved, and CSV import preserves surrounding spaces in names
* issue#162: Poll Now migrates memory summaries only while holding the setup lock and asks for a retry if the column is not ready
* issue#162: Disconnected Data Collectors clear their own down Devices' collection times so recovery collects immediately
* issue#162: A successful storage walk without RAM or swap clears stale memory capacity when the system reports no usable size; ambiguous SNMP failures keep the last reported RAM size
* issue#162: The Storage tab showed the used and total sizes of most volumes too small: it read the counts of allocation units the agent reports as KB, so a volume of 4 KB units showed a quarter of its size. Used (MB) and Total (MB), their sort and the search on them now count the allocation units in bytes, and the allocation unit column, which shows bytes, is now named Alloc (Bytes)
* issue#162: The Fleet Dashboard's Storage card counted the RAM, swap, buffers and cache an agent lists among its storage as volumes, in the number of volumes, their capacity and their used %. It now counts fixed, removable and network disks, flash memory and filesystems only
* issue#162: Swap was counted twice on Net-SNMP agents, which list their virtual memory (RAM plus swap) and their swap space both as virtual memory: the Devices view and the dashboards showed the sum of both sizes and of both percentages, such as 31.5G and 128% for 8G of swap 51% in use. Only the rows named swap count now, when there are any, and the swap use is the bytes in use over the swap size
* issue#162: A memory use the agent does not report, as on pfSense and other bsnmpd agents, was shown as a green 0%, and gave a far-off estimate of when a growing process fills the memory. It is now unknown: N/A in the Devices view, the OS type summary and the Device Dashboard, U (no value) in the OS type graphs, left out of the averages, and never raising or estimating from it. The memory use of a Device that is down or disabled is unknown too, so it no longer pulls the OS type averages down. A RAM size at the most the agent can report (2 TiB) is taken as not reported, and the size of the agent's RAM row is shown instead. The plugin also replaces its earlier copy of the OS type graph script (scripts/ss_hmib_htypes.php) in Cacti's scripts directory, unless an administrator changed it. The upgrade lets the memory use column be empty; values stored before stay until the next collection replaces them
* issue#162: After a Device was down or disabled, its Storage, Hardware and Running Processes stayed empty for up to their collection frequency (an hour by default) once it was back, while Collection Health still showed OK: the rows were deleted, but the collectors waited for their next turn. They now collect at the first poll after the Device is back. The first performance collection of a Device, the first after it was down or after a failed one, and a failed one add no time to its Use History, as no interval of use came before it
* issue#162: A Rescan of the OS Types left the Devices of the 'New Type' placeholder types it deletes, and of any other deleted OS type, on a type that no longer exists, so they were never matched again. It now matches them again. A placeholder it makes again for the same Devices keeps its id, so its watch rules still apply, and it names the watch rules of a placeholder it removes because its Devices now have another OS type. The page shows the Rescan's messages again: they were used up before the list reloaded
* issue#162: The OS type CSV import gave a new type the id of another type, which mixed up their Devices and watch rules; such a row is now refused, a row with an empty id gets a new one, and the id of an existing type is never changed. The notes on the import page list the id column, and a file saved with a byte order mark (as Excel does) is read. A value with a line break in it is read whole, and a row with too few fields, with neither match pattern or with an id over 2147483647 is refused. A row that ends before the version column leaves the version of an existing type (the result shows that version), and a new type that takes the id of a deleted one names the watch rules that apply to it again
* issue#162: Saving an OS type with the System Description Match and Vendor snmp Object ID of another type overwrote that type, also when creating one, and an edit with a blank name or duplicate patterns said 'Save Successful'; such a save is now refused with a message. Duplicating a type twice overwrote the first copy; each copy now gets patterns of its own (--dup--, --dup2--, ...)
* issue#162: An OS type CSV export imported again added a ' to the values starting with =, +, - or @ (such as the --dup-- patterns of a copy); the import now takes off exactly what the export adds, and the notes on the import page say so
* issue#162: The OS type import page raised a JavaScript error; the import itself, with its file upload, works as before
* issue#162: The delete confirmation of OS types now names the watch rules that apply to those types only: once the types are deleted those rules match no Device and raise no alarm
* issue#162: The Fleet Dashboard's Uptime Distribution showed how long the SNMP agent had been running, which restarts with the agent, not how long the host had been up as the Devices tab shows. It now uses the host's uptime (hrSystemUptime), and the agent's only for a Device that does not report it, also once a Device stops reporting it
* issue#162: The Avg Memory and Max Memory columns of the Summary process table divided KBytes by 1000 and could show a second unit, such as '1.09 K MB'. They divide by 1024 and show MB only
* issue#162: On the Midwinter theme in light mode, the card tools, the drag handle and the Poll Now icon of the Device Dashboard were near-white on light grey. On the Paper-plane theme, the Device status badges (Up, Down, Disabled, Unknown and the others) on the Device Dashboard cards were dark text on the dark cards, and the Recovering badge of a maximized card was hard to read. Both are readable now, and Midwinter's dark mode is unchanged
* issue#162: Clear on the Alarms, Stability and Software Changes views of the Process Events tab went back to the Events view. It clears the search and stays on the view
* issue#162: Saving a CPU, memory or storage Warning Level at or above its Critical Level gave no sign that the warning can then never fire. The settings page now warns about it, by the levels as stored after the save, and keeps them; a blank or 0 level is off and is not compared
* issue#162: Uninstalling left the plugin's poller run times and heartbeats in Cacti's settings, so after a reinstall discovery waited out its interval. Uninstall now removes them and still keeps your saved Host MIB settings; the README says that the thold templates and their thresholds stay in thold
* issue#162: The upgrade no longer imports the thold templates, which could log a VALID_HOST_FIELDS warning while Cacti was still loading; the next main poller run imports them
* issue#162: The memory size of a Device is the RAM its agent reports (hrMemorySize), when it does. On bsnmpd agents (FreeBSD, pfSense, OPNsense), which also list kernel memory zones as RAM, the largest of those zones was taken as the RAM: the Devices view, the Device Dashboard and the Fleet Dashboard's memory total showed terabytes, and the estimate of when a growing process fills the memory was far off. An agent that lacks hrMemorySize (as the snmpget binary tells) has its last size cleared, so the RAM row of its storage is used. When the stored RAM size cannot be read from the database, the memory use is unknown and no memory alarm is raised or recovered, rather than the largest RAM row (a full kernel zone on bsnmpd) being taken for the RAM (see also #147)
* issue#164: On Cacti 1.2, choosing a card in the 'Add a card' list of the Device and Fleet Dashboards did nothing, because the list is a select2 there
* issue#164: The Restarts (7d) column of the Processes tab and the Stability view of Process Events added up processes whose names differ in case only, and the Stability view listed one of them; they are now counted apart, as the events are recorded
* issue#164: The search of the OS Types list and of the Summary's process list was cut at an & or a #, and read a + as a space
* issue#164: A process that started while its Device was being collected could be stored with the name, path or parameters '0', and so be listed and followed as a process named 0; they are now empty until the next collection
* issue#168: Opened from the Hmib tab, the Fleet Dashboard showed only the cards before its first pie chart, and part of that card, until the page was reloaded
* issue#170: Saved Searches shows names containing HTML entities exactly as entered
* issue#172: The RAM size (hrMemorySize) was not stored when the poller had HOST-RESOURCES-MIB loaded, as the answer then ends in its unit, such as 'INTEGER: 8160760 KBytes'. A new Device kept a RAM size of 0, and on pfSense and other bsnmpd agents its memory size then came from a kernel zone; a Device whose RAM changed kept its old size. The size is now stored with or without the unit
* feature#136: Record when long-running processes start, stop or restart, and when a Device reboots, by comparing each running-process collection with the one before. Short-lived processes are left out: a process is only followed once one of its process ids was seen in two collections in a row. A new Process Events tab lists the events or, in its Stability view, ranks processes by restarts and stops with their average up time; the Device Dashboard has a Process Events card; 'Process Event Retention' (30 days by default) purges old events
* feature#136: Alerts through the Alarm Manager plugin when a watched process is missing, SNMP collection keeps failing, a Device reboots, or CPU, memory or storage crosses a warning or critical level; a new Alarms view, a dashboard card and an Intropage panel show them
* feature#136: Watch lists (HMIB, Watch Lists) name the processes that must be running, for any Device, one OS type or one Device
* feature#136: CPU, memory and storage warning and critical levels, and a list of storage volumes to ignore, are settings; the dashboard colours follow the levels
* feature#136: When thold 2.0 or later is enabled it takes over threshold alerting: hmib imports its thold templates, creates thresholds on its graphs and sends their alerts to each Device's thold Notification List
* feature#136: Maintenance windows of the maint plugin suppress hmib alerts
* feature#136: Remote Data Collectors can collect their own Devices ('Remote Data Collectors Collect Their Own Devices', off by default); a remote that cannot reach the main server keeps collecting and alerting through its own Alarm Manager, and sends its alarms and process events to the main server when it reconnects
* feature#136: Set the collection frequencies per OS type
* feature#136: Auto discovery checks Devices in parallel, newest first
* feature#136: The plugin's tables are converted from MyISAM to InnoDB on upgrade
* feature#136: A benchmark with simulated SNMP agents (tests/bench) to check collection time at scale
* feature#138: Watch rules can watch the memory of a process ('Watch Memory', off by default), to find memory leaks: an alarm when it grew by more than a percentage over a period, when it stays over a limit for a time, or when it was over a limit a number of times within a time, each with its own severity. A warm-up leaves out the first readings after a process starts or restarts, and a rule can look at the largest matching process or at their total. The values new rules start with, the averaging time, the missed collections allowed and the recovery level are settings
* feature#138: A watch rule can turn off its notifications: its alarms still show in Host MIB but are not sent. The form shows whether alerts go to Alarm Manager, by email or nowhere
* feature#138: A watch rule can add graphs of the memory, CPU time and number of its processes on each Device; the Processes tab and the Alarms view link to them. Needs the Host_Mib_Device_Level_Application_Stats package
* feature#139: Watch rules can learn what a process normally uses on each Device and alarm when it stays above that baseline, and can alarm on rapid growth, such as 10% within an hour. Both are off by default; a static limit needs no baseline. A baseline is learned once and only learned again when an administrator asks for it (Rebaseline). A rapid growth alarm stays open until someone clears or rebaselines it, unless the rule lets it recover by itself. After a clear, a new alarm needs as much of a climb again above where memory was cleared, until the process restarts
* feature#139: Without the Alarm Manager plugin, alarms are emailed to the new setting 'Alert Email Addresses' (blank, and so off, by default); a watch rule can have its own addresses. The updates and recovery of an emailed alarm go to the addresses it was first sent to, also once its rule is deleted or has other addresses
* feature#140: OS Types and Watch Lists are now in their own HMIB section of the console menu, instead of under Management
* feature#141: More OS types out of the box: Windows 10, 11 and Server 2016, 2019, 2022 and 2025, Debian, RHEL 7 to 10 (with CentOS, Rocky and Alma), Oracle Linux, Amazon Linux 2 and 2023, SUSE, Proxmox VE, FreeBSD, pfSense, TrueNAS, macOS, Solaris and AIX 7.1 to 7.3. An upgrade from before 4.1.0 adds them once, after the existing OS types, so a Device that also matches an OS type an administrator added moves to the new one. An OS type an administrator added that is the same as a new one stays, and moves after the more generic new ones
* feature#143: The Running Processes view shows how long each process has been running. SNMP does not report when a process started, so the time counts from the collection that first found its process id, and starts again when another process takes that id. On upgrade, the processes already running take their start from the process events of their name; others running when hmib first collected the Device count from then
* feature#145: The Running Processes view shows what is using a Device now: each process's CPU % between the last two performance collections (as a share of all of the Device's processors, and the default sort), its share of the Device's memory, and its restarts and stops of the last 7 days, linked to its Process Events. A Status filter finds the not runnable and invalid (zombie) processes, and kernel threads are hidden unless the new Kernel Threads filter shows them. Under the table, the number of processes, how many are not runnable or invalid, and their memory replace the lifetime CPU totals. The Device Dashboard's Top Processes card ranks by the same CPU %, without kernel threads
* feature#146: The Device and Fleet Dashboards have a Recently Restarted Processes card: each process that restarted in the last 24 hours, with its number of restarts and its last restart, latest first; the Fleet card names the Device and lists up to 30, and is an Intropage panel too. The Fleet Dashboard now adds a card that is newer than a user's saved layout once at the end, as the Device Dashboard does; removing it keeps it removed
* feature#146: The Fleet Dashboard's OS Type Distribution and Device Status cards are pie charts, with a legend of each slice's Devices and share; past six OS types (fewer in a small Intropage panel) the smallest are one 'Other' slice, and the Device Status slices keep their status colours
* feature#148: The Device Dashboard shows the boot parameters a Device reports, and how full its process table is when the Device has a process limit
* feature#149: The storage collection also reads the filesystems (hrFSTable). The Storage tab shows each volume's filesystem type and remote source, marks a read-only filesystem and can list only read-only or read-write ones; a filesystem that turns read-only, as Linux does after a disk error, raises a major 'Read-only Filesystem' alarm that recovers when it is writable again. Mounts read-only from the start, such as systemd's credentials, and mounts without a path never alarm; a path mounted twice raises one alarm. The Hardware tab shows each disk's media, size and whether it is removable, and links a network device to the interface graphs of its Device
* feature#150: Record the software installed, upgraded or removed on each Device by comparing each installed-software collection with the one before; on Debian and Ubuntu a package replaced by a newer version of the same package counts as one upgrade. The first collection of a Device only sets what later ones compare with. A Software Changes view on the Process Events tab lists them, both dashboards have a Software Changes card, and the Inventory's new Changed filter lists only the software installed or upgraded in the last day, 7 days or 30 days. 'Process Event Retention' also deletes older software changes
* feature#153: Watch rules can alarm when a process restarts or has a low uptime: with a 'Minimum Uptime' (blank, and so off, by default) an alarm opens when a matching process restarts or starts and recovers once it has been up that long, so a process that keeps crashing has one open alarm. A Device reboot does not set it off. Only processes chosen in a watch rule alarm
* feature#153: The Process Name of a watch rule can be chosen from the processes running now on its Device or OS type
* feature#154: The OS types tell the releases apart: Windows 10 and 11 by release, Windows Server 2012 R2 to 2025 as server or domain controller, the RHEL family by major release with CentOS Stream, Oracle Linux UEK and Rocky Linux from CIQ apart, Fedora, Ubuntu 20.04 to 26.04, Debian 11 to 14, SLES and openSUSE Leap by service pack, FreeBSD 13 to 15, OpenBSD, NetBSD, macOS 15 to 27, Oracle Solaris 10 to 11.4, illumos, AIX with Net-SNMP and VMware ESXi 8 and 9. examples/hmib-sysdescr.sh adds the distribution from /etc/os-release to the sysDescr of Net-SNMP, which tells RHEL, Rocky, Alma, Oracle Linux, SLES and Leap apart, and examples/hmib_os_types.csv imports the same OS types into an install before 4.1.0
* feature#157: The Devices, Storage, Hardware, Processes, Use History, Process Events and Inventory lists are searched with a query builder: conditions of field, operator and value, joined with AND, OR and NOT and in groups, with relative dates such as 'in the last 1 week'. It takes the place of the drop down filters; links and bookmarks with the old filters still work. In the Devices list, a Device that runs a process several times is now listed once in a search for that process
* feature#157: A search can be saved under a name, for yourself or, by a Host MIB administrator, for everyone, and be made what a list starts with
* note: Cacti 1.2.29 or later is required
* note: Upgrading to 4.1.0 turns the 70% warning and 90% critical CPU, memory and storage levels on at once, so without thold the first collections can raise warnings across the fleet; set the levels blank before upgrading to start with them off (see README, Upgrade). With thold 2.0 or later enabled, hmib creates thresholds on eligible CPU, storage and Process Count graphs. Process Count warns at 500 and is critical at 1000 processes. Create a memory threshold manually in thold if needed. The InnoDB conversion runs during the upgrade request: upgrade in a quiet period

--- 4.0.3 ---
* issue#130: Stop the Host MIB poller from failing with a sizeof() TypeError when the Device query returns no result

--- 4.0.2 ---
* feature#126: Open the matching Devices list from each Fleet Overview status tile (Devices, Up, Recovering, Down, Disabled), keeping the dashboard OS type and Sites; the Devices tab gains a Site filter that takes the same Sites as the Fleet Dashboard, including No Site

--- 4.0.1 ---
* issue#119: Show the OS type CSV import results again after an import instead of returning to the OS type list
* feature#121: Share the Host MIB Fleet Dashboard cards with Intropage: register them as Intropage panels (one per card, per user, checked against the Host MIB Viewer realm and scoped to the Devices the user may see) when Intropage is installed; they are kept in sync from the poller and removed on uninstall
* feature#121: Add a multi-select Sites filter to the Fleet Dashboard that limits the cards to the Devices of the chosen Cacti sites, including No Site, and is remembered per user
* feature#123: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 4.0 ---
* security: Bind the process name and OS type id in the data query scripts of the Host MIB packages instead of pasting them into the SQL; a process name comes from the monitored host, so a crafted name could run SQL on every poller cycle once a graph existed for it
* security: Restrict the sort column on the Devices, Storage, Hardware, Processes, Use History and Inventory tabs and on the OS type list to the columns each table shows, bind the OS type id on the edit form and the values of the OS type CSV import, and cast the remaining numeric filter option values
* security: Run the OS type rescan from a POST request with a CSRF token instead of a GET link
* security: Escape the OS type name, version, sysObjectID and sysDescr match when listing host types and the type version on the Summary tab
* security: Restrict the Summary tab sort column to the columns each table can sort on and limit the direction to ASC or DESC
* security: Bind the stored sysObjectID and sysDescr patterns in the OS type rescan and limit the match to devices that are still unclassified
* security: Bind the SNMP index as a query parameter in the graph link builder used by the Summary Processes view
* security: Remove the inline onClick/onChange event handlers from the Host MIB views and bind the filter controls, status pills, and summary filters in jQuery ready handlers instead; convert the form Cancel buttons to the cactiReturnTo class (with a README note for Cacti below 1.2.31) so the pages work under a strict Content-Security-Policy
* security: Add a version-safe CSP nonce (`plugin_hmib_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* security: Apply Cacti's per-device permissions to every Host MIB view: the Processes, Use History, Hardware, Storage, Devices, Inventory, Summary and Graphs tabs, their filter lists, the Device Dashboard (including its cards and Poll Now) and the Fleet Dashboard counts and cards show only the Devices the user may see
* security: Save an OS type and run the Delete and Duplicate actions of the OS type list only from a POST request, which carries the CSRF token, instead of also from a GET link
* issue#35: Hmib tab produces fatal memory error no matter the amount of memory allocated
* issue#37: Fix the data query scripts of the Host MIB packages: end every query line with a newline instead of printing a bare 0 for a missing index, answer U instead of raising PHP warnings for an unknown column or field, count Disabled Devices of the graphed OS type only instead of every disabled Device, and add num_indexes so Index Count Changed re-indexing works; the package sources are kept under templates/scripts and templates/resource
* issue#91: Use 記憶體 instead of 記憶 for memory in the zh-TW catalog, replace its fuzzy guesses (Collection, Last Run, Last Success, System, Processors and others) and the "last login" wording of Last Seen with correct translations, and recompile every .mo file from its .po so the compiled catalogs no longer carry strings removed from the sources
* issue#107: Run graph automation at the interval chosen in Automatically Add New Graphs; the setting is stored in hours but was applied as days, so 1 Hour ran once a day and 1 Day every 24 days. Installs that already use the setting will see graph automation run that much more often after upgrading
* issue#112: Keep the named locks on Cacti 1.2.32 and later 1.2.x, whose poller maintenance removes the process registry rows of other hosts (Cacti/cacti#9360), so two Cacti hosts can no longer both hold the main run or a Device collection
* issue: Leaving the Host or Fleet Dashboard with Refresh set no longer lets Cacti's page timer load the dashboard over another page; once the dashboard leaves the screen the timer is put back to Cacti's default
* issue: Show the CPU % column header with one percent sign instead of CPU %%: use %% instead of %%% in the translatable text, mark it as plain text for xgettext
* issue: On Cacti 1.3.0 and later, the main collector run and the per-Device collection (and the Dashboard's check for a running Poll Now) coordinate through Cacti's process registry instead of GET_LOCK(), so each stays exclusive on a database cluster where named locks are granted per node; each process owns its registry entry by row id, and a Device collection renews its entry before each collector and stops collecting once it is lost; the registry is used on Cacti 1.3.0 once its upgrade has converted the processes table, on Cacti 1.2.29 to 1.2.31 once the table has been converted to InnoDB as the README describes, and otherwise the named locks are kept (Cacti/plugin_syslog#502)
* issue: Remove the unused local bulk-action renderer from the Host Types page
* issue: Write the collector run times and statistics through set_config_option(), bind the values that were still pasted into SQL (summary device lookups, OS type rescan cleanup, Devices tab graph count, worker batch filter and system update, summary update, plugin_config refresh, script server hooks), and quote every id graph automation passes to the core CLI scripts
* issue: Show the Device's name instead of its id in the Device picker of the Device Dashboard
* issue: Fix the SQL syntax errors on the Graphs tab when no Device has Host MIB data: the Device and Graph Template filters no longer build an empty IN () list, and an empty list is no longer kept in the session until the next login
* issue: Fix the Fleet Dashboard Uptime Distribution still showing all zeros by sourcing it from the Cacti host table's snmp_sysUpTimeInstance directly instead of the frequently-unreported Host Resources hrSystemUptime/sysUpTime columns
* issue: Skip the remaining Host Resources collectors for a device that no longer answers the hrSystem base OID or has SNMP set to Not In Use, instead of running every walk to a timeout on every cycle
* issue: Keep shift-click multi-column sorting on the Host MIB tabs now that their sort is checked against the sortable columns, checking each column and direction of the stored sort
* issue: Purge the Host MIB rows of devices removed from Cacti with one statement per table instead of seven per device, including rows left without a system entry
* issue: Stop repeating per-row lookups: the Summary tab looks up the summary device once per page instead of once per device type, the graph links find an OS type's devices with a join instead of a separate query, and the processor collector asks once per device whether it runs Linux; the device and type ids in those queries and the summary statistics insert are bound or cast to numbers
* issue: Remove the autodiscovery process lock however the poller run ends, including on SIGTERM or SIGINT and on a fatal error, so a scan that dies no longer blocks every later run, and stop autodiscovery once the run has used its 10 minutes
* issue: Stop a main poller run from starting while another is still running by holding a database lock for the whole run, instead of relying on collector rows that are purged after 10 minutes; the main run now stops launching and waiting on collectors 10 minutes after it began, and the launch placeholders use keys that cannot match a process id
* issue: Keep a device's stored process, storage, hardware, software and processor rows when the SNMP walk for that table fails or times out, instead of deleting them; core returns an empty walk for a timeout too, so an empty table clears the stored rows only when the device still answers a sysUpTime GET
* issue: Fix PHP warnings on the Summary tab when a request names only the device type table or only the process table and the other table has no stored sort
* issue: Fix the process Time Seen total growing on every poller cycle instead of once per process performance collection
* issue: Fix graph automation not creating the Host MIB summary device graphs until the next scheduled run after the device is first created
* issue: Fix graph automation checking the users graph template instead of the processes graph template before adding the processes graph
* issue: Fix the host type CSV export producing broken rows for values that contain a double quote, and open values that look like formulas as text
* issue: Fix the OS type rescan failing with a duplicate key error when several unclassified devices report the same sysDescr and sysObjectID, and stop it creating an empty match type
* issue: Fix the Devices tab processes glyph opening an empty page because of a malformed action value in its link
* issue: Fix the Summary Processes filter failing with a SQL error because the page count query had no WHERE clause
* issue: Fix the Summary tab dropping the data-query graph links on PHP 8 because a device id of 0 was treated as a device filter
* issue: Fix the Graphs tab failing with a fatal error on Cacti 1.2.x, where the graph filter calls a function that core declares only in graph_view.php
* issue: Speed up the OS type rescan by trying each stored type once against all unclassified devices instead of once per stored type and per distinct reported sysObjectID and sysDescr pair
* issue: Fix the Fleet Dashboard Uptime Distribution showing all zeros by falling back to SNMP sysUpTime when the Host Resources hrSystemUptime is not reported, and apply the same fallback to the per-device Dashboard
* issue: Stop the Dashboard card header from changing height when hovering the drag handle or tool buttons by reserving space for the theme's button hover border
* issue: Make the per-device Dashboard device picker an AJAX callback (a Cacti drop_callback that searches Host MIB devices server-side via ?action=ajax_hosts) instead of rendering every host as an <option>, so installs with tens of thousands of devices no longer bloat the page
* issue: Stop the per-device Dashboard card header from resizing when hovering the drag handle or header tool buttons (reserve a transparent 1px border with box-sizing and give the header a min-height)
* issue: Fix 'Uncaught TypeError: runCollector(): Argument #2 ($lastrun) must be of type float, null given' in the poller when a collector's *_lastrun/*_freq setting has never been written (e.g. a task's first run); runCollector() now accepts null and normalizes it
* issue: Fix the per-device Dashboard Storage, Per-Processor Load, Hardware and Installed Software cards rendering empty because they filtered on 'present = 1' while the underlying Storage/Hardware/Inventory tabs never did, and add a Process Use History card
* issue: Fix 'Undefined array key' PHP warnings on the Processes and Hardware tabs when a run-status or device-status code falls outside the known set
* issue: Center the device Status pills on the Devices tab
* issue: Fix PHP 8.1+ 'float-string to int loses precision' deprecation from runCollector() by typing the last-run timestamp parameter as float
* issue: Fix Host Type CSV import (undefined name/version values and header-row parsing)
* issue: Correct stale html_header_sort() and form_save_button() argument order
* issue: The processes sub-tab does not search on the command parameters
* issue: Fix Graph Filtering to include proper regular expression
* feature: Add Poll Now to the Device Dashboard: users with the Host MIB Admin realm can collect every table of the Device at once, whatever the collection frequencies. Each Poll Now is followed as its own run, and the Dashboard reloads only once that run has finished collecting; a worker that stops part way is reported as such. The Device's CPU, memory and OS type figures are updated by the same run, the collection schedule is left alone, a Poll Now refreshes the Use History of running processes without adding use time, and a per-Device lock stops a manual and a scheduled collection of the same Device from running together
* feature: Record the outcome of every Host MIB collector for every Device (OK with a row count, No Data, or Failed with the SNMP error, plus the last success) and show it: a Collection column on the Devices tab, a notice and a Collection Health card on the Device Dashboard, and the reason on the Processes, Storage, Hardware and Inventory lists when they are filtered to one Device and empty. An SNMP view that hides part of the Host Resources MIB no longer looks like a Device with nothing to report
* feature: Add a Process History Retention setting that drops Use History rows for processes not seen running for the chosen number of days; the default, Never Purge, keeps them
* feature: Make the Fleet Dashboard the first tab and the default landing view on the Host MIB interface
* feature: Add a Fleet (Summary) Dashboard reached by a dashboard glyph on the Summary tab's Device Type rows: a draggable, add/remove card grid scoped to all devices or one OS type, with min/avg/max bullet charts (CPU/memory/swap/processes/uptime), a device-status stacked bar, OS type distribution, storage utilization, fleet stat tiles, and top processes by CPU and by memory; scope, card order, expanded state and refresh interval persist per user
* feature: Add a per-device Dashboard that drills into a single host with a draggable, add/remove card grid (CPU/memory/swap gauges, per-processor load, storage, top processes, hardware, installed software, logins and system information); card order, expanded state, the selected device and the auto-refresh interval persist per user, and a dashboard glyph on the Devices tab opens a stateful Dashboard tab that remembers the last host opened
* feature: Add Host Resources MIB (hrDeviceStatus) device-status pills, a clickable status legend, and a Status filter dropdown to the Hardware tab; clicking a pill sets the dropdown and filters
* feature: Theme-align the action glyph colors on the Host MIB views via per-theme CSS instead of hardcoded inline colors
* feature: Add page counter to the processes filter for the Summary tab
* feature: Move the main hmib interface to prepared statements where possible
* dev: CI checks the coverage of changed lines in three PHP 8.4 jobs that run in parallel (security, unit and integration tests; the slow end-to-end tests; the other end-to-end tests) and record it with pcov, and one job that merges what they recorded; every PHP job used to run the whole suite a second time with Xdebug. The PHP 8.2 to 8.6 jobs run the tests once, without coverage
* dev: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9322, Cacti/cacti#9323): add the donut, progress ring, box plot, column chart, multi-line and waffle widgets, a stat change indicator, severity colours for the distribution and mini bars, and a shared series palette
* dev: Sync css/card-widgets.css with the Cacti core Card API stylesheet (Cacti/cacti#9088, Cacti/cacti#9095): add the card_sparkline() trend line styles
* dev: Sync js/cards.js with the Cacti core Card API controller (Cacti/cacti#8928): defer a card refresh until an in-flight grow or shrink settles so it no longer reverts the resize, target drops by row start so a taller card no longer captures a drop in a later row and a dragged card alone in its row no longer jumps up a row, and bind the add-card control once so a re-initialised grid receives added cards
* dev: Add examples/snmpd.conf.example and a README section on configuring the SNMP agent; the stock Debian/Ubuntu 'systemonly' view hides every Host Resources table but hrSystem, so Devices show no processes, storage or processors
* dev: Adopt the shared Cacti dashboarding Card API across both dashboards: the per-device Host Dashboard and the Fleet (Summary) Dashboard now drive their card grids through the shared `js/cards.js` (`CactiCards`) controller plus a thin shared `js/hmib_dashboard.js` adapter, the card markup uses the shared `.cc*` chrome contract, and the card-body charts (gauge, usage/distribution bars, min/avg/max bullet, stacked bar, stat tiles) use the shared `.cc*` chart-widget primitives. On Cacti 1.2.32+ the chrome and widgets come from core (`include/js/cards.js`, `include/css/cards.css`, `include/css/card-widgets.css`); on older cores hmib bundles its own byte-identical copies, gated by `file_exists`. Card header severity now uses the shared `data-severity` wash. No functional change to the dashboards
* dev: Restore missing characters in the unmatched device-type regression test so PHP syntax checks and the test can run
* dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* dev: Run the Host MIB main poller in CI against the installed plugin tables after the Cacti poller
* dev: Print the OS Type, Device and Template filters of the Host MIB tabs from one function instead of six copies; its Device list binds the chosen OS type and the option values are cast to numbers
* dev: Replace the translation-template CI check that regenerated locales/po/cacti.pot and compared it with a diff-based gate (tests/bin/check-i18n-pot.php) requiring cacti.pot to be updated only when a pull request adds, removes, or modifies an i18n function call
* dev: Relocate schema provisioning into includes/database.php (loaded from setup.php) and add the fleet manifest.json with upgrade-time file pruning
* dev: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step, and measure coverage with xdebug so the plugin's own sources are instrumented
* dev: Bring all plugin code to PHPStan level 8 with accurate parameter and return types
* dev: Adopt Cacti core's SNMP library and remove the bundled snmp.php/snmp_functions.php copies
* dev: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* dev: Refresh the README release and source compatibility table, installation guidance and source-checked behavior

--- 3.5 ---
* feature: Add new Data Query to track Application statistics at the Device Level
* issue#33: Escaping issues with SQL arguments
* issue#34: Multiple HMIB errors with Graphing function returning no data.
* issue: Fix warnings generated in more recent versions of PHP

--- 3.4 ---
* feature: Support for 1.2.24+ packages
* issue: Relocate package files information to correct location
* issue: Automation problems with PHP8+

--- 3.3 ---
* feature: Move images to glyphs
* feature: Minimum version Cacti 1.2.11
* issue#19: Cannot filter on 'Unknown'
* issue#22: Export of OS Types not working
* issue#23: Various issues with Host Type and filtering
* issue#24: 500 Error in Inventory page
* issue#26: Undefined variable i in hmib_types.php
* issue#27: The each() function is deprecated in hmib_types.php
* issue#28: Invalid characters cause error in HEX detection
* issue: Don't collect batch process history

--- 3.2 ---
* feature: PHP 7.2 compatibility
* issue#15: Searching from the hmib pages do not work with international characters
* issue#21: poller_hmib.php[681]:sizeof(), CactiErrorHandler())
* issue: Update language support
* issue: Correct some stored XSS issues

--- 3.1 ---
* feature: More of the user interface using ajax callbacks
* issue#8: Correct sql errors in hmib.php page

--- 3.0 ---
* Cacti 1.0 Compatibility

--- 2.0 ---
* feature: Support new Theme engine
* feature: Add new Summary Graph Template for average and peak memory use by process
* bug: Template detection is automatic now based upon Hash
* bug: trim core# off of processes that include that variable in the name of the binary
* bug: cpu graphs were still using snmp and not the hmib information, migrate to hmib.
* note: this may cause existing cpu graphs to break.

--- 1.5 ---
* bug#0002123: hmib does not handle sysContact or other field that contains an apostrophe
* bug: Remove regex support for SysDesc as it is breaking discovery

--- 1.4 ---
* bug: Performance issues when viewing pages
* bug: Pagination issues with Use History

--- 1.3 ---
* feature: Support Ugroup Plugin
* bug: Workaround bug in IE6
* bug: Don't throw warning when using 'Use History'

--- 1.2 ---
* feature: provide use history interface
* feature: allow sysDescMatch and sysObjectIDMatch use regex
* bug: make UI W3C compliant
* bug: respect Host edit permissions
* bug: general UI inconsistencies
* bug: rescan desice was broken
* bug: fix various drill downs from summary page

--- 1.1 ---
* feature: provide statistics for visualization of hmib runtime
* bug: issue when deleting dead hosts

--- 1.0 ---
* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
