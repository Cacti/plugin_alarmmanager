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

/** HTTP destinations may not reach link-local or cloud instance-metadata addresses. */
final class HttpDestinationTest extends AlarmManagerTestCase {
	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('includes/transports.php');
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_http_resolver'], $GLOBALS['alarmmanager_test_query_handler']);
		parent::tearDown();
	}

	public function testBlocksUnspecifiedLinkLocalAndMetadataAddressesOnly(): void {
		foreach (['169.254.169.254', '::ffff:169.254.169.254', '0.0.0.0', '::', 'fe80::1', 'febf::1', 'fd00:ec2::254', '100.100.100.200', '64:ff9b::a9fe:a9fe', 'not-an-address'] as $address) {
			$this->assertTrue(alarmmanager_http_address_blocked($address), $address);
		}

		foreach (['10.0.0.1', '127.0.0.1', '192.168.1.10', '8.8.8.8', '::1', '2001:db8::1', 'fec0::1', 'fd00:ec2::253', '100.100.100.201', '64:ff9b::808:808'] as $address) {
			$this->assertFalse(alarmmanager_http_address_blocked($address), $address);
		}
	}

	public function testPinsANameToTheAddressesItWasCheckedAgainst(): void {
		$GLOBALS['alarmmanager_http_resolver'] = static fn (string $name): array => $name === 'hooks.example.test' ? ['10.0.0.5', '2001:db8::5'] : [];

		$this->assertSame(['hooks.example.test:8443:10.0.0.5,[2001:db8::5]'], alarmmanager_http_destination('https://hooks.example.test:8443/x'));
		$this->assertSame(['hooks.example.test:443:10.0.0.5,[2001:db8::5]'], alarmmanager_http_destination('https://hooks.example.test/x'));
		$this->assertSame([], alarmmanager_http_destination('https://[2001:db8::7]/x'), 'An address literal needs no pin.');
	}

	public function testAnUnresolvedNameIsRetriedRatherThanLeftToAnUncheckedLookup(): void {
		$GLOBALS['alarmmanager_http_resolver']      = static fn (string $name): array => [];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'plugin_alarmmanager_transports') ? [['definition' => json_encode(['url' => 'https://unresolved.example.test/x'])]] : [];
		$event                                      = alarmmanager_validate_event(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true));

		$this->assertSame(['outcome' => 'retry', 'code' => 'http_network_error'], alarmmanager_http_transport($event, ['id' => 9, 'type' => 'restapi', 'timeout_seconds' => 1], 'key'));
	}

	public function testRefusesAZoneScopedAddressLiteral(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('http_destination_blocked');
		alarmmanager_http_destination('https://[fe80::1%25eth0]/x');
	}

	public function testRefusesANameWithAnyMetadataAnswer(): void {
		$GLOBALS['alarmmanager_http_resolver'] = static fn (string $name): array => ['10.0.0.5', '169.254.169.254'];

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('http_destination_blocked');
		alarmmanager_http_destination('https://rebind.example.test/x');
	}

	public function testDefaultResolverReadsTheSystemResolver(): void {
		$pins = alarmmanager_http_destination('https://localhost/x');

		$this->assertCount(1, $pins);
		$this->assertStringStartsWith('localhost:443:', $pins[0]);
		$this->assertStringContainsString('127.0.0.1', $pins[0]);
	}

	public function testDefaultResolverFindsIpv6OnlyHostsEntries(): void {
		// Debian and Ubuntu name ::1 only as ip6-localhost; DNS lookups alone would miss it.
		if (!preg_match('/^::1\s.*\bip6-localhost\b/m', (string) @file_get_contents('/etc/hosts'))) {
			$this->markTestSkipped('/etc/hosts has no IPv6-only ip6-localhost entry.');
		}

		$this->assertSame(['ip6-localhost:443:[::1]'], alarmmanager_http_destination('https://ip6-localhost/x'));
	}

	public function testDeliveryConnectsToThePinnedAddress(): void {
		// A listener that never answers: reaching it ends in a timeout, not a name lookup failure.
		$server = stream_socket_server('tcp://127.0.0.1:0');
		$port   = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);

		$GLOBALS['alarmmanager_http_resolver']      = static fn (string $name): array => $name === 'pinned.invalid' ? ['127.0.0.1'] : [];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'plugin_alarmmanager_transports') ? [['definition' => json_encode(['url' => 'https://pinned.invalid:' . $port . '/x'])]] : [];
		$event                                      = alarmmanager_validate_event(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true));

		try {
			$this->assertSame('http_timeout', alarmmanager_http_transport($event, ['id' => 9, 'type' => 'restapi', 'timeout_seconds' => 1], 'key')['code']);
		} finally {
			fclose($server);
		}
	}

	public function testDeliveryToAMetadataAddressFailsWithoutARequest(): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, 'plugin_alarmmanager_transports') ? [['definition' => json_encode(['url' => 'https://169.254.169.254/latest/meta-data/'])]] : [];
		$event                                      = alarmmanager_validate_event(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true));

		$this->assertSame(['outcome' => 'failure', 'code' => 'http_destination_blocked'], alarmmanager_http_transport($event, ['id' => 9, 'type' => 'restapi', 'timeout_seconds' => 1], 'key'));
	}
}
