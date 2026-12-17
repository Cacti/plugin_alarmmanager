<?php
// SPDX-License-Identifier: GPL-2.0-or-later

final class ReceiverReplacementTest extends AlarmManagerTestCase {
	public function testRebindsPendingBatchWithoutAdvancingCursor(): void {
		self::alarmmanager_test_load('includes/remote.php');
		$config                                       = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']               = 2;
		$GLOBALS['alarmmanager_test_status']          = 1;
		$pending                                      = ['receiver_uuid' => str_repeat('b', 32), 'records' => [['id' => 7]], 'through' => 11];
		$body                                         = json_encode($pending, JSON_THROW_ON_ERROR);
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_query_handler']   = static fn (string $sql): array => str_contains($sql, 'sync_sender') ? [['pending_body' => $body]] : [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params) use (&$writes): bool {
			$writes[$sql] = $params;

			return true;
		};

		try {
			$this->assertSame($body, alarmmanager_sync_export());
			$GLOBALS['remote_db_cnn_id'] = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
			$updated                     = alarmmanager_sync_export();
			$pending['receiver_uuid']    = str_repeat('a', 32);
			$this->assertSame($pending, json_decode($updated, true));
			$this->assertSame([hash('sha256', $updated), $updated], $writes['UPDATE plugin_alarmmanager_sync_sender SET pending_hash = ?, pending_body = ? WHERE id = 1']);
			$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => str_contains($sql, 'sync_sender') ? [['pending_body' => $updated]] : [];
			$this->assertSame($updated, alarmmanager_sync_export());
			$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => str_contains($sql, 'sync_sender') ? [['pending_body' => null, 'acked' => 11]] : [];
			$this->assertNull(alarmmanager_sync_export());
			unset($GLOBALS['remote_db_cnn_id']);
			$this->expectExceptionMessage('sync_main_connection_unavailable');
			alarmmanager_sync_export();
		} finally {
			$GLOBALS['config'] = $config;
			unset($GLOBALS['remote_db_cnn_id'], $GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	}
}
