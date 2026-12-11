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
require_once(__DIR__ . '/runtime.php');

/**
 * Unconditional audit trail, independent of rule routing: every event that reaches
 * alarmmanager_route_event() is a candidate, whether or not any rule matches it.
 * Defaults to disabled; read fresh per event so a saved change takes effect immediately.
 * @return array{enabled: bool, target: string, path: ?string, max_bytes: int}
 */
function alarmmanager_event_log_settings(): array {
	$row           = alarmmanager_db_row('SELECT h.definition FROM plugin_alarmmanager_configuration_history AS h JOIN plugin_alarmmanager_schema AS s ON s.config_revision = h.revision WHERE s.id = 1');
	$configuration = isset($row['definition']) ? json_decode($row['definition'], true, 24, JSON_THROW_ON_ERROR) : [];

	return ($configuration['event_log'] ?? []) + ['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800];
}
/**
 * The JSON Lines record: fixed fields Splunk and similar tools can index directly,
 * built from the event data already validated by alarmmanager_validate_event().
 * @param  array<string, mixed> $event
 * @return array<string, mixed>
 */
function alarmmanager_event_log_record(array $event): array {
	$device = $event['device'] ?? [];

	return ['logged_at'     => gmdate('Y-m-d\TH:i:s\Z'), 'occurred_at' => $event['occurred_at'] ?? null, 'event_id' => $event['event_id'] ?? null,
		'source'               => $event['source'] ?? null, 'transition' => $event['transition'] ?? null, 'severity' => $event['severity'] ?? null,
		'episode_id'           => $event['episode_id'] ?? null, 'alarm_key' => $event['alarm_key'] ?? null, 'resource_id' => $event['resource_id'] ?? null,
		'collector_id'         => $event['collector_id'] ?? null, 'summary' => $event['summary'] ?? null,
		'device'               => ['id' => $device['id'] ?? null, 'hostname' => $device['hostname'] ?? null, 'description' => $device['description'] ?? null, 'location' => $device['location'] ?? null]];
}
/**
 * Absolute path, parent directory must already exist (the plugin never creates
 * directories for this), and the resolved directory must sit outside both the
 * plugin's own tree and Cacti's web root so the log can never become web-servable.
 * Re-checked against live disk state on every write: configuration_save only
 * confirms the path looks like a path, not that the filesystem still agrees.
 */
function alarmmanager_event_log_path_validate(string $path): string {
	global $config;

	// A trailing separator makes is_link() follow a symlink-to-file here, yet the
	// basename()/dirname() split below drops it; reject it so the symlink check is honest.
	if (!str_starts_with($path, '/') || str_ends_with($path, '/') || is_link($path)) {
		throw new RuntimeException('invalid_event_log_path');
	}
	$directory = realpath(dirname($path));
	$name      = basename($path);

	// A name PHP or a web server would execute or obey is never a log, wherever it lives.
	if (!$directory || $name === '' || preg_match('/\.(php\d*|pht|phtml|phar|inc|shtml|cgi|pl|py)$|^\.ht|^\.user\.ini$/i', $name)) {
		throw new RuntimeException('invalid_event_log_path');
	}
	$resolved = $directory . '/' . $name;

	// Re-check the exact pathname that will be opened: a symlink the trailing-slash case
	// could have masked, and any existing non-regular target (FIFO, device, directory)
	// whose append would block the holding transaction or corrupt the log.
	if (is_link($resolved) || (file_exists($resolved) && !is_file($resolved))) {
		throw new RuntimeException('invalid_event_log_path');
	}
	// Cacti's web root is the running base_path, not the plugin's physical ancestors, so a
	// symlinked plugin checkout cannot route the log into a web-servable directory.
	$forbidden = array_filter([realpath(__DIR__ . '/..'), realpath((string) ($config['base_path'] ?? ''))]);

	foreach ($forbidden as $root) {
		if (str_starts_with($directory . '/', $root . '/')) {
			throw new RuntimeException('invalid_event_log_path');
		}
	}

	return $resolved;
}
/** Rotates one backup (path.1) past the size threshold; called with the write lock already held. */
function alarmmanager_event_log_rotate(string $path, int $max_bytes): void {
	clearstatcache(true, $path);

	// The common case is the very first write, when there is nothing to rotate yet.
	if (!is_file($path) || filesize($path) < $max_bytes) {
		return;
	}
	$backup = $path . '.1';

	// A non-regular backup target can never be replaced, and any other rename failure (an
	// unwritable directory) must stop the append rather than let the file grow past its limit
	// unchecked; the caller reports and skips it.
	if ((file_exists($backup) && !is_file($backup)) || !@rename($path, $backup)) {
		throw new RuntimeException('event_log_rotate_failed');
	}
}
/**
 * Best effort: a full disk, a revoked path or a permissions change must never
 * stop alarm processing, so failures are logged and swallowed here, not thrown.
 * @param array<string, mixed> $event
 */
function alarmmanager_event_log_write(array $event): void {
	try {
		$settings = alarmmanager_event_log_settings();

		if (!$settings['enabled']) {
			return;
		}
		// Hex-escape markup so event text can never form a script or PHP tag in the file.
		$line = json_encode(alarmmanager_event_log_record($event), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

		if ($settings['target'] === 'cacti_log') {
			cacti_log($line, false, 'ALARMMANAGER-EVENT');

			return;
		}

		if (!is_string($settings['path'])) {
			throw new RuntimeException('event_log_path_unset');
		}
		alarmmanager_event_log_append(alarmmanager_event_log_path_validate($settings['path']), $line, (int) $settings['max_bytes']);
	} catch (Throwable $error) {
		alarmmanager_log('Event log write skipped: ' . $error->getMessage());
	}
}
/**
 * Rotate if needed, then append one line under an exclusive lock. Separated from the public
 * writer so the rotation and short-write paths can be exercised directly; the caller has
 * already validated $path against live disk state.
 */
function alarmmanager_event_log_append(string $path, string $line, int $max_bytes): void {
	// A dedicated lock file sidesteps the hazard of locking a handle whose
	// underlying inode rotate() then renames out from under it. It lives in a
	// private directory under the system temp directory rather than beside the
	// log, so a destination whose directory allows appending to one pre-existing
	// file but nothing else still works, and another local user cannot plant a
	// link at its name.
	$lock = @fopen(alarmmanager_event_log_lock_directory() . '/' . hash('sha256', $path) . '.lock', 'cb');

	if (!is_resource($lock)) {
		throw new RuntimeException('event_log_lock_failed');
	}

	try {
		if (!flock($lock, LOCK_EX)) {
			throw new RuntimeException('event_log_lock_failed');
		}

		alarmmanager_event_log_rotate($path, $max_bytes);
		$handle = @fopen($path, 'ab');

		if (!is_resource($handle)) {
			throw new RuntimeException('event_log_open_failed');
		}

		try {
			// The path was checked before opening; a link swapped in since then is refused here.
			if (!alarmmanager_event_log_opened_is_path($handle, $path)) {
				throw new RuntimeException('event_log_open_failed');
			}

			if (@fwrite($handle, $line . "\n") !== strlen($line) + 1) {
				throw new RuntimeException('event_log_write_failed');
			}
		} finally {
			fclose($handle);
		}
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
}

/**
 * A directory only this account can use, holding the event log lock files:
 * created 0700 on first use and refused when it is a link, is not this
 * account's, or is open to group or others.
 */
function alarmmanager_event_log_lock_directory(): string {
	$uid       = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
	$directory = sys_get_temp_dir() . '/alarmmanager-eventlog-' . $uid;

	if (!is_dir($directory)) {
		@mkdir($directory, 0700);
	}
	clearstatcache(true, $directory);
	$state = @lstat($directory);

	if ($state === false || ($state['mode'] & 0170000) !== 0040000 || ($state['mode'] & 0077) !== 0 || $state['uid'] !== $uid) {
		throw new RuntimeException('event_log_lock_failed');
	}

	return $directory;
}
/**
 * Whether an opened handle is the regular file now named by $path, not a link
 * or another file swapped in between the path check and the open.
 * @param resource $handle
 */
function alarmmanager_event_log_opened_is_path($handle, string $path): bool {
	$opened = fstat($handle);
	clearstatcache(true, $path);
	$named = @lstat($path);

	return $opened !== false && $named !== false && ($named['mode'] & 0170000) === 0100000 && $opened['dev'] === $named['dev'] && $opened['ino'] === $named['ino'];
}
