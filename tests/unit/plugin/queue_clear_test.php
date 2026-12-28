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

describe('Queue clear', function (): void {
	it('carries a clear on main to the collector with its configuration', function (): void {
		alarmmanager_test_load('includes/replication.php');
		$before                                       = $GLOBALS['config'];
		$key                                          = base64_encode(random_bytes(32));
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn (string $sql) => match (true) {
			str_contains($sql, '@@in_transaction') => 0,
			str_contains($sql, 'settings_user')    => $key,
			default                                => null
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params) use (&$writes): bool {
			$writes[] = [$sql, $params];

			return true;
		};
		// Main and the collector differ in node identity; the clear happened before this sync.
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => match (true) {
			str_contains($sql, 'plugin_alarmmanager_node')      => [['instance_uuid' => str_repeat(str_contains($sql, 'FOR UPDATE') ? 'b' : 'a', 32)]],
			str_contains($sql, 'config_revision')               => [['config_revision' => 1]],
			str_contains($sql, 'alarmmanager_queue_cleared_at') => [['value' => '2026-12-28 00:49:41.059028']],
			default                                             => []
		};

		try {
			$GLOBALS['config']['poller_id'] = 1;
			alarmmanager_replicate_configuration((new ReflectionClass(PDO::class))->newInstanceWithoutConstructor(), 3);
		} finally {
			$GLOBALS['config'] = $before;
			alarmmanager_test_reset_state();
		}
		$clear = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], "last_error = 'queue_cleared'")));
		expect($clear)->toHaveCount(1);
		expect($clear[0][1])->toBe([3, '2026-12-28 00:49:41.059028']);
	});
});
