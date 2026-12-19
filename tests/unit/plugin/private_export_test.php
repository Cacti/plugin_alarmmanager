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

describe('Private export', function (): void {
	$root = '';

	beforeEach(function () use (&$root): void {
		alarmmanager_test_load('includes/remote.php');
		$root = sys_get_temp_dir() . '/alarmmanager_export_' . bin2hex(random_bytes(5));
		mkdir($root, 0700);
		chmod($root, 0700);
	});

	afterEach(function () use (&$root): void {
		foreach (glob($root . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
			if (basename($entry) !== '.' && basename($entry) !== '..') {
				is_dir($entry) && !is_link($entry) ? rmdir($entry) : unlink($entry);
			}
		}
		@rmdir($root);
	});

	$reject = static function (string $path, string $code): void {
		expect(static function () use ($path): void {
			alarmmanager_remote_private_write($path, '{"credentials":"DUMMY"}');
		})->toThrow(RuntimeException::class, $code);
	};

	it('writes a new owner-only file', function () use (&$root): void {
		alarmmanager_remote_private_write($root . '/bundle.json', '{"credentials":"DUMMY"}');
		expect(file_get_contents($root . '/bundle.json'))->toBe('{"credentials":"DUMMY"}');
		expect(fileperms($root . '/bundle.json') & 0777)->toBe(0600);
	});

	it('refuses a planted symlink and creates nothing through it', function () use (&$root, $reject): void {
		$target = $root . '/planted-target.json';
		symlink($target, $root . '/bundle.json');
		$reject($root . '/bundle.json', 'private_output_invalid');
		expect(file_exists($target))->toBeFalse();
	});

	it('never overwrites an existing file', function () use (&$root, $reject): void {
		file_put_contents($root . '/bundle.json', 'original');

		// Count every diagnostic, including ones silenced with @, because a strict runner fails on them.
		$seen = [];
		set_error_handler(static function (int $number, string $message) use (&$seen): bool {
			$seen[] = $message;

			return true;
		});

		try {
			$reject($root . '/bundle.json', 'private_output_invalid');
		} finally {
			restore_error_handler();
		}
		expect($seen)->toBe([]);
		expect(file_get_contents($root . '/bundle.json'))->toBe('original');
	});

	it('refuses a directory other accounts can modify', function () use (&$root, $reject): void {
		// Group write is enough to plant a link, and it shares the mask test with the world bit. The test never grants access to others.
		foreach ([0770, 0720] as $mode) {
			chmod($root, $mode);
			$reject($root . '/bundle.json', 'private_output_directory_required');
		}
		expect(file_exists($root . '/bundle.json'))->toBeFalse();
	});

	it('verifies that the open handle is the file named at the path', function () use (&$root): void {
		file_put_contents($root . '/named.json', 'a');
		file_put_contents($root . '/other.json', 'b');
		$other = fopen($root . '/other.json', 'rb');

		try {
			expect(static function () use ($other, $root): void {
				alarmmanager_remote_private_verify($other, $root . '/other.json');
			})->not->toThrow(Exception::class);

			foreach ([$root . '/named.json', $root . '/missing.json'] as $path) {
				expect(static function () use ($other, $path): void {
					alarmmanager_remote_private_verify($other, $path);
				})->toThrow(RuntimeException::class, 'private_output_invalid');
			}
			link($root . '/other.json', $root . '/linked.json');
			expect(static function () use ($other, $root): void {
				alarmmanager_remote_private_verify($other, $root . '/other.json');
			})->toThrow(RuntimeException::class);
		} finally {
			fclose($other);
		}
	});

	it('refuses relative paths and the plugin tree', function () use ($reject): void {
		$reject('bundle.json', 'private_output_outside_plugin_required');
		$reject(dirname(__DIR__, 3) . '/bundle.json', 'private_output_outside_plugin_required');
		expect(file_exists(dirname(__DIR__, 3) . '/bundle.json'))->toBeFalse();
	});
});
