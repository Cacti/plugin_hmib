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

/*
 * The Fleet Dashboard cards: the fleet aggregates and the body of every card,
 * with the formatting helpers they use. hmib.php renders the dashboard from
 * these, and the Intropage panels in includes/intropage.php render the same
 * card bodies without the dashboard page.
 */

require_once(__DIR__ . '/thresholds.php');
require_once(__DIR__ . '/events.php');

/**
 * Normalize a Site filter value to the list of Cacti site ids it selects.
 * The value is a comma separated string or an array; -1 or an empty value
 * selects All Sites, 0 is No Site and a positive number is a site id. Values
 * that are not numbers are dropped.
 *
 * @param mixed $value The filter value.
 *
 * @return int[] The selected site ids in ascending order, or an empty list for All Sites.
 */
function hmib_summary_site_list($value): array {
	$parts = is_array($value) ? $value : explode(',', (string) $value);
	$sites = [];

	foreach ($parts as $part) {
		$part = is_scalar($part) ? trim((string) $part) : '';

		if ($part === '' || !is_numeric($part)) {
			continue;
		}

		$site = (int) $part;

		if ($site === -1) {
			return [];
		}

		if ($site >= 0) {
			$sites[$site] = $site;
		}
	}

	sort($sites);

	return array_values($sites);
}

/**
 * SQL condition restricting a host id column to the Devices of the selected
 * Cacti sites. No Site (0) matches a Device without a site or whose site no
 * longer exists. The site ids are bound through $params.
 *
 * @param int[]  $sites  The selected site ids from hmib_summary_site_list().
 * @param string $column The host id column, for example 'hrs.host_id'.
 * @param array  $params The bound values of the query; the site ids are appended.
 * @param string $glue   What joins the condition to the query, ' AND ' or ' WHERE '.
 *
 * @return string An empty string for All Sites.
 */
function hmib_summary_site_sql(array $sites, string $column, array &$params, string $glue = ' AND '): string {
	if (!cacti_sizeof($sites)) {
		return '';
	}

	$match    = [];
	$selected = array_values(array_filter($sites, function ($site) {
		return $site > 0;
	}));

	if (cacti_sizeof($selected)) {
		$match[] = 'hsite.site_id IN (' . implode(', ', array_fill(0, cacti_sizeof($selected), '?')) . ')';
		$params  = array_merge($params, $selected);
	}

	if (in_array(0, $sites, true)) {
		$match[] = 'ssite.id IS NULL';
	}

	return $glue . $column . ' IN (SELECT hsite.id FROM host AS hsite LEFT JOIN sites AS ssite ON ssite.id = hsite.site_id WHERE ' . implode(' OR ', $match) . ')';
}

/**
 * The key the fleet aggregates are memoized under: the scope and the Devices
 * the current user may see, which can change within one poller run.
 *
 * @param int   $ostype The host_type scope.
 * @param int[] $sites  The selected site ids.
 *
 * @return string The cache key.
 */
function hmib_summary_cache_key(int $ostype, array $sites): string {
	return $ostype . '|' . implode(',', $sites) . '|' . hmib_host_filter_sql('h');
}

/**
 * A stored percentage for display: rounded with a percent sign, or N/A, without
 * one, when it is not known (NULL), as the memory use an agent does not report.
 *
 * @param mixed $value     The percentage, or null.
 * @param int   $precision The decimals to round to.
 *
 * @return string The text to show.
 */
function hmib_percent_or_na(mixed $value, int $precision = 0): string {
	if ($value === null || $value === '' || !is_numeric($value)) {
		return __('N/A', 'hmib');
	}

	return round((float) $value, $precision) . '%';
}

/**
 * Returns the rightmost $chars characters of a string, used to truncate
 * a zero-padded number to a fixed width. Called from
 * hmib_format_uptime() to pad each uptime component.
 *
 * @param string $string The string to truncate.
 * @param int    $chars  The number of trailing characters to keep.
 *
 * @return string The rightmost $chars characters of $string.
 */
function hmib_right(string $string, int $chars): string {
	return strrev(substr(strrev($string), 0, $chars));
}

/**
 * Formats a byte count as a human-readable size string with the
 * appropriate unit suffix (B/K/M/G/T/P). Called when rendering
 * memory/storage sizes in the Host MIB views.
 *
 * @param float $mem The size in bytes to format.
 *
 * @return string The formatted size string with unit suffix.
 */
function hmib_memory(float $mem): string {
	if ($mem < 1024) {
		return $mem . 'B';
	}
	$mem /= 1024;

	if ($mem < 1024) {
		return number_format_i18n($mem,2) . 'K';
	}
	$mem /= 1024;

	if ($mem < 1024) {
		return number_format_i18n($mem,2) . 'M';
	}
	$mem /= 1024;

	if ($mem < 1024) {
		return number_format_i18n($mem,2) . 'G';
	}
	$mem /= 1024;

	if ($mem < 1024) {
		return number_format_i18n($mem,2) . 'T';
	}
	$mem /= 1024;

	return number_format_i18n($mem,2) . 'P';
}

/**
 * Formats a days/hours/minutes uptime triple into a zero-padded
 * 'DDD:HH:MM' display string. Called when rendering a device's uptime
 * in the Host MIB views.
 *
 * @param int $d Days.
 * @param int $h Hours.
 * @param int $m Minutes.
 *
 * @return string The formatted 'DDD:HH:MM' uptime string.
 */
function hmib_format_uptime(int $d, int $h, int $m): string {
	return hmib_right('000' . $d, 3) . ':' . hmib_right('000' . $h, 2) . ':' . hmib_right('000' . $m, 2);
}

/**
 * Map a utilization percentage to a severity token (up/recovering/down) used to
 * colour gauges, bars and card headers.
 *
 * @param float  $percent The utilization percentage (0-100).
 * @param string $metric  Whose levels apply: 'cpu', 'memory' or 'storage'.
 *
 * @return string One of 'up', 'recovering' or 'down'.
 */
function hmib_dashboard_severity(float $percent, string $metric = 'storage'): string {
	switch (hmib_threshold_severity($percent, $metric)) {
		case 'critical':
			return 'down';
		case 'warning':
			return 'recovering';
		default:
			return 'up';
	}
}

/**
 * Map an hmib severity token to the suffix the shared chart-widget CSS
 * (include/css/card-widgets.css) expects. hmib's palette uses 'recovering'/'rec'
 * for the warning band and 'dis' for disabled; the shared widgets expect 'warn'
 * and 'none'. Anything unrecognised collapses to the neutral 'none'.
 *
 * @param string $token An hmib severity token (up/down/recovering/rec/dis/...).
 *
 * @return string One of 'up', 'warn', 'down' or 'none'.
 */
function hmib_dashboard_severity_class(string $token): string {
	switch ($token) {
		case 'up':
		case 'down':
			return $token;
		case 'warn':
		case 'recovering':
		case 'rec':
			return 'warn';
		default:
			return 'none';
	}
}

/**
 * Format a Host Resources uptime (hundredths of a second) as 'DDDd HHh MMm'.
 *
 * @param int $uptime The uptime in centiseconds (hrSystemUptime units).
 *
 * @return string The formatted uptime string.
 */
function hmib_dashboard_format_uptime(int $uptime): string {
	$days      = intdiv($uptime, 60 * 60 * 24 * 100);
	$remainder = $uptime % (60 * 60 * 24 * 100);
	$hours     = intdiv($remainder, 60 * 60 * 100);
	$remainder = $remainder % (60 * 60 * 100);
	$minutes   = intdiv($remainder, 60 * 100);

	return hmib_format_uptime($days, $hours, $minutes);
}

/**
 * Memoized fleet system aggregates for an OS type scope (-1 = all types, 0 =
 * Unknown). The utilization statistics (cpu/mem/swap/processes/uptime) consider
 * only up or recovering devices so stale values from down devices do not skew
 * them.
 *
 * @param int   $ostype The host_type to scope to; -1 for all types.
 * @param int[] $sites  The Cacti sites to scope to (see hmib_summary_site_list()); empty for all.
 *
 * @return array The aggregate row.
 */
function hmib_summary_stats(int $ostype, array $sites = []): array {
	static $cache = [];

	$key = hmib_summary_cache_key($ostype, $sites);

	if (!array_key_exists($key, $cache)) {
		$where  = $ostype >= 0 ? 'WHERE hrs.host_type = ?' : '';
		$where .= hmib_host_filter_sql('hrs.host_id', $where != '' ? ' AND ' : ' WHERE ');
		$params = $ostype >= 0 ? [$ostype] : [];
		$where .= hmib_summary_site_sql($sites, 'hrs.host_id', $params, $where != '' ? ' AND ' : ' WHERE ');

		// The uptime of the host is hrSystemUptime (uptime), as on the Devices tab.
		// The SNMP agent's sysUpTime restarts with the agent, not the host, so it
		// only stands in where the host does not report hrSystemUptime: the polled
		// sysUpTime (sysUptime), then core's snmp_sysUpTimeInstance, which Cacti
		// keeps on every poll. All three are hundredths of a second.
		$uptime = 'CASE WHEN hrs.uptime > 0 THEN hrs.uptime WHEN hrs.sysUptime > 0 THEN hrs.sysUptime ELSE h.snmp_sysUpTimeInstance END';

		$row = db_fetch_row_prepared("SELECT
			COUNT(*) AS devices,
			SUM(host_status = 3) AS up,
			SUM(host_status = 2) AS recovering,
			SUM(host_status = 1) AS down,
			SUM(host_status = 0) AS disabled,
			SUM(numCpus) AS cpus,
			SUM(users) AS users,
			SUM(processes) AS processes,
			SUM(memSize) AS memTotal,
			MIN(CASE WHEN host_status >= 2 THEN cpuPercent END) AS minCpu,
			AVG(CASE WHEN host_status >= 2 THEN cpuPercent END) AS avgCpu,
			MAX(CASE WHEN host_status >= 2 THEN cpuPercent END) AS maxCpu,
			MIN(CASE WHEN host_status >= 2 THEN memUsed END) AS minMem,
			AVG(CASE WHEN host_status >= 2 THEN memUsed END) AS avgMem,
			MAX(CASE WHEN host_status >= 2 THEN memUsed END) AS maxMem,
			MIN(CASE WHEN host_status >= 2 AND swapSize > 0 THEN swapUsed END) AS minSwap,
			AVG(CASE WHEN host_status >= 2 AND swapSize > 0 THEN swapUsed END) AS avgSwap,
			MAX(CASE WHEN host_status >= 2 AND swapSize > 0 THEN swapUsed END) AS maxSwap,
			MIN(CASE WHEN host_status >= 2 THEN processes END) AS minProc,
			AVG(CASE WHEN host_status >= 2 THEN processes END) AS avgProc,
			MAX(CASE WHEN host_status >= 2 THEN processes END) AS maxProc,
			MIN(CASE WHEN host_status >= 2 THEN $uptime END) AS minUptime,
			AVG(CASE WHEN host_status >= 2 THEN $uptime END) AS avgUptime,
			MAX(CASE WHEN host_status >= 2 THEN $uptime END) AS maxUptime
			FROM plugin_hmib_hrSystem AS hrs
			INNER JOIN host AS h
			ON h.id = hrs.host_id
			$where", $params);

		$cache[$key] = is_array($row) ? $row : [];
	}

	return $cache[$key];
}

/**
 * Memoized fleet storage aggregates (per-volume used% distribution and total
 * capacity) for an OS type scope (-1 = all types, 0 = Unknown). Only the
 * volumes count: not the RAM, swap, buffers and cache an agent also lists in
 * hrStorage (see HMIB_FLEET_VOLUME_TYPES).
 *
 * @param int   $ostype The host_type to scope to; -1 for all types.
 * @param int[] $sites  The Cacti sites to scope to; empty for all.
 *
 * @return array The aggregate row.
 */
function hmib_summary_storage_stats(int $ostype, array $sites = []): array {
	static $cache = [];

	$key = hmib_summary_cache_key($ostype, $sites);

	if (!array_key_exists($key, $cache)) {
		$where  = ($ostype >= 0 ? 'AND hrs.host_type = ?' : '') . hmib_host_filter_sql('hrsto.host_id');
		$params = $ostype >= 0 ? [$ostype] : [];
		$where .= hmib_summary_site_sql($sites, 'hrsto.host_id', $params);

		$row = db_fetch_row_prepared("SELECT
			MIN(CASE WHEN host_status >= 2 THEN pct END) AS minPct,
			AVG(CASE WHEN host_status >= 2 THEN pct END) AS avgPct,
			MAX(CASE WHEN host_status >= 2 THEN pct END) AS maxPct,
			SUM(total) AS totalBytes, SUM(usedBytes) AS usedBytes, COUNT(*) AS volumes
			FROM (
				SELECT (hrsto.used / hrsto.size) * 100 AS pct,
					hrsto.size * hrsto.allocationUnits AS total,
					hrsto.used * hrsto.allocationUnits AS usedBytes,
					hrs.host_status AS host_status
				FROM plugin_hmib_hrStorage AS hrsto
				INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = hrsto.host_id
				WHERE hrsto.size > 0 AND hrsto.description != ''
				AND " . hmib_storage_volume_sql('hrsto.type') . " $where
			) AS v", $params);

		$cache[$key] = is_array($row) ? $row : [];
	}

	return $cache[$key];
}

/**
 * The Fleet Dashboard card registry: title, column span (out of 8) and whether
 * the card clips with a "show more" control.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function hmib_summary_card_meta(): array {
	return [
		'overview'    => ['title' => __('Fleet Overview', 'hmib'),            'span' => 4, 'expandable' => false],
		'utilization' => ['title' => __('Resource Utilization', 'hmib'),      'span' => 4, 'expandable' => false],
		'status'      => ['title' => __('Device Status', 'hmib'),             'span' => 2, 'expandable' => false],
		'storage'     => ['title' => __('Storage Utilization', 'hmib'),       'span' => 2, 'expandable' => false],
		'uptime'      => ['title' => __('Uptime Distribution', 'hmib'),       'span' => 2, 'expandable' => false],
		'ostypes'     => ['title' => __('OS Type Distribution', 'hmib'),      'span' => 4, 'expandable' => true],
		'top_cpu'     => ['title' => __('Top Processes by CPU', 'hmib'),      'span' => 4, 'expandable' => true],
		'top_memory'  => ['title' => __('Top Processes by Memory', 'hmib'),   'span' => 4, 'expandable' => true],
		'restarts'    => ['title' => __('Recently Restarted Processes', 'hmib'), 'span' => 4, 'expandable' => true],
		'software_changes' => ['title' => __('Software Changes', 'hmib'),    'span' => 4, 'expandable' => true],
	];
}

/**
 * Render a pie chart of Device counts beside a legend of each slice's name,
 * count and share. Slices take the series colours in order, so pass six at
 * most, unless each has a severity 'tone' of its own ('up', 'warn', 'down'
 * or 'none'). A slice of no Devices is only in the legend; any other is drawn
 * at 1% of the circle or more, taken from the largest slice.
 *
 * @param array $slices The slices, each with a 'name', a 'devices' count and optionally a 'tone'.
 *
 * @return string The pie HTML.
 */
function hmib_summary_pie(array $slices): string {
	$total  = max(1, array_sum(array_column($slices, 'devices')));
	// A gap between slices tells apart neighbours whose colours are close for colour-blind readers.
	$gap    = cacti_sizeof(array_filter(array_column($slices, 'devices'))) > 1 ? 0.5 : 0.0;
	// Each slice of a Device or more shows, at 1% of the circle or more, taken from the largest.
	$shares = array_map(fn ($devices): float => (int) $devices > 0 ? max((int) $devices / $total * 100, 1.0) : 0.0, array_column(array_values($slices), 'devices'));

	if (cacti_sizeof($shares)) {
		$shares[array_search(max($shares), $shares, true)] -= max(0.0, array_sum($shares) - 100);
	}

	$offset = 0.0;
	$arcs   = '';
	$legend = '';
	$parts  = [];

	foreach (array_values($slices) as $index => $slice) {
		$count = (int) $slice['devices'];
		$pct   = $count / $total * 100;
		$tone  = $slice['tone'] ?? 's' . ($index + 1);
		$value = number_format_i18n($count, 0) . ' (' . number_format_i18n($pct, $pct > 0 && $pct < 10 ? 1 : 0) . '%)';
		$dash  = $shares[$index] - min($gap, $shares[$index] / 2);

		$parts[] = $slice['name'] . ': ' . $value;

		// A stroke as wide as the circle is across fills it: r 25 and width 50, set in hmib.css.
		// No <title> tooltip: Cacti's top-tab load drops the page after its second '</title>'. The legend has the text.
		$arcs .= $count === 0 ? '' : '<circle class="ccDonutSeg ccDonutSeg--' . $tone . '" cx="50" cy="50" r="25" fill="none" pathLength="100"'
			. ' stroke-dasharray="' . number_format($dash, 2, '.', '') . ' ' . number_format(100 - $dash, 2, '.', '') . '"'
			. ' stroke-dashoffset="' . number_format(-$offset, 2, '.', '') . '"></circle>';

		$legend .= '<div class="hmibPieRow">'
			. '<span class="ccStackChip ccStackChip--' . $tone . '"></span>'
			. '<span class="hmibPieLabel" title="' . html_escape($slice['name']) . '">' . html_escape($slice['name']) . '</span>'
			. '<span class="hmibPieValue">' . html_escape($value) . '</span>'
			. '</div>';

		$offset += $shares[$index];
	}

	return '<div class="hmibPie">'
		. '<svg class="hmibPieSvg" viewBox="0 0 100 100" role="img" aria-label="' . html_escape(implode(', ', $parts)) . '">'
		. '<g transform="rotate(-90 50 50)">' . $arcs . '</g></svg>'
		. '<div class="hmibPieLegend">' . $legend . '</div>'
		. '</div>';
}

/**
 * Render a min/avg/max bullet chart: a 0..scale track, a translucent band from
 * min to max, and a strong marker at the average.
 *
 * @param string     $label    The metric label.
 * @param float|null $min      The minimum value, or null when unavailable.
 * @param float|null $avg      The average value, or null when unavailable.
 * @param float|null $max      The maximum value, or null when unavailable.
 * @param float      $scale    The axis maximum (full-width value).
 * @param string     $severity 'up'/'recovering'/'down' to tint the band, else '' (neutral).
 * @param string     $format   'percent', 'number' or 'uptime' value formatting.
 *
 * @return string The bullet HTML.
 */
function hmib_summary_bullet(string $label, ?float $min, ?float $avg, ?float $max, float $scale, string $severity, string $format): string {
	$fmt = function(?float $value) use ($format): string {
		if ($value === null) {
			return __('N/A', 'hmib');
		}

		switch ($format) {
			case 'percent':
				return number_format_i18n($value, 1) . '%';
			case 'uptime':
				return hmib_dashboard_format_uptime((int) $value);
			default:
				return number_format_i18n($value, 0);
		}
	};

	$head = '<div class="ccBulletHead"><span class="ccBulletLabel">' . html_escape($label) . '</span><span class="ccBulletAvg">' . html_escape($fmt($avg)) . '</span></div>';

	if ($avg === null || $scale <= 0) {
		return '<div class="ccBullet">' . $head . '<div class="ccBulletTrack"></div></div>';
	}

	$lo = max(0.0, min($scale, (float) ($min ?? $avg)));
	$hi = max(0.0, min($scale, (float) ($max ?? $avg)));
	$av = max(0.0, min($scale, (float) $avg));

	$left  = $lo / $scale * 100;
	$width = max(0.75, ($hi - $lo) / $scale * 100);
	$mark  = $av / $scale * 100;

	$sev = hmib_dashboard_severity_class($severity);

	return '<div class="ccBullet">' . $head
		. '<div class="ccBulletTrack">'
		. '<div class="ccBulletRange ccBulletRange--' . $sev . '" style="left:' . number_format($left, 2, '.', '') . '%;width:' . number_format($width, 2, '.', '') . '%"></div>'
		. '<div class="ccBulletMarker" style="left:' . number_format($mark, 2, '.', '') . '%"></div>'
		. '</div>'
		. '<div class="ccBulletScale"><span>' . html_escape($fmt($min)) . '</span><span>' . html_escape($fmt($max)) . '</span></div>'
		. '</div>';
}

/**
 * The header severity accent for a Fleet Dashboard card, or '' for neutral.
 *
 * @param string $key    The card identifier.
 * @param int    $ostype The host_type scope.
 * @param int[]  $sites  The Cacti sites to scope to; empty for all.
 *
 * @return string One of 'up', 'recovering', 'down' or ''.
 */
function hmib_summary_card_state(string $key, int $ostype, array $sites = []): string {
	$stats = hmib_summary_stats($ostype, $sites);

	if (!cacti_sizeof($stats)) {
		return '';
	}

	switch ($key) {
		case 'utilization':
			return $stats['avgCpu'] !== null ? hmib_dashboard_severity((float) $stats['avgCpu'], 'cpu') : '';
		case 'storage':
			$storage = hmib_summary_storage_stats($ostype, $sites);

			return isset($storage['avgPct']) && $storage['avgPct'] !== null ? hmib_dashboard_severity((float) $storage['avgPct']) : '';
		case 'status':
			if ((int) $stats['down'] > 0) {
				return 'down';
			}

			if ((int) $stats['recovering'] > 0) {
				return 'recovering';
			}

			return (int) $stats['up'] > 0 ? 'up' : '';
	}

	return '';
}

/**
 * How many of a card's items fit a row budget. When they do not all fit,
 * one row is kept for the "+N more" line, and at least one row of items is
 * shown.
 *
 * @param int      $count   The number of items.
 * @param int|null $rows    The rows the items may use, or null for no limit.
 * @param int      $per_row How many items share a row.
 *
 * @return int The number of items to show.
 */
function hmib_summary_fit(int $count, ?int $rows, int $per_row = 1): int {
	if ($rows === null || $count <= $rows * $per_row) {
		return $count;
	}

	return min($count, max(1, $rows - 1) * $per_row);
}

/**
 * Render Card API stat tiles. Each tile has a 'value' and a 'label' and
 * optionally a 'severity' (an hmib severity token), a 'title' (the tooltip)
 * and an 'href'; a tile with an href is a link to the list behind its number.
 *
 * @param array $tiles The tiles.
 *
 * @return string The tiles HTML.
 */
function hmib_dashboard_tiles(array $tiles): string {
	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$class = 'ccTile' . (!empty($tile['severity']) ? ' ccTile--' . hmib_dashboard_severity_class($tile['severity']) : '');
		$title = !empty($tile['title']) ? ' title="' . html_escape($tile['title']) . '"' : '';
		$inner = '<span class="ccTileValue">' . html_escape($tile['value']) . '</span><span class="ccTileLabel">' . html_escape($tile['label']) . '</span>';

		if (!empty($tile['href'])) {
			$html .= '<a class="' . $class . ' hmibDashTileLink" href="' . html_escape($tile['href']) . '"' . $title . '>' . $inner . '</a>';
		} else {
			$html .= '<div class="' . $class . '"' . $title . '>' . $inner . '</div>';
		}
	}

	return $html . '</div>';
}

/**
 * The Devices tab URL that lists the Devices of a Fleet Dashboard scope in
 * one status. Every filter of the tab is set, so a filter the user left on
 * the tab cannot hide Devices the tile counts.
 *
 * @param int   $ostype The host_type scope (-1 = all types).
 * @param int[] $sites  The selected site ids; empty for all.
 * @param int   $status The host status, or -1 for every status.
 *
 * @return string The URL.
 */
function hmib_summary_devices_url(int $ostype, array $sites, int $status): string {
	global $config;

	return ($config['url_path'] ?? '/') . 'plugins/hmib/hmib.php?' . http_build_query([
		'action'   => 'devices',
		'ostype'   => $ostype,
		'site'     => cacti_sizeof($sites) ? implode(',', $sites) : '-1',
		'status'   => $status,
		'template' => -1,
		'process'  => -1,
		'filter'   => '',
		'page'     => 1,
	]);
}

/**
 * The muted "+N more" line that ends a card cut to its row budget, linking
 * to the Fleet Dashboard.
 *
 * @param int $hidden The number of items left out.
 *
 * @return string The line, or '' when nothing was left out.
 */
function hmib_summary_more(int $hidden): string {
	global $config;

	if ($hidden <= 0) {
		return '';
	}

	return '<div class="ccEmpty"><a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/hmib/hmib.php?action=summary_dashboard') . '">'
		. html_escape(sprintf(__('+%s more', 'hmib'), number_format_i18n($hidden, 0))) . '</a></div>';
}

/**
 * Render the inner body HTML of a single Fleet Dashboard card.
 *
 * With a row budget (the Intropage panels) every table, list or bar row,
 * every line of two tiles and the "+N more" line counts as one row, and the
 * card is cut to fit; without one (the dashboard) the card is complete.
 *
 * @param string   $key    The card identifier.
 * @param int      $ostype The host_type scope (-1 = all types).
 * @param int[]    $sites  The Cacti sites to scope to; empty for all.
 * @param int|null $rows   The rows the body may use, or null for no limit.
 *
 * @return string The card body HTML.
 */
function hmib_summary_card_body(string $key, int $ostype, array $sites = [], ?int $rows = null): string {
	$stats = hmib_summary_stats($ostype, $sites);

	ob_start();

	if (!cacti_sizeof($stats) || (int) $stats['devices'] === 0) {
		print '<p class="ccEmpty">' . __esc('No Host MIB devices in this scope yet.', 'hmib') . '</p>';

		return (string) ob_get_clean();
	}

	switch ($key) {
		case 'overview':
			$linked = hmib_user_realm_allowed(hmib_permission_user());
			$tiles  = [];

			// Each status tile lists its Devices on the Devices tab, whose Status filter matches hrSystem.host_status.
			foreach ([
				[-1, '', $stats['devices'], __('Devices', 'hmib')],
				[3, 'up', $stats['up'], __('Up', 'hmib')],
				[2, 'rec', $stats['recovering'], __('Recovering', 'hmib')],
				[1, 'down', $stats['down'], __('Down', 'hmib')],
				[0, '', $stats['disabled'], __('Disabled', 'hmib')],
			] as $status_tile) {
				$tiles[] = [
					'value'    => number_format_i18n((int) $status_tile[2], 0),
					'label'    => $status_tile[3],
					'severity' => $status_tile[1],
					'title'    => $linked ? __('List these Devices', 'hmib') : '',
					'href'     => $linked ? hmib_summary_devices_url($ostype, $sites, $status_tile[0]) : '',
				];
			}

			$tiles[] = ['value' => number_format_i18n((int) $stats['cpus'], 0), 'label' => __('CPUs', 'hmib')];
			$tiles[] = ['value' => number_format_i18n((int) $stats['users'], 0), 'label' => __('Logins', 'hmib')];
			$tiles[] = ['value' => number_format_i18n((int) $stats['processes'], 0), 'label' => __('Processes', 'hmib')];
			$tiles[] = ['value' => hmib_memory((float) $stats['memTotal']), 'label' => __('Total RAM', 'hmib')];

			$shown = hmib_summary_fit(cacti_sizeof($tiles), $rows, 2);

			print hmib_dashboard_tiles(array_slice($tiles, 0, $shown));
			print hmib_summary_more(cacti_sizeof($tiles) - $shown);

			break;
		case 'utilization':
			$cpu_sev  = $stats['avgCpu'] !== null ? hmib_dashboard_severity((float) $stats['avgCpu'], 'cpu') : 'none';
			$mem_sev  = $stats['avgMem'] !== null ? hmib_dashboard_severity((float) $stats['avgMem'], 'memory') : 'none';
			$swap_sev = $stats['avgSwap'] !== null ? hmib_dashboard_severity((float) $stats['avgSwap'], 'memory') : 'none';

			$bullets   = [];
			$bullets[] = hmib_summary_bullet(__('CPU %', 'hmib'), $stats['minCpu'], $stats['avgCpu'], $stats['maxCpu'], 100.0, $cpu_sev, 'percent');
			$bullets[] = hmib_summary_bullet(__('Memory %', 'hmib'), $stats['minMem'], $stats['avgMem'], $stats['maxMem'], 100.0, $mem_sev, 'percent');

			if ($stats['avgSwap'] !== null) {
				$bullets[] = hmib_summary_bullet(__('Swap %', 'hmib'), $stats['minSwap'], $stats['avgSwap'], $stats['maxSwap'], 100.0, $swap_sev, 'percent');
			}

			$proc_scale = max(1.0, (float) ($stats['maxProc'] ?? 1));
			$bullets[]  = hmib_summary_bullet(__('Processes / host', 'hmib'), $stats['minProc'], $stats['avgProc'], $stats['maxProc'], $proc_scale, 'none', 'number');

			$shown = hmib_summary_fit(cacti_sizeof($bullets), $rows);

			print implode('', array_slice($bullets, 0, $shown));
			print hmib_summary_more(cacti_sizeof($bullets) - $shown);

			break;
		case 'status':
			// Status colours, not series ones: the slices are states.
			print hmib_summary_pie([
				['name' => __('Up', 'hmib'),         'devices' => (int) $stats['up'],         'tone' => 'up'],
				['name' => __('Recovering', 'hmib'), 'devices' => (int) $stats['recovering'], 'tone' => 'warn'],
				['name' => __('Down', 'hmib'),       'devices' => (int) $stats['down'],       'tone' => 'down'],
				['name' => __('Disabled', 'hmib'),   'devices' => (int) $stats['disabled'],   'tone' => 'none'],
			]);

			break;
		case 'storage':
			$storage = hmib_summary_storage_stats($ostype, $sites);

			if (!cacti_sizeof($storage) || (int) $storage['volumes'] === 0) {
				print '<p class="ccEmpty">' . __esc('No storage volumes detected in this scope.', 'hmib') . '</p>';

				break;
			}

			$storage_sev = $storage['avgPct'] !== null ? hmib_dashboard_severity((float) $storage['avgPct']) : 'none';
			print hmib_summary_bullet(__('Used %', 'hmib'), $storage['minPct'], $storage['avgPct'], $storage['maxPct'], 100.0, $storage_sev, 'percent');

			$kv = [
				'<tr><th>' . __esc('Volumes', 'hmib') . '</th><td>' . number_format_i18n((int) $storage['volumes'], 0) . '</td></tr>',
				'<tr><th>' . __esc('Total Capacity', 'hmib') . '</th><td>' . html_escape(hmib_memory((float) $storage['totalBytes'])) . '</td></tr>',
				'<tr><th>' . __esc('Used', 'hmib') . '</th><td>' . html_escape(hmib_memory((float) $storage['usedBytes'])) . '</td></tr>',
			];

			// The bullet above uses one row of the budget.
			$shown = hmib_summary_fit(cacti_sizeof($kv), $rows === null ? null : $rows - 1);

			print '<table class="hmibDashTable hmibDashKv"><tbody>';
			print implode('', array_slice($kv, 0, $shown));
			print '</tbody></table>';
			print hmib_summary_more(cacti_sizeof($kv) - $shown);

			break;
		case 'uptime':
			$up_scale = max(1.0, (float) ($stats['maxUptime'] ?? 1));
			print hmib_summary_bullet(__('Uptime', 'hmib'), $stats['minUptime'], $stats['avgUptime'], $stats['maxUptime'], $up_scale, 'none', 'uptime');

			break;
		case 'ostypes':
			$unknown_label = __('Unknown', 'hmib');
			$type_where    = $ostype >= 0 ? 'WHERE hrs.host_type = ?' : '';
			$type_where   .= hmib_host_filter_sql('hrs.host_id', $type_where != '' ? ' AND ' : ' WHERE ');
			$type_params   = [$unknown_label];

			if ($ostype >= 0) {
				$type_params[] = $ostype;
			}

			$type_where .= hmib_summary_site_sql($sites, 'hrs.host_id', $type_params, $type_where != '' ? ' AND ' : ' WHERE ');

			$types = db_fetch_assoc_prepared("SELECT
				CONCAT_WS('', IF(hrst.name = '' OR hrst.name IS NULL, ?, hrst.name), IF(hrst.version = '' OR hrst.version IS NULL, '', CONCAT(' ', hrst.version))) AS name,
				COUNT(*) AS devices
				FROM plugin_hmib_hrSystem AS hrs
				LEFT JOIN plugin_hmib_hrSystemTypes AS hrst ON hrs.host_type = hrst.id
				$type_where
				GROUP BY hrs.host_type
				ORDER BY devices DESC", $type_params);

			if (!cacti_sizeof($types)) {
				// @codeCoverageIgnoreStart -- unreachable: a scope with devices
				// always has at least one OS-type group to list here.
				print '<p class="ccEmpty">' . __esc('No OS types recorded.', 'hmib') . '</p>';

				break;
				// @codeCoverageIgnoreEnd
			}

			// A pie reads six slices at most, and each legend row is a row of the budget:
			// the smallest OS types are folded into one Other slice.
			$max    = $rows === null ? 6 : max(2, min(6, $rows));
			$slices = array_slice($types, 0, cacti_sizeof($types) > $max ? $max - 1 : $max);
			$rest   = array_slice($types, cacti_sizeof($slices));

			if (cacti_sizeof($rest)) {
				$slices[] = [
					'name'    => __('Other (%s OS Types)', number_format_i18n(cacti_sizeof($rest), 0), 'hmib'),
					'devices' => array_sum(array_column($rest, 'devices')),
				];
			}

			print hmib_summary_pie($slices);

			break;
		case 'top_cpu':
		case 'top_memory':
			$by_cpu = ($key === 'top_cpu');
			$where  = ($ostype >= 0 ? 'AND hrs.host_type = ?' : '') . hmib_host_filter_sql('hrswr.host_id');
			$params = $ostype >= 0 ? [$ostype] : [];
			$where .= hmib_summary_site_sql($sites, 'hrswr.host_id', $params);

			$processes = db_fetch_assoc_prepared("SELECT hrswr.name AS name,
				COUNT(DISTINCT hrswr.host_id) AS hosts,
				AVG(hrswr.perfCPU) AS avgCpu, MAX(hrswr.perfCPU) AS maxCpu,
				AVG(hrswr.perfMemory) AS avgMem, MAX(hrswr.perfMemory) AS maxMem
				FROM plugin_hmib_hrSWRun AS hrswr
				INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = hrswr.host_id
				WHERE hrswr.name != '' AND hrswr.name != 'System Idle Process' AND hrs.host_status >= 2 $where
				GROUP BY hrswr.name
				ORDER BY " . ($by_cpu ? 'maxCpu' : 'maxMem') . " DESC
				LIMIT 15", $params);

			$metric_head = $by_cpu ? __esc('Max CPU (s)', 'hmib') : __esc('Max Memory', 'hmib');

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Hosts', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . $metric_head . '</th>'
				. '<th>' . __esc('Relative', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			$shown = 0;

			if (cacti_sizeof($processes)) {
				$peak = 1.0;
				foreach ($processes as $process) {
					$peak = max($peak, (float) ($by_cpu ? $process['maxCpu'] : $process['maxMem']));
				}

				// The header row uses one row of the budget.
				$shown = hmib_summary_fit(cacti_sizeof($processes), $rows === null ? null : $rows - 1);

				foreach (array_slice($processes, 0, $shown) as $process) {
					if ($by_cpu) {
						$raw     = (float) $process['maxCpu'];
						$display = number_format_i18n($raw / 100, 0);
					} else {
						$raw     = (float) $process['maxMem'];
						$display = hmib_memory($raw * 1024);
					}

					$width = $raw / $peak * 100;

					print '<tr>'
						. '<td>' . html_escape($process['name']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . (int) $process['hosts'] . '">' . number_format_i18n((int) $process['hosts'], 0) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . $raw . '">' . html_escape($display) . '</td>'
						. '<td><span class="ccMiniBar"><span class="ccMiniBarFill" style="width:' . number_format($width, 2, '.', '') . '%"></span></span></td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="4" class="ccEmpty">' . __esc('No process statistics recorded.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';
			print hmib_summary_more(cacti_sizeof($processes) - $shown);

			break;
		case 'software_changes':
			$params = $ostype >= 0 ? [$ostype] : [];
			$where  = ($ostype >= 0 ? ' AND hrs.host_type = ?' : '') . hmib_host_filter_sql('ev.host_id') . hmib_summary_site_sql($sites, 'ev.host_id', $params);

			$events = (array) db_fetch_assoc_prepared("SELECT ev.name, ev.previous, ev.event, ev.time, host.description
				FROM plugin_hmib_hrSWInstalled_events AS ev
				INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = ev.host_id
				INNER JOIN host ON host.id = ev.host_id
				WHERE ev.time >= NOW() - INTERVAL 30 DAY $where
				ORDER BY ev.time DESC, ev.id DESC
				LIMIT 15", $params);

			$shown = hmib_summary_fit(cacti_sizeof($events), $rows === null ? null : $rows - 1);

			print hmib_software_changes_table(array_slice($events, 0, $shown), true);
			print hmib_summary_more(cacti_sizeof($events) - $shown);

			break;
		case 'restarts':
			$where  = ($ostype >= 0 ? 'AND hrs.host_type = ?' : '') . hmib_host_filter_sql('ev.host_id');
			$params = $ostype >= 0 ? [$ostype] : [];
			$where .= hmib_summary_site_sql($sites, 'ev.host_id', $params);

			// MariaDB's ONLY_FULL_GROUP_BY wants the description grouped, though the host id fixes it.
			// The name is grouped by its bytes: the collation would merge names that differ only in case.
			$restarts = db_fetch_assoc_prepared("SELECT h.description, MIN(ev.name) AS name, COUNT(*) AS restarts, MAX(ev.time) AS last_restart
				FROM plugin_hmib_hrSWRun_events AS ev
				INNER JOIN plugin_hmib_hrSystem AS hrs ON hrs.host_id = ev.host_id
				INNER JOIN host AS h ON h.id = ev.host_id
				WHERE ev.event = 'restart' AND ev.time >= NOW() - INTERVAL 1 DAY $where
				GROUP BY ev.host_id, h.description, BINARY ev.name
				ORDER BY last_restart DESC, h.description, name
				LIMIT 30", $params);

			print '<table class="hmibDashTable"><thead><tr>'
				. '<th class="hmibDashSortable">' . __esc('Device', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Process', 'hmib') . '</th>'
				. '<th class="hmibDashSortable hmibDashNum" data-sort="num">' . __esc('Restarts', 'hmib') . '</th>'
				. '<th class="hmibDashSortable">' . __esc('Last Restart', 'hmib') . '</th>'
				. '</tr></thead><tbody>';

			$shown = 0;

			if (cacti_sizeof($restarts)) {
				// The header row uses one row of the budget.
				$shown = hmib_summary_fit(cacti_sizeof($restarts), $rows === null ? null : $rows - 1);

				foreach (array_slice($restarts, 0, $shown) as $restart) {
					print '<tr>'
						. '<td>' . html_escape((string) $restart['description']) . '</td>'
						. '<td>' . html_escape((string) $restart['name']) . '</td>'
						. '<td class="hmibDashNum" data-sort-value="' . (int) $restart['restarts'] . '">' . number_format_i18n((int) $restart['restarts'], 0) . '</td>'
						. '<td>' . html_escape((string) $restart['last_restart']) . '</td>'
						. '</tr>';
				}
			} else {
				print '<tr class="hmibDashEmptyRow"><td colspan="4" class="ccEmpty">' . __esc('No process restarted in the last 24 hours.', 'hmib') . '</td></tr>';
			}

			print '</tbody></table>';
			print hmib_summary_more(cacti_sizeof($restarts) - $shown);

			break;
	}

	return (string) ob_get_clean();
}

/**
 * The names of the alarm kinds.
 *
 * @return array<string, string> The translated names by kind.
 */
function hmib_alarm_kinds(): array {
	return [
		'process_missing'   => __('Process Missing', 'hmib'),
		'process_restart'   => __('Process Restart', 'hmib'),
		'memory_growth'     => __('Process Memory Growth', 'hmib'),
		'memory_sustained'  => __('Process Memory Over Static Limit', 'hmib'),
		'memory_repeated'   => __('Process Memory Repeated', 'hmib'),
		'memory_rapid'      => __('Process Memory Rapid Growth', 'hmib'),
		'memory_baseline'   => __('Process Memory Above Baseline', 'hmib'),
		'device_reboot'     => __('Device Reboot', 'hmib'),
		'collection_failed' => __('Collection Failed', 'hmib'),
		'cpu'               => __('CPU', 'hmib'),
		'memory'            => __('Memory', 'hmib'),
		'storage'           => __('Storage', 'hmib'),
		'filesystem_read_only' => __('Read-only Filesystem', 'hmib'),
	];
}

/**
 * The translated name of an alarm kind.
 *
 * @param string $kind One of HMIB_ALARM_KINDS.
 *
 * @return string The name, or the kind itself when unknown.
 */
function hmib_alarm_kind_label(string $kind): string {
	return hmib_alarm_kinds()[$kind] ?? $kind;
}

/**
 * The card colour an alarm severity stands for.
 *
 * @param string $severity One of HMIB_ALARM_SEVERITIES, or '' for none.
 *
 * @return string 'down', 'recovering' or '' (neutral).
 */
function hmib_alarm_state(string $severity): string {
	switch ($severity) {
		case 'critical':
		case 'major':
			return 'down';
		case 'minor':
		case 'warning':
			return 'recovering';
	}

	return '';
}

/**
 * The names of the alarm severities, most severe first.
 *
 * @return array<string, string> The translated names by severity.
 */
function hmib_alarm_severities(): array {
	return [
		'critical' => __('Critical', 'hmib'),
		'major'    => __('Major', 'hmib'),
		'minor'    => __('Minor', 'hmib'),
		'warning'  => __('Warning', 'hmib'),
		'info'     => __('Info', 'hmib'),
	];
}

/**
 * The pill HTML of an alarm severity.
 *
 * @param string $severity One of HMIB_ALARM_SEVERITIES.
 *
 * @return string
 */
function hmib_alarm_severity_pill(string $severity): string {
	$labels  = hmib_alarm_severities();
	$classes = ['down' => 'ccPill--down', 'recovering' => 'ccPill--warn', '' => 'ccPill--none'];

	return '<span class="ccPill ' . $classes[hmib_alarm_state($severity)] . '">' . html_escape($labels[$severity] ?? $severity) . '</span>';
}

/**
 * An alarm's subject with its summary below it, as escaped HTML.
 *
 * @param array $alarm A row with subject and summary.
 *
 * @return string
 */
function hmib_alarm_subject_html(array $alarm): string {
	return html_escape($alarm['subject'] !== '' ? $alarm['subject'] : '-')
		. ($alarm['summary'] !== '' ? '<br><span class="hmibCollectionReason">' . html_escape($alarm['summary']) . '</span>' : '');
}

/**
 * The open alarms of the Devices the user may see, most severe first.
 *
 * @param string $sql_where More conditions on the alarm alias al, starting with AND.
 * @param array  $params    Their bound values.
 * @param int    $limit     The most rows returned.
 *
 * @return array{rows: array, total: int}
 */
function hmib_open_alarms(string $sql_where, array $params, int $limit): array {
	$sql_from = "FROM plugin_hmib_alarms AS al
		INNER JOIN host
		ON host.id = al.host_id
		WHERE al.status = 'raised'" . hmib_host_filter_sql('al.host_id') . $sql_where;

	$rows = db_fetch_assoc_prepared("SELECT al.host_id, al.kind, al.subject, al.severity, al.summary, al.first_raised, host.description
		$sql_from
		ORDER BY FIELD(al.severity, 'critical', 'major', 'minor', 'warning', 'info'), al.first_raised DESC, al.id DESC
		LIMIT " . $limit, $params);

	$rows  = cacti_sizeof($rows) ? $rows : [];
	$total = cacti_sizeof($rows) < $limit ? cacti_sizeof($rows) : (int) db_fetch_cell_prepared("SELECT COUNT(*) $sql_from", $params);

	return ['rows' => $rows, 'total' => $total];
}

