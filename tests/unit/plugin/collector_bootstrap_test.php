<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Collector bootstrap', function (): void {
	it('does not stop history sync when configuration request fails', function (): void {
		alarmmanager_test_load('includes/remote.php');
		$config = $GLOBALS['config'];

		try {
			$GLOBALS['config']['poller_id'] = 3;
			$GLOBALS['remote_db_cnn_id']    = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();

			foreach ([true, false] as $fail) {
				$node_lookup                               = 0;
				$GLOBALS['alarmmanager_test_cell_handler'] = static function (string $sql) use (&$node_lookup) {
					if (str_contains($sql, 'instance_uuid')) {
						return str_repeat(++$node_lookup === 1 ? 'a' : 'b', 32);
					}

					return 1;
				};
				$GLOBALS['alarmmanager_test_execute_handler'] = static fn (): bool => !$fail;

				expect(static function (): void {
					alarmmanager_sync_send();
				})->toThrow(RuntimeException::class, 'transaction_unavailable');
			}

			expect($GLOBALS['alarmmanager_test_log'])->toContain('collector configuration sync could not be requested');
		} finally {
			$GLOBALS['config'] = $config;
			unset($GLOBALS['remote_db_cnn_id'], $GLOBALS['alarmmanager_test_cell_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	});
});
