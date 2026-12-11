<?php
// SPDX-License-Identifier: GPL-2.0-or-later

final class ChangedPathsTest extends AlarmManagerTestCase {
	public function testStringEventIdsKeepIntegrationStatusAndRemoteRowsStayRemote(): void {
		self::alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			if (str_contains($sql, 'GROUP BY event_row_id')) {
				$this->assertSame([42], $params, 'Only the local BIGINT string ID is looked up.');

				return [];
			}

			if (str_contains($sql, 'AS suppressed')) {
				return [['id' => '42', 'status' => 'pending', 'suppressed' => 0]];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_decisions')) {
				$this->assertSame([42], $params, 'Routing looks up only local event rows.');

				return [['event_row_id' => '42', 'endpoint_id' => '7', 'reason' => 'queued']];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_endpoints')) {
				return [['id' => '7', 'name' => 'Slack']];
			}

			return [['id' => '42'], ['id' => null]];
		};
		$rows = alarmmanager_report_list('events', ['device_sql' => 'e.device_id = 42'], alarmmanager_report_filters([]))['rows'];
		$this->assertSame('Pending processing', $rows[0]['integration_status']);
		$this->assertSame('Remote history', $rows[1]['integration_status']);
		$this->assertSame(['Queued → Slack', '—'], array_column($rows, 'routing'));
		$this->assertCount(5, $queries);
	}

	public function testRemoteEventAndConditionQueriesKeepScopeAndCollector(): void {
		self::alarmmanager_test_load('includes/reports.php');
		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) use (&$queries) {
			$queries[] = [$sql, $params];

			return [];
		};

		foreach (['events', 'conditions'] as $kind) {
			$filters = alarmmanager_report_filters(['collector_id' => 3]);

			if ($kind === 'events') {
				$filters['status'] = 'failed';
			}
			$this->assertSame([], alarmmanager_report_list($kind, ['device_sql' => 'e.device_id = 42'], $filters)['rows']);
			[$sql, $params] = $queries[array_key_last($queries)];
			$this->assertStringContainsString('UNION ALL', $sql);
			$this->assertStringContainsString('e.device_id = 42', $sql);
			$this->assertStringContainsString('h.poller_id = ?', $sql);
			$this->assertContains(3, $params);
		}
	}

	public function testHeartbeatAcknowledgesDigestAfterCommittingPeer(): void {
		self::alarmmanager_test_load('includes/remote.php');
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
		$this->assertSame(hash('sha256', $body), $ack['digest']);
		$this->assertSame(3, $ack['poller_id']);
		$this->assertSame('START TRANSACTION', $writes[0][0]);
		$this->assertStringContainsString('INSERT INTO plugin_alarmmanager_sync_peers', $writes[1][0]);
		$this->assertSame([3, str_repeat('b', 32)], $writes[1][1]);
		$this->assertSame('COMMIT', $writes[2][0]);
	}
	/**
	 * Run a body as a signed-in plugin administrator with recording database doubles.
	 * @param callable(array<int, array{string, array<mixed>}>&): void $body Receives the recorded writes by reference.
	 */
	private function asAdministrator(callable $body): void {
		self::alarmmanager_test_load('includes/admin.php');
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
	}

	public function testQueueActionsLogTheAdministratorByName(): void {
		$this->asAdministrator(function (array &$writes): void {
			$this->assertSame('Alarm Queue updated.', alarmmanager_admin_action(['action' => 'queue_pause']));
			$this->assertSame('Alarm Queue updated.', alarmmanager_admin_action(['action' => 'queue_resume']));
			$this->assertSame('Waiting notifications cleared. History preserved.', alarmmanager_admin_action(['action' => 'queue_clear', 'confirmed' => 'yes']));
			$this->assertSame(
				['WARNING: Alarm Queue paused by user alice', 'Alarm Queue resumed by user alice', 'Waiting notifications cleared by user alice'],
				array_values(array_filter($GLOBALS['alarmmanager_test_log'], static fn (string $line): bool => str_contains($line, ' by user '))),
				'Queue actions name the person, not the user ID.'
			);
		});
	}

	public function testAcknowledgeRequiresAnActiveConditionAndWritesOnlyTheFlag(): void {
		$this->asAdministrator(function (array &$writes): void {
			$stream                                     = str_repeat('c', 64);
			$active                                     = true;
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use (&$active) {
				if (str_contains($sql, 'plugin_realms')) {
					return [['id' => 1]];
				}

				return str_contains($sql, 'active = 1 FOR UPDATE') && $active ? [['last_event_id' => 3]] : [];
			};
			$message = 'Acknowledgment updated. Detection and recovery state are unchanged.';
			$this->assertSame($message, alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream, 'acknowledged' => 'yes']));
			$this->assertSame($message, alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream]));
			$flags = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'SET acknowledged = ?')));
			$this->assertSame([[1, $stream], [0, $stream]], array_column($flags, 1));

			$active = false;

			try {
				alarmmanager_admin_action(['action' => 'acknowledge', 'stream_key' => $stream, 'acknowledged' => 'yes']);
				$this->fail('A recovered condition cannot be acknowledged.');
			} catch (InvalidArgumentException $error) {
				$this->assertSame('active_condition_required', $error->getMessage());
			}
			$this->assertCount(2, array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'SET acknowledged = ?')));
		});
	}

	public function testNewEndpointAndRuleAreInsertedBeforeTheConfigurationIsWritten(): void {
		$this->asAdministrator(function (array &$writes): void {
			$this->assertSame('Configuration saved.', alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 0, 'name' => 'New destination',
				'enabled'                                                                    => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts', 'auth_type' => 'none', 'transport_json' => '{}', 'mapping_json' => '{}']));
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_endpoints')));
			$this->assertSame(['New destination', 'webhook'], $insert[1], 'The endpoint row exists first so its generated ID can be written into the configuration.');

			$writes = [];
			$this->assertSame('Configuration saved.', alarmmanager_admin_action(['action' => 'rule_save', 'revision' => 1, 'id' => 0, 'name' => 'Page the on-call',
				'enabled'                                                                    => 'yes', 'endpoints' => [7], 'priority' => 50]));
			$insert = current(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_rules')));
			$this->assertSame(['Page the on-call', 50, '[7]'], array_slice($insert[1], 0, 3));
		});
	}

	public function testConfigurationUploadNeedsAGenuineUpload(): void {
		self::alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-upload-' . bin2hex(random_bytes(5)) . '.json';
		file_put_contents($path, '{"version":1,"endpoints":[],"rules":[],"event_log":{}}');

		try {
			$this->assertSame(['version' => 1, 'endpoints' => [], 'rules' => []], alarmmanager_admin_configuration_upload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $file): bool => $file === $path));

			// Rejected: the check fails, PHP reports an upload error, or there is no temporary file at all. With no check
			// supplied PHP's own is_uploaded_file() decides, and a file that did not arrive over HTTP fails it.
			$attempts = [
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], static fn (string $name): bool => false],
				[['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => $path], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK], static fn (string $name): bool => true],
				[['error' => UPLOAD_ERR_OK, 'tmp_name' => $path], null]
			];

			foreach ($attempts as [$file, $verify]) {
				try {
					alarmmanager_admin_configuration_upload($file, $verify);
					$this->fail('A file PHP did not accept as an upload must be rejected.');
				} catch (InvalidArgumentException $error) {
					$this->assertSame('invalid_configuration_upload', $error->getMessage());
				}
			}
		} finally {
			@unlink($path);
		}
	}

	public function testConfigurationFileIsReadWithoutRetiredKeys(): void {
		self::alarmmanager_test_load('includes/admin.php');
		$path = sys_get_temp_dir() . '/alarmmanager-import-' . bin2hex(random_bytes(5)) . '.json';

		try {
			file_put_contents($path, json_encode(['version' => 1, 'endpoints' => [], 'rules' => [], 'device_summaries' => ['offline' => 'x'], 'event_log' => ['x']]));
			$this->assertSame(['version' => 1, 'endpoints' => [], 'rules' => []], alarmmanager_admin_configuration_read($path), 'Keys from older backups are ignored.');

			foreach (['', str_repeat(' ', 1048577)] as $bad) {
				file_put_contents($path, $bad);

				try {
					alarmmanager_admin_configuration_read($path);
					$this->fail('An empty or oversized file must be rejected.');
				} catch (InvalidArgumentException $error) {
					$this->assertSame('invalid_configuration_upload', $error->getMessage());
				}
			}
		} finally {
			@unlink($path);
		}
	}

	public function testSettingsSaveAndInlineTestFailurePreserveSavedConfiguration(): void {
		self::alarmmanager_test_load('includes/admin.php');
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
			$this->assertSame('Configuration saved.', alarmmanager_admin_action(['action' => 'configuration_save', 'revision' => 1, 'configuration_json' => '{"version":1}']));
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
				$this->assertSame('Configuration saved.', alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Teams',
					'enabled'                                                                    => 'yes', 'type' => 'webhook', 'url' => $teams['url'], 'auth_type' => $auth, 'teams_webhook_url' => $url,
					'transport_json'                                                             => json_encode($teams), 'mapping_json' => json_encode($teams['mapping'])]));
			}
			$secret = 'https://hooks.example.test/services/T0/B0/fixture-secret?token=fixture-secret';
			$writes = [];
			$this->assertSame('Configuration saved.', alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Secret',
				'enabled'                                                                    => 'yes', 'type' => 'webhook', 'url' => 'https://visible.example.test/hook', 'auth_type' => 'secret_url', 'secret_url' => $secret,
				'transport_json'                                                             => '{}', 'mapping_json' => '{}']));
			$configuration = implode("\n", array_map(static fn ($write) => json_encode($write[1]), array_filter($writes, static fn ($write) => !str_contains($write[0], 'plugin_alarmmanager_credentials'))));
			$this->assertStringContainsString('secret-url.invalid', $configuration, 'The transport stores only the placeholder URL.');
			$this->assertStringNotContainsString('fixture-secret', $configuration, 'The secret URL never reaches configuration history.');

			foreach ([['teams_webhook_url' => $url], ['secret_url' => $secret]] as $record) {
				$cipher = alarmmanager_encrypt_credential($record, 7, $key);
				$save   = static fn () => alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Secret',
					'enabled'                                                    => 'yes', 'type' => 'webhook', 'url' => 'https://secret-url.invalid', 'auth_type' => 'keep', 'transport_json' => '{}', 'mapping_json' => '{}']);

				if (isset($record['secret_url'])) {
					$this->assertSame('Configuration saved.', $save());
				} else {
					try {
						$save();
						$this->fail('Enabling a secret URL destination requires a saved secret URL.');
					} catch (InvalidArgumentException $error) {
						$this->assertSame('secret_url_missing', $error->getMessage());
					}
				}
			}

			// The Credentials page cannot turn a destination with a visible URL into a secret one.
			$inner = $GLOBALS['alarmmanager_test_query_handler'];

			foreach (['https://visible.example.test/hook' => 'invalid_secret_url_transport', 'https://secret-url.invalid' => null] as $visible => $code) {
				$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'FROM plugin_alarmmanager_transports') ? [['definition' => json_encode(['url' => $visible])]] : $inner($sql);

				try {
					$this->assertSame('Credential saved. Existing values are never displayed.', alarmmanager_admin_action(['action' => 'credential_save', 'id' => 7, 'auth_type' => 'secret_url', 'secret_url' => $secret]));
					$this->assertNull($code, 'A secret URL was saved for ' . $visible);
				} catch (InvalidArgumentException $error) {
					$this->assertSame($code, $error->getMessage());
				}
			}
			$GLOBALS['alarmmanager_test_query_handler'] = $query_handler;
			$GLOBALS['alarmmanager_test_cell_handler']  = $cell_handler;

			$writes = [];

			try {
				alarmmanager_admin_action(['action' => 'endpoint_save', 'revision' => 1, 'id' => 7, 'name' => 'Saved destination',
					'enabled'                          => 'yes', 'type' => 'webhook', 'url' => 'https://example.test/alerts',
					'transport_json'                   => '{}', 'mapping_json' => '{}', 'test_destination' => 'yes']);
				$this->fail('Unavailable ingestion should report the inline test failure.');
			} catch (RuntimeException $error) {
				$this->assertSame('test_after_save_failed', $error->getMessage());
			}
			$this->assertSame('COMMIT', $writes[array_key_last($writes)][0], 'Destination changes commit before attempting the inline test.');
			$this->assertTrue((bool) array_filter($writes, static fn ($write) => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_configuration_history')));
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
	}
}
