<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Changed paths', function (): void {
	$asAdministrator = static function (callable $body): void {
		alarmmanager_test_load('includes/admin.php');
		$before = [$GLOBALS['config'], $_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null,
			$GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? [], $GLOBALS['alarmmanager_test_log'] ?? []];
		$GLOBALS['config']['poller_id']               = 1;
		$_SESSION['sess_user_id']                     = 1;
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
		$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
		$GLOBALS['alarmmanager_test_csrf_valid']      = true;
		$GLOBALS['alarmmanager_test_usernames']       = [1 => 'alice'];
		$GLOBALS['alarmmanager_test_log']             = [];
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'LAST_INSERT_ID') ? 9 : (str_contains($sql, 'config_revision') ? 1 : 0);
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			if (str_contains($sql, 'plugin_realms')) {
				return [['id' => 1]];
			}

			if (str_contains($sql, 'configuration_history')) {
				return [['definition' => json_encode(['version' => 1, 'endpoints' => [['id' => 7, 'name' => 'Test', 'type' => 'webhook', 'enabled' => true, 'transport' => alarmmanager_integration_templates()['teams']['transport']]], 'rules' => []])]];
			}

			if (str_contains($sql, 'plugin_alarmmanager_schema')) {
				return [['config_revision' => 1]];
			}

			return [];
		};

		try {
			$body($writes);
		} finally {
			[$GLOBALS['config'], $_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'],
				$GLOBALS['alarmmanager_test_allowed_realms'], $GLOBALS['alarmmanager_test_log']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid'], $GLOBALS['alarmmanager_test_usernames'], $GLOBALS['alarmmanager_test_cell_handler'],
				$GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_execute_handler']);
		}
	};

	it('keeps integration status for string event IDs and leaves remote rows remote', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			if (str_contains($sql, 'GROUP BY event_row_id')) {
				expect($params)->toBe([42]);

				return [];
			}

			if (str_contains($sql, 'AS suppressed')) {
				return [['id' => '42', 'status' => 'pending', 'suppressed' => 0]];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_decisions')) {
				expect($params)->toBe([42]);

				return [['event_row_id' => '42', 'endpoint_id' => '7', 'reason' => 'queued']];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_endpoints')) {
				return [['id' => '7', 'name' => 'Slack']];
			}

			return [['id' => '42'], ['id' => null]];
		};
		$rows = alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 42'], alarmmanager_report_filters([]))['rows'];
		expect($rows[0]['integration_status'])->toBe('Pending processing');
		expect($rows[1]['integration_status'])->toBe('Remote history');
		expect(array_column($rows, 'routing'))->toBe(['Queued → Slack', '—']);
		expect($queries)->toHaveCount(5);
	});

	it('keeps scope and collector on remote event and condition queries', function (): void {
		alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			return [];
		};

		foreach (['events', 'conditions'] as $kind) {
			$query   = json_encode(['version' => 1, 'conditions' => [['field' => 'collector_id', 'operator' => '=', 'value' => '3'], ['join' => 'AND', 'field' => 'delivery_status', 'operator' => '=', 'value' => 'failed']]]);
			$filters = alarmmanager_report_filters(['query' => $query, 'tab' => $kind]);

			expect(alarmmanager_report_list($kind, ['device_sql' => 'e.device_id = 42'], $filters)['rows'])->toBe([]);
			[$sql, $params]   = $queries[array_key_last($queries)];
			[$local, $mirror] = explode(' UNION ALL ', $sql, 2);

			foreach ([$local, $mirror] as $half) {
				expect($half)->toContain('e.device_id = 42')->toContain('(e.collector_id = ?)');
			}
			expect($local)->toContain('FROM plugin_alarmmanager_deliveries AS wd WHERE wd.event_row_id = e.id');
			expect($mirror)->toContain("wd.entity = 'delivery' AND wd.poller_id = e.collector_id");
			expect(array_count_values($params))->toMatchArray(['3' => 2, 'failed' => 2]);
			expect(count($params))->toBe(substr_count($sql, '?'));
		}
	});

	it('acknowledges heartbeat digest after committing peer', function (): void {
		alarmmanager_test_load('includes/remote.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_query_handler']   = static fn () => [['id' => 3]];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$packet = ['version' => 1, 'poller_id' => 3, 'instance_uuid' => str_repeat('b', 32),
			'receiver_uuid'     => str_repeat('a', 32), 'through' => 0, 'records' => [], 'heartbeat' => true];
		$body = json_encode($packet, JSON_THROW_ON_ERROR);
		$ack  = json_decode(alarmmanager_sync_receive($body, 3), true, 8, JSON_THROW_ON_ERROR);
		expect($ack['digest'])->toBe(hash('sha256', $body));
		expect($ack['poller_id'])->toBe(3);
		expect($writes[0][0])->toBe('START TRANSACTION');
		expect($writes[1][0])->toContain('INSERT INTO plugin_alarmmanager_sync_peers');
		expect($writes[1][1])->toBe([3, str_repeat('b', 32)]);
		expect($writes[2][0])->toBe('COMMIT');
	});

	it('logs queue actions with the administrator name', function () use ($asAdministrator): void {
		$asAdministrator(function (array &$writes): void {
			expect(alarmmanager_admin_action(['action' => 'queue_pause']))->toBe('Alarm Queue updated.');
			expect(alarmmanager_admin_action(['action' => 'queue_resume']))->toBe('Alarm Queue updated.');
			expect(alarmmanager_admin_action(['action' => 'queue_clear', 'confirmed' => 'yes']))->toBe('Waiting notifications cleared. History preserved.');
			expect(array_values(array_filter($GLOBALS['alarmmanager_test_log'], static fn (string $line): bool => str_contains($line, ' by user '))))
				->toBe(['WARNING: Alarm Queue paused by user alice', 'Alarm Queue resumed by user alice', 'Waiting notifications cleared by user alice']);
		});
	});

	it('requires an active condition to acknowledge and writes only the flag', function () use ($asAdministrator): void {
		$asAdministrator(function (array &$writes): void {
			$stream                                     = str_repeat('c', 64);
			$active                                     = true;
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use (&$active) {
				if (str_contains($sql, 'plugin_realms')) {
					return [['id' => 1]];
				}

				return str_contains($sql, 'active = 1 FOR UPDATE') && $active ? [['last_event_id' => 3]] : [];
			};
			$message = 'Acknowledgment updated. Detection and recovery state are unchanged.';
			expect(alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream, 'acknowledged' => 'yes']))->toBe($message);
			expect(alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream]))->toBe($message);
			$flags = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'SET acknowledged = ?')));
			expect(array_column($flags, 1))->toBe([[1, $stream], [0, $stream]]);

			$active = false;

			expect(static function () use ($stream): void {
				alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream, 'acknowledged' => 'yes']);
			})->toThrow(InvalidArgumentException::class, 'active_condition_required');
			expect(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'SET acknowledged = ?')))->toHaveCount(2);
		});
	});

	it('inserts new endpoints and rules before writing the configuration', function () use ($asAdministrator): void {
		$asAdministrator(function (array &$writes): void {
			expect(alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 0, 'name' => 'New destination',
				'enabled'                                 => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts', 'auth_type' => 'none', 'transport_json' => '{}', 'mapping_json' => '{}']))->toBe('Configuration saved.');
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_endpoints')));
			expect($insert[1])->toBe(['New destination', 'webhook']);

			$writes = [];
			expect(alarmmanager_admin_action(['action' => 'rule_save', 'revision' => 1, 'id' => 0, 'name' => 'Page the on-call',
				'enabled'                                 => 'yes', 'endpoints' => [7], 'priority' => 50]))->toBe('Configuration saved.');
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_rules')));
			expect(array_slice($insert[1], 0, 3))->toBe(['Page the on-call', 50, '[7]']);
		});
	});

	it('deletes a rule after confirmation and drops it from the configuration', function () use ($asAdministrator): void {
		$asAdministrator(function (array &$writes): void {
			$base                                       = $GLOBALS['alarmmanager_test_query_handler'];
			$concurrent                                 = false;
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params = []) use ($base, &$concurrent) {
				if (str_contains($sql, 'configuration_history')) {
					return [['definition' => json_encode(['version' => 1, 'endpoints' => [['id' => 7, 'name' => 'Test', 'type' => 'webhook', 'enabled' => true, 'transport' => alarmmanager_integration_templates()['teams']['transport']]],
						'rules'                                        => [['id' => 4, 'name' => 'Page the on-call', 'enabled' => true, 'endpoints' => [7]]]])]];
				}

				if ($concurrent && str_contains($sql, 'FOR UPDATE') && str_contains($sql, 'config_revision')) {
					return [['config_revision' => 2]];
				}

				if (str_contains($sql, 'FROM plugin_alarmmanager_rules WHERE id = ?')) {
					return $params === [4] ? [['id' => 4]] : [];
				}

				return $base($sql, $params);
			};
			$delete = ['action' => 'rule_delete', 'revision' => 1, 'id' => 4];

			expect(static fn () => alarmmanager_admin_action($delete))->toThrow(InvalidArgumentException::class, 'confirmation_required');
			expect(static fn () => alarmmanager_admin_action(['id' => 5, 'confirmed' => 'yes'] + $delete))->toThrow(InvalidArgumentException::class, 'invalid_action');
			// Another administrator saved between loading the page and locking the configuration.
			$concurrent = true;
			expect(static fn () => alarmmanager_admin_action(['confirmed' => 'yes'] + $delete))->toThrow(InvalidArgumentException::class, 'configuration_changed');
			$concurrent = false;
			expect(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'DELETE FROM plugin_alarmmanager_rules')))->toBe([]);
			expect(alarmmanager_admin_action(['confirmed' => 'yes'] + $delete))->toBe('Rule deleted.');
			expect(array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'DELETE FROM plugin_alarmmanager_rules')))[0][1])->toBe([4]);
			$history = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_configuration_history')));
			expect(json_decode($history[1][1], true, 24, JSON_THROW_ON_ERROR)['rules'])->toBe([]);
		});
	});

	it('requires a genuine upload for configuration uploads', function (): void {
		alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-upload-' . bin2hex(random_bytes(5)) . '.json';
		file_put_contents($path, '{"version":1,"endpoints":[],"rules":[],"event_log":{}}');

		try {
			expect(alarmmanager_admin_configuration_upload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $file): bool => $file === $path))
				->toBe(['version' => 1, 'endpoints' => [], 'rules' => []]);

			// Rejected: the check fails, PHP reports an upload error, or there is no temporary file at all. With no check
			// supplied PHP's own is_uploaded_file() decides, and a file that did not arrive over HTTP fails it.
			$attempts = [
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $name): bool => false],
				[['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => $path], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], null]
			];

			foreach ($attempts as [$file, $verify]) {
				expect(static function () use ($file, $verify): void {
					alarmmanager_admin_configuration_upload($file, $verify);
				})->toThrow(InvalidArgumentException::class, 'invalid_configuration_upload');
			}
		} finally {
			@unlink($path);
		}
	});

	it('reads configuration files without retired keys', function (): void {
		alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-import-' . bin2hex(random_bytes(5)) . '.json';

		try {
			file_put_contents($path, json_encode(['version' => 1, 'endpoints' => [], 'rules' => [], 'device_summaries' => ['offline' => 'x'], 'event_log' => ['x']]));
			expect(alarmmanager_admin_configuration_read($path))->toBe(['version' => 1, 'endpoints' => [], 'rules' => []]);

			foreach (['', str_repeat(' ', 1048577)] as $bad) {
				file_put_contents($path, $bad);

				expect(static function () use ($path): void {
					alarmmanager_admin_configuration_read($path);
				})->toThrow(InvalidArgumentException::class, 'invalid_configuration_upload');
			}
		} finally {
			@unlink($path);
		}
	});

	it('preserves saved configuration on settings save and inline test failure', function (): void {
		alarmmanager_test_load('includes/admin.php');
		$before = [$GLOBALS['config'], $_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null,
			$GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];
		$root                                         = sys_get_temp_dir() . '/alarmmanager-changed-paths-' . bin2hex(random_bytes(6));
		$GLOBALS['config']['base_path']               = $root;
		$GLOBALS['config']['poller_id']               = 1;
		$_SESSION['sess_user_id']                     = 1;
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
		$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
		$GLOBALS['alarmmanager_test_csrf_valid']      = true;
		$writes                                       = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'config_revision') ? 2 : 0;
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			if (str_contains($sql, 'plugin_realms')) {
				return [['id' => 1]];
			}

			if (str_contains($sql, 'plugin_alarmmanager_schema') && !str_contains($sql, 'configuration_history')) {
				return [['config_revision' => 1]];
			}

			if (str_contains($sql, 'configuration_history')) {
				return [['definition' => json_encode(['version' => 1, 'endpoints' => [['id' => 7, 'name' => 'Test', 'type' => 'webhook', 'transport' => alarmmanager_integration_templates()['teams']['transport']]], 'rules' => []])]];
			}

			return [];
		};

		try {
			expect(alarmmanager_admin_action(['action' => 'configuration_save', 'revision' => 1, 'configuration_json' => '{"version":1}']))->toBe('Configuration saved.');
			$teams                                      = alarmmanager_integration_templates()['teams']['transport'];
			$url                                        = 'https://prod.logic.azure.com/workflows/fixture?sig=fixture';
			$key                                        = random_bytes(32);
			$cipher                                     = alarmmanager_encrypt_credential(['teams_webhook_url' => $url], 7, $key);
			$query_handler                              = $GLOBALS['alarmmanager_test_query_handler'];
			$cell_handler                               = $GLOBALS['alarmmanager_test_cell_handler'];
			$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'settings_user') ? base64_encode($key) : $cell_handler($sql);
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($query_handler, &$cipher) {
				if (str_contains($sql, 'SELECT id FROM plugin_alarmmanager_endpoints')) {
					return [['id' => 7]];
				}

				if (str_contains($sql, 'SELECT endpoint_id FROM plugin_alarmmanager_credentials')) {
					return [['endpoint_id' => 7]];
				}

				if (str_contains($sql, 'SELECT ciphertext')) {
					return [['ciphertext' => $cipher]];
				}

				return $query_handler($sql);
			};

			foreach (['teams', 'keep'] as $auth) {
				expect(alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Teams',
					'enabled'                                 => 'yes', 'type' => 'webhook', 'url' => $teams['url'], 'auth_type' => $auth, 'teams_webhook_url' => $url,
					'transport_json'                          => json_encode($teams), 'mapping_json' => json_encode($teams['mapping'])]))->toBe('Configuration saved.');
			}
			$secret = 'https://hooks.example.test/services/T0/B0/fixture-secret?token=fixture-secret';
			$writes = [];
			expect(alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Secret',
				'enabled'                                 => 'yes', 'type' => 'webhook', 'url' => 'https://visible.example.test/hook', 'auth_type' => 'secret_url', 'secret_url' => $secret,
				'transport_json'                          => '{}', 'mapping_json' => '{}']))->toBe('Configuration saved.');
			$configuration = implode("\n", array_map(static fn ($write) => json_encode($write[1]), array_filter($writes, static fn ($write) => !str_contains($write[0], 'plugin_alarmmanager_credentials'))));
			expect($configuration)->toContain('secret-url.invalid');
			expect($configuration)->not->toContain('fixture-secret');

			foreach ([['teams_webhook_url' => $url], ['secret_url' => $secret]] as $record) {
				$cipher = alarmmanager_encrypt_credential($record, 7, $key);
				$save   = static fn () => alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Secret',
					'enabled'                                                    => 'yes', 'type' => 'webhook', 'url' => 'https://secret-url.invalid', 'auth_type' => 'keep', 'transport_json' => '{}', 'mapping_json' => '{}']);

				if (isset($record['secret_url'])) {
					expect($save())->toBe('Configuration saved.');
				} else {
					expect($save)->toThrow(InvalidArgumentException::class, 'secret_url_missing');
				}
			}

			// The Credentials page cannot turn a destination with a visible URL into a secret one.
			$inner = $GLOBALS['alarmmanager_test_query_handler'];

			foreach (['https://visible.example.test/hook' => 'invalid_secret_url_transport', 'https://secret-url.invalid' => null] as $visible => $code) {
				$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'FROM plugin_alarmmanager_transports') ? [['definition' => json_encode(['url' => $visible])]] : $inner($sql);
				$saveCredential                             = static fn () => alarmmanager_admin_action(['action' => 'credential_save', 'id' => 7, 'auth_type' => 'secret_url', 'secret_url' => $secret]);

				if ($code === null) {
					expect($saveCredential())->toBe('Credential saved. Existing values are never displayed.');
				} else {
					expect($saveCredential)->toThrow(InvalidArgumentException::class, $code);
				}
			}
			$GLOBALS['alarmmanager_test_query_handler'] = $query_handler;
			$GLOBALS['alarmmanager_test_cell_handler']  = $cell_handler;

			$writes = [];

			expect(static function (): void {
				alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Saved destination',
					'enabled'                          => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts',
					'transport_json'                   => '{}', 'mapping_json' => '{}', 'test_destination' => 'yes']);
			})->toThrow(RuntimeException::class, 'test_after_save_failed');
			expect($writes[array_key_last($writes)][0])->toBe('COMMIT');
			expect((bool) array_filter($writes, static fn ($write) => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_configuration_history')))->toBeTrue();
		} finally {
			[$GLOBALS['config'], $_SESSION, $_SERVER['REQUEST_METHOD'],
				$GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);

			foreach (glob($root . '/cache/alarmmanager/*') ?: [] as $file) {
				unlink($file);
			}

			if (is_dir($root . '/cache/alarmmanager')) {
				rmdir($root . '/cache/alarmmanager');
				rmdir($root . '/cache');
				rmdir($root);
			}
		}
	});
});
