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
 * TaskLockLegacyCoreTest.
 */
final class TaskLockTest extends AlarmManagerTestCase {
	// The stream of source thold, resource 7 on poller 3; older bridges take exactly this lock name.
	private const LOCK   = 'am-producer:3ed963b900b5563b1ddc6e2c454c86b077e8846dc06ea32b';
	private const TASK   = 'producer_3ed963b900b5563b1ddc6e2c454c86b';
	private const BUSY   = ['owned' => true, 'channels' => ['email', 'script', 'ticket'], 'status' => 'busy'];
	private const PREFIX = 'SET STATEMENT innodb_lock_wait_timeout = 0 FOR ';

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('integrations/producer_bridge.php');
		self::registryDoubles();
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
	}

	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_task_test'], $GLOBALS['alarmmanager_task_lock_clock'], $GLOBALS['alarmmanager_test_plugin_enabled'], $GLOBALS['alarmmanager_task_rows'], $GLOBALS['alarmmanager_task_owners'], $GLOBALS['alarmmanager_task_registry_hostname'], $GLOBALS['config']['poller_id']);
	}

	/**
	 * A host-aware Cacti registry: its host name, table check and
	 * register_process() (recorded as a write), the id of the last insert
	 * ('id'), and the database's affected-row count for the last write: a
	 * registration takes the next answer from 'free' (the last repeats), the
	 * first expiry sweep removes 'expired' rows, and a renewal reports
	 * 'renewed'.
	 */
	private static function registryDoubles(): void {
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
	}

	private function publish(string $outcome = 'success'): array {
		$GLOBALS['alarmmanager_task_test']['outcome'] = $outcome;

		return AlarmManagerProducerBridge::publish('thold', 7, 10, 'event-1', ['transition' => 'raised', 'severity' => 'major', 'occurred_at' => '2026-10-13T12:00:00Z', 'summary' => 'Fixture alarm', 'device' => ['hostname' => 'router.test']]);
	}

	/** @return array<int, array{string, array<mixed>}> */
	private function writes(string $statement): array {
		return array_values(array_filter($GLOBALS['alarmmanager_task_test']['writes'], static fn ($write) => str_contains($write[0], $statement)));
	}

	public function testRegistryThatIsNotClusterSafeLeavesTheCallerOnItsNamedLock(): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes']);
	}

	public function testCacti12xRegistryWithoutHostNamesLeavesTheCallerOnItsNamedLock(): void {
		// Cacti 1.2.x: an InnoDB registry, but poller maintenance prunes other hosts' live entries.
		$GLOBALS['alarmmanager_task_registry_hostname'] = 'alarmmanager_test_no_registry_hostname';
		$GLOBALS['config']['base_path']                 = dirname(__DIR__, 2) . '/fixtures/missing';

		$this->assertNull(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes']);

		$this->publish();
		$this->assertSame([['SELECT GET_LOCK(?, 2)', self::LOCK], ['SELECT RELEASE_LOCK(?)', self::LOCK]], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], $this->writes('processes'));
	}

	public function testRegistersTheTaskThroughCoreAndKeepsItsRowId(): void {
		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$inserts = $this->writes('register_process');
		$this->assertCount(1, $inserts);
		$this->assertSame(['alarmmanager', 'task', 3, getmypid(), 300], $inserts[0][1]);
		// The id comes from the winning insert: no lookup that could find a successor's row.
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['reads']);
		$this->assertSame(['task:3' => 77], $GLOBALS['alarmmanager_task_rows']);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidInsertIds(): array {
		return ['no id' => [false], 'zero' => ['0'], 'not a number' => ['']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidInsertIds')]
	public function testDoesNotHoldARowWhoseInsertIdIsInvalid(mixed $id): void {
		$GLOBALS['alarmmanager_task_test']['id'] = $id;

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_rows']);
		$this->assertSame([], $this->writes('WHERE id = ?'), 'The row is left to expire.');
		$this->assertStringContainsString('row id is unavailable', (string) end($GLOBALS['alarmmanager_test_log']));
	}

	public function testTreatsAFailedRegistryWriteAsBusy(): void {
		$GLOBALS['alarmmanager_task_test']['write_fails'] = true;

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['reads']);
	}

	public function testTriesOnceWhenItMayNotWait(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];
		// The real clock: a caller that may not wait never pauses.
		unset($GLOBALS['alarmmanager_task_lock_clock']);
		$start = microtime(true);

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(1, $this->writes('register_process'));
		$this->assertLessThan(0.2, microtime(true) - $start);
	}

	public function testWaitsForTheHolderUntilTheDeadline(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		$this->assertFalse(alarmmanager_task_lock('task', 3, 1, 300));
		$this->assertSame(1.0, $GLOBALS['alarmmanager_task_test']['now'] - 1000.0);
		$this->assertSame(array_fill(0, 4, 250000), $GLOBALS['alarmmanager_task_test']['paused']);
		$this->assertCount(5, $this->writes('register_process'));
	}

	public function testTakesTheTaskWhenTheHolderFinishesDuringTheWait(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false, false, true];

		$this->assertTrue(alarmmanager_task_lock('task', 3, 5, 300));
		$this->assertCount(3, $this->writes('register_process'));
	}

	public function testRetiresAHolderThatOutlivedItsTimeoutOnAge(): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false, true];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		$this->assertTrue(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(2, $this->writes('register_process'));
		$sweeps = $this->writes('DELETE FROM processes');
		$this->assertCount(1, $sweeps);
		$this->assertStringStartsWith(self::PREFIX, $sweeps[0][0]);
		$this->assertStringContainsString('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()', $sweeps[0][0]);
		$this->assertSame(['alarmmanager', 'task', 3], $sweeps[0][1]);
	}

	public function testMakesOneImmediateRetryPerExpirySweep(): void {
		$GLOBALS['alarmmanager_task_test']['free']    = [false];
		$GLOBALS['alarmmanager_task_test']['expired'] = 1;

		$this->assertFalse(alarmmanager_task_lock('task', 3, 0, 300));
		$this->assertCount(2, $this->writes('register_process'));
	}

	public function testReleasesHeldRowsAtShutdownWhenTheHolderSkipsItsFinally(): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		alarmmanager_task_lock('other:name', 4, 0, 300);
		$this->assertTrue($GLOBALS['alarmmanager_task_shutdown'], 'The shutdown release is registered.');
		$GLOBALS['alarmmanager_task_test']['writes'] = [];

		alarmmanager_task_release_all();

		$this->assertSame([[77, 'alarmmanager', 'task', 3], [77, 'alarmmanager', 'other:name', 4]], array_column($this->writes('DELETE FROM processes'), 1));
		$this->assertSame([], $GLOBALS['alarmmanager_task_rows']);
	}

	public function testShutdownReleaseContinuesPastARowItCouldNotRemove(): void {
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

		$this->assertSame([[42, 'alarmmanager', 'second', 3]], array_column($this->writes('DELETE FROM processes'), 1));
	}

	public function testShutdownReleaseLeavesRowsAForkedParentHolds(): void {
		// A forked child inherits the parent's rows and its shutdown function.
		$GLOBALS['alarmmanager_task_rows']   = ['parent:3' => 41, 'own:3' => 42];
		$GLOBALS['alarmmanager_task_owners'] = ['parent:3' => getmypid() + 1, 'own:3' => getmypid()];

		alarmmanager_task_release_all();

		$this->assertSame([[42, 'alarmmanager', 'own', 3]], array_column($this->writes('DELETE FROM processes'), 1));
		$this->assertSame(['parent:3' => 41], $GLOBALS['alarmmanager_task_rows']);

		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_task_rows']           = ['parent:3' => 41];
		alarmmanager_task_release_all();
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['writes'], 'Nothing of its own: no statement at all.');
	}

	public function testShutdownReleaseRollsBackAnAbandonedTransactionFirst(): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_test_cell_handler']   = static fn ($sql) => str_contains($sql, '@@in_transaction') ? 1 : 0;

		alarmmanager_task_release_all();

		$this->assertSame(['ROLLBACK', "DELETE FROM processes\n\t\t\t\tWHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?"], array_column($GLOBALS['alarmmanager_task_test']['writes'], 0));
	}

	public function testShutdownReleaseStillRemovesRowsWhenTheTransactionCheckFails(): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];
		$GLOBALS['alarmmanager_test_cell_handler']   = static fn () => throw new RuntimeException('connection lost');

		alarmmanager_task_release_all();

		$this->assertSame([[77, 'alarmmanager', 'task', 3]], array_column($this->writes('DELETE FROM processes'), 1));
	}

	public function testPausesForTheTimeItIsGivenAndReadsTheTimeAsAFloat(): void {
		$start = microtime(true);
		$now   = alarmmanager_task_lock_clock(200000);

		$this->assertGreaterThanOrEqual(0.19, microtime(true) - $start);
		$this->assertGreaterThanOrEqual($start + 0.19, $now);
	}

	public function testReleaseRemovesOnlyTheRowThisProcessInserted(): void {
		alarmmanager_task_lock('task', 3, 0, 300);
		$GLOBALS['alarmmanager_task_test']['writes'] = [];

		alarmmanager_task_unlock('task', 3);
		alarmmanager_task_unlock('task', 3);

		$this->assertSame([["DELETE FROM processes\n\t\t\t\tWHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?", [77, 'alarmmanager', 'task', 3]]], $GLOBALS['alarmmanager_task_test']['writes']);
		$this->assertSame([], $GLOBALS['alarmmanager_task_rows']);
	}

	public function testRenewalKeysOnTheRowIdAndReportsALostEntry(): void {
		$this->assertFalse(alarmmanager_task_renew('task', 3), 'Nothing to renew before the task is taken.');
		alarmmanager_task_lock('task', 3, 0, 300);

		$this->assertTrue(alarmmanager_task_renew('task', 3));
		$GLOBALS['alarmmanager_task_test']['renewed'] = 0;
		$this->assertFalse(alarmmanager_task_renew('task', 3));
		$renewals = $this->writes('UPDATE processes');
		$this->assertCount(2, $renewals);
		$this->assertStringStartsWith(self::PREFIX, $renewals[0][0]);
		$this->assertStringContainsString('SET started = NOW()', $renewals[0][0]);
		$this->assertSame([77, 'alarmmanager', 'task', 3], $renewals[0][1]);
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, int}>
	 */
	public static function outcomes(): array {
		return [
			'success'      => ['success', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']], 1],
			'early return' => ['early', ['owned' => true, 'status' => 'accepted', 'channels' => ['email']], 0],
			'exception'    => ['exception', ['owned' => false, 'channels' => [], 'status' => 'legacy'], 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
	public function testPublishHoldsItsStreamInTheRegistry(string $outcome, array $result, int $renewals): void {
		$this->assertSame($result, $this->publish($outcome));
		$this->assertSame([['alarmmanager', self::TASK, 3, getmypid(), ALARMMANAGER_TASK_TIMEOUT]], array_column($this->writes('register_process'), 1));
		$this->assertCount($renewals, $this->writes('UPDATE processes'));

		if ($renewals > 0) {
			// The hook cannot renew, so the renewal before it takes the longer submission lease.
			$this->assertSame([ALARMMANAGER_TASK_SUBMIT_TIMEOUT, 77, 'alarmmanager', self::TASK, 3], $this->writes('UPDATE processes')[0][1]);
		}
		$this->assertSame([[77, 'alarmmanager', self::TASK, 3]], array_column($this->writes('DELETE FROM processes'), 1));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertLessThanOrEqual(40, strlen(self::TASK));
	}

	public function testPublishReportsBusyAndKeepsThePendingReceiptWhenItsEntryExpiredBeforeTheHook(): void {
		$GLOBALS['alarmmanager_task_test']['renewed'] = 0;

		$this->assertSame(self::BUSY, $this->publish());
		$this->assertSame(0, $GLOBALS['alarmmanager_task_test']['hooks']);
		$this->assertCount(1, $this->writes('INSERT INTO plugin_alarmmanager_producer_receipts'));
		$this->assertSame([], $this->writes("status = 'legacy'"), 'The receipt stays pending.');
		$this->assertSame([[77, 'alarmmanager', self::TASK, 3]], array_column($this->writes('DELETE FROM processes'), 1), 'The task is released.');

		$submitted = [];
		$status    = AlarmManagerProducerBridge::retry(hash('sha256', 'thold|3|7|event-1'), static function ($envelope) use (&$submitted) {
			$submitted[] = $envelope;
		});

		$this->assertSame('accepted', $status, 'Recovery submits the pending receipt.');
		$this->assertCount(1, $submitted);
		$this->assertSame(hash('sha256', 'thold|3|7|event-1'), $submitted[0]['producer_receipt']);
	}

	public function testPublishReportsBusyAfterTheSameWaitWhileAnotherProcessHoldsItsStream(): void {
		$GLOBALS['alarmmanager_task_test']['free'] = [false];

		$this->assertSame(self::BUSY, $this->publish());
		$this->assertSame(2.0, $GLOBALS['alarmmanager_task_test']['now'] - 1000.0);
		$this->assertSame([], $this->writes('WHERE id = ?'));
		$this->assertSame([], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], array_filter(array_column($GLOBALS['alarmmanager_task_test']['reads'], 0), static fn ($sql) => str_contains($sql, 'plugin_alarmmanager')));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('outcomes')]
	public function testPublishKeepsItsNamedLockWhenTheRegistryIsNotClusterSafe(string $outcome, array $result): void {
		$GLOBALS['alarmmanager_task_test']['ready'] = false;

		$this->assertSame($result, $this->publish($outcome));
		$this->assertSame([['SELECT GET_LOCK(?, 2)', self::LOCK], ['SELECT RELEASE_LOCK(?)', self::LOCK]], $GLOBALS['alarmmanager_task_test']['locks']);
		$this->assertSame([], $this->writes('processes'));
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
