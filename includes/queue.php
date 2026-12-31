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

/** Read fresh on every claim so long-running workers observe maintenance changes. */
function alarmmanager_notifications_paused(): bool {
	$row = alarmmanager_db_row("SELECT value FROM settings WHERE name = 'alarmmanager_notifications_paused'");

	return ($row['value'] ?? '0') === '1';
}
/**
 * Fail the notifications waiting on this poller. On main, collectors fail theirs at their next configuration sync:
 * the time of the clear travels with the replicated configuration, like the pause setting.
 */
function alarmmanager_queue_clear(): void {
	alarmmanager_transaction(static function (): void {
		alarmmanager_db_write("UPDATE plugin_alarmmanager_deliveries AS d
			INNER JOIN plugin_alarmmanager_events AS e ON e.id = d.event_row_id
			SET d.status = 'failed', d.last_error = 'queue_cleared', d.updated_at = UTC_TIMESTAMP(6)
			WHERE d.status = 'pending' AND e.processing_poller_id = ?", [alarmmanager_local_poller()]);

		if (alarmmanager_local_poller() === 1) {
			alarmmanager_db_write("REPLACE INTO settings (name, value) VALUES ('alarmmanager_queue_cleared_at', UTC_TIMESTAMP(6))");
			alarmmanager_request_configuration_replication();
		}
	});
}

/**
 * Notifications each enabled collector reports waiting, from the history it mirrors to main.
 * shortcut: scans the mirrored delivery rows on every Alarm Queue page view; index them if that page gets slow.
 * @return list<array{name: string, waiting: int}>
 */
function alarmmanager_queue_collector_waiting(): array {
	return array_map(static fn (array $row): array => ['name' => (string) $row['name'], 'waiting' => (int) $row['waiting']], alarmmanager_db_rows("SELECT COALESCE(NULLIF(p.name, ''), CONCAT('Poller #', h.poller_id)) AS name, COUNT(*) AS waiting
		FROM plugin_alarmmanager_remote_history AS h
		INNER JOIN poller AS p ON p.id = h.poller_id AND p.disabled = ''
		LEFT JOIN plugin_alarmmanager_sync_peers AS peer ON peer.poller_id = h.poller_id
		WHERE h.entity = 'delivery' AND JSON_UNQUOTE(JSON_EXTRACT(h.definition, '$.status')) = 'pending'
			AND (peer.poller_id IS NULL OR (peer.enabled = 1 AND peer.instance_uuid = h.instance_uuid))
		GROUP BY h.poller_id, p.name ORDER BY h.poller_id"));
}
/** Deliveries still waiting on this poller: shown on the Alarm Queue page and in the poller STATS line. */
function alarmmanager_queue_waiting_count(): int {
	$row = alarmmanager_db_row("SELECT COUNT(*) AS waiting FROM plugin_alarmmanager_deliveries AS d
		INNER JOIN plugin_alarmmanager_events AS e ON e.id = d.event_row_id
		WHERE d.status = 'pending' AND e.processing_poller_id = ?", [alarmmanager_local_poller()]);

	return (int) ($row['waiting'] ?? 0);
}

/**
 * Purge alert history older than the configured retention, one bounded batch per call.
 * Events with active, queued, leased or failed work are kept, as are events backing a current condition, the newest
 * main-poller device event per device (ownership handoff reads it) and deliveries holding an incident reference for
 * a still-active episode (later updates and the recovery read it).
 * Mirrored collector history keeps the latest event of every active stream and the newest device event per device,
 * which the Active conditions report and device ownership handoff read. A collector also keeps every event whose
 * history has not yet been acknowledged by the main poller, so the sync cursor can always advance.
 * @return int Number of events removed; 0 when retention is indefinite or nothing has aged out.
 */
function alarmmanager_history_purge(int $limit = 1000): int {
	$retention = alarmmanager_retention();

	if ($retention['unit'] === 'forever') {
		return 0;
	}
	$interval = (int) $retention['value'] . ' ' . match ($retention['unit']) {
		'days' => 'DAY', 'weeks' => 'WEEK', 'months' => 'MONTH', default => throw new UnexpectedValueException('invalid_retention')
	};

	$cutoff = "DATE_SUB(UTC_TIMESTAMP(6), INTERVAL $interval)";
	$limit  = max(1, min(10000, $limit));

	return alarmmanager_transaction(function () use ($cutoff, $limit): int {
		alarmmanager_db_write("DELETE FROM plugin_alarmmanager_states WHERE active = 0 AND updated_at < $cutoff LIMIT $limit");
		alarmmanager_db_write("DELETE FROM plugin_alarmmanager_episodes WHERE status <> 'active' AND ended_at IS NOT NULL AND ended_at < $cutoff LIMIT $limit");
		alarmmanager_purge_remote_history($cutoff, $limit);
		$unsynced = '';

		if (alarmmanager_local_poller() > 1) {
			$acked    = (int) (alarmmanager_db_row('SELECT acked FROM plugin_alarmmanager_sync_sender WHERE id = 1')['acked'] ?? 0);
			$unsynced = "AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_sync_outbox AS o WHERE o.id > $acked AND (
					(o.entity = 'event' AND o.entity_id = e.id)
					OR (o.entity = 'processing' AND o.entity_id IN (SELECT j.id FROM plugin_alarmmanager_jobs AS j WHERE j.event_row_id = e.id))
					OR (o.entity = 'decision' AND o.entity_id IN (SELECT r.id FROM plugin_alarmmanager_decisions AS r WHERE r.event_row_id = e.id))
					OR (o.entity = 'delivery' AND o.entity_id IN (SELECT d.id FROM plugin_alarmmanager_deliveries AS d WHERE d.event_row_id = e.id))
					OR (o.entity = 'attempt' AND o.entity_id IN (SELECT a.id FROM plugin_alarmmanager_attempts AS a INNER JOIN plugin_alarmmanager_deliveries AS d ON d.id = a.delivery_id WHERE d.event_row_id = e.id))))";
		}
		$ids = array_map(intval(...), array_column(alarmmanager_db_rows("SELECT e.id FROM plugin_alarmmanager_events AS e
			WHERE e.received_at < $cutoff $unsynced
				AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_jobs AS j WHERE j.event_row_id = e.id AND j.status IN ('pending', 'leased', 'failed'))
				AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries AS d WHERE d.event_row_id = e.id AND d.status IN ('pending', 'leased', 'failed'))
				AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_states AS s WHERE s.last_event_id = e.id)
				AND NOT (e.source = 'cacti_device' AND e.collector_id = 1 AND e.device_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_events AS n
					WHERE n.source = 'cacti_device' AND n.collector_id = 1 AND n.device_id = e.device_id AND n.sequence > e.sequence))
				AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries AS rd INNER JOIN plugin_alarmmanager_episodes AS ep
					ON ep.stream_key = e.stream_key AND ep.episode_id = e.episode_id AND ep.status = 'active' WHERE rd.event_row_id = e.id AND rd.external_reference IS NOT NULL)
			ORDER BY e.id LIMIT $limit"), 'id'));

		if (!$ids) {
			return 0;
		}
		$in = implode(',', $ids);
		alarmmanager_db_write("DELETE a FROM plugin_alarmmanager_attempts AS a INNER JOIN plugin_alarmmanager_deliveries AS d ON d.id = a.delivery_id WHERE d.event_row_id IN ($in)");
		alarmmanager_db_write("DELETE f FROM plugin_alarmmanager_failed_jobs AS f INNER JOIN plugin_alarmmanager_jobs AS j ON f.queue = 'processing' AND f.job_id = j.id WHERE j.event_row_id IN ($in)");
		alarmmanager_db_write("DELETE f FROM plugin_alarmmanager_failed_jobs AS f INNER JOIN plugin_alarmmanager_deliveries AS d ON f.queue = 'delivery' AND f.job_id = d.id WHERE d.event_row_id IN ($in)");

		foreach (['deliveries', 'decisions', 'jobs', 'device_receipts', 'producer_receipts'] as $table) {
			alarmmanager_db_write("DELETE FROM plugin_alarmmanager_$table WHERE event_row_id IN ($in)");
		}
		alarmmanager_db_write("DELETE FROM plugin_alarmmanager_events WHERE id IN ($in)");

		return count($ids);
	});
}

/**
 * Remove aged mirrored collector history except what current state still reads: the latest event of every active
 * stream (the Active conditions report) and the newest device event (ownership handoff).
 * Rows are selected first and deleted by primary key, because MariaDB cannot filter a DELETE by a subquery on its own table with a LIMIT.
 */
function alarmmanager_purge_remote_history(string $cutoff, int $limit): void {
	$payload = static fn (string $alias, string $field): string => "JSON_UNQUOTE(JSON_EXTRACT(JSON_UNQUOTE(JSON_EXTRACT($alias.definition, '\$.payload')), '\$.$field'))";
	$member  = static fn (string $alias, string $field): string => "JSON_UNQUOTE(JSON_EXTRACT($alias.definition, '\$.$field'))";
	// Match the condition report's lifecycle ordering and ignore standalone notifications.
	$instance    = static fn (string $alias): string => 'COALESCE(' . $member($alias, 'source_instance') . ', ' . $payload($alias, 'source_instance') . ", '')";
	$mode        = static fn (string $alias): string => 'COALESCE(' . $member($alias, 'mode') . ", '')";
	$same_stream = "n.entity = 'event' AND n.poller_id = h.poller_id AND n.instance_uuid = h.instance_uuid
		AND BINARY n.source <=> BINARY h.source AND BINARY " . $instance('n') . ' = BINARY ' . $instance('h') . '
		AND BINARY ' . $mode('n') . ' = BINARY ' . $mode('h') . '
		AND BINARY ' . $payload('n', 'alarm_key') . ' = BINARY ' . $payload('h', 'alarm_key');
	$outcomes = alarmmanager_mirrored_condition_outcomes();
	$newer    = "EXISTS (SELECT 1 FROM plugin_alarmmanager_remote_history AS n
		INNER JOIN condition_outcomes AS newer_outcome ON newer_outcome.poller_id = n.poller_id AND newer_outcome.instance_uuid = n.instance_uuid
			AND newer_outcome.event_row_id = n.entity_id AND newer_outcome.applied = 1 AND newer_outcome.rejected = 0
		WHERE $same_stream
		AND (n.sequence > h.sequence OR (n.sequence <=> h.sequence AND n.entity_id > h.entity_id) OR (n.sequence IS NOT NULL AND h.sequence IS NULL))
		AND " . $payload('n', 'transition') . " IN ('raised', 'updated', 'reminder', 'recovered', 'clear'))";
	$transition      = $payload('h', 'transition');
	$applied         = 'COALESCE(outcome.applied = 1 AND outcome.rejected = 0, 0)';
	$active          = "COALESCE($applied AND $transition IN ('raised', 'updated', 'reminder'), 0)";
	// Retire a closing marker only after older active markers have aged out.
	$closing = "COALESCE($applied AND $transition IN ('recovered', 'clear') AND EXISTS (
		SELECT 1 FROM plugin_alarmmanager_remote_history AS n WHERE $same_stream
		AND (n.sequence < h.sequence OR (n.sequence <=> h.sequence AND n.entity_id < h.entity_id) OR (n.sequence IS NULL AND h.sequence IS NOT NULL))
		AND " . $payload('n', 'transition') . " IN ('raised', 'updated', 'reminder')), 0)";
	$handoff = "COALESCE(h.source = 'cacti_device' AND h.device_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_remote_history AS d
		WHERE d.entity = 'event' AND d.poller_id = h.poller_id AND d.device_id = h.device_id AND d.source = 'cacti_device' AND d.sequence > h.sequence), 0)";
	// Keep processing and rejection evidence while the corresponding event can still be reported.
	$evidence = "h.entity IN ('processing', 'decision') AND EXISTS (
		SELECT 1 FROM plugin_alarmmanager_remote_history AS event
		WHERE event.poller_id = h.poller_id AND event.instance_uuid = h.instance_uuid AND event.entity = 'event'
			AND event.entity_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(h.definition, '$.event_row_id')) AS UNSIGNED)
	)";
	// The sender can publish an event before its processing row. Keep it without
	// treating it as a condition, so a later completion can still be applied.
	$waiting = "(COALESCE(outcome.unfinished, 0) = 1 OR (
		COALESCE(outcome.has_processing, 0) = 0 AND COALESCE(outcome.rejected, 0) = 0
		AND COALESCE($transition IN ('raised', 'updated', 'reminder', 'recovered', 'clear'), 0)
	))";
	// A collector holds its pending deliveries until it sends them; main's Alarm Queue counts their mirrors.
	$pending = "h.entity = 'delivery' AND " . $member('h', 'status') . " = 'pending'";
	$stale   = alarmmanager_db_rows("WITH condition_outcomes AS ($outcomes)
		SELECT h.poller_id, h.instance_uuid, h.entity, h.entity_id FROM plugin_alarmmanager_remote_history AS h
		LEFT JOIN poller AS p ON p.id = h.poller_id AND p.disabled = ''
		LEFT JOIN plugin_alarmmanager_sync_peers AS peer ON peer.poller_id = h.poller_id
		LEFT JOIN condition_outcomes AS outcome ON outcome.poller_id = h.poller_id AND outcome.instance_uuid = h.instance_uuid
			AND outcome.event_row_id = h.entity_id AND h.entity = 'event'
		WHERE h.received_at < $cutoff AND NOT ($evidence) AND NOT ((p.id IS NOT NULL AND (peer.poller_id IS NULL OR (peer.enabled = 1 AND peer.instance_uuid = h.instance_uuid))
			AND ($pending OR (h.entity = 'event' AND ($waiting OR (NOT $newer AND $active) OR $closing)))) OR (h.entity = 'event' AND $handoff))
		ORDER BY h.received_at LIMIT $limit");

	if (!$stale) {
		return;
	}
	$params = [];

	foreach ($stale as $row) {
		array_push($params, (int) $row['poller_id'], (string) $row['instance_uuid'], (string) $row['entity'], (int) $row['entity_id']);
	}
	alarmmanager_db_write('DELETE FROM plugin_alarmmanager_remote_history WHERE ' . implode(' OR ', array_fill(0, count($stale), '(poller_id = ? AND instance_uuid = ? AND entity = ? AND entity_id = ?)')), $params);
}
/** Keep pending rows and a revision anchor for each remaining collector record.
 * One cycle can add more rows than a single batch removes, so batches repeat until none is left or the time budget is spent.
 */
function alarmmanager_prune_sync_outbox(int $max_seconds = 10): void {
	$main    = alarmmanager_local_poller() === 1;
	$ack     = $main ? PHP_INT_MAX : (int) (alarmmanager_db_row('SELECT acked FROM plugin_alarmmanager_sync_sender WHERE id = 1')['acked'] ?? 0);
	$started = microtime(true);
	$after   = 0;

	// Each batch starts after the last id removed, so retained rows are not read again. Deleting rows cannot
	// make a row skipped here removable: it adds no newer version and removes no source record. A row that
	// a concurrent write makes removable is picked up by the next call, which starts from the beginning.
	do {
		$ids = array_map(intval(...), array_column(alarmmanager_db_rows("SELECT o.id FROM plugin_alarmmanager_sync_outbox AS o
			WHERE o.id > ? AND o.id <= ? AND (? = 1 OR EXISTS (
				SELECT 1 FROM plugin_alarmmanager_sync_outbox AS newer
				WHERE newer.entity = o.entity AND newer.entity_id = o.entity_id AND newer.id > o.id
			) AND o.seed IS NULL OR NOT (
				(o.entity = 'event' AND EXISTS (SELECT 1 FROM plugin_alarmmanager_events WHERE id = o.entity_id))
				OR (o.entity = 'processing' AND EXISTS (SELECT 1 FROM plugin_alarmmanager_jobs WHERE id = o.entity_id))
				OR (o.entity = 'decision' AND EXISTS (SELECT 1 FROM plugin_alarmmanager_decisions WHERE id = o.entity_id))
				OR (o.entity = 'delivery' AND EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries WHERE id = o.entity_id))
				OR (o.entity = 'attempt' AND EXISTS (SELECT 1 FROM plugin_alarmmanager_attempts WHERE id = o.entity_id))
			)) ORDER BY o.id LIMIT 1000", [$after, $ack, (int) $main]), 'id'));

		if ($ids) {
			alarmmanager_db_write('DELETE FROM plugin_alarmmanager_sync_outbox WHERE id IN (' . implode(',', $ids) . ')');
			$after = end($ids);
		}
	} while (count($ids) === 1000 && microtime(true) - $started < $max_seconds);
}

function alarmmanager_queue_table(string $queue): string {
	return match ($queue) {
		'processing' => 'plugin_alarmmanager_jobs', 'delivery' => 'plugin_alarmmanager_deliveries', default => throw new InvalidArgumentException('invalid_queue')
	};
}
function alarmmanager_failed_job(string $queue, int $id, string $code): void {
	alarmmanager_db_write('INSERT INTO plugin_alarmmanager_failed_jobs (queue, job_id, code, failed_at) VALUES (?, ?, ?, UTC_TIMESTAMP(6))
		ON DUPLICATE KEY UPDATE code = VALUES(code), failed_at = VALUES(failed_at)', [$queue, $id, $code]);
}
function alarmmanager_reclaim(string $queue, int $limit = 100): int {
	$table = alarmmanager_queue_table($queue);
	$limit = max(1, min(100, $limit));

	return alarmmanager_transaction(function () use ($queue, $table, $limit): int {
		$max  = $queue === 'delivery' ? 'COALESCE(ep.max_attempts, 5)' : '5';
		$join = $queue === 'delivery' ? 'LEFT JOIN plugin_alarmmanager_endpoints AS ep ON ep.id = j.endpoint_id' : '';
		$rows = alarmmanager_db_rows("SELECT j.id, j.status, j.attempts, j.lease_token, $max AS max_attempts FROM $table AS j $join
			WHERE (j.status = 'leased' AND j.lease_until <= UTC_TIMESTAMP(6)) OR (j.status = 'pending' AND j.attempts >= $max) ORDER BY j.lease_until, j.id LIMIT $limit FOR UPDATE SKIP LOCKED");

		foreach ($rows as $row) {
			$terminal = (int) $row['attempts'] >= (int) $row['max_attempts'];
			$code     = $row['status'] === 'leased' ? 'lease_expired' : 'attempts_exhausted';
			alarmmanager_db_write("UPDATE $table SET status = ?, lease_token = NULL, lease_until = NULL, last_error = ?, available_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6) WHERE id = ?",
				[$terminal ? 'failed' : 'pending', $code, $row['id']]);

			if ($queue === 'delivery' && $row['status'] === 'leased') {
				alarmmanager_db_write("UPDATE plugin_alarmmanager_attempts SET outcome = 'abandoned', code = 'lease_expired', ended_at = UTC_TIMESTAMP(6) WHERE delivery_id = ? AND lease_token = ? AND outcome = 'in_progress'", [$row['id'], $row['lease_token']]);
			}

			if ($terminal) {
				alarmmanager_failed_job($queue, (int) $row['id'], $code);
			}
		}

		return count($rows);
	});
}
function alarmmanager_claim_processing(int $lease_seconds = 180): ?array {
	if (!alarmmanager_runtime_enabled()) {
		return null;
	}
	$lease_seconds = max(1, min(600, $lease_seconds));

	return alarmmanager_transaction(function () use ($lease_seconds): ?array {
		$job = alarmmanager_db_row("SELECT j.id, j.event_row_id, j.attempts FROM plugin_alarmmanager_jobs AS j
			INNER JOIN plugin_alarmmanager_events AS e ON e.id = j.event_row_id
			WHERE j.status = 'pending' AND j.available_at <= UTC_TIMESTAMP(6) AND e.processing_poller_id = ?
			AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_jobs AS prior
				INNER JOIN plugin_alarmmanager_events AS pe ON pe.id = prior.event_row_id
				WHERE pe.stream_key = e.stream_key AND prior.status IN ('pending', 'leased', 'failed')
				AND (pe.sequence < e.sequence OR (pe.sequence = e.sequence AND prior.id < j.id)))
			ORDER BY (j.priority + FLOOR(TIMESTAMPDIFF(SECOND, j.created_at, UTC_TIMESTAMP()) / 30)) DESC, j.id
			LIMIT 1 FOR UPDATE SKIP LOCKED", [alarmmanager_local_poller()]);

		if (!$job) {
			return null;
		}
		$token = bin2hex(random_bytes(16));
		alarmmanager_db_write("UPDATE plugin_alarmmanager_jobs SET status = 'leased', attempts = attempts + 1, lease_token = ?, lease_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND), updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND status = 'pending'", [$token, $lease_seconds, $job['id']]);

		if (!alarmmanager_db_row("SELECT id FROM plugin_alarmmanager_jobs WHERE id = ? AND status = 'leased' AND lease_token = ?", [$job['id'], $token])) {
			return null;
		}

		return ['id' => (int) $job['id'], 'event_row_id' => (int) $job['event_row_id'], 'lease_token' => $token, 'attempts' => (int) $job['attempts'] + 1];
	});
}
function alarmmanager_claim_delivery(array $supported_types, int $lease_seconds = 180): ?array {
	$types = array_values(array_intersect(['restapi', 'webhook', 'email', 'script', 'snmptrap', 'syslog', 'websocket'], $supported_types));

	if (!$types || !alarmmanager_runtime_enabled() || alarmmanager_notifications_paused()) {
		return null;
	}
	$lease_seconds = max(1, min(600, $lease_seconds));

	return alarmmanager_transaction(function () use ($types, $lease_seconds): ?array {
		$slots    = implode(',', array_fill(0, count($types), '?'));
		$endpoint = alarmmanager_db_row("SELECT ep.id, ep.name, ep.type, ep.max_concurrency, ep.timeout_seconds, ep.min_interval_ms, ep.max_attempts
			FROM plugin_alarmmanager_endpoints AS ep WHERE ep.enabled = 1 AND ep.type IN ($slots) AND ep.next_start_at <= UTC_TIMESTAMP(6)
			AND (SELECT COUNT(*) FROM plugin_alarmmanager_deliveries AS active WHERE active.endpoint_id = ep.id AND active.status = 'leased' AND active.lease_until > UTC_TIMESTAMP(6)) < ep.max_concurrency
			AND EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries AS d INNER JOIN plugin_alarmmanager_events AS e ON e.id = d.event_row_id
				WHERE d.endpoint_id = ep.id AND d.status = 'pending' AND d.attempts < ep.max_attempts AND d.available_at <= UTC_TIMESTAMP(6) AND e.processing_poller_id = ?
				AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries AS prior WHERE prior.endpoint_id = d.endpoint_id AND prior.stream_key = d.stream_key AND prior.recipient = d.recipient
					AND prior.status IN ('pending', 'leased') AND (prior.sequence < d.sequence OR (prior.sequence = d.sequence AND prior.id < d.id))))
			ORDER BY ep.last_claim_at, ep.id LIMIT 1 FOR UPDATE SKIP LOCKED", [...$types, alarmmanager_local_poller()]);

		if (!$endpoint) {
			return null;
		}
		$job = alarmmanager_db_row("SELECT d.id, d.event_row_id, d.attempts, d.idempotency_key, d.recipient FROM plugin_alarmmanager_deliveries AS d
			INNER JOIN plugin_alarmmanager_events AS e ON e.id = d.event_row_id
			WHERE d.endpoint_id = ? AND d.status = 'pending' AND d.attempts < ? AND d.available_at <= UTC_TIMESTAMP(6) AND e.processing_poller_id = ?
			AND NOT EXISTS (SELECT 1 FROM plugin_alarmmanager_deliveries AS prior WHERE prior.endpoint_id = d.endpoint_id AND prior.stream_key = d.stream_key AND prior.recipient = d.recipient
				AND prior.status IN ('pending', 'leased') AND (prior.sequence < d.sequence OR (prior.sequence = d.sequence AND prior.id < d.id)))
			ORDER BY (d.priority + FLOOR(TIMESTAMPDIFF(SECOND, d.created_at, UTC_TIMESTAMP()) / 30)) DESC, d.id LIMIT 1 FOR UPDATE SKIP LOCKED", [$endpoint['id'], (int) $endpoint['max_attempts'], alarmmanager_local_poller()]);

		if (!$job) {
			return null;
		}
		$token = bin2hex(random_bytes(16));
		$lease = max($lease_seconds, (int) $endpoint['timeout_seconds'] + 15);
		alarmmanager_db_write("UPDATE plugin_alarmmanager_deliveries SET status = 'leased', attempts = attempts + 1, lease_token = ?, lease_until = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND), updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND status = 'pending'", [$token, $lease, $job['id']]);
		alarmmanager_db_write('UPDATE plugin_alarmmanager_endpoints SET last_claim_at = UTC_TIMESTAMP(6), next_start_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? MICROSECOND) WHERE id = ?', [(int) $endpoint['min_interval_ms'] * 1000, $endpoint['id']]);
		$next_attempt = alarmmanager_db_row('SELECT COALESCE(MAX(attempt_number), 0) + 1 AS number FROM plugin_alarmmanager_attempts WHERE delivery_id = ?', [$job['id']]);
		alarmmanager_db_write('INSERT INTO plugin_alarmmanager_attempts (delivery_id, attempt_number, lease_token, started_at) VALUES (?, ?, ?, UTC_TIMESTAMP(6))', [$job['id'], (int) $next_attempt['number'], $token]);

		return ['id' => (int) $job['id'], 'event_row_id' => (int) $job['event_row_id'], 'lease_token' => $token,
			'recipient' => $job['recipient'] ?? '', 'attempts'  => (int) $job['attempts'] + 1, 'idempotency_key' => $job['idempotency_key'], 'endpoint' => $endpoint];
	});
}
function alarmmanager_retry_delay(int $attempt): int {
	return min(3600, 2 ** min(10, max(1, $attempt))) + random_int(0, 3);
}
function alarmmanager_finish_delivery(array $claim, array $result): bool {
	require_once(__DIR__ . '/integrations.php');
	$outcome = $result['outcome'] ?? 'retry';
	$code    = $result['code'] ?? 'transport_error';

	if (!in_array($outcome, ['success', 'retry', 'failure'], true) || !is_string($code) || !preg_match('/\A[a-z0-9_]{1,32}\z/D', $code)) {
		$outcome = 'retry';
		$code    = 'invalid_transport_result';
	}
	$reference   = $outcome === 'success' && isset($result['external_reference']) ? json_encode(alarmmanager_external_reference_validate($result['external_reference']), JSON_THROW_ON_ERROR) : null;
	$retry_after = $result['retry_after'] ?? 0;
	$retry_after = is_int($retry_after) ? max(0, min(3600, $retry_after)) : 0;
	$duration    = $result['duration_ms'] ?? 0;
	$duration    = is_int($duration) ? max(0, $duration) : 0;

	$status = null;
	$found  = alarmmanager_transaction(function () use ($claim, $outcome, $code, $retry_after, $duration, $reference, &$status): bool {
		$job = alarmmanager_db_row("SELECT id, attempts FROM plugin_alarmmanager_deliveries WHERE id = ? AND status = 'leased' AND lease_token = ? AND lease_until > UTC_TIMESTAMP(6) FOR UPDATE", [$claim['id'], $claim['lease_token']]);

		if (!$job) {
			return false;
		}
		$terminal = $outcome === 'failure' || ($outcome !== 'success' && (int) $job['attempts'] >= (int) $claim['endpoint']['max_attempts']);
		$status   = $outcome === 'success' ? 'completed' : ($terminal ? 'failed' : 'pending');
		$delay    = $status  === 'pending' ? max($retry_after, alarmmanager_retry_delay((int) $job['attempts'])) : 0;
		alarmmanager_db_write('UPDATE plugin_alarmmanager_deliveries SET status = ?, last_error = ?, external_reference = ?, available_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND), lease_token = NULL, lease_until = NULL, updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND lease_token = ?', [$status, $outcome === 'success' ? '' : $code, $reference, $delay, $job['id'], $claim['lease_token']]);
		alarmmanager_db_write('UPDATE plugin_alarmmanager_attempts SET outcome = ?, code = ?, ended_at = UTC_TIMESTAMP(6), duration_ms = ? WHERE delivery_id = ? AND lease_token = ?', [$outcome, $code, $duration, $job['id'], $claim['lease_token']]);

		if ($terminal) {
			alarmmanager_failed_job('delivery', (int) $job['id'], $code);
		}

		return true;
	});

	// A final outcome, logged in plain language after the transaction commits: 'pending'
	// (still retrying) stays quiet, matching how a transient retry is not yet a failure.
	if ($found && ($status === 'completed' || $status === 'failed')) {
		alarmmanager_log_delivery_result($claim, $status, $code);
	}

	return $found;
}
/**
 * Best effort: a courtesy log line is never worth risking the delivery outcome it describes.
 * @param array<string, mixed> $claim
 */
function alarmmanager_log_delivery_result(array $claim, string $status, string $code): void {
	try {
		$row     = alarmmanager_db_row('SELECT payload FROM plugin_alarmmanager_events WHERE id = ?', [$claim['event_row_id']]);
		$payload = $row ? json_decode($row['payload'], true, 32) : null;
		$device  = is_array($payload) ? (string) ($payload['device']['hostname'] ?? '') : '';
		$device  = $device !== '' ? $device : 'an unknown device';
		$name    = (string) ($claim['endpoint']['name'] ?? 'its destination');

		// The hostname and destination name are only type/length checked upstream, so strip
		// control characters here to stop CR/LF in either value from forging extra log lines.
		$sanitize = static fn (string $value): string => (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value);
		$device   = $sanitize($device);
		$name     = $sanitize($name);

		alarmmanager_log($status === 'completed'
			? '- Processed alarm for ' . $device . '. Alarm sent to ' . $name . '.'
			: 'ERROR: Alarm delivery failed for ' . $device . ' to ' . $name . ': ' . $code);
	} catch (Throwable) {
		// Swallowed: see the comment above.
	}
}
function alarmmanager_fail_processing(array $claim, string $code = 'processing_error'): bool {
	if (!preg_match('/\A[a-z0-9_]{1,32}\z/D', $code)) {
		$code = 'processing_error';
	}

	return alarmmanager_transaction(function () use ($claim, $code): bool {
		$job = alarmmanager_db_row("SELECT id, attempts FROM plugin_alarmmanager_jobs WHERE id = ? AND status = 'leased' AND lease_token = ? AND lease_until > UTC_TIMESTAMP(6) FOR UPDATE", [$claim['id'], $claim['lease_token']]);

		if (!$job) {
			return false;
		}
		$terminal = (int) $job['attempts'] >= 5;
		alarmmanager_db_write('UPDATE plugin_alarmmanager_jobs SET status = ?, last_error = ?, available_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ? SECOND), lease_token = NULL, lease_until = NULL, updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND lease_token = ?', [$terminal ? 'failed' : 'pending', $code, $terminal ? 0 : alarmmanager_retry_delay((int) $job['attempts']), $job['id'], $claim['lease_token']]);

		if ($terminal) {
			alarmmanager_failed_job('processing', (int) $job['id'], $code);
		}

		return true;
	});
}
function alarmmanager_heartbeat(string $worker, string $role, string $status, ?int $job_id = null): void {
	alarmmanager_db_write('INSERT INTO plugin_alarmmanager_workers (worker_id, role, poller_id, pid, status, current_job_id, heartbeat_at)
		VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE status = VALUES(status), current_job_id = VALUES(current_job_id), heartbeat_at = VALUES(heartbeat_at)', [$worker, $role, alarmmanager_local_poller(), getmypid(), $status, $job_id]);
}
