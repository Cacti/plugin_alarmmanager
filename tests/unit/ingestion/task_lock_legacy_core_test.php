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
 * The task lock on a Cacti without cacti_process_registry_ensure_table():
 * 1.2.29 to 1.2.31, or 1.3.0 with its host-aware registry. Each test runs in
 * its own subprocess, so Cacti's poller library is loaded from the fixture by the
 * bridge itself and the host-aware doubles of TaskLockTest are absent.
 */
describe('Task lock legacy core', function (): void {
	/**
	 * Run a legacy-core task lock scenario in an isolated PHP subprocess.
	 *
	 * @param string $body
	 * @param string $base_path
	 * @param bool   $host_aware
	 *
	 * @return array<string, mixed>
	 */
	$runScenario = static function (string $body, string $base_path = '/fixtures/registry_1231', bool $host_aware = false): array {
		$bootstrap = var_export(dirname(__DIR__, 2) . '/bootstrap-unit.php', true);
		$fixtures  = var_export(dirname(__DIR__, 2) . $base_path, true);
		$hostFlag  = var_export($host_aware, true);

		$preamble = '<?php require ' . $bootstrap . '; $base_path = ' . $fixtures . '; $host_aware = ' . $hostFlag . ';' . <<<'CODE'
		alarmmanager_test_reset_state();
		AlarmManagerTestCase::alarmmanager_test_load('integrations/producer_bridge.php');
		$GLOBALS['config']['base_path']             = $base_path;
		$GLOBALS['alarmmanager_task_test']          = ['state' => ['engine' => 'InnoDB', 'task_key' => 3], 'inserted' => 1, 'checks' => 0, 'writes' => []];
		$GLOBALS['alarmmanager_task_lock_clock']    = static fn (int $usec): float => 1000.0;
		$GLOBALS['alarmmanager_test_query_handler'] = static function () {
			$GLOBALS['alarmmanager_task_test']['checks']++;
			$state = $GLOBALS['alarmmanager_task_test']['state'];

			return $state === false ? [] : [$state];
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) {
			$GLOBALS['alarmmanager_task_test']['writes'][] = [$sql, $params];

			return true;
		};

		if (!function_exists('db_fetch_insert_id')) {
			function db_fetch_insert_id() {
				return 51;
			}
		}

		if (!function_exists('db_affected_rows')) {
			function db_affected_rows() {
				return $GLOBALS['alarmmanager_task_test']['inserted'];
			}
		}

		if ($host_aware) {
			require_once $GLOBALS['config']['base_path'] . '/lib/poller.php';

			if (!function_exists('alarmmanager_test_registry_hostname')) {
				function alarmmanager_test_registry_hostname() {
					return 'collector-a';
				}
			}
			$GLOBALS['alarmmanager_task_registry_hostname'] = 'alarmmanager_test_registry_hostname';
		}

		CODE;

		$script = $preamble . "\n" . $body;

		$process = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect($process)->toBeResource();
		fwrite($pipes[0], $script);
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error  = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		expect(proc_close($process))->toBe(0);
		expect($error)->toBe('');

		return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
	};

	it('keeps the named lock on Cacti 1.2.31 even with a converted table', function () use ($runScenario): void {
		// Without host names, poller maintenance can prune another host's live entry.
		$result = $runScenario(<<<'CODE'
		$lock = alarmmanager_task_lock('task', 3, 0, 300);
		echo json_encode([
			'lock'           => $lock,
			'writes'         => $GLOBALS['alarmmanager_task_test']['writes'],
			'checks'         => $GLOBALS['alarmmanager_task_test']['checks'],
			'has_unregister' => function_exists('unregister_process'),
		]);
		CODE);

		expect($result['lock'])->toBeNull();
		expect($result['writes'])->toBe([]);
		expect($result['checks'])->toBe(0);
		expect($result['has_unregister'])->toBeTrue();
	});

	it('registers through core on Cacti 1.3.0 once its upgrade converted the table', function () use ($runScenario): void {
		$result = $runScenario(<<<'CODE'
		$first = alarmmanager_task_lock('task', 3, 0, 300);
		alarmmanager_task_unlock('task', 3);
		$second = alarmmanager_task_lock('task', 3, 0, 300);
		echo json_encode([
			'first'  => $first,
			'second' => $second,
			'pid'    => getmypid(),
			'writes' => $GLOBALS['alarmmanager_task_test']['writes'],
			'rows'   => $GLOBALS['alarmmanager_task_rows'],
			'checks' => $GLOBALS['alarmmanager_task_test']['checks'],
		]);
		CODE, '/fixtures/registry_1231', true);

		$pid = $result['pid'];
		expect($result['first'])->toBeTrue();
		expect($result['second'])->toBeTrue();
		expect(array_column($result['writes'], 1))->toBe([['alarmmanager', 'task', 3, $pid, 300], [51, 'alarmmanager', 'task', 3], ['alarmmanager', 'task', 3, $pid, 300]]);
		expect($result['writes'][0][0])->toBe('register_process');
		expect($result['rows'])->toBe(['task:3' => 51]);
		expect($result['checks'])->toBe(1);
	});

	it('reports busy when its insert lost', function () use ($runScenario): void {
		$result = $runScenario(<<<'CODE'
		$GLOBALS['alarmmanager_task_test']['inserted'] = 0;
		$lock = alarmmanager_task_lock('task', 3, 0, 300);
		echo json_encode([
			'lock'   => $lock,
			'pid'    => getmypid(),
			'writes' => $GLOBALS['alarmmanager_task_test']['writes'],
		]);
		CODE, '/fixtures/registry_1231', true);

		$pid = $result['pid'];
		expect($result['lock'])->toBeFalse();
		expect(array_column($result['writes'], 1))->toBe([['alarmmanager', 'task', 3, $pid, 300], ['alarmmanager', 'task', 3]]);
	});

	it('leaves an unconverted table to the named lock', function (array|false $state) use ($runScenario): void {
		$code = '$GLOBALS[\'alarmmanager_task_test\'][\'state\'] = ' . var_export($state, true) . ";\n" . <<<'CODE'
		$lock = alarmmanager_task_lock('task', 3, 0, 300);
		echo json_encode([
			'lock'   => $lock,
			'writes' => $GLOBALS['alarmmanager_task_test']['writes'],
		]);
		CODE;
		$result = $runScenario($code, '/fixtures/registry_1231', true);

		expect($result['lock'])->toBeNull();
		expect($result['writes'])->toBe([]);
	})->with([
		'memory table'   => [['engine' => 'MEMORY', 'task_key' => 0]],
		'innodb, no key' => [['engine' => 'InnoDB', 'task_key' => 0]],
		'no table'       => [false],
	]);

	it('keeps the named lock when Cactis poller library is not found', function () use ($runScenario): void {
		$result = $runScenario(<<<'CODE'
		$lock = alarmmanager_task_lock('task', 3, 0, 300);
		echo json_encode([
			'lock'           => $lock,
			'checks'         => $GLOBALS['alarmmanager_task_test']['checks'],
			'has_unregister' => function_exists('unregister_process'),
		]);
		CODE, '/fixtures/missing', false);

		expect($result['lock'])->toBeNull();
		expect($result['checks'])->toBe(0);
		expect($result['has_unregister'])->toBeFalse();
	});
});
