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
describe('Key owner', function (): void {
	/** @var array<int, string> settings_user key rows by owner. */
	$rows = [];

	/** @var list<array{int, bool}> Key reads as [owner, locked]. */
	$reads = [];

	beforeEach(function () use (&$rows, &$reads): void {
		$rows                                       = [];
		$reads                                      = [];
		$GLOBALS['alarmmanager_test_cell_handler']  = static function ($sql, $params) use (&$rows, &$reads) {
			if (str_contains($sql, '@@in_transaction')) {
				return 0;
			}

			if (str_contains($sql, 'settings_user')) {
				$reads[] = [$params[0], str_contains($sql, 'FOR UPDATE')];

				return $rows[$params[0]] ?? null;
			}

			return null;
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$rows) {
			if (str_starts_with($sql, 'INSERT IGNORE INTO settings_user')) {
				$rows[$params[0]] ??= $params[2];
			} elseif (str_starts_with($sql, 'DELETE FROM settings_user')) {
				unset($rows[$params[0]]);
			} elseif (str_starts_with($sql, 'UPDATE settings_user')) {
				$rows[$params[1]] = $params[0];
			}

			return true;
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_test_cell_handler'], $GLOBALS['alarmmanager_test_execute_handler'], $GLOBALS['alarmmanager_test_query_handler']);
	});

	it('moves a pre-release key before writing the new one during rotation', function () use (&$rows): void {
		alarmmanager_test_load('includes/credentials.php');
		$legacy                                     = base64_encode(random_bytes(32));
		$rows                                       = [1 => $legacy];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => [];

		alarmmanager_rotate_key();

		expect($rows)->not->toHaveKey(1);
		expect($rows[0])->not->toBe($legacy);
		expect(strlen(base64_decode($rows[0], true)))->toBe(32);
	});

	it('stops rotation when the pre-release key cannot be moved', function () use (&$rows): void {
		alarmmanager_test_load('includes/credentials.php');
		$legacy                                       = base64_encode(random_bytes(32));
		$rows                                         = [1 => $legacy];
		$GLOBALS['alarmmanager_test_query_handler']   = static fn () => [];
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql) use (&$writes) {
			$writes[] = $sql;

			// The owner-0 insert does not land.
			return !str_starts_with($sql, 'INSERT IGNORE INTO settings_user');
		};

		expect(static function (): void {
			alarmmanager_rotate_key();
		})->toThrow(RuntimeException::class, 'Alarm Manager credential key could not be moved.');
		expect($rows)->toBe([1 => $legacy]);
		expect(array_values(array_filter($writes, static fn ($sql) => str_starts_with($sql, 'UPDATE'))))->toBe([]);
	});

	it('reads no key during rotation while SQL flow tracing is on', function () use (&$rows, &$reads): void {
		alarmmanager_test_load('includes/credentials.php');
		$rows                                = [1 => base64_encode(random_bytes(32))];
		$GLOBALS['config']['DEBUG_SQL_FLOW'] = true;

		try {
			expect(static function (): void {
				alarmmanager_rotate_key();
			})->toThrow(RuntimeException::class, 'secret_tracing_enabled');
		} finally {
			unset($GLOBALS['config']['DEBUG_SQL_FLOW']);
		}
		expect($reads)->toBe([]);
	});

	it('reads an unmigrated collectors key from its pre-release row on main poller', function () use (&$rows, &$reads): void {
		alarmmanager_test_load('includes/replication.php');
		$GLOBALS['config']['poller_id']             = 1;
		$rows                                       = [1 => base64_encode(random_bytes(32))];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use (&$reads) {
			if (str_contains($sql, 'plugin_alarmmanager_node')) {
				return [['instance_uuid' => str_repeat(str_contains($sql, 'FOR UPDATE') ? 'b' : 'a', 32)]];
			}

			// Stop at the first statement after the collector's key has been read.
			if (str_contains($sql, 'config_revision') && count($reads) >= 4) {
				throw new RuntimeException('collector_key_read');
			}

			return str_contains($sql, 'config_revision') ? [['config_revision' => 1]] : [];
		};

		expect(static function (): void {
			alarmmanager_replicate_configuration((new ReflectionClass(PDO::class))->newInstanceWithoutConstructor(), 3);
		})->toThrow(RuntimeException::class, 'collector_key_read');

		// Local key, then the collector's: each tries owner 0 and falls back to user 1, under lock.
		expect($reads)->toBe([[0, true], [1, true], [0, true], [1, true]]);
	});
});
