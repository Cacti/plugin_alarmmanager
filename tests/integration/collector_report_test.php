<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('CollectorReport', function (): void {
	it('shows originating collector and keeps deleted poller history', function (): void {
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
			$db->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT)');
			$db->exec("INSERT INTO poller VALUES (1, 'Main collector'), (3, 'Remote collector')");
			$event                 = json_decode(file_get_contents(dirname(__DIR__, 2) . '/examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
			$event['collector_id'] = 3;
			$event['device']['id'] = 42;
			$event                 = alarmmanager_validate_event($event);
			alarmmanager_transaction(static fn () => alarmmanager_persist_event($event, 'centralized', 1));
			$filters = alarmmanager_report_filters(['until' => time() + 1]);
			$scope   = ['device_sql' => 'e.device_id = 42'];

			foreach (['events', 'processing'] as $kind) {
				$row = alarmmanager_report_list($kind, $scope, $filters)['rows'][0];
				expect((int) $row['collector_id'])->toBe(3);
				expect($row['collector_name'])->toBe('Remote collector');
				expect(alarmmanager_report_list($kind, ['device_sql' => 'e.device_id = 43'], $filters)['rows'])->toBe([]);
			}

			foreach (['conditions', 'deliveries', 'attempts', 'decisions'] as $kind) {
				expect(alarmmanager_report_list($kind, $scope, $filters)['rows'])->toBe([]);
			}
			$db->exec("UPDATE poller SET name = '' WHERE id = 3");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name'])->toBe('Poller #3');
			$db->exec("UPDATE poller SET name = 'Renamed collector' WHERE id = 3");
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name'])->toBe('Renamed collector');
			$db->exec('DELETE FROM poller WHERE id = 3');
			expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name'])->toBe('Poller #3');

			// The dashboard's transition tiles count exactly the events their Events report link lists, mirrored history included.
			alarmmanager_test_load('includes/dashboard_cards.php');
			$mirror = ['payload' => json_encode(['transition' => 'raised', 'severity' => 'major', 'device' => ['id' => 42]], JSON_THROW_ON_ERROR)];
			$insert = $db->prepare('INSERT INTO plugin_alarmmanager_remote_history (poller_id, instance_uuid, entity, entity_id, revision, definition, device_id, source, sequence, received_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?, 1, UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE)');

			foreach ([[5, 42], [6, 42], [7, 43]] as [$id, $device]) {
				$insert->execute([7, str_repeat('c', 32), 'event', $id, json_encode($mirror, JSON_THROW_ON_ERROR), $device, 'remote_fixture']);
			}
			$totals = alarmmanager_dashboard_transition_totals(alarmmanager_dashboard_card_data('transitions', $scope, $filters));

			foreach ($totals as $transition => $count) {
				expect(alarmmanager_report_list('events', $scope, array_replace($filters, ['transition' => $transition]))['rows'])->toHaveCount($count);
			}
			expect($totals['raised'])->toBe(2 + (int) ($event['transition'] === 'raised'));
			expect(alarmmanager_dashboard_transition_totals(alarmmanager_dashboard_card_data('transitions', $scope, array_replace($filters, ['collector_id' => 7])))['raised'])->toBe(2);

			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filters);
			expect((int) $dashboard['historical']['events']['events'])->toBe(3);
			expect((int) $dashboard['historical']['events']['raised'])->toBe($totals['raised']);
			expect((int) array_column($dashboard['panels']['source'], 'count', 'label')['remote_fixture'])->toBe(2);
			$collector = alarmmanager_dashboard_data($scope + ['admin' => false], array_replace($filters, ['collector_id' => 7]));
			expect((int) $collector['historical']['events']['events'])->toBe(2);
			expect((int) array_column($collector['panels']['severity'], 'count', 'label')['major'])->toBe(2);
			$db->exec("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (1, 0, 0, 'no_route', UTC_TIMESTAMP(6))");
			$filtered  = array_replace($filters, ['reason' => 'no_route']);
			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filtered);
			$events    = alarmmanager_report_list('events', $scope, $filtered);
			expect((int) $dashboard['historical']['events']['events'])->toBe(1);
			expect($events['rows'])->toHaveCount(1);
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	});
})->group('db');
