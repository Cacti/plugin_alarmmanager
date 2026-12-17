<?php
// SPDX-License-Identifier: GPL-2.0-or-later

use PHPUnit\Framework\Attributes\Group;

#[Group('db')]
final class CollectorReportTest extends AlarmManagerTestCase {
	public function testReportsShowOriginatingCollectorAndKeepDeletedPollerHistory(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Disposable database creation must be enabled.');
		}
		self::alarmmanager_test_load('includes/schema.php');
		self::alarmmanager_test_load('includes/ingestion.php');
		self::alarmmanager_test_load('includes/reports.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			$this->assertTrue(alarmmanager_schema_install());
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
				$this->assertSame(3, (int) $row['collector_id']);
				$this->assertSame('Remote collector', $row['collector_name'], 'Use the event origin, not the processing poller.');
				$this->assertSame([], alarmmanager_report_list($kind, ['device_sql' => 'e.device_id = 43'], $filters)['rows']);
			}

			foreach (['conditions', 'deliveries', 'attempts', 'decisions'] as $kind) {
				$this->assertSame([], alarmmanager_report_list($kind, $scope, $filters)['rows']);
			}
			$db->exec("UPDATE poller SET name = '' WHERE id = 3");
			$this->assertSame('Poller #3', alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name']);
			$db->exec("UPDATE poller SET name = 'Renamed collector' WHERE id = 3");
			$this->assertSame('Renamed collector', alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name']);
			$db->exec('DELETE FROM poller WHERE id = 3');
			$this->assertSame('Poller #3', alarmmanager_report_list('events', $scope, $filters)['rows'][0]['collector_name'], 'Deleted pollers must not hide alarm history.');

			// The dashboard's transition tiles count exactly the events their Events report link lists, mirrored history included.
			self::alarmmanager_test_load('includes/dashboard_cards.php');
			$mirror = ['payload' => json_encode(['transition' => 'raised', 'severity' => 'major', 'device' => ['id' => 42]], JSON_THROW_ON_ERROR)];
			$insert = $db->prepare('INSERT INTO plugin_alarmmanager_remote_history (poller_id, instance_uuid, entity, entity_id, revision, definition, device_id, source, sequence, received_at) VALUES (?, ?, ?, ?, 1, ?, ?, ?, 1, UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE)');

			foreach ([[5, 42], [6, 42], [7, 43]] as [$id, $device]) {
				$insert->execute([7, str_repeat('c', 32), 'event', $id, json_encode($mirror, JSON_THROW_ON_ERROR), $device, 'remote_fixture']);
			}
			$totals = alarmmanager_dashboard_transition_totals(alarmmanager_dashboard_card_data('transitions', $scope, $filters));

			foreach ($totals as $transition => $count) {
				$this->assertCount($count, alarmmanager_report_list('events', $scope, array_replace($filters, ['transition' => $transition]))['rows'], $transition);
			}
			$this->assertSame(2 + (int) ($event['transition'] === 'raised'), $totals['raised'], 'Mirrored events of the viewer\'s devices are counted.');
			$this->assertSame(2, alarmmanager_dashboard_transition_totals(alarmmanager_dashboard_card_data('transitions', $scope, array_replace($filters, ['collector_id' => 7])))['raised'], 'A remote collector filter counts only its mirrored events.');

			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filters);
			$this->assertSame(3, (int) $dashboard['historical']['events']['events']);
			$this->assertSame($totals['raised'], (int) $dashboard['historical']['events']['raised']);
			$this->assertSame(2, (int) array_column($dashboard['panels']['source'], 'count', 'label')['remote_fixture']);
			$collector = alarmmanager_dashboard_data($scope + ['admin' => false], array_replace($filters, ['collector_id' => 7]));
			$this->assertSame(2, (int) $collector['historical']['events']['events']);
			$this->assertSame(2, (int) array_column($collector['panels']['severity'], 'count', 'label')['major']);
			$db->exec("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (1, 0, 0, 'no_route', UTC_TIMESTAMP(6))");
			$filtered  = array_replace($filters, ['reason' => 'no_route']);
			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $filtered);
			$events    = alarmmanager_report_list('events', $scope, $filtered);
			$this->assertSame(1, (int) $dashboard['historical']['events']['events']);
			$this->assertCount(1, $events['rows']);

			self::alarmmanager_test_load('includes/queue.php');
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
			$current = alarmmanager_report_filters(['collector_id' => 7, 'range' => 3600]);
			$this->assertCount(4, alarmmanager_report_list('conditions', $scope, $current)['rows']);
			$this->assertCount(0, alarmmanager_report_list('conditions', $scope, array_replace($current, ['acknowledged' => '1']))['rows']);
			$dashboard = alarmmanager_dashboard_data($scope + ['admin' => false], $current);
			$this->assertSame(4, $dashboard['current']['conditions']['active']);
			alarmmanager_purge_remote_history('UTC_TIMESTAMP(6) - INTERVAL 5 DAY', 100);
			$this->assertCount(4, alarmmanager_report_list('conditions', $scope, $current)['rows'], 'Retain ongoing alarms and recoveries whose earlier raises are still in history.');
			$mirror_condition(19, 'device', 'shared', 'recovered', 3, 10);
			$mirror_condition(20, 'device', 'orphan', 'updated', 1, 10);
			$mirror_condition(21, 'device', 'pending', 'raised', 1, 1);
			$outcome->execute([str_repeat('a', 32), 'processing', 19, json_encode(['event_row_id' => 19, 'status' => 'completed', 'last_error' => 'ignored_episode'])]);
			$outcome->execute([str_repeat('a', 32), 'processing', 20, json_encode(['event_row_id' => 20, 'status' => 'completed'])]);
			$outcome->execute([str_repeat('a', 32), 'decision', 2, json_encode(['event_row_id' => 20, 'reason' => 'ignored_episode'])]);
			$outcome->execute([str_repeat('a', 32), 'processing', 1, json_encode(['event_row_id' => 21, 'status' => 'pending'])]);
			$this->assertCount(4, alarmmanager_report_list('conditions', $scope, $current)['rows']);
			alarmmanager_purge_remote_history('UTC_TIMESTAMP(6) - INTERVAL 5 DAY', 100);
			$this->assertCount(4, alarmmanager_report_list('conditions', $scope, $current)['rows'], 'Rejected recoveries do not supersede retained raises.');
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (7, '" . str_repeat('a', 32) . "', '')");
			$this->assertCount(3, alarmmanager_report_list('conditions', $scope, $current)['rows']);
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
			$this->assertCount(3, alarmmanager_report_list('conditions', $scope, $current)['rows'], 'Retention never substitutes for processing evidence.');
			alarmmanager_history_purge();
			$kept = $db->query("SELECT entity_id FROM plugin_alarmmanager_remote_history WHERE entity = 'event' AND entity_id BETWEEN 22 AND 28 ORDER BY entity_id")->fetchAll(PDO::FETCH_COLUMN);
			$this->assertSame([22, 23, 24, 26, 27, 28], array_map(intval(...), $kept));

			// A new processing batch (or historical reseed) can complete a retained raise.
			$outcome->execute([str_repeat('a', 32), 'processing', 22, json_encode(['event_row_id' => 22, 'status' => 'completed'])]);
			$this->assertContains('device legacy-open', array_column(alarmmanager_report_list('conditions', $scope, $current)['rows'], 'summary'));
			$this->assertSame(4, alarmmanager_dashboard_data($scope + ['admin' => false], $current)['current']['conditions']['active']);
			alarmmanager_history_purge();
			$this->assertContains('device legacy-open', array_column(alarmmanager_report_list('conditions', $scope, $current)['rows'], 'summary'), 'An unconfirmed recovery must not supersede its raise.');

			$outcome->execute([str_repeat('a', 32), 'processing', 26, json_encode(['event_row_id' => 26, 'status' => 'completed'])]);
			$this->assertCount(3, alarmmanager_report_list('conditions', $scope, $current)['rows'], 'The retained recovery closes the condition when it completes.');
			$db->exec("UPDATE poller SET disabled = 'on' WHERE id = 7");
			$this->assertSame([], alarmmanager_report_list('conditions', $scope, $current)['rows']);
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	}
}
