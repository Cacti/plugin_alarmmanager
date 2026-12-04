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

use DateTimeImmutable;
use DateTimeZone;

/** One alarm event about to be sent to one destination under one rule. */
final class NotificationCandidate {
	/** @var ?array<string, mixed> */
	private ?array $previous = null;

	/**
	 * @param array<string, mixed>  $event
	 * @param array<string, mixed>  $state    the stream's condition state after the event was applied
	 * @param ?array<string, mixed> $endpoint the destination as the routing snapshot holds it
	 * @param int                   $now      database time, in seconds since the epoch
	 */
	public function __construct(
		public readonly array $event,
		public readonly array $state,
		public readonly string $stream_key,
		public readonly int $endpoint_id,
		public readonly ?array $endpoint,
		public readonly RulePolicy $policy,
		public readonly string $fingerprint,
		private readonly int $now,
		private readonly NotificationLedger $ledger
	) {
	}

	/**
	 * The last notification queued for this stream at this destination. The
	 * row is locked on first use, so a suppressor that decides earlier takes
	 * no lock.
	 *
	 * @return array<string, mixed>
	 */
	public function previous(): array {
		return $this->previous ??= $this->ledger->lock($this->stream_key, $this->endpoint_id);
	}

	public function secondsSincePrevious(): int {
		return $this->now - (new DateTimeImmutable($this->previous()['queued_at'], new DateTimeZone('UTC')))->getTimestamp();
	}
}
