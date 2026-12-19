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
 * The producer bridge's task lock on a Cacti whose process registry is
 * host-aware and cluster-safe, and its named-lock fallback elsewhere,
 * including Cacti 1.2.x, whose poller maintenance prunes other hosts' entries.
 * Cacti without cacti_process_registry_ensure_table() is covered by
 * task_lock_legacy_core_test.php.
 */
describe('Task lock', function (): void {
	// The stream of source thold, resource 7 on poller 3; older bridges take exactly this lock name.
	$lockName = 'am-producer:3ed963b900b5563b1ddc6e2c454c86b077e8846dc06ea32b';
	$taskName = 'producer_3ed963b900b5563b1ddc6e2c454c86b';
	$busy     = ['owned' => true, 'channels' => ['email', 'script', 'ticket'], 'status' => 'busy'];
	$prefix   = 'SET STATEMENT innodb_lock_wait_timeout = 0 FOR ';

	/**
	 * A host-aware Cacti registry: its host name, table check and
	 * register_process() (recorded as a write), the id of the last insert
	 * ('id'), and the database's affected-row count for the last write: a
	 * registration takes the next answer from 'free' (the last repeats), the
	 * first expiry sweep removes 'expired' rows, and a renewal reports
	 * 'renewed'.
	 */
	$registryDoubles = static function (): void {
		if (!function_exists('cacti_process_registry_ensure_table')) {
			function cacti_process_registry_hostname() {
				return 'collector-a';
			}

			function cacti_process_registry_ensure_table() {
				return $GLOBALS['alarmmanager_task_test']['ready'];
			}

			function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
				$state             = &$GLOBALS['alarmmanager_task_test'];
				$state['writes'][] = ['register_process', [$tasktype, $taskname, $taskid, $pid, $timeout]];

				if ($state['write_fails']) {
					return false;
				}

				return count($state['free']) > 1 ? array_shift($state['free']) : $state['free'][0];
			}

			function db_fetch_insert_id() {
				return $GLOBALS['alarmmanager_task_test']['id'];
			}

			function db_affected_rows() {
				$state = &$GLOBALS['alarmmanager_task_test'];
				$sql   = (string) end($state['writes'])[0];

				if (str_contains($sql, 'UPDATE processes')) {
					return $state['renewed'];
				}
				$removed          = $state['expired'];
				$state['expired'] = 0;

				return $removed;
			}
		}
	};

	$publish = static function (string $outcome = 'success'): array {
		$GLOBALS['alarmmanager_task_test']['outcome'] = $outcome;

		return AlarmManagerProducerBridge::publish('thold', 7, 10, 'event-1', ['transition' => 'raised', 'severity' => 'major', 'occurred_at' => '2026-10-13T12:00:00Z', 'summary' => 'Fixture alarm', 'device' => ['hostname' => 'router.test']]);
	};

	/** @return array<int, array{string, array<mixed>}> */
	$writes = static function (string $statement): array {
		return array_values(array_filter($GLOBALS['alarmmanager_task_test']['writes'], static fn ($write) => str_contains($write[0], $statement)));
	};

	beforeEach(function () use ($registryDoubles): void {
		alarmmanager_test_load('integrations/producer_bridge.php');
		$registryDoubles();
		$GLOBALS['config']['poller_id']              = 3;
		$GLOBALS['alarmmanager_test_plugin_enabled'] = true;
		$GLOBALS['alarmmanager_task_rows']           = [];
		$GLOBALS['alarmmanager_task_test']           = ['ready' => true, 'free' => [true], 'expired' => 0, 'renewed' => 1, 'id' => 77, 'holder' => false, 'write_fails' => false, 'named' => 1, 'outcome' => 'success', 'locks' => [], 'writes' => [], 'reads' => [], 'hooks' => 0, 'paused' => [], 'now' => 1000.0];
		$GLOBALS['alarmmanager_task_lock_clock']     = static function (int $usec): float {
			if ($usec > 0) {
				$GLOBALS['alarmmanager_task_test']['paused'][] = $usec;
			}

			return $GLOBALS['alarmmanager_task_test']['now'] += $usec / 1000000;
		};
		$GLOBALS['alarmmanager_test_cell_handler'] = static function ($sql, $params) {
			if (str_contains($sql, '_LOCK(')) {
				$GLOBALS['alarmmanager_task_test']['locks'][] = [$sql, $params[0]];

				return str_contains($sql, 'GET_LOCK') ? $GLOBALS['alarmmanager_task_test']['named'] : 1;
			}

			return 0;
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return !$GLOBALS['alarmmanager_task_test']['write_fails'];
		};
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			$GLOBALS['alarmmanager_task_test']['reads'][] = [$sql, []];
			$outcome                                      = $GLOBALS['alarmmanager_task_test']['outcome'];

			if (str_contains($sql, 'FROM processes')) {
				$holder = $GLOBALS['alarmmanager_task_test']['holder'];

				return $holder === false ? [] : [$holder];
			}

			if (str_contains($sql, 'SELECT status, envelope FROM plugin_alarmmanager_producer_receipts')) {
				$saved = array_values(array_filter($GLOBALS['alarmmanager_task_test']['writes'], static fn ($write) => str_starts_with($write[0], 'INSERT INTO plugin_alarmmanager_producer_receipts')));

				return $saved ? [['status' => 'pending', 'envelope' => $saved[0][1][3]]] : [];
			}

			if (str_contains($sql, 'SELECT status FROM plugin_alarmmanager_producer_receipts')) {
				return [['status' => 'accepted']];
			}

			if (str_contains($sql, 'SELECT status, envelope, channels, stream_key FROM plugin_alarmmanager_producer_receipts')) {
				return $outcome === 'early' ? [['status' => 'accepted', 'envelope' => '{}', 'channels' => '["email"]', 'stream_key' => 's']] : [];
			}

			if (str_contains($sql, 'plugin_alarmmanager_producer_config')) {
				return $outcome === 'exception' ? false : [];
			}

			if (str_contains($sql, 'FROM plugin_alarmmanager_producer_streams')) {
				return [['sequence' => 0, 'episode_id' => '', 'active' => 0, 'severity' => '']];
			}

			if (str_contains($sql, 'SELECT status, channels FROM plugin_alarmmanager_producer_receipts')) {
				return [['status' => 'accepted', 'channels' => '["email"]']];
			}

			return [];
		};
		$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $data) {
			$GLOBALS['alarmmanager_task_test']['hooks']++;

			return $data;
		};
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_task_test'], $GLOBALS['alarmmanager_task_lock_clock'], $GLOBALS['alarmmanager_test_plugin_enabled'], $GLOBALS['alarmmanager_task_rows'], $GLOBALS['alarmmanager_task_owners'], $GLOBALS['alarmmanager_task_registry_hostname'], $GLOBALS['config']['poller_id']);
	});

	it('leaves the caller on its named lock when registry is not cluster safe', function (): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeNull();
		expect($GLOBALS['alarmmanager_task_test']['writes'])->toBe([]);
	});

	it('leaves the caller on its named lock on Cacti 1.2.x registry without host names', function () use ($lockName, $publish, $writes): void {
		// Cacti 1.2.x: an InnoDB registry, but poller maintenance prunes other hosts' live entries.
		$GLOBALS['alarmmanager_task_registry_hostname'] = 'alarmmanager_test_no_registry_hostname';
		$GLOBALS['config']['base_path']                 = dirname(__DIR__, 2) . '/fixtures/missing';

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeNull();
		expect($GLOBALS['alarmmanager_task_test']['writes'])->toBe([]);

		$publish();
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([['SELECT GET_LOCK(?, 2)', $lockName], ['SELECT RELEASE_LOCK(?)', $lockName]]);
		expect($writes('processes'))->toBe([]);
	});

	it('registers the task through core and keeps its row id', function () use ($writes): void {
		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeTrue();
		$inserts = $writes('register_process');
		expect($inserts)->toHaveCount(1);
		expect($inserts[0][1])->toBe(['alarmmanager', 'task', 3, getmypid(), 300]);
		// The id comes from the winning insert: no lookup that could find a successor's row.
		expect($GLOBALS['alarmmanager_task_test']['reads'])->toBe([]);
		expect($GLOBALS['alarmmanager_task_rows'])->toBe(['task:3' => 77]);
	});

	it('does not hold a row whose insert id is invalid', function (mixed $id) use ($writes): void {
		$GLOBALS['alarmmanager_task_test']['id'] = $id;

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeFalse();
		expect($GLOBALS['alarmmanager_task_rows'])->toBe([]);
		expect($writes('WHERE id = ?'))->toBe([]);
		expect((string) end($GLOBALS['alarmmanager_test_log']))->toContain('row id is unavailable');
	})->with(['no id' => [false], 'zero' => ['0'], 'not a number' => ['']]);

	it('treats a failed registry write as busy', function (): void {
		$GLOBALS['alarmmanager_task_test']['write_fails'] = true;

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeFalse();
		expect($GLOBALS['alarmmanager_task_test']['reads'])->toBe([]);
	});

	it('tries once when it may not wait', function () use ($writes): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];
		// The real clock: a caller that may not wait never pauses.
		unset($GLOBALS['alarmmanager_task_lock_clock']);
		$start = microtime(true);

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeFalse();
		expect($writes('register_process'))->toHaveCount(1);
		expect(microtime(true) - $start)->toBeLessThan(0.2);
	});

	it('waits for the holder until the deadline', function () use ($writes): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		expect(alarmmanager_task_lock('task', 3, 1, 300))->toBeFalse();
		expect($GLOBALS['alarmmanager_task_test']['now'] - 1000.0)->toBe(1.0);
		expect($GLOBALS['alarmmanager_task_test']['paused'])->toBe(array_fill(0, 4, 250000));
		expect($writes('register_process'))->toHaveCount(5);
	});

	it('takes the task when the holder finishes during the wait', function () use ($writes): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false, false, true];

		expect(alarmmanager_task_lock('task', 3, 5, 300))->toBeTrue();
		expect($writes('register_process'))->toHaveCount(3);
	});

	it('retires a holder that outlived its timeout on age', function () use ($prefix, $writes): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false, true];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeTrue();
		expect($writes('register_process'))->toHaveCount(2);
		$sweeps = $writes('DELETE FROM processes');
		expect($sweeps)->toHaveCount(1);
		expect($sweeps[0][0])->toStartWith($prefix);
		expect($sweeps[0][0])->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()');
		expect($sweeps[0][1])->toBe(['alarmmanager', 'task', 3]);
	});

	it('makes one immediate retry per expiry sweep', function () use ($writes): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		expect(alarmmanager_task_lock('task', 3, 0, 300))->toBeFalse();
		expect($writes('register_process'))->toHaveCount(2);
	});

	it('releases held rows at shutdown when the holder skips its finally', function () use ($writes): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		alarmmanager_task_lock('other:name', 4, 0, 300);
		expect($GLOBALS['alarmmanager_task_shutdown'])->toBeTrue();
		$GLOBALS['alarmmanager_task_test']['writes'] = [];

		alarmmanager_task_release_all();

		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[77, 'alarmmanager', 'task', 3], [77, 'alarmmanager', 'other:name', 4]]);
		expect($GLOBALS['alarmmanager_task_rows'])->toBe([]);
	});

	it('continues shutdown release past a row it could not remove', function () use ($writes): void {
		$GLOBALS['alarmmanager_task_rows']            = ['first:3' => 41, 'second:3' => 42];
		$GLOBALS['alarmmanager_task_owners']          = ['first:3' => getmypid(), 'second:3' => getmypid()];
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			if ($params[0] === 41) {
				throw new RuntimeException('connection lost');
			}
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return true;
		};

		alarmmanager_task_release_all();

		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[42, 'alarmmanager', 'second', 3]]);
	});

	it('leaves rows a forked parent holds during shutdown release', function () use ($writes): void {
		// A forked child inherits the parent's rows and its shutdown function.
		$GLOBALS['alarmmanager_task_rows']   = ['parent:3' => 41, 'own:3' => 42];
		$GLOBALS['alarmmanager_task_owners'] = ['parent:3' => getmypid() + 1, 'own:3' => getmypid()];

		alarmmanager_task_release_all();

		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[42, 'alarmmanager', 'own', 3]]);
		expect($GLOBALS['alarmmanager_task_rows'])->toBe(['parent:3' => 41]);

		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_task_rows']           = ['parent:3' => 41];
		alarmmanager_task_release_all();
		expect($GLOBALS['alarmmanager_task_test']['writes'])->toBe([]);
	});

	it('rolls back an abandoned transaction first during shutdown release', function (): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_test_cell_handler']   = static fn ($sql) => str_contains($sql, '@@in_transaction') ? 1 : 0;

		alarmmanager_task_release_all();

		expect(array_column($GLOBALS['alarmmanager_task_test']['writes'], 0))->toBe(['ROLLBACK', "DELETE FROM processes\n\t\t\t\tWHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?"]);
	});

	it('still removes rows during shutdown release when the transaction check fails', function () use ($writes): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_test_cell_handler']   = static fn () => throw new RuntimeException('connection lost');

		alarmmanager_task_release_all();

		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[77, 'alarmmanager', 'task', 3]]);
	});

	it('pauses for the time it is given and reads the time as a float', function (): void {
		$start = microtime(true);
		$now   = alarmmanager_task_lock_clock(200000);

		expect(microtime(true) - $start)->toBeGreaterThanOrEqual(0.19);
		expect($now)->toBeGreaterThanOrEqual($start + 0.19);
	});

	it('removes only the row this process inserted on release', function (): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];

		alarmmanager_task_unlock('task', 3);
		alarmmanager_task_unlock('task', 3);

		expect($GLOBALS['alarmmanager_task_test']['writes'])->toBe([["DELETE FROM processes\n\t\t\t\tWHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?", [77, 'alarmmanager', 'task', 3]]]);
		expect($GLOBALS['alarmmanager_task_rows'])->toBe([]);
	});

	it('keys renewal on the row id and reports a lost entry', function () use ($prefix, $writes): void {
		expect(alarmmanager_task_renew('task', 3))->toBeFalse();
		alarmmanager_task_lock('task', 3, 0, 300);

		expect(alarmmanager_task_renew('task', 3))->toBeTrue();
		$GLOBALS['alarmmanager_task_test']['renewed'] = 0;
		expect(alarmmanager_task_renew('task', 3))->toBeFalse();
		$renewals = $writes('UPDATE processes');
		expect($renewals)->toHaveCount(2);
		expect($renewals[0][0])->toStartWith($prefix);
		expect($renewals[0][0])->toContain('SET started = NOW()');
		expect($renewals[0][1])->toBe([77, 'alarmmanager', 'task', 3]);
	});

	$outcomes = [
		'success'      => ['success', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']], 1],
		'early return' => ['early', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']], 0],
		'exception'    => ['exception', ['owned' => false, 'channels' => [], 'status' => 'legacy'], 0],
	];

	it('holds its stream in the registry on publish', function (string $outcome, array $result, int $renewals) use ($publish, $taskName, $writes): void {
		expect($publish($outcome))->toBe($result);
		expect(array_column($writes('register_process'), 1))->toBe([['alarmmanager', $taskName, 3, getmypid(), ALARMMANAGER_TASK_TIMEOUT]]);
		expect($writes('UPDATE processes'))->toHaveCount($renewals);

		if ($renewals > 0) {
			// The hook cannot renew, so the renewal before it takes the longer submission lease.
			expect($writes('UPDATE processes')[0][1])->toBe([ALARMMANAGER_TASK_SUBMIT_TIMEOUT, 77, 'alarmmanager', $taskName, 3]);
		}
		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[77, 'alarmmanager', $taskName, 3]]);
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([]);
		expect(strlen($taskName))->toBeLessThanOrEqual(40);
	})->with($outcomes);

	it('reports busy and keeps the pending receipt when its entry expired before the hook', function () use ($busy, $publish, $taskName, $writes): void {
		$GLOBALS['alarmmanager_task_test']['renewed'] = 0;

		expect($publish())->toBe($busy);
		expect($GLOBALS['alarmmanager_task_test']['hooks'])->toBe(0);
		expect($writes('INSERT INTO plugin_alarmmanager_producer_receipts'))->toHaveCount(1);
		expect($writes("status = 'legacy'"))->toBe([]);
		expect(array_column($writes('DELETE FROM processes'), 1))->toBe([[77, 'alarmmanager', $taskName, 3]]);

		$submitted = [];
		$status    = AlarmManagerProducerBridge::retry(hash('sha256', 'thold|3|7|event-1'), static function ($envelope) use (&$submitted): void {
			$submitted[] = $envelope;
		});

		expect($status)->toBe('accepted');
		expect($submitted)->toHaveCount(1);
		expect($submitted[0]['producer_receipt'])->toBe(hash('sha256', 'thold|3|7|event-1'));
	});

	it('reports busy after the same wait while another process holds its stream', function () use ($busy, $publish, $writes): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		expect($publish())->toBe($busy);
		expect($GLOBALS['alarmmanager_task_test']['now'] - 1000.0)->toBe(2.0);
		expect($writes('WHERE id = ?'))->toBe([]);
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([]);
		expect(array_filter(array_column($GLOBALS['alarmmanager_task_test']['reads'], 0), static fn ($sql) => str_contains($sql, 'plugin_alarmmanager')))->toBe([]);
	});

	it('keeps its named lock on publish when the registry is not cluster safe', function (string $outcome, array $result) use ($lockName, $publish, $writes): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		expect($publish($outcome))->toBe($result);
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([['SELECT GET_LOCK(?, 2)', $lockName], ['SELECT RELEASE_LOCK(?)', $lockName]]);
		expect($writes('processes'))->toBe([]);
	})->with($outcomes);

	it('reports busy while another process holds its named lock', function () use ($busy, $lockName, $publish): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;
		$GLOBALS['alarmmanager_task_test']['named'] = 0;

		expect($publish())->toBe($busy);
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([['SELECT GET_LOCK(?, 2)', $lockName]]);
		expect($GLOBALS['alarmmanager_task_test']['reads'])->toBe([]);
	});

	it('falls back to the source when the named lock query fails', function () use ($lockName, $publish): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;
		$GLOBALS['alarmmanager_task_test']['named'] = null;

		expect($publish())->toBe(['owned' => false, 'channels' => [], 'status' => 'legacy']);
		expect($GLOBALS['alarmmanager_task_test']['locks'])->toBe([['SELECT GET_LOCK(?, 2)', $lockName]]);
	});
});
