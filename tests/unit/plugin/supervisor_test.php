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

describe('Supervisor', function (): void {
	/**
	 * @var array<int, string> Temporary fixture files removed in afterEach().
	 */
	$fixture_files = [];

	beforeEach(function () use (&$fixture_files): void {
		$fixture_files = [];
	});

	afterEach(function () use (&$fixture_files): void {
		foreach ($fixture_files as $file) {
			if (file_exists($file)) {
				unlink($file);
			}
		}

		$fixture_files = [];
	});

	/**
	 * @return array<int, array<string, mixed>>
	 */
	$supervisorRecords = static function (string $path): array {
		$lines = (is_file($path) && ($content = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) !== false) ? $content : [];

		return array_map(static fn ($line) => json_decode($line, true, 8, JSON_THROW_ON_ERROR), $lines);
	};

	/**
	 * @param array<int, array<string, mixed>> $rows
	 *
	 * @return array<int, array<string, mixed>>
	 */
	$supervisorActive = static function (array $rows): array {
		$active = [];

		foreach ($rows as $row) {
			if ($row['op'] === 'start') {
				$active[$row['pid']] = $row;
			} else {
				unset($active[$row['pid']]);
			}
		}

		return $active;
	};

	$supervisorWait = static function (callable $ready): bool {
		$deadline = microtime(true) + 5;

		do {
			if ($ready()) {
				return true;
			}
			usleep(20000);
		} while (microtime(true) < $deadline);

		return false;
	};

	it('fails cleanly on unwritable config directory without falling back to system temp directory', function (): void {
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$this->markTestSkipped('The superuser can write to any directory.');
		}
		alarmmanager_test_load('includes/supervisor.php');
		$root = sys_get_temp_dir() . '/alarmmanager-readonly-' . bin2hex(random_bytes(5));
		mkdir($root, 0500);
		$before = glob(sys_get_temp_dir() . '/.daemon-*') ?: [];
		$seen   = [];
		set_error_handler(static function (int $number, string $message) use (&$seen): bool {
			$seen[] = $message;

			return true;
		});

		try {
			expect(static fn () => alarmmanager_daemon_write_json($root . '/workers.json', ['enabled' => false]))
				->toThrow(RuntimeException::class, 'daemon_config_write_failed');
		} finally {
			restore_error_handler();
			chmod($root, 0700);
			rmdir($root);
		}
		expect($seen)->toBe([]);
		expect(glob(sys_get_temp_dir() . '/.daemon-*') ?: [])->toBe($before);
	});

	it('defaults managed settings to disabled and validates before writing', function (): void {
		alarmmanager_test_load('includes/supervisor.php');
		$before                         = $GLOBALS['config'];
		$root                           = sys_get_temp_dir() . '/alarmmanager-daemon-settings-' . bin2hex(random_bytes(6));
		$GLOBALS['config']['base_path'] = $root;

		try {
			$settings = alarmmanager_supervisor_options();
			expect($settings['enabled'])->toBeFalse();
			$settings['processing_workers'] = 3;
			alarmmanager_save_supervisor_options($settings);
			expect(alarmmanager_supervisor_options())->toBe($settings);
			$bad                       = $settings;
			$bad['processing_workers'] = 65;
			expect(static fn () => alarmmanager_save_supervisor_options($bad))->toThrow(RuntimeException::class);
			expect(alarmmanager_supervisor_options())->toBe($settings);
			expect(alarmmanager_daemon_status())->toBe([]);
			$status = ['updated_at' => time(), 'enabled' => false, 'processing_workers' => 0, 'delivery_workers' => 0];
			alarmmanager_daemon_write_json(dirname(alarmmanager_daemon_config_path()) . '/status.json', $status);
			expect(alarmmanager_daemon_status())->toBe($status);
			$status['updated_at'] = time() - 20;
			alarmmanager_daemon_write_json(dirname(alarmmanager_daemon_config_path()) . '/status.json', $status);
			expect(alarmmanager_daemon_status())->toBe([]);
			alarmmanager_test_load('includes/polling.php');
			// The Cacti setting is the source of truth; the poller hook rewrites workers.json from it before deciding to drain.
			$GLOBALS['alarmmanager_test_config_options']['alarmmanager_daemon_enabled']            = 'on';
			$GLOBALS['alarmmanager_test_config_options']['alarmmanager_daemon_processing_workers'] = '3';
			alarmmanager_poller_bottom();
			expect(alarmmanager_supervisor_options()['enabled'])->toBeTrue();
			expect($GLOBALS['alarmmanager_test_workers'])->toBe([]);
		} finally {
			unset($GLOBALS['alarmmanager_test_config_options']['alarmmanager_daemon_enabled'], $GLOBALS['alarmmanager_test_config_options']['alarmmanager_daemon_processing_workers']);

			foreach (glob($root . '/cache/alarmmanager/*') ?: [] as $file) {
				unlink($file);
			}
			rmdir($root . '/cache/alarmmanager');
			rmdir($root . '/cache');
			rmdir($root);
			$GLOBALS['config'] = $before;
		}
	});

	it('applies enable, resize, and disable without signals', function () use (&$fixture_files, $supervisorRecords, $supervisorActive, $supervisorWait): void {
		if (!function_exists('posix_kill')) {
			$this->markTestSkipped('pcntl and posix required.');
		}

		alarmmanager_test_load('includes/supervisor.php');
		$prefix        = sys_get_temp_dir() . '/alarmmanager-daemon-watch-' . bin2hex(random_bytes(6));
		$configuration = $prefix . '.json';
		$log           = $prefix . '.log';
		$marker        = $prefix . '.marker';
		$fixture_files = [$configuration, $log, $marker];
		$options       = ['enabled' => false, 'processing_workers' => 1, 'delivery_workers' => 1, 'shutdown_seconds' => 1, 'respawn_base_ms' => 100];
		file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
		putenv('ALARMMANAGER_SUPERVISOR_TEST_LOG=' . $log);
		putenv('ALARMMANAGER_SUPERVISOR_TEST_CRASH_MARKER=' . $marker);
		$pid = pcntl_fork();

		if ($pid === 0) {
			alarmmanager_supervise($configuration, __DIR__ . '/../../fixtures/supervisor_worker.php');
			exit(0);
		}

		try {
			expect($pid)->toBeGreaterThan(0);
			usleep(200000);
			expect($supervisorActive($supervisorRecords($log)))->toBe([]);
			$options['enabled'] = true;
			file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
			expect($supervisorWait(static fn (): bool => count($supervisorActive($supervisorRecords($log))) === 2))->toBeTrue();
			$options['processing_workers'] = 2;
			$options['delivery_workers']   = 0;
			file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
			expect($supervisorWait(static function () use ($log, $supervisorActive, $supervisorRecords): bool {
				$active = $supervisorActive($supervisorRecords($log));

				return count($active) === 2 && count(array_filter($active, static fn ($row) => $row['role'] === 'processing')) === 2;
			}))->toBeTrue();
			$options['enabled'] = false;
			file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
			expect($supervisorWait(static fn (): bool => $supervisorActive($supervisorRecords($log)) === []))->toBeTrue();
			expect(posix_kill($pid, 0))->toBeTrue();
		} finally {
			posix_kill($pid, SIGTERM);
			pcntl_waitpid($pid, $status);
			putenv('ALARMMANAGER_SUPERVISOR_TEST_LOG');
			putenv('ALARMMANAGER_SUPERVISOR_TEST_CRASH_MARKER');
		}
	});

	it('manages the supervisor lifecycle', function () use (&$fixture_files, $supervisorRecords, $supervisorActive, $supervisorWait): void {
		if (!function_exists('posix_kill')) {
			$this->markTestSkipped('pcntl and posix required.');
		}

		alarmmanager_test_load('includes/supervisor.php');

		$prefix        = sys_get_temp_dir() . '/alarmmanager-supervisor-' . bin2hex(random_bytes(6));
		$configuration = $prefix . '.json';
		$log           = $prefix . '.log';
		$marker        = $prefix . '.marker';
		$fixture_files = [$configuration, $log, $marker];
		$options       = ['processing_workers' => 1, 'delivery_workers' => 1, 'shutdown_seconds' => 1, 'respawn_base_ms' => 100];
		file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
		putenv('ALARMMANAGER_SUPERVISOR_TEST_LOG=' . $log);
		putenv('ALARMMANAGER_SUPERVISOR_TEST_CRASH_MARKER=' . $marker);
		$pid = pcntl_fork();

		if ($pid === 0) {
			alarmmanager_supervise($configuration, __DIR__ . '/../../fixtures/supervisor_worker.php');
			exit(0);
		}

		try {
			expect($pid)->toBeGreaterThan(0);
			expect($supervisorWait(static function () use ($log, $supervisorActive, $supervisorRecords): bool {
				$rows = $supervisorRecords($log);

				return count(array_filter($rows, static fn ($row) => $row['op'] === 'start' && $row['role'] === 'processing')) >= 2 && count($supervisorActive($rows)) === 2;
			}))->toBeTrue();

			$rows      = $supervisorRecords($log);
			$crash     = array_values(array_filter($rows, static fn ($row) => $row['op'] === 'crash'))[0];
			$restarted = array_values(array_filter($rows, static fn ($row) => $row['op'] === 'start' && $row['role'] === 'processing' && $row['time'] > $crash['time']))[0];
			expect($restarted['time'] - $crash['time'])->toBeGreaterThanOrEqual(0.09);

			$options['processing_workers'] = 2;
			file_put_contents($configuration, json_encode($options, JSON_THROW_ON_ERROR));
			posix_kill($pid, SIGHUP);
			expect($supervisorWait(static function () use ($log, $supervisorActive, $supervisorRecords): bool {
				$active = $supervisorActive($supervisorRecords($log));

				return count(array_filter($active, static fn ($row) => $row['role'] === 'processing')) === 2 && count(array_filter($active, static fn ($row) => $row['role'] === 'delivery')) === 1;
			}))->toBeTrue();

			file_put_contents($configuration, '{bad');
			posix_kill($pid, SIGHUP);
			usleep(200000);
			expect($supervisorActive($supervisorRecords($log)))->toHaveCount(3);
			posix_kill($pid, SIGTERM);
			pcntl_waitpid($pid, $status);
			$pid = 0;
			expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
			expect($supervisorActive($supervisorRecords($log)))->toBe([]);

			// A stubborn fixture validates bounded escalation rather than hanging forever.
			file_put_contents($configuration, json_encode(['processing_workers' => 1, 'delivery_workers' => 1, 'shutdown_seconds' => 1, 'respawn_base_ms' => 100], JSON_THROW_ON_ERROR));
			file_put_contents($log, '');
			putenv('ALARMMANAGER_SUPERVISOR_TEST_IGNORE_DELIVERY=1');
			$pid = pcntl_fork();

			if ($pid === 0) {
				alarmmanager_supervise($configuration, __DIR__ . '/../../fixtures/supervisor_worker.php');
				exit(0);
			}
			expect($supervisorWait(static fn (): bool => count($supervisorActive($supervisorRecords($log))) === 2))->toBeTrue();
			$active  = $supervisorActive($supervisorRecords($log));
			$started = microtime(true);
			posix_kill($pid, SIGTERM);
			pcntl_waitpid($pid, $status);
			$pid = 0;
			expect(microtime(true) - $started)->toBeLessThan(2.5);
			expect(pcntl_wexitstatus($status))->toBe(0);

			foreach ($active as $child) {
				expect((bool) @posix_kill($child['pid'], 0))->toBeFalse();
			}
		} finally {
			if ($pid > 0) {
				posix_kill($pid, SIGTERM);
				pcntl_waitpid($pid, $status);
			}
		}
	});
});
