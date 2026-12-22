# Writes a SYNTHETIC Windows-shaped "snmpwalk -On" walk to stdout, for make_snmprec.php:
# the lab has no Windows SNMP agent to record. None of it comes from a real host.
o = lambda oid, v: print(f".1.3.6.1.2.1.{oid} = {v}")
s = lambda x: 'STRING: "%s"' % x.replace('\\', '\\\\').replace('"', '\\"')
i = lambda x: f"INTEGER: {x}"
t = lambda x: f"OID: .1.3.6.1.2.1.25.{x}"
o("1.1.0", s("Hardware: Intel64 Family 6 Model 85 Stepping 7 AT/AT COMPATIBLE - Software: Windows Version 6.3 (Build 20348 Multiprocessor Free)"))
o("1.2.0", "OID: .1.3.6.1.4.1.311.1.1.3.1.2")
o("1.3.0", "Timeticks: (98765432) 11 days, 10:20:54.32")
o("1.4.0", s("bench")); o("1.5.0", s("WINBENCH")); o("1.6.0", s("lab")); o("1.7.0", i(76))
o("25.1.1.0", "Timeticks: (98760000) 11 days, 10:20:00.00")
o("25.1.2.0", "Hex-STRING: 07 EA 0C 16 0A 00 00 00 2B 00 00 ")
o("25.1.3.0", i(393216)); o("25.1.4.0", s("")); o("25.1.5.0", "Gauge32: 2"); o("25.1.6.0", "Gauge32: 90"); o("25.1.7.0", i(0))
o("25.2.2.0", "INTEGER: 16776756 KBytes")
store = [(2+2+0, "C:\\ Label:System  Serial Number 1a2b3c4d", 4096, 26214143, 14000000),
         (4, "D:\\ Label:Data  Serial Number 5e6f7a8b", 4096, 52428799, 31000000),
         (7, "E:\\", 2048, 0, 0),
         (3, "Virtual Memory", 65536, 301000, 140000),
         (2, "Physical Memory", 65536, 255993, 120000)]
for col, f in enumerate([lambda n, r: i(n), lambda n, r: t(f"2.1.{r[0]}"), lambda n, r: s(r[1]), lambda n, r: i(r[2]), lambda n, r: i(r[3]), lambda n, r: i(r[4])], 1):
    for n, r in enumerate(store, 1):
        o(f"25.2.3.1.{col}.{n}", f(n, r))
devs = [(3, "Intel(R) Xeon(R) Silver 4214 CPU @ 2.20GHz")] * 4 + [(4, "Software Loopback Interface 1"), (4, "Intel(R) 82574L Gigabit Network Connection"), (6, "Msft Virtual Disk SCSI Disk Device"), (6, "Msft Virtual Disk SCSI Disk Device"), (13, "IBM enhanced (101- or 102-key) keyboard")]
for col, f in enumerate([lambda n, d: i(n), lambda n, d: t(f"3.1.{d[0]}"), lambda n, d: s(d[1]), lambda n, d: "OID: .0.0", lambda n, d: i(2)], 1):
    for n, d in enumerate(devs, 1):
        o(f"25.3.2.1.{col}.{n}", f(n, d))
for col in (1, 2):
    for n in range(1, 5):
        o(f"25.3.3.1.{col}.{n}", "OID: .0.0" if col == 1 else i(5 * n))
base = ["System Idle Process", "System", "Registry", "smss.exe", "csrss.exe", "wininit.exe", "services.exe", "lsass.exe", "svchost.exe", "svchost.exe", "svchost.exe", "fontdrvhost.exe", "WmiPrvSE.exe", "spoolsv.exe", "MsMpEng.exe", "snmp.exe", "w3wp.exe", "sqlservr.exe", "explorer.exe", "conhost.exe"]
procs = [(4 * k + (k > 0), base[k % len(base)]) for k in range(90)]
for col, f in enumerate([lambda p, n: i(p), lambda p, n: s(n), lambda p, n: "OID: .0.0", lambda p, n: s("C:\\Windows\\system32\\"), lambda p, n: s("-k netsvcs -p" if n == "svchost.exe" else ""), lambda p, n: i(4 if n.endswith(".exe") else 2), lambda p, n: i(1)], 1):
    for p, n in procs:
        o(f"25.4.2.1.{col}.{max(p, 1)}", f(max(p, 1), n))
for col in (1, 2):
    for p, n in procs:
        o(f"25.5.1.1.{col}.{max(p, 1)}", i(100 + p * 7) if col == 1 else f"INTEGER: {2000 + p * 113} KBytes")
for col, f in enumerate([lambda n: i(n), lambda n: s(f"Microsoft Visual C++ Redistributable Component {n} - 14.{n % 40}.{30000 + n}"), lambda n: "OID: .0.0", lambda n: i(4), lambda n: "Hex-STRING: 07 EA 03 0F 0C 00 00 00 "], 1):
    for n in range(1, 151):
        o(f"25.6.3.1.{col}.{n}", f(n))
