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

declare(strict_types = 1);

namespace AlarmManager;

/**
 * What was last queued for an alarm stream at a destination. Cooldown and
 * duplicate suppression compare a new notification against this row. Callers
 * own the transaction.
 */
final class NotificationLedger {
	/**
	 * @return array<string, mixed> the row, locked until the transaction ends
	 */
	public function lock(string $stream_key, int $endpoint_id): array {
		// Materialize before locking: locking an absent unique key creates avoidable gap-lock deadlocks.
		alarmmanager_db_write("INSERT INTO plugin_alarmmanager_notification_state (stream_key, endpoint_id, episode_id, fingerprint, queued_at) VALUES (?, ?, '', ?, '1970-01-01') ON DUPLICATE KEY UPDATE stream_key = stream_key", [$stream_key, $endpoint_id, str_repeat('0', 64)]);

		return alarmmanager_db_row('SELECT episode_id, fingerprint, queued_at FROM plugin_alarmmanager_notification_state WHERE stream_key = ? AND endpoint_id = ? FOR UPDATE', [$stream_key, $endpoint_id]);
	}

	public function record(string $stream_key, int $endpoint_id, string $episode_id, string $fingerprint, string $queued_at): void {
		alarmmanager_db_write('INSERT INTO plugin_alarmmanager_notification_state (stream_key, endpoint_id, episode_id, fingerprint, queued_at)
						VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE episode_id = VALUES(episode_id), fingerprint = VALUES(fingerprint), queued_at = VALUES(queued_at)',
			[$stream_key, $endpoint_id, $episode_id, $fingerprint, $queued_at]);
	}
}
