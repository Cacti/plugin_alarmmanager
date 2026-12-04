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
 * Condition state and episode history of alarm streams. Callers own the
 * transaction; every lock taken here is held until it ends.
 */
final class AlarmStateStore {
	/**
	 * @return array<string, mixed> the stream's state, created empty for a first event
	 */
	public function lock(string $stream_key): array {
		alarmmanager_db_write('INSERT INTO plugin_alarmmanager_states (stream_key, updated_at) VALUES (?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE stream_key = stream_key', [$stream_key]);

		return alarmmanager_db_row('SELECT episode_id, last_sequence, active, acknowledged, severity, summary FROM plugin_alarmmanager_states WHERE stream_key = ? FOR UPDATE', [$stream_key]);
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public function save(string $stream_key, array $state, int $event_row_id): void {
		alarmmanager_db_write('UPDATE plugin_alarmmanager_states SET episode_id = ?, last_sequence = ?, active = ?, acknowledged = ?, severity = ?, summary = ?, last_event_id = ?, updated_at = UTC_TIMESTAMP(6) WHERE stream_key = ?',
			[$state['episode_id'], $state['last_sequence'], $state['active'], $state['acknowledged'], $state['severity'], $state['summary'], $event_row_id, $stream_key]);
	}

	/**
	 * @return bool whether the stream has an active condition; its row is then locked
	 */
	public function lockActive(string $stream_key): bool {
		return (bool) alarmmanager_db_row('SELECT last_event_id FROM plugin_alarmmanager_states WHERE stream_key = ? AND active = 1 FOR UPDATE', [$stream_key]);
	}

	public function acknowledge(string $stream_key, bool $acknowledged): void {
		alarmmanager_db_write('UPDATE plugin_alarmmanager_states SET acknowledged = ?, updated_at = UTC_TIMESTAMP(6) WHERE stream_key = ?', [$acknowledged ? 1 : 0, $stream_key]);
	}

	/**
	 * Makes the episode the stream's active one and supersedes any other.
	 *
	 * @return bool false when the episode already ended; a late raise must not reopen it
	 */
	public function openEpisode(string $stream_key, string $episode_id, string $occurred_at): bool {
		alarmmanager_db_write("INSERT INTO plugin_alarmmanager_episodes (stream_key, episode_id, status, raised_at) VALUES (?, ?, 'active', ?) ON DUPLICATE KEY UPDATE episode_id = episode_id", [$stream_key, $episode_id, self::datetime($occurred_at)]);
		$episode = alarmmanager_db_row('SELECT status FROM plugin_alarmmanager_episodes WHERE stream_key = ? AND episode_id = ? FOR UPDATE', [$stream_key, $episode_id]);

		if ($episode && $episode['status'] !== 'active') {
			return false;
		}
		alarmmanager_db_write("UPDATE plugin_alarmmanager_episodes SET status = 'superseded', ended_at = ? WHERE stream_key = ? AND status = 'active' AND episode_id <> ?", [self::datetime($occurred_at), $stream_key, $episode_id]);

		return true;
	}

	public function recoverEpisode(string $stream_key, string $episode_id, string $occurred_at): void {
		alarmmanager_db_write("UPDATE plugin_alarmmanager_episodes SET status = 'recovered', ended_at = ? WHERE stream_key = ? AND episode_id = ?", [self::datetime($occurred_at), $stream_key, $episode_id]);
	}

	/** Event times are ISO 8601 in UTC; the columns are DATETIME(6). */
	private static function datetime(string $occurred_at): string {
		return str_replace(['T', 'Z'], [' ', ''], $occurred_at);
	}
}
