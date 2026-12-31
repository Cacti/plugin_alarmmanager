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
	it('closes outages of devices that moved away once up, and of deleted devices quietly', function (): void {
		alarmmanager_test_load('includes/device.php');
		$before = $GLOBALS['config'];
		// Collectors talk to main over a PDO connection; the stubs never use it.
		$main  = new class () extends PDO {
			public function __construct() {
			}
		};
		$grant = static fn (int $id, string $last = 'raised'): array => ['device_id' => $id, 'deployment_uuid' => str_repeat('a', 32), 'poller_id' => $GLOBALS['config']['poller_id'], 'epoch' => 1, 'owner' => 'core', 'channels' => '["email","script"]', 'last_sequence' => 1, 'last_episode' => str_repeat('e', 64), 'last_transition' => $last, 'seed_event' => $id === 55 ? json_encode(['device' => ['hostname' => 'seed.test', 'description' => 'Seeded']]) : null];
		$host  = static fn (int $id, int $poller, int $status, string $deleted = ''): array => ['id' => $id, 'poller_id' => $poller, 'status' => $status, 'deleted' => $deleted, 'disabled' => $id === 61 ? 'on' : '', 'hostname' => 'host.test', 'description' => 'Host ' . $id, 'status_fail_date' => 1000, 'status_rec_date' => 0, 'alarmmanager_observed_epoch' => 2000];
		// Seen from collector 2: 50 is up on main, 51 still down there, 52 was closed meanwhile, 53 cannot be stored,
		// and Cacti already purged 54 and 55; 55 came by handoff, so only its seed names it. Main itself has 60 marked deleted and 61 disabled while down.
		$on_main                                      = [50 => $host(50, 1, 3), 51 => $host(51, 1, 1), 52 => $host(52, 1, 3), 53 => $host(53, 1, 3), 54 => null, 55 => null, 60 => $host(60, 1, 1, 'on'), 61 => $host(61, 1, 1)];
		// Main cleared status 56 when disabling it, but collector 2 saw it recover first.
		$on_main[56]                                  = ['disabled' => 'on'] + $host(56, 2, 0);
		$devices                                      = [];
		$writes                                       = [];
		$payloads                                     = [];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn (string $sql): int => str_contains($sql, '@@in_transaction') ? 0 : 1;
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params) use (&$writes, &$payloads): bool {
			$writes[] = trim(strtok($sql, '('));

			if (str_contains($sql, 'INSERT INTO plugin_alarmmanager_events')) {
				$payloads[] = $params[13];
			}

			return true;
		};
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use ($grant, $on_main, &$devices, &$payloads): array {
			return match (true) {
				str_contains($sql, 'SELECT g.device_id')                       => array_map(static fn (int $id): array => ['device_id' => $id], $devices),
				str_contains($sql, 'alarmmanager_observed_epoch')              => $on_main[$params[0]] ? [$on_main[$params[0]]] : [],
				str_contains($sql, 'SELECT status, status_rec_date')           => $params    === [56, 2] ? [['status' => 3, 'status_rec_date' => 1500]] : [],
				str_contains($sql, 'FROM plugin_alarmmanager_device_owners')   => $params[0] === 53 ? throw new RuntimeException('fixture_failure') : [$grant($params[0], $params[0] === 52 ? 'recovered' : 'raised')],
				str_contains($sql, 'FROM plugin_alarmmanager_device_receipts') => $params[0] === 55 ? [] : [['payload' => json_encode(['device' => ['hostname' => 'gone.test', 'description' => 'Gone']])]],
				str_contains($sql, 'SELECT id, payload_hash, ingestion_token') => [['id' => 9, 'payload_hash' => hash('sha256', end($payloads)), 'ingestion_token' => '']],
				default                                                        => []
			};
		};
		unset($GLOBALS['alarmmanager_test_log']);

		try {
			$GLOBALS['config']['poller_id'] = 2;
			$devices                        = [50, 51, 52, 53, 54, 55, 56];
			unset($GLOBALS['remote_db_cnn_id']);
			// Offline, a collector cannot tell a moved device from a deleted one.
			expect(alarmmanager_device_departed_check(2))->toBe(0);
			$GLOBALS['remote_db_cnn_id'] = $main;
			expect(alarmmanager_device_departed_check(2))->toBe(4);
			unset($GLOBALS['remote_db_cnn_id']);
			$GLOBALS['config']['poller_id'] = 1;
			$devices                        = [60, 61];
			expect(alarmmanager_device_departed_check(1))->toBe(2);
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);
			$GLOBALS['config'] = $before;
			alarmmanager_test_reset_state();
		}
		$events = array_map(static fn (string $payload): array => json_decode($payload, true), $payloads);
		expect(array_map(static fn (array $event): array => [$event['device']['id'], $event['transition'], $event['summary'], $event['device']['description'], $event['context']['suppression_reason'] ?? null], $events))->toBe([
			[50, 'recovered', 'Device Online', 'Host 50', null],
			[54, 'recovered', 'Device deleted', 'Gone', 'device_deleted'],
			[55, 'recovered', 'Device deleted', 'Seeded', 'device_deleted'],
			[56, 'recovered', 'Device Online', 'Host 56', null],
			[60, 'recovered', 'Device deleted', 'Host 60', 'device_deleted'],
			[61, 'recovered', 'Device disabled', 'Host 61', 'device_disabled']
		]);
		expect($events[3]['occurred_at'])->toBe('1970-01-01T00:25:00.000000Z');
		expect([$events[0]['occurred_at'], $events[0]['episode_id'], $events[4]['context']['source_suppressed']])->toBe(['1970-01-01T00:33:20.000000Z', str_repeat('e', 64), true]);
		expect(count(array_keys($writes, 'DELETE FROM plugin_alarmmanager_device_status WHERE device_id = ?', true)))->toBe(6);
		expect(implode("\n", $GLOBALS['alarmmanager_test_log'] ?? []))->toContain('could not close the outage of device 53');
	});

	it('checks at most a hundred moved devices per cycle and wraps after the last one', function (): void {
		alarmmanager_test_load('includes/device.php');
		$GLOBALS['remote_db_cnn_id'] = new class () extends PDO {
			public function __construct() {
			}
		};
		$checked                                    = [];
		$cursor                                     = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use (&$checked, &$cursor): array {
			if (str_contains($sql, 'FROM settings_user')) {
				return isset($cursor[$params[0]]) ? [['value' => $cursor[$params[0]]]] : [];
			}

			if (str_contains($sql, 'SELECT g.device_id')) {
				return array_map(static fn (int $id): array => ['device_id' => $id], array_filter(range(11, 111), static fn (int $id): bool => $id > $params[3]));
			}

			if (str_contains($sql, 'alarmmanager_observed_epoch')) {
				$checked[] = $params[0];

				return [['deleted' => '', 'disabled' => '', 'poller_id' => 1, 'status' => 1]];
			}

			return [];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params) use (&$cursor): bool {
			if (str_contains($sql, 'REPLACE INTO settings_user')) {
				$cursor[$params[0]] = $params[1];
			} elseif (str_contains($sql, 'DELETE FROM settings_user')) {
				unset($cursor[$params[0]]);
			}

			return true;
		};

		try {
			expect(alarmmanager_device_departed_check(2))->toBe(0);
			expect($checked)->toBe(range(11, 110));
			expect($cursor)->toBe(['alarmmanager_departed_after_2' => 110]);
			$checked = [];
			expect(alarmmanager_device_departed_check(2))->toBe(0);
			expect($checked)->toBe([111]);
			expect($cursor)->toBe([]);
			$checked = [];
			expect(alarmmanager_device_departed_check(2))->toBe(0);
			expect($checked)->toBe(range(11, 110));
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);
			alarmmanager_test_reset_state();
		}
	});
});
