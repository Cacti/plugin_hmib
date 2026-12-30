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

namespace Cacti\Hmib;

use InvalidArgumentException;

/**
 * Compiles the filter documents of the visual query builder into parameterized
 * SQL. Taken from the syslog plugin, with decimal, date and choice values,
 * fields that search several columns and fields of a related table added.
 *
 * A field is ['type' => 'string'|'integer'|'number'|'date'|'choice',
 * 'columns' => trusted SQL expressions, 'operators' => the ones allowed] and
 * may have 'exists', an EXISTS () condition with %s for the comparison.
 */
class QueryBuilder {
	private const MAX_DEPTH      = 16;
	private const MAX_CONDITIONS = 128;
	private const MAX_JSON_BYTES = 8192;

	/**
	 * Compiles a filter document.
	 *
	 * @param string $json   The versioned filter document.
	 * @param array  $fields The fields by name; their columns are trusted SQL.
	 *
	 * @return array{sql:string,params:array<int, string>}
	 *
	 * @throws InvalidArgumentException When the document is invalid.
	 */
	public static function compile(string $json, array $fields): array {
		$params = [];
		$count  = 0;
		$sql    = self::compileConditions(self::decode($json), $fields, $params, $count, 0);

		return ['sql' => $sql, 'params' => $params];
	}

	/**
	 * Reads the conditions of a filter document.
	 *
	 * @param string $json The versioned filter document.
	 *
	 * @return mixed The conditions, not validated yet.
	 *
	 * @throws InvalidArgumentException When the document is invalid.
	 */
	public static function decode(string $json) {
		if ($json === '' || strlen($json) > self::MAX_JSON_BYTES) {
			throw new InvalidArgumentException('The filter is empty or exceeds 8192 bytes.');
		}

		$document = json_decode($json, true, 48);

		if (!is_array($document) || ($document['version'] ?? null) !== 1 || !isset($document['conditions'])) {
			throw new InvalidArgumentException('The filter schema or version is not supported.');
		}

		self::assertKeys($document, ['version', 'conditions']);

		return $document['conditions'];
	}

	/**
	 * The date presets, aligned with Cacti's timespan selector: 'last' holds the
	 * rolling spans, 'during' the calendar ones.
	 *
	 * @return array{last: array<int|string, string>, during: array<string, string>} Labels by value.
	 */
	public static function presets(): array {
		return [
			'last' => [
				'1800'    => __('%d minutes', 30, 'hmib'),
				'3600'    => __('%d hour', 1, 'hmib'),
				'7200'    => __('%d hours', 2, 'hmib'),
				'14400'   => __('%d hours', 4, 'hmib'),
				'21600'   => __('%d hours', 6, 'hmib'),
				'43200'   => __('%d hours', 12, 'hmib'),
				'86400'   => __('%d day', 1, 'hmib'),
				'172800'  => __('%d days', 2, 'hmib'),
				'259200'  => __('%d days', 3, 'hmib'),
				'345600'  => __('%d days', 4, 'hmib'),
				'604800'  => __('%d week', 1, 'hmib'),
				'1209600' => __('%d weeks', 2, 'hmib'),
				'2592000' => __('%d days', 30, 'hmib'),
				'1months' => __('%d month', 1, 'hmib'),
				'2months' => __('%d months', 2, 'hmib'),
				'3months' => __('%d months', 3, 'hmib'),
				'4months' => __('%d months', 4, 'hmib'),
				'6months' => __('%d months', 6, 'hmib'),
				'1years'  => __('%d year', 1, 'hmib'),
				'2years'  => __('%d years', 2, 'hmib')
			],
			'during' => [
				'day_shift'      => __('Day Shift', 'hmib'),
				'this_day'       => __('This Day', 'hmib'),
				'this_week'      => __('This Week', 'hmib'),
				'this_month'     => __('This Month', 'hmib'),
				'this_year'      => __('This Year', 'hmib'),
				'previous_day'   => __('Previous Day', 'hmib'),
				'previous_week'  => __('Previous Week', 'hmib'),
				'previous_month' => __('Previous Month', 'hmib'),
				'previous_year'  => __('Previous Year', 'hmib')
			]
		];
	}

	/**
	 * Compiles a condition list, and the groups in it.
	 *
	 * @param mixed              $conditions The condition list from the untrusted document.
	 * @param array              $fields     The fields by name.
	 * @param array<int, string> $params     The bound parameters, accumulated by reference.
	 * @param int                $count      The number of conditions compiled so far.
	 * @param int                $depth      The current nesting depth.
	 *
	 * @return string The compiled SQL fragment.
	 *
	 * @throws InvalidArgumentException When the condition list is invalid.
	 */
	private static function compileConditions($conditions, array $fields, array &$params, int &$count, int $depth): string {
		if (!is_array($conditions) || !$conditions || $depth > self::MAX_DEPTH) {
			throw new InvalidArgumentException($depth > self::MAX_DEPTH ? 'The filter nesting is too deep.' : 'The filter must contain a condition.');
		}

		$parts = [];

		foreach (array_values($conditions) as $index => $condition) {
			if (!is_array($condition)) {
				throw new InvalidArgumentException('Each filter condition must be an object.');
			}

			if (++$count > self::MAX_CONDITIONS) {
				throw new InvalidArgumentException('The filter contains too many conditions.');
			}

			$join = $index === 0 ? '' : ($condition['join'] ?? '');

			if ($index > 0 && !in_array($join, ['AND', 'OR'], true)) {
				throw new InvalidArgumentException('A filter connector must be AND or OR.');
			}

			if (isset($condition['rows'])) {
				self::assertKeys($condition, ['join', 'negative', 'rows']);
				$clause = '(' . self::compileConditions($condition['rows'], $fields, $params, $count, $depth + 1) . ')';
			} else {
				self::assertKeys($condition, ['join', 'negative', 'field', 'operator', 'value']);
				$clause = self::compilePredicate($condition, $fields, $params);
			}

			if (!is_bool($condition['negative'] ?? false)) {
				throw new InvalidArgumentException('The filter negative flag must be boolean.');
			}

			if ($condition['negative'] ?? false) {
				$clause = '(NOT ' . $clause . ')';
			}

			$parts[] = ($join !== '' ? $join . ' ' : '') . $clause;
		}

		return implode(' ', $parts);
	}

	/**
	 * Compiles one field, operator and value.
	 *
	 * @param array              $condition The condition from the untrusted document.
	 * @param array              $fields    The fields by name.
	 * @param array<int, string> $params    The bound parameters, accumulated by reference.
	 *
	 * @return string The compiled SQL fragment, in parentheses.
	 *
	 * @throws InvalidArgumentException When the condition is invalid.
	 */
	private static function compilePredicate(array $condition, array $fields, array &$params): string {
		$field    = $condition['field'] ?? '';
		$operator = $condition['operator'] ?? '';
		$value    = $condition['value'] ?? null;

		if (!is_string($field) || !isset($fields[$field]) || !is_string($operator) || !is_scalar($value)) {
			throw new InvalidArgumentException('The filter contains an invalid field, operator, or value.');
		}

		$definition = $fields[$field];
		$value      = (string) $value;

		if (!in_array($operator, $definition['operators'], true)) {
			throw new InvalidArgumentException('The selected operator is not allowed for this field.');
		}

		if ($value === '' || strlen($value) > 2048 || !mb_check_encoding($value, 'UTF-8')) {
			throw new InvalidArgumentException('Filter values must contain between 1 and 2048 bytes.');
		}

		$preset = $operator === 'last' || $operator === 'during';

		if (!$preset) {
			self::assertValue($definition['type'], $value);
		}

		// "Is not running java" is no such row, not some row of another name.
		$none    = $operator === '!=' && isset($definition['exists']);
		$matches = [];

		foreach ($definition['columns'] as $column) {
			$matches[] = $preset ? self::timeSql($column, $operator, $value) : self::compareSql($column, $none ? '=' : $operator, $value, $params);
		}

		$sql = implode(' OR ', $matches);

		if (isset($definition['exists'])) {
			$sql = ($none ? 'NOT ' : '') . sprintf($definition['exists'], $sql);
		}

		return '(' . $sql . ')';
	}

	/**
	 * Checks a value against the type of its field.
	 *
	 * @param string $type  The field type.
	 * @param string $value The value.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the value is not of the type.
	 */
	private static function assertValue(string $type, string $value): void {
		$patterns = [
			'integer' => '/^\d{1,18}\z/',
			'number'  => '/^\d{1,18}(\.\d{1,9})?\z/',
			'choice'  => '/^-?\w{1,32}\z/',
			'date'    => '/^(\d{4})-(\d\d)-(\d\d)( ([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?)?\z/'
		];

		if (isset($patterns[$type]) && (!preg_match($patterns[$type], $value, $match) || ($type === 'date' && !checkdate((int) $match[2], (int) $match[3], (int) $match[1])))) {
			throw new InvalidArgumentException('The value does not fit the selected field.');
		}
	}

	/**
	 * The SQL of one comparison; its value is bound.
	 *
	 * @param string             $column   The trusted SQL column.
	 * @param string             $operator An operator the field allows.
	 * @param string             $value    The value.
	 * @param array<int, string> $params   The bound parameters, accumulated by reference.
	 *
	 * @return string The condition.
	 *
	 * @throws InvalidArgumentException When no such operator exists.
	 */
	private static function compareSql(string $column, string $operator, string $value, array &$params): string {
		$like = ['contains' => ['%', '%'], 'begins' => ['', '%'], 'ends' => ['%', '']];

		if (isset($like[$operator])) {
			$params[] = $like[$operator][0] . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value) . $like[$operator][1];

			return "$column LIKE ? ESCAPE '!'";
		}

		if (!in_array($operator, ['=', '!=', '>', '>=', '<', '<='], true)) {
			throw new InvalidArgumentException('The selected operator is not supported.');
		}

		$params[] = $value;

		return "$column $operator ?";
	}

	/**
	 * The SQL of a date preset, relative to the database clock. Calendar spans
	 * honor Cacti's First Day of the Week and Day Shift settings.
	 *
	 * @param string $column   The trusted SQL column.
	 * @param string $operator 'last' or 'during'.
	 * @param string $value    A preset of that operator.
	 *
	 * @return string The condition.
	 *
	 * @throws InvalidArgumentException When the preset is unknown.
	 */
	private static function timeSql(string $column, string $operator, string $value): string {
		if (!isset(self::presets()[$operator][$value])) {
			throw new InvalidArgumentException('Invalid date preset.');
		}

		if ($operator === 'last') {
			$unit = ['months' => ' MONTH', 'years' => ' YEAR'][ltrim($value, '0..9')] ?? ' SECOND';

			return $column . ' BETWEEN NOW() - INTERVAL ' . (int) $value . $unit . ' AND NOW()';
		}

		if ($value === 'day_shift') {
			$range = [];

			foreach (['day_shift_start' => '07:00', 'day_shift_end' => '18:00'] as $setting => $default) {
				$time    = (string) read_user_setting($setting, $default);
				$time    = explode(':', preg_match('/^([01]?\d|2[0-3]):[0-5]\d/', $time) ? $time : $default);
				$range[] = 'CURDATE() + INTERVAL ' . ((int) $time[0] * 60 + (int) $time[1]) . ' MINUTE';
			}
		} else {
			// Days counted back from today to the configured first day of the week (0 = Sunday).
			$first = max(0, min(6, (int) read_user_setting('first_weekdayid', 1)));

			[$when, $unit] = explode('_', $value);

			$start = [
				'day'   => 'CURDATE()',
				'week'  => 'CURDATE() - INTERVAL (WEEKDAY(CURDATE()) + ' . (8 - $first) . ') % 7 DAY',
				'month' => "CAST(DATE_FORMAT(CURDATE(), '%Y-%m-01') AS DATE)",
				'year'  => 'MAKEDATE(YEAR(CURDATE()), 1)'
			][$unit];
			$step  = ' INTERVAL 1 ' . strtoupper($unit);
			$range = $when === 'this' ? [$start, $start . ' +' . $step] : [$start . ' -' . $step, $start];
		}

		return $column . ' >= ' . $range[0] . ' AND ' . $column . ' < ' . $range[1];
	}

	/**
	 * Refuses properties the document format does not have.
	 *
	 * @param array    $value   The object from the untrusted document.
	 * @param string[] $allowed The allowed keys.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When it has another key.
	 */
	private static function assertKeys(array $value, array $allowed): void {
		if (array_diff(array_keys($value), $allowed)) {
			throw new InvalidArgumentException('The filter contains unsupported properties.');
		}
	}
}
