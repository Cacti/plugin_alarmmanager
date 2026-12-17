<?php
// SPDX-License-Identifier: GPL-2.0-or-later

final class IntropageTest extends AlarmManagerTestCase {
	protected function tearDown(): void {
		unset($GLOBALS['alarmmanager_test_tables'], $GLOBALS['alarmmanager_test_db']);
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();
		self::alarmmanager_test_load('includes/intropage.php');
		self::alarmmanager_test_load('includes/dashboard_cards.php');
		$GLOBALS['alarmmanager_test_config_options']    = [];
		$GLOBALS['alarmmanager_test_log']               = [];
		$GLOBALS['alarmmanager_test_intropage']         = ['registered' => [], 'register_calls' => 0, 'result' => true, 'unregistered' => [], 'plugin_unregistered' => [], 'saved' => []];
		$GLOBALS['alarmmanager_test_lines']             = [];
		$GLOBALS['alarmmanager_test_user_realms']       = [];
		$GLOBALS['alarmmanager_test_tables']            = [];

		// Intropage's line-count helper, declared for every test so row budgets never depend on test order.
		if (!function_exists('get_panel_lines_count')) {
			function get_panel_lines_count(string $height, int $user_id): int {
				$lines = $GLOBALS['alarmmanager_test_lines'][$user_id] ?? 5;

				return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
			}
		}
	}

	/** Recording doubles for Intropage's registration API, declared only once Intropage is "installed". */
	private static function installIntropage(): void {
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
	}

	/**
	 * Answer queries by SQL fragment; Alarm Manager's realms resolve to ids 1 (View) and 2 (Administration).
	 *
	 * @param array<string, list<array<string, mixed>>> $rows Rows keyed by a fragment of the SQL that returns them.
	 */
	private static function answer(array $rows): void {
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
	}

	/** Give a user the Alarm Manager View realm (101), and Cacti and Alarm Manager administration (1, 102) when $admin. */
	private static function grant(int $user_id, bool $admin): void {
		$GLOBALS['alarmmanager_test_config_options']['auth_method'] = '1';
		$GLOBALS['alarmmanager_test_user_realms'][$user_id]         = $admin ? [1, 101, 102] : [101];
	}

	public function testSyncDoesNothingWithoutIntropage(): void {
		if (function_exists('intropage_register_panel')) {
			// The Intropage doubles are already declared here; check the absent case in a fresh process.
			$script = 'define("POLLER_VERBOSITY_MEDIUM", 5); require ' . var_export(dirname(__DIR__, 3) . '/includes/intropage.php', true) . '; alarmmanager_intropage_sync(true); echo "skipped";';
			$this->assertSame('skipped', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)));

			return;
		}

		alarmmanager_intropage_sync(true);
		alarmmanager_intropage_unregister();

		$this->assertSame([], $GLOBALS['alarmmanager_test_config_options'], 'Without Intropage no sync state is stored.');
	}

	public function testPanelDefinitionsFitIntropageLimits(): void {
		$panels = alarmmanager_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		$this->assertCount(9, $panels);
		$this->assertSame($ids, array_unique($ids), 'Panel ids are unique.');
		$this->assertSame(array_map(static fn (string $card): string => 'alarmmanager_fleet_' . $card, ALARMMANAGER_DASHBOARD_CARDS), $ids, 'One panel per dashboard card.');

		foreach ($panels as $panel) {
			$this->assertMatchesRegularExpression('/\A[a-z0-9_]{1,50}\z/', $panel['panel_id']);
			$this->assertFalse(is_numeric($panel['panel_id']));
			$this->assertLessThanOrEqual(30, strlen($panel['name']), $panel['panel_id'] . ' name');
			$this->assertLessThanOrEqual(200, strlen($panel['description']), $panel['panel_id'] . ' description');
			$this->assertLessThanOrEqual(30, strlen($panel['class']));
			$this->assertLessThanOrEqual(30, strlen($panel['update_func']));
			$this->assertSame('quarter-panel', $panel['width'], 'Intropage columns: every Alarm Manager card fits one column.');
			$this->assertSame('normal', $panel['height'], 'Users grow panels; content follows the row budget.');
			$this->assertSame(1, $panel['level'], 'Panels render per user, within the permissions of each user.');
			$this->assertArrayNotHasKey('enabled', $panel, 'The sync decides enabled, keeping a panel an administrator disabled.');
			$this->assertSame([], $panel['request_vars'], 'Alarm Manager has no site filter.');
			$this->assertFileExists(dirname(__DIR__, 3) . '/' . substr($panel['include_file'], strlen('plugins/alarmmanager/')));
		}
	}

	public function testSyncRegistersOnceAndSkipsUntilForcedOrChanged(): void {
		self::installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		alarmmanager_intropage_sync();
		$this->assertSame(9, $state['register_calls']);
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync']);

		alarmmanager_intropage_sync();
		$this->assertSame(9, $state['register_calls'], 'An unchanged sync is skipped.');

		alarmmanager_intropage_sync(true);
		$this->assertSame(18, $state['register_calls'], 'A forced sync registers again.');

		unset($state['registered']['alarmmanager_fleet_queues']);
		alarmmanager_intropage_sync();
		$this->assertSame(27, $state['register_calls'], 'A missing registration triggers a re-sync.');

		// Same count, different ids: a retired panel stands in for a missing one.
		unset($state['registered']['alarmmanager_fleet_queues']);
		$state['registered']['alarmmanager_fleet_retired'] = ['panel_id' => 'alarmmanager_fleet_retired', 'plugin' => 'alarmmanager'];
		alarmmanager_intropage_sync();
		$this->assertSame(['alarmmanager_fleet_retired'], $state['unregistered'], 'Panels no longer defined are withdrawn.');
		$this->assertArrayHasKey('alarmmanager_fleet_queues', $state['registered'], 'The missing panel is restored.');
		$this->assertCount(9, $state['registered']);
	}

	public function testFailedRegistrationIsLoggedAndRetried(): void {
		self::installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		$failures = [
			'Intropage panel alarmmanager_fleet_transitions was not registered: The \'name\' must be 30 characters or fewer.' => ['The \'name\' must be 30 characters or fewer.'],
			'Intropage panel alarmmanager_fleet_transitions was not registered: unknown error'                                => false
		];

		foreach ($failures as $message => $result) {
			$state['result']                  = $result;
			$GLOBALS['alarmmanager_test_log'] = [];
			alarmmanager_intropage_sync();

			$this->assertContains($message, $GLOBALS['alarmmanager_test_log']);
			$this->assertArrayNotHasKey('alarmmanager_intropage_sync', $GLOBALS['alarmmanager_test_config_options'], 'A failed sync is retried next cycle.');
		}
	}

	public function testUnregisterWithdrawsPanelsAndForgetsSyncState(): void {
		self::installIntropage();
		$GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync'] = 'hash';

		alarmmanager_intropage_unregister();

		$this->assertSame(['alarmmanager'], $GLOBALS['alarmmanager_test_intropage']['plugin_unregistered']);
		$this->assertArrayNotHasKey('alarmmanager_intropage_sync', $GLOBALS['alarmmanager_test_config_options']);
	}

	public function testPollerSyncRunsOnTheMainPollerAndNeverBreaksTheCycle(): void {
		self::installIntropage();
		self::alarmmanager_test_load('includes/polling.php');
		$before = $GLOBALS['config'];

		try {
			$GLOBALS['config']['poller_id'] = 2;
			alarmmanager_poller_bottom(['poller_bottom']);
			$this->assertSame(0, $GLOBALS['alarmmanager_test_intropage']['register_calls'], 'Collectors do not register panels.');

			$GLOBALS['config']['poller_id'] = 1;
			alarmmanager_poller_bottom(['poller_bottom']);
			$this->assertSame(9, $GLOBALS['alarmmanager_test_intropage']['register_calls']);

			$GLOBALS['alarmmanager_test_intropage']['result'] = new RuntimeException('registration table missing');
			unset($GLOBALS['alarmmanager_test_config_options']['alarmmanager_intropage_sync']);
			$GLOBALS['alarmmanager_test_workers'] = [];
			alarmmanager_poller_bottom(['poller_bottom']);
			$this->assertStringContainsString('Intropage panel sync failed; panels re-sync on the next poller cycle', implode("\n", $GLOBALS['alarmmanager_test_log']));
			$this->assertCount(2, $GLOBALS['alarmmanager_test_workers'], 'The queue drain still runs.');
		} finally {
			$GLOBALS['config'] = $before;
		}
	}

	public function testDashboardDataIsComposedFromTheCardStatistics(): void {
		self::answer([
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
		$this->assertSame($result['current'], $live['current']);
		$this->assertSame($result['workers'], $live['workers']);
		$this->assertSame([], $live['historical']);
		$this->assertSame([], $live['panels']);
		$this->assertStringNotContainsString('received_at >=', implode("\n", array_column($GLOBALS['alarmmanager_test_queries'], 0)));

		$this->assertSame(['can_admin', 'filters', 'historical', 'current', 'panels', 'workers', 'bucket_seconds', 'notifications_paused'], array_keys($result), 'The JSON document keeps its shape.');
		$this->assertSame(600, $result['bucket_seconds']);
		$this->assertSame(['transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints'], array_keys($result['panels']));

		foreach ($result['panels'] as $card => $rows) {
			$this->assertSame(alarmmanager_dashboard_card_data($card, $admin, $filters), $rows, $card);
		}

		$this->assertSame(['conditions', 'queues'], array_keys($result['current']));
		$this->assertSame(['processing', 'delivery'], array_keys($result['current']['queues']));
		$this->assertSame('delivery', $result['workers'][0]['role']);
		$this->assertSame([], alarmmanager_dashboard_data(['admin' => false] + $admin, $filters)['workers'], 'Workers stay administrator-only.');
		$this->assertSame([60, 3600, 86400], [alarmmanager_dashboard_bucket(3600), alarmmanager_dashboard_bucket(604800), alarmmanager_dashboard_bucket(2592000)]);

		$this->expectException(InvalidArgumentException::class);
		alarmmanager_dashboard_card_data('unknown', $admin, $filters);
	}

	public function testCardSeverityMapsToIntropageAlarms(): void {
		$cases = [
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
			$this->assertSame($expected, alarmmanager_dashboard_card_severity($card, $data), $card . ' ' . json_encode($data));
		}

		$this->assertSame(['red', 'red', 'red', 'yellow', 'green', 'green', 'grey', 'grey'], array_map(alarmmanager_intropage_alarm(...), ['crit', 'down', 'error', 'warn', 'ok', 'up', 'none', 'unknown']));
	}

	public function testCardBodiesUseCardWidgetMarkup(): void {
		$transitions = alarmmanager_dashboard_card_body('transitions', [['bucket' => 0, 'label' => 'raised', 'count' => 1200], ['bucket' => 60, 'label' => 'raised', 'count' => 1]]);
		$this->assertStringContainsString('<div class="ccTile ccTile--down"><span class="ccTileValue">1,201</span><span class="ccTileLabel">raised</span></div>', $transitions);
		$this->assertSame(5, substr_count($transitions, 'class="ccTile '));

		$source = alarmmanager_dashboard_card_body('source', [['label' => '<b>thold</b>', 'count' => 4], ['label' => 'syslog', 'count' => 2]]);
		$this->assertStringContainsString('<span class="ccDistLabel" title="&lt;b&gt;thold&lt;/b&gt;">&lt;b&gt;thold&lt;/b&gt;</span>', $source, 'Labels are escaped.');
		$this->assertStringContainsString('ccDistFill--none" style="width:50.00%"', $source);

		$this->assertStringContainsString('ccDistFill--down" style="width:100.00%"', alarmmanager_dashboard_card_body('deliveries', [['label' => 'failed', 'count' => 3]]));
		$this->assertStringContainsString('ccDistFill--warn" style="width:50.00%"><', alarmmanager_dashboard_card_body('endpoints', [['label' => 'Slack', 'attempts' => 4, 'successes' => 2, 'average_ms' => 15]]));
		$this->assertStringContainsString('<span class="ccDistValue">2/4 ok, 15 ms</span>', alarmmanager_dashboard_card_body('endpoints', [['label' => 'Slack', 'attempts' => 4, 'successes' => 2, 'average_ms' => 15]]));
		$this->assertStringContainsString('ccDistFill--down" style="width:0.00%"', alarmmanager_dashboard_card_body('endpoints', [['label' => 'Idle', 'attempts' => 0, 'successes' => 0, 'average_ms' => 0]]));
		$this->assertStringContainsString('<span class="ccDistLabel" title="Delivery pending">', alarmmanager_dashboard_card_body('queues', ['processing' => [], 'delivery' => [['label' => 'pending', 'count' => 2, 'oldest_age_seconds' => 40]]]));
		$this->assertStringContainsString('<div class="ccTile ccTile--down"><span class="ccTileValue">delivery</span><span class="ccTileLabel">running, poller 1, PID 7, heartbeat 45s ago</span></div>', alarmmanager_dashboard_card_body('workers', [['role' => 'delivery', 'status' => 'running', 'pid' => 7, 'poller_id' => 1, 'age_seconds' => 45]]));

		$this->assertSame('<p class="ccEmpty">No matching records.</p>', alarmmanager_dashboard_card_body('severity', []));
		$this->assertSame('<p class="ccEmpty">No attempts in this window.</p>', alarmmanager_dashboard_card_body('endpoints', []));
		$this->assertSame('<p class="ccEmpty">Queues are empty.</p>', alarmmanager_dashboard_card_body('queues', ['processing' => [], 'delivery' => []]));
		$this->assertSame('<p class="ccEmpty">No recent workers.</p>', alarmmanager_dashboard_card_body('workers', []));
	}

	/** Intropage loads only the Card API stylesheets, so panels may use no other class and link no plugin stylesheet. */
	public function testPanelBodiesUseOnlyCardApiClassesAndLinkNoStylesheet(): void {
		$css     = self::alarmmanager_test_read_source('css/card-widgets.css');
		$samples = [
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
			$this->assertStringNotContainsString('<link', $html, $card);
			preg_match_all('/class="([^"]*)"/', $html, $matches);

			foreach (preg_split('/\s+/', implode(' ', $matches[1]), -1, PREG_SPLIT_NO_EMPTY) as $class) {
				// Core lib/html.php emits the neutral "--none" modifier unstyled as well; its base class carries the look.
				$styled = str_ends_with($class, '--none') ? substr($class, 0, -6) : $class;
				$this->assertMatchesRegularExpression('/\.' . preg_quote($styled, '/') . '\b/', $css, "$card uses $class");
			}
		}

		self::installIntropage();
		alarmmanager_intropage_update(['id' => 1, 'panel_id' => 'alarmmanager_fleet_workers'], 0);
		$this->assertStringNotContainsString('<link', $GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data']);
	}

	public function testRowBudgetFollowsIntropageLines(): void {
		// Without Intropage the core default of 5 applies; check it in a process that has no line-count helper.
		$script = 'define("POLLER_VERBOSITY_MEDIUM", 5); require ' . var_export(dirname(__DIR__, 3) . '/includes/intropage.php', true) . '; echo alarmmanager_intropage_lines(["height" => "triple"], 1);';
		$this->assertSame('5', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)), 'Without Intropage the core default applies.');

		$GLOBALS['alarmmanager_test_lines'] = [3 => 7];
		$this->assertSame([5, 10, 15, 5], [alarmmanager_intropage_lines(['height' => 'normal'], 0), alarmmanager_intropage_lines(['height' => 'double'], 0), alarmmanager_intropage_lines(['height' => 'triple'], 0), alarmmanager_intropage_lines([], 0)]);
		$this->assertSame(14, alarmmanager_intropage_lines(['height' => 'double'], 3), 'The user\'s "Number of lines" setting is the base.');
	}

	public function testCardBodiesFitTheRowBudget(): void {
		$sources = array_map(static fn (int $i): array => ['label' => 'source' . $i, 'count' => 20 - $i], range(1, 10));
		$more    = static fn (int $n): string => '<p class="ccEmpty"><a href="/cacti/plugins/alarmmanager/alarmmanager.php?tab=dashboard">+' . $n . ' more</a></p>';

		$html = alarmmanager_dashboard_card_body('source', $sources, 5);
		$this->assertSame(4, substr_count($html, 'class="ccDistRow"'));
		$this->assertStringEndsWith($more(6), $html);
		$this->assertStringContainsString('ccDistFill--none" style="width:100.00%"', $html, 'Bars keep their full-list scale.');
		$this->assertSame(1, substr_count(alarmmanager_dashboard_card_body('source', $sources, 1), 'class="ccDistRow"'), 'At least one data row is shown.');
		$this->assertSame(10, substr_count(alarmmanager_dashboard_card_body('source', $sources), 'class="ccDistRow"'), 'Without a budget every row renders.');
		$this->assertStringNotContainsString('more</a>', alarmmanager_dashboard_card_body('source', array_slice($sources, 0, 5), 5), 'Rows that fit are not cut.');

		$this->assertStringNotContainsString('more</a>', alarmmanager_dashboard_card_body('transitions', [], 5), 'Five tiles take three rows.');
		$this->assertStringEndsWith($more(3), alarmmanager_dashboard_card_body('transitions', [], 2));

		$workers = array_fill(0, 12, ['role' => 'delivery', 'status' => 'running', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]);
		$html    = alarmmanager_dashboard_card_body('workers', $workers, 5);
		$this->assertSame(8, substr_count($html, 'class="ccTile '));
		$this->assertStringEndsWith($more(4), $html);
	}

	/** Each transitions tile opens the Events report filtered to exactly the events it counts. */
	public function testTransitionTilesLinkToTheirEvents(): void {
		$filters = alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'source' => 'thold', 'device_id' => 42]);
		$html    = alarmmanager_dashboard_card_body('transitions', [['bucket' => 0, 'label' => 'raised', 'count' => 3]], 0, $filters);

		$this->assertSame(5, substr_count($html, '<a class="ccTile '));
		$this->assertStringContainsString('<a class="ccTile ccTile--down alarmmanagerDashTileLink" href="/cacti/plugins/alarmmanager/alarmmanager.php?tab=events&amp;range=3600&amp;until=1700000000&amp;transition=raised&amp;severity=&amp;source=thold&amp;device_id=42&amp;collector_id=0&amp;query=&amp;job=delivery&amp;status=&amp;reason=&amp;endpoint_id=0&amp;event_id=0&amp;current=0&amp;acknowledged=&amp;page=1" title="List these events" style="color:inherit;text-decoration:none"><span class="ccTileValue">3</span><span class="ccTileLabel">raised</span></a>', $html);
		$this->assertStringContainsString('transition=reminder', $html);
		$this->assertStringNotContainsString('<a ', alarmmanager_dashboard_card_body('transitions', [], 0), 'Without filters the tiles stay plain.');
		$this->assertStringNotContainsString('<a ', alarmmanager_dashboard_card_body('workers', [['role' => 'delivery', 'status' => 'running', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]], 0, $filters), 'Worker tiles have no list to open.');

		self::installIntropage();
		self::answer(['AS bucket' => [['bucket' => 0, 'label' => 'recovered', 'count' => 2]]]);
		self::grant(1, true);
		alarmmanager_intropage_update(['id' => 5, 'panel_id' => 'alarmmanager_fleet_transitions'], 1);
		$this->assertStringContainsString('alarmmanager.php?tab=events&amp;range=86400&amp;until=', $GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data']);
		$this->assertStringContainsString('&amp;transition=recovered&amp;', $GLOBALS['alarmmanager_test_intropage']['saved'][0][0]['data']);
	}

	/** The transitions card counts mirrored collector events too, as the Events report lists them. */
	public function testTransitionCountsIncludeMirroredCollectorEvents(): void {
		$admin = ['user_id' => 1, 'admin' => true, 'device_sql' => '1 = 1'];

		self::answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'source' => 'thold']));
		[[$sql, $params]] = $GLOBALS['alarmmanager_test_queries'];
		$this->assertStringContainsString('FROM plugin_alarmmanager_events AS e WHERE', $sql);
		$this->assertStringContainsString('UNION ALL SELECT e.received_at, e.transition FROM (SELECT NULL AS id, h.received_at', $sql);
		$this->assertStringNotContainsString('h.poller_id = ?', $sql);
		$this->assertSame(['2023-11-14 21:13:20', '2023-11-14 22:13:20', 'thold', '2023-11-14 21:13:20', '2023-11-14 22:13:20', 'thold'], $params);

		self::answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'collector_id' => 3]));
		[[$sql, $params]] = $GLOBALS['alarmmanager_test_queries'];
		$this->assertStringContainsString("WHERE h.entity = 'event' AND h.poller_id = ? AND", $sql);
		$this->assertSame(['2023-11-14 21:13:20', '2023-11-14 22:13:20', 3, 3, '2023-11-14 21:13:20', '2023-11-14 22:13:20', 3], $params);

		self::answer(['AS bucket' => []]);
		alarmmanager_dashboard_card_data('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'collector_id' => 1]));
		$this->assertStringNotContainsString('remote_history', $GLOBALS['alarmmanager_test_queries'][0][0], 'The local collector has no mirrored history.');
	}

	public function testUpdateRendersTheRowBudgetOfThePanelHeight(): void {
		self::installIntropage();
		self::answer(['e.source AS label' => array_map(static fn (int $i): array => ['label' => 'source' . $i, 'count' => 20 - $i], range(1, 10))]);

		self::grant(1, true);

		alarmmanager_intropage_update(['id' => 3, 'panel_id' => 'alarmmanager_fleet_source', 'height' => 'normal'], 1);
		alarmmanager_intropage_update(['id' => 3, 'panel_id' => 'alarmmanager_fleet_source', 'height' => 'double'], 1);
		[[$normal], [$double]] = $GLOBALS['alarmmanager_test_intropage']['saved'];

		$this->assertSame(4, substr_count($normal['data'], 'class="ccDistRow"'));
		$this->assertStringContainsString('+6 more</a>', $normal['data']);
		$this->assertSame(10, substr_count($double['data'], 'class="ccDistRow"'), 'A double panel fits all ten sources.');
	}

	public function testOversizedPanelHtmlFallsBackToANotice(): void {
		$this->assertSame('<p>ok</p>', alarmmanager_intropage_fit('<p>ok</p>'));
		$this->assertSame('<p class="ccEmpty">Too much data to show here; open the Alarm Manager dashboard.</p>', alarmmanager_intropage_fit(str_repeat('x', 60000)));
	}

	public function testUpdateSavesTheCardBodyAndAlarm(): void {
		self::installIntropage();
		self::answer(['d.status AS label' => [['label' => 'failed', 'count' => 3]]]);
		self::grant(1, true);

		alarmmanager_intropage_update(['id' => 11, 'panel_id' => 'alarmmanager_fleet_deliveries'], 1);
		[$panel, $user] = $GLOBALS['alarmmanager_test_intropage']['saved'][0];

		$this->assertSame(1, $user, 'The render is stored for the panel user.');
		$this->assertSame(11, $panel['id']);
		$this->assertSame('red', $panel['alarm']);
		$this->assertStringContainsString('<span class="ccDistLabel" title="failed">failed</span>', $panel['data']);
		$this->assertStringNotContainsString('ccCardHeader', $panel['data'], 'Only the card body is stored.');

		alarmmanager_intropage_update(['id' => 12, 'panel_id' => 'alarmmanager_fleet_unknown'], 1);
		[$panel] = $GLOBALS['alarmmanager_test_intropage']['saved'][1];

		$this->assertSame('grey', $panel['alarm']);
		$this->assertSame('<p class="ccEmpty">Statistics unavailable.</p>', $panel['data']);
		$this->assertStringContainsString('Intropage panel alarmmanager_fleet_unknown could not be rendered: invalid_report', implode("\n", $GLOBALS['alarmmanager_test_log']));
	}

	public function testRealmDeniedUsersGetAGreyNoticeAndNoData(): void {
		self::installIntropage();
		self::answer(['e.source AS label' => [['label' => 'thold', 'count' => 3]]]);
		self::grant(7, true);

		foreach ([0, 5] as $user_id) {
			alarmmanager_intropage_update(['id' => 4, 'panel_id' => 'alarmmanager_fleet_source'], $user_id);
		}

		foreach ($GLOBALS['alarmmanager_test_intropage']['saved'] as [$panel, $user_id]) {
			$this->assertSame('grey', $panel['alarm'], "user $user_id");
			$this->assertSame('<p class="ccEmpty">You do not have permission to view Alarm Manager statistics.</p>', $panel['data'], "user $user_id");
		}

		$this->assertSame([], $GLOBALS['alarmmanager_test_queries'], 'No statistics are read for a user without the realm.');
	}

	public function testRealmAllowedUsersGetDataScopedToTheirDevices(): void {
		self::installIntropage();
		self::answer(['e.source AS label' => [['label' => 'thold', 'count' => 3]]]);
		self::grant(5, false);
		$GLOBALS['alarmmanager_test_config_options']['graph_auth_method'] = '1';

		if (!function_exists('get_policies')) {
			function get_policies($user_id) {
				$GLOBALS['alarmmanager_test_policy_users'][] = $user_id;

				return [['type' => 'user', 'id' => $user_id, 'policy_graphs' => 1, 'policy_hosts' => 2, 'policy_graph_templates' => 1, 'policy_trees' => 1]];
			}

			function get_policy_where($graph_auth_method, $policies, $sql_where) {
				return $sql_where . ' AND h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = ' . (int) $policies[0]['id'] . ')';
			}

			function read_user_setting($config_name, $default = false, $force = false, $user = 0) {
				return $default;
			}
		}

		$GLOBALS['alarmmanager_test_policy_users'] = [];
		alarmmanager_intropage_update(['id' => 4, 'panel_id' => 'alarmmanager_fleet_source'], 5);
		alarmmanager_intropage_update(['id' => 9, 'panel_id' => 'alarmmanager_fleet_workers'], 5);
		[[$source], [$workers]] = $GLOBALS['alarmmanager_test_intropage']['saved'];

		$this->assertSame('green', $source['alarm']);
		$this->assertStringContainsString('title="thold"', $source['data']);
		$this->assertSame([5], $GLOBALS['alarmmanager_test_policy_users'], 'The device policy is the panel user\'s, not the session\'s.');
		$this->assertStringContainsString('user_auth_perms WHERE user_id = 5', $GLOBALS['alarmmanager_test_queries'][0][0]);
		$this->assertSame('grey', $workers['alarm']);
		$this->assertSame('<p class="ccEmpty">Worker health is shown to Alarm Manager administrators only.</p>', $workers['data']);
	}

	public function testSyncKeepsPanelsAnAdministratorDisabled(): void {
		self::installIntropage();
		$state = &$GLOBALS['alarmmanager_test_intropage'];

		foreach (alarmmanager_intropage_panels() as $panel) {
			$state['registered'][$panel['panel_id']] = ['enabled' => 1] + $panel;
		}

		$state['registered']['alarmmanager_fleet_queues']['enabled'] = 0;
		alarmmanager_intropage_sync(true);

		$this->assertFalse($state['registered']['alarmmanager_fleet_queues']['enabled'], 'A panel an administrator disabled stays disabled.');
		$this->assertTrue($state['registered']['alarmmanager_fleet_source']['enabled']);
	}

	/**
	 * In-memory Intropage panel tables behind the database doubles: data rows by id,
	 * dashboard placements keyed "panel_id:user_id:dashboard_id", and render-cache rows.
	 *
	 * @param array<int, array<string, mixed>> $data
	 * @param list<array<string, int|string>>  $placements
	 * @param list<int>                        $cache
	 */
	private static function intropageTables(array $data, array $placements, array $cache): void {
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
	}

	public function testFormerSystemPanelsMoveEachPlacementToTheUsersOwnRow(): void {
		self::installIntropage();
		$id = 'alarmmanager_fleet_source';
		self::intropageTables(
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

		$this->assertArrayNotHasKey(10, $db['data'], 'The shared user 0 row is gone.');
		$this->assertSame([20], $db['cache'], 'Its cached renders are gone; other panels keep theirs.');
		$this->assertSame(['panel_id' => $id, 'user_id' => 2, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal', 'due' => 301], $db['data'][21], 'User 2 gets an own row, due at once.');
		$placements = $db['placements'];
		ksort($placements);
		$this->assertSame([
			'11:3:1' => ['panel_id' => 11, 'user_id' => 3, 'dashboard_id' => 1, 'priority' => 5, 'height' => 'normal'],
			'20:2:1' => ['panel_id' => 20, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 9, 'height' => 'normal'],
			'21:2:1' => ['panel_id' => 21, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 7, 'height' => 'double'],
			'21:2:4' => ['panel_id' => 21, 'user_id' => 2, 'dashboard_id' => 4, 'priority' => 2, 'height' => 'triple']
		], $placements, 'Placements keep their dashboard, position and height; user 3 reuses the own row.');

		alarmmanager_intropage_sync(true);
		alarmmanager_intropage_migrate_system_rows($id);
		$this->assertSame($db, $GLOBALS['alarmmanager_test_db'], 'Running it again changes nothing.');
	}

	public function testMigrationSkipsTablesAnOlderIntropageLacks(): void {
		$GLOBALS['alarmmanager_test_tables'] = [];
		alarmmanager_intropage_migrate_system_rows('alarmmanager_fleet_source');

		self::intropageTables([10 => ['panel_id' => 'alarmmanager_fleet_source', 'user_id' => 0, 'priority' => 40, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal']], [], [10]);
		$GLOBALS['alarmmanager_test_tables'] = ['plugin_intropage_panel_data'];
		alarmmanager_intropage_migrate_system_rows('alarmmanager_fleet_source');

		$this->assertSame([], $GLOBALS['alarmmanager_test_db']['data'], 'The shared row still goes.');
		$this->assertSame([10], $GLOBALS['alarmmanager_test_db']['cache'], 'A missing render-cache table is not touched.');
	}
	public function testSyncHashDoesNotDependOnTheLocale(): void {
		$panels                = alarmmanager_intropage_panels();
		$translated            = array_map(static fn (array $panel): array => ['name' => 'Übersetzt', 'description' => 'Beschreibung'] + $panel, $panels);
		$changed               = $panels;
		$changed[0]['refresh'] = 60;

		$this->assertSame(alarmmanager_intropage_hash($panels), alarmmanager_intropage_hash($translated));
		$this->assertNotSame(alarmmanager_intropage_hash($panels), alarmmanager_intropage_hash($changed));
	}
}
