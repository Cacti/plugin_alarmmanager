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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

describe('Report scope', function (): void {
	$marker = '/*VIEWER_SCOPE*/';

	/** @return array{string, list<mixed>} The UNION query a report issues and its parameters. */
	$unionQuery = static function (string $kind, array $scope, array $input): array {
		$captured                                   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use (&$captured): array {
			$captured[] = [$sql, $params];

			return [];
		};

		try {
			alarmmanager_report_list($kind, $scope, alarmmanager_report_filters(['tab' => $kind] + $input));
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}
		$union = array_values(array_filter($captured, static fn (array $call): bool => str_contains($call[0], 'UNION ALL')));
		expect($union)->toHaveCount(1);

		return $union[0];
	};

	$viewer = static fn (): array => [
		'admin'      => false,
		'device_sql' => 'e.device_id IS NOT NULL AND EXISTS (SELECT 1 FROM host AS h WHERE h.id = e.device_id AND h.id IN (5) ' . $marker . ')'
	];

	it('honours the viewer scope on mirrored collector rows', function () use ($marker, $unionQuery, $viewer): void {
		alarmmanager_test_load('includes/reports.php');

		foreach (['events', 'conditions'] as $kind) {
			$query            = json_encode(['version' => 1, 'conditions' => [['field' => 'severity', 'operator' => '=', 'value' => 'critical'], ['join' => 'AND', 'field' => 'source', 'operator' => '=', 'value' => 'thold']]]);
			[$sql, $params]   = $unionQuery($kind, $viewer(), ['query' => $query]);
			[$local, $mirror] = explode(' UNION ALL ', $sql, 2);

			expect(substr_count($local, $marker))->toBe(1);
			expect(substr_count($mirror, $marker))->toBe(1);

			foreach (['(e.severity = ?)', '(e.source = ?)'] as $predicate) {
				expect($mirror)->toContain($predicate);
			}
			expect(count($params))->toBe(substr_count($sql, '?'));
		}
	});

	it('counts in the last from the page time on both halves', function () use ($unionQuery, $viewer): void {
		alarmmanager_test_load('includes/reports.php');
		$query            = json_encode(['version' => 1, 'conditions' => [['field' => 'received', 'operator' => 'last', 'value' => '3600']]]);
		[$sql, $params]   = $unionQuery('events', $viewer(), ['until' => 1700000000, 'query' => $query, 'range' => 999999]);
		[$local, $mirror] = explode(' UNION ALL ', $sql, 2);

		// Events has no window of its own: everything received before the page time, which a Received condition narrows.
		expect($local)->toContain('e.received_at >= ? AND e.received_at < ?');
		expect($mirror)->toContain('h.received_at >= ? AND h.received_at < ?');
		expect(array_count_values($params))->toMatchArray(['1970-01-01 00:00:00' => 2, '2023-11-14 22:13:20' => 2, '2023-11-14 21:13:20' => 2]);
		expect(count($params))->toBe(substr_count($sql, '?'));
	});

	it('keeps administrators unrestricted on mirrored rows', function () use ($marker, $unionQuery): void {
		alarmmanager_test_load('includes/reports.php');
		[$sql] = $unionQuery('events', ['admin' => true, 'device_sql' => '1 = 1'], []);
		expect($sql)->not->toContain($marker);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain('(1 = 1)');
	});

	it('reaches mirrored rows for search conditions', function () use ($unionQuery, $viewer): void {
		alarmmanager_test_load('includes/reports.php');
		$query = static fn (string $field, string $value): string => json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => $value]]]);

		[$sql, $params] = $unionQuery('events', $viewer(), ['query' => $query('decision_reason', 'cooldown')]);
		$mirror         = explode(' UNION ALL ', $sql, 2)[1];
		expect($mirror)->toContain("r.entity = 'decision' AND r.poller_id = e.collector_id");
		expect(count($params))->toBe(substr_count($sql, '?'));

		[$sql, $params] = $unionQuery('events', $viewer(), ['query' => json_encode(['version' => 1, 'conditions' => [['field' => 'summary', 'operator' => 'contains', 'value' => 'disk']]])]);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain("JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.summary'))");
		expect(count($params))->toBe(substr_count($sql, '?'));

		[$sql, $params] = $unionQuery('conditions', $viewer(), ['query' => $query('acknowledged', '1')]);
		expect(explode(' UNION ALL ', $sql, 2)[1])->toContain('0 = ?');
		expect(count($params))->toBe(substr_count($sql, '?'));
	});

	it('applies the dashboard search to local and mirrored rows', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$query   = json_encode(['version' => 1, 'conditions' => [['field' => 'destination', 'operator' => '=', 'value' => '3']]]);
		$filters = alarmmanager_report_filters(['query' => $query]);

		[$sql, $parameters] = alarmmanager_dashboard_events(['admin' => true, 'device_sql' => '1=1'], $filters, 'e.transition');
		[$local, $mirror]   = explode(' UNION ALL ', $sql, 2);
		expect($local)->toContain('wd.event_row_id = e.id AND (wd.endpoint_id = ?)');
		expect($mirror)->toContain("wd.entity = 'delivery' AND wd.poller_id = e.collector_id");
		expect(array_count_values(array_filter($parameters, is_string(...))))->toMatchArray(['3' => 2]);
		expect(count($parameters))->toBe(substr_count($sql, '?'));

		// Mirrored conditions carry the identity the workflow fields correlate on.
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $query, array $params) use (&$sql, &$parameters): array {
			[$sql, $parameters] = [$query, $params];

			return [['active' => 0, 'acknowledged' => 0, 'total' => 0]];
		};
		alarmmanager_dashboard_conditions(['admin' => true, 'device_sql' => '1=1'], $filters);
		unset($GLOBALS['alarmmanager_test_query_handler']);
		expect($sql)->toContain('h.entity_id AS remote_entity_id, h.instance_uuid AS remote_instance_uuid')->toContain("wd.entity = 'delivery'");
		expect(count($parameters))->toBe(substr_count($sql, '?'));
	});
});
