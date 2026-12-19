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

describe('Mapping and credential protection', function (): void {
	/**
	 * @return array<string, mixed>
	 */
	$sampleEvent = static fn (): array => json_decode(
		file_get_contents(__DIR__ . '/../../../examples/event.json'),
		true,
		32,
		JSON_THROW_ON_ERROR
	);

	$assertRejects = static function (callable $action): void {
		expect($action)->toThrow(Exception::class);
	};

	it('produces specific admin mapping errors without exposing submitted values', function (): void {
		alarmmanager_test_load('includes/admin.php');

		foreach (['conflicting_mapping' => 'unique destination name', 'unknown_mapping_field' => 'unknown variable', 'invalid_mapping_template' => 'Combined text', 'mapping_required' => 'required message value', 'invalid_event_log' => 'Cacti log or an external file', 'invalid_event_log_path' => 'absolute file path'] as $code => $expected) {
			expect(alarmmanager_admin_error_message(new InvalidArgumentException($code)))->toContain($expected);
		}
		expect(alarmmanager_admin_error_message(new JsonException('sensitive value')))->toContain('JSON');
		expect(alarmmanager_admin_error_message(new RuntimeException('sensitive value')))->not->toContain('sensitive value');
	});

	it('maps payloads for API and recovery', function () use ($sampleEvent): void {
		alarmmanager_test_load('includes/mapping.php');
		alarmmanager_test_load('includes/credentials.php');

		$event             = alarmmanager_validate_event($sampleEvent());
		$event['severity'] = 'critical';
		$mapping           = ['default' => [
		 ['to' => 'hostname', 'source' => 'device.id', 'type' => 'string', 'required' => true],
		 ['to' => 'alarm.level', 'source' => 'alarm.severity', 'values' => ['critical' => 5]],
		 ['to' => 'defaulted', 'source' => 'context.rule_type', 'default' => 'unset'],
		 ['to' => 'nested.enabled', 'constant' => 'false', 'type' => 'boolean'],
		 ['to' => 'nested.count', 'constant' => '42', 'type' => 'integer'],
		 ['to' => 'nested.ratio', 'constant' => '1.25', 'type' => 'number'],
		 ['to' => 'escaped', 'constant' => '"\\ <script>&', 'type' => 'html'],
		 ['to' => 'literal', 'constant' => '"\\ <script>&'],
		 ['to' => 'list', 'source' => 'device.tags']
		], 'recovered' => [['to' => 'status', 'constant' => 'resolved']]];
		$out = alarmmanager_map_payload($mapping, $event);
		expect($out->hostname)->toBe((string) $event['device']['id']);
		$mapping2 = ['default' => [['to' => 'host', 'source' => 'device.id']]];
		expect(alarmmanager_map_payload($mapping2, $event)->host)->toBe($event['device']['id']);
		expect($out->nested->enabled)->toBeFalse();
		expect($out->nested->count)->toBe(42);
		expect($out->nested->ratio)->toBe(1.25);
		expect($out->defaulted)->toBe('unset');
		expect($out->alarm->level)->toBe(5);
		expect(json_decode(json_encode($out))->literal)->toBe('"\\ <script>&');
		expect($out->escaped)->not->toContain('<script>');
		expect($out->list)->toBeArray();
		$event['transition'] = 'recovered';
		expect(alarmmanager_map_payload($mapping, $event)->status)->toBe('resolved');
		expect(json_encode(alarmmanager_map_payload([], $event)))->toBe('{}');
	});

	it('encodes event values for HTML targets while keeping template markup', function () use ($sampleEvent): void {
		alarmmanager_test_load('includes/mapping.php');
		$event                          = alarmmanager_validate_event($sampleEvent());
		$event['device']['description'] = '<a href="https://attacker.invalid/login">Click</a><img src=x onerror=1>';
		$attack                         = $event['device']['description'];
		$escaped                        = htmlspecialchars($attack, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$mapping                        = ['default' => [
			['to' => 'subject', 'source' => 'device.description'],
			['to' => 'body', 'template' => '<b>Device</b> {{device.description}}<br>'],
			['to' => 'note', 'source' => 'device.description'],
			['to' => 'fixed', 'constant' => '<i>admin text</i>']
		]];

		$plain = alarmmanager_map_payload($mapping, $event);
		expect($plain->body)->toBe('<b>Device</b> ' . $attack . '<br>');

		$html = alarmmanager_map_payload($mapping, $event, [], ['body']);
		expect($html->body)->toBe('<b>Device</b> ' . $escaped . '<br>');
		expect($html->subject)->toBe($attack);
		expect($html->note)->toBe($attack);
		expect($html->fixed)->toBe('<i>admin text</i>');

		$from_source = alarmmanager_map_payload(['default' => [['to' => 'body', 'source' => 'device.description']]], $event, [], ['body']);
		expect($from_source->body)->toBe($escaped);

		$event['context']['rule_name'] = 'R&D';
		$valued                        = ['default' => [['to' => 'body', 'source' => 'context.rule_name', 'values' => ['R&D' => '<b>Research</b>']]]];
		expect(alarmmanager_map_payload($valued, $event, [], ['body'])->body)->toBe('<b>Research</b>');

		$mapping['default'][1]['type'] = 'html';
		expect(alarmmanager_map_payload($mapping, $event, [], ['body'])->body)->toBe(htmlspecialchars('<b>Device</b> ' . $attack . '<br>', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
	});

	it('combines whitelisted variables with text', function () use ($sampleEvent, $assertRejects): void {
		alarmmanager_test_load('includes/mapping.php');
		$event    = alarmmanager_validate_event($sampleEvent());
		$template = 'Device {{device.id}} with description {{ device.description }} went down at {{event.occurred_at}}';
		$mapping  = ['default' => [['to' => 'summary', 'template' => $template, 'required' => true]]];
		expect(alarmmanager_map_payload($mapping, $event)->summary)->toBe('Device 42 with description Sample router went down at ' . $event['occurred_at']);
		$event['device']['description'] = '<script>"\\ & {{device.id}}';
		$mapping['default'][0]['type']  = 'html';
		expect(alarmmanager_map_payload($mapping, $event)->summary)->toBe(htmlspecialchars('Device 42 with description ' . $event['device']['description'] . ' went down at ' . $event['occurred_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		expect(alarmmanager_map_payload(['default' => [['to' => 'literal', 'constant' => '{{device.id}}']]], $event)->literal)->toBe('{{device.id}}');
		expect(alarmmanager_map_payload(['recovered' => [['to' => 'summary', 'template' => 'Ticket {{integration.id}}']]], ['transition' => 'recovered'], ['id' => 'CASE-42'])->summary)->toBe('Ticket CASE-42');
		$missing = ['default' => [['to' => 'summary', 'template' => 'Metric {{context.metric}}']]];
		expect(alarmmanager_map_payload($missing, $event)->summary)->toBeNull();
		$missing['default'][0]['default'] = 'Metric unavailable';
		expect(alarmmanager_map_payload($missing, $event)->summary)->toBe('Metric unavailable');
		unset($missing['default'][0]['default']);
		$missing['default'][0]['required'] = true;
		$assertRejects(fn () => alarmmanager_map_payload($missing, $event));
		$assertRejects(fn () => alarmmanager_map_payload(['default' => [['to' => 'a', 'template' => '{{device.tags}}']]], $event));

		foreach ([null, '{{device.password}}', '{{device.id}', '{{}}', str_repeat('x', 16385)] as $bad) {
			$assertRejects(fn () => alarmmanager_mapping_validate(['default' => [['to' => 'a', 'template' => $bad]]]));
		}

		foreach (['source' => 'device.id', 'constant' => 'literal'] as $key => $value) {
			$assertRejects(fn () => alarmmanager_mapping_validate(['default' => [['to' => 'a', 'template' => '{{device.id}}', $key => $value]]]));
		}
	});

	it('rejects invalid mappings and conversions', function () use ($sampleEvent, $assertRejects): void {
		alarmmanager_test_load('includes/mapping.php');
		alarmmanager_test_load('includes/credentials.php');

		foreach ([
			['to' => 'a', 'source' => 'device.id', 'constant' => 1],
			['to' => 'a', 'source' => 'device.password'],
			['to' => 'a', 'source' => null],
			['to' => 'a.0', 'source' => 'device.id'],
			['to' => 'a', 'constant' => 1, 'type' => 'eval']
		] as $bad) {
			$assertRejects(fn () => alarmmanager_mapping_validate(['default' => [$bad]]));
		}
		$assertRejects(fn () => alarmmanager_mapping_validate(['default' => [['to' => 'a', 'constant' => 1], ['to' => 'a.b', 'constant' => 2]]]));
		$assertRejects(fn () => alarmmanager_mapping_validate(['default' => [['to' => 'a', 'constant' => 1], ['to' => 'a', 'constant' => 2]]]));
		$assertRejects(fn () => alarmmanager_map_payload(['default' => [['to' => 'a', 'source' => 'context.rule_type', 'required' => true]]], alarmmanager_validate_event($sampleEvent())));

		foreach (['integer' => '1.5', 'number' => 'INF', 'boolean' => 'truthy'] as $type => $value) {
			$assertRejects(fn () => alarmmanager_mapping_convert($value, $type));
		}
	});

	it('protects credential ciphertext against tampering and key mismatch', function () use ($assertRejects): void {
		alarmmanager_test_load('includes/mapping.php');
		alarmmanager_test_load('includes/credentials.php');

		$key       = random_bytes(32);
		$record    = ['headers' => ['Authorization' => 'Bearer fixture-token']];
		$encrypted = alarmmanager_encrypt_credential($record, 1, $key);
		expect(alarmmanager_decrypt_credential($encrypted, 1, $key))->toBe($record);
		expect(alarmmanager_encrypt_credential($record, 1, $key))->not->toBe($encrypted);
		expect($encrypted)->not->toContain('fixture-token');
		$assertRejects(fn () => alarmmanager_decrypt_credential($encrypted, 2, $key));
		$assertRejects(fn () => alarmmanager_decrypt_credential($encrypted, 1, random_bytes(32)));
		$assertRejects(fn () => alarmmanager_decrypt_credential($encrypted, 1, ''));

		foreach (['am2:' . substr($encrypted, 4), $encrypted . ' ', 'am1:!!', 'am1:' . base64_encode(str_repeat('x', 27))] as $bad) {
			$assertRejects(fn () => alarmmanager_decrypt_credential($bad, 1, $key));
		}
		$binary = base64_decode(substr($encrypted, 4), true);

		foreach ([0, 12, 28] as $position) {
			$tampered            = $binary;
			$tampered[$position] = chr(ord($tampered[$position]) ^ 1);
			$assertRejects(fn () => alarmmanager_decrypt_credential('am1:' . base64_encode($tampered), 1, $key));
		}
	});

	it('rejects invalid credential records', function () use ($assertRejects): void {
		alarmmanager_test_load('includes/mapping.php');
		alarmmanager_test_load('includes/credentials.php');

		$key = random_bytes(32);

		foreach ([['headers' => ['Authorization' => "x\r\ny"]], ['headers' => ['Host' => 'evil']], ['headers' => ['X-Test' => 'a', 'x-test' => 'b']], ['basic' => ['username' => 'a:b', 'password' => 'c']]] as $bad) {
			$assertRejects(fn () => alarmmanager_encrypt_credential($bad, 1, $key));
		}
	});

	it('builds validated credentials from authentication fields', function () use ($assertRejects): void {
		alarmmanager_test_load('includes/admin.php');
		expect(alarmmanager_admin_credential(['headers' => '{}', 'bearer_token' => '', 'basic_username' => '', 'basic_password' => '']))->toBeNull();
		expect(alarmmanager_admin_credential(['bearer_token' => 'fixture-token']))->toBe(['headers' => ['Authorization' => 'Bearer fixture-token']]);
		expect(alarmmanager_admin_credential(['headers' => '{"X-API-Key":"fixture-key"}', 'basic_username' => 'fixture-user', 'basic_password' => 'fixture-password']))->toBe(['headers' => ['X-API-Key' => 'fixture-key'], 'basic' => ['username' => 'fixture-user', 'password' => 'fixture-password']]);

		expect(alarmmanager_admin_credential(['auth_type' => 'none', 'bearer_token' => 'ignored']))->toBeNull();
		expect(alarmmanager_admin_credential(['auth_type' => 'keep', 'basic_password' => 'ignored']))->toBeNull();
		expect(alarmmanager_admin_credential(['auth_type' => 'bearer', 'bearer_token' => 'selected-token', 'basic_username' => 'ignored']))->toBe(['headers' => ['Authorization' => 'Bearer selected-token']]);
		expect(alarmmanager_admin_credential(['auth_type' => 'basic', 'basic_username' => 'user']))->toBe(['headers' => [], 'basic' => ['username' => 'user', 'password' => '']]);
		expect(alarmmanager_admin_credential(['auth_type' => 'headers', 'headers' => '{"X-API-Key":"key"}', 'bearer_token' => 'ignored']))->toBe(['headers' => ['X-API-Key' => 'key']]);

		foreach ([
			['bearer_token' => "bad\r\ntoken"],
			['bearer_token' => ['invalid']],
			['auth_type' => 'invalid'],
			['auth_type' => ['bearer']],
			['auth_type' => 'bearer'],
			['auth_type' => 'basic', 'basic_password' => 'password'],
			['auth_type' => 'headers', 'headers' => '{}'],
			['bearer_token' => 'token', 'basic_username' => 'user', 'basic_password' => 'password'],
			['bearer_token' => 'token', 'headers' => '{"authorization":"other"}']
		] as $input) {
			$assertRejects(fn () => alarmmanager_admin_credential($input));
		}

		// Creating an endpoint defers credentials: a preset draft picks the
		// provider's authentication type and attaches the secret record later.
		expect(alarmmanager_admin_credential(['auth_type' => 'bearer'], true))->toBeNull();
		expect(alarmmanager_admin_credential(['auth_type' => 'basic', 'basic_username' => '', 'basic_password' => ''], true))->toBeNull();
		expect(alarmmanager_admin_credential(['auth_type' => 'headers', 'headers' => '{}'], true))->toBeNull();
		expect(alarmmanager_admin_credential(['auth_type' => 'bearer', 'bearer_token' => 'draft-token'], true))->toBe(['headers' => ['Authorization' => 'Bearer draft-token']]);
		expect(alarmmanager_admin_credential(['auth_type' => 'basic', 'basic_username' => 'user'], true))->toBe(['headers' => [], 'basic' => ['username' => 'user', 'password' => '']]);

		// Replacement and every other auth type still reject an unfilled record.
		$assertRejects(fn () => alarmmanager_admin_credential(['auth_type' => 'bearer'], false));
		$assertRejects(fn () => alarmmanager_admin_credential(['auth_type' => 'basic', 'basic_password' => 'password'], true));
		$assertRejects(fn () => alarmmanager_admin_credential(['auth_type' => 'invalid'], true));
	});

	it('excludes DELETE from HTTP alarm methods', function (): void {
		alarmmanager_test_load('includes/routing.php');

		foreach (['POST', 'PUT', 'PATCH'] as $method) {
			expect(alarmmanager_transport_configuration('restapi', ['url' => 'https://example.test/alarms', 'method' => $method])['method'])->toBe($method);
		}
		expect(static fn () => alarmmanager_transport_configuration('webhook', ['url' => 'https://example.test/alarms', 'method' => 'DELETE']))->toThrow(InvalidArgumentException::class, 'invalid_transport_method');
	});
});
