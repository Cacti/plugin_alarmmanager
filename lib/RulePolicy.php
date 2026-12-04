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
 * A validated rule definition, as alarmmanager_validate_rule_definition()
 * returns it. Routing and the delivery recheck both read a rule through this
 * class, so they cannot disagree about a default.
 */
final class RulePolicy {
	/**
	 * @param array<string, mixed> $definition
	 */
	public function __construct(private readonly array $definition) {
	}

	/**
	 * @param array<string, mixed> $event
	 */
	public function matches(array $event): bool {
		return alarmmanager_rule_matches($this->definition, $event);
	}

	public function inMaintenance(string $occurred_at): bool {
		return $this->definition['maintenance_schedule'] !== null && alarmmanager_schedule_matches($this->definition['maintenance_schedule'], $occurred_at);
	}

	public function suppressesAcknowledged(): bool {
		return $this->definition['suppress_acknowledged'];
	}

	public function cooldownSeconds(): int {
		return $this->definition['cooldown_seconds'];
	}

	public function duplicateSeconds(): int {
		return $this->definition['duplicate_seconds'];
	}

	/**
	 * @return array<int, string> '' addresses the destination's own recipient
	 */
	public function recipients(int $endpoint_id): array {
		return $this->definition['recipient_overrides'][$endpoint_id] ?? [''];
	}

	/**
	 * @return ?array<mixed> the rule's message template for the destination, when it overrides the destination's own
	 */
	public function template(int $endpoint_id): ?array {
		return $this->definition['template_overrides'][$endpoint_id] ?? null;
	}
}
