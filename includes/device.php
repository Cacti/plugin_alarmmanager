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
require_once(__DIR__ . '/events.php');
require_once(__DIR__ . '/routing.php');
require_once(__DIR__ . '/../integrations/producer_bridge.php');
function alarmmanager_device_grant_validate(array $grant): array {
	$keys = ['device_id', 'deployment_uuid', 'poller_id', 'epoch', 'owner', 'mode', 'channels', 'valid_from', 'valid_until', 'last_sequence', 'seed_event', 'last_episode', 'last_transition'];
	alarmmanager_event_keys($grant, $keys);

	foreach (['device_id', 'poller_id', 'epoch'] as $field) {
		$grant[$field] = filter_var($grant[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $field === 'epoch' ? 1000000 : 2147483647]]);

		if ($grant[$field] === false) {
			throw new InvalidArgumentException('invalid_device_grant');
		}
	}

	if (!is_string($grant['deployment_uuid'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $grant['deployment_uuid']) || !in_array($grant['owner'] ?? '', ['core', 'thold'], true) || !in_array($grant['mode'] ?? 'centralized', ['legacy', 'observe', 'centralized'], true)) {
		throw new InvalidArgumentException('invalid_device_grant');
	}
	$grant['mode']     = 'centralized';
	$grant['channels'] = is_string($grant['channels'] ?? null) ? json_decode($grant['channels'], true, 4, JSON_THROW_ON_ERROR) : ($grant['channels'] ?? []);

	if ($grant['channels'] !== ['email', 'script']) {
		throw new InvalidArgumentException('device_channels_require_explicit_migration');
	}

	foreach (['valid_from', 'valid_until'] as $field) {
		$grant[$field] = str_replace(['T', 'Z'], [' ', ''], alarmmanager_event_time($grant[$field]));
	}

	if ($grant['valid_from'] >= $grant['valid_until']) {
		throw new InvalidArgumentException('invalid_device_grant');
	}
	$seed = $grant['seed_event'] ?? null;

	if (is_string($seed)) {
		$seed = json_decode($seed, true, 32, JSON_THROW_ON_ERROR);
	}

	if ($seed !== null) {
		$seed = alarmmanager_validate_event($seed);

		if ($seed['source'] !== 'cacti_device' || $seed['source_instance'] !== $grant['deployment_uuid'] || (int) $seed['device']['id'] !== $grant['device_id'] || !in_array($seed['transition'], ['raised', 'updated', 'recovered'], true) || (int) ($seed['context']['ownership_epoch'] ?? 0) >= $grant['epoch']) {
			throw new InvalidArgumentException('device_handoff_seed_invalid');
		}
	}

	if ($grant['epoch'] > 1 && $seed === null) {
		throw new InvalidArgumentException('device_handoff_seed_required');
	}
	$grant['seed_event'] = $seed;
	unset($grant['last_sequence']);

	return $grant;
}
function alarmmanager_device_grant(int $device, bool $lock = false): array {
	$grant = alarmmanager_db_row('SELECT * FROM plugin_alarmmanager_device_owners WHERE device_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$device]);

	if ($grant) {
		$grant['mode'] = 'centralized';
	}

	return $grant;
}
function alarmmanager_device_live(array $grant, int $seconds = 0): bool {
	if (!$grant || (int) $grant['poller_id'] !== alarmmanager_local_poller()) {
		return false;
	}

	return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_device_owners WHERE device_id = ? AND epoch = ? AND valid_from <= UTC_TIMESTAMP(6) AND valid_until > DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND)', [(int) $grant['device_id'], (int) $grant['epoch'], $seconds], '', false) === 1;
}
function alarmmanager_device_event_authorized(array $event, int $seconds = 0): bool {
	if ($event['source'] !== 'cacti_device') {
		return true;
	}
	$grant = alarmmanager_device_grant((int) ($event['device']['id'] ?? 0));

	return $grant && (int) ($event['context']['ownership_epoch'] ?? 0) === (int) $grant['epoch']
		&& $event['collector_id']                                         === alarmmanager_local_poller() && $event['resource_id'] === (string) $grant['device_id'] && $event['alarm_key'] === 'device:' . $grant['device_id']
		&& $event['sequence'] > (int) $grant['epoch'] * 1000000000 && $event['sequence'] < ((int) $grant['epoch'] + 1) * 1000000000
		&& $event['source_instance'] === $grant['deployment_uuid'] && ($event['context']['rule_type'] ?? '') === $grant['owner'] . '-device'
		&& alarmmanager_device_live($grant, $seconds);
}
function alarmmanager_device_times(array $host): array {
	$result = [];

	foreach (['status_fail_date', 'status_rec_date'] as $field) {
		$value          = $host[$field] ?? 0;
		$result[$field] = is_int($value) || ctype_digit((string) $value) ? (int) $value : (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(?)', [(string) $value], '', false);
	}

	return $result;
}
function alarmmanager_device_identity(array $grant, array $host, string $kind, int $sequence): string {
	return hash('sha256', implode('|', [$grant['deployment_uuid'], (string) $host['id'], (string) $grant['epoch'], (string) $sequence, $kind]));
}
function alarmmanager_device_receipt(array $grant, array $host, string $kind): array {
	$times = alarmmanager_device_times($host);

	if (($grant['last_transition'] ?? '') !== $kind) {
		return [];
	}

	return alarmmanager_db_row('SELECT mode, channels, event_row_id FROM plugin_alarmmanager_device_receipts WHERE device_id = ? AND epoch = ? AND transition = ? AND fail_epoch = ? AND rec_epoch = ? ORDER BY sequence DESC LIMIT 1', [$host['id'], $grant['epoch'], $kind, $times['status_fail_date'], $kind === 'recovered' ? $times['status_rec_date'] : 0]);
}

/**
 * Must run inside the caller's transaction, alongside the source status update.
 * @param array<string, mixed> $override event fields that replace the generated ones
 */
function alarmmanager_device_persist(array $grant, array $host, string $kind, bool $fresh = false, array $override = []): array {
	require_once(__DIR__ . '/ingestion.php');
	$times   = alarmmanager_device_times($host);
	$receipt = $fresh ? [] : alarmmanager_device_receipt($grant, $host, $kind);

	if ($receipt) {
		return $receipt;
	}
	$sequence = (int) $grant['last_sequence'] + 1;
	$id       = alarmmanager_device_identity($grant, $host, $kind, $sequence);
	$episode  = $kind === 'raised' && ($grant['last_transition'] ?? '') !== 'updated' ? hash('sha256', $id . '|episode') : ($grant['last_episode'] ?: hash('sha256', $grant['deployment_uuid'] . '|' . $host['id'] . '|unobserved|' . $times['status_fail_date']));

	if ($sequence >= 1000000000 || ($kind === 'raised' && $times['status_fail_date'] < 1) || ($kind === 'recovered' && $times['status_rec_date'] < 1)) {
		throw new InvalidArgumentException('invalid_device_transition');
	}
	$event = alarmmanager_validate_event(['event_id' => $id, 'source' => 'cacti_device', 'source_instance' => $grant['deployment_uuid'], 'resource_id' => (string) $host['id'], 'alarm_key' => 'device:' . $host['id'],
		'episode_id'                                    => $episode, 'sequence' => (int) $grant['epoch'] * 1000000000 + $sequence,
		'transition'                                    => $kind, 'severity' => $kind === 'recovered' ? 'clear' : 'major', 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', $kind === 'updated' ? (int) ($host['alarmmanager_observed_epoch'] ?? time()) : $times[$kind === 'raised' ? 'status_fail_date' : 'status_rec_date']),
		'collector_id'                                  => alarmmanager_local_poller(), 'device' => array_replace(['id' => (int) $host['id'], 'hostname' => (string) $host['hostname'], 'description' => (string) $host['description'], 'location' => (string) ($host['snmp_sysLocation'] ?? ''), 'contact' => (string) ($host['snmp_sysContact'] ?? ''), 'sysname' => (string) ($host['snmp_sysName'] ?? ''), 'tags' => []], AlarmManagerProducerBridge::deviceDetails($host, alarmmanager_local_poller())),
		'summary'                                       => alarmmanager_device_summaries()[$kind === 'updated' ? 'recovering' : ($kind === 'raised' ? 'offline' : 'online')], 'context' => ['rule_type' => $grant['owner'] . '-device', 'ownership_epoch' => (int) $grant['epoch']] + ['source_notification_channels' => ['email', 'script']]]);

	if ($override) {
		$event = alarmmanager_validate_event(array_replace_recursive($event, $override));
	}
	$result = alarmmanager_persist_event($event, $grant['mode'], alarmmanager_local_poller());
	alarmmanager_db_write('UPDATE plugin_alarmmanager_device_owners SET last_sequence = ?, last_episode = ?, last_transition = ? WHERE device_id = ? AND epoch = ?', [$sequence, $episode, $kind, $host['id'], $grant['epoch']]);
	alarmmanager_db_write('INSERT INTO plugin_alarmmanager_device_receipts (event_id, device_id, transition, epoch, sequence, fail_epoch, rec_epoch, event_row_id, mode, channels, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))', [$id, $host['id'], $kind, $grant['epoch'], $sequence, $times['status_fail_date'], $kind === 'recovered' ? $times['status_rec_date'] : 0, $result['event_row_id'], $grant['mode'], $grant['channels']]);

	return ['mode' => $grant['mode'], 'channels' => $grant['channels'], 'event_row_id' => $result['event_row_id']];
}
/** Only confirmed transitions reach this helper; normal ping samples do not probe plugin configuration. */
function alarmmanager_device_core_commit(array $host, int $previous_status, callable $write_status): bool {
	try {
		$grant = alarmmanager_device_grant((int) $host['id']);
	} catch (Throwable $error) {
		return (bool) $write_status();
	}

	if ((int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false) !== 0) {
		return (bool) $write_status();
	}

	if (!alarmmanager_runtime_enabled() || ($grant && ($grant['owner'] !== 'core' || !alarmmanager_device_live($grant)))) {
		return (bool) $write_status();
	}

	try {
		return alarmmanager_transaction(function () use ($host, $previous_status, $write_status): bool {
			$grant = alarmmanager_device_grant((int) $host['id'], true);

			if ($grant && ($grant['owner'] !== 'core' || !alarmmanager_device_live($grant))) {
				throw new RuntimeException('device_owner_expired');
			}
			$live = alarmmanager_db_row('SELECT status, poller_id, deleted, UNIX_TIMESTAMP(status_fail_date) AS alarmmanager_fail_epoch FROM host WHERE id = ? FOR UPDATE', [$host['id']]);

			if (!$live || (int) $live['poller_id'] !== alarmmanager_local_poller() || $live['deleted'] !== '' || (int) $live['status'] !== $previous_status) {
				return false;
			}

			if ((int) $host['status'] === 3 && (int) $live['alarmmanager_fail_epoch'] !== alarmmanager_device_times($host)['status_fail_date']) {
				return false;
			}

			if (!$grant) {
				$grant = alarmmanager_device_auto_grant((int) $host['id']);
			}

			if (!$write_status()) {
				throw new RuntimeException('device_status_write_failed');
			}
			alarmmanager_device_persist($grant, $host, (int) $host['status'] === 1 ? 'raised' : 'recovered', true);

			return true;
		});
	} catch (Throwable $error) {
		alarmmanager_log('ERROR: confirmed transition could not commit with local host state; next poll must retry detection: ' . $error->getMessage());

		return false;
	}
}
/** Same canonical receipt for either source; core and thold cannot both publish device notifications. */
function alarmmanager_device_thold_decision(array $host, string $kind): array {
	$legacy = ['owned' => false, 'channels' => []];

	try {
		$grant = alarmmanager_device_grant((int) $host['id']);

		if (!$grant) {
			return $legacy;
		}
		$receipt = alarmmanager_device_receipt($grant, $host, $kind);

		if ($receipt) {
			return ['owned' => $receipt['mode'] === 'centralized', 'channels' => json_decode($receipt['channels'], true)];
		}

		if (!alarmmanager_device_live($grant)) {
			return ['owned' => true, 'channels' => ['email', 'script']];
		}

		if (!empty($grant['seed_event'])) {
			$seed  = json_decode($grant['seed_event'], true, 32, JSON_THROW_ON_ERROR);
			$times = alarmmanager_device_times($host);

			if ($seed['transition'] === $kind && (int) strtotime($seed['occurred_at']) === $times[$kind === 'raised' ? 'status_fail_date' : 'status_rec_date']) {
				return ['owned' => $grant['mode'] === 'centralized', 'channels' => ['email', 'script']];
			}
		}

		if ($grant['owner'] !== 'thold' || !alarmmanager_runtime_enabled()) {
			return $legacy;
		}
		$result = alarmmanager_transaction(function () use ($host, $kind): array {
			$grant = alarmmanager_device_grant((int) $host['id'], true);

			if (!alarmmanager_device_live($grant)) {
				throw new RuntimeException('device_owner_expired');
			}

			return alarmmanager_device_persist($grant, $host, $kind);
		});

		return ['owned' => $result['mode'] === 'centralized', 'channels' => json_decode($result['channels'], true)];
	} catch (Throwable $error) {
		return $legacy;
	}
}

/** Caller holds the device owner lock; device events use rule-based routing.
 * @return array<string, mixed>
 */
function alarmmanager_device_auto_grant(int $device): array {
	$instance = db_fetch_cell_prepared('SELECT instance_uuid FROM plugin_alarmmanager_node WHERE id = 1', [], '', false);

	if (!is_string($instance) || !preg_match('/\A[a-f0-9]{32}\z/D', $instance)) {
		throw new RuntimeException('node_identity_unavailable');
	}
	alarmmanager_db_write("INSERT INTO plugin_alarmmanager_device_owners (device_id, deployment_uuid, poller_id, epoch, owner, mode, channels, valid_from, valid_until) VALUES (?, ?, ?, 1, 'core', 'centralized', ?, UTC_TIMESTAMP(6), '9999-12-31 23:59:59')", [$device, $instance, alarmmanager_local_poller(), json_encode(['email', 'script'])]);

	return alarmmanager_device_grant($device, true);
}

/** Compare once per poller cycle, as thold does with plugin_thold_host_failed. */
// shortcut: transitions between comparisons can be missed; use a journal if every transition is required.
function alarmmanager_device_status_check(): int {
	$poller  = alarmmanager_local_poller();
	$devices = alarmmanager_db_rows("SELECT h.id FROM host AS h
		LEFT JOIN plugin_alarmmanager_device_status AS s ON s.device_id = h.id
		LEFT JOIN plugin_alarmmanager_device_owners AS g ON g.device_id = h.id
		WHERE (h.poller_id = ? OR (h.status = 3 AND g.poller_id = ? AND g.owner = 'core' AND g.last_transition IN ('raised', 'updated')))
		AND h.deleted = '' AND h.disabled = '' AND h.availability_method > 0 AND h.status IN (1, 2, 3)
		AND (s.device_id IS NULL OR s.poller_id <> h.poller_id OR s.epoch <> COALESCE(g.epoch, 0) OR s.status <> h.status
			OR s.fail_epoch <> COALESCE(UNIX_TIMESTAMP(h.status_fail_date), 0)
			OR s.rec_epoch <> COALESCE(UNIX_TIMESTAMP(h.status_rec_date), 0)
			OR (h.status = 3 AND g.owner = 'core' AND g.last_transition IN ('raised', 'updated'))) ORDER BY h.id", [$poller, $poller]);
	$count = 0;

	foreach ($devices as $device) {
		try {
			$count += alarmmanager_transaction(static function () use ($device, $poller): int {
				// Match the PHP bridge's owner -> host lock order.
				$grant = alarmmanager_device_grant((int) $device['id'], true);
				// A reassigned device may still have an outage raised locally; only confirmed UP can close it.
				$local_outage = ($grant['owner'] ?? '') === 'core' && (int) ($grant['poller_id'] ?? 0) === $poller && in_array($grant['last_transition'] ?? '', ['raised', 'updated'], true);
				$host         = alarmmanager_db_row("SELECT *, UNIX_TIMESTAMP() AS alarmmanager_observed_epoch FROM host WHERE id = ? AND (poller_id = ? OR (status = 3 AND ? = 1)) AND deleted = '' AND disabled = '' AND availability_method > 0 AND status IN (1, 2, 3) FOR UPDATE", [$device['id'], $poller, (int) $local_outage]);

				if (!$host) {
					return 0;
				}
				$state  = alarmmanager_db_row('SELECT * FROM plugin_alarmmanager_device_status WHERE device_id = ? FOR UPDATE', [$device['id']]);
				$times  = alarmmanager_device_times($host);
				$status = (int) $host['status'];

				if ($state && ((int) $state['poller_id'] !== $poller || (int) $state['epoch'] !== (int) ($grant['epoch'] ?? 0))) {
					$state = [];
				}
				$kind    = match ($status) {
					1 => 'raised', 2 => 'updated', 3 => 'recovered', default => throw new InvalidArgumentException('invalid_device_transition')
				};
				$changed = $status === 1
					? (!$state || (int) $state['status'] !== 1 || (int) $state['fail_epoch'] !== $times['status_fail_date'])
					: ($status === 2
						? ((!$state || (int) $state['status'] !== 2) && in_array($grant['last_transition'] ?? '', ['raised', 'updated'], true))
						: (($state && in_array((int) $state['status'], [1, 2], true)) || in_array($grant['last_transition'] ?? '', ['raised', 'updated'], true)));
				$emitted    = 0;
				$event_host = $host;

				// Recovery eligibility uses host status; this timestamp is only event history metadata.
				if ($status === 3 && ($times['status_rec_date'] < 1 || $times['status_rec_date'] < $times['status_fail_date'])) {
					$event_host['status_rec_date'] = (int) $host['alarmmanager_observed_epoch'];
				}
				$event_times = alarmmanager_device_times($event_host);

				if ($changed && ($status === 3 || $times['status_fail_date'] > 0)
					&& ($status === 1 || $grant)
					&& (!$grant || ($grant['owner'] === 'core' && alarmmanager_device_live($grant)))) {
					$grant  = $grant ?: alarmmanager_device_auto_grant((int) $host['id']);
					$seed   = empty($grant['seed_event']) ? [] : json_decode($grant['seed_event'], true, 32, JSON_THROW_ON_ERROR);
					$seeded = ($seed['transition'] ?? '') === $kind && (int) strtotime($seed['occurred_at']) === $event_times[$kind === 'raised' ? 'status_fail_date' : 'status_rec_date'];

					if (!$seeded && ($kind === 'updated' || !alarmmanager_device_receipt($grant, $event_host, $kind))) {
						alarmmanager_device_persist($grant, $event_host, $kind, true);
						$emitted = 1;
					}
				}
				// Queueing and comparison state commit together, so failures retry next cycle.
				alarmmanager_db_write('INSERT INTO plugin_alarmmanager_device_status (device_id, poller_id, epoch, status, fail_epoch, rec_epoch, updated_at)
					VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE poller_id = VALUES(poller_id), epoch = VALUES(epoch), status = VALUES(status), fail_epoch = VALUES(fail_epoch), rec_epoch = VALUES(rec_epoch), updated_at = VALUES(updated_at)',
					[$host['id'], $poller, (int) ($grant['epoch'] ?? 0), $status, $times['status_fail_date'], $times['status_rec_date']]);

				return $emitted;
			});
		} catch (Throwable $error) {
			alarmmanager_log('device status check failed for device ' . $device['id'] . '; next cycle will retry: ' . $error->getMessage());
		}
	}

	return $count + alarmmanager_device_departed_check($poller);
}

/**
 * Close outages this poller raised for devices it no longer polls. Cacti deletes a device from a collector's database
 * when it moves to another poller: close once main, where the new poller reports, shows it up; the outage stays open
 * while the collector is offline or the device is still down. A device deleted from Cacti, or disabled while it was not
 * up, closes quietly: the recovery is marked suppressed by its source, so it is kept in history and notifies no one.
 */
function alarmmanager_device_departed_check(int $poller): int {
	// shortcut: rules with a device query cannot match the closing event (the host row is gone here), so for them only
	// the condition closes; route it to the raise's destinations if those rules must be notified too.
	// Main reads its own host table; a collector asks main, as a moved device also disappears from its database.
	$main = $poller > 1 ? ($GLOBALS['remote_db_cnn_id'] ?? null) : null;

	if ($poller > 1 && !$main instanceof PDO) {
		return 0;
	}
	$count = 0;

	// On main, the status check above closes devices moved to a collector, so only deleted and disabled ones are left here.
	// Stay within 100 checks per cycle, but advance past devices still down on main.
	// Keep progress local to this poller, outside the settings replicated from main.
	$key     = 'alarmmanager_departed_after_' . $poller;
	$after   = (int) (alarmmanager_db_row('SELECT value FROM settings_user WHERE user_id = 0 AND name = ?', [$key])['value'] ?? 0);
	$devices = alarmmanager_db_rows("SELECT g.device_id FROM plugin_alarmmanager_device_owners AS g
		LEFT JOIN host AS h ON h.id = g.device_id AND h.deleted = '' AND h.disabled = '' AND (h.poller_id = ? OR ? = 1)
		WHERE g.poller_id = ? AND g.owner = 'core' AND g.last_transition IN ('raised', 'updated') AND h.id IS NULL
			AND g.valid_from <= UTC_TIMESTAMP(6) AND g.valid_until > UTC_TIMESTAMP(6)
			AND g.device_id > ? ORDER BY g.device_id LIMIT 101", [$poller, $poller, $poller, $after]);
	$more = count($devices) > 100;

	if ($more) {
		array_pop($devices);
	}

	foreach ($devices as $device) {
		try {
			$host    = alarmmanager_db_row('SELECT *, UNIX_TIMESTAMP() AS alarmmanager_observed_epoch FROM host WHERE id = ?', [$device['device_id']], $main);
			$deleted = !$host || $host['deleted'] !== '';

			// Main can clear the status when disabling a device before the collector sends its recovery.
			if ($poller > 1 && !$deleted && (int) $host['poller_id'] === $poller && $host['disabled'] !== '' && (int) $host['status'] !== 3) {
				$local = alarmmanager_db_row("SELECT status, status_rec_date FROM host
					WHERE id = ? AND poller_id = ? AND deleted = '' AND disabled <> '' AND status = 3", [$device['device_id'], $poller]);

				if ($local) {
					$host['status']          = $local['status'];
					$host['status_rec_date'] = $local['status_rec_date'];
				}
			}

			// A device that came up before it was disabled has a real recovery to report.
			$reason = $deleted ? 'deleted' : ($host['disabled'] !== '' && (int) $host['status'] !== 3 ? 'disabled' : '');

			if ($reason === '' && (((int) $host['poller_id'] === $poller && $host['disabled'] === '') || (int) $host['status'] !== 3)) {
				continue;
			}
			$count += alarmmanager_transaction(static function () use ($device, $host, $reason, $poller): int {
				$grant = alarmmanager_device_grant((int) $device['device_id'], true);

				if (($grant['owner'] ?? '') !== 'core' || !in_array($grant['last_transition'], ['raised', 'updated'], true) || !alarmmanager_device_live($grant)
					|| alarmmanager_db_row("SELECT id FROM host WHERE id = ? AND poller_id = ? AND deleted = '' AND disabled = ''", [$device['device_id'], $poller])) {
					return 0;
				}

				if ($reason !== '') {
					// Cacti may have purged the row: name the device as its last event, or the handoff seed, did.
					$last = alarmmanager_db_row('SELECT e.payload FROM plugin_alarmmanager_device_receipts AS r INNER JOIN plugin_alarmmanager_events AS e ON e.id = r.event_row_id
						WHERE r.device_id = ? AND r.epoch = ? ORDER BY r.sequence DESC LIMIT 1', [$device['device_id'], $grant['epoch']]);
					$seen                    = (json_decode((string) ($last['payload'] ?? $grant['seed_event'] ?? ''), true) ?: [])['device'] ?? [];
					$host                    = $host ?: ['id' => (int) $device['device_id'], 'hostname' => (string) ($seen['hostname'] ?? ''), 'description' => (string) ($seen['description'] ?? ''), 'alarmmanager_observed_epoch' => time()];
					$host['status_rec_date'] = (int) $host['alarmmanager_observed_epoch'];
				} else {
					$times = alarmmanager_device_times($host);

					if ($times['status_rec_date'] < 1 || $times['status_rec_date'] < $times['status_fail_date']) {
						$host['status_rec_date'] = (int) $host['alarmmanager_observed_epoch'];
					}
				}
				alarmmanager_device_persist($grant, $host, 'recovered', true, $reason !== '' ? ['summary' => 'Device ' . $reason, 'context' => ['source_suppressed' => true, 'suppression_reason' => 'device_' . $reason]] : []);
				// A later move back starts from a clean comparison instead of this stale down snapshot.
				alarmmanager_db_write('DELETE FROM plugin_alarmmanager_device_status WHERE device_id = ?', [$device['device_id']]);

				return 1;
			});
		} catch (Throwable $error) {
			alarmmanager_log('could not close the outage of device ' . $device['device_id'] . ' after it left this poller; will retry: ' . $error->getMessage());
		}
	}

	if ($more) {
		alarmmanager_db_write('REPLACE INTO settings_user (user_id, name, value) VALUES (0, ?, ?)', [$key, $devices[99]['device_id']]);
	} elseif ($after > 0) {
		alarmmanager_db_write('DELETE FROM settings_user WHERE user_id = 0 AND name = ?', [$key]);
	}

	return $count;
}
