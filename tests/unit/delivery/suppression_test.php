<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Each reason a matched alarm is recorded without being sent, and the row
 * locks routing takes on the way to that decision.
 */
describe('Alarm suppression', function (): void {
	$now     = '2026-10-26 21:00:00.000000';
	$stream  = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	$queries = [];
	$writes  = [];

	beforeEach(function () use (&$queries, &$writes): void {
		alarmmanager_test_load('includes/processor.php');
		$queries = [];
		$writes  = [];
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_route_cache']);
	});

	/**
	 * @return array<string, mixed>
	 */
	$event = static function (string $transition = 'raised'): array {
		$payload               = json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$payload['transition'] = $transition;

		return $payload;
	};

	/**
	 * @param array<string, mixed> $payload
	 */
	$fingerprint = static function (array $payload): string {
		return hash('sha256', json_encode([$payload['transition'], $payload['summary'], $payload['details'], $payload['device']['id'], $payload['device']['hostname']], JSON_THROW_ON_ERROR));
	};

	/**
	 * Route one event under one rule that sends to destination 9.
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $rule    rule definition, before validation
	 * @param array<string, mixed> $fixture acknowledged, endpoint (snapshot row or null), live (enabled now), previous (ledger row)
	 *
	 * @return string the decision recorded for the destination
	 */
	$route = static function (array $payload, array $rule = [], array $fixture = []) use ($now, $stream, &$queries, &$writes): string {
		$fixture += ['acknowledged' => 0, 'endpoint' => ['id' => 9, 'enabled' => 1], 'live' => 1, 'previous' => ['episode_id' => '', 'fingerprint' => str_repeat('0', 64), 'queued_at' => '1970-01-01 00:00:00']];

		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'UTC_TIMESTAMP') ? $now : 1;
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($fixture, &$queries) {
			$queries[] = $sql;

			return str_contains($sql, 'notification_state') ? [$fixture['previous']] : [['enabled' => $fixture['live']]];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_route_cache'] = [
			'revision'  => 1,
			'rules'     => [['id' => 4, 'enabled' => 1, 'endpoints' => [9], 'stop_processing' => 1, 'policy' => alarmmanager_validate_rule_definition($rule)]],
			'endpoints' => $fixture['endpoint'] === null ? [] : [9 => $fixture['endpoint']]
		];
		$queries = [];
		$writes  = [];

		alarmmanager_route_event(['id' => 1, 'mode' => 'centralized', 'stream_key' => $stream], $payload, ['acknowledged' => $fixture['acknowledged']], 'applied');

		$decisions = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'plugin_alarmmanager_decisions')));
		expect($decisions)->toHaveCount(1);
		expect([$decisions[0][1][0], $decisions[0][1][1], $decisions[0][1][2], $decisions[0][1][4]])->toBe([1, 4, 9, 1]);

		return $decisions[0][1][3];
	};

	$locked = static function (string $table) use (&$queries): bool {
		return (bool) array_filter($queries, static fn (string $sql): bool => str_contains($sql, $table) && str_contains($sql, 'FOR UPDATE'));
	};

	$deliveries = static function () use (&$writes): int {
		return count(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_deliveries')));
	};

	it('queues an unsuppressed alarm and records it in the ledger', function () use ($now, $stream, &$writes, $event, $fingerprint, $route, $deliveries): void {
		$payload = $event();

		expect($route($payload))->toBe('queued');
		expect($deliveries())->toBe(1);

		$ledger = array_values(array_filter($writes, static fn (array $write): bool => str_contains($write[0], 'ON DUPLICATE KEY UPDATE episode_id = VALUES(episode_id)')));
		expect($ledger[0][1])->toBe([$stream, 9, $payload['episode_id'], $fingerprint($payload), $now]);
	});

	it('does not lock a destination missing or disabled in the snapshot', function () use ($event, $route, $locked, $deliveries): void {
		expect($route($event(), [], ['endpoint' => null]))->toBe('endpoint_disabled');
		expect($locked('plugin_alarmmanager_endpoints'))->toBeFalse();

		expect($route($event(), [], ['endpoint' => ['id' => 9, 'enabled' => 0]]))->toBe('endpoint_disabled');
		expect($locked('plugin_alarmmanager_endpoints'))->toBeFalse();
		expect($deliveries())->toBe(0);
	});

	it('does not send an alarm suppressed by its source', function () use ($event, $route, $locked): void {
		$payload                                 = $event();
		$payload['context']['source_suppressed'] = true;

		expect($route($payload))->toBe('source_suppressed');
		expect($locked('plugin_alarmmanager_endpoints'))->toBeFalse();
	});

	it('withholds notification during a maintenance window', function () use ($event, $route, $locked, $deliveries): void {
		$window = ['timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59'];

		expect($route($event(), ['maintenance_schedule' => $window]))->toBe('maintenance');
		expect($locked('notification_state'))->toBeFalse();
		expect($deliveries())->toBe(0);
	});

	it('pauses everything on acknowledgment except recovery and occurrence', function () use ($event, $route, $locked): void {
		expect($route($event(), [], ['acknowledged' => 1]))->toBe('acknowledged');
		expect($locked('plugin_alarmmanager_endpoints'))->toBeFalse();
		expect($route($event(), [], ['acknowledged' => 1, 'live' => 0]))->toBe('acknowledged');
		expect($route($event('reminder'), [], ['acknowledged' => 1]))->toBe('acknowledged');
		expect($route($event('recovered'), [], ['acknowledged' => 1]))->toBe('queued');
		expect($route($event('occurrence'), [], ['acknowledged' => 1]))->toBe('queued');
		expect($route($event(), ['suppress_acknowledged' => false], ['acknowledged' => 1]))->toBe('queued');
	});

	it('catches a destination disabled after the snapshot before locking the ledger', function () use ($event, $route, $locked): void {
		expect($route($event(), [], ['live' => 0]))->toBe('endpoint_disabled');
		expect($locked('plugin_alarmmanager_endpoints'))->toBeTrue();
		expect($locked('notification_state'))->toBeFalse();
	});

	it('applies cooldown within one episode', function () use ($event, $route, $deliveries): void {
		$payload  = $event();
		$previous = ['episode_id' => $payload['episode_id'], 'fingerprint' => str_repeat('f', 64), 'queued_at' => '2026-10-26 20:59:30'];

		expect($route($payload, ['cooldown_seconds' => 60], ['previous' => $previous]))->toBe('cooldown');
		expect($deliveries())->toBe(0);
		expect($route($payload, ['cooldown_seconds' => 30], ['previous' => $previous]))->toBe('queued');
		expect($route($payload, ['cooldown_seconds' => 60], ['previous' => ['episode_id' => 'earlier-outage'] + $previous]))->toBe('queued');
	});

	it('suppresses an identical notification across episodes', function () use ($event, $fingerprint, $route): void {
		$payload  = $event();
		$previous = ['episode_id' => 'earlier-outage', 'fingerprint' => $fingerprint($payload), 'queued_at' => '2026-10-26 20:59:30'];

		expect($route($payload, ['duplicate_seconds' => 60], ['previous' => $previous]))->toBe('duplicate');
		expect($route($payload, ['duplicate_seconds' => 30], ['previous' => $previous]))->toBe('queued');
		expect($route($payload, ['duplicate_seconds' => 60], ['previous' => ['fingerprint' => str_repeat('f', 64)] + $previous]))->toBe('queued');
	});

	it('prefers cooldown over duplicate', function () use ($event, $fingerprint, $route): void {
		$payload  = $event();
		$previous = ['episode_id' => $payload['episode_id'], 'fingerprint' => $fingerprint($payload), 'queued_at' => '2026-10-26 20:59:30'];

		expect($route($payload, ['cooldown_seconds' => 60, 'duplicate_seconds' => 60], ['previous' => $previous]))->toBe('cooldown');
	});

	it('sends recovery inside every window and still locks the ledger', function () use ($event, $fingerprint, $route, $locked, $deliveries): void {
		$payload  = $event('recovered');
		$previous = ['episode_id' => $payload['episode_id'], 'fingerprint' => $fingerprint($payload), 'queued_at' => '2026-10-26 20:59:59'];

		expect($route($payload, ['cooldown_seconds' => 3600, 'duplicate_seconds' => 3600], ['previous' => $previous]))->toBe('queued');
		expect($locked('notification_state'))->toBeTrue();
		expect($deliveries())->toBe(1);
	});

	it('runs suppressors in the documented order', function (): void {
		expect(
			array_map(static fn (AlarmManager\Suppressor $suppressor): string => substr($suppressor::class, strlen('AlarmManager\\')), alarmmanager_suppressors())
		)->toBe(['EndpointDisabled', 'SourceSuppressed', 'MaintenanceWindow', 'Acknowledged', 'EndpointDisabledNow', 'Cooldown', 'Duplicate']);
	});
});
