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
require_once(__DIR__ . '/lifecycle.php');
require_once(__DIR__ . '/routing.php');
require_once(__DIR__ . '/eventlog.php');
require_once(dirname(__DIR__) . '/lib/RulePolicy.php');
require_once(dirname(__DIR__) . '/lib/NotificationLedger.php');
require_once(dirname(__DIR__) . '/lib/Suppressors.php');
require_once(dirname(__DIR__) . '/lib/AlarmStateStore.php');

function alarmmanager_decision(int $event_id, int $rule_id, int $endpoint_id, string $reason, int $revision = 0): void {
	alarmmanager_db_write('INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, config_revision, created_at)
		VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE reason = reason', [$event_id, $rule_id, $endpoint_id, $reason, $revision]);
}
/**
 * In evaluation order. The first reason wins, and the suppressors after it,
 * with the row locks they take, do not run.
 *
 * @return array<int, AlarmManager\Suppressor>
 */
function alarmmanager_suppressors(): array {
	return [
		new AlarmManager\EndpointDisabled(),
		new AlarmManager\SourceSuppressed(),
		new AlarmManager\MaintenanceWindow(),
		new AlarmManager\Acknowledged(),
		new AlarmManager\EndpointDisabledNow(),
		new AlarmManager\Cooldown(),
		new AlarmManager\Duplicate()
	];
}
function alarmmanager_route_event(array $record, array $event, array $state, string $disposition): void {
	// Independent of rule matching: every event that reaches this point is a candidate,
	// including ones no rule selects and ones kept only as history.
	alarmmanager_event_log_write($event);
	$event_id = (int) $record['id'];

	if (!in_array($disposition, ['applied', 'occurrence'], true)) {
		alarmmanager_decision($event_id, 0, 0, $disposition);

		return;
	}

	// Archived observations remain history; upgrading must never send their old notifications.
	if ($record['mode'] !== 'centralized') {
		alarmmanager_decision($event_id, 0, 0, 'historical_only');

		return;
	}
	$snapshot = alarmmanager_routing_snapshot();

	$seen     = [];
	$matched  = false;
	$now      = db_fetch_cell_prepared('SELECT UTC_TIMESTAMP(6)', [], '', false);

	if (!is_string($now)) {
		throw new RuntimeException('storage_failure');
	}
	$now_epoch   = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->getTimestamp();
	$fingerprint = hash('sha256', json_encode([$event['transition'], $event['summary'], $event['details'], $event['device']['id'], $event['device']['hostname']], JSON_THROW_ON_ERROR));
	$suppressors = alarmmanager_suppressors();
	$ledger      = new AlarmManager\NotificationLedger();

	foreach ($snapshot['rules'] as $rule) {
		$policy = new AlarmManager\RulePolicy($rule['policy']);

		if (!(bool) $rule['enabled'] || !$policy->matches($event)) {
			continue;
		}
		$matched = true;
		$rule_id = (int) $rule['id'];

		foreach ($rule['endpoints'] as $endpoint_id) {
			$endpoint_id = (int) $endpoint_id;

			if (isset($seen[$endpoint_id])) {
				alarmmanager_decision($event_id, $rule_id, $endpoint_id, 'duplicate_route', $snapshot['revision']);

				continue;
			}
			$seen[$endpoint_id] = true;
			$candidate          = new AlarmManager\NotificationCandidate($event, $state, $record['stream_key'], $endpoint_id, $snapshot['endpoints'][$endpoint_id] ?? null, $policy, $fingerprint, $now_epoch, $ledger);
			$reason             = null;

			foreach ($suppressors as $suppressor) {
				$reason = $suppressor->reason($candidate);

				if ($reason !== null) {
					break;
				}
			}

			if ($reason === null) {
				$reason = 'queued';
				$ledger->record($record['stream_key'], $endpoint_id, $event['episode_id'], $fingerprint, $now);

				foreach ($policy->recipients($endpoint_id) as $recipient) {
					$identity = [$event['source'], $event['source_instance'], $event['event_id'], 'centralized', (string) $endpoint_id];

					if ($recipient !== '') {
						$identity[] = $recipient;
					}
					$key = hash('sha256', implode('|', $identity));
					alarmmanager_db_write('INSERT INTO plugin_alarmmanager_deliveries
						(event_row_id, endpoint_id, stream_key, sequence, priority, available_at, created_at, updated_at, idempotency_key, recipient)
						VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?)
						ON DUPLICATE KEY UPDATE event_row_id = event_row_id',
						[$event_id, $endpoint_id, $record['stream_key'], $event['sequence'], alarmmanager_priority($event['severity']), $key, $recipient]);
				}
			}
			alarmmanager_decision($event_id, $rule_id, $endpoint_id, $reason, $snapshot['revision']);
		}

		if ((bool) $rule['stop_processing']) {
			break;
		}
	}

	if (!$matched) {
		alarmmanager_decision($event_id, 0, 0, 'no_route', $snapshot['revision']);
	}
}
function alarmmanager_priority(string $severity): int {
	return match ($severity) {
		'critical' => 3, 'major' => 2, 'minor', 'warning' => 1, default => 0
	};
}
function alarmmanager_process_job(array $claim): bool {
	return alarmmanager_transaction(function () use ($claim): bool {
		$job = alarmmanager_db_row("SELECT id, event_row_id FROM plugin_alarmmanager_jobs WHERE id = ? AND status = 'leased' AND lease_token = ? AND lease_until > UTC_TIMESTAMP(6) FOR UPDATE", [$claim['id'], $claim['lease_token']]);

		if (!$job) {
			return false;
		}
		$record = alarmmanager_db_row('SELECT id, payload, stream_key, mode FROM plugin_alarmmanager_events WHERE id = ?', [$job['event_row_id']]);

		if (!$record) {
			throw new RuntimeException('event_missing');
		}
		$event                = alarmmanager_validate_event(json_decode($record['payload'], true, 32, JSON_THROW_ON_ERROR));
		$states               = new AlarmManager\AlarmStateStore();
		$state                = $states->lock($record['stream_key']);
		[$next, $disposition] = alarmmanager_transition($state, $event);

		if ($disposition === 'applied' && $event['transition'] === 'raised') {
			if (!$states->openEpisode($record['stream_key'], $event['episode_id'], $event['occurred_at'])) {
				$next        = $state;
				$disposition = 'closed_episode';
			}
		} elseif ($disposition === 'applied' && $event['transition'] === 'recovered') {
			$states->recoverEpisode($record['stream_key'], $event['episode_id'], $event['occurred_at']);
		}

		if (in_array($disposition, ['applied', 'occurrence'], true)) {
			$states->save($record['stream_key'], $next, (int) $record['id']);
		}
		alarmmanager_route_event($record, $event, $next, $disposition);
		$owner = alarmmanager_db_row("SELECT id FROM plugin_alarmmanager_jobs WHERE id = ? AND status = 'leased' AND lease_token = ? AND lease_until > UTC_TIMESTAMP(6)", [$claim['id'], $claim['lease_token']]);

		if (!$owner) {
			throw new RuntimeException('lease_lost');
		}
		// The mirrored processing record carries the outcome even if it arrives before routing decisions.
		$condition_error = in_array($disposition, ['applied', 'occurrence'], true) ? '' : $disposition;
		alarmmanager_db_write("UPDATE plugin_alarmmanager_jobs SET status = 'completed', lease_token = NULL, lease_until = NULL, last_error = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND lease_token = ?", [$condition_error, $claim['id'], $claim['lease_token']]);

		return true;
	});
}
