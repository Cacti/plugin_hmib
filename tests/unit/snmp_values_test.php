<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for poller_hmib.php's decoders of the SNMP values Cacti
 * answers: DateAndTime (hrSystemDate, hrSWInstalledDate) and TimeTicks
 * (hrSystemUptime, sysUpTime).
 */

beforeAll(function () {
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_date');
	hmib_test_define_function('poller_hmib.php', 'hmib_snmp_ticks');
});

it('reads an SNMP DateAndTime as the time it names', function (string $value, ?string $utc) {
	$time = hmib_snmp_date($value);

	expect($time === null ? null : gmdate('Y-m-d H:i:s', $time))->toBe($utc);
})->with(array(
	// As Cacti answers a pfSense agent: 2026-12-28 22:56:15.8 at UTC-5.
	'hex, behind UTC'        => array('07 EA 0C 1C 16 38 0F 08 2D 05 00', '2026-12-29 03:56:15'),
	'hex, at UTC'            => array('07 EA 03 1E 01 39 1C 00 2B 00 00', '2026-03-30 01:57:28'),
	'hex, ahead of UTC'      => array('07 EA 03 1E 0B 09 1C 00 2B 05 1E', '2026-03-30 05:39:28'),
	'hex, colon separated'   => array('07:EA:03:1E:01:39:1C:00:2B:00:00', '2026-03-30 01:57:28'),
	'hex, trailing space'    => array('07 EA 03 1E 01 39 1C 00 2B 00 00 ', '2026-03-30 01:57:28'),
	'raw octets'             => array("\x07\xEA\x03\x1E\x01\x39\x1C\x00\x2B\x00\x00", '2026-03-30 01:57:28'),
	'text, with a zone'      => array('2026-3-30,1:57:28.0,+0:0', '2026-03-30 01:57:28'),
	'text, behind UTC'       => array('2026-12-28,22:56:15.8,-5:0', '2026-12-29 03:56:15'),
	'quoted'                 => array('"2026-3-30,1:57:28.0,+0:0"', '2026-03-30 01:57:28'),
	'unknown, all zero'      => array('00 00 00 00 00 00 00 00 00 00 00', null),
	'unknown, year zero'     => array('0-0-0,0:0:0.0', null),
	'month 13'               => array('07 EA 0D 01 00 00 00 00 2B 00 00', null),
	// mktime() would read years 0 to 100 as 1970 to 2069.
	'year 1'                 => array('00 01 01 01 00 00 00 00 2B 00 00', null),
	'year 100'               => array('100-1-1,0:0:0.0,+0:0', null),
	'garbage'                => array('not a date', null),
	'empty'                  => array('', null),
	'an SNMP error'          => array('U', null),
));

it('reads an SNMP DateAndTime without a zone as the poller\'s local time', function () {
	$zone = date_default_timezone_get();

	try {
		date_default_timezone_set('America/New_York');

		expect(hmib_snmp_date('07 EA 0C 1C 16 38 0F 08'))->toBe(gmmktime(3, 56, 15, 12, 29, 2026));
		expect(hmib_snmp_date('2026-12-28,22:56:15.8'))->toBe(gmmktime(3, 56, 15, 12, 29, 2026));
	} finally {
		date_default_timezone_set($zone);
	}
});

it('reads SNMP TimeTicks in every form Cacti answers them', function (string $value, ?int $ticks) {
	expect(hmib_snmp_ticks($value))->toBe($ticks);
})->with(array(
	// A GET answers the number, a walk the formatted time: both 22 days, 5:24:36.65.
	'number'          => array('192027665', 192027665),
	'walk'            => array('22:5:24:36.65', 192027665),
	'net-snmp'        => array('Timeticks: (192027665) 22 days, 5:24:36.65', 192027665),
	'days, h:m:s'     => array('22 days, 5:24:36.65', 192027665),
	'one day'         => array('1 day, 0:00:00.00', 8640000),
	'under a day'     => array('0:0:01:02.5', 6250),
	'zero'            => array('0:0:00:00.00', 0),
	'trailing space'  => array('192027665 ', 192027665),
	'garbage'         => array('not ticks', null),
	'empty'           => array('', null),
	'an SNMP error'   => array('U', null),
	'negative'        => array('-5', null),
));
