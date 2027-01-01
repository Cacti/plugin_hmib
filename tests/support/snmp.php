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
	/**
	 * Returns the raw GET response supplied by the SNMP fixture.
	 *
	 * @param string $hostname            The device hostname.
	 * @param mixed  $community           The community.
	 * @param string $oid                 The requested OID.
	 * @param mixed  $version             The SNMP version.
	 * @param mixed  $auth_user           The authentication user.
	 * @param string $auth_pass           The authentication password.
	 * @param mixed  $auth_proto          The authentication protocol.
	 * @param mixed  $priv_pass           The privacy password.
	 * @param mixed  $priv_proto          The privacy protocol.
	 * @param mixed  $context             The SNMP context.
	 * @param mixed  $port                The agent port.
	 * @param mixed  $timeout_ms          The request timeout.
	 * @param mixed  $retries             The retry count.
	 * @param mixed  $environ             The logging context.
	 * @param string $engineid            The engine ID.
	 * @param int    $value_output_format The output format.
	 *
	 * @return string The fixture response, or U when none was supplied.
	 */
	function cacti_snmp_get_raw($hostname, $community, $oid, $version, $auth_user = '', $auth_pass = '',
		$auth_proto = '', $priv_pass = '', $priv_proto = '', $context = '',
		$port = 161, $timeout_ms = 500, $retries = 0, $environ = 'SNMP',
		$engineid = '', $value_output_format = 1) {
		return $GLOBALS['__gets'][$oid] ?? 'U';
	}
}
