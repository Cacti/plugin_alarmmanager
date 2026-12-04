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

require_once(__DIR__ . '/Suppressor.php');
require_once(__DIR__ . '/NotificationCandidate.php');

final class EndpointDisabled implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		return !$candidate->endpoint || !(bool) $candidate->endpoint['enabled'] ? 'endpoint_disabled' : null;
	}
}

final class SourceSuppressed implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		return ($candidate->event['context']['source_suppressed'] ?? false) ? 'source_suppressed' : null;
	}
}

final class MaintenanceWindow implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		return $candidate->policy->inMaintenance($candidate->event['occurred_at']) ? 'maintenance' : null;
	}
}

final class Acknowledged implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		$transition = $candidate->event['transition'];

		return $candidate->policy->suppressesAcknowledged() && (bool) $candidate->state['acknowledged'] && $transition !== 'recovered' && $transition !== 'occurrence' ? 'acknowledged' : null;
	}
}

/** The routing snapshot can be older than an administrator's change, so the live row decides. */
final class EndpointDisabledNow implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		$endpoint = alarmmanager_db_row('SELECT enabled FROM plugin_alarmmanager_endpoints WHERE id = ? FOR UPDATE', [$candidate->endpoint_id]);

		return !$endpoint || !$endpoint['enabled'] ? 'endpoint_disabled' : null;
	}
}

final class Cooldown implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		// Read before the recovery exemption: a recovery that is sent still takes the row lock its ledger update needs.
		$previous = $candidate->previous();

		if (!$previous || $candidate->event['transition'] === 'recovered') {
			return null;
		}

		return $previous['episode_id'] === $candidate->event['episode_id'] && $candidate->secondsSincePrevious() < $candidate->policy->cooldownSeconds() ? 'cooldown' : null;
	}
}

final class Duplicate implements Suppressor {
	public function reason(NotificationCandidate $candidate): ?string {
		$previous = $candidate->previous();

		if (!$previous || $candidate->event['transition'] === 'recovered') {
			return null;
		}

		return $previous['fingerprint'] === $candidate->fingerprint && $candidate->secondsSincePrevious() < $candidate->policy->duplicateSeconds() ? 'duplicate' : null;
	}
}
