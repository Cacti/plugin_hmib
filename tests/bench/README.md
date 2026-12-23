# Scale benchmark

Proves that a fleet of simulated SNMP agents is collected inside the 60 second
polling window.

## Gate

With the simulator host at 6 cores and 7 GB, 400 devices must meet (with
'Maximum Concurrent Collectors' at 30 on a 4-core Cacti server):

- **gated**: every table due except installed software, under 60 s, nothing
  failed or empty. Run it three times.
- **sweep**: installed software for all devices, under 300 s.

## Data

Record one Linux and one Windows walk, and keep them (and the generated data)
outside the repository: walks hold real host details.

```
(snmpwalk -v2c -On -c <community> <host> .1.3.6.1.2.1.1
 snmpwalk -v2c -On -c <community> <host> .1.3.6.1.2.1.25) > walk.txt
php make_snmprec.php --linux=walk-linux.txt --windows=walk-windows.txt --count=500 --out=data
```

Walk without MIBs loaded, as above, or check that `hrSystemDate` and
`hrSWInstalledDate` come out as `Hex-STRING`, not as date text.

**The Windows walk in use is synthetic.** The lab has no Windows SNMP agent, so
`python3 make_windows_walk.py > walk-windows.txt` makes up a Windows-shaped one
(90 processes, 150 packages, 5 storage rows, 4 CPUs). Replace it with a
recorded walk when a Windows agent is available.

Even devices replay the Linux walk and odd ones the Windows walk. Each device
gets its own PIDs, three process names, five package names and sysName.

## Simulator

Copy `docker-compose.yml` next to `data/` on the Docker host, then:

```
docker compose build snmpsim1
docker compose up -d --no-build
```

Containers `hmib-snmpsim-1..6` (one per core) listen on UDP 1161-1166 and serve every file in
`data/`; the community is the file name. They index the files at start, which
takes about a minute for 500, and must be restarted after the data changes.

Before measuring hmib, time the simulator alone from the Cacti server with 50
walks in parallel; it must stay well inside each limit (about 45 s for gated),
or the benchmark measures the simulator:

```
bash capacity.sh <docker host> gated 500 50
bash capacity.sh <docker host> sweep 500 50
```

## Run

On the Cacti server, from the installed plugin. A plugin upgrade prunes
`tests/`, so copy `tests/bench/` back after one.

```
php bench_devices.php add --count=400 --target=<docker host> [--ports=1161-1166] [--dry-run]
php bench_run.php --count=400 --mode=gated
php bench_run.php --count=400 --mode=sweep
php bench_devices.php remove
```

`bench_devices.php` puts the devices in the site `hmib-bench` and registers
them as Host MIB devices. Adding again keeps existing devices as they are, and
warns when `--target` or `--ports` differ: run `remove` first to change them.

Devices are spread over the ports round-robin, shifted by one each cycle, so
every simulator agent serves an equal share of Linux and Windows devices (plain
round-robin would put every Linux device on every second agent).
`capacity.sh` uses the same mapping.

`bench_run.php` chooses the due tables by setting the last attempt of the
benchmark devices only (no global setting changes), runs the poller without
`--force`, and prints
`mode=M devices=N seconds=S failed=F max_workers=W empty=E`. `max_workers` is
the configured collector limit. It exits 0 only when all N devices ran every
due collector, all were ok, and the run was inside the mode's limit.

Inside the timed window: collection of every Host MIB device (the lab's own
devices too, for whatever is due), the launcher's fixed pauses, auto purge and
the summaries. Outside it: graph automation, and auto discovery, which the
script waits out (it warns if discovery stays due). `sweep` also collects each
device's system group, as every run does.
