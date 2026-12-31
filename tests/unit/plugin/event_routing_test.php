<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Event routing', function (): void {
	it('summarises local and mirrored decisions', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			if (str_contains($sql, 'FROM plugin_alarmmanager_decisions')) {
				return [
					['event_row_id' => '42', 'endpoint_id' => '7', 'reason' => 'queued'], ['event_row_id' => '42', 'endpoint_id' => '8', 'reason' => 'queued'],
					['event_row_id' => '43', 'endpoint_id' => '0', 'reason' => 'no_route'],
					['event_row_id' => '44', 'endpoint_id' => '9', 'reason' => 'cooldown'], ['event_row_id' => '44', 'endpoint_id' => '7', 'reason' => 'future_reason']
				];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_remote_history')) {
				expect($params)->toBe(['2026-10-26 20:00:00', 3, 'abc', 5]);

				return [['poller_id' => '3', 'instance_uuid' => 'abc', 'event_row_id' => '5', 'endpoint_id' => '7', 'reason' => 'source_suppressed']];
			}

			return [['id' => '7', 'name' => 'Slack'], ['id' => '8', 'name' => 'SMS']];
		};
		$rows = [['id' => 42], ['id' => 43], ['id' => 44], ['id' => 45], ['id' => null, 'collector_id' => '3', 'received_at' => '2026-10-26 20:00:00', 'remote_entity_id' => '5', 'remote_instance_uuid' => 'abc']];
		expect(alarmmanager_report_routing($rows, [42, 43, 44, 45]))->toBe([
			'Queued → 2 destinations',
			'No matching rule',
			'Cooldown → Deleted destination #9 · future_reason → Slack',
			'—',
			'Suppressed by source → Slack'
		]);
		expect($queries)->toHaveCount(3);
		expect(alarmmanager_report_routing([['id' => null]], []))->toBe(['—']);
	});

	it('searches events by what happened to them', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$fields = alarmmanager_report_query_fields('events');
		expect($fields['decision_reason']['exists'])->toBe('plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id');
		expect($fields['decision_reason']['choices'])->toContain('cooldown');
		expect($fields)->not->toHaveKey('event_row_id')->not->toHaveKey('destination_id');

		// A dashboard link carries the dashboard search to Events and Active conditions, so both accept all of it.
		foreach (['events', 'conditions'] as $kind) {
			expect(array_diff_key(alarmmanager_report_query_fields('dashboard'), alarmmanager_report_query_fields($kind)))->toBe([]);
			expect(array_diff_key(alarmmanager_report_query_fields($kind), alarmmanager_report_remote_fields($kind)))->toBe([]);
		}

		$search   = static fn (string $field, string $value): string => json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => $value]]]);
		$expected = [
			'decision_reason'     => ['no_route', 'plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id AND (r.reason = ?)'],
			'rule_id'             => ['3', 'plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id AND (r.rule_id = ?)'],
			'destination'         => ['7', 'plugin_alarmmanager_deliveries AS wd WHERE wd.event_row_id = e.id AND (wd.endpoint_id = ?)'],
			'attempt_destination' => ['7', 'plugin_alarmmanager_attempts AS wa INNER JOIN plugin_alarmmanager_deliveries AS wd ON wd.id = wa.delivery_id WHERE wd.event_row_id = e.id AND (wd.endpoint_id = ?)'],
			'delivery_status'     => ['failed', 'plugin_alarmmanager_deliveries AS wd WHERE wd.event_row_id = e.id AND (wd.status = ?)'],
			'attempt_outcome'     => ['retry', 'plugin_alarmmanager_attempts AS wa INNER JOIN plugin_alarmmanager_deliveries AS wd ON wd.id = wa.delivery_id WHERE wd.event_row_id = e.id AND (wa.outcome = ?)'],
			'processing_status'   => ['pending', 'plugin_alarmmanager_jobs AS wj WHERE wj.event_row_id = e.id AND (wj.status = ?)']
		];

		foreach ($expected as $field => [$value, $sql]) {
			$compiled = AlarmManager\QueryBuilder::compile($search($field, $value), $fields);
			expect($compiled['sql'])->toBe("EXISTS (SELECT 1 FROM $sql)");
			expect($compiled['params'])->toBe([$value]);
		}

		expect(AlarmManager\QueryBuilder::compile($search('acknowledged', '1'), alarmmanager_report_query_fields('conditions'))['sql'])->toBe('(s.acknowledged = ?)');
	});

	it('searches mirrored events by their mirrored workflow rows', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$captured                                   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $query, array $params) use (&$captured): array {
			$captured[] = [$query, $params];

			return [];
		};
		$query   = json_encode(['version' => 1, 'conditions' => [['field' => 'decision_reason', 'operator' => '=', 'value' => 'cooldown'], ['join' => 'AND', 'field' => 'attempt_outcome', 'operator' => '=', 'value' => 'retry'], ['join' => 'AND', 'field' => 'attempt_destination', 'operator' => '=', 'value' => '501']]]);
		$filters = alarmmanager_report_filters(['query' => $query, 'tab' => 'events']);

		try {
			alarmmanager_report_list('events', ['device_sql' => '1 = 1'], $filters);
			alarmmanager_report_list('conditions', ['device_sql' => '1 = 1'], alarmmanager_report_filters(['query' => $query, 'tab' => 'conditions']));
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}

		foreach ($captured as [$sql, $params]) {
			[, $mirror] = explode(' UNION ALL ', $sql, 2);
			expect($mirror)->toContain("r.entity = 'decision' AND r.poller_id = e.collector_id AND r.instance_uuid = e.remote_instance_uuid")
				->toContain("JSON_UNQUOTE(JSON_EXTRACT(r.definition, '\$.reason')) = ?")
				->toContain("wa.entity = 'attempt'")
				->toContain("wd.entity = 'delivery'");
			expect($mirror)->toContain("JSON_UNQUOTE(JSON_EXTRACT(wd.definition, '\$.endpoint_id')) = ?");
			expect(count($params))->toBe(substr_count($sql, '?'));
		}

		// Both halves of each list apply the search.
		foreach ($captured as [, $params]) {
			expect(array_count_values(array_filter($params, is_string(...))))->toMatchArray(['cooldown' => 2, 'retry' => 2, '501' => 2]);
		}
	});

	it('requires configuration version to be one', function (): void {
		alarmmanager_test_load('includes/routing.php');

		foreach ([2, 0, '1', null] as $version) {
			expect(static function () use ($version): void {
				alarmmanager_configuration(['version' => $version, 'endpoints' => [], 'rules' => []]);
			})->toThrow(InvalidArgumentException::class, 'invalid_configuration');
		}
		expect(alarmmanager_configuration(['version' => 1, 'endpoints' => [], 'rules' => []]))
			->toBe(['version' => 1, 'endpoints' => [], 'rules' => [], 'event_log' => ['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]]);
	});

	it('drops retired tables at schema fourteen', function (): void {
		alarmmanager_test_load('includes/schema.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql) use (&$writes) {
			$writes[] = $sql;

			return true;
		};
		expect(alarmmanager_schema_retired())->toBeTrue();
		expect($writes)->toBe(['DROP TABLE IF EXISTS plugin_alarmmanager_api_clients, plugin_alarmmanager_audit, plugin_alarmmanager_sync_batches', 'UPDATE plugin_alarmmanager_schema SET version = 14 WHERE id = 1']);
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn () => false;
		expect(alarmmanager_schema_retired())->toBeFalse();
	});
});
