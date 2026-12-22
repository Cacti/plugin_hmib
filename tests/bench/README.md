# Scale benchmark

Proves that a fleet of simulated SNMP agents is collected inside the 60 second
polling window.

## Data

Record one Linux and one Windows walk, and keep them (and the generated data)
outside the repository: walks hold real host details.

```
(snmpwalk -v2c -On -c <community> <host> .1.3.6.1.2.1.1
 snmpwalk -v2c -On -c <community> <host> .1.3.6.1.2.1.25) > walk.txt
php make_snmprec.php --linux=walk-linux.txt --windows=walk-windows.txt --count=500 --out=data
```

Even devices replay the Linux walk and odd ones the Windows walk. Each device
gets its own PIDs, three process names, five package names and sysName.

## Simulator

Copy `docker-compose.yml` next to `data/` on the Docker host, then:

```
docker compose build snmpsim1
docker compose up -d --no-build
```

Containers `hmib-snmpsim-1..4` listen on UDP 1161-1164 and serve every file in
`data/`; the community is the file name. They index the files at start, which
takes about a minute for 500, and must be restarted after the data changes.

Before measuring hmib, time `snmpbulkwalk` of hrSWRun, hrSWInstalled and
hrStorage for all devices, 50 in parallel, from the Cacti server. The simulator
has to manage that in well under 60 seconds, or the benchmark measures it.

## Run

On the Cacti server, from the installed plugin. A plugin upgrade prunes
`tests/`, so copy `tests/bench/` back after one.

```
php bench_devices.php add --count=500 --target=<docker host> [--ports=1161-1164] [--dry-run]
php bench_run.php --count=500
php bench_devices.php remove
```

`bench_devices.php` puts the devices in the site `hmib-bench` and registers
them as Host MIB devices. `bench_run.php` forces a run with every table due
(auto discovery included, when it is on) and prints
`devices=N seconds=S failed=F max_workers=W`. `max_workers` is the configured
collector limit. It exits 0 only when all N devices ran every collector,
none failed, and the run took under 60 seconds.
