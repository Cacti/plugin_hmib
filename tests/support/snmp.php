<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The SNMP calls of the tests, with the parameters of Cacti core's
 * lib/snmp.php, so the calls under test match them. The walks answer from
 * $GLOBALS['__walks'] and the GETs from $GLOBALS['__gets'], both keyed by OID.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);

	exit;
}

if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $bulk_walk_size = 10, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		$GLOBALS['snmp_error'] = $GLOBALS['__walk_error'] ?? '';

		return $GLOBALS['__walks'][$oid] ?? array();
	}
}

if (!function_exists('cacti_snmp_get')) {
	function cacti_snmp_get($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		return $GLOBALS['__gets'][$oid] ?? 'U';
	}
}

if (!function_exists('cacti_snmp_get_raw')) {
	function cacti_snmp_get_raw($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		return $GLOBALS['__gets'][$oid] ?? 'U';
	}
}
