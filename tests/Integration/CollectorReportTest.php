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
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	}
}
