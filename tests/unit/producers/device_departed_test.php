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

describe('Device departed check', function (): void {
	it('closes a collector outage only once main shows the moved device up', function (): void {
		alarmmanager_test_load('includes/device.php');
		$before = $GLOBALS['config'];
		// Collectors talk to main over a PDO connection; the stubs never use it.
		$main   = new class () extends PDO {
			public function __construct() {
			}
		};
		$grant = static fn (int $id, string $last = 'raised'): array => ['device_id' => $id, 'deployment_uuid' => str_repeat('a', 32), 'poller_id' => 2, 'epoch' => 1, 'owner' => 'core', 'channels' => '["email","script"]', 'last_sequence' => 1, 'last_episode' => str_repeat('e', 64), 'last_transition' => $last, 'seed_event' => null];
		// 50 is up on main, 51 still down there, 52 was closed meanwhile, 53 cannot be stored.
		$on_main                                      = [50 => true, 51 => false, 52 => true, 53 => true];
		$writes                                       = [];
		$payload                                      = '';
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn (string $sql): int => str_contains($sql, '@@in_transaction') ? 0 : 1;
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params) use (&$writes, &$payload): bool {
			$writes[] = trim(strtok($sql, '('));

			if (str_contains($sql, 'INSERT INTO plugin_alarmmanager_events')) {
				$payload = $params[13];
			}

			return true;
		};
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use ($grant, $on_main, &$payload): array {
			return match (true) {
				str_contains($sql, 'SELECT g.device_id')                       => array_map(static fn (int $id): array => ['device_id' => $id], array_keys($on_main)),
				str_contains($sql, 'AND status = 3')                           => $on_main[$params[0]] ? [['id' => $params[0], 'hostname' => 'moved.test', 'description' => 'Moved', 'status_fail_date' => 1000, 'status_rec_date' => 0, 'alarmmanager_observed_epoch' => 2000]] : [],
				str_contains($sql, 'FROM plugin_alarmmanager_device_owners')   => $params[0] === 53 ? throw new RuntimeException('fixture_failure') : [$grant($params[0], $params[0] === 52 ? 'recovered' : 'raised')],
				str_contains($sql, 'SELECT id, payload_hash, ingestion_token') => [['id' => 9, 'payload_hash' => hash('sha256', $payload), 'ingestion_token' => '']],
				default                                                        => []
			};
		};
		unset($GLOBALS['alarmmanager_test_log']);

		try {
			$GLOBALS['config']['poller_id'] = 2;
			unset($GLOBALS['remote_db_cnn_id']);
			// Offline, a collector cannot tell where the device went.
			expect(alarmmanager_device_departed_check(2))->toBe(0);
			$GLOBALS['remote_db_cnn_id'] = $main;
			expect(alarmmanager_device_departed_check(2))->toBe(1);
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);
			$GLOBALS['config'] = $before;
			alarmmanager_test_reset_state();
		}
		$event = json_decode($payload, true);
		expect([$event['transition'], $event['device']['id'], $event['episode_id'], $event['occurred_at']])->toBe(['recovered', 50, str_repeat('e', 64), '1970-01-01T00:33:20.000000Z']);
		expect($writes)->toContain('DELETE FROM plugin_alarmmanager_device_status WHERE device_id = ?');
		expect(implode("\n", $GLOBALS['alarmmanager_test_log'] ?? []))->toContain('could not close the outage of device 53');
	});
});
