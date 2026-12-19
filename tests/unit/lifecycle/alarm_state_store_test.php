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
describe('Alarm state store', function (): void {
	$stream = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	$writes = [];

	beforeEach(function () use (&$writes): void {
		alarmmanager_test_load('includes/processor.php');
		$writes                                       = [];
		$GLOBALS['alarmmanager_route_cache']          = ['revision' => 1, 'rules' => [], 'endpoints' => []];
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => str_contains($sql, 'UTC_TIMESTAMP') ? '2026-10-26 21:00:00.000000' : (str_contains($sql, 'in_transaction') ? 0 : 1);
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
			$writes[] = [$sql, $params];

			return true;
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_route_cache']);
	});

	/**
	 * @return array<string, mixed>
	 */
	$event = static function (string $transition, int $sequence): array {
		$payload               = json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true, 32, JSON_THROW_ON_ERROR);
		$payload['transition'] = $transition;
		$payload['sequence']   = $sequence;

		return $payload;
	};

	/**
	 * Process one leased job for the event.
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $state   the stream's state before the event
	 * @param string               $episode status of the event's episode row once the raise has inserted it
	 */
	$process = static function (array $payload, array $state, string $episode = 'active') use ($stream): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) use ($payload, $state, $episode, $stream) {
			return match (true) {
				str_contains($sql, 'FROM plugin_alarmmanager_jobs')     => [['id' => 5, 'event_row_id' => 9]],
				str_contains($sql, 'FROM plugin_alarmmanager_events')   => [['id' => 9, 'payload' => json_encode($payload), 'stream_key' => $stream, 'mode' => 'centralized']],
				str_contains($sql, 'FROM plugin_alarmmanager_states')   => [$state],
				str_contains($sql, 'FROM plugin_alarmmanager_episodes') => [['status' => $episode]],
				default                                                 => []
			};
		};

		expect(alarmmanager_process_job(['id' => 5, 'lease_token' => 'fixture']))->toBeTrue();
	};

	/**
	 * @return array<int, array<mixed>> parameters of every write whose statement contains the fragment
	 */
	$written = static function (string $fragment) use (&$writes): array {
		return array_values(array_map(static fn (array $write): array => $write[1], array_filter($writes, static fn (array $write): bool => str_contains($write[0], $fragment))));
	};

	it('opens an episode on raise, supersedes others, and saves state', function () use ($stream, $event, $process, $written): void {
		$payload = $event('raised', 1);
		$process($payload, ['episode_id' => '', 'last_sequence' => 0, 'active' => 0, 'acknowledged' => 0, 'severity' => 'info', 'summary' => '']);

		expect($written('INSERT INTO plugin_alarmmanager_states'))->toBe([[$stream]]);
		expect($written('INSERT INTO plugin_alarmmanager_episodes'))->toBe([[$stream, $payload['episode_id'], '2026-10-13 03:00:00.000000']]);
		expect($written("SET status = 'superseded'"))->toBe([['2026-10-13 03:00:00.000000', $stream, $payload['episode_id']]]);
		expect($written('UPDATE plugin_alarmmanager_states SET episode_id'))->toBe([[$payload['episode_id'], 1, 1, 0, 'major', $payload['summary'], 9, $stream]]);
		expect($written('plugin_alarmmanager_decisions')[0][3])->toBe('no_route');
	});

	it('does not reopen an episode that ended on a late raise', function () use ($event, $process, $written): void {
		$process($event('raised', 1), ['episode_id' => '', 'last_sequence' => 0, 'active' => 0, 'acknowledged' => 0, 'severity' => 'info', 'summary' => ''], 'recovered');

		expect($written("SET status = 'superseded'"))->toBe([]);
		expect($written('UPDATE plugin_alarmmanager_states SET episode_id'))->toBe([]);
		expect($written('plugin_alarmmanager_decisions')[0][3])->toBe('closed_episode');
	});

	it('ends the episode and clears the condition on recovery', function () use ($stream, $event, $process, $written): void {
		$payload = $event('recovered', 2);
		$process($payload, ['episode_id' => $payload['episode_id'], 'last_sequence' => 1, 'active' => 1, 'acknowledged' => 1, 'severity' => 'major', 'summary' => 'Sample device down']);

		expect($written("SET status = 'recovered'"))->toBe([['2026-10-13 03:00:00.000000', $stream, $payload['episode_id']]]);
		expect($written('INSERT INTO plugin_alarmmanager_episodes'))->toBe([]);
		expect($written('UPDATE plugin_alarmmanager_states SET episode_id'))->toBe([[$payload['episode_id'], 2, 0, 1, 'major', $payload['summary'], 9, $stream]]);
	});

	it('writes acknowledgment for a valid stream only', function () use ($stream, $written): void {
		alarmmanager_acknowledge($stream, true);
		alarmmanager_acknowledge($stream, false);
		expect($written('SET acknowledged = ?'))->toBe([[1, $stream], [0, $stream]]);

		expect(static fn () => alarmmanager_acknowledge('not-a-stream', true))->toThrow(Exception::class, 'invalid_stream');
	});
});
