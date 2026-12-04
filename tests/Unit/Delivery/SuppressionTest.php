<?php
// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Each reason a matched alarm is recorded without being sent, and the row
 * locks routing takes on the way to that decision.
 */
final class SuppressionTest extends AlarmManagerTestCase {
	private const NOW    = '2026-10-26 21:00:00.000000';
	private const STREAM = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var array<int, string> */
	private array $queries = [];

	/** @var array<int, array{string, array<mixed>}> */
	private array $writes = [];

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('includes/processor.php');
		$this->queries = [];
		$this->writes  = [];
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_route_cache']);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function event(string $transition = 'raised'): array {
		$event               = json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$event['transition'] = $transition;

		return $event;
	}

	/**
	 * @param array<string, mixed> $event
	 */
	private function fingerprint(array $event): string {
		return hash('sha256', json_encode([$event['transition'], $event['summary'], $event['details'], $event['device']['id'], $event['device']['hostname']], JSON_THROW_ON_ERROR));
	}

	/**
	 * Route one event under one rule that sends to destination 9.
	 *
	 * @param array<string, mixed> $event
	 * @param array<string, mixed> $rule    rule definition, before validation
	 * @param array<string, mixed> $fixture acknowledged, endpoint (snapshot row or null), live (enabled now), previous (ledger row)
	 *
	 * @return string the decision recorded for the destination
	 */
	private function route(array $event, array $rule = [], array $fixture = []): string {
		$fixture += ['acknowledged' => 0, 'endpoint' => ['id' => 9, 'enabled' => 1], 'live' => 1, 'previous' => ['episode_id' => '', 'fingerprint' => str_repeat('0', 64), 'queued_at' => '1970-01-01 00:00:00']];

		$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'UTC_TIMESTAMP') ? self::NOW : 1;
		$GLOBALS['alarmmanager_test_query_handler'] = function ($sql) use ($fixture) {
			$this->queries[] = $sql;

			return str_contains($sql, 'notification_state') ? [$fixture['previous']] : [['enabled' => $fixture['live']]];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = function ($sql, $params) {
			$this->writes[] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_route_cache'] = [
			'revision'  => 1,
			'rules'     => [['id' => 4, 'enabled' => 1, 'endpoints' => [9], 'stop_processing' => 1, 'policy' => alarmmanager_validate_rule_definition($rule)]],
			'endpoints' => $fixture['endpoint'] === null ? [] : [9 => $fixture['endpoint']]
		];
		$this->queries = [];
		$this->writes  = [];

		alarmmanager_route_event(['id' => 1, 'mode' => 'centralized', 'stream_key' => self::STREAM], $event, ['acknowledged' => $fixture['acknowledged']], 'applied');

		$decisions = array_values(array_filter($this->writes, static fn (array $write): bool => str_contains($write[0], 'plugin_alarmmanager_decisions')));
		$this->assertCount(1, $decisions);
		$this->assertSame([1, 4, 9, 1], [$decisions[0][1][0], $decisions[0][1][1], $decisions[0][1][2], $decisions[0][1][4]]);

		return $decisions[0][1][3];
	}

	private function locked(string $table): bool {
		return (bool) array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, $table) && str_contains($sql, 'FOR UPDATE'));
	}

	private function deliveries(): int {
		return count(array_filter($this->writes, static fn (array $write): bool => str_contains($write[0], 'INSERT INTO plugin_alarmmanager_deliveries')));
	}

	public function testAnUnsuppressedAlarmIsQueuedAndRecordedInTheLedger(): void {
		$event = $this->event();

		$this->assertSame('queued', $this->route($event));
		$this->assertSame(1, $this->deliveries());

		$ledger = array_values(array_filter($this->writes, static fn (array $write): bool => str_contains($write[0], 'ON DUPLICATE KEY UPDATE episode_id = VALUES(episode_id)')));
		$this->assertSame([self::STREAM, 9, $event['episode_id'], $this->fingerprint($event), self::NOW], $ledger[0][1]);
	}

	public function testADestinationMissingOrDisabledInTheSnapshotIsNotLocked(): void {
		$this->assertSame('endpoint_disabled', $this->route($this->event(), [], ['endpoint' => null]));
		$this->assertFalse($this->locked('plugin_alarmmanager_endpoints'));

		$this->assertSame('endpoint_disabled', $this->route($this->event(), [], ['endpoint' => ['id' => 9, 'enabled' => 0]]));
		$this->assertFalse($this->locked('plugin_alarmmanager_endpoints'));
		$this->assertSame(0, $this->deliveries());
	}

	public function testAnAlarmItsSourceSuppressedIsNotSent(): void {
		$event                                 = $this->event();
		$event['context']['source_suppressed'] = true;

		$this->assertSame('source_suppressed', $this->route($event));
		$this->assertFalse($this->locked('plugin_alarmmanager_endpoints'));
	}

	public function testAMaintenanceWindowWithholdsTheNotification(): void {
		$window = ['timezone' => 'UTC', 'days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59'];

		$this->assertSame('maintenance', $this->route($this->event(), ['maintenance_schedule' => $window]));
		$this->assertFalse($this->locked('notification_state'));
		$this->assertSame(0, $this->deliveries());
	}

	public function testAcknowledgmentPausesEverythingButRecoveryAndOccurrence(): void {
		$this->assertSame('acknowledged', $this->route($this->event(), [], ['acknowledged' => 1]));
		$this->assertFalse($this->locked('plugin_alarmmanager_endpoints'), 'An acknowledged alarm is decided before the live destination row is locked.');
		$this->assertSame('acknowledged', $this->route($this->event(), [], ['acknowledged' => 1, 'live' => 0]), 'Acknowledgment is recorded ahead of a destination disabled since the snapshot.');
		$this->assertSame('acknowledged', $this->route($this->event('reminder'), [], ['acknowledged' => 1]));
		$this->assertSame('queued', $this->route($this->event('recovered'), [], ['acknowledged' => 1]));
		$this->assertSame('queued', $this->route($this->event('occurrence'), [], ['acknowledged' => 1]));
		$this->assertSame('queued', $this->route($this->event(), ['suppress_acknowledged' => false], ['acknowledged' => 1]));
	}

	public function testADestinationDisabledAfterTheSnapshotIsCaughtBeforeTheLedgerIsLocked(): void {
		$this->assertSame('endpoint_disabled', $this->route($this->event(), [], ['live' => 0]));
		$this->assertTrue($this->locked('plugin_alarmmanager_endpoints'));
		$this->assertFalse($this->locked('notification_state'));
	}

	public function testCooldownAppliesWithinOneEpisode(): void {
		$event    = $this->event();
		$previous = ['episode_id' => $event['episode_id'], 'fingerprint' => str_repeat('f', 64), 'queued_at' => '2026-10-26 20:59:30'];

		$this->assertSame('cooldown', $this->route($event, ['cooldown_seconds' => 60], ['previous' => $previous]));
		$this->assertSame(0, $this->deliveries());
		$this->assertSame('queued', $this->route($event, ['cooldown_seconds' => 30], ['previous' => $previous]), 'The window is over once its last second has passed.');
		$this->assertSame('queued', $this->route($event, ['cooldown_seconds' => 60], ['previous' => ['episode_id' => 'earlier-outage'] + $previous]));
	}

	public function testAnIdenticalNotificationIsSuppressedAcrossEpisodes(): void {
		$event    = $this->event();
		$previous = ['episode_id' => 'earlier-outage', 'fingerprint' => $this->fingerprint($event), 'queued_at' => '2026-10-26 20:59:30'];

		$this->assertSame('duplicate', $this->route($event, ['duplicate_seconds' => 60], ['previous' => $previous]));
		$this->assertSame('queued', $this->route($event, ['duplicate_seconds' => 30], ['previous' => $previous]));
		$this->assertSame('queued', $this->route($event, ['duplicate_seconds' => 60], ['previous' => ['fingerprint' => str_repeat('f', 64)] + $previous]));
	}

	public function testCooldownWinsOverDuplicate(): void {
		$event    = $this->event();
		$previous = ['episode_id' => $event['episode_id'], 'fingerprint' => $this->fingerprint($event), 'queued_at' => '2026-10-26 20:59:30'];

		$this->assertSame('cooldown', $this->route($event, ['cooldown_seconds' => 60, 'duplicate_seconds' => 60], ['previous' => $previous]));
	}

	public function testRecoveryIsSentInsideEveryWindowAndStillLocksTheLedger(): void {
		$event    = $this->event('recovered');
		$previous = ['episode_id' => $event['episode_id'], 'fingerprint' => $this->fingerprint($event), 'queued_at' => '2026-10-26 20:59:59'];

		$this->assertSame('queued', $this->route($event, ['cooldown_seconds' => 3600, 'duplicate_seconds' => 3600], ['previous' => $previous]));
		$this->assertTrue($this->locked('notification_state'));
		$this->assertSame(1, $this->deliveries());
	}

	public function testSuppressorsRunInTheDocumentedOrder(): void {
		$this->assertSame(
			['EndpointDisabled', 'SourceSuppressed', 'MaintenanceWindow', 'Acknowledged', 'EndpointDisabledNow', 'Cooldown', 'Duplicate'],
			array_map(static fn (AlarmManager\Suppressor $suppressor): string => substr($suppressor::class, strlen('AlarmManager\\')), alarmmanager_suppressors())
		);
	}
}
