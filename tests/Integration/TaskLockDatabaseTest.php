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

use PHPUnit\Framework\Attributes\Group;

/**
 * The producer bridge's task lock against a real processes table: kept on its
 * named lock while Cacti's registry is not host-aware, then held in the
 * registry by a host-aware core once the table is converted.
 */
#[Group('db')]
final class TaskLockDatabaseTest extends AlarmManagerTestCase {
	public function testOneProcessHoldsATaskOnceTheRegistryIsConverted(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the task lock lane.');
		}

		if (!function_exists('pcntl_fork')) {
			$this->markTestSkipped('pcntl is required for the competing-process fixtures.');
		}

		if (!function_exists('db_fetch_insert_id')) {
			function db_fetch_insert_id() {
				// LAST_INSERT_ID() survives the ROW_COUNT() read the db_affected_rows() double makes.
				return db_fetch_cell_prepared('SELECT LAST_INSERT_ID()');
			}
		}

		if (!function_exists('db_affected_rows')) {
			function db_affected_rows() {
				return (int) db_fetch_cell_prepared('SELECT ROW_COUNT()');
			}
		}

		if (!function_exists('register_process')) {
			// Cacti develop's register_process() on a table without the hostname column.
			function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
				$inserted = db_execute_prepared('INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
					VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
					[$tasktype, $taskname, $taskid, $pid, $timeout]);

				return $inserted !== false && db_affected_rows() > 0;
			}

			function alarmmanager_test_db_registry_hostname() {
				return 'collector-a';
			}
		}

		self::alarmmanager_test_load('integrations/producer_bridge.php');
		// No lib/poller.php to load: the registry's host awareness is switched on below.
		$base_path                       = $GLOBALS['config']['base_path'] ?? null;
		$GLOBALS['config']['base_path']  = __DIR__;
		$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$database                        = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$GLOBALS['alarmmanager_test_db']->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
		$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
		unset($GLOBALS['alarmmanager_task_registry_converted']);

		try {
			$GLOBALS['alarmmanager_test_db']->exec("CREATE TABLE `processes` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`pid` int(10) unsigned NOT NULL DEFAULT 0,
				`tasktype` varchar(20) NOT NULL DEFAULT '',
				`taskname` varchar(40) NOT NULL DEFAULT '',
				`taskid` int(10) unsigned NOT NULL DEFAULT 0,
				`timeout` int(10) unsigned DEFAULT 300,
				`started` timestamp NOT NULL DEFAULT current_timestamp(),
				`last_update` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY (`pid`,`tasktype`,`taskname`,`taskid`),
				KEY `tasktype` (`tasktype`),
				KEY `id` (`id`)
				) ENGINE=MEMORY");
			$this->assertNull(alarmmanager_task_lock('stream', 2, 0, 300), 'A MEMORY registry leaves the named lock in place.');

			// The conversion the README gives for Cacti 1.2.29 to 1.2.31, in its order.
			$GLOBALS['alarmmanager_test_db']->exec('ALTER TABLE processes ENGINE=InnoDB');
			$GLOBALS['alarmmanager_test_db']->exec('DELETE older
				FROM processes AS older
				INNER JOIN processes AS newer
				ON older.tasktype = newer.tasktype
				AND older.taskname = newer.taskname
				AND older.taskid = newer.taskid
				AND older.id < newer.id');
			$GLOBALS['alarmmanager_test_db']->exec('ALTER TABLE processes ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`)');
			unset($GLOBALS['alarmmanager_task_registry_converted']);
			$this->assertNull(alarmmanager_task_lock('stream', 2, 0, 300), 'A converted table without a host-aware registry keeps the named lock.');

			$GLOBALS['alarmmanager_task_registry_hostname'] = 'alarmmanager_test_db_registry_hostname';
			$this->assertTrue(alarmmanager_task_lock('stream', 2, 0, 300), 'The converted registry admits the first holder.');
			$this->assertSame(1, $this->contender(), 'Another process is refused while the task is held.');
			$this->assertSame(1, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM processes'), 'A refused contender, forked from the holder, leaves its entry in place.');
			alarmmanager_task_unlock('stream', 2);
			$this->assertSame(0, $this->contender(), 'Another process takes the task once it is released.');
			$this->assertSame(0, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM processes'), 'Each holder removes its entry.');

			db_execute_prepared("INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started) VALUES ('alarmmanager', 'stream', 2, 1, 300, NOW())");
			$this->assertFalse(alarmmanager_task_lock('stream', 2, 0, 300), 'A live entry of another process is kept.');
			db_execute_prepared('UPDATE processes SET started = NOW() - INTERVAL 1 HOUR');
			$this->assertTrue(alarmmanager_task_lock('stream', 2, 0, 300), 'An entry past its timeout is retired.');
			$this->assertSame([getmypid()], array_map('intval', array_column(db_fetch_assoc_prepared('SELECT pid FROM processes'), 'pid')));

			db_execute_prepared('UPDATE processes SET started = NOW() - INTERVAL 1 MINUTE');
			$this->assertTrue(alarmmanager_task_renew('stream', 2), 'The holder renews its entry.');
			$this->assertSame(1, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM processes WHERE started >= NOW() - INTERVAL 5 SECOND'));

			// The entry expired and was taken by a process with the same pid on another host.
			db_execute_prepared('UPDATE processes SET id = id + 100');
			$this->assertFalse(alarmmanager_task_renew('stream', 2), 'A holder whose entry was retired learns it on renewal.');
			alarmmanager_task_unlock('stream', 2);
			$this->assertSame(1, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM processes'), "Its release leaves the successor's entry.");
		} finally {
			$GLOBALS['config']['base_path'] = $base_path;
			unset($GLOBALS['alarmmanager_task_registry_converted'], $GLOBALS['alarmmanager_task_registry_hostname']);
			$GLOBALS['alarmmanager_test_db']->exec("DROP DATABASE IF EXISTS `$database`");
		}
	}

	/** Try the task once from a second process on its own connection; 0 when it was taken and released. */
	private function contender(): int {
		$database                        = (string) db_fetch_cell_prepared('SELECT DATABASE()');
		$GLOBALS['alarmmanager_test_db'] = null;
		$pid                             = pcntl_fork();

		if ($pid < 0) {
			throw new RuntimeException('fork');
		}

		if ($pid === 0) {
			$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
			$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");
			$taken = alarmmanager_task_lock('stream', 2, 0, 300);

			if ($taken) {
				alarmmanager_task_unlock('stream', 2);
			}

			exit($taken ? 0 : 1);
		}
		pcntl_waitpid($pid, $status);
		$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");

		return pcntl_wexitstatus($status);
	}
}
