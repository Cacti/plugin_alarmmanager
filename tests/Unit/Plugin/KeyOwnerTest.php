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

/**
 * The credential key belongs to settings_user owner 0, where resetting a Cacti
 * user's profile cannot delete it; installs from before 1.0 keep it as user 1's.
 */
final class KeyOwnerTest extends AlarmManagerTestCase {
	/** @var array<int, string> settings_user key rows by owner. */
	private static array $rows = [];

	/** @var list<array{int, bool}> Key reads as [owner, locked]. */
	private static array $reads = [];

	protected function setUp(): void {
		parent::setUp();
		self::$rows                                 = [];
		self::$reads                                = [];
		$GLOBALS['alarmmanager_test_cell_handler']  = static function ($sql, $params) {
			if (str_contains($sql, '@@in_transaction')) {
				return 0;
			}

			if (str_contains($sql, 'settings_user')) {
				self::$reads[] = [$params[0], str_contains($sql, 'FOR UPDATE')];

				return self::$rows[$params[0]] ?? null;
			}

			return null;
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			if (str_starts_with($sql, 'INSERT IGNORE INTO settings_user')) {
				self::$rows[$params[0]] ??= $params[2];
			} elseif (str_starts_with($sql, 'DELETE FROM settings_user')) {
				unset(self::$rows[$params[0]]);
			} elseif (str_starts_with($sql, 'UPDATE settings_user')) {
				self::$rows[$params[1]] = $params[0];
			}

			return true;
		};
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_test_cell_handler'], $GLOBALS['alarmmanager_test_execute_handler'], $GLOBALS['alarmmanager_test_query_handler']);
		parent::tearDown();
	}

	public function testRotationMovesAPreReleaseKeyBeforeWritingTheNewOne(): void {
		self::alarmmanager_test_load('includes/credentials.php');
		$legacy                                     = base64_encode(random_bytes(32));
		self::$rows                                 = [1 => $legacy];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => [];

		alarmmanager_rotate_key();

		$this->assertArrayNotHasKey(1, self::$rows);
		$this->assertNotSame($legacy, self::$rows[0], 'The rotated key replaced the moved one.');
		$this->assertSame(32, strlen(base64_decode(self::$rows[0], true)));
	}

	public function testRotationStopsWhenThePreReleaseKeyCannotBeMoved(): void {
		self::alarmmanager_test_load('includes/credentials.php');
		$legacy                                       = base64_encode(random_bytes(32));
		self::$rows                                   = [1 => $legacy];
		$GLOBALS['alarmmanager_test_query_handler']   = static fn () => [];
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql) use (&$writes) {
			$writes[] = $sql;

			// The owner-0 insert does not land.
			return !str_starts_with($sql, 'INSERT IGNORE INTO settings_user');
		};

		try {
			alarmmanager_rotate_key();
			$this->fail('Rotation went ahead without a place to store its key.');
		} catch (RuntimeException $error) {
			$this->assertSame('Alarm Manager credential key could not be moved.', $error->getMessage());
		}
		$this->assertSame([1 => $legacy], self::$rows);
		$this->assertSame([], array_values(array_filter($writes, static fn ($sql) => str_starts_with($sql, 'UPDATE'))), 'No credential or key was rewritten.');
	}

	public function testRotationReadsNoKeyWhileSqlFlowTracingIsOn(): void {
		self::alarmmanager_test_load('includes/credentials.php');
		self::$rows                          = [1 => base64_encode(random_bytes(32))];
		$GLOBALS['config']['DEBUG_SQL_FLOW'] = true;

		try {
			alarmmanager_rotate_key();
			$this->fail('Rotation ran with SQL flow tracing on.');
		} catch (RuntimeException $error) {
			$this->assertSame('secret_tracing_enabled', $error->getMessage());
		} finally {
			unset($GLOBALS['config']['DEBUG_SQL_FLOW']);
		}
		$this->assertSame([], self::$reads, 'Tracing would have logged the key.');
	}

	public function testMainPollerReadsAnUnmigratedCollectorsKeyFromItsPreReleaseRow(): void {
		self::alarmmanager_test_load('includes/replication.php');
		$GLOBALS['config']['poller_id']             = 1;
		self::$rows                                 = [1 => base64_encode(random_bytes(32))];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			if (str_contains($sql, 'plugin_alarmmanager_node')) {
				return [['instance_uuid' => str_repeat(str_contains($sql, 'FOR UPDATE') ? 'b' : 'a', 32)]];
			}

			// Stop at the first statement after the collector's key has been read.
			if (str_contains($sql, 'config_revision') && count(self::$reads) >= 4) {
				throw new RuntimeException('collector_key_read');
			}

			return str_contains($sql, 'config_revision') ? [['config_revision' => 1]] : [];
		};

		try {
			alarmmanager_replicate_configuration((new ReflectionClass(PDO::class))->newInstanceWithoutConstructor(), 3);
			$this->fail('Replication did not reach the collector key.');
		} catch (RuntimeException $error) {
			$this->assertSame('collector_key_read', $error->getMessage());
		}

		// Local key, then the collector's: each tries owner 0 and falls back to user 1, under lock.
		$this->assertSame([[0, true], [1, true], [0, true], [1, true]], self::$reads);
	}
}
