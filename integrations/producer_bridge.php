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

// Copied into each patched producer. Deliberately independent of Alarm Manager files/lifecycle.
if (!class_exists('AlarmManagerProducerBridge', false)) {
	final class AlarmManagerProducerBridge {
		public static function validate(array $definition): array {
			if (array_diff(array_keys($definition), ['mode', 'profile_id', 'channels', 'complete_history'])) {
				throw new InvalidArgumentException('invalid_producer_configuration');
			}
			// Accept and discard retired mode/profile keys when reading saved configurations.
			$mode     = $definition['mode'] ?? 'centralized';
			$channels = $definition['channels'] ?? [];

			if (!in_array($mode, ['legacy', 'observe', 'centralized'], true) || !is_array($channels) || !array_is_list($channels) || array_diff($channels, ['email', 'script', 'ticket']) || !is_bool($definition['complete_history'] ?? false)) {
				throw new InvalidArgumentException('invalid_producer_configuration');
			}

			return ['channels' => array_values(array_unique($channels)), 'complete_history' => $definition['complete_history'] ?? false];
		}
		public static function configuration(string $source, int $resource, int $template = 0): array {
			if (!preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,31}\z/D', $source)) {
				throw new InvalidArgumentException('invalid_producer');
			}
			$rows = db_fetch_assoc_prepared('SELECT scope, resource_id, definition FROM plugin_alarmmanager_producer_config WHERE source = ? AND ((scope = ? AND resource_id = ?) OR (scope = ? AND resource_id = ?) OR (scope = ? AND resource_id = 0))', [$source, 'resource', $resource, 'template', $template, 'default'], false);

			if (!is_array($rows)) {
				throw new RuntimeException('producer_configuration_unavailable');
			}
			$definitions = [];

			foreach ($rows as $row) {
				$definitions[$row['scope']] = self::validate(json_decode($row['definition'], true, 8, JSON_THROW_ON_ERROR));
			}

			return $definitions['resource'] ?? ($template > 0 ? ($definitions['template'] ?? null) : null) ?? $definitions['default'] ?? self::validate([]);
		}
		public static function text(string $value, int $limit): string {
			if (!preg_match('//u', $value)) {
				throw new InvalidArgumentException('invalid_producer_text');
			}
			$value = substr($value, 0, $limit);

			while ($value !== '' && !preg_match('//u', $value)) {
				$value = substr($value, 0, -1);
			}

			return $value;
		}
		/** Snapshot only safe device fields; retries reuse the saved event rather than refresh metadata.
		 * @param array<string, mixed> $host
		 *
		 * @return array<string, mixed>
		 */
		public static function deviceDetails(array $host, int $collector): array {
			if (!empty($host['id'])) {
				$host += self::row('SELECT location, external_id, snmp_sysLocation, snmp_sysContact, snmp_sysName, snmp_sysUpTimeInstance, status_fail_date, status_rec_date, status_last_error FROM host WHERE id = ?', [(int) $host['id']]);
			}
			$name   = self::row('SELECT name FROM poller WHERE id = ?', [$collector]);
			$fields = ['collector_name' => (string) ($name['name'] ?? '')];

			foreach (['cacti_location' => 'location', 'location' => 'snmp_sysLocation', 'contact' => 'snmp_sysContact', 'sysname' => 'snmp_sysName', 'external_id' => 'external_id', 'status_last_error' => 'status_last_error', 'snmp_sysUpTimeInstance' => 'snmp_sysUpTimeInstance'] as $key => $column) {
				$fields[$key] = self::text((string) ($host[$column] ?? ''), $key === 'status_last_error' ? 2048 : 512);
			}
			$ticks            = (int) ($host['snmp_sysUpTimeInstance'] ?? 0);
			$seconds          = intdiv(max(0, $ticks), 100);
			$fields['uptime'] = $ticks > 0 ? sprintf('%dd %dh %dm %ds', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60) : '';

			foreach (['status_fail_date', 'status_rec_date'] as $column) {
				$value           = $host[$column] ?? 0;
				$epoch           = is_int($value) || ctype_digit((string) $value) ? (int) $value : (int) (self::row('SELECT UNIX_TIMESTAMP(?) AS epoch', [(string) $value])['epoch'] ?? 0);
				$fields[$column] = $epoch > 0 ? gmdate('Y-m-d\TH:i:s\Z', $epoch) : '';
			}

			return $fields;
		}
		public static function owns(array $decision, string $channel): bool {
			return ($decision['owned'] ?? false) === true && in_array($channel, $decision['channels'] ?? [], true);
		}
		private static function write(string $sql, array $params = []): void {
			if (!db_execute_prepared($sql, $params, false)) {
				throw new RuntimeException('producer_storage_failure');
			}
		}
		private static function row(string $sql, array $params = []): array {
			$rows = db_fetch_assoc_prepared($sql, $params, false);

			if (!is_array($rows)) {
				throw new RuntimeException('producer_storage_failure');
			}

			return $rows[0] ?? [];
		}
		private static function decision(array $row): array {
			return ['owned' => $row['status'] === 'accepted', 'status' => $row['status'], 'channels' => json_decode($row['channels'], true, 4, JSON_THROW_ON_ERROR)];
		}
		private static function fallback(string $receipt): array {
			self::write("UPDATE plugin_alarmmanager_producer_receipts SET status = 'legacy', updated_at = UTC_TIMESTAMP(6) WHERE receipt = ? AND status = 'pending'", [$receipt]);
			$row = self::row('SELECT status, channels FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

			if (!$row) {
				throw new RuntimeException('producer_receipt_unavailable');
			}

			return self::decision($row);
		}
		/** Recovery never invokes source delivery: only retry still-pending saved envelopes. */
		public static function retry(string $receipt, ?callable $submit = null): string {
			if (!preg_match('/\A[a-f0-9]{64}\z/D', $receipt)) {
				throw new InvalidArgumentException('invalid_producer_receipt');
			}
			$row = self::row('SELECT status, envelope FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

			if (!$row) {
				throw new RuntimeException('producer_receipt_unavailable');
			}

			if ($row['status'] !== 'pending') {
				return $row['status'];
			}

			$envelope = json_decode($row['envelope'], true, 32, JSON_THROW_ON_ERROR);

			if ($submit !== null) {
				$submit($envelope);
			} elseif (function_exists('api_plugin_is_enabled') && api_plugin_is_enabled('alarmmanager') && function_exists('api_plugin_hook_function')) {
				api_plugin_hook_function('alarmmanager_submit', $envelope);
			}

			return self::row('SELECT status FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt])['status'];
		}
		/** notification identity is producer-owned, stable across submission retries, and contains no credentials. */
		public static function publish(string $source, int $resource, int $template, string $identity, array $input): array {
			global $config;
			$legacy        = ['owned' => false, 'channels' => [], 'status' => 'legacy'];
			$started       = false;
			$locked        = false;
			$reserved      = false;
			$registered    = null;
			$receipt       = hash('sha256', $source . '|' . ($config['poller_id'] ?? 1) . '|' . $resource . '|' . $identity);
			$key           = hash('sha256', $source . '|' . ($config['poller_id'] ?? 1) . '|' . $resource . '|' . ($input['stream_suffix'] ?? ''));
			$lock          = 'am-producer:' . substr($key, 0, 48);
			$task          = 'producer_' . substr($key, 0, 31);
			$taskid        = (int) ($config['poller_id'] ?? 1);

			try {
				$transaction = db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false);

				if ($transaction === false || $transaction === null) {
					return $legacy;
				}

				if ((int) $transaction !== 0) {
					$known = self::row('SELECT status, channels, envelope FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

					return $known && $known['status'] !== 'pending' ? self::decision($known) : $legacy;
				}
				// A producer can publish from a web request, so an abandoned entry expires on age
				// alone: soon while the receipt is prepared, and after the longer submission
				// lease once the hook, which cannot renew, has started.
				$registered = alarmmanager_task_lock($task, $taskid, 2, ALARMMANAGER_TASK_TIMEOUT);
				$acquired   = $registered === null ? db_fetch_cell_prepared('SELECT GET_LOCK(?, 2)', [$lock], '', false) : (int) $registered;

				if ($acquired === false || $acquired === null) {
					return $legacy;
				}

				if ((int) $acquired !== 1) {
					return ['owned' => true, 'channels' => ['email', 'script', 'ticket'], 'status' => 'busy'];
				}
				$locked = true;
				$row    = self::row('SELECT status, envelope, channels, stream_key FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

				if ($row && $row['status'] !== 'pending') {
					return self::decision($row);
				}
				$reserved      = (bool) $row;
				$envelope      = $row ? json_decode($row['envelope'], true, 32, JSON_THROW_ON_ERROR) : [];
				$settings      = self::configuration($source, $resource, $template);

				if (!$row && (($input['suppressed'] ?? false) && !$settings['complete_history'] && $input['transition'] !== 'recovered')) {
					return $legacy;
				}

				if (!$row) {
					if (!function_exists('api_plugin_is_enabled') || !api_plugin_is_enabled('alarmmanager') || !function_exists('api_plugin_hook_function')) {
						return $legacy;
					}
					// Preserve existing producer stream identities after removing mode selection.
					$mode   = 'centralized';
					$stream = hash('sha256', $source . '|' . ($config['poller_id'] ?? 1) . '|' . $resource . '|' . ($input['stream_suffix'] ?? '') . '|' . $mode);
					self::write('START TRANSACTION');
					$started = true;
					self::write('INSERT INTO plugin_alarmmanager_producer_streams (stream_key, updated_at) VALUES (?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE stream_key = stream_key', [$stream]);
					$state   = self::row('SELECT sequence, episode_id, active, severity FROM plugin_alarmmanager_producer_streams WHERE stream_key = ? FOR UPDATE', [$stream]);
					$kind    = $input['transition'];
					$episode = $state['episode_id'];

					if ($kind === 'updated' && !(bool) $state['active']) {
						$kind = 'raised';
					}

					if ($kind === 'raised') {
						if ((bool) $state['active']) {
							if (($input['fresh_raise'] ?? false) && $state['severity'] === $input['severity']) {
								$episode = bin2hex(random_bytes(16));
							} else {
								$kind = ($input['repeat'] ?? false) ? 'reminder' : 'updated';
							}
						} else {
							$episode = bin2hex(random_bytes(16));
						}
					}

					if ($episode === '' || $kind === 'occurrence') {
						$episode = bin2hex(random_bytes(16));
					}
					$sequence = (int) $state['sequence'] + 1;
					$event    = ['event_id' => $receipt, 'source' => $source, 'source_instance' => 'cacti-poller-' . (int) ($config['poller_id'] ?? 1),
						'resource_id'          => (string) $resource, 'alarm_key' => $source . ':' . $resource . ':' . ($input['stream_suffix'] ?? ''),
						'episode_id'           => $episode, 'sequence' => $sequence, 'transition' => $kind, 'severity' => $input['severity'],
						'occurred_at'          => $input['occurred_at'], 'collector_id' => (int) ($config['poller_id'] ?? 1),
						'device'               => array_replace($input['device'], self::deviceDetails(array_intersect_key($input['device'], ['id' => true]), (int) ($config['poller_id'] ?? 1))), 'summary' => self::text($input['summary'], 512), 'details' => self::text($input['details'] ?? '', 16384),
						'context'              => ['rule_name' => self::text($input['rule_name'] ?? $input['summary'], 512), 'rule_type' => $input['rule_type'] ?? $source,
							'source_suppressed'                   => $input['suppressed'] ?? false, 'suppression_reason' => $input['suppression_reason'] ?? '', 'source_notification_channels' => $settings['channels']]];

					if (isset($input['metric_value'])) {
						$event['context']['metric_value'] = (string) $input['metric_value'];
					}

					$envelope = ['contract_version' => 1, 'status' => 'unhandled', 'event' => $event, 'producer_receipt' => $receipt];

					self::write('UPDATE plugin_alarmmanager_producer_streams SET sequence = ? WHERE stream_key = ?', [$sequence, $stream]);
					self::write('INSERT INTO plugin_alarmmanager_producer_receipts (receipt, source, stream_key, envelope, channels, created_at, updated_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$receipt, $source, $stream, json_encode($envelope, JSON_THROW_ON_ERROR), json_encode($settings['channels'], JSON_THROW_ON_ERROR)]);
					self::write('COMMIT');
					$started  = false;
					$reserved = true;
					$row      = ['status' => 'pending', 'envelope' => json_encode($envelope, JSON_THROW_ON_ERROR), 'channels' => json_encode($settings['channels'], JSON_THROW_ON_ERROR)];
				}
				$envelope = json_decode($row['envelope'], true, 32, JSON_THROW_ON_ERROR);

				// The hook can run long; renew first. A lost entry may have a successor, which
				// publishes this stream: report busy and leave the pending receipt to retry.
				if ($registered && !alarmmanager_task_renew($task, $taskid, ALARMMANAGER_TASK_SUBMIT_TIMEOUT)) {
					return ['owned' => true, 'channels' => ['email', 'script', 'ticket'], 'status' => 'busy'];
				}

				if (function_exists('api_plugin_is_enabled') && api_plugin_is_enabled('alarmmanager') && function_exists('api_plugin_hook_function')) {
					// Ignore truthy values and claimed acceptance: the committed receipt is authoritative.
					api_plugin_hook_function('alarmmanager_submit', $envelope);
				}
				$saved = self::row('SELECT status, channels FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

				if ($saved && $saved['status'] !== 'pending') {
					return self::decision($saved);
				}

				return self::fallback($receipt);
			} catch (Throwable $error) {
				if ($started) {
					try {
						self::write('ROLLBACK');
					} catch (Throwable $ignored) {
					}
				}

				// A hook can throw after committing. Recover ownership from its atomic receipt.
				if ($locked && $reserved) {
					try {
						$saved = self::row('SELECT status, channels FROM plugin_alarmmanager_producer_receipts WHERE receipt = ?', [$receipt]);

						if ($saved && $saved['status'] !== 'pending') {
							return self::decision($saved);
						}

						return self::fallback($receipt);
					} catch (Throwable $ignored) {
						if (function_exists('cacti_log')) {
							cacti_log('ERROR: Alarm Manager producer ownership is unknown; retry pending producer receipts after database recovery.', false, 'ALARMMANAGER');
						}

						return ['owned' => ($envelope['mode'] ?? 'centralized') === 'centralized', 'channels' => json_decode($row['channels'] ?? '[]', true, 4, JSON_THROW_ON_ERROR), 'status' => 'ownership_unknown'];
					}
				}

				return $legacy;
			} finally {
				if ($locked) {
					try {
						if ($registered !== null) {
							alarmmanager_task_unlock($task, $taskid);
						} else {
							db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock], '', false);
						}
					} catch (Throwable $ignored) {
					}
				}
			}
		}
	}
}

if (!defined('ALARMMANAGER_TASK_TIMEOUT')) {
	// Seconds before a producer stream's registry entry counts as abandoned.
	define('ALARMMANAGER_TASK_TIMEOUT', 60);
}

if (!defined('ALARMMANAGER_TASK_SUBMIT_TIMEOUT')) {
	// The lease taken for the submit hook, which runs without renewing it.
	define('ALARMMANAGER_TASK_SUBMIT_TIMEOUT', 300);
}

if (!function_exists('alarmmanager_task_lock')) {
	/**
	 * Hold an Alarm Manager task in Cacti's process registry instead of a named lock.
	 *
	 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
	 * the same lock (Cacti/plugin_syslog#502). The registry is a table in the
	 * Cacti database; once it is InnoDB with a unique task key, its insert admits
	 * one holder across the cluster. That holds only on a Cacti whose registry
	 * records each row's host and whose poller maintenance prunes only its own
	 * host's rows: Cacti 1.2.x prunes every row whose pid is not alive locally,
	 * including another host's live holder (Cacti/cacti#9360). Elsewhere the
	 * caller keeps its named lock.
	 *
	 * The holder is the registry row this process inserted, identified by its
	 * id: renewal and release key on that id, so a holder whose entry was
	 * retired cannot touch its successor's, even one with the same pid on
	 * another host. The row is released in the caller's `finally` and, should
	 * the process end without reaching it, at shutdown.
	 *
	 * A holder is never signalled, and register_process_start() is not used: it
	 * treats a holder running another script as dead and signals a holder that
	 * outlives its timeout. An entry older than $timeout seconds is retired, so
	 * $timeout must exceed the longest stretch between renewals. A killed
	 * holder's entry is freed after that timeout, so keep it short and renew.
	 *
	 * @param string $task    Task name (at most 40 characters), unique among Alarm Manager tasks.
	 * @param int    $taskid  The collector whose data the task protects.
	 * @param int    $wait    Seconds to wait for another holder; 0 tries once.
	 * @param int    $timeout Seconds after which the entry counts as abandoned.
	 *
	 * @return bool|null Whether the task was acquired, or null when the caller
	 *                   must use its named lock.
	 */
	function alarmmanager_task_lock(string $task, int $taskid, int $wait, int $timeout): ?bool {
		if (!alarmmanager_task_registry_ready()) {
			return null;
		}

		$clock    = $GLOBALS['alarmmanager_task_lock_clock'] ?? 'alarmmanager_task_lock_clock';
		$deadline = $clock(0) + $wait;

		while (true) {
			if (alarmmanager_task_register($task, $taskid, $timeout)) {
				return true;
			}

			$swept = alarmmanager_task_write('DELETE FROM processes
				WHERE tasktype = ? AND taskname = ? AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['alarmmanager', $task, $taskid]) > 0;

			if ($swept && alarmmanager_task_register($task, $taskid, $timeout)) {
				return true;
			}

			if ($clock(0) >= $deadline) {
				return false;
			}

			$clock(250000);
		}
	}

	/**
	 * Pause, then read the time, for alarmmanager_task_lock(). Unit tests put a
	 * fake clock in $GLOBALS['alarmmanager_task_lock_clock'] so a wait costs no
	 * real time.
	 *
	 * @param int $usec Microseconds to pause; 0 only reads the time.
	 *
	 * @return float The current Unix time.
	 */
	function alarmmanager_task_lock_clock(int $usec): float {
		usleep($usec);

		return microtime(true);
	}

	/**
	 * Run one registry write without waiting for a row lock, returning the rows
	 * it affected. A conflict fails at once instead of after
	 * innodb_lock_wait_timeout, so the caller's wait bounds the contention.
	 *
	 * @param string       $sql    The write.
	 * @param array<mixed> $params Its parameters.
	 *
	 * @phpstan-impure
	 */
	function alarmmanager_task_write(string $sql, array $params): int {
		if (!db_execute_prepared('SET STATEMENT innodb_lock_wait_timeout = 0 FOR ' . $sql, $params)) {
			return 0;
		}

		return (int) db_affected_rows();
	}

	/**
	 * Release a task taken by alarmmanager_task_lock(). Only the row this
	 * process inserted is removed.
	 *
	 * @param string $task   Task name passed to alarmmanager_task_lock().
	 * @param int    $taskid Task id passed to alarmmanager_task_lock().
	 */
	function alarmmanager_task_unlock(string $task, int $taskid): void {
		$id = $GLOBALS['alarmmanager_task_rows'][$task . ':' . $taskid] ?? 0;
		unset($GLOBALS['alarmmanager_task_rows'][$task . ':' . $taskid], $GLOBALS['alarmmanager_task_owners'][$task . ':' . $taskid]);

		if ($id > 0) {
			db_execute_prepared('DELETE FROM processes
				WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?',
				[$id, 'alarmmanager', $task, $taskid]);
		}
	}

	/**
	 * Restart the expiry of a task this process holds.
	 *
	 * @param string   $task    Task name passed to alarmmanager_task_lock().
	 * @param int      $taskid  Task id passed to alarmmanager_task_lock().
	 * @param int|null $timeout A new expiry in seconds for the next stretch of work, or null to keep the current one.
	 *
	 * @return bool False when the entry is gone: it expired and may have a successor.
	 */
	function alarmmanager_task_renew(string $task, int $taskid, ?int $timeout = null): bool {
		$id = $GLOBALS['alarmmanager_task_rows'][$task . ':' . $taskid] ?? 0;

		if ($id <= 0) {
			return false;
		}

		// Cacti connects with FOUND_ROWS, so an entry renewed within the same second still counts.
		if ($timeout === null) {
			return alarmmanager_task_write('UPDATE processes
				SET started = NOW(), last_update = NOW()
				WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?',
				[$id, 'alarmmanager', $task, $taskid]) > 0;
		}

		return alarmmanager_task_write('UPDATE processes
			SET started = NOW(), last_update = NOW(), timeout = ?
			WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ?',
			[$timeout, $id, 'alarmmanager', $task, $taskid]) > 0;
	}

	/**
	 * Release every task this process still holds. Registered as a shutdown
	 * function by the first successful registration, so a holder that ends
	 * without reaching its `finally` (exit() or a fatal error) frees its row
	 * at once instead of after its timeout.
	 *
	 * A forked child inherits this function and the parent's rows, so only rows
	 * this pid registered are released. A transaction the holder left open is
	 * rolled back first; a release inside it would be undone on disconnect.
	 */
	function alarmmanager_task_release_all(): void {
		$pid  = (int) getmypid();
		$keys = array_keys(array_filter($GLOBALS['alarmmanager_task_owners'] ?? [], static fn ($owner): bool => $owner === $pid));

		if (!$keys) {
			return;
		}

		try {
			if ((int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false) !== 0) {
				db_execute_prepared('ROLLBACK', [], false);
			}
		} catch (Throwable $ignored) {
		}

		foreach ($keys as $key) {
			$split = (int) strrpos((string) $key, ':');

			try {
				alarmmanager_task_unlock(substr((string) $key, 0, $split), (int) substr((string) $key, $split + 1));
			} catch (Throwable $ignored) {
			}
		}
	}

	/**
	 * Whether the registry can admit exactly one holder across a cluster: the
	 * core registry must be host-aware (Cacti/cacti#9360), and its table InnoDB
	 * with the unique task key.
	 */
	function alarmmanager_task_registry_ready(): bool {
		global $config;

		$host = $GLOBALS['alarmmanager_task_registry_hostname'] ?? 'cacti_process_registry_hostname';

		// A producer can load this bridge before Cacti has loaded its poller library.
		if (!function_exists($host) && isset($config['base_path']) && is_file($config['base_path'] . '/lib/poller.php')) {
			include_once($config['base_path'] . '/lib/poller.php');
		}

		// Cacti 1.2.x poller maintenance prunes other hosts' live entries.
		if (!function_exists($host)) {
			return false;
		}

		$core = $GLOBALS['alarmmanager_task_registry_core'] ?? 'cacti_process_registry_ensure_table';

		if (function_exists($core)) {
			return (bool) $core();
		}

		// A 1.3.0 upgrade converts the table; until then the named lock is kept.
		return alarmmanager_task_registry_converted();
	}

	/**
	 * Whether the processes table is InnoDB with the unique `task` key, the
	 * check the README gives. The answer is cached for the process in
	 * $GLOBALS['alarmmanager_task_registry_converted']; unset it to check again.
	 */
	function alarmmanager_task_registry_converted(): bool {
		if (!isset($GLOBALS['alarmmanager_task_registry_converted'])) {
			$state = db_fetch_row_prepared("SELECT t.ENGINE AS engine,
				(SELECT COUNT(*)
					FROM information_schema.STATISTICS AS s
					WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
					AND s.TABLE_NAME = t.TABLE_NAME
					AND s.INDEX_NAME = 'task'
					AND s.NON_UNIQUE = 0) AS task_key
				FROM information_schema.TABLES AS t
				WHERE t.TABLE_SCHEMA = SCHEMA()
				AND t.TABLE_NAME = 'processes'",
				[], false);

			$GLOBALS['alarmmanager_task_registry_converted'] = is_array($state) && strcasecmp((string) ($state['engine'] ?? ''), 'InnoDB') === 0 && (int) ($state['task_key'] ?? 0) === 3;
		}

		return $GLOBALS['alarmmanager_task_registry_converted'];
	}

	/**
	 * Register this process on a task through Cacti's register_process(), which
	 * reports its insert and records the host, and remember the id of the row
	 * the winning insert created on this connection; a later lookup could find
	 * a successor's row.
	 *
	 * @return bool True only when this insert won.
	 *
	 * @phpstan-impure
	 */
	function alarmmanager_task_register(string $task, int $taskid, int $timeout): bool {
		if (!register_process('alarmmanager', $task, $taskid, (int) getmypid(), $timeout)) {
			return false;
		}

		$id = (int) db_fetch_insert_id();

		// Without its id the row can not be released safely; it expires on age.
		if ($id <= 0) {
			if (function_exists('cacti_log')) {
				cacti_log(sprintf('WARNING: Alarm Manager task %s:%d was registered, but its process registry row id is unavailable.', $task, $taskid), false, 'ALARMMANAGER');
			}

			return false;
		}

		$GLOBALS['alarmmanager_task_rows'][$task . ':' . $taskid]   = $id;
		$GLOBALS['alarmmanager_task_owners'][$task . ':' . $taskid] = (int) getmypid();

		if (empty($GLOBALS['alarmmanager_task_shutdown'])) {
			$GLOBALS['alarmmanager_task_shutdown'] = true;
			register_shutdown_function('alarmmanager_task_release_all');
		}

		return true;
	}
}
