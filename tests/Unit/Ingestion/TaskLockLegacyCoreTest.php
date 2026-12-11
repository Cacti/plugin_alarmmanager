<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The task lock on a Cacti without cacti_process_registry_ensure_table():
 * 1.2.29 to 1.2.31, or 1.3.0 with its host-aware registry. Each test runs in
 * its own process, so Cacti's poller library is loaded from the fixture by the
 * bridge itself and the host-aware doubles of TaskLockTest are absent.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TaskLockLegacyCoreTest extends AlarmManagerTestCase {
	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('integrations/producer_bridge.php');
		$GLOBALS['config']['base_path']             = dirname(__DIR__, 2) . '/fixtures/registry_1231';
		$GLOBALS['alarmmanager_task_test']          = ['state' => ['engine' => 'InnoDB', 'task_key' => 3], 'inserted' => 1, 'checks' => 0, 'writes' => []];
		$GLOBALS['alarmmanager_task_lock_clock']    = static fn (int $usec): float => 1000.0;
		$GLOBALS['alarmmanager_test_query_handler'] = static function () {
			$GLOBALS['alarmmanager_task_test']['checks']++;
			$state = $GLOBALS['alarmmanager_task_test']['state'];

			return $state === false ? [] : [$state];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return true;
		};

		if (!function_exists('db_fetch_insert_id')) {
			function db_fetch_insert_id() {
				return 51;
			}
		}

		if (!function_exists('db_affected_rows')) {
			function db_affected_rows() {
				return $GLOBALS['alarmmanager_task_test']['inserted'];
			}
		}
	}

	/** Name a host-aware registry, as Cacti 1.3.0's lib/poller.php provides. */
	private static function hostAware(): void {
		require_once $GLOBALS['config']['base_path'] . '/lib/poller.php';

		if (!function_exists('alarmmanager_test_registry_hostname')) {
			function alarmmanager_test_registry_hostname() {
				return 'collector-a';
			}
		}
		$GLOBALS['alarmmanager_task_registry_hostname'] = 'alarmmanager_test_registry_hostname';
	}

	public function testKeepsTheNamedLockOnCacti1231EvenWithAConvertedTable(): void {
		// Without host names, poller maintenance can prune another host's live entry.
		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));

		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes']);
		$this->assertSame(0, $GLOBALS['alarmmanager_task_test']['checks']);
		$this->assertTrue(function_exists('unregister_process'), "The bridge loads Cacti's poller library.");
	}

	public function testRegistersThroughCoreOnCacti130OnceItsUpgradeConvertedTheTable(): void {
		self::hostAware();

		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		alarmmanager_task_unlock('task', 3);
		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));

		$this->assertSame([['alarmmanager', 'task', 3, getmypid(), 300], [51, 'alarmmanager', 'task', 3], ['alarmmanager', 'task', 3, getmypid(), 300]], array_column($GLOBALS['alarmmanager_task_test']['writes'], 1));
		$this->assertSame('register_process', $GLOBALS['alarmmanager_task_test']['writes'][0][0]);
		$this->assertSame(['task:3' => 51], $GLOBALS['alarmmanager_task_rows']);
		$this->assertSame(1, $GLOBALS['alarmmanager_task_test']['checks'], 'The table check is cached for the process.');
	}

	public function testReportsBusyWhenItsInsertLost(): void {
		self::hostAware();
		$GLOBALS['alarmmanager_task_test']['inserted'] = 0;

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([['alarmmanager', 'task', 3, getmypid(), 300], ['alarmmanager', 'task', 3]], array_column($GLOBALS['alarmmanager_task_test']['writes'], 1), 'One registration and one expiry sweep.');
	}

	/**
	 * @return array<string, array{array<string, mixed>|false}>
	 */
	public static function unconvertedTables(): array {
		return [
			'memory table'   => [['engine' => 'MEMORY', 'task_key' => 0]],
			'innodb, no key' => [['engine' => 'InnoDB', 'task_key' => 0]],
			'no table'       => [false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unconvertedTables')]
	public function testLeavesAnUnconvertedTableToTheNamedLock(array|false $state): void {
		self::hostAware();
		$GLOBALS['alarmmanager_task_test']['state'] = $state;

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300), 'Before the upgrade converted the table the named lock is kept.');
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes']);
	}

	public function testKeepsTheNamedLockWhenCactisPollerLibraryIsNotFound(): void {
		$GLOBALS['config']['base_path'] = dirname(__DIR__, 2) . '/fixtures/missing';

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame(0, $GLOBALS['alarmmanager_task_test']['checks']);
		$this->assertFalse(function_exists('unregister_process'));
	}
}
