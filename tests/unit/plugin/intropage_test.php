<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Intropage', function (): void {
	beforeEach(function (): void {
		alarmmanager_test_load('includes/intropage.php');
		alarmmanager_test_load('includes/dashboard_cards.php');
		$GLOBALS['alarmmanager_test_config_options'] = [];
		$GLOBALS['alarmmanager_test_log']            = [];
		$GLOBALS['alarmmanager_test_intropage']      = ['registered' => [], 'register_calls' => 0, 'result' => true, 'unregistered' => [], 'plugin_unregistered' => [], 'saved' => []];
		$GLOBALS['alarmmanager_test_lines']          = [];
		$GLOBALS['alarmmanager_test_user_realms']    = [];
		$GLOBALS['alarmmanager_test_tables']         = [];

		// Intropage's line-count helper, declared for every test so row budgets never depend on test order.
		if (!function_exists('get_panel_lines_count')) {
			function get_panel_lines_count(string $height, int $user_id): int {
				$lines = $GLOBALS['alarmmanager_test_lines'][$user_id] ?? 5;

				return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
			}
		}
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_test_tables'], $GLOBALS['alarmmanager_test_db']);
	});

	/** Recording doubles for Intropage's registration API, declared only once Intropage is "installed". */
	$installIntropage = static function (): void {
		if (!function_exists('intropage_register_panel')) {
			function intropage_register_panel(array $panel) {
				$state = &$GLOBALS['alarmmanager_test_intropage'];
				$state['register_calls']++;

				if ($state['result'] instanceof Throwable) {
					throw $state['result'];
				}

				if ($state['result'] === true) {
					$state['registered'][$panel['panel_id']] = $panel;
				}

				return $state['result'];
			}

			function intropage_get_panel_registrations(string $plugin = ''): array {
				return array_values(array_filter($GLOBALS['alarmmanager_test_intropage']['registered'], static fn (array $panel): bool => $panel['plugin'] === $plugin));
			}

			function intropage_unregister_panel(string $panel_id): bool {
				$GLOBALS['alarmmanager_test_intropage']['unregistered'][] = $panel_id;
				unset($GLOBALS['alarmmanager_test_intropage']['registered'][$panel_id]);

				return true;
			}

			function intropage_unregister_plugin_panels(string $plugin): int {
				$GLOBALS['alarmmanager_test_intropage']['plugin_unregistered'][] = $plugin;

				return 0;
			}

			function save_panel_result(array $panel, int $user_id = 0): void {
				$GLOBALS['alarmmanager_test_intropage']['saved'][] = [$panel, $user_id];
			}
		}
	};

	/**
	 * Answer queries by SQL fragment; Alarm Manager's realms resolve to ids 1 (View) and 2 (Administration).
	 *
	 * @param array<string, list<array<string, mixed>>> $rows Rows keyed by a fragment of the SQL that returns them.
	 */
	$answer = static function (array $rows): void {
		$GLOBALS['alarmmanager_test_queries']       = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use ($rows): array {
			if (str_contains($sql, 'FROM plugin_realms')) {
				return [['id' => $params[1] === 'alarmmanager.php' ? 1 : 2]];
			}

			$GLOBALS['alarmmanager_test_queries'][] = [$sql, $params];

			foreach ($rows as $fragment => $result) {
				if (str_contains($sql, $fragment)) {
					return $result;
				}
			}

			return [];
		};
	};

	/** Give a user the Alarm Manager View realm (101), and Cacti and Alarm Manager administration (1, 102) when $admin. */
	$grant = static function (int $user_id, bool $admin): void {
		$GLOBALS['alarmmanager_test_config_options']['auth_method'] = '1';
		$GLOBALS['alarmmanager_test_user_realms'][$user_id]         = $admin ? [1, 101, 102] : [101];
	};

	/**
	 * In-memory Intropage panel tables behind the database doubles: data rows by id,
	 * dashboard placements keyed "panel_id:user_id:dashboard_id", and render-cache rows.
	 *
	 * @param array<int, array<string, mixed>> $data
	 * @param list<array<string, int|string>>  $placements
	 * @param list<int>                        $cache
	 */
	$intropageTables = static function (array $data, array $placements, array $cache): void {
		$GLOBALS['alarmmanager_test_tables'] = ['plugin_intropage_panel_data', 'plugin_intropage_panel_dashboard', 'plugin_intropage_panel_render_cache'];
		$GLOBALS['alarmmanager_test_db']     = ['data' => $data, 'placements' => [], 'cache' => $cache, 'next' => max(array_keys($data)) + 1];

		foreach ($placements as $placement) {
			$GLOBALS['alarmmanager_test_db']['placements'][$placement['panel_id'] . ':' . $placement['user_id'] . ':' . $placement['dashboard_id']] = $placement;
		}

		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params): array {
			$db = $GLOBALS['alarmmanager_test_db'];

			if (str_contains($sql, 'FROM plugin_intropage_panel_dashboard')) {
				$users = array_unique(array_column(array_filter($db['placements'], static fn (array $p): bool => $p['panel_id'] === $params[0] && $p['user_id'] > 0), 'user_id'));

				return array_map(static fn (int $user): array => ['user_id' => $user], array_values($users));
			}

			$shared = str_contains($sql, 'user_id = 0');
			$rows   = array_filter($db['data'], static fn (array $row): bool => $row['panel_id'] === $params[0] && ($shared ? $row['user_id'] === 0 : $row['user_id'] > 0));

			return array_map(static fn (int $id, array $row): array => ['id' => $id] + $row, array_keys($rows), array_values($rows));
		};
		$GLOBALS['alarmmanager_test_execute_handler'] = static function (string $sql, array $params): bool {
			$db = &$GLOBALS['alarmmanager_test_db'];

			if (str_starts_with($sql, 'INSERT INTO plugin_intropage_panel_data')) {
				$db['data'][$db['next']++] = ['panel_id' => $params[0], 'user_id' => $params[1], 'priority' => $params[2], 'refresh_interval' => $params[3], 'trend_interval' => $params[4], 'height' => $params[5], 'due' => $params[6]];
			} elseif (str_starts_with($sql, 'UPDATE IGNORE plugin_intropage_panel_dashboard')) {
				foreach ($db['placements'] as $key => $placement) {
					$moved = $params[0] . ':' . $params[2] . ':' . $placement['dashboard_id'];

					if ($placement['panel_id'] === $params[1] && $placement['user_id'] === $params[2] && !isset($db['placements'][$moved])) {
						unset($db['placements'][$key]);
						$db['placements'][$moved] = ['panel_id' => $params[0]] + $placement;
					}
				}
			} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_dashboard')) {
				$db['placements'] = array_filter($db['placements'], static fn (array $p): bool => $p['panel_id'] !== $params[0]);
			} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_render_cache')) {
				$db['cache'] = array_values(array_diff($db['cache'], [$params[0]]));
			} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_data')) {
				unset($db['data'][$params[0]]);
			} else {
				throw new RuntimeException('Unexpected test write: ' . $sql);
			}

			return true;
		};

		$GLOBALS['alarmmanager_test_cell_handler'] = static function (string $sql, array $params): int|false {
			foreach ($GLOBALS['alarmmanager_test_db']['data'] as $id => $row) {
				if (str_contains($sql, 'FROM plugin_intropage_panel_data') && $row['panel_id'] === $params[0] && $row['user_id'] === $params[1]) {
					return $id;
				}
			}

			return false;
		};
	};

	it('does nothing on sync without Intropage', function (): void {
		if (function_exists('intropage_register_panel')) {
			// The Intropage doubles are already declared here; check the absent case in a fresh process.
			$script = 'define("POLLER_VERBOSITY_MEDIUM", 5); require ' . var_export(dirname(__DIR__, 3) . '/includes/intropage.php', true) . '; alarmmanager_intropage_sync(true); echo "skipped";';
			expect((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)))->toBe('skipped');

			return;
		}

		alarmmanager_intropage_sync(true);
		alarmmanager_intropage_unregister();

		expect($GLOBALS['alarmmanager_test_config_options'])->toBe([]);
	});

	it('defines panels that fit Intropage limits', function (): void {
		$panels = alarmmanager_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect($panels)->toHaveCount(10);
		expect(array_unique($ids))->toBe($ids);
		expect($ids)->toBe(array_map(static fn (string $card): string => 'alarmmanager_fleet_' . $card, array_keys(alarmmanager_dashboard_card_meta())));

		foreach ($panels as $panel) {
			expect($panel['panel_id'])->toMatch('/\A[a-z0-9_]{1,50}\z/');
			expect(is_numeric($panel['panel_id']))->toBeFalse();
			expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
			expect(strlen($panel['class']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
			expect($panel['width'])->toBe('quarter-panel');
			expect($panel['height'])->toBe('normal');
			expect($panel['level'])->toBe(1);
			expect($panel)->not->toHaveKey('enabled');
			expect($panel['request_vars'])->toBe([]);
			expect(dirname(__DIR__, 3) . '/' . substr($panel['include_file'], strlen('plugins/alarmmanager/')))->toBeFile();
		}
	});

	it('registers once and skips until forced or changed', function () use ($installIntropage): void {
		$installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		alarmmanager_intropage_sync();
		expect($state['register_calls'])->toBe(10);
		expect($GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync'])->toMatch('/\A[a-f0-9]{64}\z/');

		alarmmanager_intropage_sync();
		expect($state['register_calls'])->toBe(10);

		alarmmanager_intropage_sync(true);
		expect($state['register_calls'])->toBe(20);

		unset($state['registered']['alarmmanager_fleet_queues']);
		alarmmanager_intropage_sync();
		expect($state['register_calls'])->toBe(30);

		// Same count, different ids: a retired panel stands in for a missing one.
		unset($state['registered']['alarmmanager_fleet_queues']);
		$state['registered']['alarmmanager_fleet_retired'] = ['panel_id' => 'alarmmanager_fleet_retired', 'plugin' => 'alarmmanager'];
		alarmmanager_intropage_sync();
		expect($state['unregistered'])->toBe(['alarmmanager_fleet_retired']);
		expect($state['registered'])->toHaveKey('alarmmanager_fleet_queues');
		expect($state['registered'])->toHaveCount(10);
	});

	it('logs failed registration and retries', function () use ($installIntropage): void {
		$installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		$failures = [
			'Intropage panel alarmmanager_fleet_overview was not registered: The \'name\' must be 30 characters or fewer.' => ['The \'name\' must be 30 characters or fewer.'],
			'Intropage panel alarmmanager_fleet_overview was not registered: unknown error'                                => false
		];

		foreach ($failures as $message => $result) {
			$state['result']                  = $result;
			$GLOBALS['alarmmanager_test_log'] = [];
			alarmmanager_intropage_sync();

			expect($GLOBALS['alarmmanager_test_log'])->toContain($message);
			expect($GLOBALS['alarmmanager_test_config_options'])->not->toHaveKey('alarmmanager_intropage_sync');
		}
	});

	it('withdraws panels and forgets sync state on unregister', function () use ($installIntropage): void {
		$installIntropage();
		$GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync'] = 'hash';

		alarmmanager_intropage_unregister();

		expect($GLOBALS['alarmmanager_test_intropage']['plugin_unregistered'])->toBe(['alarmmanager']);
		expect($GLOBALS['alarmmanager_test_config_options'])->not->toHaveKey('alarmmanager_intropage_sync');
	});

	it('runs poller sync on the main poller without breaking the cycle', function () use ($installIntropage): void {
		$installIntropage();
		alarmmanager_test_load('includes/polling.php');
		$before = $GLOBALS['config'];

		try {
			$GLOBALS['config']['poller_id'] = 2;
			alarmmanager_poller_bottom(['poller_bottom']);
			expect($GLOBALS['alarmmanager_test_intropage']['register_calls'])->toBe(0);

			$GLOBALS['config']['poller_id'] = 1;
			alarmmanager_poller_bottom(['poller_bottom']);
			expect($GLOBALS['alarmmanager_test_intropage']['register_calls'])->toBe(10);

			$GLOBALS['alarmmanager_test_intropage']['result'] = new RuntimeException('registration table missing');
			unset($GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync']);
			$GLOBALS['alarmmanager_test_workers'] = [];
			alarmmanager_poller_bottom(['poller_bottom']);
			expect(implode("\n", $GLOBALS['alarmmanager_test_log']))->toContain('Intropage panel sync failed; panels re-sync on the next poller cycle');
			expect($GLOBALS['alarmmanager_test_workers'])->toHaveCount(2);
		} finally {
			$GLOBALS['config'] = $before;
		}
	});

	it('composes dashboard data from the card statistics', function () use ($answer): void {
		$answer([
			'AS bucket'                        => [['bucket' => 0, 'label' => 'raised', 'count' => 2]],
			'e.severity AS label'              => [['label' => 'critical', 'count' => 3]],
			'e.source AS label'                => [['label' => 'thold', 'count' => 4]],
			'd.status AS label'                => [['label' => 'failed', 'count' => 1]],
			'a.outcome AS label'               => [['label' => 'success', 'count' => 5]],
			'r.reason AS label'                => [['label' => 'matched', 'count' => 6]],
			'AS average_ms'                    => [['endpoint_id' => 1, 'label' => 'Slack', 'attempts' => 2, 'successes' => 2, 'average_ms' => 10]],
			'j.status AS label'                => [['label' => 'pending', 'count' => 1, 'oldest_age_seconds' => 5]],
			'FROM plugin_alarmmanager_workers' => [['role' => 'delivery', 'status' => 'running', 'pid' => 9, 'poller_id' => 1, 'age_seconds' => 3]],
			'COUNT(*) AS events'               => [['events' => 2, 'raised' => 2, 'recovered' => 0, 'occurrences' => 0]],
			'AS active'                        => [['active' => 1, 'acknowledged' => 0]]
		]);
		$filters = alarmmanager_report_filters(['range' => 86400]);
		$admin   = ['user_id' => 1, 'admin' => true, 'device_sql' => '1 = 1'];
		$result  = alarmmanager_dashboard_data($admin, $filters);

		$GLOBALS['alarmmanager_test_queries'] = [];
		$live                                 = alarmmanager_dashboard_data($admin, $filters, true);
		expect($live['current'])->toBe($result['current']);
		expect($live['workers'])->toBe($result['workers']);
		expect($live['historical'])->toBe([]);
		expect($live['panels'])->toBe([]);
		expect(implode("\n", array_column($GLOBALS['alarmmanager_test_queries'], 0)))->not->toContain('received_at >=');

		expect(array_keys($result))->toBe(['can_admin', 'filters', 'historical', 'current', 'panels', 'workers', 'bucket_seconds', 'notifications_paused']);
		expect($result['bucket_seconds'])->toBe(600);
		expect(array_keys($result['panels']))->toBe(['transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints']);

		foreach ($result['panels'] as $card => $rows) {
			expect($rows)->toBe(alarmmanager_dashboard_card_data($card, $admin, $filters));
		}

		expect(array_keys($result['current']))->toBe(['conditions', 'queues']);
		expect(array_keys($result['current']['queues']))->toBe(['processing', 'delivery']);
		expect($result['workers'][0]['role'])->toBe('delivery');
		expect(alarmmanager_dashboard_data(['admin' => false] + $admin, $filters)['workers'])->toBe([]);
		expect([alarmmanager_dashboard_bucket(3600), alarmmanager_dashboard_bucket(604800), alarmmanager_dashboard_bucket(2592000)])->toBe([60, 3600, 86400]);

		expect(static fn () => alarmmanager_dashboard_card_data('unknown', $admin, $filters))->toThrow(InvalidArgumentException::class);
	});

	it('maps card severity to Intropage alarms', function (): void {
		$cases = [
			['overview', ['active' => 0, 'acknowledged' => 0, 'queued' => 0, 'failed' => 0, 'paused' => false, 'admin' => false], 'ok'],
			['overview', ['active' => 2, 'acknowledged' => 1, 'queued' => 0, 'failed' => 0, 'paused' => false, 'admin' => false], 'warn'],
			['overview', ['active' => 2, 'acknowledged' => 2, 'queued' => 0, 'failed' => 0, 'paused' => false, 'admin' => false], 'ok'],
			['overview', ['active' => 0, 'acknowledged' => 0, 'queued' => 0, 'failed' => 0, 'paused' => true, 'admin' => false], 'warn'],
			['overview', ['active' => 0, 'acknowledged' => 0, 'queued' => 0, 'failed' => 1, 'paused' => false, 'admin' => false], 'crit'],
			['transitions', [], 'none'],
			['transitions', [['label' => 'raised', 'count' => 2], ['label' => 'recovered', 'count' => 1]], 'warn'],
			['transitions', [['label' => 'raised', 'count' => 1], ['label' => 'recovered', 'count' => 1], ['label' => 'other', 'count' => 9]], 'ok'],
			['severity', [['label' => 'info', 'count' => 1], ['label' => 'major', 'count' => 1]], 'crit'],
			['severity', [['label' => 'warning', 'count' => 1]], 'warn'],
			['source', [['label' => 'thold', 'count' => 1]], 'ok'],
			['deliveries', [['label' => 'completed', 'count' => 1]], 'ok'],
			['attempts', [['label' => 'retry', 'count' => 1]], 'warn'],
			['endpoints', [['label' => 'a', 'attempts' => 2, 'successes' => 0]], 'crit'],
			['endpoints', [['label' => 'a', 'attempts' => 2, 'successes' => 1]], 'warn'],
			['endpoints', [['label' => 'a', 'attempts' => 2, 'successes' => 2]], 'ok'],
			['queues', ['processing' => [], 'delivery' => []], 'ok'],
			['queues', ['processing' => [['label' => 'pending', 'count' => 1]], 'delivery' => [['label' => 'failed', 'count' => 0]]], 'warn'],
			['queues', ['processing' => [], 'delivery' => [['label' => 'failed', 'count' => 2]]], 'crit'],
			['workers', [['status' => 'idle', 'age_seconds' => 31]], 'crit'],
			['workers', [['status' => 'busy', 'age_seconds' => 5]], 'ok'],
			['workers', [['status' => 'stopped', 'age_seconds' => 900], ['status' => 'idle', 'age_seconds' => 5]], 'ok']
		];

		foreach ($cases as [$card, $data, $expected]) {
			expect(alarmmanager_dashboard_card_severity($card, $data))->toBe($expected);
		}

		expect(array_map(alarmmanager_intropage_alarm(...), ['crit', 'down', 'error', 'warn', 'ok', 'up', 'none', 'unknown']))->toBe(['red', 'red', 'red', 'yellow', 'green', 'green', 'grey', 'grey']);
	});

	it('renders card bodies using card widget markup', function (): void {
		$transitions = alarmmanager_dashboard_card_body('transitions', [['bucket' => 0, 'label' => 'raised', 'count' => 1200], ['bucket' => 60, 'label' => 'raised', 'count' => 1]]);
		expect($transitions)->toContain('<div class="ccTile ccTile--down"><span class="ccTileValue">1,201</span><span class="ccTileLabel">raised</span></div>');
		expect(substr_count($transitions, 'class="ccTile '))->toBe(5);

		$source = alarmmanager_dashboard_card_body('source', [['label' => '<b>thold</b>', 'count' => 4], ['label' => 'syslog', 'count' => 2]]);
		expect($source)->toContain('<span class="ccDistLabel" title="&lt;b&gt;thold&lt;/b&gt;">&lt;b&gt;thold&lt;/b&gt;</span>');
		expect($source)->toContain('ccDistFill--none" style="width:50.00%"');

		expect(alarmmanager_dashboard_card_body('deliveries', [['label' => 'failed', 'count' => 3]]))->toContain('ccDistFill--down" style="width:100.00%"');
		expect(alarmmanager_dashboard_card_body('endpoints', [['label' => 'Slack', 'attempts' => 4, 'successes' => 2, 'average_ms' => 15]]))->toContain('ccDistFill--warn" style="width:50.00%"><');
		expect(alarmmanager_dashboard_card_body('endpoints', [['label' => 'Slack', 'attempts' => 4, 'successes' => 2, 'average_ms' => 15]]))->toContain('<span class="ccDistValue">2/4 ok, 15 ms</span>');
		expect(alarmmanager_dashboard_card_body('endpoints', [['label' => 'Idle', 'attempts' => 0, 'successes' => 0, 'average_ms' => 0]]))->toContain('ccDistFill--down" style="width:0.00%"');
		expect(alarmmanager_dashboard_card_body('queues', ['processing' => [], 'delivery' => [['label' => 'pending', 'count' => 2, 'oldest_age_seconds' => 40]]]))->toContain('<span class="ccDistLabel" title="Delivery pending">');
		expect(alarmmanager_dashboard_card_body('workers', [['role' => 'delivery', 'status' => 'running', 'pid' => 7, 'poller_id' => 1, 'age_seconds' => 45]]))->toContain('<div class="ccTile ccTile--down"><span class="ccTileValue">delivery</span><span class="ccTileLabel">running, poller 1, PID 7, heartbeat 45s ago</span></div>');

		expect(alarmmanager_dashboard_card_body('severity', []))->toBe('<p class="ccEmpty">No matching records.</p>');
		expect(alarmmanager_dashboard_card_body('endpoints', []))->toBe('<p class="ccEmpty">No attempts in this window.</p>');
		expect(alarmmanager_dashboard_card_body('queues', ['processing' => [], 'delivery' => []]))->toBe('<p class="ccEmpty">Queues are empty.</p>');
		expect(alarmmanager_dashboard_card_body('workers', []))->toBe('<p class="ccEmpty">No recent workers.</p>');
	});

	/** Intropage loads only the Card API stylesheets, so panels may use no other class and link no plugin stylesheet. */
	it('uses only Card API classes and links no stylesheet in panel bodies', function () use ($installIntropage): void {
		$css     = alarmmanager_test_read_source('css/card-widgets.css');
		$samples = [
			'overview'    => ['active' => 2, 'acknowledged' => 1, 'queued' => 3, 'failed' => 1, 'paused' => false, 'admin' => false],
			'transitions' => [['bucket' => 0, 'label' => 'raised', 'count' => 1], ['bucket' => 0, 'label' => 'occurrence', 'count' => 1]],
			'severity'    => [['label' => 'critical', 'count' => 1], ['label' => 'minor', 'count' => 1], ['label' => 'info', 'count' => 1], ['label' => 'other', 'count' => 1]],
			'source'      => [],
			'deliveries'  => [['label' => 'failed', 'count' => 1]],
			'attempts'    => [['label' => 'success', 'count' => 1]],
			'suppression' => [['label' => 'matched', 'count' => 1]],
			'endpoints'   => [['label' => 'a', 'attempts' => 2, 'successes' => 1, 'average_ms' => 1]],
			'queues'      => ['processing' => [['label' => 'leased', 'count' => 1, 'oldest_age_seconds' => 1]], 'delivery' => []],
			'workers'     => [['role' => 'delivery', 'status' => 'running', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]]
		];

		foreach ($samples as $card => $data) {
			$html = alarmmanager_dashboard_card_body($card, $data);
			expect($html)->not->toContain('<link');
			preg_match_all('/class="([^"]*)"/', $html, $matches);

			foreach (preg_split('/\s+/', implode(' ', $matches[1]), -1, PREG_SPLIT_NO_EMPTY) as $class) {
				// Core lib/html.php emits the neutral "--none" modifier unstyled as well; its base class carries the look.
				$styled = str_ends_with($class, '--none') ? substr($class, 0, -6) : $class;
				expect($css)->toMatch('/\.' . preg_quote($styled, '/') . '\b/');
			}
		}

		$installIntropage();
		alarmmanager_intropage_update(['id' => 1, 'panel_id' => 'alarmmanager_fleet_workers'], 0);
		expect($GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data'])->not->toContain('<link');
	});

	it('follows Intropage lines for row budget', function (): void {
		// Without Intropage the core default of 5 applies; check it in a process that has no line-count helper.
		$script = 'define("POLLER_VERBOSITY_MEDIUM", 5); require ' . var_export(dirname(__DIR__, 3) . '/includes/intropage.php', true) . '; echo alarmmanager_intropage_lines(["height" => "triple"], 1);';
		expect((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)))->toBe('5');

		$GLOBALS['alarmmanager_test_lines'] = [3 => 7];
		expect([alarmmanager_intropage_lines(['height' => 'normal'], 0), alarmmanager_intropage_lines(['height' => 'double'], 0), alarmmanager_intropage_lines(['height' => 'triple'], 0), alarmmanager_intropage_lines([], 0)])->toBe([5, 10, 15, 5]);
		expect(alarmmanager_intropage_lines(['height' => 'double'], 3))->toBe(14);
	});

	it('fits card bodies within the row budget', function (): void {
		$sources = array_map(static fn (int $i): array => ['label' => 'source' . $i, 'count' => 20 - $i], range(1, 10));
		$more    = static fn (int $n): string => '<p class="ccEmpty"><a href="/cacti/plugins/alarmmanager/alarmmanager.php?tab=dashboard">+' . $n . ' more</a></p>';

		$html = alarmmanager_dashboard_card_body('source', $sources, 5);
		expect(substr_count($html, 'class="ccDistRow"'))->toBe(4);
		expect($html)->toEndWith($more(6));
		expect($html)->toContain('ccDistFill--none" style="width:100.00%"');
		expect(substr_count(alarmmanager_dashboard_card_body('source', $sources, 1), 'class="ccDistRow"'))->toBe(1);
		expect(substr_count(alarmmanager_dashboard_card_body('source', $sources), 'class="ccDistRow"'))->toBe(10);
		expect(alarmmanager_dashboard_card_body('source', array_slice($sources, 0, 5), 5))->not->toContain('more</a>');

		expect(alarmmanager_dashboard_card_body('transitions', [], 5))->not->toContain('more</a>');
		expect(alarmmanager_dashboard_card_body('transitions', [], 2))->toEndWith($more(3));

		$workers = array_fill(0, 12, ['role' => 'delivery', 'status' => 'running', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]);
		$html    = alarmmanager_dashboard_card_body('workers', $workers, 5);
		expect(substr_count($html, 'class="ccTile '))->toBe(8);
		expect($html)->toEndWith($more(4));
	});

	/** Each transitions tile opens the Events report filtered to exactly the events it counts. */
	it('links transition tiles to their events', function () use ($installIntropage, $answer, $grant): void {
		$filters = alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'source' => 'thold', 'device_id' => 42]);
		$html    = alarmmanager_dashboard_card_body('transitions', [['bucket' => 0, 'label' => 'raised', 'count' => 3]], 0, $filters);

		expect(substr_count($html, '<a class="ccTile '))->toBe(5);
		expect($html)->toContain('<a class="ccTile ccTile--down alarmmanagerDashTileLink" href="/cacti/plugins/alarmmanager/alarmmanager.php?tab=events&amp;range=3600&amp;until=1700000000&amp;transition=raised&amp;severity=&amp;source=thold&amp;device_id=42&amp;collector_id=0&amp;query=&amp;job=delivery&amp;status=&amp;reason=&amp;endpoint_id=0&amp;event_id=0&amp;current=0&amp;acknowledged=&amp;page=1" title="List these events" style="color:inherit;text-decoration:none"><span class="ccTileValue">3</span><span class="ccTileLabel">raised</span></a>');
		expect($html)->toContain('transition=reminder');
		expect(alarmmanager_dashboard_card_body('transitions', [], 0))->not->toContain('<a ');
		expect(alarmmanager_dashboard_card_body('workers', [['role' => 'delivery', 'status' => 'running', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]], 0, $filters))->not->toContain('<a ');

		$installIntropage();
		$answer(['AS bucket' => [['bucket' => 0, 'label' => 'recovered', 'count' => 2]]]);
		$grant(1, true);
		alarmmanager_intropage_update(['id' => 5, 'panel_id' => 'alarmmanager_fleet_transitions'], 1);
		expect($GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data'])->toContain('alarmmanager.php?tab=events&amp;range=86400&amp;until=');
		expect($GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data'])->toContain('&amp;transition=recovered&amp;');
	});

	/** The transitions card counts mirrored collector events too, as the Events report lists them. */
	it('includes mirrored collector events in transition counts', function () use ($answer): void {
		$admin = ['user_id' => 1, 'admin' => true, 'device_sql' => '1 = 1'];

		$answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'source' => 'thold']));
		[[$sql, $params]] = $GLOBALS['alarmmanager_test_queries'];
		expect($sql)->toContain('FROM plugin_alarmmanager_events AS e WHERE');
		expect($sql)->toContain('UNION ALL SELECT e.received_at, e.transition FROM (SELECT NULL AS id, h.received_at');
		expect($sql)->not->toContain('h.poller_id = ?');
		expect($params)->toBe(['2023-11-14 21:13:20', '2023-11-14 22:13:20', 'thold', '2023-11-14 21:13:20', '2023-11-14 22:13:20', 'thold']);

		$answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'collector_id' => 3]));
		[[$sql, $params]] = $GLOBALS['alarmmanager_test_queries'];
		expect($sql)->toContain("WHERE h.entity = 'event' AND h.poller_id = ? AND");
		expect($params)->toBe(['2023-11-14 21:13:20', '2023-11-14 22:13:20', 3, 3, '2023-11-14 21:13:20', '2023-11-14 22:13:20', 3]);

		$answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'collector_id' => 1]));
		expect($GLOBALS['alarmmanager_test_queries'][0][0])->not->toContain('remote_history');
	});

	it('renders the row budget of the panel height on update', function () use ($installIntropage, $answer, $grant): void {
		$installIntropage();
		$answer(['e.source AS label' => array_map(static fn (int $i): array => ['label' => 'source' . $i, 'count' => 20 - $i], range(1, 10))]);

		$grant(1, true);

		alarmmanager_intropage_update(['id' => 3, 'panel_id' => 'alarmmanager_fleet_source', 'height' => 'normal'], 1);
		alarmmanager_intropage_update(['id' => 3, 'panel_id' => 'alarmmanager_fleet_source', 'height' => 'double'], 1);
		[[$normal], [$double]] = $GLOBALS['alarmmanager_test_intropage']['saved'];

		expect(substr_count($normal['data'], 'class="ccDistRow '))->toBe(4);
		expect($normal['data'])->toContain('+6 more</a>');
		expect(substr_count($double['data'], 'class="ccDistRow '))->toBe(10);
	});

	it('falls back to a notice for oversized panel HTML', function (): void {
		expect(alarmmanager_intropage_fit('<p>ok</p>'))->toBe('<p>ok</p>');
		expect(alarmmanager_intropage_fit(str_repeat('x', 60000)))->toBe('<p class="ccEmpty">Too much data to show here; open the Alarm Manager dashboard.</p>');
	});

	it('saves the card body and alarm on update', function () use ($installIntropage, $answer, $grant): void {
		$installIntropage();
		$answer(['d.status AS label' => [['label' => 'failed', 'count' => 3]]]);
		$grant(1, true);

		alarmmanager_intropage_update(['id' => 11, 'panel_id' => 'alarmmanager_fleet_deliveries'], 1);
		[$panel, $user] = $GLOBALS['alarmmanager_test_intropage']['saved'][0];

		expect($user)->toBe(1);
		expect($panel['id'])->toBe(11);
		expect($panel['alarm'])->toBe('red');
		expect($panel['data'])->toContain('<span class="ccDistLabel" title="failed">failed</span>');
		expect($panel['data'])->not->toContain('ccCardHeader');

		alarmmanager_intropage_update(['id' => 12, 'panel_id' => 'alarmmanager_fleet_unknown'], 1);
		[$panel] = $GLOBALS['alarmmanager_test_intropage']['saved'][1];

		expect($panel['alarm'])->toBe('grey');
		expect($panel['data'])->toBe('<p class="ccEmpty">Statistics unavailable.</p>');
		expect(implode("\n", $GLOBALS['alarmmanager_test_log']))->toContain('Intropage panel alarmmanager_fleet_unknown could not be rendered: invalid_report');
	});

	it('gives realm-denied users a grey notice and no data', function () use ($installIntropage, $answer, $grant): void {
		$installIntropage();
		$answer(['e.source AS label' => [['label' => 'thold', 'count' => 3]]]);
		$grant(7, true);

		foreach ([0, 5] as $user_id) {
			alarmmanager_intropage_update(['id' => 4, 'panel_id' => 'alarmmanager_fleet_source'], $user_id);
		}

		foreach ($GLOBALS['alarmmanager_test_intropage']['saved'] as [$panel, $user_id]) {
			expect($panel['alarm'])->toBe('grey');
			expect($panel['data'])->toBe('<p class="ccEmpty">You do not have permission to view Alarm Manager statistics.</p>');
		}

		expect($GLOBALS['alarmmanager_test_queries'])->toBe([]);
	});

	it('gives realm-allowed users data scoped to their devices', function () use ($installIntropage, $answer, $grant): void {
		$installIntropage();
		$answer(['e.source AS label' => [['label' => 'thold', 'count' => 3]]]);
		$grant(5, false);
		$GLOBALS['alarmmanager_test_config_options']['graph_auth_method'] = '1';

		if (!function_exists('get_policies')) {
			function get_policies($user_id) {
				$GLOBALS['alarmmanager_test_policy_users'][] = $user_id;

				return [['type' => 'user', 'id' => $user_id, 'policy_graphs' => 1, 'policy_hosts' => 2, 'policy_graph_templates' => 1, 'policy_trees' => 1]];
			}

			function get_policy_where($graph_auth_method, $policies, $sql_where) {
				return $sql_where . ' AND h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . (int) $policies[0]['id'] . ')';
			}
		}

		$GLOBALS['alarmmanager_test_policy_users'] = [];
		alarmmanager_intropage_update(['id' => 4, 'panel_id' => 'alarmmanager_fleet_source'], 5);
		alarmmanager_intropage_update(['id' => 9, 'panel_id' => 'alarmmanager_fleet_workers'], 5);
		[[$source], [$workers]] = $GLOBALS['alarmmanager_test_intropage']['saved'];

		expect($source['alarm'])->toBe('green');
		expect($source['data'])->toContain('title="thold"');
		expect($GLOBALS['alarmmanager_test_policy_users'])->toBe([5]);
		expect($GLOBALS['alarmmanager_test_queries'][0][0])->toContain('user_auth_perms WHERE user_id = 5');
		expect($workers['alarm'])->toBe('grey');
		expect($workers['data'])->toBe('<p class="ccEmpty">Worker health is shown to Alarm Manager administrators only.</p>');
	});

	it('keeps panels an administrator disabled during sync', function () use ($installIntropage): void {
		$installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		foreach (alarmmanager_intropage_panels() as $panel) {
			$state['registered'][$panel['panel_id']] = ['enabled' => 1] + $panel;
		}

		$state['registered']['alarmmanager_fleet_queues']['enabled'] = 0;
		alarmmanager_intropage_sync(true);

		expect($state['registered']['alarmmanager_fleet_queues']['enabled'])->toBeFalse();
		expect($state['registered']['alarmmanager_fleet_source']['enabled'])->toBeTrue();
	});

	it('moves former system panel placements to each user own row', function () use ($installIntropage, $intropageTables): void {
		$installIntropage();
		$id = 'alarmmanager_fleet_source';
		$intropageTables(
			[
				10 => ['panel_id' => $id, 'user_id' => 0, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal'],
				11 => ['panel_id' => $id, 'user_id' => 3, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal'],
				20 => ['panel_id' => 'other', 'user_id' => 0, 'priority' => 1, 'refresh_interval' => 60, 'trend_interval' => 0, 'height' => 'normal']
			],
			[
				['panel_id' => 10, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 7, 'height' => 'double'],
				['panel_id' => 10, 'user_id' => 2, 'dashboard_id' => 4, 'priority' => 2, 'height' => 'triple'],
				['panel_id' => 10, 'user_id' => 3, 'dashboard_id' => 1, 'priority' => 5, 'height' => 'normal'],
				['panel_id' => 20, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 9, 'height' => 'normal']
			],
			[10, 20]
		);
		$GLOBALS['alarmmanager_test_intropage']['registered'][$id] = ['panel_id' => $id, 'plugin' => 'alarmmanager', 'level' => 0, 'enabled' => 1];

		alarmmanager_intropage_sync(true);
		$db = $GLOBALS['alarmmanager_test_db'];

		expect($db['data'])->not->toHaveKey(10);
		expect($db['cache'])->toBe([20]);
		expect($db['data'][21])->toBe(['panel_id' => $id, 'user_id' => 2, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal', 'due' => 301]);
		$placements = $db['placements'];
		ksort($placements);
		expect($placements)->toBe([
			'11:3:1' => ['panel_id' => 11, 'user_id' => 3, 'dashboard_id' => 1, 'priority' => 5, 'height' => 'normal'],
			'20:2:1' => ['panel_id' => 20, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 9, 'height' => 'normal'],
			'21:2:1' => ['panel_id' => 21, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 7, 'height' => 'double'],
			'21:2:4' => ['panel_id' => 21, 'user_id' => 2, 'dashboard_id' => 4, 'priority' => 2, 'height' => 'triple']
		]);

		alarmmanager_intropage_sync(true);
		alarmmanager_intropage_migrate_system_rows($id);
		expect($GLOBALS['alarmmanager_test_db'])->toBe($db);
	});

	it('skips tables an older Intropage lacks during migration', function () use ($intropageTables): void {
		$GLOBALS['alarmmanager_test_tables'] = [];
		alarmmanager_intropage_migrate_system_rows('alarmmanager_fleet_source');

		$intropageTables([10 => ['panel_id' => 'alarmmanager_fleet_source', 'user_id' => 0, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal']], [], [10]);
		$GLOBALS['alarmmanager_test_tables'] = ['plugin_intropage_panel_data'];
		alarmmanager_intropage_migrate_system_rows('alarmmanager_fleet_source');

		expect($GLOBALS['alarmmanager_test_db']['data'])->toBe([]);
		expect($GLOBALS['alarmmanager_test_db']['cache'])->toBe([10]);
	});

	it('computes sync hash independent of locale', function (): void {
		$panels                = alarmmanager_intropage_panels();
		$translated            = array_map(static fn (array $panel): array => ['name' => 'Übersetzt', 'description' => 'Beschreibung'] + $panel, $panels);
		$changed               = $panels;
		$changed[0]['refresh'] = 60;

		expect(alarmmanager_intropage_hash($translated))->toBe(alarmmanager_intropage_hash($panels));
		expect(alarmmanager_intropage_hash($changed))->not->toBe(alarmmanager_intropage_hash($panels));
		expect(alarmmanager_intropage_hash(array_slice($panels, 1)))->not->toBe(alarmmanager_intropage_hash($panels));
	});

	/** The card texts live in dashboard_cards.php and are left out of the locale-independent data, so its source counts. */
	it('changes the sync hash when the source of the card list changes', function (): void {
		$root = sys_get_temp_dir() . '/am-hash-' . bin2hex(random_bytes(4));
		$hash = static fn (): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($root . '/includes/intropage.php', true) . '; echo alarmmanager_intropage_hash([]);'));

		mkdir($root . '/includes', 0700, true);

		file_put_contents($root . '/includes/runtime.php', '<?php');

		foreach (['INFO', 'includes/intropage.php', 'includes/dashboard_cards.php'] as $file) {
			copy(dirname(__DIR__, 3) . '/' . $file, $root . '/' . $file);
		}

		try {
			$before = $hash();
			expect($before)->toMatch('/\A[a-f0-9]{64}\z/');
			file_put_contents($root . '/includes/dashboard_cards.php', "\n// changed\n", FILE_APPEND);
			expect($hash())->not->toBe($before);
		} finally {
			array_map(unlink(...), [...glob($root . '/includes/*'), $root . '/INFO']);
			rmdir($root . '/includes');
			rmdir($root);
		}
	});

	it('renders the overview panel with absolute links', function () use ($installIntropage, $answer, $grant): void {
		$installIntropage();
		$answer(['AS active' => [['active' => 3, 'acknowledged' => 1]], 'j.status AS label' => [['label' => 'pending', 'count' => 2, 'oldest_age_seconds' => 5]]]);
		$grant(1, true);

		alarmmanager_intropage_update(['id' => 1, 'panel_id' => 'alarmmanager_fleet_overview'], 1);
		[$panel] = $GLOBALS['alarmmanager_test_intropage']['saved'][0];

		expect($panel['alarm'])->toBe('yellow');
		preg_match_all('/href="([^"]*)"/', $panel['data'], $links);
		expect($links[1])->toHaveCount(5);

		foreach ($links[1] as $link) {
			expect($link)->toStartWith('/cacti/plugins/alarmmanager/');
		}
	});
});
