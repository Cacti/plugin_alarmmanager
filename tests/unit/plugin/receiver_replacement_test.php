<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Receiver replacement', function (): void {
	it('rebinds a pending batch without advancing the cursor', function (): void {
		alarmmanager_test_load('includes/remote.php');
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
			expect(alarmmanager_sync_export())->toBe($body);
			$GLOBALS['remote_db_cnn_id'] = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
			$updated                     = alarmmanager_sync_export();
			$pending['receiver_uuid']    = str_repeat('a', 32);
			expect(json_decode($updated, true))->toBe($pending);
			expect($writes['UPDATE plugin_alarmmanager_sync_sender SET pending_hash = ?, pending_body = ? WHERE id = 1'])->toBe([hash('sha256', $updated), $updated]);
			$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => str_contains($sql, 'sync_sender') ? [['pending_body' => $updated]] : [];
			expect(alarmmanager_sync_export())->toBe($updated);
			$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => str_contains($sql, 'sync_sender') ? [['pending_body' => null, 'acked' => 11]] : [];
			expect(alarmmanager_sync_export())->toBeNull();
			unset($GLOBALS['remote_db_cnn_id']);
			expect(static function (): void {
				alarmmanager_sync_export();
			})->toThrow(Exception::class, 'sync_main_connection_unavailable');
		} finally {
			$GLOBALS['config'] = $config;
			unset($GLOBALS['remote_db_cnn_id'], $GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	});
});
