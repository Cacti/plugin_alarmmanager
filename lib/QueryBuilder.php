<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 */

namespace AlarmManager;

use InvalidArgumentException;

/** Compile versioned visual-filter documents into parameterized SQL. */
class QueryBuilder {
	private const MAX_DEPTH      = 16;
	private const MAX_CONDITIONS = 128;
	private const MAX_JSON_BYTES = 8192;

	/**
	 * @param string               $json   Versioned filter document.
	 * @param array<string, mixed> $fields Map of logical field names to trusted column/type/operator definitions.
	 *
	 * @return array{sql:string,params:array<int, string>}
	 */
	public static function compile(string $json, array $fields): array {
		if ($json === '' || strlen($json) > self::MAX_JSON_BYTES) {
			throw new InvalidArgumentException('The filter is empty or exceeds 8192 bytes.');
		}

		try {
			$document = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $error) {
			throw new InvalidArgumentException('The filter is not valid JSON.', 0, $error);
		}

		if (!is_array($document) || ($document['version'] ?? null) !== 1 || !isset($document['conditions'])) {
			throw new InvalidArgumentException('The filter schema or version is not supported.');
		}

		self::assertKeys($document, ['version', 'conditions']);
		$count  = 0;
		$params = [];
		$sql    = self::compileConditions($document['conditions'], $fields, $params, $count, 0);

		return ['sql' => $sql, 'params' => $params];
	}

	/**
	 * Recursively compile a condition list into SQL.
	 *
	 * @param mixed                $conditions The condition list from the untrusted filter document.
	 * @param array<string, mixed> $fields     Map of logical field names to trusted column/type/operator definitions.
	 * @param array<int, string>   $params     The bound parameters, accumulated by reference.
	 * @param int                  $count      The number of conditions compiled so far, passed by reference.
	 * @param int                  $depth      The current nesting depth.
	 *
	 * @return string The compiled SQL fragment.
	 *
	 * @throws InvalidArgumentException When the condition list is invalid.
	 */
	private static function compileConditions($conditions, array $fields, array &$params, int &$count, int $depth): string {
		if (!is_array($conditions) || !array_is_list($conditions) || !$conditions || $depth > self::MAX_DEPTH) {
			throw new InvalidArgumentException($depth > self::MAX_DEPTH ? 'The filter nesting is too deep.' : 'The filter must contain a condition.');
		}

		$parts = [];

		foreach ($conditions as $index => $condition) {
			if (!is_array($condition)) {
				throw new InvalidArgumentException('Each filter condition must be an object.');
			}

			if (++$count > self::MAX_CONDITIONS) {
				throw new InvalidArgumentException('The filter contains too many conditions.');
			}

			if (isset($condition['join']) && (!is_string($condition['join']) || !in_array(strtoupper($condition['join']), ['AND', 'OR'], true))) {
				throw new InvalidArgumentException('A filter connector must be AND or OR.');
			}
			$join = $index === 0 ? '' : strtoupper($condition['join'] ?? '');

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

			if (array_key_exists('negative', $condition) && !is_bool($condition['negative'])) {
				throw new InvalidArgumentException('The filter negative flag must be boolean.');
			}

			if (($condition['negative'] ?? false) === true) {
				$clause = '(NOT ' . $clause . ')';
			}

			$parts[] = ($join !== '' ? $join . ' ' : '') . $clause;
		}

		return implode(' ', $parts);
	}

	/**
	 * Compile a trusted-operator field row into a parameterized predicate.
	 *
	 * @param array<string, mixed> $condition A single filter condition document.
	 * @param array<string, mixed> $fields    Map of logical field names to trusted column/type/operator definitions.
	 * @param array<int, string>   $params    The bound parameters, accumulated by reference.
	 *
	 * @return string The compiled SQL fragment.
	 *
	 * @throws InvalidArgumentException When the field, operator, or value is invalid.
	 */
	private static function compilePredicate(array $condition, array $fields, array &$params): string {
		$field    = $condition['field'] ?? '';
		$operator = $condition['operator'] ?? '';
		$value    = $condition['value'] ?? null;

		if (!is_string($field) || !isset($fields[$field]) || !is_string($operator) || !is_scalar($value)) {
			throw new InvalidArgumentException('The filter contains an invalid field, operator, or value.');
		}

		$definition = $fields[$field];
		$allowed    = $definition['operators'] ?? [];

		if (!in_array($operator, $allowed, true)) {
			throw new InvalidArgumentException('The selected operator is not allowed for this field.');
		}

		$value = (string) $value;

		if ($value === '' || strlen($value) > 2048) {
			throw new InvalidArgumentException('Filter values must contain between 1 and 2048 bytes.');
		}

		if (($definition['type'] ?? 'string') === 'integer' && !ctype_digit($value)) {
			throw new InvalidArgumentException('The selected field requires a nonnegative integer.');
		}

		if ($operator === 'last') {
			// "In the last N seconds", counted back from the definition's reference time so every half of a report agrees.
			if (!ctype_digit($value) || !is_int($definition['until'] ?? null)) {
				throw new InvalidArgumentException('The selected field requires a nonnegative integer.');
			}
			$params[] = gmdate('Y-m-d H:i:s', max(0, $definition['until'] - (int) $value));
			$sql      = "({$definition['column']} >= ?)";
		} else {
			$sql = self::compileComparison($definition['column'], $operator, $value, $params);
		}

		// A related-row field ("FROM … WHERE correlation") matches when any related row satisfies the comparison.
		return isset($definition['exists']) ? "EXISTS (SELECT 1 FROM {$definition['exists']} AND $sql)" : $sql;
	}

	/**
	 * Compile one column comparison into a parameterized SQL fragment.
	 *
	 * @param string             $column   Trusted column expression.
	 * @param string             $operator Allowed operator for the field.
	 * @param string             $value    Validated filter value.
	 * @param array<int, string> $params   The bound parameters, accumulated by reference.
	 *
	 * @return string The compiled SQL fragment.
	 *
	 * @throws InvalidArgumentException When the operator is not supported.
	 */
	private static function compileComparison(string $column, string $operator, string $value, array &$params): string {
		switch ($operator) {
			case 'has':
				$params[] = $value;

				return "(JSON_CONTAINS($column, JSON_QUOTE(?)) = 1)";
			case 'contains':
				$params[] = '%' . self::escapeLike($value) . '%';

				return "($column LIKE ? ESCAPE '!')";
			case 'begins':
				$params[] = self::escapeLike($value) . '%';

				return "($column LIKE ? ESCAPE '!')";
			case 'ends':
				$params[] = '%' . self::escapeLike($value);

				return "($column LIKE ? ESCAPE '!')";
			case '=':
			case '!=':
			case '>':
			case '>=':
			case '<':
			case '<=':
				$params[] = $value;

				return "($column $operator ?)";
		}

		throw new InvalidArgumentException('The selected operator is not supported.');
	}

	private static function escapeLike(string $value): string {
		return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
	}

	/**
	 * Reject condition property names outside a whitelist.
	 *
	 * @param array<string, mixed> $value   The condition or document to inspect.
	 * @param list<string>         $allowed The allowed property names.
	 *
	 * @throws InvalidArgumentException When an unsupported property is present.
	 */
	private static function assertKeys(array $value, array $allowed): void {
		if (array_diff(array_keys($value), $allowed)) {
			throw new InvalidArgumentException('The filter contains unsupported properties.');
		}
	}
}
