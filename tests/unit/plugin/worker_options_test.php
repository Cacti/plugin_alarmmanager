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

describe('Worker entry point', function (): void {
	it('keeps its own options when Cacti defines the $settings global', function (): void {
		// cli_check.php is resolved relative to the worker, so run a copy inside a stub Cacti tree.
		$root = sys_get_temp_dir() . '/alarmmanager-worker-' . bin2hex(random_bytes(4));
		$dir  = $root . '/plugins/alarmmanager/includes';
		mkdir($dir, 0700, true);
		mkdir($root . '/include', 0700);
		file_put_contents($root . '/include/cli_check.php', "<?php\n\$settings = ['general' => ['poller_interval' => []]];\n");
		file_put_contents($dir . '/schema.php', "<?php\nfunction alarmmanager_schema_ensure(): bool { return true; }\n");
		file_put_contents($dir . '/workers.php', "<?php\nfunction alarmmanager_log(string \$m): void {}\nfunction alarmmanager_worker_loop(string \$role, array \$options, callable \$stop): int { print json_encode([\$role, \$options]); return 0; }\n");
		copy(__DIR__ . '/../../../includes/worker.php', $dir . '/worker.php');

		try {
			exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/worker.php') . ' --role=delivery --once --max-jobs=7 2>&1', $output, $code);
		} finally {
			exec('rm -rf ' . escapeshellarg($root));
		}

		expect($code)->toBe(0);
		expect(json_decode(implode("\n", $output), true))->toBe(['delivery', ['once' => true, 'max_jobs' => 7, 'max_seconds' => 30, 'lease_seconds' => 180, 'idle_ms' => 250]]);
	})->skip(!function_exists('pcntl_async_signals'), 'the worker requires pcntl');
});
