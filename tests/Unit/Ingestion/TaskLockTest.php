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
 * cluster-safe (1.2.32 and later), and its named-lock fallback elsewhere.
 * Cacti 1.2.29 to 1.2.31 is covered by TaskLockLegacyCoreTest.
 */
final class TaskLockTest extends AlarmManagerTestCase {
	// The stream of source thold, resource 7 on poller 3; older bridges take exactly this lock name.
	private const LOCK = 'am-producer:3ed963b900b5563b1ddc6e2c454c86b077e8846dc06ea32b';
	private const TASK = 'producer_3ed963b900b5563b1ddc6e2c454c86b';
	private const BUSY = ['owned' => true, 'channels' => ['email', 'script', 'ticket'], 'status' => 'busy'];

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('integrations/producer_bridge.php');
		self::registryDoubles();
		$GLOBALS['config']['poller_id']                   = 3;
		$GLOBALS['alarmmanager_test_plugin_enabled']      = true;
		$GLOBALS['alarmmanager_task_test']                = ['ready' => true, 'free' => [true], 'expired' => 0, 'running' => true, 'named' => 1, 'outcome' => 'success', 'registered' => [], 'unregistered' => [], 'probed' => [], 'locks' => [], 'writes' => [], 'reads' => [], 'paused' => [], 'now' => 1000.0, 'holder' => ''];
		$GLOBALS['alarmmanager_task_lock_clock']          = static function (int $usec): float {
			if ($usec > 0) {
				$GLOBALS['alarmmanager_task_test']['paused'][] = $usec;
			}

			return $GLOBALS['alarmmanager_task_test']['now'] += $usec / 1000000;
		};
		$GLOBALS['alarmmanager_test_cell_handler']    = static function ($sql, $params) {
			if (str_contains($sql, '_LOCK(')) {
				$GLOBALS['alarmmanager_task_test']['locks'][] = [$sql, $params[0]];

				return str_contains($sql, 'GET_LOCK') ? $GLOBALS['alarmmanager_task_test']['named'] : 1;
			}

			if (str_contains($sql, 'FROM processes')) {
				return $GLOBALS['alarmmanager_task_test']['holder'];
			}

			return 0;
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return true;
		};
		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
			$GLOBALS['alarmmanager_task_test']['reads'][] = $sql;
			$outcome                                      = $GLOBALS['alarmmanager_task_test']['outcome'];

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
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_task_test'], $GLOBALS['alarmmanager_task_lock_clock'], $GLOBALS['alarmmanager_test_plugin_enabled'], $GLOBALS['config']['poller_id']);
	}

	/**
	 * Cacti 1.2.32's registry functions, recording their use. Each registration
	 * takes the next answer from 'free' (the last repeats); the first expiry
	 * sweep removes 'expired' rows.
	 */
	private static function registryDoubles(): void {
		if (!function_exists('cacti_process_registry_ensure_table')) {
			function cacti_process_registry_ensure_table() {
				return $GLOBALS['alarmmanager_task_test']['ready'];
			}

			function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
				$GLOBALS['alarmmanager_task_test']['registered'][] = [$tasktype, $taskname, $taskid, $pid, $timeout];
				$free                                              = &$GLOBALS['alarmmanager_task_test']['free'];

				return count($free) > 1 ? array_shift($free) : $free[0];
			}

			function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
				$GLOBALS['alarmmanager_task_test']['unregistered'][] = [$tasktype, $taskname, $taskid, $pid];
			}

			function db_affected_rows() {
				$removed                                       = $GLOBALS['alarmmanager_task_test']['expired'];
				$GLOBALS['alarmmanager_task_test']['expired']  = 0;

				return $removed;
			}

			function cacti_process_signalable($pid) {
				$GLOBALS['alarmmanager_task_test']['probed'][] = $pid;

				return $GLOBALS['alarmmanager_task_test']['running'];
			}
		}
	}

	private function publish(string $outcome = 'success'): array {
		$GLOBALS['alarmmanager_task_test']['outcome'] = $outcome;

		return AlarmManagerProducerBridge::publish('thold', 7, 10, 'event-1', ['transition' => 'raised', 'severity' => 'major', 'occurred_at' => '2026-10-13T12:00:00Z', 'summary' => 'Fixture alarm', 'device' => ['hostname' => 'router.test']]);
	}

	/** @return array<int, array{string, mixed}> */
	private function sweeps(): array {
		return array_values(array_filter($GLOBALS['alarmmanager_task_test']['writes'], static fn ($write) => str_starts_with($write[0], 'DELETE FROM processes')));
	}

	public function testRegistryThatIsNotClusterSafeLeavesTheCallerOnItsNamedLock(): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['registered']);
	}

	public function testRegistersTheTaskForThisProcessWithItsTimeout(): void {
		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([['alarmmanager', 'task', 3, getmypid(), 300]], $GLOBALS['alarmmanager_task_test']['registered']);
	}

	public function testTriesOnceWhenItMayNotWait(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];
		// The real clock: a caller that may not wait never pauses.
		unset($GLOBALS['alarmmanager_task_lock_clock']);
		$start = microtime(true);

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(1, $GLOBALS['alarmmanager_task_test']['registered']);
		$this->assertLessThan(0.2, microtime(true) - $start);
	}

	public function testWaitsForTheHolderUntilTheDeadline(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		$this->assertFalse(alarmmanager_task_lock('task', 3, 1, 300));
		$this->assertSame(1.0, $GLOBALS['alarmmanager_task_test']['now'] - 1000.0);
		$this->assertSame(array_fill(0, 4, 250000), $GLOBALS['alarmmanager_task_test']['paused']);
		$this->assertCount(5, $GLOBALS['alarmmanager_task_test']['registered']);
	}

	public function testTakesTheTaskWhenTheHolderFinishesDuringTheWait(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false, false, true];

		$this->assertTrue(alarmmanager_task_lock('task', 3, 5, 300));
		$this->assertCount(3, $GLOBALS['alarmmanager_task_test']['registered']);
	}

	public function testRetiresAHolderThatOutlivedItsTimeoutOnAge(): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false, true];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame(array_fill(0, 2, ['alarmmanager', 'task', 3, getmypid(), 300]), $GLOBALS['alarmmanager_task_test']['registered']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['probed']);
		$sweeps = $this->sweeps();
		$this->assertCount(1, $sweeps);
		$this->assertStringContainsString('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()', $sweeps[0][0]);
		$this->assertSame(['alarmmanager', 'task', 3], $sweeps[0][1]);
	}

	public function testMakesOneImmediateRetryPerExpirySweep(): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(2, $GLOBALS['alarmmanager_task_test']['registered']);
	}

	public function testKeepsAnExpiredLocalHolderWhileItsProcessRuns(): void {
		$GLOBALS['alarmmanager_task_test']['free']   = [false];
		$GLOBALS['alarmmanager_task_test']['holder'] = '4242';

		$this->assertFalse(alarmmanager_task_lock('task', 3, 1, 300, true));
		$this->assertSame([], $this->sweeps());
		$this->assertNotEmpty($GLOBALS['alarmmanager_task_test']['probed']);
		$this->assertSame([4242], array_values(array_unique($GLOBALS['alarmmanager_task_test']['probed'])));
	}

	public function testRetiresAnExpiredLocalHolderOnceItsProcessHasExited(): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false, true];
		$GLOBALS['alarmmanager_task_test']['holder']  = '4242';
		$GLOBALS['alarmmanager_task_test']['running'] = false;
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300, true));
		$this->assertSame([4242], $GLOBALS['alarmmanager_task_test']['probed']);
		$sweeps = $this->sweeps();
		$this->assertCount(1, $sweeps);
		$this->assertStringContainsString('pid = ?', $sweeps[0][0]);
		$this->assertSame(['alarmmanager', 'task', 3, 4242], $sweeps[0][1]);
	}

	public function testProbesNothingWhenNoLocalEntryHasExpired(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300, true));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['probed']);
		$this->assertSame([], $this->sweeps());
	}

	public function testPausesForTheTimeItIsGivenAndReadsTheTimeAsAFloat(): void {
		$start = microtime(true);
		$now   = alarmmanager_task_lock_clock(200000);

		$this->assertGreaterThanOrEqual(0.19, microtime(true) - $start);
		$this->assertGreaterThanOrEqual($start + 0.19, $now);
	}

	public function testReleaseRemovesOnlyThisProcessEntry(): void {
		alarmmanager_task_unlock('task', 3);

		$this->assertSame([['alarmmanager', 'task', 3, getmypid()]], $GLOBALS['alarmmanager_task_test']['unregistered']);
	}

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function outcomes(): array {
		return [
			'success'      => ['success', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']]],
			'early return' => ['early', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']]],
			'exception'    => ['exception', ['owned' => false, 'channels' => [], 'status' => 'legacy']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
	public function testPublishHoldsItsStreamInTheRegistry(string $outcome, array $result): void {
		$this->assertSame($result, $this->publish($outcome));
		$this->assertSame([['alarmmanager', self::TASK, 3, getmypid(), 300]], $GLOBALS['alarmmanager_task_test']['registered']);
		$this->assertSame([['alarmmanager', self::TASK, 3, getmypid()]], $GLOBALS['alarmmanager_task_test']['unregistered']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertLessThanOrEqual(40, strlen(self::TASK));
	}

	public function testPublishReportsBusyAfterTheSameWaitWhileAnotherProcessHoldsItsStream(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		$this->assertSame(self::BUSY, $this->publish());
		$this->assertSame(2.0, $GLOBALS['alarmmanager_task_test']['now'] - 1000.0);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['unregistered']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['reads']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
	public function testPublishKeepsItsNamedLockWhenTheRegistryIsNotClusterSafe(string $outcome, array $result): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		$this->assertSame($result, $this->publish($outcome));
		$this->assertSame([['SELECT GET_LOCK(?, 2)', self::LOCK], ['SELECT RELEASE_LOCK(?)', self::LOCK]], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['registered']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['unregistered']);
	}

	public function testPublishReportsBusyWhileAnotherProcessHoldsItsNamedLock(): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;
		$GLOBALS['alarmmanager_task_test']['named'] = 0;

		$this->assertSame(self::BUSY, $this->publish());
		$this->assertSame([['SELECT GET_LOCK(?, 2)', self::LOCK]], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['reads']);
	}

	public function testPublishFallsBackToTheSourceWhenTheNamedLockQueryFails(): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;
		$GLOBALS['alarmmanager_task_test']['named'] = null;

		$this->assertSame(['owned' => false, 'channels' => [], 'status' => 'legacy'], $this->publish());
		$this->assertSame([['SELECT GET_LOCK(?, 2)', self::LOCK]], $GLOBALS['alarmmanager_task_test']['locks']);
	}
}
