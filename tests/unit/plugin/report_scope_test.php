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
			[$sql, $params]   = $unionQuery($kind, $viewer(), ['severity' => 'critical', 'device_id' => 5, 'source' => 'thold']);
			[$local, $mirror] = explode(' UNION ALL ', $sql, 2);

			expect(substr_count($local, $marker))->toBe(1);
			expect(substr_count($mirror, $marker))->toBe(1);

			foreach (['e.device_id = ?', 'e.severity = ?', 'e.source = ?'] as $predicate) {
				expect($mirror)->toContain($predicate);
			}
			expect(count($params))->toBe(substr_count($sql, '?'));
		}
	});

	it('applies acknowledged filter to mirrored conditions', function () use ($unionQuery, $viewer): void {
		alarmmanager_test_load('includes/reports.php');

		foreach (['1' => 1, '0' => 0] as $acknowledged => $bound) {
			[$sql, $params] = $unionQuery('conditions', $viewer(), ['acknowledged' => (string) $acknowledged]);
			expect(explode(' UNION ALL ', $sql, 2)[1])->toContain(' AND 0 = ?');
			expect($params[array_key_last($params)])->toBe($bound);
			expect(count($params))->toBe(substr_count($sql, '?'));
		}
		[$sql] = $unionQuery('conditions', $viewer(), []);
		expect($sql)->not->toContain(' AND 0 = ?');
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

	it('submits inherited workflow filters on the dashboard', function (): void {
		alarmmanager_test_load('includes/web_view.php');
		$filters = alarmmanager_report_filters(['reason' => 'cooldown', 'collector_id' => 7, 'job' => 'attempt']);

		ob_start();

		try {
			alarmmanager_dashboard_toolbar($filters, [], 0);
			$markup = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		expect($markup)->toMatch('/name="reason"[^>]* value="cooldown"/');
		expect($markup)->toMatch('/name="collector_id">.*?<option value="7" selected>/');
		expect($markup)->toMatch('/name="job">.*?<option value="attempt" selected>/');
	});

	it('uses the same status and endpoint for workflow filters on both views', function (): void {
		alarmmanager_test_load('includes/reports.php');

		foreach (['processing' => 'completed', 'attempt' => 'success'] as $job => $status) {
			$filters            = alarmmanager_report_filters(['job' => $job, 'status' => $status, 'endpoint_id' => 3, 'collector_id' => 1]);
			[$sql, $parameters] = alarmmanager_dashboard_events(['admin' => true, 'device_sql' => '1=1'], $filters, 'e.transition');
			expect($sql)->toContain($job === 'attempt' ? 'delivery.endpoint_id = ?' : 'job.status = ?');
			expect($parameters)->toContain($status);
			expect($parameters)->toHaveCount($job === 'attempt' ? 5 : 4);
		}
	});
});
