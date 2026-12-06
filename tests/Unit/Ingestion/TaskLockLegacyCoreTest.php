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
 * The task lock on Cacti 1.2.29 to 1.2.31, whose registry functions lack
 * cacti_process_registry_ensure_table(). Each test runs in its own process,
 * so Cacti's poller library is loaded from the fixture by the bridge itself
 * and the 1.2.32 doubles of TaskLockTest are absent.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TaskLockLegacyCoreTest extends AlarmManagerTestCase {
	private const INSERT = 'INSERT IGNORE INTO processes';

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('integrations/producer_bridge.php');
		$GLOBALS['config']['base_path']             = dirname(__DIR__, 2) . '/fixtures/registry_1231';
		$GLOBALS['alarmmanager_task_test']          = ['state' => ['engine' => 'InnoDB', 'task_key' => 3], 'inserted' => [1], 'expired' => 0, 'holder' => '', 'checks' => 0, 'writes' => [], 'unregistered' => [], 'core_registered' => []];
		$GLOBALS['alarmmanager_task_lock_clock']    = static fn (int $usec): float => 1000.0;
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			$GLOBALS['alarmmanager_task_test']['checks']++;

			return str_contains($sql, 'information_schema.TABLES') ? [$GLOBALS['alarmmanager_task_test']['state']] : [];
		};
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => str_contains($sql, 'FROM processes') ? $GLOBALS['alarmmanager_task_test']['holder'] : false;
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return true;
		};

		if (!function_exists('db_affected_rows')) {
			// Rows affected by the last write: an insert takes the next answer from 'inserted', a sweep removes 'expired'.
			function db_affected_rows() {
				[$sql] = end($GLOBALS['alarmmanager_task_test']['writes']);

				if (str_starts_with($sql, 'DELETE')) {
					return $GLOBALS['alarmmanager_task_test']['expired'];
				}
				$inserted = &$GLOBALS['alarmmanager_task_test']['inserted'];

				return count($inserted) > 1 ? array_shift($inserted) : $inserted[0];
			}
		}
	}

	/** @return array<int, array{string, array<mixed>}> */
	private function writes(string $prefix): array {
		return array_values(array_filter($GLOBALS['alarmmanager_task_test']['writes'], static fn ($write) => str_starts_with($write[0], $prefix)));
	}

	public function testUsesAConvertedTableThroughItsOwnInsert(): void {
		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$inserts = $this->writes(self::INSERT);
		$this->assertCount(2, $inserts);
		$this->assertSame(['alarmmanager', 'task', 3, getmypid(), 300], $inserts[0][1]);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['core_registered']);
		$this->assertSame(1, $GLOBALS['alarmmanager_task_test']['checks'], 'The table check is cached for the process.');

		alarmmanager_task_unlock('task', 3);
		$this->assertSame([['alarmmanager', 'task', 3, getmypid()]], $GLOBALS['alarmmanager_task_test']['unregistered']);
	}

	public function testReportsBusyWhenItsInsertLost(): void {
		$GLOBALS['alarmmanager_task_test']['inserted'] = [0];

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(1, $this->writes(self::INSERT));
	}

	/**
	 * @return array<string, array{array<string, mixed>|false}>
	 */
	public static function unconvertedTables(): array {
		return [
			'memory table'    => [['engine' => 'MEMORY', 'task_key' => 0]],
			'innodb, no key'  => [['engine' => 'InnoDB', 'task_key' => 0]],
			'no table'        => [false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unconvertedTables')]
	public function testLeavesAnUnconvertedTableToTheNamedLock(array|false $state): void {
		$GLOBALS['alarmmanager_task_test']['state'] = $state;
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => $state === false ? [] : [$state];

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes']);
	}

	public function testLeavesTheNamedLockInPlaceWithoutCactisPollerLibrary(): void {
		$GLOBALS['config']['base_path'] = dirname(__DIR__, 2) . '/fixtures/missing';

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame(0, $GLOBALS['alarmmanager_task_test']['checks']);
	}

	public function testRetiresAnExpiredLocalHolderWhoseProcessHasExited(): void {
		$process = proc_open(['true'], [], $pipes);
		$pid     = proc_get_status($process)['pid'];
		proc_close($process);
		$GLOBALS['alarmmanager_task_test']['inserted'] = [0, 1];
		$GLOBALS['alarmmanager_task_test']['expired']  = 1;
		$GLOBALS['alarmmanager_task_test']['holder']   = (string) $pid;

		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300, true));
		$sweeps = $this->writes('DELETE FROM processes');
		$this->assertCount(1, $sweeps);
		$this->assertSame(['alarmmanager', 'task', 3, $pid], $sweeps[0][1]);
	}

	public function testKeepsAnExpiredLocalHolderWhoseProcessRuns(): void {
		$GLOBALS['alarmmanager_task_test']['inserted'] = [0];
		$GLOBALS['alarmmanager_task_test']['holder']   = (string) posix_getppid();

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300, true));
		$this->assertSame([], $this->writes('DELETE FROM processes'));
	}
}
