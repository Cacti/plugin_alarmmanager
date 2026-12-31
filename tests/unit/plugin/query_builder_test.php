<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Query builder', function (): void {
	$document = static fn (array $conditions): string => json_encode(['version' => 1, 'conditions' => $conditions], JSON_THROW_ON_ERROR);

	it('keeps groups and wildcard values bound within visibility', function () use ($document): void {
		alarmmanager_test_load('includes/reports.php');
		$query = $document([
			['field' => 'source', 'operator' => '=', 'value' => "x' OR 1=1 --"],
			['join' => 'OR', 'negative' => true, 'rows' => [
				['field' => 'summary', 'operator' => 'contains', 'value' => '50%_!'],
				['join' => 'AND', 'field' => 'device_id', 'operator' => '>=', 'value' => '42']
			]]
		]);
		$filters          = alarmmanager_report_filters(['query' => $query]);
		[$where, $params] = alarmmanager_report_where(['device_sql' => 'e.device_id = 42'], $filters);
		expect($where)->toStartWith('(e.device_id = 42) AND e.received_at >= ? AND e.received_at < ? AND (');
		expect($where)->not->toContain("x' OR");
		expect($where)->toContain(' OR (NOT (');
		expect($params)->toBe([$filters['from'], $filters['to'], "x' OR 1=1 --", '%50!%!_!!%', '42']);
	});

	it('counts in the last back from the reference time', function () use ($document): void {
		$fields = ['received' => ['column' => 'e.received_at', 'operators' => ['last'], 'until' => 1700000000]];
		$last   = static fn (string $value): array => AlarmManager\QueryBuilder::compile($document([['field' => 'received', 'operator' => 'last', 'value' => $value]]), $fields);

		expect($last('3600'))->toBe(['sql' => '(e.received_at >= ?)', 'params' => ['2023-11-14 21:13:20']]);
		// A span longer than the clock has run reaches back to the epoch instead of an impossible date.
		expect($last(str_repeat('9', 20))['params'])->toBe(['1970-01-01 00:00:00']);
		expect(static fn () => $last('1h'))->toThrow(InvalidArgumentException::class);
	});

	it('uses the report aliases and current severity for fields', function () use ($document): void {
		alarmmanager_test_load('includes/reports.php');

		foreach (['deliveries' => 'd.status', 'attempts' => 'a.outcome', 'processing' => 'j.status'] as $kind => $column) {
			$query            = $document([['field' => 'status', 'operator' => '=', 'value' => 'failed']]);
			$filters          = alarmmanager_report_filters(['tab' => $kind, 'query' => $query]);
			[$where, $params] = alarmmanager_report_where(['device_sql' => '1=1'], $filters, null, 'e.severity', $kind);
			expect($where)->toContain('(' . $column . ' = ?)');
			expect($params)->toBe(['failed']);
		}
		$query   = $document([['field' => 'severity', 'operator' => '=', 'value' => 'critical']]);
		$filters = alarmmanager_report_filters(['query' => $query]);
		[$where] = alarmmanager_report_where(['device_sql' => '1=1'], $filters, null, 's.severity');
		expect($where)->toContain('(s.severity = ?)');
	});

	it('rejects malformed, unknown, oversized, and deep filters', function () use ($document): void {
		alarmmanager_test_load('includes/reports.php');
		$fields = alarmmanager_report_query_fields();
		$leaf   = ['field' => 'source', 'operator' => '=', 'value' => 'cacti'];
		$deep   = $leaf;

		for ($i = 0; $i < 18; $i++) {
			$deep = ['rows' => [$deep]];
		}
		$bad = ['', '{', str_repeat('x', 8193), json_encode(['version' => 2, 'conditions' => [$leaf]]), $document([]), $document([['field' => 'mode', 'operator' => '=', 'value' => 'observe']]), $document([['field' => 'source', 'operator' => 'like', 'value' => '%']]), $document([['field' => 'device_id', 'operator' => '=', 'value' => '42 OR 1=1']]), $document([['field' => 'source', 'operator' => '=', 'value' => ['x']]]), $document([['join' => ['AND']] + $leaf]), $document(array_fill(0, 129, ['join' => 'AND'] + $leaf)), $document([$deep])];

		foreach ($bad as $query) {
			expect(static function () use ($query, $fields): void {
				AlarmManager\QueryBuilder::compile($query, $fields);
			})->toThrow(InvalidArgumentException::class);
		}
		expect(static function () use ($document): void {
			alarmmanager_report_filters(['tab' => 'events', 'query' => $document([['field' => 'status', 'operator' => '=', 'value' => 'failed']])]);
		})->toThrow(InvalidArgumentException::class);
	});

	it('keeps query on pagination but omits another report aliases on event details', function () use ($document): void {
		alarmmanager_test_load('includes/web_view.php');
		$query   = $document([['field' => 'status', 'operator' => '=', 'value' => 'failed']]);
		$filters = alarmmanager_report_filters(['tab' => 'deliveries', 'query' => $query]);
		parse_str(parse_url(alarmmanager_report_url($filters, 'deliveries', ['page' => 2]), PHP_URL_QUERY), $params);
		expect($params['query'])->toBe($query);
		expect($params['page'])->toBe('2');
		parse_str(parse_url(alarmmanager_report_url($filters, 'events', ['event_id' => 12]), PHP_URL_QUERY), $params);
		expect($params)->not->toHaveKey('query');
	});

	it('does not allow event selection to hide other reports', function (): void {
		alarmmanager_test_load('includes/reports.php');
		alarmmanager_test_load('includes/web_view.php');
		$filters = alarmmanager_report_filters(['event_id' => 94]);

		foreach (['dashboard', 'conditions', 'deliveries', 'attempts', 'decisions', 'processing'] as $kind) {
			[$where, $params] = alarmmanager_report_where(['device_sql' => 'e.device_id = 42'], $filters, null, 'e.severity', $kind);
			expect($where)->toBe('(e.device_id = 42)');
			expect($params)->toBe([]);
			parse_str(parse_url(alarmmanager_report_url($filters, $kind), PHP_URL_QUERY), $values);
			expect($values)->not->toHaveKey('event_id');
		}
		[$where, $params] = alarmmanager_report_where(['device_sql' => 'e.device_id = 42'], $filters, null, 'e.severity', 'events');
		expect($where)->toBe('(e.device_id = 42) AND e.id = ?');
		expect($params)->toBe([94]);
	});
});
