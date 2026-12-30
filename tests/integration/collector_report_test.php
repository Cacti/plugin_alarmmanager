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
			$db->exec('CREATE TABLE poller (id INT PRIMARY KEY, name VARCHAR(128), disabled VARCHAR(3) DEFAULT \'\')');
			$db->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT)');
			$db->exec("INSERT INTO poller (id, name) VALUES (1, 'Main collector'), (3, 'Remote collector'), (7, 'Mirrored collector')");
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
			$search = static fn (string $field, int|string $value): array => array_replace($filters, ['query' => json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => (string) $value]]])]);

			foreach ($totals as $transition => $count) {
				expect(alarmmanager_report_list('events', $scope, $search('transition', $transition))['rows'])->toHaveCount($count);
			}
			expect($totals['raised'])->toBe(2 + (int) ($event['transition'] === 'raised'));
			expect(alarmmanager_dashboard_transition_totals(alarmmanager_dashboard_card_data('transitions', $scope, $search('collector_id', 7)))['raised'])->toBe(2);

			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filters);
			expect((int) $dashboard['historical']['events']['events'])->toBe(3);
			expect((int) $dashboard['historical']['events']['raised'])->toBe($totals['raised']);
			expect((int) array_column($dashboard['panels']['source'], 'count', 'label')['remote_fixture'])->toBe(2);
			$collector = alarmmanager_dashboard_data($scope + ['admin' => false], $search('collector_id', 7));
			expect((int) $collector['historical']['events']['events'])->toBe(2);
			expect((int) array_column($collector['panels']['severity'], 'count', 'label')['major'])->toBe(2);
			$db->exec("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (1, 0, 0, 'no_route', UTC_TIMESTAMP(6))");
			$filtered  = $search('decision_reason', 'no_route');
			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filtered);
			$events    = alarmmanager_report_list('events', $scope, $filtered);
			expect((int) $dashboard['historical']['events']['events'])->toBe(1);
			expect($events['rows'])->toHaveCount(1);

			alarmmanager_test_load('includes/queue.php');
			$insert = $db->prepare("INSERT INTO plugin_alarmmanager_remote_history
				(poller_id, instance_uuid, entity, entity_id, revision, definition, device_id, source, sequence, received_at)
				VALUES (7, ?, 'event', ?, 1, ?, 42, ?, ?, UTC_TIMESTAMP(6) - INTERVAL ? DAY)");
			$mirror_condition = static function (int $id, string $source, string $key, string $transition, int $sequence, int $age, string $instance = 'source-1', string $mode = 'centralized', string $node = 'a') use ($insert): void {
				$payload    = json_encode(['alarm_key' => $key, 'transition' => $transition, 'severity' => 'major', 'summary' => "$source $key"], JSON_THROW_ON_ERROR);
				$definition = json_encode(['payload' => $payload, 'source_instance' => $instance, 'mode' => $mode], JSON_THROW_ON_ERROR);
				$insert->execute([str_repeat($node, 32), $id, $definition, $source, $sequence, $age]);
			};
			$mirror_condition(11, 'device', 'shared', 'raised', 1, 10);
			$mirror_condition(12, 'device', 'shared', 'occurrence', 2, 1);
			$mirror_condition(13, 'service', 'shared', 'recovered', 2, 8);
			$mirror_condition(14, 'service', 'shared', 'raised', 1, 2);
			$mirror_condition(15, 'device', 'standalone', 'occurrence', 1, 1);
			$mirror_condition(16, 'device', 'shared', 'raised', 1, 3, 'source-2');
			$mirror_condition(17, 'device', 'shared', 'raised', 1, 3, 'source-1', 'observe');
			$mirror_condition(18, 'device', 'shared', 'raised', 1, 3, 'source-1', 'centralized', 'b');
			$outcome = $db->prepare('INSERT INTO plugin_alarmmanager_remote_history
				(poller_id, instance_uuid, entity, entity_id, revision, definition, received_at)
				VALUES (7, ?, ?, ?, 1, ?, UTC_TIMESTAMP(6) - INTERVAL 10 DAY)');

			foreach ([11, 13, 14, 16, 17, 18] as $entity) {
				$outcome->execute([str_repeat($entity === 18 ? 'b' : 'a', 32), 'processing', $entity, json_encode(['event_row_id' => $entity, 'status' => 'completed'])]);
			}
			$current                      = array_replace($search('collector_id', 7), ['range' => 3600]);
			$acknowledged                 = json_decode($current['query'], true);
			$acknowledged['conditions'][] = ['join' => 'AND', 'field' => 'acknowledged', 'operator' => '=', 'value' => '1'];
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(4);
			expect(alarmmanager_report_list('conditions', $scope, array_replace($current, ['query' => json_encode($acknowledged)]))['rows'])->toHaveCount(0);
			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $current);
			expect($dashboard['current']['conditions']['active'])->toBe(4);
			alarmmanager_purge_remote_history('UTC_TIMESTAMP(6) - INTERVAL 5 DAY', 100);
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(4, 'Retain ongoing alarms and recoveries whose earlier raises are still in history.');
			$mirror_condition(19, 'device', 'shared', 'recovered', 3, 10);
			$mirror_condition(20, 'device', 'orphan', 'updated', 1, 10);
			$mirror_condition(21, 'device', 'pending', 'raised', 1, 1);
			$outcome->execute([str_repeat('a', 32), 'processing', 19, json_encode(['event_row_id' => 19, 'status' => 'completed', 'last_error' => 'ignored_episode'])]);
			$outcome->execute([str_repeat('a', 32), 'processing', 20, json_encode(['event_row_id' => 20, 'status' => 'completed'])]);
			$outcome->execute([str_repeat('a', 32), 'decision', 2, json_encode(['event_row_id' => 20, 'reason' => 'ignored_episode'])]);
			$outcome->execute([str_repeat('a', 32), 'processing', 1, json_encode(['event_row_id' => 21, 'status' => 'pending'])]);
			// The collector still holds its old pending delivery, so the Alarm Queue keeps counting it.
			$outcome->execute([str_repeat('a', 32), 'delivery', 30, json_encode(['event_row_id' => 11, 'status' => 'pending'])]);
			$outcome->execute([str_repeat('a', 32), 'delivery', 31, json_encode(['event_row_id' => 11, 'status' => 'sent'])]);
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(4);
			$pending = array_replace($search('delivery_status', 'pending'), ['range' => 3600]);
			// Only event 11 of the four still waits on a mirrored delivery.
			expect(alarmmanager_report_list('conditions', $scope, $pending)['rows'])->toHaveCount(1);
			expect(alarmmanager_dashboard_data($scope + ['admin' => false], $pending)['current']['conditions']['active'])->toBe(1);
			alarmmanager_purge_remote_history('UTC_TIMESTAMP(6) - INTERVAL 5 DAY', 100);
			expect($db->query("SELECT entity_id FROM plugin_alarmmanager_remote_history WHERE entity = 'delivery'")->fetchAll(PDO::FETCH_COLUMN))->toEqual([30]);
			expect(alarmmanager_queue_collector_waiting())->toBe([['name' => 'Mirrored collector', 'waiting' => 1]]);
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(4, 'Rejected recoveries do not supersede retained raises.');
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (7, '" . str_repeat('a', 32) . "', '')");
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(3);
			$mirror_condition(22, 'device', 'legacy-open', 'raised', 1, 10);
			$mirror_condition(23, 'device', 'recent-without-processing', 'raised', 1, 1);
			$mirror_condition(24, 'device', 'old-pending', 'raised', 1, 10);
			$mirror_condition(25, 'device', 'old-rejected', 'raised', 1, 10);
			$mirror_condition(26, 'device', 'legacy-open', 'recovered', 2, 9);
			$mirror_condition(27, 'device', 'old-leased', 'raised', 1, 10);
			$mirror_condition(28, 'device', 'old-failed', 'raised', 1, 10);
			$outcome->execute([str_repeat('a', 32), 'decision', 25, json_encode(['event_row_id' => 25, 'reason' => 'ignored_episode'])]);

			foreach ([24 => 'pending', 27 => 'leased', 28 => 'failed'] as $id => $status) {
				$outcome->execute([str_repeat('a', 32), 'processing', $id, json_encode(['event_row_id' => $id, 'status' => $status])]);
			}
			$db->exec("INSERT INTO settings VALUES ('alarmmanager_retention_unit', 'days'), ('alarmmanager_retention_value', '5')");
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(3, 'Retention never substitutes for processing evidence.');
			alarmmanager_history_purge();
			$kept = $db->query("SELECT entity_id FROM plugin_alarmmanager_remote_history WHERE entity = 'event' AND entity_id BETWEEN 22 AND 28 ORDER BY entity_id")->fetchAll(PDO::FETCH_COLUMN);
			expect(array_map(intval(...), $kept))->toBe([22, 23, 24, 26, 27, 28]);

			// A new processing batch (or historical reseed) can complete a retained raise.
			$outcome->execute([str_repeat('a', 32), 'processing', 22, json_encode(['event_row_id' => 22, 'status' => 'completed'])]);
			expect(array_column(alarmmanager_report_list('conditions', $scope, $current)['rows'], 'summary'))->toContain('device legacy-open');
			expect(alarmmanager_dashboard_data($scope + ['admin' => false], $current)['current']['conditions']['active'])->toBe(4);
			alarmmanager_history_purge();
			// An unconfirmed recovery must not supersede its raise.
			expect(array_column(alarmmanager_report_list('conditions', $scope, $current)['rows'], 'summary'))->toContain('device legacy-open');

			$outcome->execute([str_repeat('a', 32), 'processing', 26, json_encode(['event_row_id' => 26, 'status' => 'completed'])]);
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toHaveCount(3, 'The retained recovery closes the condition when it completes.');
			$db->exec("UPDATE poller SET disabled = 'on' WHERE id = 7");
			expect(alarmmanager_report_list('conditions', $scope, $current)['rows'])->toBe([]);
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	});
})->group('db');
