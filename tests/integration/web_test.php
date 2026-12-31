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

describe('Web', function (): void {
	/**
	 * Expect the action to throw, mirroring the original rejection fixture.
	 */
	$wreject = static function (callable $action, string $label): void {
		expect(static function () use ($action): void {
			$action();
		})->toThrow(Exception::class);
	};

	/**
	 * Switch the acting web user.
	 */
	$wuser = static function (int $user): void {
		$_SESSION = ['sess_user_id' => $user];
	};

	/**
	 * Issue one admin action through the POST/CSRF web fixture surface.
	 */
	$waction = static function (array $input): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = ['__csrf_magic' => 'fixture-valid'];

		return alarmmanager_admin_action($input);
	};

	/**
	 * Web scoping, admin actions, replay, Cacti policy unions and producer administration.
	 */
	it('enforces web scoping, admin actions and producer administration', function () use ($wreject, $wuser, $waction): void {
		requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the web lane.');
		}

		// Loading the pinned Cacti source below redefines cacti_log(), which this phpunit
		// process already holds from the integration bootstrap doubles. The web lane runs
		// through fixtures/web_bootstrap.php (the cli-server fixture) instead of this file.
		if (function_exists('cacti_log')) {
			$this->markTestSkipped('Web fixtures need a process without preloaded helper doubles; see fixtures/web_bootstrap.php.');
		}

		// web_auth.php and web_view.php probe these Cacti CSRF fixtures with function_exists().
		if (!function_exists('csrf_check')) {
			function csrf_check($fatal = true) {
				return ($_POST['__csrf_magic'] ?? '') === 'fixture-valid';
			}
		}

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'fixture-valid';
			}
		}

		alarmmanager_test_load('tests/fixtures/cacti_web_functions.php');
		alarmmanager_test_load('tests/fixtures/web_schema.php');
		alarmmanager_test_load('setup.php');
		alarmmanager_test_load('includes/ingestion.php');
		alarmmanager_test_load('includes/processor.php');
		alarmmanager_test_load('includes/queue.php');
		alarmmanager_test_load('includes/admin_view.php');
		$GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$database                        = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$GLOBALS['alarmmanager_test_db']->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
		$GLOBALS['alarmmanager_test_db']->exec("USE `$database`");

		try {
			alarmmanager_test_web_schema($GLOBALS['alarmmanager_test_db']);
			expect(plugin_alarmmanager_install())->toBeTrue();
			alarmmanager_test_web_grants($GLOBALS['alarmmanager_test_db']);
			$wuser(1);
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'credentials');
			$html = ob_get_clean();
			expect($html)->toContain('No REST API or webhook endpoints have been saved.');
			expect($html)->toContain('href="alarmmanager_admin.php?section=endpoints">Create endpoint</a>');
			$wuser(1);
			$create = ['action' => 'endpoint_save', 'revision' => 0, 'name' => 'Automatic endpoint', 'type' => 'restapi', 'url' => 'https://example.test/alarms', 'mapping_json' => '{}', 'transport_json' => '{}'];
			$waction($create);
			$created     = alarmmanager_admin_configuration();
			$endpoint_id = $created['configuration']['endpoints'][0]['id'];
			expect($endpoint_id)->toBeGreaterThan(0);
			expect($created['configuration']['endpoints'][0]['max_concurrency'])->toBe(1);
			$waction(['action' => 'rule_save', 'revision' => $created['revision'], 'name' => 'Automatic rule', 'endpoints' => [$endpoint_id], 'enabled' => 'yes', 'rule_fields' => 'yes', 'filter_severities' => 'yes', 'match_severities' => ['major'], 'suppress_acknowledged' => 'yes', 'cooldown_seconds' => '60']);
			$created = alarmmanager_admin_configuration();
			expect($created['configuration']['rules'][0]['id'])->toBeGreaterThan(0);
			expect($created['configuration']['rules'][0]['policy']['match'])->toBe(['severities' => ['major']]);
			expect($created['configuration']['rules'][0]['policy']['cooldown_seconds'])->toBe(60);
			ob_start();
			alarmmanager_admin_markup($created, 'rules');
			$rules_html = ob_get_clean();
			expect($rules_html)->toContain('Create a rule');
			expect($rules_html)->toContain('Visible (#42)');
			expect($rules_html)->not->toContain('name="policy_json"');
			expect($rules_html)->not->toContain('section=profiles');
			expect($rules_html)->toContain('name="endpoints[]"');
			expect($created['configuration']['rules'][0]['endpoints'])->toBe([$endpoint_id]);
			$create['id']       = $endpoint_id;
			$create['revision'] = $created['revision'];
			$create['name']     = 'Edited endpoint';
			$waction($create);
			$created = alarmmanager_admin_configuration();
			expect($created['configuration']['endpoints'])->toHaveCount(1);
			expect($created['configuration']['endpoints'][0]['id'])->toBe($endpoint_id);
			$create['id']       = 2147483647;
			$create['revision'] = $created['revision'];
			$wreject(fn () => $waction($create), 'A posted arbitrary ID cannot create a record');
			$routes                         = json_decode(file_get_contents(__DIR__ . '/../fixtures/routing.json'), true);
			$routes['endpoints'][0]['name'] = '<img src=x onerror=window.ALARM_BAD=1>';
			alarmmanager_apply_configuration($routes);
			$direct    = alarmmanager_admin_configuration();
			$edit_rule = ['action' => 'rule_save', 'id' => 1, 'revision' => $direct['revision'], 'name' => 'All events', 'enabled' => 'yes', 'endpoints' => [1, 2], 'stop' => 'yes', 'rule_fields' => 'yes', 'suppress_acknowledged' => 'yes'];
			$waction(array_replace($edit_rule, ['endpoints' => [1]]));
			$direct                = alarmmanager_admin_configuration();
			$edit_rule['revision'] = $direct['revision'];
			$waction($edit_rule);
			$direct = alarmmanager_admin_configuration();
			expect($direct['configuration']['rules'][0]['endpoints'])->toBe([1, 2]);
			$wreject(fn () => $waction(array_replace($edit_rule, ['revision' => $direct['revision'], 'endpoints' => [2147483647]])), 'Unknown integration cannot be selected');
			$event                 = json_decode(file_get_contents(__DIR__ . '/../../examples/event.json'), true);
			$event['collector_id'] = 2;

			for ($i = 1; $i <= 400; $i++) {
				$sample                 = $event;
				$sample['event_id']     = 'web:' . $i;
				$sample['alarm_key']    = 'web:' . $i;
				$sample['source']       = 'fixture';
				$sample['device']['id'] = $i <= 250 ? 42 : 43;
				$sample['summary']      = $i === 1 ? 'Visible <img src=x onerror=window.ALARM_BAD=1>' : ($i <= 250 ? 'Visible' : 'HIDDEN_FORBIDDEN_MARKER');
				$response               = alarmmanager_submit(['contract_version' => 1, 'status' => 'unhandled', 'mode' => 'centralized', 'event' => $sample]);

				if ($response['status'] !== 'accepted') {
					throw new RuntimeException('Seed ingestion failed');
				}
			}

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			$sample              = $event;
			$sample['event_id']  = 'web:global';
			$sample['alarm_key'] = 'web:global';
			$sample['source']    = 'fixture';
			unset($sample['device']);
			alarmmanager_submit(['contract_version' => 1, 'status' => 'unhandled', 'mode' => 'centralized', 'event' => $sample]);
			alarmmanager_process_job(alarmmanager_claim_processing());
			$sample              = $event;
			$sample['event_id']  = 'web:observe';
			$sample['alarm_key'] = 'web:observe';
			$sample['source']    = 'fixture';
			alarmmanager_transaction(fn () => alarmmanager_persist_event(alarmmanager_validate_event($sample), 'observe', 2));
			alarmmanager_process_job(alarmmanager_claim_processing());
			$filters = alarmmanager_report_filters(['until' => time() + 1]);
			$wuser(2);
			$scope = alarmmanager_web_scope();
			expect($scope['admin'])->toBeFalse();
			// Mirrored remote event — must stay out until collector_id is set; no Record ID when shown.
			$remote_event = [
				'id'                   => 999,
				'event_id'             => 'remote:mirror-999',
				'source'               => 'remote_fixture',
				'source_instance'      => 'remote-node',
				'mode'                 => 'centralized',
				'payload'              => json_encode(['event_id' => 'remote:mirror-999', 'source' => 'remote_fixture', 'severity' => 'warning', 'transition' => 'raised', 'occurred_at' => '2026-10-20 12:00:00', 'summary' => 'Remote mirrored summary', 'device' => ['id' => 42, 'description' => 'Remote router', 'hostname' => 'remote.example']], JSON_THROW_ON_ERROR),
				'collector_id'         => 7,
				'processing_poller_id' => 7,
				'received_at'          => '2026-10-20 12:00:00'
			];
			alarmmanager_db_write('INSERT INTO plugin_alarmmanager_remote_history (poller_id, instance_uuid, entity, entity_id, revision, definition, device_id, source, sequence, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))', [7, str_repeat('c', 32), 'event', 999, 1, json_encode($remote_event, JSON_THROW_ON_ERROR), 42, 'remote_fixture', 1]);
			$started     = microtime(true);
			$queries     = $GLOBALS['alarmmanager_test_queries'];
			$dashboard   = alarmmanager_dashboard_data($scope, $filters);
			$duration    = (microtime(true) - $started) * 1000;
			$query_count = $GLOBALS['alarmmanager_test_queries'] - $queries;
			expect((int) $dashboard['historical']['events']['events'] === 251 && (int) $dashboard['current']['conditions']['active'] === 251)->toBeTrue();
			$buckets = $dashboard['panels']['transitions'];
			$GLOBALS['alarmmanager_test_db']->exec("SET time_zone='+04:00'");
			expect(alarmmanager_dashboard_data($scope, $filters)['panels']['transitions'] === $buckets)->toBeTrue();
			$GLOBALS['alarmmanager_test_db']->exec("SET time_zone='+00:00'");
			expect(!$dashboard['can_admin'] && $dashboard['workers'] === [])->toBeTrue();
			expect(array_sum(array_column($dashboard['panels']['deliveries'], 'count')))->toBe(500);
			$events = alarmmanager_report_list('events', $scope, $filters);
			expect(count($events['rows']) === 50 && $events['more'])->toBeTrue();
			expect(count(array_unique(array_column($events['rows'], 'device_id'))) === 1 && (int) $events['rows'][0]['device_id'] === 42)->toBeTrue();
			expect($events['rows'][0]['device_name'])->toBe('Sample router');
			ob_start();
			alarmmanager_report_table('events', $events, $scope, $filters);
			$event_html = ob_get_clean();
			expect($event_html)->toContain('Device name');
			expect($event_html)->toContain('Sample router');
			expect($event_html)->toContain('<th>Collector Name</th>');
			expect($event_html)->not->toContain('<th>ID</th>');
			expect($event_html)->not->toContain('<th>Collector ID</th>');
			expect($event_html)->not->toContain('remote:mirror-999');
			$remote_filters                 = $filters;
			$remote_filters['collector_id'] = 7;
			$mirrored                       = alarmmanager_report_list('events', $scope, $remote_filters);
			expect(count($mirrored['rows']))->toBeGreaterThan(0);
			$mirror_row = null;

			foreach ($mirrored['rows'] as $candidate) {
				if ($candidate['id'] === null && $candidate['event_id'] === 'remote:mirror-999') {
					$mirror_row = $candidate;

					break;
				}
			}
			expect($mirror_row)->not->toBeNull();
			expect((string) $mirror_row['summary'])->toBe('Remote mirrored summary');
			expect((string) $mirror_row['collector_name'])->toContain('Poller #7');
			expect((string) $mirror_row['integration_status'])->toContain('Remote history');
			ob_start();
			alarmmanager_report_table('events', $mirrored, $scope, $remote_filters);
			$mirror_html = ob_get_clean();
			expect($mirror_html)->not->toContain('event_id=999');
			expect($mirror_html)->not->toContain('<th>ID</th>');
			expect($mirror_html)->not->toContain('<th>Collector ID</th>');
			expect($mirror_html)->toContain('<th>Collector Name</th>');
			expect($mirror_html)->toContain('remote:mirror-999');
			$device_event_id = (int) $events['rows'][0]['id'];
			$device_payload  = alarmmanager_db_row('SELECT payload FROM plugin_alarmmanager_events WHERE id = ?', [$device_event_id])['payload'];

			try {
				alarmmanager_db_write("UPDATE plugin_alarmmanager_events SET payload = JSON_SET(payload, '$.device.description', '') WHERE id = ?", [$device_event_id]);
				expect(alarmmanager_report_list('events', $scope, $filters)['rows'][0]['device_name'])->toBe('router.example.test');
			} finally {
				alarmmanager_db_write('UPDATE plugin_alarmmanager_events SET payload = ? WHERE id = ?', [$device_payload, $device_event_id]);
			}
			$advanced          = $filters;
			$advanced['query'] = json_encode(['version' => 1, 'conditions' => [
				['field' => 'source', 'operator' => '=', 'value' => 'fixture'],
				['join' => 'OR', 'field' => 'device_id', 'operator' => '=', 'value' => '43']
			]], JSON_THROW_ON_ERROR);
			expect((int) alarmmanager_dashboard_data($scope, $advanced)['historical']['events']['events'])->toBe(251);
			expect(array_values(array_unique(array_map('intval', array_column(alarmmanager_report_list('events', $scope, $advanced)['rows'], 'device_id')))))->toBe([42]);
			$advanced['query'] = json_encode(['version' => 1, 'conditions' => [['field' => 'summary', 'operator' => 'contains', 'value' => 'HIDDEN_FORBIDDEN_MARKER']]], JSON_THROW_ON_ERROR);
			expect(alarmmanager_report_list('events', $scope, $advanced)['rows'])->toBe([]);

			foreach (['conditions' => ['acknowledged', '0'], 'deliveries' => ['status', 'pending'], 'attempts' => ['status', 'success'], 'decisions' => ['reason', 'routed'], 'processing' => ['status', 'completed']] as $kind => [$field, $value]) {
				$advanced['query'] = json_encode(['version' => 1, 'conditions' => [['field' => $field, 'operator' => '=', 'value' => $value]]], JSON_THROW_ON_ERROR);
				$report            = alarmmanager_report_list($kind, $scope, $advanced);
				expect(count($report['rows']))->toBeLessThanOrEqual(50);
			}
			$next         = $filters;
			$next['page'] = 2;
			$page2        = alarmmanager_report_list('events', $scope, $next);
			expect(array_intersect(array_column($events['rows'], 'id'), array_column($page2['rows'], 'id')))->toBe([]);

			foreach (['conditions', 'deliveries', 'attempts', 'decisions', 'processing'] as $kind) {
				$report = alarmmanager_report_list($kind, $scope, $filters);
				expect(count($report['rows']) <= 50 && !str_contains(json_encode($report), 'HIDDEN_FORBIDDEN_MARKER'))->toBeTrue();
			}
			$selected             = $filters;
			$selected['event_id'] = (int) $events['rows'][0]['id'];
			expect(alarmmanager_event_detail($scope, $selected)['device']['id'] === 42)->toBeTrue();
			$hidden               = alarmmanager_db_row('SELECT id FROM plugin_alarmmanager_events WHERE device_id=43 LIMIT 1');
			$selected['event_id'] = (int) $hidden['id'];
			expect(alarmmanager_event_detail($scope, $selected))->toBeNull();
			$specific             = $filters;
			$specific['severity'] = 'major';
			expect((int) alarmmanager_dashboard_data($scope, $specific)['historical']['events']['events'])->toBe(251);
			$specific['query'] = json_encode(['version' => 1, 'conditions' => [['field' => 'device_id', 'operator' => '=', 'value' => '43']]]);
			expect(alarmmanager_report_list('events', $scope, $specific)['rows'])->toBe([]);
			$obs         = $filters;
			$obs['mode'] = 'observe';
			expect((int) alarmmanager_dashboard_data($scope, $obs)['historical']['events']['events'])->toBe(251);
			$wreject(fn () => $waction(['action' => 'credential_remove', 'id' => '1']), 'Read-only mutation denied');
			$wuser(3);
			$wreject(fn () => alarmmanager_web_scope(), 'Unassigned realm denied');
			$wuser(1);
			$admin = alarmmanager_web_scope();
			expect($admin['admin'] && (int) alarmmanager_dashboard_data($admin, $filters)['historical']['events']['events'] === 402)->toBeTrue();
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_POST                     = [];
			$wreject(fn () => alarmmanager_admin_action(['action' => 'credential_remove', 'id' => '1']), 'GET mutation denied');
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$wreject(fn () => alarmmanager_admin_action(['action' => 'credential_remove', 'id' => '1']), 'Missing CSRF denied');
			$_POST = ['__csrf_magic' => 'bad'];
			$wreject(fn () => alarmmanager_admin_action(['action' => 'credential_remove', 'id' => '1']), 'Bad CSRF denied');

			foreach ([['range' => '999999'], ['page' => '201'], ['until' => '999999999999'], ['range' => '0'], ['range' => '0', 'tab' => 'dashboard'], ['event_id' => ['42']], ['query' => '{"version":1,"conditions":[{"field":"event_row_id","operator":"=","value":"1"}]}', 'tab' => 'events']] as $bad) {
				$wreject(fn () => alarmmanager_report_filters($bad), 'Invalid filter rejected');
			}
			$state   = alarmmanager_admin_configuration();
			$version = $state['revision'];
			$waction(['action' => 'configuration_save', 'revision' => $version, 'configuration_json' => json_encode($state['configuration'])]);
			$wreject(fn () => $waction(['action' => 'configuration_save', 'revision' => $version, 'configuration_json' => json_encode($state['configuration'])]), 'Stale configuration rejected');
			expect(alarmmanager_admin_configuration()['revision'])->toBe($version + 1);
			$record = ['headers' => ['Authorization' => 'Bearer WEB_SECRET_MARKER']];
			$waction(['action' => 'credential_save', 'id' => '1', 'headers' => json_encode($record['headers'])]);
			expect(alarmmanager_load_credential(1) === $record)->toBeTrue();
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'credentials');
			$html = ob_get_clean();
			expect($html)->not->toContain('No REST API or webhook endpoints have been saved.');
			expect($html)->toContain('name="basic_password"');
			expect(!str_contains($html, 'WEB_SECRET_MARKER') && !str_contains($html, 'am1:'))->toBeTrue();
			ob_start();
			alarmmanager_endpoint_editor($routes['endpoints'][0], $version);
			$html = ob_get_clean();
			expect(str_contains($html, '&lt;img') && !str_contains($html, '<img src=x'))->toBeTrue();
			$routes['endpoints'][0]['transport'] = ['url' => 'https://example.test/alarms', 'credential' => true, 'mapping' => ['default' => [['to' => 'hostname', 'source' => 'device.id']]]];
			alarmmanager_apply_configuration($routes);
			$native                 = ['action' => 'endpoint_save', 'revision' => alarmmanager_admin_configuration()['revision'], 'id' => '1', 'name' => 'Native REST', 'enabled' => 'yes', 'type' => 'restapi', 'url' => 'https://example.test/alarms', 'http_method' => 'POST', 'credential' => 'yes', 'mapping_json' => json_encode(['default' => [['to' => 'host', 'source' => 'device.id']]]), 'transport_json' => '{}'];
			$native['bearer_token'] = 'INLINE_TOKEN_MARKER';
			$native['auth_type']    = 'bearer';
			unset($native['credential']);
			$waction($native);
			$inline = ['headers' => ['Authorization' => 'Bearer INLINE_TOKEN_MARKER']];
			expect(alarmmanager_load_credential(1))->toBe($inline);
			expect(alarmmanager_admin_configuration()['configuration']['endpoints'][0]['transport']['credential'])->toBeTrue();
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_configuration_history WHERE definition LIKE ?', ['%INLINE_TOKEN_MARKER%']))->toBe(0);
			$native['bearer_token'] = '';
			$native['auth_type']    = 'keep';
			$native['revision']     = alarmmanager_admin_configuration()['revision'];
			$native['credential']   = 'yes';
			$waction($native);
			expect(alarmmanager_load_credential(1))->toBe($inline);
			$native['revision']  = alarmmanager_admin_configuration()['revision'];
			$native['auth_type'] = 'none';
			$waction($native);
			expect(alarmmanager_admin_configuration()['configuration']['endpoints'][0]['transport']['credential'])->toBeFalse();
			expect(alarmmanager_load_credential(1))->toBe($inline);
			$revision_before_failure = alarmmanager_admin_configuration()['revision'];
			$native['revision']      = $revision_before_failure;
			$native['bearer_token']  = 'REJECTED_TOKEN_MARKER';
			$native['auth_type']     = 'bearer';
			$key_before_failure      = alarmmanager_secret_key();
			alarmmanager_db_write("UPDATE settings_user SET value = 'broken' WHERE user_id = 0 AND name = 'alarmmanager_key'");
			$wreject(fn () => $waction($native), 'Credential failure rejects endpoint save');
			alarmmanager_db_write('UPDATE settings_user SET value = ? WHERE user_id = 0 AND name = ?', [base64_encode($key_before_failure), 'alarmmanager_key']);
			expect(alarmmanager_admin_configuration()['revision'])->toBe($revision_before_failure);
			expect(alarmmanager_load_credential(1))->toBe($inline);
			$waction(['action' => 'credential_save', 'id' => '1', 'headers' => json_encode($record['headers'])]);
			expect(alarmmanager_admin_configuration()['configuration']['endpoints'][0]['transport']['mapping']['default'][0]['to'])->toBe('host');
			expect(alarmmanager_admin_configuration()['configuration']['endpoints'][0]['max_concurrency'])->toBe(2);
			$before  = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries');
			$preview = $waction(['action' => 'preview', 'id' => '1', 'event_json' => json_encode($event)]);
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET enabled = 0 WHERE id = 1');

			expect(static function () use ($waction, $event): void {
				$waction(['action' => 'test_send', 'id' => '1', 'event_json' => json_encode($event), 'confirmed' => 'yes']);
			})->toThrow(InvalidArgumentException::class, 'test_endpoint_unavailable');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBe($before);
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET enabled = 1 WHERE id = 1');
			expect(str_contains($preview, 'none') && !str_contains($preview, 'WEB_SECRET_MARKER') && (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries') === $before)->toBeTrue();
			$waction(['action' => 'test_send', 'id' => '1', 'event_json' => json_encode($event), 'confirmed' => 'yes']);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBe($before + 1);
			$wreject(fn () => $waction(['action' => 'test_send', 'id' => '1', 'event_json' => json_encode($event)]), 'Test explicit confirmation');
			$claim = alarmmanager_claim_delivery(['restapi']);
			$id    = $claim['id'];
			$key   = $claim['idempotency_key'];
			alarmmanager_finish_delivery($claim, ['outcome' => 'failure', 'code' => 'fixture_failure']);
			$waction(['action' => 'replay', 'queue' => 'delivery', 'id' => $id, 'confirmed' => 'yes']);
			alarmmanager_db_write("UPDATE plugin_alarmmanager_endpoints SET last_claim_at = CASE id WHEN 1 THEN '1970-01-01' ELSE UTC_TIMESTAMP(6) END");
			$reclaimed = alarmmanager_claim_delivery(['restapi']);
			expect($reclaimed && $reclaimed['id'] === $id && $reclaimed['idempotency_key'] === $key)->toBeTrue();
			alarmmanager_finish_delivery($reclaimed, ['outcome' => 'success', 'code' => 'fixture_ok']);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_attempts WHERE delivery_id=?', [$id]))->toBe(2);
			$wreject(fn () => $waction(['action' => 'replay', 'queue' => 'delivery', 'id' => $id, 'confirmed' => 'yes']), 'Completed job cannot replay');
			$job = alarmmanager_db_row('SELECT id FROM plugin_alarmmanager_jobs LIMIT 1');
			alarmmanager_db_write("UPDATE plugin_alarmmanager_jobs SET status='failed', attempts=5 WHERE id=?", [$job['id']]);
			$waction(['action' => 'replay', 'queue' => 'processing', 'id' => $job['id'], 'confirmed' => 'yes']);
			expect((int) db_fetch_cell_prepared('SELECT attempts FROM plugin_alarmmanager_jobs WHERE id=?', [$job['id']]))->toBe(0);
			$condition = alarmmanager_db_row('SELECT stream_key FROM plugin_alarmmanager_states WHERE active=1 LIMIT 1');
			$waction(['action' => 'acknowledge', 'stream_key' => $condition['stream_key'], 'acknowledged' => 'yes']);
			expect((int) db_fetch_cell_prepared('SELECT acknowledged FROM plugin_alarmmanager_states WHERE stream_key=?', [$condition['stream_key']]))->toBe(1);
			ob_start();
			alarmmanager_report_table('conditions', alarmmanager_report_list('conditions', $scope, $filters), ['admin' => true], $filters);
			$conditions_html = ob_get_clean();
			expect($conditions_html)->toContain('value="acknowledge"');
			expect($conditions_html)->toContain('Clear acknowledgment');
			$old = alarmmanager_secret_key();
			$waction(['action' => 'key_rotate', 'confirmed' => 'yes']);
			expect(alarmmanager_secret_key() !== $old && alarmmanager_load_credential(1) === $record)->toBeTrue();
			$waction(['action' => 'credential_remove', 'id' => '1']);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_credentials'))->toBe(0);
			$wuser(1);
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'collectors');
			$collectors_html = ob_get_clean();
			expect($collectors_html)->toContain('no separate synchronization setup is required');
			expect($collectors_html)->not->toContain('sync_peer_');
			expect($collectors_html)->not->toContain('name="ca_pem"');
			$wreject(fn () => $waction(['action' => 'sync_peer_enable', 'id' => '2']), 'Removed provisioning action is refused.');
			// Real Cacti policy generator: default-deny + group grants, deleted/disabled hosts and default-allow exclusions.
			$policy_filters           = $filters;
			$policy_filters['source'] = 'fixture';
			$wuser(2);
			$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO user_auth_group (id,name,enabled) VALUES (1,'Readers','on')");
			$GLOBALS['alarmmanager_test_db']->exec('INSERT INTO user_auth_group_members VALUES (2,1)');
			$GLOBALS['alarmmanager_test_db']->exec('INSERT INTO user_auth_group_perms VALUES (1,3,43)');
			expect((int) alarmmanager_dashboard_data(alarmmanager_web_scope(), $policy_filters)['historical']['events']['events'])->toBe(401);
			$GLOBALS['alarmmanager_test_db']->exec("UPDATE host SET deleted='on' WHERE id=43");
			expect((int) alarmmanager_dashboard_data(alarmmanager_web_scope(), $policy_filters)['historical']['events']['events'])->toBe(251);
			$GLOBALS['alarmmanager_test_db']->exec("UPDATE host SET deleted='' WHERE id=43");
			$GLOBALS['alarmmanager_test_db']->exec("UPDATE user_auth_group SET enabled='' WHERE id=1");
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE user_auth SET policy_hosts=1 WHERE id=2');
			$GLOBALS['alarmmanager_test_db']->exec('DELETE FROM user_auth_perms WHERE user_id=2');
			$GLOBALS['alarmmanager_test_db']->exec('INSERT INTO user_auth_perms VALUES (2,3,43)');
			expect((int) alarmmanager_dashboard_data(alarmmanager_web_scope(), $policy_filters)['historical']['events']['events'])->toBe(251);
			$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO settings_user VALUES (2,'hide_disabled','on')");
			$GLOBALS['alarmmanager_test_db']->exec("UPDATE host SET disabled='on' WHERE id=42");
			expect((int) alarmmanager_dashboard_data(alarmmanager_web_scope(), $policy_filters)['historical']['events']['events'])->toBe(0);
			[$where, $params] = alarmmanager_report_where($scope, $filters);
			$plan             = alarmmanager_db_rows("EXPLAIN SELECT e.id FROM plugin_alarmmanager_events AS e WHERE $where ORDER BY e.id DESC LIMIT 51", $params);
			$measure          = ['events' => 402, 'reader_visible_events' => 251, 'dashboard_queries' => $query_count, 'dashboard_ms' => round($duration, 3), 'php_peak_bytes' => memory_get_peak_usage(true), 'list_explain' => $plan, 'database' => db_fetch_cell_prepared('SELECT VERSION()')];

			if (getenv('ALARMMANAGER_WEB_MEASUREMENT')) {
				file_put_contents(getenv('ALARMMANAGER_WEB_MEASUREMENT'), json_encode($measure, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
			}
			$deadline_start = hrtime(true);
			$wreject(fn () => alarmmanager_report_rows('SELECT SLEEP(10)'), 'Per-statement report timeout');
			expect((hrtime(true) - $deadline_start) / 1e9 < 9 && str_contains($GLOBALS['database_last_error'] ?? '', '1969'))->toBeTrue();
			$wuser(2);
			$wreject(fn () => $waction(['action' => 'credential_save', 'id' => 1]), 'reader credential save denied');
			$wuser(1);
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = ['__csrf_magic' => 'invalid'];
			$wreject(fn () => alarmmanager_admin_action(['action' => 'credential_save', 'id' => 1]), 'credential invalid CSRF denied');
			$producer = ['action' => 'producer_save', 'source' => 'thold', 'scope' => 'default', 'resource_id' => 0, 'producer_revision' => 0, 'mode' => 'centralized', 'endpoints' => [1, 2], 'channels' => ['email']];
			$wreject(fn () => $waction($producer + ['migration_confirmed' => 'yes']), 'Retired source-specific policy action is rejected');
			expect(AlarmManagerProducerBridge::configuration('thold', 42))->not->toHaveKey('mode');
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'endpoints');
			$html = ob_get_clean();
			expect(str_contains($html, 'Integrations and mappings') && str_contains($html, 'endpoint_save') && str_contains($html, '__csrf_magic'))->toBeTrue();
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'rules');
			$source_html = ob_get_clean();
			expect($source_html)->toContain('<option value="fixture"');
			expect($source_html)->toContain('<option value="remote_test"');
			expect($source_html)->not->toContain('data-list-editor="sources"');
			$endpoint_count   = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_endpoints');
			$credential_count = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_credentials');
			$templates        = alarmmanager_integration_templates();

			foreach ($templates as $template) {
				$transport = $template['transport'];
				$mapping   = $transport['mapping'];
				unset($transport['mapping']);
				$waction(['action' => 'endpoint_save', 'revision' => alarmmanager_admin_configuration()['revision'], 'name' => $template['name'], 'type' => $template['type'], 'url' => $transport['url'] ?? '', 'http_method' => 'POST', 'auth_type' => 'none', 'transport_json' => json_encode($transport), 'mapping_json' => json_encode($mapping)]);
			}
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_endpoints'))->toBe($endpoint_count + count($templates));
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_endpoints WHERE id > ? AND enabled = 0', [$endpoint_count]))->toBe(count($templates));
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_credentials'))->toBe($credential_count);

			$definition = db_fetch_row_prepared('SELECT t.definition FROM plugin_alarmmanager_transports AS t INNER JOIN plugin_alarmmanager_endpoints AS e ON e.id = t.endpoint_id WHERE e.name = ?', ['ServiceNow incidents']);
			expect($definition)->toBeArray();
			$stored = alarmmanager_transport_configuration('webhook', json_decode($definition['definition'], true, 8, JSON_THROW_ON_ERROR));
			expect($stored['transition_overrides']['recovered']['method'])->toBe('PATCH');
			expect($stored['transition_overrides']['recovered']['url'])->toContain('{{integration.id}}');
			$deletable = (int) db_fetch_cell_prepared('SELECT id FROM plugin_alarmmanager_endpoints WHERE name = ?', ['Slack message']);
			alarmmanager_save_credential($deletable, ['headers' => ['Authorization' => 'Bearer deletion-fixture']]);
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET enabled = 1 WHERE id = ?', [$deletable]);
			$delete = ['action' => 'endpoint_delete', 'id' => $deletable, 'revision' => alarmmanager_admin_configuration()['revision']];
			$wreject(fn () => $waction($delete), 'Deletion requires explicit confirmation');
			$stale = $delete + ['confirmed' => 'yes'];
			$stale['revision']--;
			$wreject(fn () => $waction($stale), 'Stale delete rejected');
			$delete['confirmed'] = 'yes';
			expect($waction($delete))->toBe('Endpoint deleted.');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_endpoints WHERE id = ?', [$deletable]))->toBe(0);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_transports WHERE endpoint_id = ?', [$deletable]))->toBe(0);
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_credentials WHERE endpoint_id = ?', [$deletable]))->toBe(0);
			expect(array_column(alarmmanager_admin_configuration()['configuration']['endpoints'], 'id'))->not->toContain($deletable);
			$wreject(fn () => $waction(['action' => 'endpoint_delete', 'id' => 1, 'revision' => alarmmanager_admin_configuration()['revision'], 'confirmed' => 'yes']), 'Enabled referenced endpoints cannot be deleted');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBeGreaterThan(0);
			alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET enabled = 0 WHERE id = 1');

			expect(static function () use ($waction): void {
				$waction(['action' => 'endpoint_delete', 'id' => 1, 'revision' => alarmmanager_admin_configuration()['revision'], 'confirmed' => 'yes']);
			})->toThrow(InvalidArgumentException::class, 'endpoint_in_rule');
			$history_id = (int) db_fetch_cell_prepared('SELECT id FROM plugin_alarmmanager_endpoints WHERE name = ?', ['PagerDuty Events v2']);
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_deliveries (event_row_id, endpoint_id, stream_key, sequence, priority, status, available_at, created_at, updated_at, idempotency_key) SELECT event_row_id, ?, stream_key, sequence, priority, 'completed', available_at, created_at, updated_at, idempotency_key FROM plugin_alarmmanager_deliveries LIMIT 1", [$history_id]);
			alarmmanager_db_write("UPDATE plugin_alarmmanager_deliveries SET status = 'pending' WHERE endpoint_id = ?", [$history_id]);

			expect(static function () use ($waction, $history_id): void {
				$waction(['action' => 'endpoint_delete', 'id' => $history_id, 'revision' => alarmmanager_admin_configuration()['revision'], 'confirmed' => 'yes']);
			})->toThrow(InvalidArgumentException::class, 'endpoint_has_active_deliveries');
			alarmmanager_db_write("UPDATE plugin_alarmmanager_deliveries SET status = 'failed' WHERE endpoint_id = ?", [$history_id]);
			expect($waction(['action' => 'endpoint_delete', 'id' => $history_id, 'revision' => alarmmanager_admin_configuration()['revision'], 'confirmed' => 'yes']))->toBe('Endpoint deleted.');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE endpoint_id = ?', [$history_id]))->toBe(1);
			$report = alarmmanager_report_list('deliveries', $admin, alarmmanager_report_filters(['tab' => 'deliveries', 'query' => json_encode(['version' => 1, 'conditions' => [['field' => 'endpoint_id', 'operator' => '=', 'value' => (string) $history_id]]]), 'until' => time() + 60]));
			expect(array_column($report['rows'], 'endpoint'))->toContain('Deleted endpoint #' . $history_id);
			$deleted_delivery = (int) db_fetch_cell_prepared('SELECT id FROM plugin_alarmmanager_deliveries WHERE endpoint_id = ?', [$history_id]);
			$wreject(fn () => alarmmanager_admin_replay('delivery', $deleted_delivery), 'Deleted endpoint history cannot be requeued');
			$waction(['action' => 'queue_pause']);
			expect(alarmmanager_notifications_paused())->toBeTrue();
			expect(alarmmanager_claim_delivery(['restapi', 'webhook']))->toBeNull();
			$sample['event_id']  = 'web:paused-ingestion';
			$sample['alarm_key'] = 'web:paused-ingestion';
			$sample['sequence']  = 1;
			expect(alarmmanager_submit(['contract_version' => 1, 'status' => 'unhandled', 'mode' => 'centralized', 'event' => $sample])['status'])->toBe('accepted');
			$processing = alarmmanager_claim_processing();
			expect($processing)->not->toBeNull();
			alarmmanager_process_job($processing);
			expect(alarmmanager_dashboard_data($admin, $filters)['notifications_paused'])->toBeTrue();
			ob_start();
			alarmmanager_admin_markup(alarmmanager_admin_configuration(), 'queue');
			$queue_html = ob_get_clean();
			expect($queue_html)->toContain('Resume delivery');
			expect($queue_html)->toContain('Waiting messages (first 100)');
			$wreject(fn () => $waction(['action' => 'queue_clear']), 'Clearing requires confirmation');
			$wuser(2);

			foreach (['queue_pause', 'queue_resume', 'queue_clear'] as $action) {
				$wreject(fn () => $waction(['action' => $action, 'confirmed' => 'yes']), 'Readers cannot control the queue');
			}
			$wuser(1);
			$_POST = [];
			$wreject(fn () => alarmmanager_admin_action(['action' => 'queue_resume']), 'Queue actions require CSRF');
			$waction(['action' => 'queue_resume']);
			expect(alarmmanager_notifications_paused())->toBeFalse();
			$running = alarmmanager_claim_delivery(['restapi', 'webhook']);
			expect($running)->not->toBeNull();
			$before = alarmmanager_db_rows('SELECT id, status FROM plugin_alarmmanager_deliveries ORDER BY id');
			$waction(['action' => 'queue_clear', 'confirmed' => 'yes']);
			expect(alarmmanager_db_rows('SELECT id FROM plugin_alarmmanager_deliveries'))->toHaveCount(count($before));

			foreach ($before as $row) {
				$after = alarmmanager_db_row('SELECT status, last_error FROM plugin_alarmmanager_deliveries WHERE id = ?', [$row['id']]);
				expect($after['status'])->toBe($row['status'] === 'pending' ? 'failed' : $row['status']);

				if ($row['status'] === 'pending') {
					expect($after['last_error'])->toBe('queue_cleared');
				}
			}
			$state = alarmmanager_admin_configuration();
			$test  = ['action' => 'endpoint_save', 'revision' => $state['revision'], 'name' => 'Inline current destination', 'type' => 'webhook', 'url' => 'https://example.test/current-form', 'transport_json' => '{}', 'mapping_json' => '{"default":[{"to":"text","constant":"CURRENT_FORM_VALUE"}]}', 'test_destination' => 'yes'];
			$wreject(fn () => $waction($test), 'Testing a disabled draft must not save it or queue delivery');
			expect(alarmmanager_admin_configuration()['revision'])->toBe($state['revision']);
			$before          = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries');
			$test['enabled'] = 'yes';
			$result          = $waction($test);
			expect($result)->toContain('Destination saved. Test queued for delivery workers; event row ');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBe($before + 1);
			$endpoint  = alarmmanager_db_row('SELECT id, type FROM plugin_alarmmanager_endpoints WHERE name = ?', ['Inline current destination']);
			$transport = alarmmanager_endpoint_transport($endpoint);
			expect($transport['url'])->toBe('https://example.test/current-form');
			expect($transport['mapping']['default'][0]['constant'])->toBe('CURRENT_FORM_VALUE');
			$wreject(fn () => $waction($test), 'Stale form must not queue a second test');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'))->toBe($before + 1);
		} finally {
			if ($GLOBALS['alarmmanager_test_db']->inTransaction()) {
				$GLOBALS['alarmmanager_test_db']->rollBack();
			}
			$GLOBALS['alarmmanager_test_db']->exec("DROP DATABASE `$database`");
		}
	});

	/**
	 * The dashboard pages and their POST actions, over HTTP through the disposable web fixture.
	 */
	it('serves the dashboard, its filters and its POST actions', function (): void {
		requireAlarmManagerTestDb();
		alarmmanager_test_load('includes/web_view.php');
		$cacti = (string) getenv('ALARMMANAGER_CACTI_ROOT');

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1' || !is_file($cacti . '/include/vendor/csrf/csrf-magic.php')) {
			$this->markTestSkipped('The web fixture needs ALARMMANAGER_TEST_ALLOW_CREATE=1 and ALARMMANAGER_CACTI_ROOT set to a Cacti 1.2.x tree.');
		}

		$fixtures = dirname(__DIR__) . '/fixtures';
		$root     = sys_get_temp_dir() . '/alarmmanager-web-' . bin2hex(random_bytes(6));
		$log      = ['file', '/dev/null', 'w'];
		$env      = getenv() + ['ALARMMANAGER_TEST_WEB' => '1'];
		$server   = null;

		$env['ALARMMANAGER_WEB_ROOT'] = $root;

		try {
			$seed = proc_open([PHP_BINARY, $fixtures . '/web_seed.php'], [1 => $log, 2 => $log], $pipes, null, $env);
			expect(proc_close($seed))->toBe(0);

			$socket = stream_socket_server('tcp://127.0.0.1:0');
			$host   = stream_socket_get_name($socket, false);
			fclose($socket);
			$server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', $host, '-t', $root, $fixtures . '/web_router.php'], [1 => $log, 2 => ['file', $root . '/server.log', 'w']], $pipes, null, $env);

			for ($attempt = 0; $attempt < 50 && !str_contains((string) file_get_contents($root . '/server.log'), 'started'); $attempt++) {
				usleep(100000);
			}

			$cookie  = '';
			$request = static function (string $path, ?array $post = null) use ($host, &$cookie): array {
				$http = ['ignore_errors' => true, 'follow_location' => 0, 'header' => 'Cookie: ' . $cookie . "\r\n"];

				if ($post !== null) {
					$http['method'] = 'POST';
					$http['header'] .= 'Content-Type: application/x-www-form-urlencoded';
					$http['content'] = http_build_query($post);
				}
				$stream  = fopen('http://127.0.0.1' . strrchr($host, ':') . $path, 'r', false, stream_context_create(['http' => $http]));
				$body    = stream_get_contents($stream);
				$headers = implode("\n", stream_get_meta_data($stream)['wrapper_data']);
				fclose($stream);

				if (preg_match('/^Set-Cookie: ([^;]+)/mi', $headers, $match)) {
					$cookie = $match[1];
				}

				return ['status' => (int) explode(' ', $headers)[1], 'headers' => $headers, 'body' => $body];
			};
			$page  = '/plugins/alarmmanager/alarmmanager.php';
			$login = static function (int $user) use ($request, &$cookie): void {
				$cookie = '';
				$request('/__fixture/login?user=' . $user);
			};
			$token = static function (string $html): string {
				preg_match('/data-csrf="([^"]+)"/', $html, $match);

				return html_entity_decode($match[1] ?? '', ENT_QUOTES);
			};
			$cards = static function (string $html): array {
				preg_match_all('/<section[^>]* data-card="([a-z]+)"/', $html, $match);

				return $match[1];
			};

			$login(1);
			$dashboard = $request($page);
			$html      = $dashboard['body'];
			expect($dashboard['status'])->toBe(200);
			expect($dashboard['headers'])->toContain('no-store');
			expect($cards($html))->toBe(array_keys(alarmmanager_dashboard_card_meta()));
			expect($html)->toContain('class="ccToolbar"');

			// Card styles before the plugin's own, and the card library before the adapter that uses it.
			foreach ([['/cards.css', '/card-widgets.css'], ['/card-widgets.css', '/dashboard.css'], ['/js/cards.js', '/js/dashboard_cards.js']] as [$first, $second]) {
				expect(strpos($html, $first))->not->toBeFalse()->toBeLessThan(strpos($html, $second));
			}

			// A card refreshed with other filters leaves the ones the dashboard stored in the session alone.
			$request($page . '?tab=dashboard&range=3600');
			$post = $request($page, ['action' => 'dashboard_card', 'card' => 'severity', 'expanded' => '0', 'tab' => 'dashboard', 'range' => '86400', '__csrf_magic' => $token($html)]);
			$card = json_decode($post['body'], true);
			expect($post['status'])->toBe(200);
			expect($post['headers'])->toContain('no-store')->toContain('application/json');
			expect($card['card'])->toBe('severity');
			expect($cards($card['html']))->toBe(['severity']);
			expect($card['csrf'])->not->toBe('');
			$html = $request($page . '?tab=dashboard')['body'];
			expect($html)->toContain('<option value="3600" selected>')->not->toContain('alarmmanagerSearch');

			// The saved layout and interval come back; a card that is not shown can be added.
			$layout = ['order' => ['queues', 'overview'], 'expanded' => ['queues' => true]];
			$saved  = json_decode($request($page, ['action' => 'dashboard_layout', 'layout' => json_encode($layout), '__csrf_magic' => $token($html)])['body'], true);
			expect($saved['ok'] ?? $saved)->toBeTrue();
			$saved = json_decode($request($page, ['action' => 'dashboard_refresh', 'refresh' => '60', '__csrf_magic' => $token($html)])['body'], true);
			expect($saved['ok'] ?? $saved)->toBeTrue();
			$html = $request($page)['body'];
			expect($cards($html))->toBe(['queues', 'overview']);
			expect($html)->toContain('data-refresh-seconds="60"')->toContain('<option value="60" selected>')->toContain('<option value="severity">');

			// Refusals: a bad token, an unknown card, another action and another method.
			expect(json_decode($request($page, ['action' => 'dashboard_layout', 'layout' => '{"order":[]}', '__csrf_magic' => 'invalid'])['body'], true))->toHaveKey('error');
			expect(json_decode($request($page, ['action' => 'dashboard_card', 'card' => 'nosuchcard', '__csrf_magic' => $token($html)])['body'], true))->toHaveKey('error');
			expect($cards($request($page)['body']))->toBe(['queues', 'overview']);

			foreach (['', 'dashboard_data', 'credential_remove'] as $action) {
				expect($request($page, ['action' => $action, '__csrf_magic' => $token($html)])['status'])->toBe(403);
			}

			// The documented statistics endpoint still answers a GET.
			expect(json_decode($request($page . '?action=dashboard_data')['body'], true))->toHaveKeys(['filters', 'panels', 'workers']);

			// Both reports render their search, and each remembers its own: a collector search stays on Events only.
			foreach (['events', 'conditions'] as $tab) {
				$report = $request($page . '?tab=' . $tab . '&clear=1');
				expect($report['status'])->toBe(200);
				expect($report['body'])->toContain('<section class="alarmmanagerSearch"')->not->toContain('dashboard_cards.js');
			}
			$collector = json_encode(['version' => 1, 'conditions' => [['field' => 'collector_id', 'operator' => '=', 'value' => '7']]]);
			$request($page . '?tab=events&query=' . rawurlencode($collector));
			expect($request($page . '?tab=events')['body'])->toContain('hidden>' . htmlspecialchars($collector, ENT_QUOTES) . '</textarea>');
			expect($request($page . '?tab=conditions')['body'])->toContain('<textarea name="query" maxlength="8192" hidden></textarea>');

			// Deleting a rule removes it and returns to the Alarm Rules section, not to Destinations.
			$admin = '/plugins/alarmmanager/alarmmanager_admin.php';
			$db    = alarmmanager_test_connect();
			$db->exec('USE `' . trim((string) file_get_contents($root . '/database.txt')) . '`');
			$rules    = 'SELECT id FROM plugin_alarmmanager_rules ORDER BY id';
			$ids      = $db->query($rules)->fetchAll(PDO::FETCH_COLUMN);
			$revision = $db->query('SELECT config_revision FROM plugin_alarmmanager_schema')->fetchColumn();
			$deleted  = $request($admin, ['action' => 'rule_delete', 'id' => $ids[0], 'revision' => $revision, 'confirmed' => 'yes', '__csrf_magic' => $token($html)]);
			expect($deleted['status'])->toBe(302);
			expect($deleted['headers'])->toContain('alarmmanager_admin.php?section=rules');
			expect($db->query($rules)->fetchAll(PDO::FETCH_COLUMN))->toBe(array_slice($ids, 1));

			// A reader sees no worker card and cannot ask for one; a user without the realm gets nothing.
			$login(2);
			$html = $request($page)['body'];
			expect($cards($html))->toBe(array_values(array_diff(array_keys(alarmmanager_dashboard_card_meta()), ['workers'])));
			expect($html)->not->toContain('HIDDEN_FORBIDDEN_MARKER')->not->toContain('workers');
			expect(json_decode($request($page, ['action' => 'dashboard_card', 'card' => 'workers', '__csrf_magic' => $token($html)])['body'], true))->toHaveKey('error');
			$login(3);
			$denied = $request($page, ['action' => 'dashboard_card', 'card' => 'severity']);
			expect($denied['status'])->toBe(403);
			expect(json_decode($denied['body'], true))->toHaveKey('error');
			expect($request($page)['status'])->toBe(403);
		} finally {
			if (is_resource($server)) {
				proc_terminate($server);
				proc_close($server);
			}

			if (is_file($root . '/database.txt')) {
				alarmmanager_test_connect()->exec('DROP DATABASE IF EXISTS `' . trim(file_get_contents($root . '/database.txt')) . '`');
			}

			if (is_dir($root)) {
				foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
					$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
				}
				rmdir($root);
			}
		}
	});
})->group('db');
