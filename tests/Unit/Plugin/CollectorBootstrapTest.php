<?php
// SPDX-License-Identifier: GPL-2.0-or-later

final class CollectorBootstrapTest extends AlarmManagerTestCase {
	public function testConfigurationRequestFailureDoesNotStopHistorySync(): void {
		self::alarmmanager_test_load('includes/remote.php');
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

				try {
					alarmmanager_sync_send();
					$this->fail('The transaction guard should stop the fixture after requesting configuration.');
				} catch (RuntimeException $error) {
					$this->assertSame('transaction_unavailable', $error->getMessage());
				}
			}

			$this->assertContains('collector configuration sync could not be requested', $GLOBALS['alarmmanager_test_log']);
		} finally {
			$GLOBALS['config'] = $config;
			unset($GLOBALS['remote_db_cnn_id'], $GLOBALS['alarmmanager_test_cell_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	}
}
