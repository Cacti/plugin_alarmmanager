<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Admin alert', function (): void {
	$alert = static function (): array {
		return ['contract_version' => 1, 'status' => 'unhandled', 'event_id' => 'admin-test-1',
			'occurred_at'             => '2026-10-25T12:00:00Z', 'collector_id' => 3,
			'subject'                 => 'Cacti System Warning', 'message' => 'Poller output not empty'];
	};

	it('handles submission ownership fallback and recursion', function () use ($alert): void {
		alarmmanager_test_load('includes/admin_alert.php');
		$config                         = $GLOBALS['config'];
		$GLOBALS['config']['poller_id'] = 3;
		$alertPayload                   = $alert();
		$events                         = [];

		$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql, $params) {
			expect($sql)->toBe('SELECT name FROM poller WHERE id = ?');
			expect($params)->toBe([3]);

			return [['name' => 'Main Poller']];
		};

		try {
			foreach (['accepted', 'already_accepted', 'unhandled', 'failed', 'throw', 'invalid'] as $reply) {
				$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $envelope) use ($reply, $alertPayload, &$events) {
					expect($hook)->toBe('alarmmanager_submit');
					expect($envelope['contract_version'])->toBe(1);
					expect($envelope['status'])->toBe('unhandled');
					expect(alarmmanager_admin_alert($alertPayload))->toBe($alertPayload);
					$events[] = $envelope['event'];

					if ($reply === 'throw') {
						throw new RuntimeException('storage unavailable');
					}

					return $reply === 'invalid' ? null : ['status' => $reply];
				};
				$expected = array_replace($alertPayload, ['status' => in_array($reply, ['accepted', 'already_accepted'], true) ? $reply : 'unhandled']);
				expect(alarmmanager_admin_alert($alertPayload))->toBe($expected);
			}
			expect($events)->toHaveCount(6);
			expect(array_unique(array_map('serialize', $events)))->toHaveCount(1);
			$event = $events[0];
			expect($event['source'])->toBe('cacti');
			expect($event['source_instance'])->toBe('poller:3');
			expect($event['resource_id'])->toBe('poller:3');
			expect($event['alarm_key'])->toBe('admin_alert:' . $alertPayload['event_id']);
			expect($event['transition'])->toBe('occurrence');
			expect($event['severity'])->toBe('warning');
			expect($event['collector_id'])->toBe(3);
			expect($event['device']['id'])->toBeNull();
			expect($event['device']['hostname'])->toBe(gethostname());
			expect($event['device']['description'])->toBe('Main Poller');
			expect($event['device']['collector_name'])->toBe('Main Poller');
			expect($event['device']['location'])->toBe('');
			expect($event['device']['contact'])->toBe('');
			expect($event['summary'])->toBe($alertPayload['subject']);
			expect($event['details'])->toBe($alertPayload['message']);
			expect($event['event_id'])->toBe($alertPayload['event_id']);
			expect($event['episode_id'])->toBe($alertPayload['event_id']);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

	it('delivers independent occurrences and keeps retries stale', function () use ($alert): void {
		alarmmanager_test_load('includes/admin_alert.php');
		alarmmanager_test_load('includes/lifecycle.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$states                                    = [];
		$dispositions                              = [];
		$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $envelope) use (&$states, &$dispositions) {
			$event                           = $envelope['event'];
			$key                             = alarmmanager_stream_key($event, 'centralized');
			[$states[$key], $dispositions[]] = alarmmanager_transition($states[$key] ?? ['last_sequence' => 0], $event);

			return ['status' => 'accepted'];
		};

		try {
			$first  = $alert();
			$second = array_replace($first, ['event_id' => 'admin-test-2']);
			expect(alarmmanager_admin_alert($first)['status'])->toBe('accepted');
			expect(alarmmanager_admin_alert($second)['status'])->toBe('accepted');
			expect(alarmmanager_admin_alert($first)['status'])->toBe('accepted');
			expect($dispositions)->toBe(['occurrence', 'occurrence', 'stale']);
			expect($states)->toHaveCount(2);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

	it('falls back collector name without inventing device identity', function () use ($alert): void {
		alarmmanager_test_load('includes/admin_alert.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$event                                     = null;
		$GLOBALS['alarmmanager_test_hook_handler'] = static function ($hook, $envelope) use (&$event) {
			$event = $envelope['event'];

			return ['status' => 'accepted'];
		};

		try {
			expect(alarmmanager_admin_alert($alert())['status'])->toBe('accepted');
			expect($event['device']['description'])->toBe('Poller #3');
			expect($event['device']['collector_name'])->toBe('Poller #3');
			expect($event['device']['id'])->toBeNull();
		} finally {
			$GLOBALS['config'] = $config;
		}
	});

	it('does not submit invalid or already handled alerts', function () use ($alert): void {
		alarmmanager_test_load('includes/admin_alert.php');
		$config                                    = $GLOBALS['config'];
		$GLOBALS['config']['poller_id']            = 3;
		$GLOBALS['alarmmanager_test_hook_handler'] = static function (): never {
			throw new RuntimeException('Invalid or already handled input must not reach ingestion.');
		};

		try {
			foreach (['collector_id' => 1, 'subject' => str_repeat('x', 513), 'message' => [],
				'occurred_at'           => 'invalid', 'event_id' => '', 'contract_version' => 2, 'status' => 'accepted'] as $key => $value) {
				$bad = array_replace($alert(), [$key => $value]);
				expect(alarmmanager_admin_alert($bad))->toBe($bad);
			}
			expect(alarmmanager_admin_alert(null))->toBeNull();
			expect(alarmmanager_admin_alert([]))->toBe([]);
		} finally {
			$GLOBALS['config'] = $config;
		}
	});
});
