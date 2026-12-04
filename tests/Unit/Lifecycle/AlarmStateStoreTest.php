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

/**
 * Condition state and episode history as alarmmanager_process_job() and the
 * acknowledge action write them.
 */
final class AlarmStateStoreTest extends AlarmManagerTestCase {
	private const STREAM = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	/** @var array<int, array{string, array<mixed>}> */
	private array $writes = [];

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('includes/processor.php');
		$this->writes                                 = [];
		$GLOBALS['alarmmanager_route_cache']          = ['revision' => 1, 'rules' => [], 'endpoints' => []];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => str_contains($sql, 'UTC_TIMESTAMP') ? '2026-10-26 21:00:00.000000' : (str_contains($sql, 'in_transaction') ? 0 : 1);
		$GLOBALS['alarmmanager_test_execute_handler'] = function ($sql, $params) {
			$this->writes[] = [$sql, $params];

			return true;
		};
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_route_cache']);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function event(string $transition, int $sequence): array {
		$event               = json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$event['transition'] = $transition;
		$event['sequence']   = $sequence;

		return $event;
	}

	/**
	 * Process one leased job for the event.
	 *
	 * @param array<string, mixed> $event
	 * @param array<string, mixed> $state   the stream's state before the event
	 * @param string               $episode status of the event's episode row once the raise has inserted it
	 */
	private function process(array $event, array $state, string $episode = 'active'): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($event, $state, $episode) {
			return match (true) {
				str_contains($sql, 'FROM plugin_alarmmanager_jobs')     => [['id' => 5, 'event_row_id' => 9]],
				str_contains($sql, 'FROM plugin_alarmmanager_events')   => [['id' => 9, 'payload' => json_encode($event), 'stream_key' => self::STREAM, 'mode' => 'centralized']],
				str_contains($sql, 'FROM plugin_alarmmanager_states')   => [$state],
				str_contains($sql, 'FROM plugin_alarmmanager_episodes') => [['status' => $episode]],
				default                                                 => []
			};
		};

		$this->assertTrue(alarmmanager_process_job(['id' => 5, 'lease_token' => 'fixture']));
	}

	/**
	 * @return array<int, array<mixed>> parameters of every write whose statement contains the fragment
	 */
	private function written(string $fragment): array {
		return array_values(array_map(static fn (array $write): array => $write[1], array_filter($this->writes, static fn (array $write): bool => str_contains($write[0], $fragment))));
	}

	public function testARaiseOpensItsEpisodeSupersedesTheOthersAndSavesTheState(): void {
		$event = $this->event('raised', 1);
		$this->process($event, ['episode_id' => '', 'last_sequence' => 0, 'active' => 0, 'acknowledged' => 0, 'severity' => 'info', 'summary' => '']);

		$this->assertSame([[self::STREAM]], $this->written('INSERT INTO plugin_alarmmanager_states'));
		$this->assertSame([[self::STREAM, $event['episode_id'], '2026-10-13 03:00:00.000000']], $this->written('INSERT INTO plugin_alarmmanager_episodes'));
		$this->assertSame([['2026-10-13 03:00:00.000000', self::STREAM, $event['episode_id']]], $this->written("SET status = 'superseded'"));
		$this->assertSame([[$event['episode_id'], 1, 1, 0, 'major', $event['summary'], 9, self::STREAM]], $this->written('UPDATE plugin_alarmmanager_states SET episode_id'));
		$this->assertSame('no_route', $this->written('plugin_alarmmanager_decisions')[0][3]);
	}

	public function testALateRaiseDoesNotReopenAnEpisodeThatEnded(): void {
		$this->process($this->event('raised', 1), ['episode_id' => '', 'last_sequence' => 0, 'active' => 0, 'acknowledged' => 0, 'severity' => 'info', 'summary' => ''], 'recovered');

		$this->assertSame([], $this->written("SET status = 'superseded'"));
		$this->assertSame([], $this->written('UPDATE plugin_alarmmanager_states SET episode_id'));
		$this->assertSame('closed_episode', $this->written('plugin_alarmmanager_decisions')[0][3]);
	}

	public function testARecoveryEndsTheEpisodeAndClearsTheCondition(): void {
		$event = $this->event('recovered', 2);
		$this->process($event, ['episode_id' => $event['episode_id'], 'last_sequence' => 1, 'active' => 1, 'acknowledged' => 1, 'severity' => 'major', 'summary' => 'Sample device down']);

		$this->assertSame([['2026-10-13 03:00:00.000000', self::STREAM, $event['episode_id']]], $this->written("SET status = 'recovered'"));
		$this->assertSame([], $this->written('INSERT INTO plugin_alarmmanager_episodes'));
		$this->assertSame([[$event['episode_id'], 2, 0, 1, 'major', $event['summary'], 9, self::STREAM]], $this->written('UPDATE plugin_alarmmanager_states SET episode_id'));
	}

	public function testAcknowledgmentIsWrittenForAValidStreamOnly(): void {
		alarmmanager_acknowledge(self::STREAM, true);
		alarmmanager_acknowledge(self::STREAM, false);
		$this->assertSame([[1, self::STREAM], [0, self::STREAM]], $this->written('SET acknowledged = ?'));

		$this->expectExceptionMessage('invalid_stream');
		alarmmanager_acknowledge('not-a-stream', true);
	}
}
