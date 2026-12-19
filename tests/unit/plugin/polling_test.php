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

describe('Polling', function (): void {
	it('does not prevent local poller delivery when collector sync fails', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$before = $GLOBALS['config'];

		try {
			$GLOBALS['config']['poller_id'] = 2;
			alarmmanager_poller_bottom();
			expect($GLOBALS['alarmmanager_test_workers'])->toHaveCount(2);
			expect(implode("\n", $GLOBALS['alarmmanager_test_log']))->toContain('collector history sync failed; pending history retained');
		} finally {
			$GLOBALS['config'] = $before;
		}
	});

	it('logs settings and purge failures and continues the drain', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$before                                      = [$GLOBALS['config'], $GLOBALS['alarmmanager_test_config_options'] ?? []];
		$blocker                                     = tempnam(sys_get_temp_dir(), 'alarmmanager-base-');
		$GLOBALS['config']['base_path']              = $blocker;
		$GLOBALS['alarmmanager_test_config_options'] = ['alarmmanager_daemon_enabled' => 'on', 'alarmmanager_retention_unit' => 'days', 'alarmmanager_retention_value' => '30'];
		$GLOBALS['alarmmanager_test_log']            = [];

		try {
			// The worker file cannot be written, and without a write handler the purge's first DELETE fails.
			alarmmanager_poller_bottom(['poller_bottom']);
			$log = implode("\n", $GLOBALS['alarmmanager_test_log']);
			expect($log)->toContain('daemon settings could not be applied; previous local settings retained');
			expect($log)->toContain('history purge failed; aged history retained');
			expect($GLOBALS['alarmmanager_test_workers'])->toHaveCount(2);
		} finally {
			[$GLOBALS['config'], $GLOBALS['alarmmanager_test_config_options']] = $before;
			unlink($blocker);
		}
	});

	it('keeps the poller budget bounded', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$budget = alarmmanager_poller_budget();

		expect($budget)->toBe(['max_jobs' => 500, 'max_seconds' => 60, 'lease_seconds' => 180, 'idle_ms' => 100]);
	});

	it('generates deterministic poller worker identities', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$processing = alarmmanager_poller_worker_id('processing');
		$delivery   = alarmmanager_poller_worker_id('delivery');

		expect(strlen($processing))->toBe(32);
		expect($processing)->toMatch('/\A[a-f0-9]{32}\z/');
		expect(alarmmanager_poller_worker_id('processing'))->toBe($processing);
		expect($delivery)->not->toBe($processing);
	});

	it('skips disabled runtime in poller_bottom', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$GLOBALS['alarmmanager_test_status'] = 0;
		alarmmanager_poller_bottom(['poller_bottom']);

		expect($GLOBALS['alarmmanager_test_workers'])->toBe([]);
	});

	it('drains both roles in poller_bottom', function (): void {
		alarmmanager_test_load('includes/polling.php');
		alarmmanager_poller_bottom(['poller_bottom']);
		expect(end($GLOBALS['alarmmanager_test_log']))->toMatch('/\AALARMMANAGER STATS: Time:[0-9.]+ Mode:poller Processing:0 Delivery:0 Devices:0 Queued:0\z/');
		expect(end($GLOBALS['alarmmanager_test_log_modules']))->toBe('SYSTEM');
		$workers = $GLOBALS['alarmmanager_test_workers'];
		ksort($workers);

		expect(array_keys($workers))->toBe([alarmmanager_poller_worker_id('delivery'), alarmmanager_poller_worker_id('processing')]);
		expect($workers[alarmmanager_poller_worker_id('delivery')]['role'])->toBe('delivery');
		expect($workers[alarmmanager_poller_worker_id('delivery')]['status'])->toBe('stopped');
		expect($workers[alarmmanager_poller_worker_id('processing')]['role'])->toBe('processing');
		expect($workers[alarmmanager_poller_worker_id('processing')]['status'])->toBe('stopped');
	});

	it('triggers verified repair when a table is missing during drain', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$GLOBALS['database_last_error']             = 'DB Error 1146';
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql) => str_contains($sql, 'SELECT h.id FROM host') ? false : [];

		try {
			alarmmanager_poller_bottom();
			expect($GLOBALS['alarmmanager_test_log'])->toContain('missing plugin tables recreated; processing resumes next cycle');
			expect(alarmmanager_schema_ready())->toBeTrue();
		} finally {
			unset($GLOBALS['database_last_error'], $GLOBALS['alarmmanager_test_query_handler']);
		}
	});

	it('does not stop drain on outbox maintenance failure', function (): void {
		alarmmanager_test_load('includes/polling.php');
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql) => str_contains($sql, 'SELECT o.id FROM plugin_alarmmanager_sync_outbox') ? false : [];

		try {
			alarmmanager_poller_bottom();
			expect($GLOBALS['alarmmanager_test_log'])->toContain('sync outbox maintenance failed; history retained');
			expect($GLOBALS['alarmmanager_test_workers'])->toHaveCount(2);
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}
	});
});
