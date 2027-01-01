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

describe('Retention', function (): void {
	/** @param array<string, string> $options */
	$withOptions = static function (array $options, callable $test): void {
		$before = $GLOBALS['alarmmanager_test_config_options'];

		try {
			$GLOBALS['alarmmanager_test_config_options'] = $options;
			$test();
		} finally {
			$GLOBALS['alarmmanager_test_config_options'] = $before;
		}
	};

	it('only deletes selected acknowledged rows during outbox maintenance', function (): void {
		alarmmanager_test_load('includes/queue.php');
		$before                                     = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']             = 3;
		$writes                                     = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params): array {
			if (str_contains($sql, 'SELECT acked')) {
				return [['acked' => '12']];
			}
			expect($params)->toBe([0, 12, 0]);

			return [['id' => '3'], ['id' => '9']];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql) use (&$writes): bool {
			$writes[] = $sql;

			return true;
		};

		try {
			alarmmanager_prune_sync_outbox();
			expect($writes)->toBe(['DELETE FROM plugin_alarmmanager_sync_outbox WHERE id IN (3,9)']);
		} finally {
			$GLOBALS['config'] = $before;
			unset($GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	});

	it('repeats full outbox batches until none is left or the time budget is spent', function (): void {
		alarmmanager_test_load('includes/queue.php');
		$writes  = 0;
		$batches = [];
		$after   = [];

		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params = []) use (&$batches, &$after): array {
			if (str_contains($sql, 'SELECT o.id')) {
				$after[] = $params[0];
			}

			return array_shift($batches) ?? [];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function () use (&$writes): bool {
			$writes++;

			return true;
		};
		$full = array_map(static fn (int $id): array => ['id' => (string) $id], range(1, 1000));

		try {
			$batches = [$full, [['id' => '1001']], $full];
			alarmmanager_prune_sync_outbox();
			expect($writes)->toBe(2)->and($batches)->toHaveCount(1)->and($after)->toBe([0, 1000]);

			$writes  = 0;
			$batches = [$full, $full];
			alarmmanager_prune_sync_outbox(0);
			expect($writes)->toBe(1)->and($batches)->toHaveCount(1);
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	});

	it('defaults retention to indefinite', function () use ($withOptions): void {
		alarmmanager_test_load('includes/routing.php');

		$withOptions([], static function (): void {
			expect(alarmmanager_retention())->toBe(['unit' => 'forever', 'value' => 0]);
		});
		$withOptions(['alarmmanager_retention_unit' => 'forever', 'alarmmanager_retention_value' => '9'], static function (): void {
			expect(alarmmanager_retention())->toBe(['unit' => 'forever', 'value' => 0]);
		});
	});

	it('reads each retention unit and caps the value', function () use ($withOptions): void {
		alarmmanager_test_load('includes/routing.php');

		foreach (['days' => 3650, 'weeks' => 520, 'months' => 120] as $unit => $maximum) {
			$withOptions(['alarmmanager_retention_unit' => $unit, 'alarmmanager_retention_value' => '3650'], static function () use ($unit, $maximum): void {
				expect(alarmmanager_retention())->toBe(['unit' => $unit, 'value' => $maximum]);
			});
		}
		$withOptions(['alarmmanager_retention_unit' => 'weeks', 'alarmmanager_retention_value' => '6'], static function (): void {
			expect(alarmmanager_retention())->toBe(['unit' => 'weeks', 'value' => 6]);
		});
	});

	it('keeps history for invalid retention', function (string $unit, string $value) use ($withOptions): void {
		alarmmanager_test_load('includes/routing.php');

		$withOptions(['alarmmanager_retention_unit' => $unit, 'alarmmanager_retention_value' => $value], static function (): void {
			expect(alarmmanager_retention())->toBe(['unit' => 'forever', 'value' => 0]);
		});
	})->with([
		'unknown unit' => ['years', '1'],
		'zero'         => ['days', '0'],
		'negative'     => ['days', '-5'],
		'not a number' => ['weeks', 'soon']
	]);

	it('does nothing on purge when retaining indefinitely', function () use ($withOptions): void {
		alarmmanager_test_load('includes/queue.php');
		alarmmanager_test_load('includes/routing.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql) use (&$writes): bool {
			$writes[] = $sql;

			return true;
		};

		try {
			$withOptions([], static function () use (&$writes): void {
				expect(alarmmanager_history_purge())->toBe(0);
				expect($writes)->toBe([]);
			});
		} finally {
			unset($GLOBALS['alarmmanager_test_execute_handler']);
		}
	});

	it('removes aged events and dependents on purge', function () use ($withOptions): void {
		alarmmanager_test_load('includes/queue.php');
		alarmmanager_test_load('includes/routing.php');
		$writes                                       = [];
		$reads                                        = [];
		$GLOBALS['alarmmanager_test_query_handler']   = static function (string $sql) use (&$reads): array {
			$reads[] = $sql;

			return match (true) {
				str_contains($sql, 'SELECT e.id')        => [['id' => '7'], ['id' => '9']],
				str_contains($sql, 'SELECT h.poller_id') => [['poller_id' => '2', 'instance_uuid' => str_repeat('a', 32), 'entity' => 'decision', 'entity_id' => '5']],
				default                                  => []
			};
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql) use (&$writes): bool {
			$writes[] = $sql;

			return true;
		};

		try {
			$withOptions(['alarmmanager_retention_unit' => 'months', 'alarmmanager_retention_value' => '2'], static function (): void {
				expect(alarmmanager_history_purge(50))->toBe(2);
			});
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
		$sql  = implode("\n", $writes);
		$read = implode("\n", $reads);
		expect($sql)->toContain('DELETE FROM plugin_alarmmanager_remote_history WHERE (poller_id = ? AND instance_uuid = ? AND entity = ? AND entity_id = ?)');
		expect($read)->toContain("IN ('raised', 'updated', 'reminder', 'recovered', 'clear')");
		expect($read)->toContain('n.instance_uuid = h.instance_uuid');
		expect($read)->toContain('BINARY n.source <=> BINARY h.source');
		expect($read)->toContain('n.sequence > h.sequence');
		expect($read)->toContain("n.source = 'cacti_device' AND n.collector_id = 1 AND n.device_id = e.device_id AND n.sequence > e.sequence");
		expect($read)->toContain("ep.status = 'active' WHERE rd.event_row_id = e.id AND rd.external_reference IS NOT NULL");
		expect($read)->toContain("d.source = 'cacti_device' AND d.sequence > h.sequence");
		expect($read)->not->toContain('plugin_alarmmanager_sync_outbox');
		expect($sql)->toContain('INTERVAL 2 MONTH');
		expect($sql)->toContain('DELETE FROM plugin_alarmmanager_events WHERE id IN (7,9)');

		foreach (['attempts', 'deliveries', 'decisions', 'jobs', 'failed_jobs', 'device_receipts', 'producer_receipts', 'states', 'episodes', 'remote_history'] as $table) {
			expect($sql)->toContain("plugin_alarmmanager_$table");
		}
	});

	it('keeps history the main poller has not acknowledged during collector purge', function () use ($withOptions): void {
		alarmmanager_test_load('includes/queue.php');
		alarmmanager_test_load('includes/routing.php');
		$reads                                         = [];
		$before                                        = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']                = 2;
		$GLOBALS['alarmmanager_test_query_handler']    = static function (string $sql) use (&$reads): array {
			$reads[] = $sql;

			return match (true) {
				str_contains($sql, 'FROM plugin_alarmmanager_sync_sender') => [['acked' => '41']],
				str_contains($sql, 'SELECT e.id')                          => [['id' => '7']],
				default                                                    => []
			};
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn (string $sql): bool => true;

		try {
			$withOptions(['alarmmanager_retention_unit' => 'days', 'alarmmanager_retention_value' => '30'], static function (): void {
				expect(alarmmanager_history_purge(50))->toBe(1);
			});
		} finally {
			$GLOBALS['config'] = $before;
			unset($GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
		$select = current(array_filter($reads, static fn (string $sql): bool => str_contains($sql, 'SELECT e.id')));
		expect($select)->toContain('o.id > 41');

		foreach (['event', 'processing', 'decision', 'delivery', 'attempt'] as $entity) {
			expect($select)->toContain("o.entity = '$entity'");
		}
	});

	it('returns zero on purge when nothing has aged out', function () use ($withOptions): void {
		alarmmanager_test_load('includes/queue.php');
		alarmmanager_test_load('includes/routing.php');
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn (string $sql): bool => true;

		try {
			$withOptions(['alarmmanager_retention_unit' => 'days', 'alarmmanager_retention_value' => '30'], static function (): void {
				expect(alarmmanager_history_purge())->toBe(0);
			});
		} finally {
			unset($GLOBALS['alarmmanager_test_execute_handler']);
		}
	});

	it('defines every Alarm Manager option on the Settings tab', function (): void {
		alarmmanager_test_load('setup.php');
		global $tabs, $settings;
		alarmmanager_config_settings();

		expect($tabs['alarmmanager'])->toBe('Alarm Manager');
		$fields = array_keys($settings['alarmmanager']);

		foreach (['alarmmanager_summary_offline', 'alarmmanager_summary_recovering', 'alarmmanager_summary_online', 'alarmmanager_retention_unit', 'alarmmanager_retention_value', 'alarmmanager_daemon_enabled', 'alarmmanager_daemon_processing_workers', 'alarmmanager_daemon_delivery_workers'] as $field) {
			expect($fields)->toContain($field);
		}
		expect(array_keys($settings['alarmmanager']['alarmmanager_retention_unit']['array']))->toBe(['days', 'weeks', 'months', 'forever']);
		expect(array_keys($settings['alarmmanager']['alarmmanager_daemon_processing_workers']['array']))->toBe([1, 2, 4, 6, 8, 16]);
		expect(array_keys($settings['alarmmanager']['alarmmanager_daemon_delivery_workers']['array']))->toBe([0, 1, 2, 4, 6, 8, 16]);
		expect($settings['alarmmanager']['alarmmanager_daemon_processing_workers']['array'][1])->toBe('1 Worker Process');
		expect($settings['alarmmanager']['alarmmanager_daemon_processing_workers']['array'][16])->toBe('16 Worker Processes');
		expect(min(array_keys($settings['alarmmanager']['alarmmanager_daemon_delivery_workers']['array'])))->toBe(0);
	});

	it('places retention number before unit and joins them on one line', function (): void {
		alarmmanager_test_load('setup.php');
		global $settings;
		alarmmanager_config_settings();
		$fields = array_keys($settings['alarmmanager']);

		expect(array_search('alarmmanager_retention_value', $fields, true))->toBeLessThan(array_search('alarmmanager_retention_unit', $fields, true));
		expect($settings['alarmmanager']['alarmmanager_retention_value']['method'])->toBe('textbox');
		expect(array_keys($settings['alarmmanager']['alarmmanager_retention_unit']['array']))->toBe(['days', 'weeks', 'months', 'forever']);

		$GLOBALS['alarmmanager_test_request'] = ['tab' => 'general'];
		ob_start();
		alarmmanager_settings_bottom();
		$other                                = ob_get_clean();
		$GLOBALS['alarmmanager_test_request'] = ['tab' => 'alarmmanager'];
		ob_start();
		alarmmanager_settings_bottom();
		$script = ob_get_clean();
		unset($GLOBALS['alarmmanager_test_request']);

		expect($other)->toBe('');
		expect($script)->toContain('row_alarmmanager_retention_value');
		expect($script)->toContain('row_alarmmanager_retention_unit');
	});

	it('writes worker file from settings during daemon sync', function () use ($withOptions): void {
		alarmmanager_test_load('includes/polling.php');
		$root   = sys_get_temp_dir() . '/alarmmanager_sync_' . bin2hex(random_bytes(5));
		$before = $GLOBALS['config'];
		mkdir($root . '/cache/alarmmanager', 0700, true);

		try {
			$GLOBALS['config']['base_path'] = $root;
			$withOptions([], static function () use ($root): void {
				alarmmanager_daemon_sync();
				expect(file_exists($root . '/cache/alarmmanager/workers.json'))->toBeFalse();
			});
			$withOptions(['alarmmanager_daemon_enabled' => 'on', 'alarmmanager_daemon_processing_workers' => '5', 'alarmmanager_daemon_delivery_workers' => '0'], static function (): void {
				alarmmanager_daemon_sync();
				$options = alarmmanager_supervisor_options();
				expect($options['enabled'])->toBeTrue();
				expect([$options['processing_workers'], $options['delivery_workers']])->toBe([5, 0]);
				alarmmanager_daemon_sync();
				expect(alarmmanager_supervisor_options())->toBe($options);
			});
			$withOptions(['alarmmanager_daemon_processing_workers' => '5', 'alarmmanager_daemon_delivery_workers' => '1'], static function (): void {
				alarmmanager_daemon_sync();
				expect(alarmmanager_supervisor_options()['enabled'])->toBeFalse();
			});
			file_put_contents($root . '/cache/alarmmanager/workers.json', '{broken');
			$withOptions(['alarmmanager_daemon_enabled' => 'on'], static function (): void {
				alarmmanager_daemon_sync();
				expect(alarmmanager_supervisor_options()['enabled'])->toBeTrue();
			});
			file_put_contents($root . '/cache/alarmmanager/workers.json', '{broken');
			$withOptions([], static function (): void {
				alarmmanager_daemon_sync();
				expect(alarmmanager_supervisor_options()['enabled'])->toBeFalse();
			});
		} finally {
			$GLOBALS['config'] = $before;
			@unlink($root . '/cache/alarmmanager/workers.json');
			@rmdir($root . '/cache/alarmmanager');
			@rmdir($root . '/cache');
			@rmdir($root);
		}
	});

	it('ignores other tabs on settings update', function () use ($withOptions): void {
		alarmmanager_test_load('includes/polling.php');
		$GLOBALS['alarmmanager_test_request']  = ['tab' => 'general'];
		$GLOBALS['alarmmanager_test_messages'] = [];

		try {
			$withOptions(['alarmmanager_daemon_enabled' => 'on'], static function (): void {
				alarmmanager_settings_update();
				expect(read_config_option('alarmmanager_daemon_enabled'))->toBe('on');
			});
			expect($GLOBALS['alarmmanager_test_messages'])->toBe([]);
		} finally {
			unset($GLOBALS['alarmmanager_test_request']);
		}
	});

	it('requires a running service to enable the daemon', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$root                                  = sys_get_temp_dir() . '/alarmmanager_enable_' . bin2hex(random_bytes(5));
		$before                                = [$GLOBALS['config'], $_REQUEST, $_POST, $_SERVER['SCRIPT_NAME'] ?? null];
		$GLOBALS['alarmmanager_test_messages'] = [];
		$save                                  = ['action' => 'save', 'tab' => 'alarmmanager', 'alarmmanager_daemon_enabled' => 'on'];
		mkdir($root . '/cache/alarmmanager', 0700, true);

		try {
			$GLOBALS['config']['base_path'] = $root;
			$_SERVER['SCRIPT_NAME']         = '/cacti/settings.php';

			// No heartbeat: the checkbox leaves the request before Cacti saves it locally or replicates it.
			$_REQUEST = $_POST = $save;
			alarmmanager_settings_validate();
			expect($_REQUEST)->not->toHaveKey('alarmmanager_daemon_enabled');
			expect($_POST)->not->toHaveKey('alarmmanager_daemon_enabled');
			expect($GLOBALS['alarmmanager_test_messages'][0][2])->toBe(MESSAGE_LEVEL_ERROR);

			// Other pages, tabs and actions are never touched.
			foreach ([['/cacti/host.php', $save], ['/cacti/settings.php', ['tab' => 'general'] + $save], ['/cacti/settings.php', ['action' => ''] + $save]] as [$script, $request]) {
				$_SERVER['SCRIPT_NAME'] = $script;
				$_REQUEST               = $request;
				alarmmanager_settings_validate();
				expect($_REQUEST['alarmmanager_daemon_enabled'])->toBe('on');
			}

			// A running service allows enabling.
			$_SERVER['SCRIPT_NAME'] = '/cacti/settings.php';
			$_REQUEST               = $save;
			file_put_contents($root . '/cache/alarmmanager/status.json', json_encode(['updated_at' => time()]));
			alarmmanager_settings_validate();
			expect($_REQUEST['alarmmanager_daemon_enabled'])->toBe('on');
			expect($GLOBALS['alarmmanager_test_messages'])->toHaveCount(1);
		} finally {
			[$GLOBALS['config'], $_REQUEST, $_POST, $_SERVER['SCRIPT_NAME']] = $before;
			@unlink($root . '/cache/alarmmanager/status.json');
			@rmdir($root . '/cache/alarmmanager');
			@rmdir($root . '/cache');
			@rmdir($root);
		}
	});

	it('reports an unwritable worker file on settings update', function () use ($withOptions): void {
		alarmmanager_test_load('includes/polling.php');
		$root                                  = sys_get_temp_dir() . '/alarmmanager_readonly_' . bin2hex(random_bytes(5));
		$directory                             = $root . '/cache/alarmmanager';
		$before                                = $GLOBALS['config'];
		$GLOBALS['alarmmanager_test_request']  = ['tab' => 'alarmmanager'];
		$GLOBALS['alarmmanager_test_messages'] = [];
		mkdir($directory, 0700, true);
		file_put_contents($directory . '/status.json', json_encode(['updated_at' => time()]));
		chmod($directory, 0500);

		try {
			if (is_writable($directory)) {
				$this->markTestSkipped('Directory permissions are not enforced for this user.');
			}
			$GLOBALS['config']['base_path'] = $root;
			$withOptions(['alarmmanager_daemon_enabled' => 'on'], static function (): void {
				alarmmanager_settings_update();
			});
			expect($GLOBALS['alarmmanager_test_messages'][0][2])->toBe(MESSAGE_LEVEL_ERROR);
		} finally {
			$GLOBALS['config'] = $before;
			unset($GLOBALS['alarmmanager_test_request']);
			chmod($directory, 0700);
			@unlink($directory . '/status.json');
			@rmdir($directory);
			@rmdir($root . '/cache');
			@rmdir($root);
		}
	});
});
