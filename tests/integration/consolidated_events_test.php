<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('ConsolidatedEvents', function (): void {
	it('keeps event summaries details and filters scoped', function (): void {
		requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Disposable database creation must be enabled.');
		}
		alarmmanager_test_load('includes/schema.php');
		alarmmanager_test_load('includes/ingestion.php');
		alarmmanager_test_load('includes/reports.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			expect(alarmmanager_schema_install())->toBeTrue();
			$db->exec('CREATE TABLE poller (id INT PRIMARY KEY, name VARCHAR(128))');
			// Both inserts must precede the same exclusive cutoff, even across a second boundary.
			$until = time();
			$db->exec('SET timestamp = ' . ($until - 1));
			$event                 = alarmmanager_validate_event(json_decode(file_get_contents(dirname(__DIR__, 2) . '/examples/event.json'), true));
			$event['device']['id'] = 42;
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($event, 'centralized', 1));
			$id      = (int) $db->query('SELECT id FROM plugin_alarmmanager_events')->fetchColumn();
			$filters = alarmmanager_report_filters(['until' => $until]);
			$scope   = ['device_sql' => 'e.device_id = 42'];
			$search  = static fn (string $field, string $value): array => array_replace($filters, ['query' => json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => $value]]])]);
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Pending processing');

			foreach ([1 => 'completed', 2 => 'failed'] as $endpoint => $status) {
				alarmmanager_db_write('INSERT INTO plugin_alarmmanager_deliveries (event_row_id, endpoint_id, stream_key, sequence, priority, status, available_at, created_at, updated_at, idempotency_key) VALUES (?, ?, ?, 1, 1, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?)', [$id, $endpoint, str_repeat('a', 64), $status, hash('sha256', (string) $endpoint)]);
			}
			$rows = alarmmanager_report_list('events', $scope, $filters)['rows'];
			expect($rows)->toHaveCount(1);
			expect($rows[0]['integration_status'])->toBe('1 Delivered · 1 Failed');
			expect(alarmmanager_report_list('events', $scope, $search('delivery_status', 'failed'))['rows'])->toHaveCount(1);
			expect(alarmmanager_report_list('events', $scope, $search('delivery_status', 'pending'))['rows'])->toBe([]);
			expect(alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 43'], $filters)['rows'])->toBe([]);
			$delivery = (int) $db->query('SELECT id FROM plugin_alarmmanager_deliveries WHERE endpoint_id = 1')->fetchColumn();
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_attempts (delivery_id, attempt_number, lease_token, outcome, code, started_at) VALUES (?, 1, ?, 'success', 'http_200', UTC_TIMESTAMP(6))", [$delivery, str_repeat('b', 32)]);
			$selected = array_replace($filters, ['event_id' => $id]);
			$detail   = alarmmanager_event_detail($scope, $selected);
			expect($detail['_workflow']['deliveries'])->toHaveCount(2);
			expect($detail['_workflow']['attempts'])->toHaveCount(1);
			expect($detail['_workflow']['deliveries'][0]['integration'])->toContain('Deleted endpoint #');
			expect(alarmmanager_event_detail(['device_sql' => 'e.device_id = 43'], $selected))->toBeNull();
			expect(alarmmanager_report_list('events', $scope, $search('attempt_outcome', 'success'))['rows'])->toHaveCount(1);

			// A pending delivery to the same destination, even with an attempt elsewhere, is not endpoint performance.
			$pending              = $event;
			$pending['event_id']  = 'pending-destination';
			$pending['alarm_key'] = 'pending-destination';
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($pending, 'centralized', 1));
			$pending_id = (int) $db->query("SELECT id FROM plugin_alarmmanager_events WHERE event_id = 'pending-destination'")->fetchColumn();

			foreach ([1, 2] as $endpoint) {
				alarmmanager_db_write("INSERT INTO plugin_alarmmanager_deliveries (event_row_id, endpoint_id, stream_key, sequence, priority, status, available_at, created_at, updated_at, idempotency_key) VALUES (?, ?, ?, 2, 1, 'pending', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?)", [$pending_id, $endpoint, str_repeat('a', 64), hash('sha256', 'pending-' . $endpoint)]);
			}
			alarmmanager_test_load('includes/dashboard_cards.php');
			$link = alarmmanager_dashboard_row_link('endpoints', ['label' => 'Destination', 'endpoint_id' => 1], $filters);
			parse_str(parse_url($link['href'], PHP_URL_QUERY), $linked);
			$linked_filters = alarmmanager_report_filters($linked);
			expect(alarmmanager_report_list('events', $scope, $search('destination', '1'))['rows'])->toHaveCount(2);
			expect(array_column(alarmmanager_report_list('events', $scope, $linked_filters)['rows'], 'id'))->toBe([(string) $id]);
			$other_delivery = (int) $db->query('SELECT id FROM plugin_alarmmanager_deliveries WHERE event_row_id = ' . $pending_id . ' AND endpoint_id = 2')->fetchColumn();
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_attempts (delivery_id, attempt_number, lease_token, outcome, started_at) VALUES (?, 1, ?, 'success', UTC_TIMESTAMP(6))", [$other_delivery, str_repeat('c', 32)]);
			expect(array_column(alarmmanager_report_list('events', $scope, $linked_filters)['rows'], 'id'))->toBe([(string) $id]);
			expect(alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 43'], $linked_filters)['rows'])->toBe([]);
			$db->exec('DELETE FROM plugin_alarmmanager_jobs WHERE event_row_id = ' . $pending_id);
			$db->exec('DELETE FROM plugin_alarmmanager_events WHERE id = ' . $pending_id);
			$db->exec('DELETE FROM plugin_alarmmanager_deliveries');
			$db->exec("UPDATE plugin_alarmmanager_jobs SET status = 'failed', last_error = 'fixture_failure'");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Processing failed');
			expect(alarmmanager_report_list('events', $scope, $search('processing_status', 'failed'))['rows'])->toHaveCount(1);
			$db->exec("UPDATE plugin_alarmmanager_jobs SET status = 'completed'");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('No matching integration');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (?, 0, 0, 'no_route', UTC_TIMESTAMP(6))", [$id]);
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('No matching integration');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (?, 1, 1, 'maintenance', UTC_TIMESTAMP(6))", [$id]);
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['integration_status'])->toBe('Suppressed');
		} finally {
			$db->exec('SET timestamp = 0');
			$db->exec("DROP DATABASE `$name`");
		}
	});
})->group('db');
