<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Operational logging', function (): void {
	/** A minimal, always-succeeding transaction/query harness for alarmmanager_finish_delivery(). */
	$withDeliveryHarness = static function (?array $job, ?array $eventPayload): void {
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => 0;
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = static function ($sql, $params = []) use ($job, $eventPayload) {
			if (str_contains($sql, 'FROM plugin_alarmmanager_deliveries WHERE id')) {
				return $job ? [$job] : [];
			}

			if (str_contains($sql, 'SELECT payload FROM plugin_alarmmanager_events')) {
				return $eventPayload === null ? [] : [['payload' => json_encode($eventPayload)]];
			}

			return [];
		};
	};

	$claim = static function (int $attempts = 1): array {
		return ['id'                       => 1, 'event_row_id' => 7, 'lease_token' => 'tok', 'attempts' => $attempts, 'idempotency_key' => 'k',
			'endpoint'                        => ['id' => 5, 'name' => 'Ops SMS', 'type' => 'restapi', 'max_attempts' => 3]];
	};

	it('logs a plain language line on successful delivery', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log']         = [];
		$GLOBALS['alarmmanager_test_log_modules'] = [];
		$withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery($claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for core01. Alarm sent to Ops SMS.']);
		expect($GLOBALS['alarmmanager_test_log_modules'])->toBe(['Alarm Manager']);
	});

	it('logs an error on terminal failure', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		$withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery($claim(), ['outcome' => 'failure', 'code' => 'http_502']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['ERROR: Alarm delivery failed for core01 to Ops SMS: http_502']);
	});

	it('logs an error on exhausted retries', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		// attempts already at max_attempts (3): one more retry outcome is terminal.
		$withDeliveryHarness(['id' => 1, 'attempts' => 3], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery($claim(3), ['outcome' => 'retry', 'code' => 'transport_timeout']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['ERROR: Alarm delivery failed for core01 to Ops SMS: transport_timeout']);
	});

	it('stays quiet for a retry that can still be attempted again', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		$withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery($claim(1), ['outcome' => 'retry', 'code' => 'transport_timeout']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
	});

	it('logs nothing for an already handled job', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		// No row: another worker (or an expired lease) already finished this delivery.
		$withDeliveryHarness(null, ['device' => ['hostname' => 'core01']]);
		expect(alarmmanager_finish_delivery($claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeFalse();
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
	});

	it('falls back to readable placeholders when device context is missing', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		$withDeliveryHarness(['id' => 1, 'attempts' => 1], null);
		expect(alarmmanager_finish_delivery($claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for an unknown device. Alarm sent to Ops SMS.']);
	});

	it('prevents control characters in device and destination from forging log lines', function () use ($withDeliveryHarness, $claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_log'] = [];
		$job                              = $claim();
		$job['endpoint']['name']          = "Ops SMS\r\nWARNING: forged line";
		$withDeliveryHarness(['id' => 1, 'attempts' => 1], ['device' => ['hostname' => "core01\nINFO: injected"]]);
		expect(alarmmanager_finish_delivery($job, ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
		expect($GLOBALS['alarmmanager_test_log'])->toBe(['- Processed alarm for core01 INFO: injected. Alarm sent to Ops SMS WARNING: forged line.']);
		expect($GLOBALS['alarmmanager_test_log'])->toHaveCount(1);
	});

	it('never risks the delivery outcome on a courtesy log failure', function () use ($claim): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_cell_handler']    = static fn ($sql) => 0;
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = static function ($sql) {
			if (str_contains($sql, 'FROM plugin_alarmmanager_deliveries WHERE id')) {
				return [['id' => 1, 'attempts' => 1]];
			}

			if (str_contains($sql, 'SELECT payload FROM plugin_alarmmanager_events')) {
				throw new RuntimeException('storage_failure');
			}

			return [];
		};
		expect(alarmmanager_finish_delivery($claim(), ['outcome' => 'success', 'code' => 'http_200']))->toBeTrue();
	});

	it('reflects the pending row count in queue waiting count', function (): void {
		alarmmanager_test_load('includes/queue.php');
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => str_contains($sql, "status = 'pending'") ? [['waiting' => 4]] : [];
		expect(alarmmanager_queue_waiting_count())->toBe(4);
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => [];
		expect(alarmmanager_queue_waiting_count())->toBe(0);
	});

	it('logs a warning on queue pause and not on resume', function (): void {
		alarmmanager_test_load('includes/admin.php');
		$before = [$_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null, $GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];

		try {
			$_SESSION['sess_user_id']                     = 9;
			$_SERVER['REQUEST_METHOD']                    = 'POST';
			$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
			$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
			$GLOBALS['alarmmanager_test_csrf_valid']      = true;
			$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
			$GLOBALS['alarmmanager_test_query_handler']   = static fn ($sql) => str_contains($sql, 'plugin_realms') ? [['id' => 1]] : [];
			$GLOBALS['alarmmanager_test_log']             = [];
			alarmmanager_admin_action(['action' => 'queue_pause', 'revision' => 0]);
			alarmmanager_admin_action(['action' => 'queue_resume', 'revision' => 0]);
			expect($GLOBALS['alarmmanager_test_log'])->toBe(['WARNING: Alarm Queue paused by user user9', 'Alarm Queue resumed by user user9']);
		} finally {
			[$_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);
		}
	});

	it('shows the waiting count in queue section markup', function (): void {
		alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}

		// Not stubbed globally on this branch: the 'queue' section is otherwise untested.
		if (!function_exists('html_start_box')) {
			function html_start_box(...$args) {
				print '<table>';
			}
			function html_end_box(...$args) {
				print '</table>';
			}
			function html_header(...$args) {
			}
		}
		$GLOBALS['alarmmanager_test_query_handler'] = static fn ($sql) => match (true) {
			str_contains($sql, 'remote_history')       => [['name' => 'remote', 'waiting' => 25]],
			str_contains($sql, 'COUNT(*) AS waiting')  => [['waiting' => 3, 'oldest' => '2026-10-27 03:00:00']],
			default                                    => []
		};
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], 'queue');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		expect($html)->toContain('<div class="alarmmanagerQueueCounter"><strong>3</strong>');
		expect($html)->toContain('waiting messages');
		// Main also shows what collectors report waiting, and its Clear covers them.
		expect($html)->toContain('Also waiting on collectors: remote 25');
		expect($html)->toContain('waiting notifications on main and its collectors?');
	});

	it('links the test result and failed work to the Events searches', function (): void {
		alarmmanager_test_load('includes/admin_view.php');
		alarmmanager_test_load('includes/workers.php');
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (): array => [];
		$GLOBALS['alarmmanager_test_cell_handler']  = static fn (): int => 0;
		$render                                     = static function (string $section): string {
			ob_start();

			try {
				alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => []]], $section);

				return (string) ob_get_contents();
			} finally {
				ob_end_clean();
			}
		};
		$_SESSION['alarmmanager_test_result'] = 'Test sent.';

		try {
			expect($render('endpoints'))->toContain('<a href="alarmmanager.php?tab=events">View delivery results</a>');
			$health = $render('health');
			preg_match_all('/<a href="(alarmmanager\.php\?tab=events&amp;query=[^"]+)">([^<]+)</', $health, $links, PREG_SET_ORDER);
			expect(substr_count($health, 'class="alarmmanagerTableScroll"'))->toBe(2);
			expect($health)->toContain('tabindex="0" role="region" aria-label="Local queue health"')
				->toContain('tabindex="0" role="region" aria-label="Local worker health"');
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler'], $GLOBALS['alarmmanager_test_cell_handler'], $_SESSION['alarmmanager_test_result']);
		}

		$search = static function (string $href): array {
			parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);

			return json_decode($query['query'], true)['conditions'];
		};
		expect(array_column($links, 2))->toBe(['Failed processing jobs and replay', 'Failed deliveries and replay']);
		expect($search($links[0][1]))->toBe([['field' => 'processing_status', 'operator' => '=', 'value' => 'failed']]);
		expect($search($links[1][1]))->toBe([['field' => 'delivery_status', 'operator' => '=', 'value' => 'failed']]);
	});
});
